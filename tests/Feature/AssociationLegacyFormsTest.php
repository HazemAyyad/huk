<?php

namespace Tests\Feature;

use App\Models\AppAccount;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\AssociationTestCase;

final class AssociationLegacyFormsTest extends AssociationTestCase
{
    private function account(): AppAccount
    {
        (require database_path('migrations/2026_08_05_035821_create_wheelchair_requests_table.php'))->up();
        $person = $this->beneficiary($this->category(), '123456789');
        $user = User::create(['name' => 'Applicant', 'email' => 'legacy-forms@example.test', 'password' => 'owner-password', 'telegram_user_id' => $person]);
        return AppAccount::create(['user_id' => $user->id, 'association_enabled' => true]);
    }

    public function test_native_forms_require_a_current_linked_beneficiary_session(): void
    {
        $account = $this->account();
        $base = '/api/v2/association/legacy-forms';
        $this->getJson($base)->assertUnauthorized();
        $this->withToken($this->personal($account));
        $this->getJson($base)->assertOk()->assertJsonPath('data.items.0.key', 'wheelchair');
        $this->getJson($base.'/wheelchair')->assertOk()->assertJsonPath('data.initial.national_id', '123456789');
        $account->tokens()->delete();
        $this->app['auth']->forgetGuards();
        $this->getJson($base.'/wheelchair')->assertUnauthorized();
        [$staff] = $this->actor();
        $this->withToken($this->personal($staff))->getJson($base)->assertNotFound();
    }
    public function test_native_form_uses_web_validation_and_persists_the_same_request(): void
    {
        $account = $this->account();
        $this->withToken($this->personal($account));
        $path = '/api/v2/association/legacy-forms/wheelchair';
        $data = $this->getJson($path)->assertOk()->json('data');
        $this->assertContains('personal_photo', array_column($data['fields'], 'key'));
        $this->assertSame('123456789', $data['initial']['national_id']);
        $this->postJson($path.'/submit', ['full_name' => 'Missing details'])->assertUnprocessable();
        $oldPublic = public_path();
        $temporary = storage_path('framework/testing/native-form-'.\Illuminate\Support\Str::uuid());
        File::makeDirectory($temporary, 0755, true);
        app()->usePublicPath($temporary);
        try {
            $input = ['full_name' => 'Native Applicant', 'national_id' => '987654321', 'phone' => '01012345678', 'age' => 32,
                'address' => 'Cairo', 'entry_date' => '2026-01-01', 'medical_condition' => 'Test', 'injury_reason' => 'Test',
                'has_wheelchair' => '0', 'received_before' => '0'];
            foreach (['personal_photo', 'disability_photo', 'passport_photo', 'entry_stamp_photo'] as $field) {
                $input[$field] = UploadedFile::fake()->image($field.'.jpg');
            }
            $this->post($path.'/submit', $input, ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.submitted', true);
            $this->assertDatabaseHas('wheelchair_requests', ['national_id' => '123456789', 'full_name' => 'Native Applicant']);
            $this->withToken($this->personal($account))->getJson($path)->assertOk()->assertJsonPath('data.read_only', true);
        } finally {
            app()->usePublicPath($oldPublic);
            File::deleteDirectory($temporary);
        }
    }

    public function test_humanitarian_patient_and_breadwinner_use_the_actual_web_tables(): void
    {
        $account = $this->account();
        foreach (['2025_12_29_021844_create_family_breadwinners_table', '2025_12_29_025036_create_patient_cases_table'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $this->withToken($this->personal($account));
        $base = '/api/v2/association/legacy-forms';
        $keys = array_column($this->getJson($base)->assertOk()->json('data.items'), 'key');
        $this->assertContains('breadwinner', $keys);
        $this->assertContains('patient', $keys);
        $this->getJson($base.'/breadwinner')->assertOk()->assertJsonPath('data.read_only', false);
        $this->getJson($base.'/patient')->assertOk()->assertJsonPath('data.read_only', false);
        foreach (['breadwinner' => 'wife_national_id', 'patient' => 'national_id'] as $form => $field) {
            $response = $this->postJson($base.'/'.$form.'/submit', [$field => '12345678901234']);
            $response->assertUnprocessable();
            $this->assertArrayNotHasKey($field, $response->json('errors'));
        }
    }

    public function test_official_egypt_locations_import_and_parent_lookup(): void
    {
        $account = $this->account();
        foreach (['2025_08_23_110159_create_governorates_table', '2025_08_23_110160_create_cities_table', '2025_08_23_110209_create_areas_table'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $seeder = new \Database\Seeders\EgyptAdministrativeDivisionsSeeder();
        $seeder->run(); $seeder->run();
        $this->assertSame(27, DB::table('governorates')->count());
        $this->assertSame(402, DB::table('cities')->count());
        $this->assertSame(5866, DB::table('areas')->count());
        $this->withToken($this->personal($account));
        $url = '/api/v2/association/legacy-forms/locations?level=';
        $this->getJson($url.'governorates')->assertOk()->assertJsonCount(27, 'data.items');
        $city = DB::table('cities')->first();
        $this->getJson($url.'cities&parent='.$city->governorate_id)->assertOk()->assertJsonCount(DB::table('cities')->where('governorate_id', $city->governorate_id)->count(), 'data.items');
        $this->getJson($url.'areas&parent='.$city->id)->assertOk()->assertJsonCount(DB::table('areas')->where('city_id', $city->id)->count(), 'data.items');
    }
}
