<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use App\Models\User;
use App\Services\Religious\AppSessionProof;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

final class AssociationLegacyForms
{
    private const FORMS = [
        'wheelchair' => ['طلب كرسي متحرك', 'Wheelchair request', 'wheelchair', ['wheelchair', 'wheelchair/check-id', 'wheelchair/register', 'wheelchair/success'], 'wheelchair_requests', 'national_id'],
        'sacrifice' => ['تسجيل الأضاحي', 'Eid sacrifice registration', 'Eid-al-Adha-Mubarak', ['Eid-al-Adha-Mubarak', 'meat-check', 'meat-register', 'meat-submit', 'check-national-id'], 'meat_registrations', 'telegram_user_id'],
        'photographer' => ['طلب تطوع مصور', 'Photographer application', 'photographer-ad', ['photographer-ad', 'photographer-ad/form'], 'photographer_applications', 'national_id'],
        'orphan-details' => ['استكمال بيانات الأيتام', 'Orphan details', 'detail-cases/orphans/create', ['detail-cases/orphans/create', 'detail-cases/orphans/store'], 'orphan_cases', 'telegram_user_id'],
        'amputation-details' => ['استكمال بيانات البتر', 'Amputation details', 'detail-cases/amputation/create', ['detail-cases/amputation/create', 'detail-cases/amputation/store'], 'amputation_detail_cases', 'telegram_user_id'],
        'orphans' => ['طلب كفالة الأيتام', 'Orphan application', 'users/humanitarian-cases/orphans/create', ['users/humanitarian-cases/orphans/create', 'users/humanitarian-cases/orphans/store'], 'guardians', 'user_id'],
        'amputation' => ['طلب حالة بتر', 'Amputation application', 'users/humanitarian-cases/amputation-cases/create', ['users/humanitarian-cases/amputation-cases/create', 'users/humanitarian-cases/amputation-cases/store'], 'amputation_cases', 'user_id'],
        'housing' => ['طلب سكن تضامني', 'Solidarity housing', 'users/humanitarian-cases/solidarity-housing/create', ['users/humanitarian-cases/solidarity-housing/create', 'users/humanitarian-cases/solidarity-housing/store'], 'solidarity_housings', 'user_id'],
        'breadwinner' => ['طلب أسرة فاقدة المعيل', 'Family without a breadwinner', 'users/humanitarian-cases/family-breadwinners/create', ['users/humanitarian-cases/family-breadwinners/create', 'users/humanitarian-cases/family-breadwinners/store'], 'families_without_breadwinner', 'user_id'],
        'stranded' => ['طلب أسرة عالقة', 'Stranded family', 'users/humanitarian-cases/stranded-families/create', ['users/humanitarian-cases/stranded-families/create', 'users/humanitarian-cases/stranded-families/store'], 'stranded_families', 'user_id'],
        'injured' => ['طلب حالة جريح', 'Injured person', 'users/humanitarian-cases/injured-cases/create', ['users/humanitarian-cases/injured-cases/create', 'users/humanitarian-cases/injured-cases/store'], 'injured_cases', 'user_id'],
        'patient' => ['طلب حالة مرضية', 'Patient application', 'users/humanitarian-cases/patient-cases/create', ['users/humanitarian-cases/patient-cases/create', 'users/humanitarian-cases/patient-cases/store'], 'sick_cases', 'user_id'],
    ];

    public function __construct(private AssociationPortal $portal, private AssociationGeography $geography, private AppSessionProof $proof) {}

    public function definition(string $form): array
    {
        return self::FORMS[$form] ?? abort(404);
    }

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

    public function items(AppAccount $account): array
    {
        $person = $this->portal->person($account);
        $items = [];
        foreach (self::FORMS as $key => [$title, $english, $entry, $paths, $table, $owner]) {
            if (! Schema::hasTable($table) || ! $this->eligible($key, $person)) { continue; }
            $ownerId = match ($owner) { 'user_id' => $account->user_id, 'telegram_user_id' => $person->id, default => $person->national_id };
            $query = DB::table($table)->where($owner, $ownerId);
            if (Schema::hasColumn($table, 'deleted_at')) { $query->whereNull('deleted_at'); }
            $record = $query->latest('id')->first();
            $status = $record ? ($record->status ?? 'submitted') : null;
            $accepting = $key !== 'sacrifice' || app(MeatRegistrationAvailability::class)->status() === 'open';
            $items[] = ['key' => $key, 'title' => $title, 'title_en' => $english, 'status' => $status, 'accepting' => $accepting,
                'can_open' => ($accepting && ! $record) || in_array($key, ['orphan-details', 'amputation-details'], true)];
        }
        return $items;
    }

    public function issue(AppAccount $account, string $form): array
    {
        $item = collect($this->items($account))->firstWhere('key', $form);
        abort_unless($item && $item['can_open'], 403, 'legacy_form_unavailable');
        $ticket = Str::random(64);
        Cache::put('association:legacy-ticket:'.hash('sha256', $ticket), ['account' => $account->id, 'token' => $account->currentAccessToken()->id, 'form' => $form], now()->addMinute());
        return ['url' => route('association.legacy.open', ['form' => $form]), 'ticket' => $ticket, 'paths' => $this->definition($form)[3]];
    }

    public function consume(string $form, string $ticket): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/D', $ticket), 403);
        $key = 'association:legacy-ticket:'.hash('sha256', $ticket);
        $session = Cache::lock($key.':lock', 10)->block(3, fn () => Cache::pull($key));
        abort_unless(is_array($session) && $session['form'] === $form, 403);
        $session['expires'] = now()->addMinutes(30)->timestamp;
        $this->owner($session);
        return $session;
    }

    public function owner(array $session): User
    {
        abort_unless(($session['expires'] ?? 0) > now()->timestamp, 401, 'legacy_form_session_expired');
        $account = AppAccount::find($session['account'] ?? null);
        $token = PersonalAccessToken::find($session['token'] ?? null);
        abort_unless($account && $token && $token->tokenable_type === $account->getMorphClass() && (int) $token->tokenable_id === $account->id &&
            $this->proof->valid($account, $token) && $this->geography->authorized($account, $token), 403);
        $person = $this->portal->person($account);
        abort_unless($this->eligible($session['form'], $person), 403);
        return User::findOrFail($account->user_id);
    }

    public function permits(string $form, string $path, string $method): bool
    {
        $path = trim($path, '/');
        $path = preg_replace('~^(ar|en)/~', '', $path);
        if ($method === 'GET' && preg_match('~^(governorates/get|[0-9]+/(cities|areas)/get)$~D', $path)) { return true; }
        return in_array($method, ['GET', 'POST', 'HEAD'], true) && in_array($path, $this->definition($form)[3], true);
    }
}
