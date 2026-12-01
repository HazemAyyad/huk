<?php

namespace App\Services\Religious;

use App\Models\AppAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AppAccountDirectory
{
    public function listing(Request $request): array
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:100000',
            'type' => 'nullable|in:religious,association,association_and_religious,none',
            'status' => 'nullable|in:active,inactive', 'participation' => 'nullable|in:available,suspended',
        ]);
        abort_unless(Schema::hasTable('app_accounts'), 503, 'خدمة هذا القسم تحتاج تهيئة على الخادم');
        $rows = DB::table('app_accounts as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('religious_accounts as r', 'r.id', '=', 'a.religious_account_id')
            ->select('a.id', 'a.religious_account_id', 'a.active', 'a.association_enabled', 'a.religious_enabled', 'a.created_at')
            ->selectRaw("COALESCE(NULLIF(r.name, ''), u.name) as name")
            ->selectRaw("COALESCE(NULLIF(r.email, ''), u.email) as email")
            ->addSelect('u.email as association_email')
            ->selectRaw("CASE WHEN a.association_enabled = 1 AND a.user_id IS NOT NULL AND a.religious_enabled = 1 AND a.religious_account_id IS NOT NULL THEN 'association_and_religious'
                WHEN a.religious_enabled = 1 AND a.religious_account_id IS NOT NULL THEN 'religious'
                WHEN a.association_enabled = 1 AND a.user_id IS NOT NULL THEN 'association' ELSE 'none' END as account_type");

        $phoneColumns = [];
        if (Schema::hasColumn('users', 'telegram_user_id') && Schema::hasTable('telegram_users')) {
            foreach (['whatsapp', 'egypt_number', 'telegram_number'] as $column) {
                if (Schema::hasColumn('telegram_users', $column)) {
                    $phoneColumns[] = "NULLIF(t.$column, '')";
                }
            }
        }
        if ($phoneColumns) {
            $rows->leftJoin('telegram_users as t', 't.id', '=', 'u.telegram_user_id');
            $rows->selectRaw('COALESCE('.implode(', ', $phoneColumns).', NULL) as phone');
        } else {
            $rows->selectRaw('NULL as phone');
        }
        if (Schema::hasTable('religious_community_accounts')) {
            $rows->leftJoin('religious_community_accounts as c', 'c.account_id', '=', 'a.religious_account_id')
                ->selectRaw('COALESCE(c.suspended, 0) as suspended');
        } else {
            $rows->selectRaw('0 as suspended');
        }

        $activity = [];
        foreach (['association_devices', 'association_usage_days'] as $table) {
            if (Schema::hasTable($table)) {
                $activity[] = DB::table($table)->select('account_id')->selectRaw('MAX(last_seen_at) as seen_at')->groupBy('account_id');
            }
        }
        if (Schema::hasTable('personal_access_tokens')) {
            $activity[] = DB::table('personal_access_tokens')->where('tokenable_type', (new AppAccount)->getMorphClass())
                ->select('tokenable_id as account_id')->selectRaw('MAX(last_used_at) as seen_at')->groupBy('tokenable_id');
        }
        if ($activity) {
            $union = array_shift($activity);
            foreach ($activity as $query) {
                $union->unionAll($query);
            }
            $lastSeen = DB::query()->fromSub($union, 'activity')->select('account_id')->selectRaw('MAX(seen_at) as last_seen_at')->groupBy('account_id');
            $rows->leftJoinSub($lastSeen, 'seen', 'seen.account_id', '=', 'a.id')->addSelect('seen.last_seen_at');
        } else {
            $rows->selectRaw('NULL as last_seen_at');
        }

        $directory = DB::query()->fromSub($rows, 'directory');
        $counts = (clone $directory)->select('account_type')->selectRaw('COUNT(*) as total')->groupBy('account_type')->pluck('total', 'account_type')->all();
        $counts = array_map('intval', array_replace(array_fill_keys(['religious', 'association', 'association_and_religious', 'none'], 0), $counts));
        $counts['all'] = array_sum($counts);
        if (($search = trim($filters['q'] ?? '')) !== '') {
            $directory->where(function ($query) use ($search): void {
                foreach (['name', 'email', 'association_email', 'phone'] as $column) {
                    // Treat wildcard characters as literal user input.
                    $query->orWhereRaw("LOWER($column) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%']);
                }
                if (ctype_digit($search)) {
                    $query->orWhere('id', $search);
                }
            });
        }
        if (! empty($filters['type'])) {
            $directory->where('account_type', $filters['type']);
        }
        if (! empty($filters['status'])) {
            $directory->where('active', $filters['status'] === 'active');
        }
        if (! empty($filters['participation'])) {
            $directory->whereNotNull('religious_account_id')->where('suspended', $filters['participation'] === 'suspended');
        }
        $page = $directory->orderByDesc('id')->paginate(30);
        $items = array_map(function ($row): array {
            $item = (array) $row;
            foreach (['active', 'association_enabled', 'religious_enabled', 'suspended'] as $key) {
                $item[$key] = (bool) $item[$key];
            }
            foreach (['created_at', 'last_seen_at'] as $key) {
                $item[$key] = $item[$key] ? CarbonImmutable::parse($item[$key], config('app.timezone'))->toIso8601String() : null;
            }

            return $item;
        }, $page->items());

        return ['items' => $items, 'fields' => [], 'can_create' => false, 'can_edit' => false, 'managed' => false,
            'total' => $page->total(), 'page' => $page->currentPage(), 'has_more' => $page->hasMorePages(), 'counts' => $counts];
    }
}
