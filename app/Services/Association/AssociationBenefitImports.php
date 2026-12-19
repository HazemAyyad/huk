<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use App\Models\MessageLog;
use App\Models\TelegramUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class AssociationBenefitImports
{
    public function __construct(private AssociationAccess $access, private AssociationRecords $records,
        private AssociationEntities $entities, private AssociationOperations $operations, private AssociationSheetRows $sheets,
        private AssociationIdentities $identities, private AssociationDeliveryFacts $deliveries) {}

    private function grant(AppAccount $account): object
    {
        $grant = $this->access->require($account, 'deliveries', 'import');
        abort_unless($this->access->allows($grant, 'deliveries', 'confirm') && $this->access->allows($grant, 'deliveries', 'override'), 403);
        return $grant;
    }

    private function event(object $grant, int $id, bool $lock = false)
    {
        $event = $this->records->query('events', $grant)->whereKey($id)->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        abort_if($event->is_archived || ! $this->entities->eventEnd($event)->isFuture(), 409, 'event_inactive');
        return $event;
    }

    public function preview(AppAccount $account, array $input): array
    {
        $grant = $this->grant($account);
        $data = Validator::make($input, ['upload_id' => 'required|uuid', 'event_id' => 'required|integer|min:1', 'reason' => 'required|string|min:3|max:2000'])->validate();
        $event = $this->event($grant, $data['event_id']);
        $upload = DB::table('association_uploads')->where('id', $data['upload_id'])->where('account_id', $account->id)->where('module', 'deliveries')->where('field', '_import')->first() ?? abort(404);
        $sheet = $this->sheets->read(Storage::disk('local')->path($upload->path), $upload->name, config('association.import_row_limit'));
        abort_unless(count($sheet) > 1, 422, 'import_sheet_is_empty');
        array_shift($sheet);
        $rows = []; $errors = []; $seen = [];
        foreach ($sheet as $index => $cells) {
            $identity = $this->identities->normalize((string) ($cells[0] ?? ''));
            if ($identity === '') { continue; }
            $person = $this->access->beneficiaryQuery($grant)->where('national_id', $identity)->first();
            if (! $person || isset($seen[$identity])) {
                $errors[] = ['row' => $index + 2, 'errors' => ['national_id' => ['هوية غير موجودة ضمن النطاق أو مكررة.']]];
                continue;
            }
            $seen[$identity] = true;
            $received = MessageLog::where('event_id', $event->id)->where('telegram_user_id', $person->id)->where('message_type', 'received')->exists();
            $rows[] = ['row' => $index + 2, 'id' => $person->id, 'record' => ['national_id' => $identity, 'full_name' => $person->full_name], 'received' => $received];
        }
        $payload = json_encode(['event_id' => $event->id, 'reason' => $data['reason'], 'rows' => $rows, 'errors' => $errors], JSON_THROW_ON_ERROR);
        $id = (string) Str::uuid();
        DB::table('association_import_previews')->insert(['id' => $id, 'account_id' => $account->id, 'module' => 'deliveries', 'payload' => $payload,
            'sha256' => hash('sha256', $payload), 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        return ['preview_id' => $id, 'can_apply' => $rows !== [] && $errors === [], 'total_rows' => count($rows) + count($errors), 'valid_rows' => count($rows),
            'creates' => count(array_filter($rows, fn ($row) => ! $row['received'])), 'updates' => 0, 'errors' => $errors, 'sample' => array_slice($rows, 0, 30)];
    }

    public function apply(AppAccount $account, array $input): array
    {
        $grant = $this->grant($account);
        Validator::make($input, ['preview_id' => 'required|uuid'])->validate();
        return $this->operations->run($account, 'deliveries.import', $input, function () use ($account, $grant, $input): array {
            $preview = DB::table('association_import_previews')->where('id', $input['preview_id'])->where('module', 'deliveries')->where('account_id', $account->id)->lockForUpdate()->first() ?? abort(404);
            abort_if($preview->applied_at || \Carbon\CarbonImmutable::parse($preview->expires_at)->isPast(), 409, 'import_preview_expired');
            abort_unless(hash_equals($preview->sha256, hash('sha256', $preview->payload)), 409, 'import_preview_corrupt');
            $payload = json_decode($preview->payload, true, 512, JSON_THROW_ON_ERROR);
            abort_unless($payload['rows'] && ! $payload['errors'], 422, 'import_has_invalid_rows');
            $event = $this->event($grant, $payload['event_id'], true);
            $staff = $this->access->staff($grant);
            $imported = 0;
            foreach ($payload['rows'] as $row) {
                $this->access->beneficiary($grant, $row['id']);
                $person = TelegramUser::whereKey($row['id'])->lockForUpdate()->firstOrFail();
                abort_unless($person->national_id === $row['record']['national_id'], 409, 'identity_changed');
                if (MessageLog::where('event_id', $event->id)->where('telegram_user_id', $person->id)->where('message_type', 'received')->exists()) { continue; }
                $invitation = MessageLog::where('event_id', $event->id)->where('telegram_user_id', $person->id)->where('message_type', 'invitation')
                    ->whereIn('delivery_status', ['manual', 'sent'])->whereNotIn('id', DB::table('association_invitation_states')->whereNotNull('withdrawn_at')->select('message_log_id'))->first();
                if ($invitation) {
                    $receipt = $this->deliveries->apply($staff, $invitation->id, now(), true)['receipt'];
                } else {
                    $receipt = MessageLog::create(['telegram_user_id' => $person->id, 'event_id' => $event->id, 'sent_by' => $staff->id,
                        'sender_type' => $staff->name, 'message' => 'تم تسجيل الاستفادة عبر رفع كشف', 'message_type' => 'received', 'delivery_status' => 'manual',
                        'sent_at' => now(), 'is_override' => true, 'override_by' => $staff->id]);
                    $person->increment('benefit_count');
                }
                $this->operations->audit($account, $grant, 'deliveries', $receipt->id, 'import_delivery', null, ['beneficiary_id' => $person->id, 'event_id' => $event->id], $payload['reason']);
                $imported++;
            }
            DB::table('association_import_previews')->where('id', $preview->id)->update(['applied_at' => now(), 'updated_at' => now()]);
            return ['imported' => $imported, 'skipped' => count($payload['rows']) - $imported];
        });
    }
}
