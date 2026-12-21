<?php

namespace Tests\Feature;

use App\Models\AppAccount;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AssociationTestCase;

final class AssociationAppleSignInTest extends AssociationTestCase
{
    public function test_link_login_replay_conflict_and_unlink_use_the_existing_beneficiary_account(): void
    {
        (require database_path('migrations/2026_12_21_190000_add_app_apple_sign_in.php'))->up();
        config([
            'haq_app.apple_client_id' => 'test.haq',
            'haq_app.apple_client_secret' => 'fixture',
        ]);
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $bundledConfig = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (PHP_OS_FAMILY === 'Windows' && is_file($bundledConfig)) {
            $options['config'] = $bundledConfig;
        }
        $key = openssl_pkey_new($options);
        $this->assertNotFalse($key);
        $public = openssl_pkey_get_details($key)['rsa'];
        $idToken = '';
        Http::preventStrayRequests();
        Http::fake([
            'appleid.apple.com/auth/keys' => Http::response(['keys' => [[
                'kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'fixture',
                'n' => JWT::urlsafeB64Encode($public['n']), 'e' => JWT::urlsafeB64Encode($public['e']),
            ]]]),
            'appleid.apple.com/auth/token' => function () use (&$idToken) {
                return Http::response(['id_token' => $idToken, 'refresh_token' => 'fixture-refresh']);
            },
            'appleid.apple.com/auth/revoke' => Http::response(),
        ]);
        $account = $this->makeBeneficiary('111111111');
        $other = $this->makeBeneficiary('222222222');
        $password = ['password' => 'fixture-password'];
        $issue = fn (AppAccount $owner) => $this->withToken($this->personal($owner))
            ->postJson('/api/v2/account/apple/link-challenge', $password)->assertOk()->json('data.nonce');
        $sign = fn (string $nonce) => JWT::encode([
            'iss' => 'https://appleid.apple.com', 'aud' => 'test.haq', 'sub' => 'fixture-subject',
            'nonce' => $nonce, 'iat' => time(), 'exp' => time() + 300,
        ], $key, 'RS256', 'fixture');
        $link = '/api/v2/account/apple/link';
        $this->withToken($this->personal($account))->postJson('/api/v2/account/apple/link-challenge', ['password' => 'wrong'])->assertUnprocessable();
        $nonce = $issue($account);
        $idToken = $sign($nonce);
        $data = [...$password, 'code' => 'fixture-code', 'nonce' => $nonce];
        $this->withToken($this->personal($other))->postJson($link, $data)
            ->assertUnprocessable()->assertJsonPath('message', 'apple_challenge_expired');
        $this->withToken($this->personal($account));
        $this->postJson($link, $data)->assertOk()->assertJsonPath('data.linked', true);
        $this->postJson($link, $data)->assertUnprocessable()->assertJsonPath('message', 'apple_challenge_expired');
        $this->assertNotSame('fixture-refresh', DB::table('app_accounts')->where('id', $account->id)->value('apple_refresh_token'));

        $nonce = $issue($other);
        $idToken = $sign($nonce);
        $this->postJson($link, [...$data, 'nonce' => $nonce])->assertConflict();
        $nonce = $this->postJson('/api/v2/account/apple/challenge')->assertOk()->json('data.nonce');
        $idToken = $sign($nonce);
        $session = $this->postJson('/api/v2/account/apple/login', ['code' => 'fixture-code', 'nonce' => $nonce])
            ->assertOk()->assertJsonPath('data.account.id', $account->id)->json('data.token');
        $this->withToken($this->personal($account))->deleteJson('/api/v2/account/apple', $password)->assertOk()->assertJsonPath('data.linked', false);
        $this->withToken($session)->getJson('/api/v2/account/session')->assertUnauthorized();
    }

    private function makeBeneficiary(string $id): AppAccount
    {
        $person = $this->beneficiary($this->category(), $id);
        $user = User::create([
            'name' => 'Beneficiary', 'email' => $id.'@example.test',
            'password' => 'fixture-password', 'telegram_user_id' => $person,
        ]);

        return AppAccount::create(['user_id' => $user->id, 'association_enabled' => true]);
    }
}
