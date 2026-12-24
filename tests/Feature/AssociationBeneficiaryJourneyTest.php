<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminEventController;
use App\Models\AppAccount;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\AssociationTestCase;

final class AssociationBeneficiaryJourneyTest extends AssociationTestCase
{
    public function test_linked_beneficiary_corrects_a_request_and_completes_distribution_with_matching_reports(): void
    {
        $category = $this->category();
        $person = $this->beneficiary($category);
        DB::table('telegram_users')->where('id', $person)->update(['whatsapp' => '+970 599 123 456']);
        [$admin] = $this->actor();
        $adminToken = $this->token($admin);
        $code = $this->withToken($adminToken)->postJson('/api/v2/admin/association/beneficiaries/'.$person.'/enrollment-code')
            ->assertOk()->json('data.code');
        Schema::table('users', fn ($table) => $table->boolean('must_change_password')->default(false));
        $credentials = ['email' => 'journey@example.test', 'password' => 'secure-test-password'];
        $this->postJson('/api/v2/account/beneficiary-enrollment', [
            ...$credentials, 'national_id' => '123456789', 'phone' => '970599123456',
            'code' => $code, 'password_confirmation' => $credentials['password'],
        ])->assertOk();
        $ownerToken = $this->postJson('/api/v2/account/login', $credentials)->assertOk()
            ->assertJsonPath('data.account.beneficiary_access', true)->json('data.token');

        $form = $this->withToken($adminToken)->postJson('/api/v2/admin/association/records/forms', [
            'operation_id' => (string) Str::uuid(), 'record' => [
                'title' => 'Distribution assistance', 'status' => 'published', 'capacity' => 1, 'requires_location' => false,
                'audience' => ['category_ids' => [$category]], 'review_categories' => [$category],
                'fields' => [
                    ['key' => 'phone', 'label' => 'Phone', 'type' => 'text', 'required' => true],
                    ['key' => 'address', 'label' => 'Address', 'type' => 'text', 'required' => true],
                ],
            ],
        ])->assertOk()->json('data.record');
        $submitPath = '/api/v2/association/forms/'.$form['id'].'/submit';
        $submission = $this->withToken($ownerToken)->postJson($submitPath, [
            'operation_id' => (string) Str::uuid(), 'form_revision' => $form['revision'],
            'answers' => ['phone' => '970599123456', 'address' => 'Old address'], 'final' => true,
        ])->assertOk()->assertJsonPath('data.submission.status', 'submitted')->json('data.submission');
        $reviewPath = '/api/v2/admin/association/records/submissions/'.$submission['id'].'/action';
        $review = $this->withToken($adminToken)->postJson($reviewPath, [
            'operation_id' => (string) Str::uuid(), 'action' => 'review', 'expected_revision' => $submission['_revision'],
            'status' => 'correction_requested', 'reason' => 'Correct address', 'editable_fields' => ['address'],
        ])->assertOk()->json('data.record');
        $corrected = $this->withToken($ownerToken)->postJson($submitPath, [
            'operation_id' => (string) Str::uuid(), 'form_revision' => $form['revision'],
            'expected_revision' => $review['_revision'], 'answers' => ['address' => 'New address'], 'final' => true,
        ])->assertOk()->assertJsonPath('data.submission.answers.phone', '970599123456')
            ->assertJsonPath('data.submission.answers.address', 'New address')->json('data.submission');
        $this->withToken($adminToken)->postJson($reviewPath, [
            'operation_id' => (string) Str::uuid(), 'action' => 'review', 'expected_revision' => $corrected['_revision'],
            'status' => 'approved',
        ])->assertOk()->assertJsonPath('data.record.status', 'approved');

        $event = DB::table('events')->insertGetId(['name' => 'Journey distribution', 'event_date' => now()->toDateString(), 'event_time' => '00:00:00']);
        $preview = $this->postJson('/api/v2/admin/association/events/'.$event.'/invitation-preview', [
            'audience' => ['category_ids' => [$category]], 'channel' => 'app',
        ])->assertOk()->assertJsonPath('data.recipient_count', 1)->json('data.preview_id');
        $this->postJson('/api/v2/admin/association/events/'.$event.'/invite', [
            'operation_id' => (string) Str::uuid(), 'preview_id' => $preview, 'flagged_ack_ids' => [],
        ])->assertOk()->assertJsonPath('data.invitations_created', 1);
        $invitation = DB::table('message_logs')->where('event_id', $event)->where('message_type', 'invitation')->value('id');
        $this->withToken($ownerToken)->getJson('/api/v2/association/invitations')->assertOk()->assertJsonCount(1, 'data.items');
        foreach (['opened', 'confirmed', 'will_attend'] as $action) {
            $this->postJson('/api/v2/association/invitations/'.$invitation.'/action', [
                'operation_id' => (string) Str::uuid(), 'action' => $action,
            ])->assertOk();
        }
        $this->assertNull(DB::table('message_logs')->where('id', $invitation)->value('attended_at'));
        $this->withToken($adminToken);
        $this->assertReportMatches($event, 'not_attended', [$person]);
        $this->assertReportMatches($event, 'not_received', [$person]);

        $this->postJson('/api/v2/admin/association/scan/attendance', ['code' => '123456789'])
            ->assertOk()->assertJsonPath('data.beneficiary.id', $person);
        $this->postJson('/api/v2/admin/association/confirm/delivery', [
            'operation_id' => (string) Str::uuid(), 'invitation_id' => $invitation,
        ])->assertUnprocessable();
        $this->postJson('/api/v2/admin/association/confirm/attendance', [
            'operation_id' => (string) Str::uuid(), 'invitation_id' => $invitation,
        ])->assertOk();
        $this->assertReportMatches($event, 'attended', [$person]);
        $this->assertReportMatches($event, 'not_attended', []);
        $this->assertReportMatches($event, 'not_received', [$person]);
        $this->postJson('/api/v2/admin/association/scan/delivery', ['code' => '123456789'])
            ->assertOk()->assertJsonPath('data.beneficiary.id', $person);
        foreach ([false, true] as $alreadyApplied) {
            $this->postJson('/api/v2/admin/association/confirm/delivery', [
                'operation_id' => (string) Str::uuid(), 'invitation_id' => $invitation,
            ])->assertOk()->assertJsonPath('data.delivered', true)->assertJsonPath('data.already_applied', $alreadyApplied);
        }
        $this->assertSame(1, DB::table('telegram_users')->where('id', $person)->value('benefit_count'));
        foreach (['invitation', 'attended', 'received'] as $status) {
            $this->assertReportMatches($event, $status, [$person]);
        }
        foreach (['not_attended', 'not_received', 'excused'] as $status) {
            $this->assertReportMatches($event, $status, []);
        }
        $this->withToken($ownerToken)->postJson('/api/v2/association/invitations/'.$invitation.'/action', [
            'operation_id' => (string) Str::uuid(), 'action' => 'rate', 'rating' => 5, 'comment' => 'Thank you',
        ])->assertOk()->assertJsonPath('data.record.state.rating', 5);
    }

    private function assertReportMatches(int $event, string $status, array $expected): void
    {
        $mobile = $this->getJson('/api/v2/admin/association/exports/message-log?metadata=1&event_id='.$event.'&event_status='.$status)
            ->assertOk()->assertJsonPath('data.rows', count($expected))->json('data.sample');
        $web = app(AdminEventController::class)->reports(Request::create('/reports/event-distribution', 'GET', [
            'event_id' => $event, 'message_type' => $status,
        ]))->getData()['logs'];
        $this->assertEqualsCanonicalizing($expected, array_column($mobile, 'telegram_user_id'));
        $this->assertEqualsCanonicalizing($expected, $web->pluck('telegram_user_id')->all());
    }

    public function test_invitation_reports_distinguish_declined_withdrawn_unanswered_and_actual_attendance(): void
    {
        $category = $this->category();
        $people = [];
        $tokens = [];
        foreach (['declined', 'withdrawn', 'pending', 'read', 'legacy', 'accepted'] as $index => $scenario) {
            $person = $this->beneficiary($category, (string) (111111111 + $index));
            $people[$scenario] = $person;
            $user = User::create(['name' => $scenario, 'email' => $scenario.'@example.test', 'password' => 'owner-password', 'telegram_user_id' => $person]);
            $tokens[$scenario] = $this->personal(AppAccount::create(['user_id' => $user->id, 'association_enabled' => true]));
        }
        $event = DB::table('events')->insertGetId(['name' => 'Report statuses', 'event_date' => now()->toDateString(), 'event_time' => '00:00:00']);
        [$admin, $staff] = $this->actor();
        $adminToken = $this->token($admin);
        $preview = $this->withToken($adminToken)->postJson('/api/v2/admin/association/events/'.$event.'/invitation-preview', [
            'audience' => ['category_ids' => [$category]], 'channel' => 'app',
        ])->assertOk()->assertJsonPath('data.recipient_count', 6)->json('data.preview_id');
        $this->postJson('/api/v2/admin/association/events/'.$event.'/invite', [
            'operation_id' => (string) Str::uuid(), 'preview_id' => $preview, 'flagged_ack_ids' => [],
        ])->assertOk()->assertJsonPath('data.invitations_created', 6);
        $logs = DB::table('message_logs')->where('event_id', $event)->pluck('id', 'telegram_user_id');
        foreach (['declined' => ['opened', 'declined'], 'withdrawn' => ['confirmed', 'will_attend'], 'accepted' => ['confirmed', 'will_attend']] as $scenario => $actions) {
            $this->withToken($tokens[$scenario]);
            foreach ($actions as $action) {
                $this->postJson('/api/v2/association/invitations/'.$logs[$people[$scenario]].'/action', [
                    'operation_id' => (string) Str::uuid(), 'action' => $action,
                ])->assertOk();
            }
        }
        $notification = DB::table('association_notifications')->where('link->invitation_id', $logs[$people['read']])->value('id');
        $this->withToken($tokens['read'])->postJson('/api/v2/association/inbox/'.$notification.'/acknowledge', [
            'operation_id' => (string) Str::uuid(), 'action' => 'opened',
        ])->assertOk();
        $reminder = app(\App\Services\Association\AssociationNotifications::class)->beneficiary($people['pending'], $staff->id,
            'Reminder', 'Event reminder', ['type' => 'event', 'id' => $event, 'invitation_id' => $logs[$people['pending']], 'notice' => 'event_reminder']);
        $this->withToken($tokens['pending'])->postJson('/api/v2/association/inbox/'.$reminder.'/acknowledge', [
            'operation_id' => (string) Str::uuid(), 'action' => 'opened',
        ])->assertOk();
        $this->withToken($adminToken);
        $withdrawnLog = $logs[$people['withdrawn']];
        $record = $this->getJson('/api/v2/admin/association/records/invitations/'.$withdrawnLog)->assertOk()->json('data.record');
        $this->postJson('/api/v2/admin/association/invitations/'.$withdrawnLog.'/withdraw', [
            'operation_id' => (string) Str::uuid(), 'expected_revision' => $record['_invitation_revision'], 'reason' => 'Manual withdrawal',
        ])->assertOk();
        DB::table('message_logs')->where('id', $logs[$people['legacy']])->update(['excused_at' => now()]);
        DB::table('message_logs')->insert(['event_id' => $event, 'telegram_user_id' => $people['pending'],
            'message' => 'Deleted receipt', 'message_type' => 'received', 'delivery_status' => 'manual', 'deleted_at' => now()]);
        $expected = [
            'all_invitations' => array_keys($people),
            'invitation' => ['pending', 'read', 'accepted'],
            'opened' => ['declined', 'read', 'accepted'],
            'not_opened' => ['pending', 'legacy'],
            'receipt_confirmed' => ['accepted'],
            'receipt_unconfirmed' => ['declined', 'pending', 'read', 'legacy'],
            'will_attend' => ['accepted'],
            'no_response' => ['pending', 'read'],
            'excused' => ['declined', 'legacy'],
            'withdrawn' => ['withdrawn'],
            'not_attended' => ['pending', 'read', 'accepted'],
            'not_received' => ['pending', 'read', 'accepted'],
            'attended' => [],
            'received' => [],
        ];
        foreach ($expected as $status => $scenarios) {
            $this->assertReportMatches($event, $status, array_map(fn ($scenario) => $people[$scenario], $scenarios));
        }
        $readRows = $this->getJson('/api/v2/admin/association/exports/message-log?metadata=1&event_id='.$event.'&event_status=opened')->assertOk()->json('data.sample');
        $readRow = collect($readRows)->firstWhere('telegram_user_id', $people['read']);
        $webRead = app(AdminEventController::class)->reports(Request::create('/reports/event-distribution', 'GET', ['event_id' => $event, 'message_type' => 'opened']))
            ->getData()['logs']->firstWhere('telegram_user_id', $people['read']);
        $this->assertNotNull($readRow['opened_at']);
        $this->assertSame($readRow['opened_at'], $webRead->opened_at);
        $url = '/api/v2/admin/association/exports/message-log?event_id='.$event.'&event_status=withdrawn';
        $this->getJson($url.'&metadata=1')->assertOk()->assertJsonPath('data.sample.0.response', 'will_attend')
            ->assertJsonPath('data.sample.0.telegram_user_id', $people['withdrawn'])
            ->assertJsonStructure(['data' => ['sample' => [['opened_at', 'receipt_confirmed_at', 'responded_at', 'withdrawn_at']]]]);
        $csv = $this->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('withdrawn_at', $csv);
        $this->assertStringContainsString('will_attend', $csv);
        $this->postJson('/api/v2/admin/association/confirm/attendance', [
            'operation_id' => (string) Str::uuid(), 'invitation_id' => $withdrawnLog,
        ])->assertConflict();
        $this->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
        ])->actingAs($staff, 'web')->get(route('reports.event-distribution', ['event_id' => $event, 'message_type' => 'excused']))
            ->assertOk()->assertSee('المستفيد عبر التطبيق')->assertSee('قراءة الدعوة');
    }
}
