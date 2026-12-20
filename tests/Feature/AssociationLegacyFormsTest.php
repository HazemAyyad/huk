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

    public function test_legacy_form_ticket_is_single_use_and_bound_to_the_beneficiary_session(): void
    {
        $account = $this->account();
        $base = '/api/v2/association/legacy-forms';
        $this->getJson($base)->assertUnauthorized();
        $this->withToken($this->personal($account));
        $this->getJson($base)->assertOk()->assertJsonPath('data.items.0.key', 'wheelchair');
        $ticket = $this->postJson($base.'/wheelchair/open')->assertOk()->json('data.ticket');
        $url = '/association-app/forms/wheelchair/open';
        $this->get($url, ['X-Haq-Form-Ticket' => $ticket])->assertRedirect('/wheelchair');
        $this->get($url, ['X-Haq-Form-Ticket' => $ticket])->assertForbidden();
        $this->get('/admin')->assertForbidden();
        $this->post('/wheelchair/check-id', ['national_id' => '987654321'])->assertForbidden();
        $account->tokens()->delete();
        $this->post('/wheelchair/check-id', ['national_id' => '123456789'])->assertForbidden();
    }

    public function test_app_form_submits_into_the_existing_web_wheelchair_table(): void
    {
        $account = $this->account();
        $this->withToken($this->personal($account));
        $ticket = $this->postJson('/api/v2/association/legacy-forms/wheelchair/open')->assertOk()->json('data.ticket');
        $this->get('/association-app/forms/wheelchair/open', ['X-Haq-Form-Ticket' => $ticket])->assertRedirect('/wheelchair');
        $oldPublic = public_path();
        $temporary = storage_path('framework/testing/legacy-form-'.\Illuminate\Support\Str::uuid());
        File::makeDirectory($temporary, 0755, true);
        app()->usePublicPath($temporary);
        try {
            $data = ['full_name' => 'Applicant', 'national_id' => '123456789', 'phone' => '01012345678', 'age' => 32,
                'address' => 'Cairo', 'entry_date' => '2026-01-01', 'medical_condition' => 'Test', 'injury_reason' => 'Test',
                'has_wheelchair' => false, 'received_before' => false];
            foreach (['personal_photo', 'disability_photo', 'passport_photo', 'entry_stamp_photo'] as $field) {
                $data[$field] = UploadedFile::fake()->image($field.'.jpg');
            }
            $this->post('/wheelchair/register', $data)->assertRedirect(route('wheelchair.success'));
            $this->assertDatabaseHas('wheelchair_requests', ['national_id' => '123456789', 'full_name' => 'Applicant']);
            $this->assertSame(1, DB::table('wheelchair_requests')->count());
        } finally {
            app()->usePublicPath($oldPublic);
            File::deleteDirectory($temporary);
        }
    }

    public function test_scoped_session_authenticates_the_existing_protected_humanitarian_form(): void
    {
        $account = $this->account();
        \Illuminate\Support\Facades\Schema::create('guardians', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id');
        });
        // Exercise the exact allowed form path and normal web authentication priority.
        \Illuminate\Support\Facades\Route::middleware(['web', 'auth'])->get('/users/humanitarian-cases/orphans/create', fn () => response()->json(['user_id' => auth()->id()]));
        $this->withToken($this->personal($account));
        $ticket = $this->postJson('/api/v2/association/legacy-forms/orphans/open')->assertOk()->json('data.ticket');
        $this->get('/association-app/forms/orphans/open', ['X-Haq-Form-Ticket' => $ticket])->assertRedirect('/users/humanitarian-cases/orphans/create');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->get('/users/humanitarian-cases/orphans/create')->assertOk()->assertJsonPath('user_id', $account->user_id);
    }
}
