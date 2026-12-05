<?php

namespace App\Services\Religious;

final class AppAdminSchema
{
    public static function fields(string $section, array $catalog, array $managed): array
    {
        $english = ['id' => 'Stable identifier', 'title' => 'Title', 'text' => 'Original text', 'source' => 'Source and attribution', 'sourceUrl' => 'Source link',
            'content_id' => 'Verified library content', 'body' => 'Description', 'published' => 'Visible to users', 'target' => 'Documented repetition count',
            'voice_phrase' => 'Voice counting phrase from the dhikr', 'goal' => 'Organizational group target', 'verseKeys' => 'Verse references',
            'verse_key' => 'Verse reference', 'closing_dua' => 'Closing supplication', 'closing_source' => 'Closing supplication source',
            'item_ids' => 'Ordered items', 'item_id' => 'Verified content', 'source_url' => 'Source link', 'surahs' => 'Available surahs', 'url' => 'Recording or recitation directory URL'];
        $f = fn ($key, $label, $type = 'text', $extra = []) => ['key' => $key, 'label' => $label, 'label_en' => $english[$key] ?? \Illuminate\Support\Str::headline($key), 'type' => $type, ...$extra];
        $choices = fn ($rows) => array_map(fn ($row) => ['value' => (string) $row['id'], 'label' => $row['title'] ?? $row['name'] ?? $row['id']], $rows);
        $select = fn ($key, $label, $options) => $f($key, $label, 'select', ['options' => $options]);
        $pairs = fn ($values) => array_map(fn ($value, $label) => ['value' => $value, 'label' => $label, 'label_en' => \Illuminate\Support\Str::headline($value)], array_values($values), array_keys($values));
        $items = array_map(fn ($item) => ['value' => $item['id'], 'label' => $item['title'], 'text' => $item['text'], 'source' => $item['source']], $catalog['items']);
        $textSource = [$f('title', 'العنوان'), $f('text', 'النص الأصلي', 'multiline'), $f('source', 'المصدر والتخريج'), $f('sourceUrl', 'رابط المصدر')];
        $publish = $f('published', 'إظهار للمستخدمين', 'bool');
        $id = $f('id', 'معرّف ثابت', 'id');

        return match ($section) {
            'articles' => [$id, $f('title', 'العنوان'), $select('kind', 'نوع المحتوى', $pairs(['مقالة' => 'article', 'معلومة' => 'information'])),
                $f('summary', 'ملخص المقال', 'multiline'), $f('body', 'النص الكامل (افصل الفقرات بسطر فارغ)', 'multiline'),
                $f('author', 'الكاتب'), $f('category', 'التصنيف'),
                $select('image', 'صورة الغلاف', $pairs(['المسجد' => 'mosque', 'الفانوس' => 'lantern', 'القراءة' => 'reading', 'الفجر' => 'dawn'])),
                $f('image_url', 'رابط صورة غلاف بديلة (HTTPS، اختياري)'), $f('source', 'المصدر (اختياري)'), $f('source_url', 'رابط المصدر (اختياري)'),
                $f('is_demo', 'محتوى تجريبي', 'bool'), $f('position', 'ترتيب الظهور', 'number'), $publish],
            'tafsirs' => [$id, $f('title', 'اسم مصدر التفسير'), $publish, $f('position', 'ترتيب مصدر التفسير', 'number')],
            'messages', 'stories' => [$f('title', 'العنوان'), $select('kind', 'نوع المنشور', $pairs(['قرآن' => 'quran', 'حديث' => 'hadith', 'دعاء' => 'dua', 'ذكر' => 'dhikr', 'تسبيح' => 'tasbih', 'فيديو' => 'video', 'رابط' => 'link'])),
                $select('content_id', 'مادة موثقة من المكتبة', $items), $f('body', 'وصف للفيديو أو الرابط', 'multiline'), $f('youtube_id', 'معرّف فيديو YouTube'), $f('link', 'رابط خارجي'), $f('media', 'صورة أو فيديو', 'media'), $f('clear_media', 'إزالة الوسائط الحالية', 'bool'),
                $select('status', 'حالة النشر', $pairs(['مسودة' => 'draft', 'مجدول' => 'scheduled', 'منشور' => 'published', 'مخفي' => 'hidden'])), $f('publish_at', 'موعد النشر', 'datetime'), $f('expires_at', 'موعد الانتهاء', 'datetime')],
            'circles' => [$f('title', 'اسم الحلقة'), $select('content_id', 'الذكر الموثق', $items),
                $f('voice_phrase', 'عبارة العدّ بالصوت (اقتطعها من نص الذكر)'), $f('goal', 'الهدف الجماعي التنظيمي', 'number'), $publish],
            'library' => [$id, $select('type', 'نوع المادة', $pairs(['دعاء' => 'dua', 'حديث' => 'hadith', 'سنة' => 'sunnah', 'آيات' => 'quran', 'اسم من أسماء الله' => 'name', 'قائمة استماع' => 'playlist'])), ...$textSource, $f('summary', 'ملخص', 'multiline'),
                $f('categories', 'التصنيفات', 'multi', ['options' => $choices($catalog['categories'])]), $f('tags', 'وسوم', 'lines'), $f('verseKeys', 'الآيات المرتبطة (مثل 2:201)', 'lines'),
                $f('related', 'المواد والمقاطع المرتبطة', 'multi', ['options' => $items]), $f('sections', 'الشروح والأدلة والفوائد', 'records', ['fields' => [$f('title', 'العنوان'), $f('text', 'النص', 'multiline'), $f('source', 'المصدر')]]),
                $select('image', 'الصورة', $pairs(array_combine(ReligiousCatalog::IMAGES, ReligiousCatalog::IMAGES))), $f('number', 'الرقم', 'number'), $f('audioUrl', 'رابط التسجيل'), $f('reciter', 'القارئ أو المصدر الصوتي'), $f('transliteration', 'الاسم بالحروف اللاتينية'),
                $f('position', 'ترتيب المادة في المكتبة', 'number'), $publish],
            'categories' => [$id, $f('title', 'عنوان التصنيف'), $f('description', 'الوصف', 'multiline'), $select('parent', 'التصنيف الأب', $choices($catalog['categories'])),
                $select('image', 'الصورة', $pairs(array_combine(ReligiousCatalog::IMAGES, ReligiousCatalog::IMAGES))), $select('header', 'الخلفية', $pairs(['المسجد' => 'home', 'المصحف والفانوس' => 'ruqya', 'السنن' => 'sunnah', 'القوس الأخضر' => 'quran', 'القراءة' => 'reading', 'المدينة' => 'medina', 'النوم' => 'sleep'])),
                $select('kind', 'طريقة العرض', $pairs(['قائمة' => 'list', 'تصنيفات' => 'categories', 'أسماء' => 'names', 'رقية' => 'ruqya', 'آيات' => 'verses'])), $f('position', 'الترتيب', 'number'), $publish],
            'adhkar-items' => [$id, $f('title', 'العنوان'), $f('text', 'النص الموثق', 'multiline'), $f('target', 'التكرار الوارد في المصدر', 'number'), $f('source', 'المصدر والتخريج'), $f('source_url', 'رابط المصدر'), $f('audio_url', 'تسجيل حصن المسلم'), $publish],
            'adhkar-groups' => [$id, $f('title', 'اسم المجموعة'), $f('icon', 'رمز المجموعة'), $f('position', 'ترتيب المجموعة', 'number'), $f('item_ids', 'الأذكار بالترتيب', 'multi', ['options' => $choices($managed['adhkar']['items'])]), $publish],
            'quran-reciters' => [$id, $publish, $f('position', 'الترتيب في قائمة القراء', 'number')],
            'smart-reminders' => [$id, $f('published', 'اعتماد القائمة العامة بدل اختيار المحتوى المحلي', 'bool'),
                $f('floating_snooze_minutes', 'مدة تأجيل الأذكار العائمة (1 إلى 60 دقيقة، اختياري)', 'number'),
                $f('item_ids', 'أذكار التنبيهات حسب ترتيب العرض', 'multi', ['options' => $choices($managed['adhkar']['items'])])],
            'calendar-policy' => [$id, $f('published', 'تطبيق التصحيحات العامة', 'bool'),
                $f('hijri_enabled', 'اعتماد التصحيح الهجري العام', 'bool'),
                $f('hijri', 'تصحيح التاريخ الهجري بالأيام (−٣ إلى ٣)', 'number'),
                ...array_map(fn ($key, $label) => $f($key, "$label بالدقائق (−٣٠ إلى ٣٠)", 'number'),
                    ['fajr', 'sunrise', 'dhuhr', 'asr', 'maghrib', 'isha'], ['الفجر', 'الشروق', 'الظهر', 'العصر', 'المغرب', 'العشاء'])],
            'sakinah' => [$id, $f('name', 'اسم المسار'), $f('tagline', 'الوصف'), $f('dhikr', 'أذكار الجلسة، كل ذكر بسطر', 'lines'), $f('verses', 'الآيات المرتبطة، كل مرجع بسطر', 'lines'), $f('closing_dua', 'الدعاء الختامي', 'multiline'), $f('closing_source', 'المصدر والتخريج'), $publish, $f('position', 'ترتيب المسار', 'number')],
            'daily' => [$id, $f('date', 'يوم الظهور', 'date'), $f('verse_key', 'مرجع الآية (مثل 65:4)'), $publish],
            'audio' => [$id, $f('title', 'اسم التسجيل'), $select('type', 'نوع التسجيل', $pairs(['أذان' => 'adhan', 'تنبيه قبل الصلاة' => 'reminder', 'نداء تذكير الأذكار' => 'dhikr', 'قراءة الأذكار كاملة' => 'adhkar_recitation', 'تلاوة' => 'recitation', 'محتوى ديني' => 'religious'])), $f('url', 'رابط التسجيل، أو مجلد التلاوة'), $f('source', 'المصدر أو القارئ'), $f('source_url', 'رابط المصدر'),
                $f('groups', 'مجموعات قراءة الأذكار', 'multi', ['options' => $pairs(['الصباح' => 'morning', 'المساء' => 'evening', 'النوم' => 'sleep'])]),
                $f('surahs', 'السور المتاحة للتلاوة', 'multi', ['options' => array_map(fn ($n) => ['value' => (string) $n, 'label' => 'سورة '.$n], range(1, 114))]),
                $f('quran_selectable', 'إدراج التلاوة في قائمة قرّاء المصحف', 'bool'), $f('position', 'ترتيب التسجيل', 'number'), $publish],
            'moods' => [$id, $f('title', 'عنوان الحالة'), $f('item_ids', 'المواد بالترتيب', 'multi', ['options' => $items])],
            'ramadan' => [$f('day', 'اليوم', 'number'), $select('item_id', 'المادة الموثقة', $items)],
            'service-settings' => [$f('daily_limit', 'الحد اليومي للأسئلة', 'number'), $f('monthly_limit', 'الحد الشهري للأسئلة', 'number'), $f('budget_usd', 'سقف الميزانية الشهرية بالدولار', 'number')],
            default => [],
        };
    }
}
