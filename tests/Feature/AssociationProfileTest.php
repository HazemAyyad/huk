<?php

namespace Tests\Feature;

use App\Models\AppAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssociationTestCase;

final class AssociationProfileTest extends AssociationTestCase
{
    private function owner(int $category): array
    {
        $person = $this->beneficiary($category);
        $user = User::create(['name' => 'Owner', 'email' => 'profile@example.test', 'password' => 'owner-password', 'telegram_user_id' => $person]);
        return [AppAccount::create(['user_id' => $user->id, 'association_enabled' => true]), $person];
    }
    public function test_direct_edits_are_limited_and_staff_can_open_specific_fields_once(): void
    {
        [$owner, $person] = $this->owner($this->category());
        DB::table('family_members')->insert([
            ['telegram_user_id' => $person, 'full_name' => 'Linked child', 'relation' => 'child', 'national_id' => '871000001'],
            ['telegram_user_id' => $this->beneficiary($this->category('Other'), '871000002'), 'full_name' => 'Other child', 'relation' => 'child', 'national_id' => '871000003'],
        ]);
        $token = $this->personal($owner);
        $profile = $this->withToken($token)->getJson('/api/v2/association/profile')->assertOk()->json('data');
        $this->assertSame([['full_name' => 'Linked child', 'relation' => 'child']], $profile['family']);
        $this->assertSame(['Orphans'], $profile['categories']);
        $this->putJson('/api/v2/association/profile', ['operation_id' => (string) Str::uuid(), 'expected_revision' => $profile['_revision'], 'record' => ['full_name' => 'Unauthorized']])->assertUnprocessable();
        $profile = $this->putJson('/api/v2/association/profile', ['operation_id' => (string) Str::uuid(), 'expected_revision' => $profile['_revision'], 'record' => ['address' => 'New address']])->assertOk()->json('data');
        $this->assertSame('New address', $profile['record']['address']);
        [$admin] = $this->actor();
        $this->withToken($this->token($admin))->postJson('/api/v2/admin/association/beneficiaries/'.$person.'/profile-fields', ['operation_id' => (string) Str::uuid(), 'fields' => ['full_name'], 'reason' => 'تصحيح الاسم بناء على المستند'])->assertOk();
        $profile = $this->withToken($token)->getJson('/api/v2/association/profile')->assertOk()->json('data');
        $profile = $this->putJson('/api/v2/association/profile', ['operation_id' => (string) Str::uuid(), 'expected_revision' => $profile['_revision'], 'record' => ['full_name' => 'Corrected']])->assertOk()->json('data');
        $this->assertSame('Corrected', $profile['record']['full_name']);
        $this->assertNotContains('full_name', $profile['editable_fields']);
        $this->putJson('/api/v2/association/profile', ['operation_id' => (string) Str::uuid(), 'expected_revision' => $profile['_revision'], 'record' => ['is_approved' => true, 'benefit_count' => 50]])->assertUnprocessable();
        $this->assertSame(0, DB::table('telegram_users')->value('benefit_count'));
    }
    public function test_scoped_staff_cannot_open_another_category_and_duplicate_identity_cannot_be_claimed(): void
    {
        $category = $this->category(); [$owner, $person] = $this->owner($category);
        $otherCategory = $this->category('Other'); $this->beneficiary($otherCategory, '987654321');
        [$scoped] = $this->actor(['admin.enter', 'association.enter', 'association.beneficiaries.update'], 'scoped', false, [$otherCategory]);
        $this->withToken($this->token($scoped))->postJson('/api/v2/admin/association/beneficiaries/'.$person.'/profile-fields', ['operation_id' => (string) Str::uuid(), 'fields' => ['national_id'], 'reason' => 'Attempt'])->assertNotFound();
        [$admin] = $this->actor();
        $this->withToken($this->token($admin))->postJson('/api/v2/admin/association/beneficiaries/'.$person.'/profile-fields', ['operation_id' => (string) Str::uuid(), 'fields' => ['national_id'], 'reason' => 'Correct identity'])->assertOk();
        $this->withToken($this->personal($owner));
        $profile = $this->getJson('/api/v2/association/profile')->assertOk()->json('data');
        $this->putJson('/api/v2/association/profile', ['operation_id' => (string) Str::uuid(), 'expected_revision' => $profile['_revision'], 'record' => ['national_id' => '987654321']])->assertUnprocessable();
        $this->assertSame('123456789', DB::table('telegram_users')->where('id', $person)->value('national_id'));
    }

    public function test_family_request_only_creates_family_member_after_scoped_review(): void
    {
        $category = $this->category();
        [$owner, $person] = $this->owner($category);
        $token = $this->personal($owner);
        $input = ['operation_id' => (string) Str::uuid(), 'full_name' => 'New child', 'national_id' => '111222333', 'relation' => 'child'];
        $this->withToken($token);
        $id = $this->postJson('/api/v2/association/profile/family-requests', $input)->assertOk()->json('data.request_id');
        $this->postJson('/api/v2/association/profile/family-requests', $input)->assertOk()->assertJsonPath('data.request_id', $id);
        $this->assertSame(0, DB::table('family_members')->count());
        [$other] = $this->actor(['admin.enter', 'association.enter', 'association.family-members.create'], 'other', false, [$this->category('Other')]);
        $decision = ['operation_id' => (string) Str::uuid(), 'decision' => 'approved', 'reason' => 'Verified'];
        $path = '/api/v2/admin/association/beneficiaries/'.$person.'/family-requests/'.$id;
        $this->withToken($this->token($other))->postJson($path, $decision)->assertNotFound();
        [$admin] = $this->actor();
        $this->withToken($this->token($admin))->postJson($path, $decision)->assertOk();
        $this->postJson($path, $decision)->assertOk();
        $this->assertSame(1, DB::table('family_members')->where('telegram_user_id', $person)->count());
        $this->withToken($token)->getJson('/api/v2/association/profile/family-requests')->assertOk()->assertJsonPath('data.items.0.status', 'approved');
    }

    public function test_category_access_code_is_bound_to_beneficiary_and_single_use(): void
    {
        [$owner, $person] = $this->owner($this->category());
        $target = $this->category('Another category');
        [$admin] = $this->actor();
        $code = $this->withToken($this->token($admin))->postJson('/api/v2/admin/association/beneficiaries/'.$person.'/category-code', ['category_id' => $target])->assertOk()->json('data.code');
        $otherPerson = $this->beneficiary($target, '998877665');
        $otherUser = User::create(['name' => 'Other', 'email' => 'other-owner@example.test', 'password' => 'owner-password', 'telegram_user_id' => $otherPerson]);
        $other = AppAccount::create(['user_id' => $otherUser->id, 'association_enabled' => true]);
        $this->withToken($this->personal($other))->postJson('/api/v2/association/profile/category-code', ['operation_id' => (string) Str::uuid(), 'code' => $code])->assertUnprocessable();
        $this->withToken($this->personal($owner));
        $input = ['operation_id' => (string) Str::uuid(), 'code' => $code];
        $this->postJson('/api/v2/association/profile/category-code', $input)->assertOk()->assertJsonPath('data.category', 'Another category');
        $this->postJson('/api/v2/association/profile/category-code', $input)->assertOk();
        $this->postJson('/api/v2/association/profile/category-code', [...$input, 'operation_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame(1, DB::table('user_categories')->where('telegram_user_id', $person)->where('category_id', $target)->count());
    }

    public function test_first_enrollment_requires_staff_code_identity_and_matching_phone(): void
    {
        $person = $this->beneficiary($this->category());
        DB::table('telegram_users')->where('id', $person)->update(['whatsapp' => '+970 599 123 456']);
        [$admin] = $this->actor();
        $code = $this->withToken($this->token($admin))->postJson('/api/v2/admin/association/beneficiaries/'.$person.'/enrollment-code')->assertOk()->json('data.code');
        \Illuminate\Support\Facades\Schema::table('users', fn ($table) => $table->boolean('must_change_password')->default(true));
        $data = ['national_id' => '123456789', 'phone' => '970599123456', 'code' => $code, 'email' => 'enrollment@example.test',
            'password' => 'secure-test-password', 'password_confirmation' => 'secure-test-password'];
        $this->postJson('/api/v2/account/beneficiary-enrollment', [...$data, 'phone' => '970599000000'])->assertUnprocessable();
        $this->assertSame(0, User::where('telegram_user_id', $person)->count());
        $this->postJson('/api/v2/account/beneficiary-enrollment', $data)->assertOk();
        $this->postJson('/api/v2/account/beneficiary-enrollment', $data)->assertUnprocessable();
        $this->assertSame(1, User::where('telegram_user_id', $person)->count());
        $token = $this->postJson('/api/v2/account/login', ['email' => $data['email'], 'password' => $data['password']])->assertOk()->assertJsonPath('data.account.beneficiary_access', true)->json('data.token');
        $this->withToken($token)->getJson('/api/v2/account/session')->assertOk();
    }

    public function test_email_password_recovery_uses_expiring_single_use_code(): void
    {
        config(['association.email_otp_enabled' => true]);
        config(['mail.default' => 'log', 'religious_account.recovery_mailer' => 'smtp']);
        [$owner] = $this->owner($this->category());
        $code = null;
        $mailer = \Mockery::mock(\Illuminate\Mail\Mailer::class);
        \Illuminate\Support\Facades\Mail::shouldReceive('mailer')->once()->with('smtp')->andReturn($mailer);
        $mailer->shouldReceive('raw')->once()->andReturnUsing(function ($text) use (&$code): void {
            preg_match('/\d{6}/', $text, $matches);
            $code = $matches[0];
        });
        $this->postJson('/api/v2/account/beneficiary-recovery', ['email' => 'profile@example.test'])->assertOk();
        $input = ['email' => 'profile@example.test', 'password' => 'updated-password', 'password_confirmation' => 'updated-password'];
        $this->postJson('/api/v2/account/beneficiary-reset', [...$input, 'otp' => $code === '100000' ? '100001' : '100000'])->assertUnprocessable();
        $this->assertSame(1, DB::table('association_email_codes')->value('attempts'));
        $this->postJson('/api/v2/account/beneficiary-reset', [...$input, 'otp' => $code])->assertOk();
        $this->postJson('/api/v2/account/beneficiary-reset', [...$input, 'otp' => $code])->assertUnprocessable();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('updated-password', User::find($owner->user_id)->password));
    }

    public function test_beneficiary_location_is_checked_against_current_country_policy(): void
    {
        config(['association.beneficiary_allowed_countries' => ['PS', 'EG', 'PK', 'TR']]);
        [$owner] = $this->owner($this->category());
        $this->withToken($this->personal($owner));
        $this->getJson('/api/v2/account/session')->assertOk()->assertJsonPath('data.beneficiary_location_required', true);
        $this->getJson('/api/v2/association/profile')->assertForbidden();
        $location = ['latitude' => 30.0444, 'longitude' => 31.2357, 'captured_at' => now()->toIso8601String()];
        $this->postJson('/api/v2/account/association-location', $location)->assertOk()->assertJsonPath('data.beneficiary_access', true);
        $this->getJson('/api/v2/association/profile')->assertOk();
        $this->postJson('/api/v2/account/association-location', [...$location, 'latitude' => 48.8566, 'longitude' => 2.3522])->assertForbidden();
        $this->getJson('/api/v2/association/profile')->assertForbidden();
        config(['association.beneficiary_allowed_countries' => []]);
        $this->getJson('/api/v2/association/profile')->assertOk();
        $geography = app(\App\Services\Association\AssociationGeography::class);
        $this->assertSame('PS', $geography->country(31.5326, 35.0998, ['PS']));
        $this->assertSame('PS', $geography->country(31.5017, 34.4668, ['PS']));
        $this->assertSame('PK', $geography->country(33.6844, 73.0479, ['PK']));
        $this->assertSame('TR', $geography->country(39.9334, 32.8597, ['TR']));
    }

    public function test_public_beneficiary_eligibility_gates_enrollment_and_recovery(): void
    {
        config(['association.beneficiary_allowed_countries' => ['EG']]);
        $endpoint = '/api/v2/account/association-eligibility';
        $this->postJson($endpoint)->assertOk()->assertJsonPath('data.eligible', false);
        $location = ['latitude' => 30.0444, 'longitude' => 31.2357, 'captured_at' => now()->toIso8601String()];
        $this->postJson($endpoint, [...$location, 'latitude' => 48.8566, 'longitude' => 2.3522])->assertOk()->assertJsonPath('data.eligible', false);
        $ticket = $this->postJson($endpoint, $location)->assertOk()->assertJsonPath('data.eligible', true)->json('data.ticket');
        $this->assertNotEmpty($ticket);
        foreach (['beneficiary-enrollment', 'beneficiary-enrollment/email-code', 'beneficiary-recovery', 'beneficiary-reset'] as $action) {
            $this->postJson('/api/v2/account/'.$action)->assertForbidden();
            $this->postJson('/api/v2/account/'.$action, ['location_ticket' => 'invalid'])->assertForbidden();
        }
        $this->postJson('/api/v2/account/beneficiary-enrollment', ['location_ticket' => $ticket])->assertUnprocessable();
        config(['association.beneficiary_allowed_countries' => ['PS']]);
        $this->postJson('/api/v2/account/beneficiary-enrollment', ['location_ticket' => $ticket])->assertForbidden();
        config(['association.beneficiary_allowed_countries' => []]);
        $this->postJson($endpoint)->assertOk()->assertJsonPath('data.eligible', true)->assertJsonPath('data.location_required', false);
    }
}
