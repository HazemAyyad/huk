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

    public static function humanitarianApplications(): array
    {
        return [
            'patient' => ['patient', 'patients', 'patient_cases', 'patient_family_members', 'patient_case_id', 'national_id',
                '2025_12_29_025036_create_patient_cases_table', '2025_12_29_035515_create_patient_family_members_table'],
            'injured' => ['injured', 'injured', 'injured_cases', 'injured_family_members', 'injured_case_id', 'national_id',
                '2025_12_29_024233_create_injured_cases_table', '2025_12_29_024325_create_injured_family_members_table'],
            'stranded' => ['stranded', 'stranded', 'stranded_families', 'stranded_family_members', 'stranded_family_id', 'head_national_id',
                '2025_12_29_022453_create_stranded_families_table', '2025_12_29_022529_create_stranded_family_members_table'],
            'orphans' => ['orphans', 'guardians', 'guardians', 'orphans', 'guardian_id', 'national_id',
                '2025_10_17_090130_create_guardians_table', '2025_10_17_090227_create_orphans_table'],
            'amputation' => ['amputation', 'amputations', 'amputation_cases', null, null, 'national_id',
                '2025_10_18_135341_create_amputation_cases_table', null],
            'housing' => ['housing', 'housing', 'solidarity_housings', 'solidarity_family_members', 'solidarity_housing_id', 'national_id',
                '2025_10_21_031155_create_solidarity_housings_table', '2025_10_21_031907_create_solidarity_family_members_table'],
            'breadwinner' => ['breadwinner', 'breadwinners', 'family_breadwinners', 'breadwinner_family_members', 'family_id', 'wife_national_id',
                '2025_12_29_021844_create_family_breadwinners_table', '2025_12_29_022025_create_breadwinner_family_members_table'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('humanitarianApplications')]
    public function test_humanitarian_application_review_and_correction(
        string $form, string $module, string $table, ?string $members, ?string $foreignKey, string $identityField,
        string $tableMigration, ?string $memberMigration,
    ): void
    {
        $account = $this->account();
        foreach (['2025_08_23_110159_create_governorates_table', '2025_08_23_110160_create_cities_table',
            '2025_08_23_110209_create_areas_table', $tableMigration, $memberMigration,
            '2026_12_20_010000_add_humanitarian_review_workflow_columns', '2026_12_20_020000_add_humanitarian_application_fields', '2026_12_20_030000_create_association_legacy_corrections', '2026_12_20_040000_widen_humanitarian_national_ids'] as $migration) {
            if ($migration === null) { continue; }
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        if ($form === 'orphans') {
            (require database_path('migrations/2025_10_17_090201_create_deceaseds_table.php'))->up();
        }
        $coordinatesMigration = match ($form) {
            'amputation' => '2026_01_08_103622_add_columns01_to_table_amputation_cases',
            'housing' => '2026_01_08_103632_add_columns01_to_table_solidarity_housings',
            default => null,
        };
        if ($coordinatesMigration) {
            (require database_path('migrations/'.$coordinatesMigration.'.php'))->up();
        }
        $governorate = DB::table('governorates')->insertGetId(['name' => 'Cairo']);
        $city = DB::table('cities')->insertGetId(['name' => 'Abdeen', 'governorate_id' => $governorate]);
        $area = DB::table('areas')->insertGetId(['name' => 'Test area', 'city_id' => $city]);
        \Illuminate\Support\Facades\Storage::fake('public_upload');
        $qr = \Mockery::mock();
        $qr->shouldReceive('format')->with('png')->once()->andReturnSelf();
        $qr->shouldReceive('size')->with(300)->once()->andReturnSelf();
        $qr->shouldReceive('generate')->once()->andReturn('test QR image');
        \SimpleSoftwareIO\QrCode\Facades\QrCode::swap($qr);

        $token = $this->personal($account);
        $path = '/api/v2/association/legacy-forms/'.$form;
        $input = [
            'full_name' => 'Synthetic Patient Test Case', 'national_id' => '12345678901234', 'main_phone' => '01012345678',
            'birth_date' => '1980-01-01', 'age' => 46, 'governorate_id' => $governorate, 'city_id' => $city, 'area_id' => $area,
            'detailed_address' => 'Test address', 'housing_status' => 'own', 'social_status' => 'Single',
            'entry_date_to_egypt' => '2025-01-01', 'entry_method' => 'Medical Referrals', 'disease_name' => 'Test', 'disease_type' => 'Other', 'other_disease_type' => 'Test category',
            'diagnosis_date' => '2025-02-01', 'disease_caused_disability' => '0', 'received_treatment_from_haq' => '0',
            'health_description' => 'Test', 'has_companion' => '0', 'has_fixed_income' => '0',
            'id_attachment' => UploadedFile::fake()->image('id.jpg'),
            'medical_report_attachment' => UploadedFile::fake()->image('report.jpg'),
            'family_members' => [['name' => 'Synthetic Family Member Name', 'birth_date' => '2010-01-01',
                'age' => 16, 'relation' => 'child', 'has_disability' => '0']],
        ];
        if ($form === 'injured') {
            $input['injury_date'] = '2025-02-01';
            $input['injury_location'] = 'Test';
            $input['injury_caused_disability'] = '0';
        } elseif (in_array($form, ['breadwinner', 'stranded'], true)) {
            $prefix = $form === 'breadwinner' ? 'wife' : 'head';
            foreach (['full_name', 'national_id', 'main_phone', 'birth_date', 'age', 'id_attachment'] as $key) {
                $input[$prefix.'_'.$key] = $input[$key];
            }
            $input['members'] = $input['family_members'];
            $input[$prefix.'_health_status'] = 'Test';
            $input['social_status'] = 'abandoned';
            $input['husband_name'] = 'Synthetic spouse';
            $input['husband_location'] = 'Test';
            $input['head_is_employed'] = '0';
        }
        $legacyCase = in_array($form, ['housing', 'amputation', 'orphans'], true);
        $address = $legacyCase ? 'address' : 'detailed_address';
        $identity = $legacyCase ? '123456789' : '12345678901234';
        if ($legacyCase) {
            $input = [...$input, 'national_id' => $identity, 'primary_phone' => '01012345678', 'secondary_phone' => '01112345678',
                'address' => 'Test address', 'housing_status' => 'hosted', 'marital_status' => 'single', 'health_status' => 'Test',
                'entry_date' => '2025-01-01', 'amputation_date' => '2025-02-01', 'amputation_place' => 'Test',
                'injury_cause' => 'Test', 'amputated_part' => 'Test', 'needs_prosthetic' => '0', 'received_aid_from_haq' => '0',
                'aid_type' => 'Test', 'companion_name' => 'Synthetic Companion Full Name', 'companion_national_id' => '987654321',
                'companion_phone' => '01012345678', 'family_members_count' => 1, 'family_composition' => 'Test',
                'economic_status' => 'Test', 'gender' => 'male', 'monthly_income' => 0, 'income_source' => 'Test',
                'latitude' => 30, 'longitude' => 31];
            foreach (['case_id', 'case_passport', 'case_entry_stamp', 'medical_reports', 'rent_contract', 'image'] as $field) {
                $input[$field] = UploadedFile::fake()->image($field.'.jpg');
            }
            $input['family_members'][0] += ['national_id' => '987654321', 'passport_number' => 'TEST',
                'education_level' => 'Test', 'health_status' => 'Test'];
        }
        if ($form === 'orphans') {
            $input += ['phone' => '01012345678', 'phone2' => '01112345678', 'relation' => 'uncle'];
            foreach (['guardian_id', 'guardian_passport', 'guardian_entry_stamp', 'death_certificate'] as $field) {
                $input[$field] = UploadedFile::fake()->image($field.'.jpg');
            }
            $input['deceased'] = ['type' => 'father_orphan', 'father_name' => 'Synthetic Father',
                'father_death_date' => '2020-01-01', 'father_death_reason' => 'Test', 'father_job' => 'Test', 'income' => 0];
            $input['orphans'] = [$input['family_members'][0] + ['gender' => 'male', 'lives_with_guardian' => '1',
                'education_stage' => 'Test', 'study_type' => 'onsite', 'has_chronic_disease' => '0']];
            foreach (['orphan_passport', 'orphan_entry_stamp', 'orphan_birth_certificate'] as $field) {
                $input['orphans'][0][$field] = UploadedFile::fake()->image($field.'.jpg');
            }
        }
        $this->withToken($token)->post($path.'/submit', $input, ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $case = DB::table($table)->where('user_id', $account->user_id)->first();
        $this->assertNotNull($case);
        if ($members) { $this->assertDatabaseHas($members, [$foreignKey => $case->id]); }

        [$staff] = $this->actor();
        $this->app['auth']->forgetGuards();
        $url = '/api/v2/admin/association/records/cases-'.$module.'/'.$case->id;
        $record = $this->withToken($this->token($staff))->getJson($url)->assertOk()->json('data.record');
        $this->postJson($url.'/action', ['operation_id' => (string) \Illuminate\Support\Str::uuid(),
            'expected_revision' => $record['_revision'], 'action' => 'review', 'case_description' => 'Test case',
            'researcher_opinion' => 'Test opinion', ...($legacyCase ? ['family_deserves' => 'no', 'family_reason' => 'Test decision'] : ['deserves_support' => false, 'deserve_reason' => 'Test decision'])])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson($path)->assertOk()
            ->assertJsonPath('data.form.status', 'reviewed')->assertJsonPath('data.form.reason', 'Test decision')
            ->assertJsonPath('data.read_only', true);

        $this->app['auth']->forgetGuards();
        $staffToken = $this->token($staff);
        $record = $this->withToken($staffToken)->getJson($url)->assertOk()->json('data.record');
        $this->postJson($url.'/action', ['operation_id' => (string) \Illuminate\Support\Str::uuid(),
            'expected_revision' => $record['_revision'], 'action' => 'request_correction',
            'field' => $address, 'reason' => 'Update address'])->assertOk();
        $this->app['auth']->forgetGuards();
        $revision = $this->withToken($token)->getJson($path)->assertOk()->assertJsonPath('data.form.status', 'correction_requested')
            ->assertJsonPath('data.initial.'.$address, 'Test address')->assertJsonCount(1, 'data.fields')
            ->assertJsonPath('data.read_only', false)->json('data.correction_revision');
        $this->postJson($path.'/submit', [$address => 'Updated address', 'national_id' => '98765432101234'])->assertUnprocessable();
        $this->postJson($path.'/submit', [$address => 'Old version', 'correction_revision' => 'stale'])->assertConflict();
        $this->postJson($path.'/submit', [$address => 'Updated address', 'correction_revision' => $revision])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseHas($table, ['id' => $case->id, $address => 'Updated address', $identityField => $identity]);
        $this->assertDatabaseCount($table, 1);
        $this->getJson($path)->assertOk()->assertJsonPath('data.form.status', 'pending')->assertJsonPath('data.read_only', true);
        $this->postJson($path.'/submit', [$address => 'Replay'])->assertConflict();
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
