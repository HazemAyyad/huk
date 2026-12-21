<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_accounts', function (Blueprint $table): void {
            $table->string('apple_subject')->nullable()->unique();
            $table->text('apple_refresh_token')->nullable();
        });
        Schema::create('app_apple_challenges', function (Blueprint $table): void {
            $table->string('nonce_hash', 64)->primary();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_apple_challenges');
        Schema::table('app_accounts', function (Blueprint $table): void {
            $table->dropUnique(['apple_subject']);
            $table->dropColumn(['apple_subject', 'apple_refresh_token']);
        });
    }
};
