<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class EgyptAdministrativeDivisionsSeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode(file_get_contents(resource_path('association/egypt_administrative.json')), true, 512, JSON_THROW_ON_ERROR);
        $counts = array_map('count', array_intersect_key($data, array_flip(['governorates', 'cities', 'areas'])));
        if ($counts !== ['governorates' => 27, 'cities' => 402, 'areas' => 5866]) {
            throw new \RuntimeException('Unexpected CAPMAS/OCHA administrative dataset counts.');
        }

        DB::transaction(function () use ($data, $counts): void {
            $key = 'reference.egypt_administrative_2025';
            if (DB::table('association_preferences')->where('key', $key)->lockForUpdate()->exists()) { return; }
            foreach (array_keys($counts) as $table) {
                if (DB::table($table)->exists()) { throw new \RuntimeException('Existing location records must be reconciled before importing Egypt reference data.'); }
            }

            $governorates = [];
            $cities = [];
            $timestamp = now();
            foreach ($data['governorates'] as $row) {
                $governorates[$row['code']] = DB::table('governorates')->insertGetId(['name' => $row['name'], 'created_at' => $timestamp, 'updated_at' => $timestamp]);
            }
            foreach ($data['cities'] as $row) {
                $cities[$row['code']] = DB::table('cities')->insertGetId(['name' => $row['name'], 'governorate_id' => $governorates[$row['parent']], 'created_at' => $timestamp, 'updated_at' => $timestamp]);
            }
            foreach (array_chunk($data['areas'], 250) as $chunk) {
                DB::table('areas')->insert(array_map(fn ($row) => ['name' => $row['name'], 'city_id' => $cities[$row['parent']], 'created_at' => $timestamp, 'updated_at' => $timestamp], $chunk));
            }
            DB::table('association_preferences')->insert(['key' => $key, 'value' => json_encode(['source' => $data['source'], 'counts' => $counts], JSON_THROW_ON_ERROR), 'updated_at' => $timestamp]);
        });
        $this->command?->info('Egypt CAPMAS/OCHA reference data ready (27 governorates, 402 districts, 5,866 areas).');
    }
}
