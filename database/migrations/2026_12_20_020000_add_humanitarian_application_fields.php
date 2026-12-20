<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FIELDS = [
        'family_breadwinners' => ['location' => 'text'],
        'stranded_families' => ['location' => 'text'],
        'injured_cases' => ['location' => 'text'],
        'patient_cases' => [
            'location' => 'text',
            'disease_name' => 'text',
            'diagnosis_date' => 'date',
            'disease_caused_disability' => 'boolean',
            'disability_type' => 'string',
            'received_treatment_from_haq' => 'boolean',
            'treatment_type' => 'text',
        ],
    ];

    public function up(): void
    {
        foreach (self::FIELDS as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $missing = array_diff_key($fields, array_flip(Schema::getColumnListing($table)));
            if ($missing === []) {
                continue;
            }
            Schema::table($table, function (Blueprint $schema) use ($missing): void {
                foreach ($missing as $column => $type) {
                    $schema->{$type}($column)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback would remove submitted humanitarian application details.');
    }
};
