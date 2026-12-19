<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use App\Models\Category;
use App\Models\TelegramUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class AssociationProfileRequests
{
    public function __construct(private AssociationPortal $portal, private AssociationAccess $access,
        private AssociationOperations $operations, private AssociationIdentities $identities,
        private AssociationEntities $entities, private AssociationNotifications $notifications) {}

    private function requests(int $beneficiary): array
    {
        return DB::table('association_family_requests')->where('beneficiary_id', $beneficiary)->orderByDesc('id')->get()
            ->map(fn ($row) => [...(array) $row, 'record' => json_decode($row->record, true, 512, JSON_THROW_ON_ERROR)])->all();
    }

    public function own(AppAccount $account): array
    {
        return ['items' => $this->requests($this->portal->person($account)->id)];
    }

    public function staff(AppAccount $account, int $beneficiary): array
    {
        $grant = $this->access->require($account, 'family-members', 'view');
        $this->access->beneficiary($grant, $beneficiary);
        return ['items' => $this->requests($beneficiary), 'can_review' => $this->access->allows($grant, 'family-members', 'create')];
    }

    public function submit(AppAccount $account, array $input): array
    {
        $person = $this->portal->person($account);
        $record = Validator::make($input, ['full_name' => 'required|string|max:255', 'national_id' => 'required|string|max:30',
            'relation' => 'required|string|max:100', 'birth_date' => 'nullable|date|before_or_equal:today'])->validate();
        $record['national_id'] = $this->identities->normalize($record['national_id']);
        Validator::make($record, ['national_id' => 'required|regex:/^[0-9]{9}$/D'])->validate();
        return $this->operations->run($account, 'family_request.submit', $input, function () use ($account, $person, $record): array {
            TelegramUser::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $this->identities->lock([$record['national_id']]);
            $this->identities->available($record['national_id']);
            abort_if(DB::table('association_family_requests')->where('beneficiary_id', $person->id)->where('national_id', $record['national_id'])->where('status', 'pending')->exists(), 409, 'family_request_already_pending');
            $id = DB::table('association_family_requests')->insertGetId(['beneficiary_id' => $person->id, 'national_id' => $record['national_id'],
                'record' => json_encode($record, JSON_THROW_ON_ERROR), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            $this->operations->audit($account, (object) ['staff_id' => null], 'family-members', $id, 'family_request_submitted');
            return ['request_id' => $id];
        });
    }

    public function review(AppAccount $account, int $beneficiary, int $id, array $input): array
    {
        $grant = $this->access->require($account, 'family-members', 'create');
        $this->access->beneficiary($grant, $beneficiary);
        $data = Validator::make($input, ['decision' => 'required|in:approved,rejected', 'reason' => 'required|string|min:3|max:2000'])->validate();
        return $this->operations->run($account, 'family_request.'.$id.'.review', $input, function () use ($account, $grant, $beneficiary, $id, $data): array {
            $request = DB::table('association_family_requests')->where('beneficiary_id', $beneficiary)->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            abort_unless($request->status === 'pending', 409, 'family_request_already_reviewed');
            $member = null;
            if ($data['decision'] === 'approved') {
                $record = json_decode($request->record, true, 512, JSON_THROW_ON_ERROR);
                $result = $this->entities->save($account, 'family-members', ['operation_id' => (string) Str::uuid(), 'record' => [...$record, 'telegram_user_id' => $beneficiary]]);
                $member = $result['record']['id'];
            }
            DB::table('association_family_requests')->where('id', $id)->update(['status' => $data['decision'], 'reason' => $data['reason'],
                'reviewed_by' => $grant->staff_id, 'family_member_id' => $member, 'updated_at' => now()]);
            $this->operations->audit($account, $grant, 'family-members', $id, 'family_request_'.$data['decision'], null, ['family_member_id' => $member], $data['reason']);
            $this->notifications->beneficiary($beneficiary, $grant->staff_id, 'طلب إضافة فرد أسرة', $data['decision'] === 'approved' ? 'تم اعتماد إضافة فرد الأسرة.' : 'تم رفض الطلب: '.$data['reason'], ['type' => 'profile']);
            return ['request_id' => $id, 'status' => $data['decision']];
        });
    }

    public function issueCode(AppAccount $account, int $beneficiary, array $input): array
    {
        $grant = $this->access->require($account, 'beneficiaries', 'update');
        $this->access->beneficiary($grant, $beneficiary);
        $data = Validator::make($input, ['category_id' => 'required|integer|min:1'])->validate();
        abort_unless($this->access->global($grant) || in_array((int) $data['category_id'], $this->access->categories($grant), true), 403);
        $category = Category::where('is_active', true)->findOrFail($data['category_id']);
        $code = Str::upper(Str::random(16));
        $expires = now()->addDays(7);
        DB::transaction(function () use ($account, $grant, $beneficiary, $category, $code, $expires): void {
            DB::table('association_category_codes')->insert(['beneficiary_id' => $beneficiary, 'category_id' => $category->id,
                'code_hash' => hash('sha256', $code), 'issued_by' => $grant->staff_id, 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);
            $this->operations->audit($account, $grant, 'categories', $category->id, 'category_code_issued', null, ['beneficiary_id' => $beneficiary]);
        });
        return ['code' => $code, 'expires_at' => $expires->toIso8601String()];
    }

    public function redeemCode(AppAccount $account, array $input): array
    {
        $person = $this->portal->person($account);
        $data = Validator::make($input, ['code' => 'required|string|size:16'])->validate();
        return $this->operations->run($account, 'category_code.redeem', $input, function () use ($account, $person, $data): array {
            $person = TelegramUser::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $code = DB::table('association_category_codes')->where('beneficiary_id', $person->id)->where('code_hash', hash('sha256', Str::upper($data['code'])))
                ->whereNull('redeemed_at')->where('expires_at', '>', now())->lockForUpdate()->first() ?? abort(422, 'invalid_category_code');
            $category = Category::where('is_active', true)->whereKey($code->category_id)->lockForUpdate()->firstOrFail();
            if ((int) $person->category_id !== $category->id && ! $person->categories()->whereKey($category->id)->exists()) {
                $person->categories()->attach($category->id);
                $category->increment('total_assigned');
            }
            DB::table('association_category_codes')->where('id', $code->id)->update(['redeemed_at' => now(), 'updated_at' => now()]);
            $this->operations->audit($account, (object) ['staff_id' => null], 'categories', $category->id, 'category_code_redeemed', null, ['beneficiary_id' => $person->id]);
            return ['category' => $category->name];
        });
    }
}
