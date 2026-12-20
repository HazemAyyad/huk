<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AssociationLegacyForms
{
    private const FORMS = [
        'wheelchair' => ['طلب كرسي متحرك', 'Wheelchair request', 'wheelchair_requests', 'national_id'],
        'sacrifice' => ['تسجيل الأضاحي', 'Eid sacrifice registration', 'meat_registrations', 'telegram_user_id'],
        'photographer' => ['طلب تطوع مصور', 'Photographer application', 'photographer_applications', 'national_id'],
        'orphan-details' => ['استكمال بيانات الأيتام', 'Orphan details', 'orphan_cases', 'telegram_user_id'],
        'amputation-details' => ['استكمال بيانات البتر', 'Amputation details', 'amputation_detail_cases', 'telegram_user_id'],
        'orphans' => ['طلب كفالة الأيتام', 'Orphan application', 'guardians', 'user_id'],
        'amputation' => ['طلب حالة بتر', 'Amputation application', 'amputation_cases', 'user_id'],
        'housing' => ['طلب سكن تضامني', 'Solidarity housing', 'solidarity_housings', 'user_id'],
        'breadwinner' => ['طلب أسرة فاقدة المعيل', 'Family without a breadwinner', 'family_breadwinners', 'user_id'],
        'stranded' => ['طلب أسرة عالقة', 'Stranded family', 'stranded_families', 'user_id'],
        'injured' => ['طلب حالة جريح', 'Injured person', 'injured_cases', 'user_id'],
        'patient' => ['طلب حالة مرضية', 'Patient application', 'patient_cases', 'user_id'],
    ];

    public function __construct(private AssociationPortal $portal) {}

    private function eligible(string $form, object $person): bool
    {
        if ($form === 'orphan-details' || $form === 'amputation-details') {
            $profile = $form === 'orphan-details' ? 1 : 2;
            return $person->categories()->where('case_profile_id', $profile)->exists();
        }
        if ($form === 'photographer') {
            return Schema::hasTable('photographer_ads') && DB::table('photographer_ads')->where('is_active', true)->exists();
        }
        return true;
    }

    public function record(AppAccount $account, object $person, string $form): ?object
    {
        [, , $table, $owner] = self::FORMS[$form];
        $ownerId = match ($owner) {
            'user_id' => $account->user_id,
            'telegram_user_id' => $person->id,
            default => $person->national_id,
        };
        $query = DB::table($table)->where($owner, $ownerId);
        if (Schema::hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->latest('id')->first();
    }

    public function items(AppAccount $account): array
    {
        $person = $this->portal->person($account);
        $items = [];
        foreach (self::FORMS as $key => [$title, $english, $table, $owner]) {
            if (! Schema::hasTable($table)) { continue; }
            $record = $this->record($account, $person, $key);
            $eligible = $this->eligible($key, $person);
            if (! $eligible && ! $record) { continue; }
            $status = $record ? ($record->status ?? 'submitted') : null;
            $reason = $record?->rejection_reason ?? $record?->admin_note ?? null;
            if ($record && isset($record->is_reviewed)) {
                $status = (bool) $record->is_reviewed ? 'reviewed' : 'pending';
                if ($status === 'reviewed') {
                    $reason = $record->deserve_reason ?? $record->family_reason ?? null;
                }
            }
            $accepting = $eligible && ($key !== 'sacrifice' || app(MeatRegistrationAvailability::class)->status() === 'open');
            $items[] = ['key' => $key, 'title' => $title, 'title_en' => $english, 'status' => $status, 'accepting' => $accepting,
                'can_open' => $accepting || $record !== null, 'can_submit' => $accepting && ! $record,
                'reason' => $reason];
        }
        return $items;
    }
}
