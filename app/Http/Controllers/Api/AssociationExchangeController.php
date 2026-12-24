<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Association\AssociationAccess;
use App\Services\Association\AssociationImports;
use App\Services\Association\AssociationRecordRules;
use App\Services\Association\AssociationRecords;
use Illuminate\Http\Request;

final class AssociationExchangeController extends Controller
{
    public function preview(Request $request, string $module, AssociationImports $imports) { return response()->json(['data' => $imports->preview($request->user(), $module, $request->all())])->header('Cache-Control', 'no-store'); }
    public function apply(Request $request, string $module, AssociationImports $imports) { return response()->json(['data' => $imports->apply($request->user(), $module, $request->all())]); }

    private function cell(mixed $value): string
    {
        $value = is_array($value) || is_object($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : (string) $value;
        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'".$value : $value;
    }

    public function export(Request $request, string $module, AssociationAccess $access, AssociationRecords $records)
    {
        $grant = $access->require($request->user(), $module, 'export');
        $rules = ['q' => 'nullable|string|max:120', 'status' => 'nullable|string|max:80', 'from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'metadata' => 'sometimes|boolean', 'format' => 'sometimes|in:csv,xlsx'];
        $rules += array_fill_keys(array_keys(AssociationRecordRules::LOOKUPS), 'nullable|integer|min:1');
        $rules['form_id'] = 'nullable|integer|min:1';
        if ($module === 'beneficiaries') { $rules += AssociationRecords::BENEFICIARY_FILTER_RULES + ['identity_upload' => 'nullable|uuid']; }
        if ($module === 'message-log') { $rules['event_status'] = 'nullable|in:'.implode(',', array_keys(\App\Services\Association\AssociationEventReport::STATUSES)); }
        if ($module === 'embassy') { $rules['attended'] = 'nullable|boolean'; }
        if (in_array($module, ['ramadan-beneficiaries', 'ramadan-distributions'], true)) { $rules['distribution_date'] = 'nullable|date_format:Y-m-d'; }
        if ($module === 'ramadan-beneficiaries') { $rules['distribution_status'] = 'nullable|in:received,not_received'; }
        $filter = $request->validate($rules);
        $dataset = app(\App\Services\Association\AssociationExportRows::class)->dataset($request->user(), $module, $grant, $filter);
        $columns = $dataset['columns'];
        $format = $filter['format'] ?? 'csv';
        $filename = 'haq-'.$module.'-'.now()->format('Y-m-d-His').'.'.$format;
        if ($request->boolean('metadata')) {
            $sample = [];
            foreach (($dataset['rows'])() as $row) { $sample[] = $row; if (count($sample) >= 20) { break; } }
            return response()->json(['data' => ['name' => $filename, 'rows' => $dataset['count'], 'columns' => $columns, 'sample' => $sample,
                ...isset($dataset['summary']) ? ['summary' => $dataset['summary']] : []]])->header('Cache-Control', 'private, no-store');
        }
        app(\App\Services\Association\AssociationOperations::class)->audit($request->user(), $grant, $module, null, 'export', null, ['filter' => $filter, 'last_record_id' => $dataset['last']]);

        if ($format === 'xlsx') {
            abort_unless(class_exists(\ZipArchive::class), 503, 'excel_writer_requires_zip_extension');
            $workbook = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $workbook->getActiveSheet();
            $write = function (array $values, int $row) use ($sheet): void {
                foreach ($values as $index => $value) {
                    $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1).$row;
                    $text = is_array($value) || is_object($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : (string) $value;
                    $sheet->setCellValueExplicit($coordinate, $text, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            };
            $write($columns, 1);
            $row = 2;
            foreach (($dataset['rows'])() as $values) {
                $write(array_map(fn ($column) => $values[$column] ?? null, $columns), $row++);
            }
            $sheet->freezePane('A2');
            return response()->streamDownload(function () use ($workbook): void {
                try { (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($workbook))->save('php://output'); }
                finally { $workbook->disconnectWorksheets(); }
            }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }

        return response()->streamDownload(function () use ($dataset, $columns): void {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, $columns, ',', '"', '');
            foreach (($dataset['rows'])() as $values) {
                fputcsv($stream, array_map(fn ($column) => $this->cell($values[$column] ?? null), $columns), ',', '"', '');
            }
            fclose($stream);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
