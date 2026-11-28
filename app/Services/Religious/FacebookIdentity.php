<?php

namespace App\Services\Religious;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Firebase\JWT\JWT;
use Firebase\JWT\JWK;
use Illuminate\Validation\ValidationException;

final class FacebookIdentity
{
    public function verify(string $token, bool $fresh = false, ?string $nonce = null): array
    {
        $app = (string) config('religious_account.facebook_app_id');
        $secret = (string) config('religious_account.facebook_app_secret');
        abort_unless($app !== '' && $secret !== '', 503, 'Facebook غير مفعّل حاليًا');
        $base = 'https://graph.facebook.com/'.config('religious_account.facebook_graph_version', 'v24.0');
        try {
            if ($nonce !== null) {
                $keys = Cache::remember('religious.facebook.jwks', 3600, fn () =>
                    Http::connectTimeout(5)->timeout(12)->withOptions(['allow_redirects' => false])
                        ->get('https://www.facebook.com/.well-known/oauth/openid/jwks/')->throw()->json());
                $claims = (array) JWT::decode($token, JWK::parseKeySet($keys, 'RS256'));
                if (($claims['iss'] ?? '') !== 'https://www.facebook.com' || (string) ($claims['aud'] ?? '') !== $app ||
                    ($claims['exp'] ?? 0) <= time() || ($claims['iat'] ?? PHP_INT_MAX) > time() + 60 ||
                    ($fresh && ($claims['iat'] ?? 0) < time() - 300) ||
                    ! hash_equals($nonce, (string) ($claims['nonce'] ?? '')) ||
                    ! preg_match('/^[0-9]{1,255}$/D', (string) ($claims['sub'] ?? ''))) {
                    throw new \UnexpectedValueException('Invalid limited identity');
                }
                // A server challenge is used once, including for linking and deletion.
                $key = 'religious.facebook.nonce.'.hash('sha256', $nonce);
                $accepted = Cache::lock($key.'.lock', 5)->block(2, fn () => Cache::pull($key));
                if ($accepted !== true) {
                    throw new \UnexpectedValueException('Expired or replayed nonce');
                }

                return ['sub' => (string) $claims['sub'], 'name' => mb_substr($claims['name'] ?? '', 0, 100),
                    'email' => filter_var($claims['email'] ?? '', FILTER_VALIDATE_EMAIL) ? mb_strtolower($claims['email']) : null,
                    'picture' => $claims['picture'] ?? null];
            }
            $debug = Http::connectTimeout(5)->timeout(12)->withOptions(['allow_redirects' => false])
                ->withToken($app.'|'.$secret)->get($base.'/debug_token', ['input_token' => $token])->throw()->json('data');
            if (! is_array($debug) || ($debug['is_valid'] ?? false) !== true ||
                (string) ($debug['app_id'] ?? '') !== $app || ($debug['expires_at'] ?? 0) <= time() ||
                ($debug['data_access_expires_at'] ?? PHP_INT_MAX) <= time() ||
                ! is_string($debug['user_id'] ?? null) || ! preg_match('/^[0-9]{1,255}$/D', $debug['user_id']) ||
                ($fresh && (($debug['issued_at'] ?? 0) < time() - 300))) {
                throw new \UnexpectedValueException('Invalid Facebook identity');
            }
            $profile = Http::connectTimeout(5)->timeout(12)->withOptions(['allow_redirects' => false])
                ->withToken($token)->get($base.'/me', ['fields' => 'id,name,email,picture.type(large)',
                    'appsecret_proof' => hash_hmac('sha256', $token, $secret)])->throw()->json();
            if ((string) ($profile['id'] ?? '') !== $debug['user_id']) {
                throw new \UnexpectedValueException('Facebook subject mismatch');
            }

            return ['sub' => $debug['user_id'], 'name' => mb_substr($profile['name'] ?? '', 0, 100),
                'email' => filter_var($profile['email'] ?? '', FILTER_VALIDATE_EMAIL) ? mb_strtolower($profile['email']) : null,
                'picture' => empty($profile['picture']['data']['is_silhouette']) ? ($profile['picture']['data']['url'] ?? null) : null];
        } catch (\Throwable) {
            // Never include upstream URLs, tokens or response bodies in errors.
            throw ValidationException::withMessages(['access_token' => 'تعذّر التحقق من هوية Facebook؛ أعد تسجيل الدخول']);
        }
    }
}
