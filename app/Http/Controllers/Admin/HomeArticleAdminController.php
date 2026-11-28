<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\AppAccount;
use App\Services\Religious\AppAdminAccess;
use App\Services\Religious\AppManagedContent;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class HomeArticleAdminController extends Controller
{
    public function __construct(private readonly AppManagedContent $managed)
    {
        $this->middleware('auth');
        $this->middleware(function (Request $request, \Closure $next) {
            abort_unless($request->user() instanceof User, 403);

            return $next($request);
        });
        $this->middleware('role:superadmin');
    }

    public function index(Request $request)
    {
        $query = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? '';
        $state = $this->managed->state();
        $published = array_column($this->managed->records($state['published'], 'articles'), null, 'id');
        $items = [];
        foreach ($this->managed->records($state['draft'], 'articles') as $index => $item) {
            if ($query !== '' && ! str_contains(mb_strtolower($item['title'].' '.$item['summary'].' '.$item['category']), mb_strtolower($query))) {
                continue;
            }
            $item['position'] = $index + 1;
            $item['reviewed'] = hash_equals($this->managed->recordHash($state, 'articles', $item['id']), $state['record_reviews']['articles'][$item['id']] ?? '');
            $item['visible'] = $published[$item['id']]['published'] ?? false;
            $items[] = $item;
        }

        return view('admin.articles.index', ['items' => $items, 'revision' => $state['revision']]);
    }

    public function create()
    {
        return $this->editor();
    }

    public function edit(string $id)
    {
        return $this->editor($id);
    }

    private function editor(?string $id = null)
    {
        $state = $this->managed->state();
        $rows = $this->managed->records($state['draft'], 'articles');
        $item = $id === null ? ['id' => 'article-'.Str::uuid(), 'title' => '', 'kind' => 'article', 'summary' => '', 'body' => '',
            'author' => 'فريق حق', 'category' => '', 'image' => 'mosque', 'image_url' => '', 'source' => '', 'source_url' => '',
            'is_demo' => false, 'published' => false] : (collect($rows)->firstWhere('id', $id) ?? abort(404));
        $item['position'] = $id === null ? count($rows) + 1 : array_search($id, array_column($rows, 'id'), true) + 1;

        return view('admin.articles.edit', ['item' => $item, 'revision' => $state['revision'], 'creating' => $id === null]);
    }

    public function save(Request $request)
    {
        $data = $request->validate(['record' => 'required|array', 'revision' => 'required|integer|min:0']);
        $this->managed->save('articles', $data['record'], (int) $data['revision']);
        $this->audit($request, 'catalog.draft.saved', 'articles');

        return redirect()->route('admin.articles.index')->with('success', 'تم حفظ المسودة. اعتمد المقال وانشره ليظهر التعديل في التطبيق.');
    }

    public function action(Request $request, string $id)
    {
        $data = $request->validate(['action' => 'required|in:review,publish', 'revision' => 'required|integer|min:0']);
        if ($data['action'] === 'review') {
            $this->managed->reviewRecord('articles', $id, (int) $data['revision']);
        } else {
            $this->managed->publishRecord('articles', $id, (int) $data['revision']);
        }
        $this->audit($request, 'catalog.article.'.$data['action'], $id);

        return back()->with('success', $data['action'] === 'review' ? 'تم اعتماد المقال؛ يمكنك نشره الآن.' : 'تم نشر نسخة المقال الحالية. تصل للتطبيق عند تحديث المحتوى.');
    }

    private function audit(Request $request, string $action, string $subject): void
    {
        app(AppAdminAccess::class)->audit(AppAccount::where('user_id', $request->user()->id)->value('id'), $action, $subject,
            ['staff_id' => $request->user()->id, 'surface' => 'web']);
    }
}
