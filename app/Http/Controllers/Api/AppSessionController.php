<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppAccount;
use App\Models\ReligiousAccount;
use App\Models\User;
use App\Services\Association\AssociationPortal;
use App\Services\Association\AssociationAppleIdentity;
use App\Services\Religious\AppAdminAccess;
use App\Services\Religious\AppSessionProof;
use App\Services\Religious\GoogleIdentity;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AppSessionController extends Controller
{
    public function login(Request $request, AppAdminAccess $access)
    {
        abort_unless(config('haq_app.enabled'), 503, 'app_accounts_disabled');
        $data = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:128', 'provider' => 'sometimes|required|in:association,religious']);
        $email = mb_strtolower(trim($data['email']));
        $matches = [];
        foreach (['association' => User::class, 'religious' => ReligiousAccount::class] as $provider => $class) {
            if (isset($data['provider']) && $data['provider'] !== $provider) {
                continue;
            }
            $owner = $class::where('email', $email)->first();
            if ($owner && $owner->getAttribute('password_enabled') !== false && ! $owner->getAttribute('deleted_by')
                && ! $owner->getAttribute('deleted_at') && Hash::check($data['password'], $owner->password)) {
                if ($provider === 'association' && $owner->telegram_user_id && $owner->telegramUser?->national_id && $owner->email === $owner->telegramUser->national_id.'@system.com'
                    && $data['password'] === $owner->telegramUser->national_id) {
                    throw ValidationException::withMessages(['email' => 'beneficiary_enrollment_required']);
                }
                $matches[$provider] = $owner;
            }
        }
        if (! $matches) {
            throw ValidationException::withMessages(['email' => 'invalid_credentials']);
        }
        $provider = array_key_first($matches);
        if (count($matches) === 2) {
            // Only a pre-existing explicit link can resolve identical credentials.
            $linked = AppAccount::where('user_id', $matches['association']->id)
                ->where('religious_account_id', $matches['religious']->id)->first();
            if (! $linked) {
                throw ValidationException::withMessages(['email' => 'ambiguous_credentials']);
            }
            $provider = $linked->association_enabled ? 'association' : 'religious';
        }
        $owner = $matches[$provider];
        $field = $provider === 'association' ? 'user_id' : 'religious_account_id';
        $account = AppAccount::firstOrCreate([$field => $owner->id], [
            'association_enabled' => $field === 'user_id', 'religious_enabled' => $field === 'religious_account_id',
        ]);
        abort_unless($account->active && in_array($provider, $account->areas(), true), 403, 'area_denied');

        return $this->issue($account, $access, $provider, device: $request->input('device'));
    }

    // Existing verified religious login/Google sessions can enter the aggregate
    // without creating any association identity or matching an employee email.
    public function exchange(Request $request, AppAdminAccess $access)
    {
        abort_unless(config('haq_app.enabled'), 503);
        $owner = $request->user();
        abort_unless($owner instanceof ReligiousAccount && $owner->tokenCan('quran:sync'), 403);
        $account = AppAccount::firstOrCreate(['religious_account_id' => $owner->id], ['religious_enabled' => true]);
        abort_unless($account->active && $account->religious_enabled, 403);

        return $this->issue($account, $access, 'religious', false, $request->input('device'));
    }

    public function appleCapabilities(AssociationAppleIdentity $identity)
    {
        return response()->json(['data' => ['enabled' => $identity->enabled()]])->header('Cache-Control', 'no-store');
    }

    public function appleChallenge(AssociationAppleIdentity $identity)
    {
        return response()->json(['data' => ['nonce' => $identity->challenge(null)]])->header('Cache-Control', 'no-store');
    }

    public function appleLinkChallenge(Request $request, AssociationAppleIdentity $identity)
    {
        $account = $request->user();
        $this->appleOwner($account, $request);

        return response()->json(['data' => ['nonce' => $identity->challenge($account->id)]])->header('Cache-Control', 'no-store');
    }

    public function appleStatus(Request $request, AssociationAppleIdentity $identity)
    {
        $account = $request->user();
        abort_unless($this->hasBeneficiaryAccess($account, User::find($account->user_id)), 403);

        return response()->json(['data' => ['enabled' => $identity->enabled(), 'linked' => $account->apple_subject !== null]])->header('Cache-Control', 'no-store');
    }

    public function appleLogin(Request $request, AppAdminAccess $access, AssociationAppleIdentity $identity)
    {
        abort_unless($identity->enabled(), 503, 'apple_unavailable');
        $data = $request->validate(['code' => 'required|string|max:4096', 'nonce' => 'required|string|size:64']);
        $subject = $identity->credential($data['code'], $data['nonce'], null)['subject'];
        $account = AppAccount::where('apple_subject', $subject)->first();
        $owner = $account ? User::find($account->user_id) : null;
        abort_unless($account && $account->active && ! $owner?->getAttribute('must_change_password')
            && $this->hasBeneficiaryAccess($account, $owner), 403, 'apple_account_not_linked');

        return $this->issue($account, $access, 'association', true, $request->input('device'), $subject);
    }

    public function appleLink(Request $request, AssociationAppleIdentity $identity)
    {
        $account = $request->user();
        abort_unless($identity->enabled(), 503, 'apple_unavailable');
        $this->appleOwner($account, $request);
        $data = $request->validate(['code' => 'required|string|max:4096', 'nonce' => 'required|string|size:64']);
        $tokens = $identity->credential($data['code'], $data['nonce'], $account->id);
        $subject = $tokens['subject'];
        try {
            DB::transaction(function () use ($account, $subject, $tokens): void {
                $current = AppAccount::lockForUpdate()->findOrFail($account->id);
                abort_if($current->apple_subject !== null && $current->apple_subject !== $subject, 409, 'apple_already_linked');
                $current->apple_subject = $subject;
                $current->apple_refresh_token = $tokens['refresh_token'];
                $current->save();
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(409, 'apple_link_conflict');
        }

        return response()->json(['data' => ['linked' => true]]);
    }

    public function appleUnlink(Request $request, AssociationAppleIdentity $identity)
    {
        abort_unless($identity->enabled(), 503, 'apple_unavailable');
        $account = $request->user();
        $this->appleOwner($account, $request);
        DB::transaction(function () use ($account, $identity): void {
            $current = AppAccount::lockForUpdate()->findOrFail($account->id);
            if ($current->apple_refresh_token !== null) {
                $identity->revoke($current->apple_refresh_token);
            }
            $current->apple_subject = null;
            $current->apple_refresh_token = null;
            $current->save();
            $current->tokens()->where('name', 'app-session-apple')
                ->where('id', '!=', $account->currentAccessToken()->id)->delete();
            $current->tokens()->where('name', 'app-session-apple')
                ->whereKey($account->currentAccessToken()->id)->update(['name' => 'app-session']);
        });

        return response()->json(['data' => ['linked' => false]]);
    }

    private function appleOwner(AppAccount $account, Request $request): void
    {
        $data = $request->validate(['password' => 'required|string|max:128']);
        $owner = User::find($account->user_id);
        abort_unless($this->hasBeneficiaryAccess($account, $owner) && in_array('association', $account->areas(), true), 403);
        if ($owner->getAttribute('must_change_password') || $owner->getAttribute('password_enabled') === false
            || ! Hash::check($data['password'], $owner->password)) {
            throw ValidationException::withMessages(['password' => 'reauthentication_required']);
        }
    }

    private function profile(AppAccount $account, AppAdminAccess $access): array
    {
        $areas = $account->areas();
        $owner = $account->user_id ? User::find($account->user_id) : ReligiousAccount::find($account->religious_account_id);
        $roles = $account->user_id ? DB::table('roles')->join('role_user', 'roles.id', '=', 'role_user.role_id')
            ->where('user_id', $account->user_id)->where('user_type', (new User)->getMorphClass())->pluck('name')->all() : [];

        $geography = app(\App\Services\Association\AssociationGeography::class);
        $locationRestricted = $geography->required($account);
        $locationRequired = $locationRestricted && ! $geography->authorized($account, $account->currentAccessToken());
        return ['id' => $account->id, 'name' => $owner?->name, 'areas' => $areas, 'religious_account_id' => $account->religious_account_id,
            'account_type' => count($areas) === 2 ? 'association_and_religious' : ($areas[0] ?? 'none'),
            'beneficiary_access' => $this->hasBeneficiaryAccess($account, $owner) && ! $locationRequired, 'beneficiary_location_required' => $locationRequired, 'beneficiary_location_restricted' => $locationRestricted,
            'roles' => $roles, ...$access->session($account)];
    }

    private function hasBeneficiaryAccess(AppAccount $account, User|ReligiousAccount|null $owner): bool
    {
        if (! $owner instanceof User || ! $owner->telegram_user_id || ! Schema::hasTable('association_deleted_records')) {
            return false;
        }
        try {
            app(AssociationPortal::class)->person($account);

            return true;
        } catch (ModelNotFoundException|HttpException) {
            return false;
        }
    }

    private function issue(AppAccount $account, AppAdminAccess $access, string $provider, bool $religiousSession = true, mixed $device = null, ?string $appleSubject = null)
    {
        $issued = DB::transaction(function () use ($account, $provider, $device, $appleSubject) {
            if ($appleSubject !== null) {
                $account = AppAccount::lockForUpdate()->findOrFail($account->id);
                abort_unless($account->active && $account->apple_subject === $appleSubject, 403, 'apple_account_not_linked');
            }
            $devices = app(\App\Services\Association\AssociationDevices::class);
            $ready = \Illuminate\Support\Facades\Schema::hasTable('association_devices');
            abort_if($ready && DB::table('association_account_policies')->where('account_id', $account->id)->where('app_enabled', false)->exists(), 403, 'application_access_disabled');
            if ($ready && config('association.enforce_devices') && $devices->limit($account) !== null && ! is_array($device)) {
                throw ValidationException::withMessages(['device' => 'يلزم تحديث التطبيق وربط هذا الجهاز قبل تسجيل الدخول.']);
            }
            $issued = $account->createToken($appleSubject === null ? 'app-session' : 'app-session-apple', app(AppSessionProof::class)->abilities($account, $provider), now()->addDays(30));
            if ($ready && is_array($device)) { $devices->register($account, $issued->accessToken, $device); }

            return $issued;
        });
        $data = ['account' => $this->profile($account, $access), 'token' => $issued->plainTextToken];
        if ($religiousSession && $account->religious_enabled && $account->religious_account_id) {
            $religious = ReligiousAccount::findOrFail($account->religious_account_id);
            $data['religious_session'] = ['account' => ReligiousIdentityController::account($religious),
                'token' => $religious->createToken('religious-app', ['quran:sync'], now()->addDays(90))->plainTextToken];
        }

        return response()->json(['data' => $data]);
    }

    public function current(Request $request, AppAdminAccess $access)
    {
        return response()->json(['data' => $this->profile($request->user(), $access)]);
    }

    public function verifyAssociationLocation(Request $request, AppAdminAccess $access, \App\Services\Association\AssociationGeography $geography)
    {
        $account = $request->user();
        $geography->verify($account, $account->currentAccessToken(), $request->all());
        return response()->json(['data' => $this->profile($account, $access)]);
    }

    public function link(Request $request, AppAdminAccess $access, GoogleIdentity $google, \App\Services\Religious\FacebookIdentity $facebook)
    {
        $data = $request->validate(['provider' => 'required|in:association,religious', 'email' => 'required|email|max:255',
            'password' => 'required|string|max:128', 'current_password' => 'nullable|string|max:128', 'current_id_token' => 'nullable|string|max:10000',
            'current_facebook_token' => 'nullable|string|max:10000', 'current_facebook_nonce' => 'nullable|string|size:64']);
        $account = $request->user();
        abort_unless(count($account->areas()) === 1 && ! in_array($data['provider'], $account->areas(), true), 409, 'already_linked');
        $source = $account->areas()[0];
        $owner = $source === 'association' ? User::findOrFail($account->user_id) : ReligiousAccount::findOrFail($account->religious_account_id);
        $verified = $owner->getAttribute('password_enabled') !== false && Hash::check($data['current_password'] ?? '', $owner->password);
        if (! $verified && $owner instanceof ReligiousAccount && ! empty($data['current_id_token'])) {
            $claims = $google->verify($data['current_id_token']);
            $verified = $owner->google_subject !== null && $owner->google_subject === $claims['sub'] && ($claims['iat'] ?? 0) >= time() - 300;
        }
        if (! $verified && $owner instanceof ReligiousAccount && ! empty($data['current_facebook_token'])) {
            $claims = $facebook->verify($data['current_facebook_token'], fresh: true, nonce: $data['current_facebook_nonce'] ?? null);
            $verified = $owner->facebook_subject !== null && $owner->facebook_subject === $claims['sub'];
        }
        if (! $verified) {
            throw ValidationException::withMessages(['current_password' => 'reauthentication_required']);
        }
        $class = $data['provider'] === 'association' ? User::class : ReligiousAccount::class;
        $target = $class::where('email', mb_strtolower(trim($data['email'])))->first();
        if (! $target || $target->getAttribute('password_enabled') === false || ! Hash::check($data['password'], $target->password) || $target->getAttribute('deleted_by')) {
            throw ValidationException::withMessages(['email' => 'invalid_credentials']);
        }
        $field = $data['provider'] === 'association' ? 'user_id' : 'religious_account_id';
        $other = AppAccount::firstOrCreate([$field => $target->id], ['association_enabled' => $field === 'user_id', 'religious_enabled' => $field === 'religious_account_id']);
        $primary = DB::transaction(function () use ($account, $other, $access) {
            $locked = AppAccount::whereIn('id', [$account->id, $other->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $first = $locked[$account->id];
            $second = $locked[$other->id];
            abort_unless($first->active && $second->active && count($first->areas()) === 1 && count($second->areas()) === 1 && $first->areas() !== $second->areas(), 409, 'identity_link_conflict');
            // Retain the association aggregate and its existing grant; the other
            // aggregate has no staff identity and cannot contribute admin grants.
            $primary = $first->user_id ? $first : $second;
            $secondary = $first->user_id ? $second : $first;
            $religiousId = $secondary->religious_account_id;
            $secondary->update(['religious_account_id' => null, 'religious_enabled' => false, 'active' => false]);
            $primary->update(['religious_account_id' => $religiousId, 'religious_enabled' => true]);
            $primary->tokens()->delete();
            $secondary->tokens()->delete();
            $access->audit($primary->id, 'identity.linked_with_reauthentication', (string) $primary->id,
                ['previous_aggregate' => $secondary->id, 'religious_account_id' => $religiousId]);

            return $primary;
        });

        return $this->issue($primary, $access, $source, device: $request->input('device'));
    }

    public function admin(Request $request, AppAdminAccess $access)
    {
        $account = $request->user();
        $access->require($account);
        $name = 'app-admin:'.$account->currentAccessToken()->id;
        // Repeated exchanges replace the previous child, not all device sessions.
        $account->tokens()->where('name', $name)->delete();
        $expires = now()->addMinutes(config('haq_app.admin_minutes'));

        return response()->json(['data' => ['token' => $account->createToken($name, ['app:admin'], $expires)->plainTextToken,
            'expires_at' => $expires->toIso8601String(), ...$access->session($account)]]);
    }

    public function logout(Request $request)
    {
        $account = $request->user();
        app(\App\Services\Association\AssociationDevices::class)->logout($account, $account->currentAccessToken());
        $account->tokens()->where('name', 'app-admin:'.$account->currentAccessToken()->id)->delete();
        $account->currentAccessToken()->delete();

        return response()->json(['data' => ['logged_out' => true]]);
    }
}
