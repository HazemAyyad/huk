<?php

namespace Tests\Feature;

use App\Models\ReligiousAccount;
use App\Services\Religious\FacebookIdentity;
use Firebase\JWT\JWT;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ReligiousFacebookPhotoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'facebook_photo_test', 'database.connections.facebook_photo_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ], 'religious_account.facebook_app_id' => '123', 'religious_account.facebook_app_secret' => 'test-secret',
            'religious_account.facebook_graph_version' => 'v24.0', 'cache.default' => 'array']);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['2026_10_13_120000_create_religious_accounts_and_quran_sync', '2026_01_12_150326_create_personal_access_tokens_table',
            '2026_10_26_120000_extend_religious_account_identity', '2026_11_26_140000_add_religious_profile_photo_and_facebook'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        Http::preventStrayRequests();
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        DB::purge('facebook_photo_test');
        parent::tearDown();
    }

    private function graph(array $debug = [], array $profile = []): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/v24.0/debug_token*' => Http::response(['data' => array_replace([
                'is_valid' => true, 'app_id' => '123', 'user_id' => '42', 'expires_at' => time() + 3600,
                'issued_at' => time(), 'data_access_expires_at' => time() + 86400,
            ], $debug)]),
            'graph.facebook.com/v24.0/me*' => Http::response(array_replace([
                'id' => '42', 'name' => 'قارئ', 'email' => 'reader@example.test',
            ], $profile)),
        ]);
    }

    public function test_facebook_can_register_and_return_without_a_public_username(): void
    {
        $this->graph();
        $result = $this->postJson('/api/v1/religious/account/facebook', ['access_token' => 'test-token'])
            ->assertOk()->assertJsonPath('data.account.username', null)
            ->assertJsonPath('data.account.name', 'قارئ')
            ->assertJsonPath('data.account.password_enabled', false);
        $id = $result->json('data.account.id');
        $this->postJson('/api/v1/religious/account/facebook', ['access_token' => 'test-token'])
            ->assertOk()->assertJsonPath('data.account.id', $id)->assertJsonPath('data.account.username', null);
        $this->assertSame(1, ReligiousAccount::count());
    }

    public function test_facebook_login_imports_the_verified_profile_picture(): void
    {
        $url = 'https://platform-lookaside.fbsbx.com/platform/profilepic/';
        $this->graph(profile: ['picture' => ['data' => ['url' => $url, 'is_silhouette' => false]]]);
        Http::fake([$url => Http::response(UploadedFile::fake()->image('avatar.png', 100, 100)->getContent(), 200)]);
        $this->postJson('/api/v1/religious/account/facebook', ['access_token' => 'test-token'])
            ->assertOk()->assertJsonPath('data.account.name', 'قارئ');
        $user = ReligiousAccount::firstOrFail();
        $this->assertNotNull($user->profile_photo_path);
        Storage::disk('public')->assertExists($user->profile_photo_path);
    }

    public function test_classic_login_requires_matching_app_subject_and_nonexpired_token(): void
    {
        foreach ([['is_valid' => false], ['app_id' => 'wrong-app'], ['expires_at' => time() - 1], ['user_id' => '43']] as $invalid) {
            $this->graph($invalid);
            $this->postJson('/api/v1/religious/account/facebook', ['access_token' => 'test-token', 'username' => 'reader123'])->assertUnprocessable();
        }
        $this->assertSame(0, ReligiousAccount::count());
        $this->graph();
        $response = $this->postJson('/api/v1/religious/account/facebook', ['access_token' => 'test-token', 'username' => 'reader123'])
            ->assertOk()->assertJsonPath('data.account.facebook_linked', true)->assertJsonPath('data.account.password_enabled', false);
        $this->assertArrayNotHasKey('facebook_subject', $response->json('data.account'));
        $this->assertSame(1, ReligiousAccount::count());
    }

    public function test_matching_email_never_automatically_links_or_takes_over_existing_account(): void
    {
        $owner = ReligiousAccount::create(['name' => 'Existing', 'email' => 'reader@example.test', 'password' => 'test-password']);
        $this->graph();
        $this->postJson('/api/v1/religious/account/facebook', ['access_token' => 'test-token', 'username' => 'reader123'])->assertUnprocessable();
        $this->assertNull($owner->fresh()->facebook_subject);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        Sanctum::actingAs($owner, ['quran:sync']);
        $this->postJson('/api/v1/religious/account/facebook/link', ['access_token' => 'test-token'])
            ->assertOk()->assertJsonPath('data.facebook_linked', true);
    }

    public function test_limited_login_checks_signature_audience_nonce_and_rejects_replay(): void
    {
        $key = \phpseclib3\Crypt\RSA::createKey(2048);
        $public = json_decode($key->getPublicKey()->toString('JWK'), true)['keys'][0];
        Http::fake(['www.facebook.com/.well-known/oauth/openid/jwks/' => Http::response([
            'keys' => [[...$public, 'kid' => 'facebook-test-key', 'alg' => 'RS256']],
        ])]);
        $nonce = $this->postJson('/api/v1/religious/account/facebook/nonce')->assertOk()->json('data.nonce');
        $claims = ['iss' => 'https://www.facebook.com', 'aud' => '123', 'sub' => '42', 'nonce' => $nonce,
            'iat' => time(), 'exp' => time() + 300, 'name' => 'Test', 'email' => 'limited@example.test'];
        $jwt = fn ($data) => JWT::encode($data, $key->toString('PKCS8'), 'RS256', 'facebook-test-key');
        foreach ([['aud' => 'other'], ['nonce' => str_repeat('a', 64)], ['iss' => 'https://attacker.test']] as $invalid) {
            try {
                app(FacebookIdentity::class)->verify($jwt(array_replace($claims, $invalid)), nonce: $nonce);
                $this->fail('Invalid limited identity was accepted');
            } catch (ValidationException) { $this->assertSame(0, ReligiousAccount::count()); }
        }
        $request = ['access_token' => $jwt($claims), 'nonce' => $nonce, 'username' => 'limited123'];
        $this->postJson('/api/v1/religious/account/facebook', $request)->assertOk();
        $this->postJson('/api/v1/religious/account/facebook', $request)->assertUnprocessable();
        $this->assertSame(1, ReligiousAccount::count());
    }

    public function test_photo_upload_is_authenticated_validated_and_replacement_removes_only_previous_photo(): void
    {
        $this->postJson('/api/v1/religious/account/profile/photo')->assertUnauthorized();
        $owner = ReligiousAccount::create(['name' => 'Reader', 'email' => 'photo@example.test', 'password' => 'test-password']);
        Sanctum::actingAs($owner, ['quran:sync']);
        $this->postJson('/api/v1/religious/account/profile/photo', ['photo' => UploadedFile::fake()->create('bad.php', 1, 'application/x-php')])->assertUnprocessable();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF9sAAAAASUVORK5CYII=');
        $upload = fn () => UploadedFile::fake()->createWithContent('photo.png', $png);
        $this->postJson('/api/v1/religious/account/profile/photo', ['photo' => $upload()])->assertOk();
        $first = $owner->fresh()->profile_photo_path;
        Storage::disk('public')->assertExists($first);
        Storage::disk('public')->put('unrelated.png', $png);
        $this->postJson('/api/v1/religious/account/profile/photo', ['photo' => $upload()])->assertOk();
        Storage::disk('public')->assertMissing($first);
        $this->deleteJson('/api/v1/religious/account/profile/photo')->assertOk()->assertJsonPath('data.photo_url', null);
        Storage::disk('public')->assertExists('unrelated.png');
    }
}
