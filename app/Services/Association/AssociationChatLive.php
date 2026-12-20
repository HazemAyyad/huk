<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use Illuminate\Support\Facades\Log;
use Pusher\Pusher;

final class AssociationChatLive
{
    public function configuration(AppAccount $account): array
    {
        if (! $this->enabled()) {
            return ['enabled' => false];
        }

        return [
            'enabled' => true,
            'key' => config('association.chat_live.key'),
            'cluster' => config('association.chat_live.cluster'),
            'channel' => $this->channel($account->id),
        ];
    }

    public function authorize(AppAccount $account, string $socketId, string $channel): array
    {
        abort_unless($this->enabled(), 404);
        abort_unless($channel === $this->channel($account->id), 403);

        return json_decode($this->client()->authorizeChannel($channel, $socketId), true, 512, JSON_THROW_ON_ERROR);
    }

    public function changed(array $accounts): void
    {
        if (! $this->enabled() || $accounts === []) {
            return;
        }

        try {
            $pusher = $this->client();
            foreach (array_chunk(array_unique($accounts), 100) as $ids) {
                $pusher->trigger(array_map($this->channel(...), $ids), 'chat.changed', ['refresh' => true]);
            }
        } catch (\Throwable $error) {
            Log::notice('Association chat live delivery unavailable', ['exception_type' => $error::class]);
        }
    }

    private function enabled(): bool
    {
        return (bool) config('association.chat_live.enabled') &&
            filled(config('association.chat_live.app_id')) &&
            filled(config('association.chat_live.key')) &&
            filled(config('association.chat_live.secret')) &&
            preg_match('/^[a-z0-9]+$/', (string) config('association.chat_live.cluster')) === 1;
    }

    private function channel(int $account): string
    {
        return 'private-hak-chat-'.$account;
    }

    private function client(): Pusher
    {
        return new Pusher(
            config('association.chat_live.key'),
            config('association.chat_live.secret'),
            config('association.chat_live.app_id'),
            ['cluster' => config('association.chat_live.cluster'), 'useTLS' => true, 'timeout' => 2],
        );
    }
}
