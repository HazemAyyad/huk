<?php

namespace Tests\Feature;

use App\Models\ReligiousAccount;
use App\Services\Religious\SocialProfilePhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class ReligiousSocialPhotoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'social_photo_test', 'database.connections.social_photo_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['2026_10_13_120000_create_religious_accounts_and_quran_sync',
            '2026_10_26_120000_extend_religious_account_identity', '2026_11_26_140000_add_religious_profile_photo_and_facebook'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        Storage::fake('public');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::purge('social_photo_test');
        parent::tearDown();
    }

    private function owner(): ReligiousAccount
    {
        return ReligiousAccount::create(['name' => 'قارئ', 'email' => 'photo@example.test', 'password' => 'test-password']);
    }

    public function test_verified_provider_avatars_are_stored_locally_as_bounded_jpeg_images(): void
    {
        foreach ([['google', 'https://lh3.googleusercontent.com/a/avatar'],
            ['facebook', 'https://platform-lookaside.fbsbx.com/platform/profilepic/']] as [$provider, $url]) {
            $user = $this->owner();
            $bytes = UploadedFile::fake()->image('avatar.png', 800, 600)->getContent();
            Http::fake([$url => Http::response($bytes, 200, ['Content-Type' => 'image/png'])]);
            app(SocialProfilePhoto::class)->import($user, $url, $provider);
            $this->assertNotNull($user->profile_photo_path);
            $this->assertMatchesRegularExpression('~^religious-profile/[a-zA-Z0-9]{40}\.jpg$~', $user->profile_photo_path);
            $image = Storage::disk('public')->get($user->profile_photo_path);
            $info = getimagesizefromstring($image);
            $this->assertSame(IMAGETYPE_JPEG, $info[2]);
            $this->assertSame(512, max($info[0], $info[1]));
            $this->assertSame('قارئ', $user->name);
            $user->delete();
        }
    }

    public function test_a_user_upload_is_preserved_without_downloading_another_avatar(): void
    {
        $user = $this->owner();
        $user->forceFill(['profile_photo_path' => 'religious-profile/manual.jpg'])->save();
        Http::fake();
        app(SocialProfilePhoto::class)->import($user, 'https://lh3.googleusercontent.com/a/avatar', 'google');
        $this->assertSame('religious-profile/manual.jpg', $user->fresh()->profile_photo_path);
        Http::assertNothingSent();
    }

    public function test_nonprovider_urls_and_nonimage_or_failed_responses_are_ignored(): void
    {
        $user = $this->owner();
        Http::fake();
        foreach (['http://lh3.googleusercontent.com/a', 'https://127.0.0.1/a', 'https://lh3.googleusercontent.com.evil.test/a',
            'https://evil.test@lh3.googleusercontent.com/a', 'https://lh3.googleusercontent.com:8080/a'] as $url) {
            app(SocialProfilePhoto::class)->import($user, $url, 'google');
        }
        Http::assertNothingSent();
        $url = 'https://lh3.googleusercontent.com/a/avatar';
        foreach ([Http::response('not an image', 200), Http::response('', 302, ['Location' => 'https://127.0.0.1/a']),
            Http::response('', 503), Http::response('', 200, ['Content-Length' => '2097153'])] as $response) {
            Http::fake([$url => $response]);
            app(SocialProfilePhoto::class)->import($user, $url, 'google');
            $this->assertNull($user->fresh()->profile_photo_path);
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_an_upload_completed_during_download_wins_and_import_leaves_no_orphan(): void
    {
        $user = $this->owner();
        $bytes = UploadedFile::fake()->image('avatar.png', 100, 100)->getContent();
        Storage::disk('public')->put('religious-profile/manual.jpg', $bytes);
        Http::fake(function () use ($user, $bytes) {
            DB::table('religious_accounts')->where('id', $user->id)->update(['profile_photo_path' => 'religious-profile/manual.jpg']);

            return Http::response($bytes, 200);
        });
        app(SocialProfilePhoto::class)->import($user, 'https://lh3.googleusercontent.com/a/avatar', 'google');
        $this->assertSame('religious-profile/manual.jpg', $user->fresh()->profile_photo_path);
        $this->assertSame(['religious-profile/manual.jpg'], Storage::disk('public')->allFiles());
    }
}
