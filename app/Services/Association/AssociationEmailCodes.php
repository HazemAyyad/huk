<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AssociationEmailCodes
{
    public function enabled(): bool { return (bool) config('association.email_otp_enabled'); }

    public function send(string $purpose, string $email, int $subject): void
    {
        abort_unless($this->enabled(), 503, 'association_email_otp_disabled');
        $mailer = config('religious_account.recovery_mailer');
        $transport = config('mail.mailers.'.$mailer.'.transport');
        abort_if(! $transport || in_array($transport, ['log', 'array'], true), 503, 'association_email_transport_unavailable');
        $key = ['purpose' => $purpose, 'email' => $email, 'subject_id' => $subject];
        $code = (string) random_int(100000, 999999);
        DB::transaction(function () use ($key, $code, $mailer): void {
            $previous = DB::table('association_email_codes')->where($key)->lockForUpdate()->first();
            if ($previous && \Carbon\CarbonImmutable::parse($previous->updated_at)->addMinute()->isFuture()) {
                throw new \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException(60, 'otp_cooldown');
            }
            DB::table('association_email_codes')->updateOrInsert($key, ['code_hash' => Hash::make($code), 'attempts' => 0,
                'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
            Mail::mailer($mailer)->raw('رمز التحقق في تطبيق حق: '.$code."\nينتهي الرمز بعد عشر دقائق.", function ($message) use ($key): void {
                $message->from(config('religious_account.recovery_from_address'), config('religious_account.recovery_from_name'))
                    ->to($key['email'])->subject('رمز تحقق تطبيق حق');
            });
        });
    }

    public function consume(string $purpose, string $email, int $subject, string $code, callable $apply): mixed
    {
        return DB::transaction(function () use ($purpose, $email, $subject, $code, $apply) {
            $row = DB::table('association_email_codes')->where(['purpose' => $purpose, 'email' => $email, 'subject_id' => $subject])->lockForUpdate()->first();
            if (! $row || $row->attempts >= 5 || \Carbon\CarbonImmutable::parse($row->expires_at)->isPast()) { return null; }
            if (! Hash::check($code, $row->code_hash)) {
                DB::table('association_email_codes')->where('id', $row->id)->increment('attempts');
                return null;
            }
            $result = $apply();
            DB::table('association_email_codes')->where('id', $row->id)->delete();
            return $result;
        });
    }

    private function member(string $email): ?User
    {
        return User::where('email', $email)->whereNotNull('telegram_user_id')->whereNull('deleted_by')->first();
    }

    public function recoveryRequest(array $input): array
    {
        abort_unless($this->enabled(), 503, 'association_email_otp_disabled');
        $data = Validator::make($input, ['email' => 'required|email|max:255'])->validate();
        $email = mb_strtolower(trim($data['email']));
        $user = $this->member($email);
        if ($user && ! str_ends_with($email, '@system.com')) {
            try { $this->send('recovery', $email, $user->id); }
            catch (\Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException) { /* Keep the recovery response independent of account existence. */ }
        }
        return ['requested' => true];
    }

    public function reset(array $input): array
    {
        abort_unless($this->enabled(), 503, 'association_email_otp_disabled');
        $data = Validator::make($input, ['email' => 'required|email|max:255', 'otp' => 'required|digits:6', 'password' => 'required|string|min:10|max:128|confirmed'])->validate();
        $email = mb_strtolower(trim($data['email']));
        $user = $this->member($email);
        $result = $user ? $this->consume('recovery', $email, $user->id, (string) $data['otp'], function () use ($user, $email, $data): array {
            $user = User::whereKey($user->id)->where('email', $email)->whereNull('deleted_by')->lockForUpdate()->firstOrFail();
            $values = ['password' => $data['password'], 'email_verified_at' => now(), 'remember_token' => null];
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'must_change_password')) { $values['must_change_password'] = false; }
            $user->forceFill($values)->save();
            foreach (AppAccount::where('user_id', $user->id)->get() as $account) { $account->tokens()->delete(); }
            return ['reset' => true];
        }) : null;
        if (! $result) { throw ValidationException::withMessages(['otp' => 'invalid_or_expired_otp']); }
        return $result;
    }
}
