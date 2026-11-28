<x-admin-layout>
    <div class="container-fluid py-4" dir="rtl">
        <h2>مقالات ومعلومات</h2>
        <p>المحتوى الظاهر أسفل الرئيسية في تطبيق حق. احفظ المسودة ثم اعتمد المقال وانشره. أول مقالتين ظاهرتين بحسب الترتيب تظهران في الرئيسية، وبقية المقالات في «عرض الكل».</p>
        <p>لإخفاء مقال: ألغِ «إظهار للمستخدمين» في التعديل، ثم احفظ واعتمد وانشر النسخة الجديدة.</p>
        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
        <div class="d-flex flex-wrap mb-3" style="gap:12px">
            <a href="{{ route('admin.articles.create') }}" class="btn btn-primary">إضافة مقال أو معلومة</a>
            <form method="get" class="d-flex" style="gap:8px">
                <input name="q" class="form-control" value="{{ request('q') }}" placeholder="بحث بالعنوان أو التصنيف" maxlength="100">
                <button class="btn btn-outline-primary">بحث</button>
            </form>
        </div>
        <div class="table-responsive"><table class="table table-striped bg-white">
            <thead><tr><th>الترتيب</th><th>العنوان</th><th>التصنيف</th><th>في التطبيق</th><th>المسودة</th><th>الإجراءات</th></tr></thead>
            <tbody>@forelse($items as $item)<tr>
                <td>{{ $item['position'] }}</td>
                <td>{{ $item['title'] }} @if($item['is_demo'])<span class="badge bg-warning text-dark">محتوى تجريبي</span>@endif<small class="d-block">{{ $item['summary'] }}</small></td>
                <td>{{ $item['category'] }}</td><td>{{ $item['visible'] ? 'ظاهر' : 'مخفي' }}</td>
                <td>{{ $item['published'] ? 'للعرض' : 'للإخفاء' }} · {{ $item['reviewed'] ? 'معتمدة' : 'تحتاج اعتمادًا' }}</td>
                <td><div class="d-flex flex-wrap" style="gap:8px">
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.articles.edit', $item['id']) }}">تعديل ومعاينة</a>
                    <form method="post" action="{{ route('admin.articles.action', $item['id']) }}">@csrf
                        <input type="hidden" name="revision" value="{{ $revision }}">
                        <button class="btn btn-sm btn-outline-success" name="action" value="review" @disabled($item['reviewed'])>اعتماد المقال</button>
                    </form>
                    <form method="post" action="{{ route('admin.articles.action', $item['id']) }}">@csrf
                        <input type="hidden" name="revision" value="{{ $revision }}">
                        <button class="btn btn-sm btn-success" name="action" value="publish" @disabled(!$item['reviewed'])>نشر النسخة الحالية</button>
                    </form>
                </div></td>
            </tr>@empty<tr><td colspan="6">لا توجد مقالات مطابقة.</td></tr>@endforelse</tbody>
        </table></div>
    </div>
</x-admin-layout>
