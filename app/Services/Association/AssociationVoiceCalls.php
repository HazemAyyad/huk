<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AssociationVoiceCalls
{
    public function __construct(
        private AssociationConversations $conversations,
        private AssociationAccess $access,
        private AssociationOperations $operations,
    ) {}

    public function start(AppAccount $account, int $threadId, array $input): array
    {
        $this->checkEnabled($account);

        return $this->operations->run($account, "voice.$threadId.start", $input, function () use ($account, $threadId): array {
            $thread = DB::table('association_threads')->where('id', $threadId)->lockForUpdate()->first() ?? abort(404);
            abort_unless(in_array($thread->kind, ['direct', 'group'], true) && $this->conversations->canSend($account, $thread), 403);
            if ((int) $thread->owner_account_id !== $account->id) {
                $this->access->require($account, 'calls', 'start');
            }

            $peers = AppAccount::where('active', true)->where('id', '!=', $account->id)
                ->whereIn('id', DB::table('association_thread_members')->where('thread_id', $threadId)
                    ->where('active', true)->select('account_id'))->get()
                ->filter(fn (AppAccount $peer) => self::enabledFor($peer->id) && $this->conversations->canSend($peer, $thread))->pluck('id')->all();
            abort_if($peers === [], 409, 'voice_no_available_participants');
            $this->expire($threadId);
            abort_if(DB::table('association_calls')->where('thread_id', $threadId)->whereIn('status', ['ringing', 'active'])->exists(), 409, 'voice_call_in_progress');

            $id = (string) Str::uuid();
            $now = now();
            DB::table('association_calls')->insert(['id' => $id, 'thread_id' => $threadId, 'caller_id' => $account->id,
                'callee_id' => $peers[0], 'status' => 'ringing', 'room' => 'hak-'.$id, 'ringing_at' => $now,
                'created_at' => $now, 'updated_at' => $now]);
            foreach ([$account->id, ...$peers] as $idOfAccount) {
                DB::table('association_call_participants')->insert(['call_id' => $id, 'account_id' => $idOfAccount,
                    'status' => $idOfAccount === $account->id ? 'caller' : 'invited', 'created_at' => $now, 'updated_at' => $now]);
            }

            DB::afterCommit(function () use ($account, $peers, $id, $threadId): void {
                app(AssociationChatLive::class)->changed([$account->id, ...$peers]);
                app(AssociationPush::class)->ringVoiceCall($id, $threadId, $peers);
            });
            return $this->show($account, $id);
        }, fn (array $result) => $this->show($account, $result['id']));
    }

    public function show(AppAccount $account, string $id): array
    {
        $this->checkEnabled($account);
        [$call, $participant] = $this->participant($account, $id);
        return ['id' => $call->id, 'thread_id' => $call->thread_id, 'status' => $call->status,
            'participant_status' => $participant->status, 'caller_id' => $call->caller_id,
            'ringing_confirmed' => DB::table('association_call_participants')->where('call_id', $id)->where('status', 'ringing')->exists(),
            'answered_at' => $call->answered_at ? \Illuminate\Support\Carbon::parse($call->answered_at)->toIso8601String() : null,
            'duration_seconds' => (int) $call->duration_seconds,
            'ring_expires_at' => \Illuminate\Support\Carbon::parse($call->ringing_at)
                ->addSeconds((int) config('association.call_ring_seconds'))->toIso8601String()];
    }

    public function media(AppAccount $account, string $id): array
    {
        $this->checkEnabled($account);
        [$call, $participant] = $this->participant($account, $id);
        $thread = DB::table('association_threads')->where('id', $call->thread_id)->first() ?? abort(404);
        abort_unless($this->conversations->canSend($account, $thread), 403);
        abort_unless($call->status === 'active' && in_array($participant->status, ['caller', 'accepted'], true), 409, 'voice_not_accepted');
        $appId = (string) config('association.voice.agora_app_id');
        $certificate = (string) config('association.voice.agora_certificate');
        abort_unless(ctype_xdigit($appId) && strlen($appId) === 32 && ctype_xdigit($certificate) && strlen($certificate) === 32, 503, 'voice_provider_unavailable');

        $lifetime = 900;
        $uid = (int) $account->id;
        $token = \Ecoleplus\Agora\Token\RtcTokenBuilder2::buildTokenWithUid(
            $appId, $certificate, $call->room, $uid,
            \Ecoleplus\Agora\Token\RtcTokenBuilder2::ROLE_PUBLISHER, $lifetime, $lifetime,
        );
        abort_if($token === '', 503, 'voice_token_unavailable');

        return ['app_id' => $appId, 'channel' => $call->room, 'uid' => $uid, 'token' => $token, 'expires_in' => $lifetime];
    }

    public function respond(AppAccount $account, string $id, string $action): array
    {
        $this->checkEnabled($account);

        return DB::transaction(function () use ($account, $id, $action): array {
            [$call, $participant] = $this->participant($account, $id, true);
            if (! in_array($call->status, ['ringing', 'active'], true)) {
                return $this->show($account, $id);
            }

            $caller = (int) $call->caller_id === $account->id;
            $states = DB::table('association_call_participants')->where('call_id', $id);
            $mine = (clone $states)->where('account_id', $account->id);
            $now = now();
            $values = [];
            if ($action === 'ring') {
                abort_if($caller, 409);
                if ($participant->status !== 'invited') {
                    return $this->show($account, $id);
                }
                $mine->update(['status' => 'ringing', 'updated_at' => $now]);
            } elseif ($action === 'accept') {
                abort_unless(! $caller && in_array($participant->status, ['invited', 'ringing', 'accepted'], true), 409);
                $mine->update(['status' => 'accepted', 'updated_at' => $now]);
                if ($call->status === 'ringing') {
                    $values = ['status' => 'active', 'answered_at' => $now];
                }
            } elseif ($action === 'reject') {
                abort_unless(! $caller && in_array($participant->status, ['invited', 'ringing', 'rejected'], true), 409);
                $mine->update(['status' => 'rejected', 'updated_at' => $now]);
                if ($call->status === 'ringing' && ! (clone $states)->whereIn('status', ['invited', 'ringing'])->exists()) {
                    $values = ['status' => 'rejected', 'ended_at' => $now];
                }
            } else {
                abort_unless($caller || in_array($participant->status, ['accepted', 'left'], true), 409);
                $mine->update(['status' => 'left', 'updated_at' => $now]);
                if ($caller || ! (clone $states)->where('status', 'accepted')->exists()) {
                    $values = ['status' => 'ended', 'ended_at' => $now, 'duration_seconds' => $call->answered_at
                        ? (int) \Illuminate\Support\Carbon::parse($call->answered_at)->diffInSeconds($now) : 0];
                }
            }
            $participants = (clone $states)->pluck('account_id')->all();
            DB::afterCommit(fn () => app(AssociationChatLive::class)->changed($participants));
            if ($values !== []) {
                DB::table('association_calls')->where('id', $id)->update([...$values, 'updated_at' => $now]);
            }

            return $this->show($account, $id);
        }, 3);
    }

    private function participant(AppAccount $account, string $id, bool $lock = false): array
    {
        $calls = DB::table('association_calls')->where('id', $id);
        $call = $calls->first() ?? abort(404);
        abort_unless($call->thread_id && $this->conversations->canRead($account, $call->thread_id), 404);
        $participant = DB::table('association_call_participants')->where('call_id', $id)
            ->where('account_id', $account->id)->first() ?? abort(404);
        $this->expire($call->thread_id);
        if ($lock) {
            $call = $calls->lockForUpdate()->first() ?? abort(404);
            $participant = DB::table('association_call_participants')->where('call_id', $id)
                ->where('account_id', $account->id)->lockForUpdate()->first() ?? abort(404);
        } else {
            $call = $calls->first() ?? abort(404);
        }

        return [$call, $participant];
    }

    private function expire(int $threadId): void
    {
        DB::table('association_calls')->where('thread_id', $threadId)->where('status', 'ringing')
            ->where('ringing_at', '<=', now()->subSeconds((int) config('association.call_ring_seconds')))
            ->update(['status' => 'missed', 'ended_at' => now(), 'updated_at' => now()]);
    }

    public static function enabledFor(int $account): bool
    {
        $testAccounts = config('association.voice.test_accounts', []);
        return (bool) config('association.voice.enabled') &&
            ($testAccounts === [] || in_array($account, $testAccounts, true));
    }

    private function checkEnabled(AppAccount $account): void
    {
        abort_unless(self::enabledFor($account->id), 404);
    }
}
