<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['family_breadwinners', 'stranded_families', 'injured_cases', 'patient_cases'];
    private const FLAGS = ['is_reviewed', 'is_sent_for_attendance', 'is_attended', 'is_benefited'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $missing = array_diff(self::FLAGS, Schema::getColumnListing($table));
            if ($missing === []) {
                continue;
            }
            Schema::table($table, function (Blueprint $schema) use ($missing): void {
                foreach ($missing as $column) {
                    $schema->boolean($column)->default(false);
                }
            });
            if (in_array('is_reviewed', $missing, true)) {
                DB::table($table)->whereNotNull('deserves_support')->update(['is_reviewed' => true]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback would discard humanitarian review and fulfillment history.');
    }
};
