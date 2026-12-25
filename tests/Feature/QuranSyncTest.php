<?php

namespace Tests\Feature;

use App\Models\ReligiousAccount;
use App\Models\User;
use App\Services\Quran\QuranSync;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Only dedicated in-memory tables: never application migrations or local DB. */
final class QuranSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'quran_test', 'database.connections.quran_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true], 'cache.default' => 'array']);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require database_path('migrations/2026_10_13_120000_create_religious_accounts_and_quran_sync.php'))->up();
        (require database_path('migrations/2026_01_12_150326_create_personal_access_tokens_table.php'))->up();
    }

    protected function tearDown(): void
    {
        DB::purge('quran_test');
        parent::tearDown();
    }

    private function owner(string $email = 'reader@example.test'): ReligiousAccount
    {
        return ReligiousAccount::create(['name' => 'قارئ', 'email' => $email, 'password' => 'quran-test-pass']);
    }

    private function op(string $key = 'favorite:2:3', int $revision = 0, bool $deleted = false): array
    {
        return ['id' => (string) Str::uuid(), 'key' => $key, 'base_revision' => $revision, 'deleted' => $deleted, 'value' => $deleted ? null : '2026-10-13T00:00:00Z'];
    }

    public function test_registration_token_owns_only_the_religious_account(): void
    {
        $response = $this->postJson('/api/v1/religious/account/register', ['name' => 'قارئ', 'email' => 'Reader@Example.test', 'password' => 'quran-test-pass'])->assertCreated()->assertJsonPath('data.account.email', 'reader@example.test');
        $this->assertFalse(Schema::hasTable('users'));
        $this->withToken($response->json('data.token'))->getJson('/api/v1/religious/account/profile')->assertOk()->assertJsonPath('data.name', 'قارئ');
        $this->withToken($response->json('data.token'))->postJson('/api/v1/quran/sync', ['operations' => []])->assertOk()->assertJsonPath('data.revision', 0);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
    }

    public function test_idempotence_conflict_tombstone_and_account_isolation(): void
    {
        $sync = app(QuranSync::class);
        $owner = $this->owner();
        $other = $this->owner('other@example.test');
        $add = $this->op();
        $first = $sync->exchange($owner, [$add]);
        $this->assertSame(1, $first['revision']);
        $this->assertSame(1, $sync->exchange($owner, [$add])['revision']);
        $delete = $this->op(revision: 1, deleted: true);
        $removed = $sync->exchange($owner, [$delete]);
        $this->assertTrue($removed['entities']->{'favorite:2:3'}['deleted']);
        $stale = $sync->exchange($owner, [$this->op()]);
        $this->assertSame(['favorite:2:3'], $stale['conflicts']);
        $this->assertSame(2, $stale['revision']);
        $this->assertTrue($stale['entities']->{'favorite:2:3'}['deleted']);
        $this->assertSame([], (array) $sync->exchange($other, [])['entities']);
        $restored = $sync->exchange($owner, [$this->op(revision: 2)]);
        $this->assertFalse($restored['entities']->{'favorite:2:3'}['deleted']);
        $this->assertSame(3, $restored['revision']);
    }

    public function test_invalid_verse_and_staff_account_are_rejected(): void
    {
        $this->postJson('/api/v1/quran/sync', ['operations' => []])->assertUnauthorized();
        $this->actingAs(new User(['name' => 'موظف']), 'sanctum');
        $this->postJson('/api/v1/quran/sync', ['operations' => []])->assertForbidden();
        Sanctum::actingAs($this->owner(), ['quran:sync']);
        $this->postJson('/api/v1/quran/sync', ['operations' => [$this->op('favorite:1:8')]])->assertUnprocessable();
        $this->assertSame(0, DB::table('quran_sync_entities')->count());
    }

    public function test_server_revision_arbitrates_reading_and_preferences(): void
    {
        $sync = app(QuranSync::class);
        $owner = $this->owner();
        $reading = $this->op('reading');
        $reading['value'] = ['lastKey' => '2:3', 'page' => 2, 'alignment' => .2];
        $sync->exchange($owner, [$reading]);
        $old = $reading;
        $old['id'] = (string) Str::uuid();
        $old['value']['lastKey'] = '2:4';
        $response = $sync->exchange($owner, [$old]);
        $this->assertSame('2:3', $response['entities']->reading['value']['lastKey']);
        $this->assertSame(['reading'], $response['conflicts']);
    }

    public function test_settings_restore_only_to_their_owner_and_stay_out_of_the_quran_stream(): void
    {
        $owner = $this->owner();
        $url = '/api/v1/religious/account/settings/sync';
        Sanctum::actingAs($owner, ['quran:sync']);
        $op = $this->op('settings:reminders');
        $op['value'] = '{"enabled":true}';
        $this->postJson($url, ['operations' => [$op]])->assertOk();
        $this->postJson($url, ['operations' => []])->assertOk()
            ->assertJsonPath('data.entities.settings:reminders.value', $op['value']);
        $this->postJson('/api/v1/quran/sync', ['operations' => []])->assertOk()
            ->assertJsonMissingPath('data.entities.settings:reminders');
        $this->postJson($url, ['operations' => [$this->op('settings:token')]])->assertUnprocessable();

        Sanctum::actingAs($this->owner('other@example.test'), ['quran:sync']);
        $this->postJson($url, ['operations' => []])->assertOk()
            ->assertJsonMissingPath('data.entities.settings:reminders');
    }

    public function test_uploaded_adhan_audio_is_private_and_restored_by_its_owner(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        $url = '/api/v1/religious/account/adhan-recordings';
        $bytes = 'ID3'.str_repeat('x', 1024);
        $this->getJson($url)->assertUnauthorized();
        Sanctum::actingAs($owner, ['quran:sync']);
        $id = $this->post($url, [
            'name' => 'My adhan',
            'recording' => UploadedFile::fake()->createWithContent('adhan.mp3', $bytes),
        ])->assertOk()->assertJsonPath('data.sha256', hash('sha256', $bytes))->json('data.id');
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertSame($bytes, $this->get("$url/$id")->assertOk()->streamedContent());
        Sanctum::actingAs($this->owner('other@example.test'), ['quran:sync']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->get("$url/$id")->assertNotFound();
    }

    public function test_prayer_and_dhikr_recordings_sync_with_original_ids_and_deletions(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        $scope = substr(hash('sha256', "account.{$owner->id}"), 0, 16);
        $url = '/api/v1/religious/account/recordings';
        $bytes = 'ID3'.str_repeat('z', 1024);
        Sanctum::actingAs($owner, ['quran:sync']);
        $prayer = "reminder-$scope-pn-current-fajr";
        $dhikr = "dhikr-$scope-".str_repeat('a', 32);
        foreach ([$prayer => 'prayer', $dhikr => 'recitation'] as $id => $purpose) {
            $query = http_build_query([
                'name' => 'Recording', 'purpose' => $purpose,
                'kind' => $purpose === 'recitation' ? 'morning' : null,
                'sha256' => hash('sha256', $bytes),
            ]);
            $this->call('PUT', "$url/$id?$query", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $bytes)
                ->assertOk()->assertJsonPath('data.id', $id);
            $this->assertSame($bytes, $this->get("$url/$id")->assertOk()->streamedContent());
        }
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->deleteJson("$url/$dhikr")->assertNoContent();
        $this->get("$url/$dhikr")->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonFragment(['id' => $dhikr, 'deleted' => true]);
        Sanctum::actingAs($this->owner('other@example.test'), ['quran:sync']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->get("$url/$prayer")->assertNotFound();
        $this->deleteJson("$url/$prayer")->assertNotFound();
    }

    public function test_reading_preferences_sync_with_legacy_compatibility_and_validation(): void
    {
        Sanctum::actingAs($this->owner(), ['quran:sync']);
        $revision = 0;
        foreach ([null, 'amiri', 'uthmani', 'scheherazade', 'noto', 'lateef'] as $font) {
            $op = $this->op('preferences', $revision);
            $op['value'] = ['mode' => 'continuous', 'fontSize' => 26, 'paper' => 'ivory'];
            if ($font !== null) {
                $op['value'] += ['font' => $font, 'tajweed' => false];
            }
            $response = $this->postJson('/api/v1/quran/sync', ['operations' => [$op]])->assertOk();
            $revision = $response->json('data.revision');
            $this->assertSame($op['value'], $response->json('data.entities.preferences.value'));
        }
        foreach (['original', 'amiri', 'uthmani', 'scheherazade', 'noto', 'lateef'] as $pageFont) {
            $op = $this->op('preferences', $revision);
            $op['value'] = ['mode' => 'pages', 'fontSize' => 24, 'paper' => 'light', 'pageFont' => $pageFont, 'pageDirection' => 'vertical'];
            $response = $this->postJson('/api/v1/quran/sync', ['operations' => [$op]])->assertOk();
            $revision = $response->json('data.revision');
            $this->assertSame($op['value'], $response->json('data.entities.preferences.value'));
        }
        foreach ([['font' => 'invalid'], ['pageFont' => 'invalid'], ['pageFont' => 1], ['tajweed' => 1], ['pageDirection' => 'diagonal']] as $invalid) {
            $op = $this->op('preferences', $revision);
            $op['value'] = ['mode' => 'ayah', 'fontSize' => 24, 'paper' => 'light'] + $invalid;
            $this->postJson('/api/v1/quran/sync', ['operations' => [$op]])->assertUnprocessable();
        }
    }
}
