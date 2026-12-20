<?php

namespace Tests\Feature;

use App\Services\Association\AssociationMedia;
use App\Services\Association\AssociationSheetRows;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\AssociationTestCase;

final class AssociationExchangeTest extends AssociationTestCase
{
    private const BASE = '/api/v2/admin/association/';

    private function sheet($account, string $csv): string
    {
        return app(AssociationMedia::class)->store($account, 'beneficiaries', '_import', UploadedFile::fake()->createWithContent('beneficiaries.csv', $csv))['id'];
    }

    public function test_preview_never_writes_people_and_confirmed_import_is_replay_safe(): void
    {
        Storage::fake('local');
        $category = $this->category('Imported');
        [$account] = $this->actor();
        $this->withToken($this->token($account));
        $upload = $this->sheet($account, "الاسم,رقم الهوية\nالأول,١٢٣٤٥٦٧٨٩\nالثاني,987654321\n");
        $preview = $this->postJson(self::BASE.'imports/beneficiaries/preview', ['upload_id' => $upload, 'mode' => 'create', 'category_ids' => [$category]])
            ->assertOk()->assertJsonPath('data.can_apply', true)->assertJsonPath('data.creates', 2)->json('data.preview_id');
        $this->assertSame(0, DB::table('telegram_users')->count());
        $input = ['operation_id' => (string) Str::uuid(), 'preview_id' => $preview];
        $this->postJson(self::BASE.'imports/beneficiaries/apply', $input)->assertOk()->assertJsonPath('data.imported', 2);
        $this->postJson(self::BASE.'imports/beneficiaries/apply', $input)->assertOk()->assertJsonPath('data.imported', 2);
        $this->assertSame(2, DB::table('telegram_users')->count());
        $this->assertSame(2, DB::table('categories')->value('last_number'));
        $this->assertSame(['123456789', '987654321'], DB::table('telegram_users')->orderBy('id')->pluck('national_id')->all());
        $this->postJson(self::BASE.'imports/beneficiaries/apply', ['operation_id' => (string) Str::uuid(), 'preview_id' => $preview])->assertConflict();
    }

    public function test_duplicates_invalid_rows_and_another_owners_upload_cannot_be_imported(): void
    {
        Storage::fake('local');
        $category = $this->category();
        [$account] = $this->actor();
        [$other] = $this->actor();
        $upload = $this->sheet($account, "full_name,national_id\nOne,123456789\nDuplicate,123456789\n");
        $otherUpload = $this->sheet($other, "full_name,national_id\nOther,987654321\n");
        $this->withToken($this->token($account));
        $this->postJson(self::BASE.'imports/beneficiaries/preview', ['upload_id' => $otherUpload, 'mode' => 'create'])->assertNotFound();
        $preview = $this->postJson(self::BASE.'imports/beneficiaries/preview', ['upload_id' => $upload, 'mode' => 'create', 'category_ids' => [$category]])
            ->assertOk()->assertJsonPath('data.can_apply', false)->assertJsonCount(1, 'data.errors')->json('data.preview_id');
        $this->postJson(self::BASE.'imports/beneficiaries/apply', ['operation_id' => (string) Str::uuid(), 'preview_id' => $preview])->assertUnprocessable();
        $this->assertSame(0, DB::table('telegram_users')->count());
    }

    public function test_changes_after_preview_roll_back_the_entire_import_including_issued_codes(): void
    {
        Storage::fake('local');
        $category = $this->category('Import');
        $old = $this->beneficiary($category, '987654321');
        [$account] = $this->actor();
        $upload = $this->sheet($account, "full_name,national_id\nNew,123456789\nUpdated,987654321\n");
        $this->withToken($this->token($account));
        $preview = $this->postJson(self::BASE.'imports/beneficiaries/preview', ['upload_id' => $upload, 'mode' => 'upsert', 'category_ids' => [$category]])
            ->assertOk()->assertJsonPath('data.can_apply', true)->json('data.preview_id');
        DB::table('telegram_users')->where('id', $old)->update(['address' => 'Changed after preview']);
        $this->postJson(self::BASE.'imports/beneficiaries/apply', ['operation_id' => (string) Str::uuid(), 'preview_id' => $preview])->assertConflict();
        $this->assertSame(1, DB::table('telegram_users')->count());
        $this->assertSame(0, DB::table('categories')->value('last_number'));
        $this->assertSame(0, DB::table('association_operations')->count());
    }

    public function test_export_applies_category_scope_and_protects_spreadsheet_formula_cells(): void
    {
        $allowed = $this->category('Allowed');
        $hidden = $this->category('Hidden');
        $one = $this->beneficiary($allowed, '123456789');
        $this->beneficiary($hidden, '987654321');
        DB::table('telegram_users')->where('id', $one)->update(['full_name' => '=HYPERLINK("https://example.test")']);
        [$account] = $this->actor(['admin.enter', 'association.enter', 'association.beneficiaries.export'], 'exporter', false, [$allowed]);
        $this->withToken($this->token($account));
        $response = $this->get(self::BASE.'exports/beneficiaries')->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('123456789', $csv);
        $this->assertStringNotContainsString('987654321', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertSame(1, DB::table('association_audit')->where('action', 'export')->count());
        $this->get(self::BASE.'exports/staff')->assertForbidden();
    }

    public function test_excel_export_preserves_identity_and_treats_formulas_as_text(): void
    {
        $allowed = $this->category('Allowed');
        $person = $this->beneficiary($allowed, '012345678');
        $this->beneficiary($this->category('Hidden'), '987654321');
        DB::table('telegram_users')->where('id', $person)->update(['full_name' => '=1+1']);
        [$account] = $this->actor(['admin.enter', 'association.enter', 'association.beneficiaries.export'], 'exporter', false, [$allowed]);
        $this->withToken($this->token($account));
        $response = $this->get(self::BASE.'exports/beneficiaries?format=xlsx')->assertOk();
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));
        Storage::fake('local');
        $path = Storage::disk('local')->path('export.xlsx');
        file_put_contents($path, $response->streamedContent());
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        try {
            $rows = $book->getActiveSheet()->toArray(null, false, false);
            $this->assertCount(2, $rows);
            $this->assertContains('012345678', $rows[1]);
            $this->assertContains('=1+1', $rows[1]);
            $column = array_search('full_name', $rows[0], true) + 1;
            $this->assertSame('s', $book->getActiveSheet()->getCell([$column, 2])->getDataType());
        } finally { $book->disconnectWorksheets(); }
    }

    public function test_advanced_beneficiary_search_and_export_share_filters_and_sorting(): void
    {
        Schema::table('telegram_users', fn (Blueprint $table) => $table->string('target_case')->nullable());
        $allowed = $this->category('Allowed');
        $other = $this->category('Other');
        $first = $this->beneficiary($allowed, '123456789');
        $second = $this->beneficiary($other, '123456788');
        $hidden = $this->beneficiary($other, '123456787');
        $excluded = $this->beneficiary($allowed, '123456786');
        DB::table('user_categories')->insert(['telegram_user_id' => $second, 'category_id' => $allowed]);
        foreach ([$first => 3, $second => 2, $hidden => 1, $excluded => 9] as $id => $count) {
            DB::table('telegram_users')->where('id', $id)->update(['benefit_count' => $count, 'city' => 'Cairo', 'target_case' => 'الأيتام']);
        }
        [$account] = $this->actor(['admin.enter', 'association.enter', 'association.beneficiaries.view', 'association.beneficiaries.export'], 'searcher', false, [$allowed]);
        $this->withToken($this->token($account));
        $query = '?'.http_build_query(['category_id' => $allowed, 'location' => 'Cairo', 'target_case' => 'الأيتام', 'benefit_from' => 1, 'benefit_to' => 4, 'sort' => 'benefit_asc']);
        $list = $this->getJson(self::BASE.'records/beneficiaries'.$query)->assertOk()->json('data.items');
        $export = $this->getJson(self::BASE.'exports/beneficiaries'.$query.'&metadata=1')->assertOk()->json('data.sample');
        $this->assertSame([$second, $first], array_column($list, 'id'));
        $this->assertSame([$second, $first], array_column($export, 'id'));
    }

    public function test_identity_check_reports_beneficiaries_and_family_without_revealing_other_categories(): void
    {
        Storage::fake('local');
        $allowed = $this->category('Allowed');
        $person = $this->beneficiary($allowed, '123456789');
        $this->beneficiary($this->category('Hidden'), '987654321');
        DB::table('telegram_users')->where('id', $person)->update(['benefit_count' => 4]);
        DB::table('family_members')->insert(['telegram_user_id' => $person, 'full_name' => 'Family', 'national_id' => '123456788']);
        foreach (['2026-10-15', '2026-12-01'] as $date) {
            $event = DB::table('events')->insertGetId(['name' => 'Benefit event', 'event_date' => $date]);
            DB::table('message_logs')->insert(['telegram_user_id' => $person, 'event_id' => $event, 'message' => 'Invite', 'message_type' => 'invitation']);
        }
        [$account] = $this->actor(['admin.enter', 'association.enter', 'association.beneficiaries.export', 'association.beneficiaries.import'], 'checker', false, [$allowed]);
        [$other] = $this->actor();
        $upload = $this->sheet($account, "الاسم,رقم الهوية\nPerson,123456789\nFamily,123456788\nHidden,987654321\nNo ID,\n");
        $foreign = $this->sheet($other, "name,national_id\nOther,123456789\n");
        $this->withToken($this->token($account));
        $base = self::BASE.'exports/beneficiaries?metadata=1&format=xlsx&identity_upload=';
        $rows = $this->getJson($base.$upload)->assertOk()->assertJsonPath('data.rows', 4)->json('data.sample');
        $this->assertSame(['صاحب الطلب', 'مرافق', 'غير موجود', 'لا يوجد رقم هوية'], array_column($rows, 'نوع المطابقة'));
        $this->assertSame([4, 4, 'غير موجود', 'غير متوفر'], array_column($rows, 'عدد الاستفادة'));
        $this->assertSame(['01/12/2026', '01/12/2026', 'غير موجود', 'غير متوفر'], array_column($rows, 'تاريخ آخر فعالية'));
        $this->getJson($base.$foreign)->assertNotFound();
    }

    public function test_delivery_import_is_scoped_and_counts_each_benefit_once(): void
    {
        Storage::fake('local');
        $category = $this->category();
        $person = $this->beneficiary($category, '123456789');
        $event = DB::table('events')->insertGetId(['name' => 'Delivery', 'event_date' => now()->toDateString(), 'event_time' => '00:00:00']);
        [$admin] = $this->actor();
        $this->withToken($this->token($admin));
        $upload = app(AssociationMedia::class)->store($admin, 'deliveries', '_import', UploadedFile::fake()->createWithContent('delivery.csv', "national_id\n123456789\n"))['id'];
        $previewInput = ['upload_id' => $upload, 'event_id' => $event, 'reason' => 'Verified signed sheet'];
        $preview = $this->postJson(self::BASE.'imports/deliveries/preview', $previewInput)->assertOk()->assertJsonPath('data.creates', 1)->json('data.preview_id');
        $this->assertSame(0, DB::table('message_logs')->count());
        $input = ['preview_id' => $preview, 'operation_id' => (string) Str::uuid()];
        $this->postJson(self::BASE.'imports/deliveries/apply', $input)->assertOk()->assertJsonPath('data.imported', 1);
        $this->postJson(self::BASE.'imports/deliveries/apply', $input)->assertOk()->assertJsonPath('data.imported', 1);
        $preview = $this->postJson(self::BASE.'imports/deliveries/preview', $previewInput)->assertOk()->assertJsonPath('data.creates', 0)->json('data.preview_id');
        $this->postJson(self::BASE.'imports/deliveries/apply', ['preview_id' => $preview, 'operation_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.imported', 0);
        $this->assertSame(1, DB::table('telegram_users')->where('id', $person)->value('benefit_count'));
    }

    public function test_excel_preserves_formatted_identity_and_refuses_formula_execution(): void
    {
        Storage::fake('local');
        $path = Storage::disk('local')->path('sheet.xlsx');
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([['full_name', 'national_id'], ['First', 12345678]]);
        $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('000000000');
        (new Xlsx($book))->save($path);
        $rows = app(AssociationSheetRows::class)->read($path, 'sheet.xlsx', 5000);
        $this->assertSame('012345678', $rows[1][1]);
        $sheet->setCellValue('A2', '=1+1');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(AssociationSheetRows::class)->read($path, 'sheet.xlsx', 5000);
    }

    public function test_ramadan_preview_reports_a_deleted_identity_as_a_row_error_before_any_write(): void
    {
        Storage::fake('local');
        Schema::create('ramadan_beneficiaries', function (Blueprint $t): void {
            $t->id(); $t->string('full_name'); $t->string('national_id')->unique(); $t->integer('daily_meals'); $t->timestamps(); $t->softDeletes();
        });
        DB::table('ramadan_beneficiaries')->insert(['full_name' => 'Old', 'national_id' => '123456789', 'daily_meals' => 1, 'deleted_at' => now()]);
        [$account] = $this->actor();
        $upload = app(AssociationMedia::class)->store($account, 'ramadan-beneficiaries', '_import', UploadedFile::fake()->createWithContent('ramadan.csv', "full_name,national_id,daily_meals\nNew,١٢٣٤٥٦٧٨٩,2\n"))['id'];
        $this->withToken($this->token($account))->postJson(self::BASE.'imports/ramadan-beneficiaries/preview', ['upload_id' => $upload, 'mode' => 'create'])
            ->assertOk()->assertJsonPath('data.can_apply', false)->assertJsonCount(1, 'data.errors');
        $this->assertSame(1, DB::table('ramadan_beneficiaries')->count());
    }
}
