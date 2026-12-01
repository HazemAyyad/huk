<?php

namespace Tests\Feature;

use App\Models\AppAccount;
use App\Models\ReligiousAccount;
use App\Models\User;
use App\Services\Religious\AppSessionProof;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaqAppAccountDirectoryTest extends TestCase
{
    private const URL = '/api/v2/admin/workspace/accounts';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'directory_test', 'database.connections.directory_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ], 'haq_app.enabled' => true, 'cache.default' => 'array', 'laratrust.cache.enabled' => false]);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        require_once database_path('migrations/2025_07_04_180710_laratrust_setup_tables.php');
        (new \LaratrustSetupTables)->up();
        foreach (['0001_01_01_000000_create_users_table', '2026_10_13_120000_create_religious_accounts_and_quran_sync',
            '2026_01_12_150326_create_personal_access_tokens_table', '2026_10_26_120000_extend_religious_account_identity',
            '2026_10_30_120000_create_haq_app_localization', '2026_10_26_150000_create_religious_community'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
    }

    protected function tearDown(): void
    {
        DB::purge('directory_test');
        parent::tearDown();
    }

    private function admin(array $permissions = ['admin.enter', 'accounts.manage'], array $locales = []): AppAccount
    {
        $staff = User::create(['name' => 'Directory admin', 'email' => 'admin@example.test', 'password' => 'testing-password']);
        $role = DB::table('roles')->insertGetId(['name' => 'superadmin', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_user')->insert(['user_id' => $staff->id, 'role_id' => $role, 'user_type' => $staff->getMorphClass()]);
        $account = AppAccount::create(['user_id' => $staff->id, 'association_enabled' => true]);
        DB::table('app_admin_memberships')->insert(['app_account_id' => $account->id, 'permissions' => json_encode($permissions),
            'locales' => json_encode($locales), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $personal = $account->createToken('app-session', app(AppSessionProof::class)->abilities($account, 'association'), now()->addDay())->plainTextToken;
        $token = $this->withToken($personal)->postJson('/api/v2/admin/session')->assertOk()->json('data.token');
        $this->withToken($token);
        $this->app['auth']->forgetGuards();

        return $account;
    }

    private function religious(string $name, array $extra = []): AppAccount
    {
        $owner = ReligiousAccount::create(['name' => $name, 'email' => Str::uuid().'@example.test', 'password' => 'private-password']);

        return AppAccount::create(['religious_account_id' => $owner->id, 'religious_enabled' => true, ...$extra]);
    }

    public function test_directory_exposes_only_contact_and_status_fields_with_real_activity(): void
    {
        $this->admin();
        Schema::table('users', fn (Blueprint $table) => $table->unsignedBigInteger('telegram_user_id')->nullable());
        Schema::create('telegram_users', function (Blueprint $table): void {
            $table->id();
            $table->string('whatsapp')->nullable();
            $table->string('egypt_number')->nullable();
        });
        Schema::create('association_usage_days', function (Blueprint $table): void {
            $table->unsignedBigInteger('account_id');
            $table->timestamp('last_seen_at')->nullable();
        });
        Schema::create('association_devices', function (Blueprint $table): void {
            $table->unsignedBigInteger('account_id');
            $table->timestamp('last_seen_at')->nullable();
        });
        Schema::create('association_account_policies', function (Blueprint $table): void {
            $table->unsignedBigInteger('account_id');
            $table->boolean('app_enabled');
        });
        Schema::create('association_device_tokens', function (Blueprint $table): void {
            $table->unsignedBigInteger('token_id');
            $table->unsignedBigInteger('device_id');
        });
        config(['association.enforce_devices' => false]);
        $contact = DB::table('telegram_users')->insertGetId(['whatsapp' => '', 'egypt_number' => '01012345678']);
        $user = User::create(['name' => 'Association name', 'email' => 'linked@example.test', 'password' => 'secret']);
        DB::table('users')->where('id', $user->id)->update(['telegram_user_id' => $contact]);
        $account = $this->religious('مستخدم مشترك', ['user_id' => $user->id, 'association_enabled' => true, 'active' => false]);
        DB::table('religious_community_accounts')->insert(['account_id' => $account->religious_account_id, 'suspended' => true]);
        DB::table('association_usage_days')->insert(['account_id' => $account->id, 'last_seen_at' => '2026-11-30 12:00:00']);
        DB::table('association_devices')->insert(['account_id' => $account->id, 'last_seen_at' => '2026-11-29 12:00:00']);
        $response = $this->getJson(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $row = $response->json('data.items.0');
        $this->assertSame($account->id, $row['id']);
        $this->assertSame('مستخدم مشترك', $row['name']);
        $this->assertSame('association_and_religious', $row['account_type']);
        $this->assertSame('linked@example.test', $row['association_email']);
        $this->assertSame('01012345678', $row['phone']);
        $this->assertFalse($row['active']);
        $this->assertTrue($row['suspended']);
        $this->assertSame('2026-11-30T12:00:00+02:00', $row['last_seen_at']);
        $this->assertNotNull($row['created_at']);
        $this->assertSame(['id', 'religious_account_id', 'active', 'association_enabled', 'religious_enabled', 'created_at', 'name', 'email', 'association_email', 'account_type', 'phone', 'suspended', 'last_seen_at'], array_keys($row));
        $this->getJson(self::URL.'?q=01012345678')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson(self::URL.'?q=linked%40example.test')->assertOk()->assertJsonCount(1, 'data.items');
    }

    public function test_search_and_filters_run_before_pagination_and_totals_are_not_page_counts(): void
    {
        $this->admin();
        $target = $this->religious('قديم قابل للبحث');
        for ($i = 0; $i < 32; $i++) {
            $this->religious('قارئ '.$i);
        }
        $inactive = $this->religious('حساب موقوف', ['active' => false]);
        DB::table('religious_community_accounts')->insert(['account_id' => $inactive->religious_account_id, 'suspended' => true]);
        AppAccount::create();
        $this->getJson(self::URL)->assertOk()->assertJsonCount(30, 'data.items')->assertJsonPath('data.total', 36)
            ->assertJsonPath('data.counts.all', 36)->assertJsonPath('data.counts.religious', 34)->assertJsonPath('data.counts.association', 1)
            ->assertJsonPath('data.counts.none', 1)->assertJsonPath('data.has_more', true);
        $this->getJson(self::URL.'?page=2')->assertOk()->assertJsonCount(6, 'data.items')->assertJsonPath('data.has_more', false);
        $this->getJson(self::URL.'?q='.urlencode('قديم'))->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $target->id);
        $this->getJson(self::URL.'?type=religious&status=inactive&participation=suspended')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.id', $inactive->id)->assertJsonPath('data.counts.all', 36);
        $this->getJson(self::URL.'?type=association')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson(self::URL.'?type=none')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson(self::URL.'?q=%25')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson(self::URL.'?q=missing')->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_missing_optional_data_is_null_and_bad_filters_are_rejected(): void
    {
        $this->admin();
        $this->religious('قارئ');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.items.0.phone', null)->assertJsonPath('data.items.0.last_seen_at', null);
        foreach (['type=invalid', 'status=invalid', 'participation=invalid', 'page=0'] as $filter) {
            $this->getJson(self::URL.'?'.$filter)->assertUnprocessable();
        }
    }

    public function test_directory_requires_global_account_permission(): void
    {
        $this->admin(['admin.enter', 'catalogs.manage']);
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_locale_restricted_account_permission_cannot_read_contacts(): void
    {
        $this->admin(['admin.enter', 'accounts.manage'], ['en']);
        $this->getJson(self::URL)->assertForbidden();
    }
}
