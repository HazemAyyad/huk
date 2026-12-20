<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->resize(14);
    }

    public function down(): void
    {
        foreach ($this->columns() as $table => [$column]) {
            if (Schema::hasTable($table) && DB::table($table)->whereRaw("length($column) > ?", [9])->exists()) {
                throw new RuntimeException("Cannot narrow $table.$column while longer identities exist.");
            }
        }
        $this->resize(9);
    }

    private function resize(int $length): void
    {
        foreach ($this->columns() as $table => [$column, $nullable]) {
            if (Schema::hasTable($table)) {
                Schema::table($table, function (Blueprint $schema) use ($column, $length, $nullable): void {
                    $schema->string($column, $length)->nullable($nullable)->change();
                });
            }
        }
    }

    private function columns(): array
    {
        return [
            'family_breadwinners' => ['wife_national_id', false],
            'stranded_families' => ['head_national_id', false],
            'injured_cases' => ['national_id', true],
            'patient_cases' => ['national_id', true],
        ];
    }
};
