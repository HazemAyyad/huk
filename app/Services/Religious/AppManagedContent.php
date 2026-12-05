<?php

namespace App\Services\Religious;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Versioned editorial drafts; public clients see only reviewed, published snapshots. */
final class AppManagedContent
{
    private const CATALOG_DEFAULTS = [
        'smart-reminders' => [['id' => 'smart', 'title' => 'محتوى التنبيهات الذكية', 'published' => false, 'item_ids' => []]],
        'calendar-policy' => [['id' => 'calendar', 'title' => 'التاريخ الهجري ومواقيت الصلاة', 'published' => false,
            'hijri_enabled' => false, 'hijri' => 0, 'fajr' => 0, 'sunrise' => 0, 'dhuhr' => 0, 'asr' => 0, 'maghrib' => 0, 'isha' => 0]],
    ];

    public function path(): string
    {
        return config('haq_app.managed_path', storage_path('app/haq-admin/content.json'));
    }

    private function seed(): array
    {
        $seed = json_decode(file_get_contents(resource_path('haq-admin/managed.json')), true, 512, JSON_THROW_ON_ERROR);
        $seed['adhkar'] = json_decode(file_get_contents(resource_path('religious/adhkar.json')), true, 512, JSON_THROW_ON_ERROR);
        $seed['articles'] = $this->defaults('articles');

        return $seed;
    }

    public function state(): array
    {
        $path = $this->path();
        if (! is_file($path)) {
            $seed = $this->seed();

            return ['revision' => 0, 'reviewed_revision' => null, 'draft' => $seed, 'published' => $seed];
        }

        $state = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $reciterAdditions = array_values(array_filter(
            $this->defaults('quran-reciters'),
            fn ($row) => $row['id'] === 'everyayah:luhaydan' || isset($row['catalog_release']),
        ));
        foreach (['draft', 'published'] as $snapshot) {
            $state[$snapshot]['articles'] ??= $this->defaults('articles');
            if (isset($state[$snapshot]['quran-reciters'])) {
                $known = array_fill_keys(array_column($state[$snapshot]['quran-reciters'], 'id'), true);
                foreach ($reciterAdditions as $row) {
                    if (! isset($known[$row['id']])) {
                        $state[$snapshot]['quran-reciters'][] = $row;
                    }
                }
            }
        }

        return $state;
    }

    public function published(): array
    {
        $document = $this->state()['published'];
        $items = array_values(array_filter($document['adhkar']['items'], fn ($row) => $row['published'] ?? true));
        $visible = array_fill_keys(array_column($items, 'id'), true);
        $groups = [];
        foreach ($document['adhkar']['groups'] as $group) {
            if (! ($group['published'] ?? true)) {
                continue;
            }
            $group['item_ids'] = array_values(array_filter($group['item_ids'], fn ($id) => isset($visible[$id])));
            if ($group['item_ids']) {
                $groups[] = $group;
            }
        }
        $document['adhkar']['items'] = $items;
        $document['adhkar']['groups'] = $groups;
        $document['articles'] = array_values(array_filter($document['articles'] ?? [], fn ($row) => $row['published'] ?? false));

        return $document;
    }

    public function change(int $revision, callable $change): array
    {
        $path = $this->path();
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $lock = fopen($path.'.lock', 'c');
        abort_unless($lock, 503, 'تعذّر فتح مخزن المحتوى');
        try {
            abort_unless(flock($lock, LOCK_EX), 503, 'تعذّر قفل مخزن المحتوى');
            $state = $this->state();
            abort_unless($state['revision'] === $revision, 409, 'تغيّر المحتوى؛ حدّث الصفحة قبل الحفظ');
            $state = $change($state);
            $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
            try {
                $encoded = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                abort_unless(file_put_contents($temporary, $encoded, LOCK_EX) === strlen($encoded), 503, 'تعذّر إكمال كتابة المحتوى');
                abort_unless(rename($temporary, $path), 503, 'تعذّر حفظ المحتوى');
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }

            return $state;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function collection(string $section): array
    {
        return match ($section) {
            'adhkar-items' => ['adhkar', 'items'], 'adhkar-groups' => ['adhkar', 'groups'],
            'sakinah', 'daily', 'audio', 'tafsirs', 'quran-reciters', 'smart-reminders', 'calendar-policy', 'articles' => [$section],
            default => abort(404),
        };
    }

    public function records(array $document, string $section): array
    {
        $keys = $this->collection($section);
        if ($section === 'tafsirs') {
            $rows = $document['tafsirs'] ?? [];
            $ids = array_column($rows, 'id');

            return [...array_filter([
                ['id' => '-1', 'title' => 'المختصر في تفسير القرآن الكريم', 'published' => true],
                ['id' => '16', 'title' => 'التفسير الميسر', 'published' => true],
            ], fn ($row) => ! in_array($row['id'], $ids, true)), ...$rows];
        }

        return count($keys) === 1
            ? ($document[$keys[0]] ?? $this->defaults($section))
            : $document[$keys[0]][$keys[1]];
    }

    private function defaults(string $section): array
    {
        if ($section === 'articles') {
            return json_decode(file_get_contents(resource_path('haq-admin/articles.json')), true, 512, JSON_THROW_ON_ERROR);
        }

        return $section === 'quran-reciters'
            ? json_decode(file_get_contents(resource_path('haq-admin/quran-reciters.json')), true, 512, JSON_THROW_ON_ERROR)
            : (self::CATALOG_DEFAULTS[$section] ?? []);
    }

    public function save(string $section, array $record, int $revision): array
    {
        return $this->change($revision, function ($state) use ($section, $record) {
            $keys = $this->collection($section);
            $rows = $this->records($state['draft'], $section);
            $originalPosition = array_search($record['id'] ?? '', array_column($rows, 'id'), true);
            $existing = collect($rows)->firstWhere('id', $record['id'] ?? '');
            $record = $this->validate($section, $record, $state['draft'], $existing);
            $rows = array_values(array_filter($rows, fn ($row) => $row['id'] !== $record['id']));
            $position = isset($record['position']) ? max(0, min(count($rows), (int) $record['position'] - 1)) : ($originalPosition === false ? count($rows) : $originalPosition);
            unset($record['position']);
            array_splice($rows, $position, 0, [$record]);
            if (count($keys) === 1) {
                $state['draft'][$keys[0]] = $rows;
            } else {
                $state['draft'][$keys[0]][$keys[1]] = $rows;
            }
            $state['revision']++;
            if (str_starts_with($section, 'adhkar-')) {
                $state['draft']['adhkar']['version'] = 'admin-'.$state['revision'];
                if (array_key_exists('published', $record)) {
                    $state['draft']['adhkar']['editorial_visibility'] = true;
                }
            }
            $state['reviewed_revision'] = null;
            abort_if(strlen(json_encode($state['draft'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 2 * 1024 * 1024, 422, 'تجاوز إصدار المحتوى الحجم المدعوم');

            return $state;
        });
    }

    private function validate(string $section, array $input, array $document, ?array $existing): array
    {
        $base = ['id' => ['required', 'string', 'max:96', 'regex:/^[a-z0-9][a-z0-9:_-]*$/D']];
        $rules = match ($section) {
            'articles' => ['title' => 'required|string|max:200', 'kind' => 'required|in:article,information',
                'summary' => 'required|string|max:600', 'body' => 'required|string|max:30000',
                'author' => 'required|string|max:150', 'category' => 'required|string|max:100',
                'image' => ['required', Rule::in(['mosque', 'lantern', 'reading', 'dawn'])],
                'image_url' => 'nullable|url:https|max:2000', 'source' => 'nullable|string|max:500',
                'source_url' => 'nullable|url:https|max:2000', 'is_demo' => 'required|boolean',
                'published' => 'required|boolean', 'position' => 'nullable|integer|min:1|max:1000'],
            'tafsirs' => ['id' => ['required', Rule::in(['-1', '16', '91', '15', '14', '90'])], 'title' => 'required|string|max:200',
                'published' => 'required|boolean', 'position' => 'nullable|integer|min:1|max:6'],
            'sakinah' => ['id' => ['required', Rule::in(['calm', 'peace', 'gratitude', 'repentance', 'trust'])],
                'name' => 'required|string|max:100', 'tagline' => 'required|string|max:500', 'dhikr' => 'present|array|max:30', 'dhikr.*' => 'string|max:2000',
                'verses' => 'required|array|min:1|max:30', 'verses.*' => 'string', 'closing_dua' => 'required|string|max:5000', 'closing_source' => 'required|string|max:1500',
                'published' => 'sometimes|boolean', 'position' => 'nullable|integer|min:1|max:5'],
            'daily' => ['date' => 'required|date_format:Y-m-d', 'verse_key' => 'required|string', 'published' => 'required|boolean'],
            'audio' => ['title' => 'required|string|max:200', 'type' => 'required|in:adhan,reminder,dhikr,adhkar_recitation,recitation,religious',
                'url' => 'required|url:https|max:2000', 'source' => 'required|string|max:500', 'source_url' => 'required|url:https|max:2000', 'published' => 'required|boolean',
                'quran_selectable' => 'sometimes|boolean', 'position' => 'nullable|integer|min:1|max:1000',
                'surahs' => 'sometimes|array|max:114', 'surahs.*' => 'integer|min:1|max:114|distinct'],
            'adhkar-groups' => ['title' => 'required|string|max:200', 'icon' => 'required|string|max:40',
                'published' => 'sometimes|boolean',
                'position' => 'nullable|integer|min:1|max:1000',
                'item_ids' => 'required|array|min:1|max:1000', 'item_ids.*' => ['required', 'distinct', Rule::in(array_column($document['adhkar']['items'], 'id'))]],
            'adhkar-items' => ['title' => 'required|string|max:200', 'text' => 'required|string|max:30000', 'target' => 'required|integer|min:1|max:1000000',
                'published' => 'sometimes|boolean',
                'source' => 'required|string|max:1500', 'source_url' => 'required|url:https|max:2000',
                'audio_url' => ['nullable', 'regex:~^https://www\.hisnmuslim\.com/audio/ar/[0-9]+\.mp3$~']],
            'quran-reciters' => ['published' => 'required|boolean', 'position' => 'nullable|integer|min:1|max:1000'],
            'smart-reminders' => ['published' => 'required|boolean', 'item_ids' => 'present|array|max:1000',
                'floating_snooze_minutes' => 'sometimes|nullable|integer|between:1,60',
                'item_ids.*' => ['required', 'distinct', Rule::in(array_column($document['adhkar']['items'], 'id'))]],
            'calendar-policy' => ['published' => 'required|boolean', 'hijri_enabled' => 'required|boolean', 'hijri' => 'required|integer|between:-3,3',
                ...array_fill_keys(['fajr', 'sunrise', 'dhuhr', 'asr', 'maghrib', 'isha'], 'required|integer|between:-30,30')],
        };
        if (in_array($section, ['quran-reciters', 'smart-reminders', 'calendar-policy'], true)) {
            abort_unless($existing, 404);
        }
        $data = Validator::make($input, array_replace($base, $rules))->validate();
        foreach (['published', 'hijri_enabled', 'quran_selectable', 'is_demo'] as $flag) {
            if (isset($data[$flag])) { $data[$flag] = (bool) $data[$flag]; }
        }
        if ($section === 'articles') {
            foreach (['image_url', 'source_url'] as $key) {
                abort_if(! empty($data[$key]) && parse_url($data[$key], PHP_URL_USER) !== null, 422, 'الرابط لا يقبل بيانات دخول');
            }
        }
        if ($section === 'smart-reminders') {
            if (! array_key_exists('floating_snooze_minutes', $data)) {
                $data['floating_snooze_minutes'] = $existing['floating_snooze_minutes'] ?? null;
            }
            if ($data['floating_snooze_minutes'] !== null) {
                $data['floating_snooze_minutes'] = (int) $data['floating_snooze_minutes'];
            }
        }
        if ($section === 'calendar-policy') {
            foreach (['hijri', 'fajr', 'sunrise', 'dhuhr', 'asr', 'maghrib', 'isha'] as $key) {
                $data[$key] = (int) $data[$key];
            }
        }
        $verses = array_column(app(\App\Services\Quran\QuranCatalog::class)->dataset()['verses'], null, 'key');
        if ($section === 'sakinah') {
            abort_if(array_diff($data['verses'], array_keys($verses)), 422, 'آيات غير معروفة');
            abort_if($data['id'] === 'peace' && $data['dhikr'] !== [], 422, 'مسار الطمأنينة لا يتضمن أذكارًا أثناء التنفس');
        }
        if ($section === 'tafsirs') {
            abort_if($data['id'] === '91' && ! $data['published'], 422, 'يبقى مصدر التفسير الافتراضي متاحًا');
        }
        if ($section === 'daily') {
            abort_unless(isset($verses[$data['verse_key']]), 422, 'اختر آية معروفة');
            abort_if(collect($document['daily'])->contains(fn ($row) => $row['id'] !== $data['id'] && $row['date'] === $data['date']), 422, 'يوجد محتوى لهذا اليوم');
        }
        if ($section === 'audio') {
            if ($data['type'] === 'adhkar_recitation') {
                $groups = Validator::make($input, ['groups' => 'required|array|min:1|max:3', 'groups.*' => 'required|in:morning,evening,sleep|distinct'])->validate();
                $data['groups'] = $groups['groups'];
            } else {
                $data['groups'] = [];
            }
            $data['surahs'] = array_map('intval', $data['surahs'] ?? []);
            abort_if(parse_url($data['url'], PHP_URL_USER) !== null, 422, 'الرابط لا يقبل بيانات دخول');
            if ($data['type'] === 'recitation') {
                abort_unless(! empty($data['surahs']) && str_ends_with($data['url'], '/'), 422, 'للتلاوة: اختر السور وأدخل رابط مجلد ينتهي بشرطة مائلة، بملفات 001.mp3 وما يليها');
            }
        }
        if ($section === 'adhkar-items') {
            // Preserve source/scripture metadata; text containing scripture must still match its reference.
            $data = array_replace($existing ?? ['scripture' => [], 'haq_content_id' => '', 'chapter_id' => 0], $data);
            foreach ($data['scripture'] as $part) {
                $canonical = implode(' ', array_map(fn ($key) => $verses[$key]['text'] ?? '', $part['keys']));
                abort_unless(str_contains($canonical, $part['text']) && str_contains($data['text'], '﴿'.$part['text'].'﴾'), 422, 'النص القرآني يجب أن يبقى مطابقًا لمرجعه');
            }
        }

        return array_replace($existing ?? [], $data);
    }

    public function review(int $revision): array
    {
        return $this->change($revision, function ($state) {
            $state['reviewed_revision'] = $state['revision'];

            return $state;
        });
    }

    public function recordHash(array $state, string $section, string $id): string
    {
        $rows = $this->records($state['draft'], $section);
        $position = array_search($id, array_column($rows, 'id'), true);
        abort_if($position === false, 404);
        return hash('sha256', json_encode(['record' => $rows[$position], 'position' => $position], JSON_THROW_ON_ERROR));
    }

    public function reviewRecord(string $section, string $id, int $revision): array
    {
        return $this->change($revision, function ($state) use ($section, $id) {
            $state['record_reviews'][$section][$id] = $this->recordHash($state, $section, $id);
            return $state;
        });
    }

    public function publishRecord(string $section, string $id, int $revision): array
    {
        return $this->change($revision, function ($state) use ($section, $id) {
            $hash = $this->recordHash($state, $section, $id);
            abort_unless(hash_equals($hash, $state['record_reviews'][$section][$id] ?? ''), 422, 'راجع المادة الحالية قبل نشرها');
            $draft = $this->records($state['draft'], $section);
            $index = array_search($id, array_column($draft, 'id'), true);
            $record = $draft[$index];
            // Validate dependencies against the public snapshot, so publishing a
            // group cannot silently publish other draft items it refers to.
            $this->validate($section, $record, $state['published'], $record);
            $rows = array_values(array_filter($this->records($state['published'], $section), fn ($row) => $row['id'] !== $id));
            $position = count($rows);
            foreach (array_slice($draft, $index + 1) as $next) {
                $found = array_search($next['id'], array_column($rows, 'id'), true);
                if ($found !== false) { $position = $found; break; }
            }
            array_splice($rows, $position, 0, [$record]);
            $keys = $this->collection($section);
            if (count($keys) === 1) { $state['published'][$keys[0]] = $rows; }
            else { $state['published'][$keys[0]][$keys[1]] = $rows; }
            $this->validateReciters($state['published']);
            $state['revision']++;
            if (str_starts_with($section, 'adhkar-')) {
                $state['published']['adhkar']['version'] = 'admin-'.$state['revision'];
                if (array_key_exists('published', $record)) {
                    $state['published']['adhkar']['editorial_visibility'] = true;
                }
            }
            $state['published_revision'] = $state['revision'];
            $state['reviewed_revision'] = null;
            return $state;
        });
    }

    public function publish(int $revision): array
    {
        return $this->change($revision, function ($state) {
            abort_unless($state['reviewed_revision'] === $state['revision'], 422, 'راجع آخر تعديلات المحتوى قبل نشره');
            $this->validateReciters($state['draft']);
            $state['published'] = $state['draft'];
            $state['published_revision'] = $state['revision'];

            return $state;
        });
    }

    private function validateReciters(array $document): void
    {
        if (! isset($document['quran-reciters'])) {
            return;
        }
        foreach (['chapter', 'verse'] as $type) {
            abort_unless(collect($document['quran-reciters'])->contains(
                fn ($row) => $row['type'] === $type && $row['published'],
            ), 422, 'أبقِ قارئًا واحدًا على الأقل لكل من السور والآيات.');
        }
    }
}
