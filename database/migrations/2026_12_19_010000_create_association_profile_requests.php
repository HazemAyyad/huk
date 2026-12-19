<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('association_family_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('beneficiary_id')->index();
            $table->string('national_id');
            $table->json('record');
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('family_member_id')->nullable();
            $table->timestamps();
        });
        Schema::create('association_category_codes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('beneficiary_id')->index();
            $table->unsignedBigInteger('category_id');
            $table->string('code_hash', 64)->unique();
            $table->unsignedBigInteger('issued_by');
            $table->timestamp('expires_at');
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('association_enrollment_codes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('beneficiary_id')->index();
            $table->string('code_hash', 64)->unique();
            $table->unsignedBigInteger('issued_by');
            $table->timestamp('expires_at');
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('association_email_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('purpose', 20);
            $table->string('email');
            $table->unsignedBigInteger('subject_id');
            $table->string('code_hash');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['purpose', 'email', 'subject_id'], 'association_email_code_subject');
        });
        DB::table('permissions')->insertOrIgnore(['name' => 'import_association_deliveries', 'created_at' => now(), 'updated_at' => now()]);
        $super = DB::table('roles')->where('name', 'superadmin')->value('id');
        if ($super) {
            $memberships = DB::table('app_admin_memberships')->join('app_accounts', 'app_accounts.id', '=', 'app_admin_memberships.app_account_id')
                ->whereIn('app_accounts.user_id', DB::table('role_user')->where('role_id', $super)->where('user_type', (new \App\Models\User())->getMorphClass())->select('user_id'))
                ->select('app_admin_memberships.id', 'app_admin_memberships.permissions')->get();
            foreach ($memberships as $membership) {
                $permissions = json_decode($membership->permissions, true) ?: [];
                if (in_array('association.deliveries.confirm', $permissions, true) && in_array('association.deliveries.override', $permissions, true)) {
                    DB::table('app_admin_memberships')->where('id', $membership->id)->update(['permissions' => json_encode(array_values(array_unique([...$permissions, 'association.deliveries.import']))), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('association_email_codes');
        Schema::dropIfExists('association_enrollment_codes');
        Schema::dropIfExists('association_category_codes');
        Schema::dropIfExists('association_family_requests');
    }
};
