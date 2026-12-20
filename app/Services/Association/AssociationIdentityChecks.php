<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use App\Models\FamilyMember;
use App\Models\TelegramUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class AssociationIdentityChecks
{
    private const COLUMNS = ['الاسم', 'رقم الهوية', 'عدد الاستفادة', 'تاريخ آخر فعالية', 'نوع المطابقة'];

    public function __construct(private AssociationAccess $access, private AssociationRecords $records,
        private AssociationIdentities $identities, private AssociationSheetRows $sheets) {}

    public function dataset(AppAccount $account, object $grant, string $uploadId): array
    {
        $this->access->require($account, 'beneficiaries', 'import');
        $upload = DB::table('association_uploads')->where(['id' => $uploadId, 'account_id' => $account->id,
            'module' => 'beneficiaries', 'field' => '_import', 'context' => 'admin'])->first() ?? abort(404);
        abort_unless(Storage::disk('local')->exists($upload->path), 404);
        $sheet = $this->sheets->read(Storage::disk('local')->path($upload->path), $upload->name, config('association.import_row_limit'));
        abort_unless(count($sheet) > 1, 422, 'import_sheet_is_empty');
        array_shift($sheet);

        $input = [];
        foreach ($sheet as $cells) {
            if (! array_filter($cells, fn ($value) => trim((string) $value) !== '')) { continue; }
            $identity = preg_replace('/[^0-9]/', '', $this->identities->normalize((string) ($cells[1] ?? '')));
            $input[] = ['name' => (string) ($cells[0] ?? ''), 'identity' => $identity];
        }
        $ids = array_values(array_unique(array_filter(array_column($input, 'identity'))));
        $people = $this->records->query('beneficiaries', $grant);
        $owners = (clone $people)->whereIn('national_id', $ids)->get()->keyBy('national_id');
        $family = FamilyMember::whereIn('national_id', $ids)->whereIn('telegram_user_id', (clone $people)->select('telegram_users.id'))->get()->keyBy('national_id');
        $parents = (clone $people)->whereIn('id', $family->pluck('telegram_user_id'))->get()->keyBy('id');
        $allPeople = $owners->values()->concat($parents->values())->unique('id');
        $dates = DB::table('message_logs')->join('events', 'events.id', '=', 'message_logs.event_id')
            ->whereIn('message_logs.telegram_user_id', $allPeople->pluck('id'))->whereNull('message_logs.deleted_at')
            ->whereNull('events.deleted_by')
            ->whereIn('events.id', \App\Models\Event::query()->select('events.id'))
            ->groupBy('message_logs.telegram_user_id')->selectRaw('message_logs.telegram_user_id, MAX(events.event_date) as last_event')
            ->pluck('last_event', 'telegram_user_id');

        $rows = [];
        foreach ($input as $row) {
            $identity = $row['identity'];
            $person = $owners->get($identity);
            $type = 'صاحب الطلب';
            if (! $person && $family->has($identity)) {
                $person = $parents->get($family->get($identity)->telegram_user_id);
                $type = 'مرافق';
            }
            $values = [$row['name'], $identity ?: 'لا يوجد رقم هوية', 'غير موجود', 'غير موجود', 'غير موجود'];
            if ($identity === '') {
                $values = [$row['name'], 'لا يوجد رقم هوية', 'غير متوفر', 'غير متوفر', 'لا يوجد رقم هوية'];
            } elseif ($person instanceof TelegramUser) {
                $last = $dates->get($person->id);
                $values = [$row['name'], $identity, $person->benefit_count ?? 0,
                    $last ? \Carbon\Carbon::parse($last)->format('d/m/Y') : 'لا توجد استفادة', $type];
            }
            $rows[] = array_combine(self::COLUMNS, $values);
        }

        return ['columns' => self::COLUMNS, 'count' => count($rows), 'last' => null, 'rows' => function () use ($rows) { yield from $rows; }];
    }
}
