<?php

namespace App\Services\Association;

use App\Http\Controllers\AmputationDetailController;
use App\Http\Controllers\HumanitarianCases\{AmputationController, FamilyBreadwinnerController, InjuredController, OrphansController, PatientController, SolidarityHousingController, StrandedFamilyController};
use App\Http\Controllers\MeatController;
use App\Http\Controllers\OrphansDetailController;
use App\Http\Controllers\PhotographerController;
use App\Http\Controllers\WheelchairRequestController;
use App\Models\AppAccount;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AssociationLegacyNativeForms
{
    private const CONTROLLERS = [
        'wheelchair' => WheelchairRequestController::class, 'photographer' => PhotographerController::class,
        'orphan-details' => OrphansDetailController::class, 'amputation-details' => AmputationDetailController::class,
        'orphans' => OrphansController::class, 'amputation' => AmputationController::class,
        'housing' => SolidarityHousingController::class, 'breadwinner' => FamilyBreadwinnerController::class,
        'stranded' => StrandedFamilyController::class, 'injured' => InjuredController::class, 'patient' => PatientController::class,
    ];

    private const LABELS = [
        'death_certificate_attachment' => 'مرفق شهادة الوفاة', 'divorce_certificate_attachment' => 'مرفق شهادة الطلاق', 'phone2' => 'رقم هاتف إضافي', 'main_phone' => 'رقم الهاتف الأساسي', 'primary_phone' => 'رقم الهاتف الأساسي',
        'additional_phone' => 'رقم هاتف إضافي', 'secondary_phone' => 'رقم هاتف إضافي', 'detailed_address' => 'عنوان السكن بالتفصيل',
        'entry_date_to_egypt' => 'تاريخ الدخول إلى مصر', 'social_status' => 'الحالة الاجتماعية', 'health_status' => 'الحالة الصحية',
        'income_value' => 'قيمة الدخل', 'income_source' => 'مصدر الدخل', 'has_fixed_income' => 'يوجد دخل ثابت', 'is_employed' => 'يعمل حاليًا', 'job' => 'العمل', 'income' => 'الدخل',
        'family_count' => 'عدد أفراد الأسرة', 'family_composition' => 'تكوين الأسرة', 'economic_status' => 'الوضع الاقتصادي', 'economic_notes' => 'ملاحظات اقتصادية',
        'has_companion' => 'يوجد مرافق', 'received_aid_from_haq' => 'تلقى مساعدة من حق سابقًا', 'received_treatment_from_haq' => 'تلقى علاجًا من حق سابقًا',
        'treatment_type' => 'نوع العلاج', 'injury_cause' => 'سبب الإصابة', 'injury_date' => 'تاريخ الإصابة', 'injury_location' => 'مكان الإصابة',
        'injury_caused_disability' => 'هل تسببت الإصابة بإعاقة؟', 'disease_caused_disability' => 'هل تسبب المرض بإعاقة؟', 'disease_name' => 'اسم المرض', 'diagnosis_date' => 'تاريخ التشخيص',
        'amputation_place' => 'مكان البتر', 'amputated_part' => 'الطرف المبتور', 'has_minors' => 'يوجد أطفال قاصرون',
        'image' => 'الصورة الشخصية', 'guardian_id' => 'وثيقة هوية الوصي', 'case_id' => 'وثيقة الهوية', 'id_attachment' => 'مرفق الهوية',
        'passport_attachment' => 'مرفق جواز السفر', 'passport' => 'جواز السفر', 'entry_stamp_attachment' => 'مرفق ختم الدخول',
        'medical_reports_attachment' => 'التقارير الطبية', 'medical_report_attachment' => 'التقرير الطبي', 'rent_contract_attachment' => 'عقد الإيجار',
        'entry_stamp' => 'ختم الدخول', 'education_stage' => 'المرحلة التعليمية', 'disease_description' => 'وصف المرض', 'death_date' => 'تاريخ الوفاة', 'death_reason' => 'سبب الوفاة',
        'want_tripe' => 'الرغبة في الكرشة', 'want_legs' => 'الرغبة في الأرجل', 'separate_family' => 'أسرة مستقلة',
    ];

    private const PREFIXES = ['wife' => 'الزوجة', 'husband' => 'الزوج', 'head' => 'رب الأسرة', 'father' => 'الأب', 'mother' => 'الأم', 'companion' => 'المرافق', 'guardian' => 'الوصي', 'orphan' => 'اليتيم', 'case' => 'الحالة'];

    public function __construct(private AssociationLegacyForms $legacy, private AssociationPortal $portal) {}

    private function rules(string $form, Request $request): array
    {
        if ($form === 'sacrifice') {
            return ['want_tripe' => 'sometimes|boolean', 'want_legs' => 'sometimes|boolean', 'separate_family' => 'sometimes|boolean', 'notes' => 'nullable|string|max:2000'];
        }
        $controller = self::CONTROLLERS[$form] ?? abort(404);
        return $controller::registrationRules($request);
    }

    private function label(string $key): string
    {
        if (isset(self::LABELS[$key])) { return self::LABELS[$key]; }
        $label = AssociationRecords::fieldLabel($key);
        if ($label !== Str::headline($key)) { return $label; }
        foreach (self::PREFIXES as $prefix => $name) {
            if (str_starts_with($key, $prefix.'_')) {
                $suffix = substr($key, strlen($prefix) + 1);
                return $this->label($suffix).' - '.$name;
            }
        }
        return $label;
    }

    private function field(string $key, string|array $rules): array
    {
        $parts = is_array($rules) ? array_values(array_filter($rules, 'is_string')) : explode('|', $rules);
        $leaf = Str::afterLast($key, '.');
        $type = 'text'; $options = []; $condition = null;
        foreach ($parts as $part) {
            if (str_starts_with($part, 'required_if:')) {
                $rule = explode(',', substr($part, 12));
                $condition = ['key' => array_shift($rule), 'values' => $rule];
            }
            if (str_starts_with($part, 'in:')) { $options = explode(',', substr($part, 3)); }
        }
        if (in_array('array', $parts, true)) { $type = 'group'; }
        elseif (in_array('image', $parts, true) || in_array('file', $parts, true) || collect($parts)->contains(fn ($part) => str_starts_with($part, 'mimes:')) || preg_match('/photo|image|passport(?!_number)|certificate|contract|medical_report|attachment|id_document|entry_stamp/', $leaf) || in_array($leaf, ['guardian_id', 'case_id'], true)) { $type = 'file'; }
        elseif (in_array($leaf, ['governorate_id', 'city_id', 'area_id', 'family_member_id'], true)) { $type = 'lookup'; }
        elseif (in_array('boolean', $parts, true) || $options === ['0', '1']) { $type = 'bool'; }
        elseif ($options) { $type = 'select'; }
        elseif (in_array('date', $parts, true) || str_ends_with($leaf, '_date') || str_ends_with($leaf, '_birth_date')) { $type = 'date'; }
        elseif (in_array('integer', $parts, true) || in_array('numeric', $parts, true) || str_ends_with($leaf, '_age')) { $type = 'number'; }
        elseif (preg_match('/notes|description|condition|reason|address|details/', $leaf)) { $type = 'textarea'; }
        if ($type === 'bool') { $options = ['1', '0']; }
        $values = ['1' => 'نعم', '0' => 'لا', 'male' => 'ذكر', 'female' => 'أنثى', 'rent' => 'إيجار', 'own' => 'ملك', 'hosted' => 'استضافة', 'online' => 'عن بُعد', 'onsite' => 'حضوري', 'widow' => 'أرملة', 'divorced' => 'مطلقة', 'abandoned' => 'مهجورة', 'physical' => 'جسدية', 'mental' => 'ذهنية', 'both' => 'كلاهما', 'father_orphan' => 'يتيم الأب', 'both_orphan' => 'يتيم الأبوين', 'father' => 'الأب', 'mother' => 'الأم'];
        $required = in_array('required', $parts, true) || str_starts_with($key, 'deceased.father_');
        return ['key' => $key, 'type' => $type, 'label' => $this->label($leaf), 'label_en' => Str::headline($leaf), 'required' => $required,
            'condition' => $condition, 'options' => array_map(fn ($value) => ['value' => $value, 'label' => $values[$value] ?? Str::headline($value), 'label_en' => $value === '1' ? 'Yes' : ($value === '0' ? 'No' : Str::headline($value))], $options)];
    }

    public function correctionFields(string $form, array $columns): array
    {
        $allowed = ['notes', 'address', 'detailed_address', 'phone', 'phone2', 'main_phone',
            'additional_phone', 'primary_phone', 'secondary_phone', 'whatsapp', 'full_name',
            'wife_phone', 'head_phone', 'guardian_phone', 'medical_condition', 'health_description', 'relationship_to_case',
            'monthly_income', 'phone_egypt', 'phone_egypt_2', 'head_main_phone', 'head_additional_phone', 'injury_reason'];
        if ($form === 'orphan-details') {
            $allowed[] = 'orphan_status';
        }
        $fields = [];
        foreach ($this->rules($form, Request::create('/')) as $key => $rules) {
            if (in_array($key, $allowed, true) && in_array($key, $columns, true)) {
                $fields[$key] = $this->field($key, $rules);
            }
        }

        return $fields;
    }

    private function correct(object $record, string $form, object $correction, Request $request): array
    {
        $module = array_search($form, AssociationLegacyForms::MODULES, true);
        $table = app(AssociationRecords::class)->model($module)->getTable();
        $key = $correction->field;
        $rules = $this->rules($form, $request);
        $fields = $this->correctionFields($form, array_keys((array) $record));
        abort_unless(isset($fields[$key]) && $request->exists($key), 422, 'correction_field_required');
        abort_if(array_diff(array_keys($request->all()), [$key, 'correction_revision']) !== [], 422, 'unexpected_correction_field');
        abort_unless($request->input('correction_revision') === $correction->revision, 409, 'stale_correction_request');
        $data = Validator::make($request->only($key), [$key => $rules[$key]])->validate();

        return DB::transaction(function () use ($table, $record, $form, $correction, $data): array {
            $query = DB::table($table)->where('id', $record->id);
            $locked = $query->lockForUpdate()->first() ?? abort(404);
            foreach (['user_id', 'telegram_user_id', 'national_id'] as $owner) {
                abort_unless(($locked->{$owner} ?? null) === ($record->{$owner} ?? null), 409);
            }
            $current = DB::table('association_legacy_corrections')->where('id', $correction->id)
                ->whereNull('resolved_at')->lockForUpdate()->first();
            abort_unless($current && $current->revision === $correction->revision, 409);
            $changes = [...$data, 'updated_at' => now()];
            if (isset($record->is_reviewed)) {
                $changes['is_reviewed'] = false;
            }
            if (isset($record->status)) {
                $changes['status'] = 'pending';
            }
            $query->update($changes);
            DB::table('association_legacy_corrections')->where('id', $correction->id)
                ->update(['resolved_at' => now(), 'updated_at' => now()]);

            return ['submitted' => true, 'status' => 'pending'];
        });
    }

    public function schema(AppAccount $account, string $form): array
    {
        $person = $this->portal->person($account);
        $item = collect($this->legacy->items($account))->firstWhere('key', $form) ?? abort(404);
        $fields = []; $groups = [];
        foreach ($this->rules($form, Request::create('/')) as $key => $rules) {
            if (in_array($key, ['latitude', 'longitude'], true)) { continue; }
            $field = $this->field($key, $rules);
            if ($field['type'] === 'group') { $groups[$key] = ['key' => $key, 'required' => $field['required'], 'fields' => []]; continue; }
            if (str_contains($key, '.*.')) {
                [$group, $leaf] = explode('.*.', $key, 2);
                $groups[$group] ??= ['key' => $group, 'required' => false, 'fields' => []];
                $groups[$group]['fields'][] = [...$field, 'key' => $leaf];
            } else { $fields[] = $field; }
        }
        $rules = $this->rules($form, Request::create('/'));
        if (isset($rules['latitude'], $rules['longitude'])) { $fields[] = ['key' => 'location_coordinates', 'type' => 'location', 'label' => 'الموقع الجغرافي', 'label_en' => 'Location', 'required' => true]; }
        $initial = ['full_name' => $person->full_name, 'national_id' => $person->national_id, 'phone' => $person->egypt_number,
            'whatsapp' => $person->whatsapp, 'address' => $person->address, 'birth_date' => $person->birth_date];
        $family = $person->familyMembers()->get(['id', 'full_name', 'national_id']);
        $record = $item['status'] !== null ? $this->legacy->record($account, $person, $form) : null;
        $answers = [];
        if ($record) {
            foreach ($fields as $field) {
                $key = $field['key'];
                if (in_array($field['type'], ['file', 'lookup', 'location'], true) || ! isset($record->{$key}) || $record->{$key} === '') {
                    continue;
                }
                $answers[$key] = (string) $record->{$key};
            }
        }
        $correction = $record ? AssociationLegacyForms::correction($form, $record->id) : null;
        if ($correction) {
            $fields = array_values(array_intersect_key(
                $this->correctionFields($form, array_keys((array) $record)), [$correction->field => true],
            ));
            $groups = [];
            $initial = array_intersect_key($answers, [$correction->field => true]);
        }
        return ['form' => $item, 'fields' => $fields, 'groups' => array_values($groups), 'initial' => (object) array_intersect_key($initial, $rules), 'answers' => (object) $answers, 'correction_revision' => $correction?->revision,
            'family' => $family->map(fn ($member) => ['id' => $member->id, 'label' => $member->full_name, 'national_id' => $member->national_id]),
            'read_only' => ! $item['can_submit']];
    }

    public function locations(AppAccount $account, string $level, ?int $parent): array
    {
        $this->portal->person($account);
        $query = match ($level) {
            'governorates' => DB::table('governorates'),
            'cities' => DB::table('cities')->where('governorate_id', $parent),
            'areas' => DB::table('areas')->where('city_id', $parent),
            default => abort(404),
        };
        return $query->orderBy('name')->get(['id', 'name'])->map(fn ($row) => ['id' => $row->id, 'label' => $row->name])->all();
    }

    public function submit(AppAccount $account, string $form, Request $request): array
    {
        $person = $this->portal->person($account);
        return Cache::lock('association:legacy-submit:'.$account->id.':'.$form, 120)->block(5, function () use ($account, $form, $request, $person): array {
            $schema = $this->schema($account, $form);
            abort_if($schema['read_only'], 409, 'legacy_form_already_submitted');
            if ($schema['form']['status'] === 'correction_requested') {
                $record = $this->legacy->record($account, $person, $form) ?? abort(404);
                $correction = AssociationLegacyForms::correction($form, $record->id) ?? abort(409);
                return $this->correct($record, $form, $correction, $request);
            }
            if (in_array($form, ['wheelchair', 'photographer'], true)) { $request->merge(['national_id' => $person->national_id]); }
            $rules = $this->rules($form, $request);
            $fileRules = [];
            foreach ($rules as $key => $validation) {
                if ($this->field($key, $validation)['type'] === 'file') {
                    $fileRules[$key] = 'sometimes|file|mimes:jpg,jpeg,png,pdf|extensions:jpg,jpeg,png,pdf|max:10240';
                }
            }
            Validator::make($request->all(), $fileRules)->validate();
            if ($request->filled(['governorate_id', 'city_id', 'area_id'])) {
                if (! DB::table('cities')->where('id', $request->input('city_id'))->where('governorate_id', $request->input('governorate_id'))->exists() ||
                    ! DB::table('areas')->where('id', $request->input('area_id'))->where('city_id', $request->input('city_id'))->exists()) {
                    throw ValidationException::withMessages(['area_id' => 'تأكد من اختيار المحافظة والمدينة والمنطقة المرتبطة بها.']);
                }
            }
            if ($form === 'orphan-details') {
                $valid = $person->familyMembers()->pluck('family_members.id')->map(fn ($id) => (int) $id)->all();
                Validator::make($request->all(), ['members.*.family_member_id' => 'required|integer|distinct'])->validate();
                foreach ((array) $request->input('members', []) as $member) { abort_unless(in_array((int) ($member['family_member_id'] ?? 0), $valid, true), 403); }
            }
            if ($form === 'sacrifice') {
                abort_unless($person->is_completed && app(MeatRegistrationAvailability::class)->status() === 'open', 403);
                $data = Validator::make($request->all(), $rules)->validate();
                \App\Models\MeatRegistration::create(['telegram_user_id' => $person->id, 'national_id' => $person->national_id,
                    'want_tripe' => (bool) ($data['want_tripe'] ?? false), 'want_legs' => (bool) ($data['want_legs'] ?? false),
                    'separate_family' => (bool) ($data['separate_family'] ?? false), 'notes' => $data['notes'] ?? null]);
                return ['submitted' => true];
            }
            $user = User::findOrFail($account->user_id);
            $session = app('session')->driver();
            $session->start();
            $request->setLaravelSession($session);
            $guard = Auth::getDefaultDriver();
            Auth::shouldUse('web');
            Auth::guard('web')->setUser($user);
            try {
                $controller = app(self::CONTROLLERS[$form]);
                $response = $form === 'photographer' ? $controller->form($request) : $controller->store($request);
                if ($response instanceof JsonResponse && $response->getStatusCode() >= 400) { abort(422, 'legacy_form_failed'); }
                if ($session->has('error')) { throw ValidationException::withMessages(['form' => $session->get('error')]); }
                $updated = collect($this->legacy->items($account))->firstWhere('key', $form);
                abort_unless($updated && $updated['status'] !== null, 422, 'legacy_form_failed');
                return ['submitted' => true, 'status' => $updated['status']];
            } finally {
                Auth::guard('web')->forgetUser();
                Auth::shouldUse($guard);
            }
        });
    }
}
