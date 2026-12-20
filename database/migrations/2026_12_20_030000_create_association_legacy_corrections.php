<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('association_legacy_corrections', function (Blueprint $table): void {
            $table->id();
            $table->string('form', 50);
            $table->unsignedBigInteger('record_id');
            $table->string('field', 100);
            $table->uuid('revision');
            $table->text('reason');
            $table->unsignedBigInteger('requested_by');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['form', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('association_legacy_corrections');
    }
};
