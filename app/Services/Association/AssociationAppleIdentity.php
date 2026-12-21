<?php

namespace App\Services\Association;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class AssociationAppleIdentity
{
    public function enabled(): bool
    {
        return config('haq_app.enabled') && trim((string) config('haq_app.apple_client_id')) !== ''
            && trim((string) config('haq_app.apple_client_secret')) !== ''
            && Schema::hasTable('app_apple_challenges');
    }

    private function exchange(string $code): array
    {
        $result = Http::asForm()->acceptJson()->connectTimeout(3)->timeout(8)
            ->post('https://appleid.apple.com/auth/token', [
                'client_id' => config('haq_app.apple_client_id'),
                'client_secret' => config('haq_app.apple_client_secret'),
                'code' => $code,
                'grant_type' => 'authorization_code',
            ]);
        abort_unless($result->successful(), $result->serverError() ? 503 : 422, 'apple_code_exchange_failed');
        $tokens = $result->json();
        abort_unless(is_string($tokens['id_token'] ?? null) && is_string($tokens['refresh_token'] ?? null), 503, 'apple_code_exchange_failed');

        return $tokens;
    }

    public function revoke(string $token): void
    {
        $result = Http::asForm()->connectTimeout(3)->timeout(8)->post('https://appleid.apple.com/auth/revoke', [
            'client_id' => config('haq_app.apple_client_id'),
            'client_secret' => config('haq_app.apple_client_secret'),
            'token' => $token,
            'token_type_hint' => 'refresh_token',
        ]);
        abort_unless($result->successful(), 503, 'apple_revoke_failed');
    }

    public function challenge(?int $account): string
    {
        abort_unless($this->enabled(), 503, 'apple_unavailable');
        $nonce = bin2hex(random_bytes(32));
        DB::table('app_apple_challenges')->where('expires_at', '<=', now())->delete();
        DB::table('app_apple_challenges')->insert([
            'nonce_hash' => hash('sha256', $nonce),
            'account_id' => $account,
            'expires_at' => now()->addMinutes(5),
        ]);

        return $nonce;
    }

    public function credential(string $code, string $nonce, ?int $account): array
    {
        abort_unless($this->enabled(), 503, 'apple_unavailable');
        $challenge = DB::table('app_apple_challenges')
            ->where('nonce_hash', hash('sha256', $nonce))
            ->where('expires_at', '>', now());
        $account === null ? $challenge->whereNull('account_id') : $challenge->where('account_id', $account);
        abort_unless($challenge->exists(), 422, 'apple_challenge_expired');
        $tokens = $this->exchange($code);

        $keys = Cache::remember('app-apple-public-keys', 300, fn () =>
            Http::acceptJson()->connectTimeout(3)->timeout(6)->get('https://appleid.apple.com/auth/keys')->throw()->json());
        try {
            $claims = JWT::decode($tokens['id_token'], JWK::parseKeySet($keys, 'RS256'));
        } catch (\UnexpectedValueException|\InvalidArgumentException|\DomainException) {
            abort(422, 'apple_invalid_identity');
        }
        abort_unless(
            ($claims->iss ?? null) === 'https://appleid.apple.com'
            && ($claims->aud ?? null) === config('haq_app.apple_client_id')
            && is_int($claims->exp ?? null) && $claims->exp > time()
            && is_int($claims->iat ?? null) && $claims->iat <= time() + 30 && $claims->iat >= time() - 300
            && is_string($claims->nonce ?? null) && hash_equals($nonce, $claims->nonce)
            && is_string($claims->sub ?? null) && $claims->sub !== '' && strlen($claims->sub) <= 255,
            422,
            'apple_invalid_identity',
        );
        abort_unless($challenge->delete() === 1, 422, 'apple_challenge_expired');

        return ['subject' => $claims->sub, 'refresh_token' => $tokens['refresh_token']];
    }
}
