<?php

namespace Tests\Feature;

use App\Models\AppAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssociationTestCase;

final class AssociationConversationsTest extends AssociationTestCase
{
    public function test_authorized_staff_can_open_chat_with_a_beneficiary_but_cannot_reopen_revoked_access(): void
    {
        $owner = $this->owner($this->category());
        [$staff] = $this->actor();
        $this->withToken($this->token($staff));
        $route = '/api/v2/admin/association/chat/threads';
        $input = ['subject' => 'Beneficiary outreach', 'kind' => 'direct', 'members' => [$owner->id], 'beneficiary_account_id' => $owner->id];
        $this->postJson($route, $input + ['operation_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.record.can_send', true);
        DB::table('association_chat_grants')->where('beneficiary_account_id', $owner->id)->where('staff_account_id', $staff->id)->update(['active' => false]);
        $this->postJson($route, $input + ['operation_id' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_voice_invitation_is_private_and_acceptance_ends_the_same_call(): void
    {
        (require database_path('migrations/2026_12_20_050000_add_association_call_participants.php'))->up();
        $owner = $this->owner($this->category());
        [$staff] = $this->actor();
        [$other] = $this->actor();
        $this->grantChat($staff, $owner, $staff);
        $ownerToken = $this->personal($owner);
        $thread = $this->withToken($ownerToken)->postJson('/api/v2/association/chat/start',
            ['operation_id' => (string) Str::uuid(), 'staff_account_id' => $staff->id])->assertOk()->json('data.record.id');
        $start = '/api/v2/association/threads/'.$thread.'/voice-calls';
        $input = ['operation_id' => (string) Str::uuid()];
        $this->postJson($start, $input)->assertNotFound();
        config(['association.voice.enabled' => true]);
        $this->postJson($start, $input)->assertForbidden();
        $staffToken = $this->token($staff);
        $staffStart = '/api/v2/admin/association/threads/'.$thread.'/voice-calls';
        $call = $this->withToken($staffToken)->postJson($staffStart, $input)->assertOk()->assertJsonPath('data.status', 'ringing')->json('data.id');
        $this->postJson($staffStart, $input)->assertOk()->assertJsonPath('data.id', $call);
        $staffUrl = '/api/v2/admin/association/voice-calls/'.$call;
        $ownerUrl = '/api/v2/association/voice-calls/'.$call;
        config(['association.voice.agora_app_id' => str_repeat('a', 32), 'association.voice.agora_certificate' => str_repeat('b', 32)]);
        $this->postJson($staffUrl.'/media')->assertConflict();
        $this->withToken($this->token($other))->getJson($staffUrl)->assertNotFound();
        $device = DB::table('association_devices')->insertGetId(['account_id' => $owner->id, 'device_hash' => str_repeat('c', 64), 'platform' => 'android', 'fcm_token' => 'encrypted', 'fcm_hash' => str_repeat('a', 64), 'native_voice' => true, 'created_at' => now(), 'updated_at' => now()]);
        $invitation = \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['call' => $call, 'account' => $owner->id, 'device' => $device, 'push' => str_repeat('a', 64), 'until' => now()->addMinute()->timestamp], JSON_THROW_ON_ERROR));
        $this->postJson('/api/v2/association/voice-invitations/'.$call, ['action' => 'ring', 'invitation' => 'invalid'])->assertForbidden();
        $this->postJson('/api/v2/association/voice-invitations/'.$call, ['action' => 'ring', 'invitation' => $invitation])
            ->assertOk()->assertJsonPath('data.ringing_confirmed', true);
        $this->withToken($ownerToken)->postJson($ownerUrl, ['action' => 'ring'])
            ->assertOk()->assertJsonPath('data.participant_status', 'ringing')->assertJsonPath('data.ringing_confirmed', true);
        $this->withToken($staffToken)->getJson($staffUrl)
            ->assertOk()->assertJsonPath('data.ringing_confirmed', true);
        $this->withToken($ownerToken)->postJson($ownerUrl, ['action' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonStructure(['data' => ['answered_at', 'duration_seconds']]);
        $this->postJson($ownerUrl.'/media')->assertOk()->assertJsonPath('data.uid', $owner->id)
            ->assertJsonStructure(['data' => ['token', 'channel', 'expires_in']])->assertJsonMissingPath('data.certificate');
        $this->withToken($staffToken)->postJson($staffUrl, ['action' => 'leave'])
            ->assertOk()->assertJsonPath('data.status', 'ended');
    }

    public function test_one_group_decline_does_not_cancel_other_invitations(): void
    {
        (require database_path('migrations/2026_12_20_050000_add_association_call_participants.php'))->up();
        config(['association.voice.enabled' => true]);
        [$caller] = $this->actor();
        [$declining] = $this->actor();
        [$accepting] = $this->actor();
        $callerToken = $this->token($caller);
        $root = '/api/v2/admin/association/';
        $thread = $this->withToken($callerToken)->postJson($root.'chat/threads',
            ['operation_id' => (string) Str::uuid(), 'subject' => 'Group call',
                'kind' => 'group', 'members' => [$declining->id, $accepting->id]])->assertOk()->json('data.record.id');
        $call = $this->postJson($root.'threads/'.$thread.'/voice-calls',
            ['operation_id' => (string) Str::uuid()])->assertOk()->json('data.id');
        $path = $root.'voice-calls/'.$call;
        $this->withToken($this->token($declining))->postJson($path, ['action' => 'reject'])
            ->assertOk()->assertJsonPath('data.status', 'ringing')->assertJsonPath('data.participant_status', 'rejected');
        $this->withToken($this->token($accepting))->postJson($path, ['action' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'active');
        $this->withToken($callerToken)->postJson($path, ['action' => 'leave'])
            ->assertOk()->assertJsonPath('data.status', 'ended');
    }

    public function test_live_chat_signs_only_the_authenticated_accounts_private_channel(): void
    {
        config(['association.chat_live' => [
            'enabled' => true, 'app_id' => '1234', 'key' => 'test-public-key',
            'secret' => 'test-private-secret', 'cluster' => 'eu',
        ]]);
        $owner = $this->owner($this->category());
        [$staff] = $this->actor();
        $path = '/api/v2/association/threads/live';
        $channel = 'private-hak-chat-'.$owner->id;
        $input = ['socket_id' => '123.456', 'channel_name' => $channel];

        $this->getJson($path)->assertUnauthorized();
        $this->withToken($this->personal($owner))->getJson($path)->assertOk()
            ->assertJsonPath('data.channel', $channel)->assertJsonMissingPath('data.secret');
        $this->postJson($path, $input)->assertOk()->assertJsonStructure(['data' => ['auth']]);
        $this->postJson($path, [...$input, 'channel_name' => 'private-hak-chat-'.$staff->id])->assertForbidden();
        $this->postJson($path, [...$input, 'socket_id' => 'invalid'])->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $adminPath = '/api/v2/admin/association/threads/live';
        $this->withToken($this->token($staff))->getJson($adminPath)->assertOk()
            ->assertJsonPath('data.channel', 'private-hak-chat-'.$staff->id);
        $this->postJson($adminPath, $input)->assertForbidden();
        config(['association.chat_live.enabled' => false]);
        $this->getJson($adminPath)->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_support_category_is_visible_and_routable_only_to_eligible_accounts(): void
    {
        $scope = $this->category();
        [$staff] = $this->actor(['admin.enter', 'association.enter', 'association.support.view'], 'helper', false, [$scope]);
        $owner = $this->owner($scope);
        [$other] = $this->actor([], 'ordinary');
        $category = DB::table('association_support_categories')->insertGetId(['name' => 'Help', 'staff_accounts' => json_encode([$staff->id]), 'active' => true]);
        $this->withToken($this->personal($owner))->getJson('/api/v2/association/support/categories')->assertOk()->assertJsonPath('data.items.0.id', $category);
        $this->withToken($this->personal($other))->getJson('/api/v2/association/support/categories')->assertOk()->assertJsonCount(0, 'data.items');
        $this->postJson('/api/v2/association/support/start', ['category_id' => $category, 'subject' => 'Question', 'operation_id' => (string) Str::uuid()])->assertConflict();
        $this->assertDatabaseCount('association_threads', 0);
    }

    private function owner(int $category): AppAccount
    {
        $person = $this->beneficiary($category);
        $user = User::create(['name' => 'Beneficiary', 'email' => 'beneficiary@example.test', 'password' => 'owner-password', 'telegram_user_id' => $person]);
        return AppAccount::create(['user_id' => $user->id, 'association_enabled' => true]);
    }
    private function grantChat(AppAccount $admin, AppAccount $owner, AppAccount $staff): void
    {
        $this->withToken($this->token($admin))->postJson('/api/v2/admin/association/chat/grants', ['operation_id' => (string) Str::uuid(), 'beneficiary_account_id' => $owner->id,
            'staff_account_id' => $staff->id, 'active' => true, 'reason' => 'تواصل مع الموظف المختص'])->assertOk();
    }

    public function test_beneficiary_can_start_voice_only_when_staff_grants_that_permission(): void
    {
        (require database_path('migrations/2026_12_20_050000_add_association_call_participants.php'))->up();
        config(['association.voice.enabled' => true]);
        $owner = $this->owner($this->category());
        [$staff] = $this->actor();
        $this->grantChat($staff, $owner, $staff);
        $ownerToken = $this->personal($owner);
        $thread = $this->withToken($ownerToken)->postJson('/api/v2/association/chat/start',
            ['operation_id' => (string) Str::uuid(), 'staff_account_id' => $staff->id])->assertOk()->json('data.record.id');
        $path = '/api/v2/association/threads/'.$thread;
        $start = $path.'/voice-calls';
        $operation = fn () => ['operation_id' => (string) Str::uuid()];
        $this->postJson($start, $operation())->assertForbidden();
        $adminToken = $this->token($staff);
        $grant = ['beneficiary_account_id' => $owner->id, 'staff_account_id' => $staff->id, 'active' => true, 'reason' => 'Voice permission'];
        $this->withToken($adminToken)->postJson('/api/v2/admin/association/chat/grants', [...$grant, ...$operation(), 'allow_voice_start' => true])->assertOk();
        $this->getJson('/api/v2/admin/association/chat/grants?beneficiary_account_id='.$owner->id.'&staff_account_id='.$staff->id)->assertOk()->assertJsonPath('data.allow_voice_start', true);
        $call = $this->withToken($ownerToken)->postJson($start, $operation())->assertOk()->json('data.id');
        $this->postJson('/api/v2/association/voice-calls/'.$call, ['action' => 'leave'])->assertOk();
        $this->withToken($adminToken)->postJson('/api/v2/admin/association/chat/grants', [...$grant, ...$operation(), 'allow_voice_start' => false])->assertOk();
        $this->withToken($ownerToken)->postJson($start, $operation())->assertForbidden();
    }
    private function send(string $prefix, int $thread, string $body = 'Hello', ?array $input = null)
    {
        return $this->postJson($prefix.'/threads/'.$thread.'/messages', $input ?? ['operation_id' => (string) Str::uuid(), 'client_id' => (string) Str::uuid(), 'body' => $body]);
    }

    public function test_beneficiary_conversation_requires_grant_and_one_message_is_retained_across_retries(): void
    {
        $owner = $this->owner($this->category());
        [$staff] = $this->actor();
        $this->withToken($this->personal($owner))->postJson('/api/v2/association/chat/start', ['operation_id' => (string) Str::uuid(), 'staff_account_id' => $staff->id])->assertForbidden();
        $this->grantChat($staff, $owner, $staff);
        $ownerToken = $this->personal($owner);
        $thread = $this->withToken($ownerToken)->postJson('/api/v2/association/chat/start', ['operation_id' => (string) Str::uuid(), 'staff_account_id' => $staff->id])->assertOk()->json('data.record');
        $input = ['operation_id' => (string) Str::uuid(), 'client_id' => (string) Str::uuid(), 'body' => 'Private message'];
        $this->send('/api/v2/association', $thread['id'], input: $input)->assertOk();
        $this->send('/api/v2/association', $thread['id'], input: $input)->assertOk();
        $this->assertSame(1, DB::table('association_thread_messages')->count());
        [$other] = $this->actor();
        $this->withToken($this->token($other))->getJson('/api/v2/admin/association/threads/'.$thread['id'])->assertNotFound();
        $staffToken = $this->token($staff);
        $current = $this->withToken($staffToken)->getJson('/api/v2/admin/association/threads/'.$thread['id'])->assertOk()->assertJsonPath('data.messages.0.body', 'Private message')->json('data.record');
        $this->postJson('/api/v2/admin/association/threads/'.$thread['id'].'/action', ['operation_id' => (string) Str::uuid(), 'action' => 'close', 'reason' => 'انتهى التواصل', 'expected_revision' => $current['_revision']])->assertOk();
        $this->withToken($ownerToken);
        $this->send('/api/v2/association', $thread['id'])->assertForbidden();
        $this->getJson('/api/v2/association/threads/'.$thread['id'])->assertOk()->assertJsonPath('data.record.can_send', false);
    }

    public function test_revoking_a_chat_grant_stops_new_messages_but_keeps_the_beneficiary_history(): void
    {
        $category = $this->category();
        $owner = $this->owner($category);
        [$staff] = $this->actor();
        $this->grantChat($staff, $owner, $staff);
        $ownerToken = $this->personal($owner);
        $thread = $this->withToken($ownerToken)->postJson('/api/v2/association/chat/start', ['operation_id' => (string) Str::uuid(), 'staff_account_id' => $staff->id])->assertOk()->json('data.record');
        $this->send('/api/v2/association', $thread['id'])->assertOk();
        DB::table('association_chat_grants')->update(['active' => false]);
        $this->send('/api/v2/association', $thread['id'])->assertForbidden();
        $this->getJson('/api/v2/association/threads/'.$thread['id'])->assertOk()->assertJsonCount(1, 'data.messages');
        $this->withToken($this->token($staff));
        $this->send('/api/v2/admin/association', $thread['id'])->assertForbidden();
    }

    public function test_support_has_one_active_ticket_only_staff_close_it_and_previous_history_remains(): void
    {
        $owner = $this->owner($this->category());
        [$staff] = $this->actor();
        $category = DB::table('association_support_categories')->insertGetId(['name' => 'Technical', 'staff_accounts' => json_encode([$staff->id]), 'active' => true]);
        $ownerToken = $this->personal($owner);
        $input = ['operation_id' => (string) Str::uuid(), 'category_id' => $category, 'subject' => 'Help'];
        $thread = $this->withToken($ownerToken)->postJson('/api/v2/association/support/start', $input)->assertOk()->json('data.record');
        $this->postJson('/api/v2/association/support/start', $input)->assertOk();
        $this->postJson('/api/v2/association/support/start', [...$input, 'operation_id' => (string) Str::uuid()])->assertConflict();
        $this->send('/api/v2/association', $thread['id'], 'Need support')->assertOk();
        $this->postJson('/api/v2/association/threads/'.$thread['id'].'/action', ['action' => 'close'])->assertNotFound();
        $current = $this->withToken($this->token($staff))->getJson('/api/v2/admin/association/threads/'.$thread['id'])->assertOk()->json('data.record');
        $this->postJson('/api/v2/admin/association/threads/'.$thread['id'].'/action', ['action' => 'close', 'operation_id' => (string) Str::uuid(), 'reason' => 'تم الحل', 'expected_revision' => $current['_revision']])->assertOk();
        $this->withToken($ownerToken)->postJson('/api/v2/association/support/start', [...$input, 'operation_id' => (string) Str::uuid()])->assertOk();
        $this->getJson('/api/v2/association/threads/'.$thread['id'])->assertOk()->assertJsonPath('data.messages.0.body', 'Need support');
        $this->assertSame(2, DB::table('association_threads')->where('kind', 'support')->count());
    }

    public function test_group_membership_revocation_and_read_receipts_do_not_leak_to_other_staff(): void
    {
        [$first] = $this->actor(); [$second] = $this->actor(); [$third] = $this->actor();
        $firstToken = $this->token($first);
        $thread = $this->withToken($firstToken)->postJson('/api/v2/admin/association/chat/threads', ['operation_id' => (string) Str::uuid(), 'subject' => 'Staff group', 'kind' => 'group', 'members' => [$second->id]])->assertOk()->json('data.record');
        $message = $this->send('/api/v2/admin/association', $thread['id'])->assertOk()->json('data.message_id');
        $this->withToken($this->token($second))->postJson('/api/v2/admin/association/threads/'.$thread['id'].'/presence', ['read_through' => 999999, 'typing' => true])->assertOk();
        $this->assertSame($message, DB::table('association_thread_members')->where('thread_id', $thread['id'])->where('account_id', $second->id)->value('read_through'));
        $this->withToken($this->token($third))->getJson('/api/v2/admin/association/threads/'.$thread['id'])->assertNotFound();
        $current = $this->withToken($firstToken)->getJson('/api/v2/admin/association/threads/'.$thread['id'])->assertOk()->json('data.record');
        $this->postJson('/api/v2/admin/association/threads/'.$thread['id'].'/action', ['action' => 'members', 'operation_id' => (string) Str::uuid(), 'reason' => 'تعديل المجموعة', 'expected_revision' => $current['_revision'], 'members' => [$third->id]])->assertOk();
        $this->withToken($this->token($second))->getJson('/api/v2/admin/association/threads/'.$thread['id'])->assertNotFound();
        $this->withToken($this->token($third))->getJson('/api/v2/admin/association/threads/'.$thread['id'])->assertOk()->assertJsonPath('data.messages.0.id', $message);
    }
}
