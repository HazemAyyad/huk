<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('religious_accounts', function (Blueprint $table): void {
            $table->string('facebook_subject', 255)->nullable()->unique('religious_facebook_subject_unique');
            $table->string('profile_photo_path', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('religious_accounts', function (Blueprint $table): void {
            $table->dropUnique('religious_facebook_subject_unique');
            $table->dropColumn(['facebook_subject', 'profile_photo_path']);
        });
    }
};
