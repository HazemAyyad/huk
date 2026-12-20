<?php

namespace App\Services\Association;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MeatRegistrationAvailability
{
    private const KEY = 'legacy.meat_check_status';

    public function status(): string
    {
        $stored = Schema::hasTable('association_preferences') ? DB::table('association_preferences')->where('key', self::KEY)->value('value') : null;
        return $stored === null ? Cache::get('meat_check_status', 'open') : json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
    }

    public function change(?bool $open = null): array
    {
        if (! Schema::hasTable('association_preferences')) {
            $before = $this->status();
            $status = ($open ?? $before !== 'open') ? 'open' : 'closed';
            Cache::forever('meat_check_status', $status);
            return ['before' => $before, 'status' => $status];
        }
        return DB::transaction(function () use ($open): array {
            DB::table('association_preferences')->insertOrIgnore(['key' => self::KEY, 'value' => json_encode(Cache::get('meat_check_status', 'open')), 'updated_at' => now()]);
            $stored = DB::table('association_preferences')->where('key', self::KEY)->lockForUpdate()->first();
            $before = json_decode($stored->value, true, 512, JSON_THROW_ON_ERROR);
            $status = ($open ?? $before !== 'open') ? 'open' : 'closed';
            DB::table('association_preferences')->where('key', self::KEY)->update(['value' => json_encode($status), 'updated_at' => now()]);
            return ['before' => $before, 'status' => $status];
        });
    }
}
