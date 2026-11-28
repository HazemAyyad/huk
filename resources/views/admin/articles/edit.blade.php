<x-admin-layout>
    <div class="container py-4" dir="rtl">
        <h2>{{ $creating ? 'إضافة مقال أو معلومة' : 'تعديل المقال' }}</h2>
        <a href="{{ route('admin.articles.index') }}">الرجوع إلى مقالات ومعلومات</a>
        @if($errors->any())<div class="alert alert-danger mt-3"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        <form method="post" action="{{ route('admin.articles.save') }}" class="mt-3">
            @csrf
            <input type="hidden" name="revision" value="{{ old('revision', $revision) }}">
            <input type="hidden" name="record[id]" value="{{ $item['id'] }}">
            <label class="d-block mb-3">العنوان<input class="form-control" name="record[title]" required maxlength="200" value="{{ old('record.title', $item['title']) }}"></label>
            <div class="row mb-3">
                <label class="col-md-4">النوع<select name="record[kind]" class="form-control">@foreach(['article'=>'مقالة', 'information'=>'معلومة'] as $key=>$label)<option value="{{ $key }}" @selected(old('record.kind', $item['kind']) === $key)>{{ $label }}</option>@endforeach</select></label>
                <label class="col-md-4">الكاتب<input class="form-control" name="record[author]" required maxlength="150" value="{{ old('record.author', $item['author']) }}"></label>
                <label class="col-md-4">التصنيف<input class="form-control" name="record[category]" required maxlength="100" value="{{ old('record.category', $item['category']) }}"></label>
            </div>
            <label class="d-block mb-3">ملخص المقال<textarea name="record[summary]" class="form-control" rows="3" maxlength="600" required>{{ old('record.summary', $item['summary']) }}</textarea></label>
            <label class="d-block mb-3">النص الكامل<textarea name="record[body]" class="form-control" rows="14" maxlength="30000" required>{{ old('record.body', $item['body']) }}</textarea><small>نص عادي؛ افصل الفقرات بسطر فارغ.</small></label>
            <div class="row mb-3">
                <label class="col-md-4">صورة الغلاف<select class="form-control" name="record[image]">@foreach(['mosque'=>'المسجد','lantern'=>'الفانوس','reading'=>'القراءة','dawn'=>'الفجر'] as $key=>$label)<option value="{{ $key }}" @selected(old('record.image', $item['image']) === $key)>{{ $label }}</option>@endforeach</select></label>
                <label class="col-md-5">رابط صورة بديلة (اختياري)<input type="url" class="form-control" dir="ltr" name="record[image_url]" value="{{ old('record.image_url', $item['image_url'] ?? '') }}" placeholder="https://..."></label>
                <label class="col-md-3">ترتيب الظهور<input type="number" class="form-control" name="record[position]" min="1" max="1000" value="{{ old('record.position', $item['position']) }}"></label>
            </div>
            <div class="row mb-3">
                <label class="col-md-6">المصدر (اختياري)<input class="form-control" name="record[source]" maxlength="500" value="{{ old('record.source', $item['source'] ?? '') }}"></label>
                <label class="col-md-6">رابط المصدر (اختياري)<input type="url" class="form-control" dir="ltr" name="record[source_url]" value="{{ old('record.source_url', $item['source_url'] ?? '') }}" placeholder="https://..."></label>
            </div>
            @foreach(['published'=>'إظهار للمستخدمين بعد الاعتماد والنشر', 'is_demo'=>'محتوى تجريبي'] as $key=>$label)
                <input type="hidden" name="record[{{ $key }}]" value="0">
                <label class="d-block mb-3"><input type="checkbox" name="record[{{ $key }}]" value="1" @checked(old('record.'.$key, $item[$key]))> {{ $label }}</label>
            @endforeach
            <button class="btn btn-primary btn-lg">حفظ المسودة</button>
        </form>
        @if(!$creating)
            <details class="card mt-4 p-3"><summary>معاينة النسخة المحفوظة</summary>
                <h3 class="mt-3">{{ $item['title'] }}</h3><p>{{ $item['summary'] }}</p>
                <div style="white-space:pre-wrap;line-height:2">{{ $item['body'] }}</div>
            </details>
        @endif
    </div>
</x-admin-layout>
