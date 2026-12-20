<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('association_calls', function (Blueprint $table): void {
            $table->unsignedBigInteger('thread_id')->nullable()->index();
        });
        Schema::create('association_call_participants', function (Blueprint $table): void {
            $table->uuid('call_id');
            $table->unsignedBigInteger('account_id')->index();
            $table->string('status', 20);
            $table->timestamps();
            $table->primary(['call_id', 'account_id']);
            $table->foreign('call_id')->references('id')->on('association_calls')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('association_call_participants');
        Schema::table('association_calls', function (Blueprint $table): void {
            $table->dropIndex(['thread_id']);
            $table->dropColumn('thread_id');
        });
    }
};
