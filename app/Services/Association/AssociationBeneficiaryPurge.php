<?php

namespace App\Services\Association;

use App\Models\AppAccount;
use App\Models\TelegramUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AssociationBeneficiaryPurge
{
    public function run(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $person = TelegramUser::onlyTrashed()->withoutGlobalScope('association_deleted')->whereKey($id)->lockForUpdate()->firstOrFail();
            $users = User::where('telegram_user_id', $id)->lockForUpdate()->get();
            foreach ($users as $user) {
                abort_if($user->roles()->exists(), 409, 'beneficiary_has_staff_account');
                if (Schema::hasTable('app_accounts')) {
                    $account = AppAccount::where('user_id', $user->id)->lockForUpdate()->first();
                    if ($account) {
                        $account->tokens()->delete();
                        $account->forceFill(['user_id' => null, 'association_enabled' => false, 'active' => $account->active && $account->religious_enabled && $account->religious_account_id !== null])->save();
                    }
                }
                $user->forceDelete();
            }
            $person->familyMembers()->withoutGlobalScope('association_deleted')->forceDelete();
            $person->notes()->withoutGlobalScope('association_deleted')->forceDelete();
            $person->categories()->detach();
            $person->forceDelete();
        });
    }
}
