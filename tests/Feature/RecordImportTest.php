<?php

namespace Tests\Feature;

use App\Http\Controllers\RecordFormController;
use App\Models\Doctor;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Models\User;
use App\Services\RecordImport\ImportColumns;
use App\Services\RecordImport\ImportFileParser;
use App\Services\RecordImport\ImportValues;
use App\Services\RecordImport\XlsxSheetReader;
use App\Support\RecordRules;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;
use ZipArchive;

/** خطة 2.6: صفحة الاستيراد، النموذج المولد، الرفع والفحص، والتأكيد. */
class RecordImportTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const IMPORTER = ['records.view', 'records.import', 'records.date', 'records.archive', 'records.financier-number'];

    private array $files = [];

    private string $disk;

    private string $branchName;

    private int $branchId;

    protected function setUp(): void
    {
        parent::setUp();
        // قرص خاص في مجلد مؤقت: Storage::fake يفرغ مجلداً تشترك فيه عمليات الاختبار المتوازية
        $this->disk = sys_get_temp_dir().DIRECTORY_SEPARATOR.'import-test-'.Str::random(12);
        Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->disk]));
        $branch = $this->branch();
        [$this->branchName, $this->branchId] = [$branch->name, $branch->id];
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        File::deleteDirectory($this->disk);
        parent::tearDown();
    }

    // ===== الصلاحيات والروابط =====

    public function test_every_import_route_needs_the_ability_and_refuses_branch_users(): void
    {
        $outsiders = [
            $this->makeUser(['records.view', 'records.create']),
            $this->makeUser(self::IMPORTER, ['branch_id' => $this->branchId]),
        ];

        foreach ($outsiders as $user) {
            $this->actingAs($user)->get(route('records.import.page'))->assertForbidden();
            $this->actingAs($user)->get(route('records.import.template'))->assertForbidden();
            $this->actingAs($user)->post(route('records.import.preview'))->assertForbidden();
            $this->actingAs($user)->post(route('records.import.confirm'))->assertForbidden();
            $this->actingAs($user)->post(route('records.import'))->assertForbidden();
        }
        $this->app['auth']->logout();
        $this->get(route('records.import.page'))->assertRedirect(route('login'));
    }

    public function test_the_old_upload_route_leads_to_the_new_page_and_imports_nothing(): void
    {
        $before = Record::count();

        $this->actingAs($this->makeUser(self::IMPORTER))
            ->post(route('records.import'), ['file' => $this->upload([$this->row()])])
            ->assertRedirect(route('records.import.page'));

        $this->assertSame($before, Record::count());
    }

    public function test_the_import_links_are_on_the_new_page_only_and_the_old_modal_is_gone(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $link = 'href="'.route('records.import.page').'"';

        $index = $this->get(route('records.index'))->assertOk()->getContent();
        $this->assertStringContainsString('id="importPage" href="'.route('records.import.page').'"', $index);
        $this->assertStringContainsString('id="import_excel_btn" '.$link, $index);
        $this->assertStringNotContainsString('id="importExcel"', $index);
        $this->assertStringNotContainsString('records_template', $index);

        foreach (['records.nomination', 'records.done', 'records.rejected', 'records.archived'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            $this->assertStringNotContainsString($link, $html, $route);
            $this->assertStringNotContainsString('id="import_excel_btn"', $html, $route);
        }

        $this->actingAs($this->makeUser(['records.view', 'records.create']));
        $this->assertStringNotContainsString($link, $this->get(route('records.index'))->getContent());
    }

    public function test_a_column_profile_that_hides_a_required_field_refuses_the_import(): void
    {
        $columns = array_keys(\App\Models\ColumnProfile::COLUMNS);
        $cases = [
            'العنوان السابق' => array_diff($columns, ['displacement_address']),
            RecordFormController::REASON_ORGANISATION_NEEDS_NUMBER => array_diff($columns, ['financier_number']),
        ];

        foreach ($cases as $reason => $allowed) {
            $user = $this->makeUser(self::IMPORTER, ['column_profile_id' => $this->restrictedProfile(array_values($allowed))->id]);

            $this->actingAs($user)->get(route('records.import.page'))->assertOk()->assertSee($reason)->assertDontSee('id="importUploadForm"', false);
            $this->actingAs($user)->get(route('records.import.template'))->assertRedirect(route('records.import.page'));
            $this->actingAs($user)->post(route('records.import.preview'), ['file' => $this->upload([$this->row()])])
                ->assertRedirect(route('records.import.page'))->assertSessionHas('import_error');
            $this->assertSame([], Storage::disk('local')->allFiles('imports'));
        }
    }

    // ===== النموذج =====

    public function test_the_template_is_generated_from_the_system(): void
    {
        $doctor = Doctor::create(['name' => 'طبيب النموذج '.Str::random(5)]);
        $book = $this->downloadTemplate($this->makeUser([...self::IMPORTER, 'records.financial']));

        $this->assertSame(['البيانات', 'القوائم'], $book->getSheetNames());
        $data = $book->getSheetByName('البيانات');
        $lists = $book->getSheetByName('القوائم');
        $this->assertTrue($data->getRightToLeft());
        $this->assertTrue($lists->getRightToLeft());

        $headers = $this->headers($data);
        $expected = array_map(fn (string $field) => ImportColumns::label($field).(ImportColumns::isRequired($field) ? ' *' : ''), ImportColumns::fields());
        $this->assertSame($expected, array_values($headers));

        $letter = fn (string $field) => Coordinate::stringFromColumnIndex(array_search($field, ImportColumns::fields(), true) + 1);
        // تنسيق العمود لا ينشئ صفوفاً فارغة في الملف
        $zip = new ZipArchive;
        $zip->open(end($this->files));
        $this->assertSame(1, substr_count($zip->getFromName('xl/worksheets/sheet1.xml'), '<row '));
        $zip->close();
        // أي خلية جديدة في العمود ترث تنسيقه
        $format = fn (string $cell) => $book->getCellXfByIndex($data->getCell($cell)->getXfIndex())->getNumberFormat()->getFormatCode();
        foreach (['patient_ID', 'phone_number1', 'phone_number2'] as $field) {
            $this->assertSame('@', $format($letter($field).'500'), $field);
        }
        $this->assertSame('yyyy-mm-dd', $format($letter('date').'500'));

        $branch = $data->getCell($letter('branch_id').'2')->getDataValidation();
        $this->assertSame('list', $branch->getType());
        $this->assertTrue($branch->getShowErrorMessage());
        $this->assertStringContainsString("'القوائم'!", $branch->getFormula1());
        $this->assertFalse($data->getCell($letter('doctor').'2')->getDataValidation()->getShowErrorMessage());

        $values = array_merge(...$lists->toArray(null, false, false, false));
        foreach ([$this->branchName, $doctor->name, ...Record::DISPLACEMENT_STATUSES, ...Record::INCOME_STATUSES, ...Record::FAMILY_BURDENS] as $value) {
            $this->assertContains($value, $values);
        }
    }

    public function test_the_template_carries_only_what_the_user_may_write(): void
    {
        $headers = $this->headers($this->downloadTemplate($this->makeUser(['records.import', 'records.financier-number']))->getSheet(0));

        foreach (['حصة الطبيب', 'حصة التخدير', 'المبيت', 'خاص', 'التاريخ', 'التاريخ *'] as $hidden) {
            $this->assertNotContains($hidden, $headers);
        }
        $this->assertContains('التكلفة *', $headers);
        $this->assertContains('طبيب التخدير', $headers);
    }

    // ===== الدورة الكاملة =====

    public function test_the_filled_template_imports_into_the_new_page_after_confirmation_only(): void
    {
        $user = $this->makeUser([...self::IMPORTER, 'records.financial']);
        $financier = Financier::create(['financier_number' => '990001', 'name' => 'مؤسسة الاختبار '.Str::random(5)]);
        $newDoctor = 'طبيب جديد '.Str::random(6);

        $book = $this->downloadTemplate($user);
        $sheet = $book->getSheetByName('البيانات');
        $rows = [$this->row(['name' => 'حالة النموذج 1', 'doctor' => 'د. '.$newDoctor, 'doctor_share' => 300, 'distributed' => 'نعم', 'notes' => "سطر\nثان"]), $this->row(['name' => 'حالة النموذج 2', 'patient_ID' => '400000002', 'doctor' => $newDoctor])];
        foreach ($rows as $index => $row) {
            foreach (ImportColumns::fields() as $column => $field) {
                if (isset($row[$field])) {
                    $sheet->setCellValueExplicit([$column + 1, $index + 2], (string) $row[$field], DataType::TYPE_STRING);
                }
            }
        }

        $counts = $this->counts();
        $html = $this->preview($user, $this->save($book))->assertOk()
            ->assertSee('تمت معالجة الأسماء كاملة، بقي التأكيد')
            ->assertSee($newDoctor)->getContent();
        // الفحص لا يكتب شيئاً
        $this->assertSame($counts, $this->counts());

        $this->confirm($user, $html, ['financier_number' => '990001'])
            ->assertRedirect(route('records.import.page'))
            ->assertSessionHas('import_result', fn (array $result) => $result['count'] === 2 && $result['newDoctors'] === 1 && $result['skipped'] === 0);

        $first = Record::where('name', 'حالة النموذج 1')->firstOrFail();
        $this->assertSame('new', $first->stage);
        $this->assertSame(Record::SOURCE_INSTITUTION, $first->nomination_source);
        $this->assertSame('990001', $first->financier_number);
        $this->assertEquals($this->branchId, $first->branch_id);
        $this->assertSame('2025-05-01', $first->date);
        $this->assertSame('400000001', $first->patient_ID);
        $this->assertSame('0590000001', $first->phone_number1);
        $this->assertSame('د. '.$newDoctor, $first->doctor);
        $this->assertSame('resident_safe', $first->displacement_status);
        $this->assertSame('unemployed', $first->income_status);
        $this->assertSame('none', $first->family_burden);
        $this->assertTrue($first->distributed);
        $this->assertEquals(300, $first->doctor_share);
        $this->assertSame("سطر\nثان", $first->notes);
        $this->assertSame($user->id, (int) $first->user_id);
        $this->assertSame($user->name, $first->user_name);
        $this->assertEquals(0, $first->done);
        foreach (['eligible', 'branch_notes', 'management_status', 'management_notes', 'phone_number2', 'bed'] as $column) {
            $this->assertNull($first->{$column}, $column);
        }
        $this->assertSame(1, Doctor::where('name', $newDoctor)->count());
        $this->assertSame(2, Record::where('name', 'like', 'حالة النموذج%')->count());
        $this->assertTrue(Logs::where('message', 'like', 'تم استيراد 2 حالة%')->exists());

        // لا يبقى من الملف إلا أثر النتيجة
        $this->assertSame([], array_filter(Storage::disk('local')->allFiles('imports'), fn (string $file) => ! str_ends_with($file, '.done')));
        $this->actingAs($user)->get(route('records.import.page'))->assertOk();
    }

    public function test_what_real_excel_does_to_values_is_cleaned(): void
    {
        $user = $this->makeUser([...self::IMPORTER, 'records.financial']);
        Financier::create(['financier_number' => '990002', 'name' => 'مؤسسة '.Str::random(5)]);

        $rows = [
            // الأصفار محذوفة: خلايا رقمية، والتاريخ رقم تسلسلي
            $this->row(['name' => '  أرقام    إكسل ', 'patient_ID' => 12345678, 'phone_number1' => 590000001, 'phone_number2' => 560000002, 'date' => 45778, 'age' => 30, 'amount' => 1500]),
            // أرقام عربية وفراغات وفواصل
            $this->row(['name' => 'أرقام عربية', 'patient_ID' => '٤٠٠ ٠٠٠ ٠٠٢', 'phone_number1' => '٠٥٩-٠٠٠-٠٠٠٢', 'phone_number2' => '+970 59 000 0003', 'date' => '٠١/٠٥/٢٠٢٥', 'age' => '٤٥', 'amount' => '١٬٥٠٠', 'doctor_share' => '2,000']),
            $this->row(['name' => 'تاريخ نصي', 'patient_ID' => '400000003', 'date' => '2025.5.1', 'branch_id' => '  '.$this->branchName.'  ', 'displacement_status' => ' مقيم  في منزل سليم ', 'family_burden' => 'high', 'distributed' => 'لا']),
        ];
        // ترتيب أعمدة مختلف، سطر عنوان فوق العناوين، عمود ترقيم، وصفوف فارغة في الآخر
        $fields = array_reverse(array_keys($this->row(['phone_number2' => '', 'doctor_share' => '', 'distributed' => ''])));
        $sheet = [['كشف الحالات'], array_merge(['م'], array_map(fn (string $field) => ' '.ImportColumns::label($field).' (إجباري) ', $fields))];
        foreach ($rows as $index => $row) {
            $sheet[] = array_merge([$index + 1], array_map(fn (string $field) => $row[$field] ?? '', $fields));
        }
        array_push($sheet, [4, '   '], [5], []);

        $html = $this->preview($user, $this->sheetFile($sheet))->assertOk()->assertSee('تمت معالجة الأسماء كاملة')->assertSee('أعيد الصفر المحذوف')->getContent();
        $this->assertStat($html, 'importTotal', 3);
        $this->confirm($user, $html, ['financier_number' => '990002'])->assertSessionHas('import_result');

        $excel = Record::where('name', 'أرقام إكسل')->firstOrFail();
        $this->assertSame(['012345678', '0590000001', '0560000002', '2025-05-01'], [$excel->patient_ID, $excel->phone_number1, $excel->phone_number2, $excel->date]);
        $this->assertEquals(1500, $excel->amount);

        $arabic = Record::where('name', 'أرقام عربية')->firstOrFail();
        $this->assertSame(['400000002', '0590000002', '0590000003', '2025-05-01', '45'], [$arabic->patient_ID, $arabic->phone_number1, $arabic->phone_number2, $arabic->date, $arabic->age]);
        $this->assertEquals(1500, $arabic->amount);
        $this->assertEquals(2000, $arabic->doctor_share);

        $text = Record::where('name', 'تاريخ نصي')->firstOrFail();
        $this->assertSame(['2025-05-01', 'resident_safe', 'high'], [$text->date, $text->displacement_status, $text->family_burden]);
        $this->assertFalse($text->distributed);
    }

    public function test_value_cleaning_rules(): void
    {
        $this->assertSame('2025-05-01', ImportValues::date(45778));
        $this->assertSame('2025-05-01', ImportValues::date(45778.75));
        $this->assertSame('2025-05-01', ImportValues::date(45778 - 1462, true));
        $this->assertSame('2025-05-01', ImportValues::date('1-5-2025'));
        $this->assertSame('2025-05-01', ImportValues::date('1/5/25'));
        $this->assertSame('2025-05-01', ImportValues::date('2025-05-01 00:00:00'));
        foreach (['2025-02-30', '5/13/2025', 'أمس', '1990-01-01', 2025, true] as $bad) {
            $this->assertNull(ImportValues::date($bad), (string) json_encode($bad));
        }
        $this->assertSame(['value' => '001234567', 'padded' => true], ImportValues::patientId(1234567));
        // رقم ناقص مكتوب نصاً لا يُكمل: خطأ يصلحه المستخدم
        $this->assertSame(['value' => '12345678', 'padded' => false], ImportValues::patientId('12345678'));
        $this->assertSame(['value' => '12345', 'padded' => false], ImportValues::patientId(12345));
        $this->assertSame('0591234567', ImportValues::phone('00972591234567'));
        $this->assertSame('0591234567', ImportValues::phone("\u{200F}591234567"));
        $this->assertSame('1,5', ImportValues::number('1,5'));
        $this->assertSame('1500.5', ImportValues::number('١٥٠٠٫٥'));
    }

    // ===== الأخطاء =====

    public function test_every_bad_row_is_reported_with_its_line_column_and_reason_and_only_valid_rows_import(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        Financier::create(['financier_number' => '990003', 'name' => 'مؤسسة '.Str::random(5)]);
        $cases = [
            3 => ['branch_id', 'فرع غير موجود', 'الفرع غير موجود، اختره من القائمة'],
            4 => ['branch_id', '', 'حقل «الفرع» مطلوب'],
            5 => ['patient_ID', '12345', 'رقم الهوية 9 أرقام'],
            6 => ['phone_number1', '0790000000', 'رقم الجوال 10 أرقام تبدأ بـ05'],
            7 => ['date', 'غداً', 'التاريخ غير مفهوم'],
            8 => ['age', '200', 'قيمة «العمر» أكبر'],
            9 => ['amount', 'ألف', 'حقل «التكلفة» يجب أن يكون رقماً'],
            10 => ['displacement_status', 'نازح', 'قيمة غير موجودة في قائمة «حالة النزوح»'],
            11 => ['doctor', '', 'حقل «الطبيب» مطلوب'],
            12 => ['name', str_repeat('ا', 201), 'قيمة «اسم المريض» أكبر أو أطول'],
            13 => ['distributed', 'ربما', 'اكتب «نعم» أو «لا»'],
        ];
        $rows = [$this->row(['name' => 'صف سليم', 'patient_ID' => '400000010'])];
        foreach ($cases as $line => [$field, $value]) {
            $rows[] = $this->row([$field => $value, 'distributed' => $field === 'distributed' ? $value : '', 'patient_ID' => $field === 'patient_ID' ? $value : sprintf('4000001%02d', $line)]);
        }
        $before = $this->counts();

        $html = $this->preview($user, $this->upload($rows))->assertOk()->assertDontSee('تمت معالجة الأسماء كاملة')->getContent();
        $this->assertStat($html, 'importValid', 1);
        $this->assertStat($html, 'importInvalid', count($cases));
        $errors = $this->errorLines($html);
        $this->assertCount(count($cases), $errors, json_encode($errors, JSON_UNESCAPED_UNICODE));
        $fields = array_keys($this->row(['distributed' => '']));
        foreach (array_values($cases) as $index => [$field, , $reason]) {
            $line = $index + 3;
            $this->assertSame((string) $line, $errors[$index][0]);
            $this->assertSame(ImportColumns::label($field).' '.Coordinate::stringFromColumnIndex(array_search($field, $fields, true) + 1), $errors[$index][2]);
            $this->assertStringContainsString($reason, $errors[$index][4], "السطر {$line}");
        }

        // بدون «الصحيح فقط» لا يُستورد شيء
        $this->confirm($user, $html, ['financier_number' => '990003', 'only_valid' => null])->assertSessionHas('import_error');
        $this->assertSame($before, $this->counts());

        $this->confirm($user, $html, ['financier_number' => '990003', 'only_valid' => 1])
            ->assertSessionHas('import_result', fn (array $result) => $result['count'] === 1 && $result['skipped'] === count($cases));
        $this->assertSame($before['records'] + 1, Record::count());
        $this->assertTrue(Record::where('name', 'صف سليم')->exists());
    }

    public function test_a_file_with_no_valid_row_cannot_be_confirmed(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        $html = $this->preview($user, $this->upload([$this->row(['patient_ID' => '1'])]))
            ->assertOk()->assertSee('كل الصفوف فيها أخطاء')->assertDontSee('id="importConfirmForm"', false)->getContent();

        $this->assertStat($html, 'importValid', 0);
    }

    public function test_unusable_files_are_rejected_with_a_reason(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        $headers = array_map(ImportColumns::label(...), array_keys($this->row()));
        $values = array_values($this->row());
        $text = $this->tempFile('xlsx');
        file_put_contents($text, 'ليس ملف إكسيل');
        $repeated = $headers;
        $repeated[] = 'الاسم';

        $cases = [
            'ملف غير إكسيل' => [new UploadedFile($text, 'x.xlsx', null, null, true), 'ليس ملف Excel صالحاً'],
            'امتداد آخر' => [new UploadedFile($text, 'x.csv', null, null, true), 'بصيغة xlsx'],
            'بلا عناوين' => [$this->sheetFile([$values, $values]), 'صف العناوين'],
            'عمود إجباري ناقص' => [$this->sheetFile([array_slice($headers, 1), array_slice($values, 1)]), 'أعمدة إجبارية غير موجودة في الملف: التاريخ'],
            'عمود مكرر' => [$this->sheetFile([$repeated, $values]), 'عمود مكرر'],
            'بلا صفوف' => [$this->sheetFile([$headers, []]), 'لا توجد صفوف بيانات'],
            'أكثر من الحد' => [$this->sheetFile([$headers, ...array_fill(0, ImportFileParser::MAX_ROWS + 1, $values)]), 'أكثر من 2000 صف'],
        ];

        foreach ($cases as $case => [$file, $reason]) {
            $response = $this->actingAs($user)->post(route('records.import.preview'), ['file' => $file]);
            $response->assertRedirect(route('records.import.page'))->assertSessionHasErrors('file');
            $this->assertStringContainsString($reason, session('errors')->first('file'), $case);
        }
        $this->actingAs($user)->post(route('records.import.preview'))->assertSessionHasErrors('file');
        $this->assertSame([], Storage::disk('local')->allFiles('imports'));
    }

    public function test_two_thousand_rows_are_checked_and_imported(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        Financier::create(['financier_number' => '990004', 'name' => 'مؤسسة '.Str::random(5)]);
        $rows = [];
        for ($i = 0; $i < ImportFileParser::MAX_ROWS; $i++) {
            $rows[] = $this->row(['name' => 'دفعة كبيرة '.$i, 'patient_ID' => (string) (500000000 + $i)]);
        }
        $before = Record::count();

        $started = microtime(true);
        $html = $this->preview($user, $this->upload($rows))->assertOk()->getContent();
        $this->confirm($user, $html, ['financier_number' => '990004'])->assertSessionHas('import_result');

        $this->assertSame($before + ImportFileParser::MAX_ROWS, Record::count());
        $this->assertLessThan(60, microtime(true) - $started);
    }

    // ===== التنبيهات =====

    public function test_duplicate_ids_show_the_old_record_and_do_not_block(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        Financier::create(['financier_number' => '990005', 'name' => 'مؤسسة '.Str::random(5)]);
        $old = $this->makeRecord(['patient_ID' => ' 012345001 ', 'name' => 'سجل سابق ظاهر', 'operation' => 'عملية سابقة', 'doctor' => 'طبيب سابق', 'date' => '2024-02-03', 'branch_id' => $this->branchId, 'nomination_source' => null]);
        $archived = $this->makeRecord(['patient_ID' => '012345001', 'name' => 'سجل مؤرشف سابق']);
        Record::withoutEvents(fn () => $archived->forceFill(['archived' => 1])->save());
        // محفوظ بلا صفره الأول
        $short = $this->makeRecord(['patient_ID' => '12345002', 'name' => 'سجل بلا صفر']);

        $rows = [
            $this->row(['name' => 'مكرر في النظام', 'patient_ID' => '012345001']),
            $this->row(['name' => 'صفر محذوف', 'patient_ID' => 12345002]),
            $this->row(['name' => 'مكرر في الملف أ', 'patient_ID' => '400000077']),
            $this->row(['name' => 'مكرر في الملف ب', 'patient_ID' => '400000077']),
        ];
        $html = $this->preview($user, $this->upload($rows))->assertOk()
            ->assertSee('تمت معالجة الأسماء كاملة')
            ->assertSee('سجل سابق ظاهر')->assertSee('عملية سابقة')->assertSee('طبيب سابق')->assertSee('2024-02-03')->assertSee($this->branchName)
            ->assertSee('سجل مؤرشف سابق')->assertSee('سجل بلا صفر')
            ->assertSee(route('records.index', ['focus' => $old->id]), false)
            ->assertSee('أرقام هوية مكررة داخل الملف')
            ->assertSee('السطر 4: مكرر في الملف أ')->assertSee('السطر 5: مكرر في الملف ب')
            ->getContent();
        $this->assertStat($html, 'importWarnings', 3 + count($this->newDoctorsIn($html)));

        $limited = $this->makeUser(['records.view', 'records.import', 'records.financier-number']);
        $this->preview($limited, $this->upload($rows))->assertOk()
            ->assertSee('سجل سابق ظاهر')->assertDontSee('سجل مؤرشف سابق')->assertSee('ضمن الحالات المغلقة');

        $html = $this->preview($user, $this->upload($rows))->getContent();
        $this->confirm($user, $html, ['financier_number' => '990005'])->assertSessionHas('import_result', fn (array $result) => $result['count'] === 4);
        $this->assertNotNull($this->freshRecord($short));
        $this->assertSame('سجل سابق ظاهر', $this->freshRecord($old)->name);
    }

    public function test_a_doctor_known_by_any_form_is_not_new(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        $suffix = Str::random(6);
        Doctor::create(['name' => 'أحمد '.$suffix, 'aliases' => ['حمادة '.$suffix]]);
        $rows = [$this->row(['doctor' => 'د. احمد '.$suffix]), $this->row(['doctor' => 'حمادة '.$suffix, 'patient_ID' => '400000099'])];

        $this->preview($user, $this->upload($rows))->assertOk()->assertDontSee('id="importNewDoctors"', false);
    }

    public function test_columns_outside_the_users_permissions_are_ignored_and_the_date_is_today(): void
    {
        Carbon::setTestNow('2026-03-04 10:00:00');
        $user = $this->makeUser(['records.view', 'records.import', 'records.financier-number']);
        Financier::create(['financier_number' => '990006', 'name' => 'مؤسسة '.Str::random(5)]);
        $row = $this->row(['name' => 'بلا صلاحيات', 'date' => 'أي كلام', 'doctor_share' => 300, 'bed' => 'خطأ']) + ['management_status' => 'موافق', 'done' => 1, 'financier_number' => '5'];
        $headers = array_merge(array_map(ImportColumns::label(...), array_slice(array_keys($row), 0, -3)), ['موافقة الإدارة', 'تمت العملية', 'رقم الممول']);

        $html = $this->preview($user, $this->sheetFile([$headers, array_values($row)]))->assertOk()
            ->assertSee('تمت معالجة الأسماء كاملة')
            ->assertSee('ليست ضمن صلاحياتك')->assertSee('موافقة الإدارة، تمت العملية')->assertSee('المؤسسة تُختار عند التأكيد')->getContent();
        $this->confirm($user, $html, ['financier_number' => '990006'])->assertSessionHas('import_result');

        $record = Record::where('name', 'بلا صلاحيات')->firstOrFail();
        $this->assertSame('2026-03-04', $record->date);
        $this->assertSame('990006', $record->financier_number);
        $this->assertEquals(0, $record->done);
        foreach (['doctor_share', 'bed', 'management_status', 'done_at'] as $column) {
            $this->assertNull($record->{$column}, $column);
        }
        Carbon::setTestNow();
    }

    // ===== المؤسسة =====

    public function test_a_new_organisation_is_created_at_confirmation_with_the_forms_checks(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        $existing = Financier::create(['financier_number' => '990007', 'name' => 'مؤسسة الأمل '.Str::random(5)]);
        $this->makeRecord(['financier_number' => '990008']);
        $html = $this->preview($user, $this->upload([$this->row(['name' => 'حالة مؤسسة جديدة'])]))->getContent();
        $before = $this->counts();
        $new = ['organisation_mode' => 'new', 'organisation_name' => 'مؤسسة جديدة '.Str::random(5), 'organisation_number' => '990009'];

        $refused = [
            [['organisation_mode' => 'existing'], 'financier_number'],
            [['organisation_mode' => 'existing', 'financier_number' => '123450000'], 'financier_number'],
            [['organisation_name' => ''] + $new, 'organisation_name'],
            [['organisation_number' => 'abc'] + $new, 'organisation_number'],
            [['organisation_number' => '990007'] + $new, 'organisation_number'],
            [['organisation_name' => '  '.str_replace('أ', 'ا', $existing->name)] + $new, 'organisation_name'],
            [['organisation_number' => '990008'] + $new, 'organisation_confirmed'],
        ];
        foreach ($refused as [$input, $field]) {
            $this->confirm($user, $html, $input)->assertSessionHasErrors($field);
            $this->assertSame($before, $this->counts(), $field);
        }
        // الرفض يعيد الصفحة برسالته ومربع التأكيد
        $this->actingAs($user)->followingRedirects()->post(route('records.import.confirm'), $this->confirmPayload($html, ['organisation_number' => '990008'] + $new))
            ->assertOk()->assertSee('من السجلات بدون ممول')->assertSee('name="organisation_confirmed"', false);

        $this->confirm($user, $html, ['organisation_number' => '990008', 'organisation_confirmed' => 1] + $new)->assertSessionHas('import_result', fn (array $result) => $result['newOrganisation']);

        $this->assertSame($new['organisation_name'], Financier::where('financier_number', '990008')->firstOrFail()->name);
        $this->assertSame('990008', Record::where('name', 'حالة مؤسسة جديدة')->firstOrFail()->financier_number);
    }

    public function test_without_the_financier_name_column_an_organisation_cannot_be_added(): void
    {
        $columns = array_values(array_diff(array_keys(\App\Models\ColumnProfile::COLUMNS), ['financier']));
        $user = $this->makeUser(self::IMPORTER, ['column_profile_id' => $this->restrictedProfile($columns)->id]);
        $financier = Financier::create(['financier_number' => '990010', 'name' => 'اسم ممول مخفي']);
        $html = $this->preview($user, $this->upload([$this->row()]))->assertOk()
            ->assertDontSee('اسم ممول مخفي')->assertDontSee('id="organisation_name"', false)->getContent();
        $before = $this->counts();

        $this->confirm($user, $html, ['organisation_mode' => 'new', 'organisation_name' => 'جديدة', 'organisation_number' => '990011'])->assertSessionHasErrors('organisation_name');
        $this->assertSame($before, $this->counts());
        $this->confirm($user, $html, ['financier_number' => $financier->financier_number])->assertSessionHas('import_result');
    }

    // ===== التأكيد والملف المؤقت =====

    public function test_confirming_twice_imports_once(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        $html = $this->preview($user, $this->upload([$this->row(['name' => 'مرة واحدة'])]))->getContent();
        $input = ['organisation_mode' => 'new', 'organisation_name' => 'مؤسسة مرة '.Str::random(5), 'organisation_number' => '990012'];

        $this->confirm($user, $html, $input)->assertSessionHas('import_result');
        $second = $this->confirm($user, $html, $input);

        $second->assertSessionMissing('import_result');
        $this->actingAs($user)->get($second->headers->get('Location'))->assertOk()->assertSee('تم استيراد هذا الملف من قبل');
        $this->assertSame(1, Record::where('name', 'مرة واحدة')->count());
        $this->assertSame(1, Financier::where('financier_number', '990012')->count());
    }

    public function test_a_file_being_imported_cannot_be_confirmed_again(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        Financier::create(['financier_number' => '990013', 'name' => 'مؤسسة '.Str::random(5)]);
        $html = $this->preview($user, $this->upload([$this->row(['name' => 'قيد الاستيراد'])]))->getContent();
        $token = $this->field($html, 'token');
        $store = app(\App\Services\RecordImport\ImportPreviewStore::class);

        $this->assertTrue($store->claim($user->id, $token));
        $this->assertFalse($store->claim($user->id, $token));
        $response = $this->confirm($user, $html, ['financier_number' => '990013']);

        $this->actingAs($user)->get($response->headers->get('Location'))->assertOk()->assertSee('قيد الاستيراد الآن');
        $this->assertSame(0, Record::where('name', 'قيد الاستيراد')->count());
    }

    public function test_a_failure_saves_nothing_and_can_be_confirmed_again(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        $rows = [$this->row(['name' => 'قبل الفشل', 'doctor' => 'طبيب فشل '.Str::random(6)]), $this->row(['name' => 'يفشل', 'patient_ID' => '400000055'])];
        $html = $this->preview($user, $this->upload($rows))->getContent();
        $input = ['organisation_mode' => 'new', 'organisation_name' => 'مؤسسة فشل '.Str::random(5), 'organisation_number' => '990014'];
        $before = $this->counts();
        $fail = true;
        Record::creating(function (Record $record) use (&$fail) {
            if ($fail && $record->name === 'يفشل') {
                throw new RuntimeException('عطل مقصود');
            }
        });

        $this->confirm($user, $html, $input)->assertSessionHas('import_error');
        $this->assertSame($before, $this->counts());

        $fail = false;
        $this->confirm($user, $html, $input)->assertSessionHas('import_result');
        $this->assertSame($before['records'] + 2, Record::count());
    }

    public function test_a_change_after_the_check_asks_for_a_new_review(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        Financier::create(['financier_number' => '990015', 'name' => 'مؤسسة '.Str::random(5)]);
        $html = $this->preview($user, $this->upload([$this->row(['name' => 'تغير بعد الفحص', 'patient_ID' => '400000066'])]))->getContent();
        // أُضيفت الحالة من مكان آخر بين الفحص والتأكيد
        $this->makeRecord(['patient_ID' => '400000066', 'name' => 'أضيفت للتو']);

        $this->confirm($user, $html, ['financier_number' => '990015'])->assertSessionHas('import_error');
        $this->assertSame(0, Record::where('name', 'تغير بعد الفحص')->count());

        $fresh = $this->actingAs($user)->get(route('records.import.page', ['preview' => $this->field($html, 'token')]))->assertSee('أضيفت للتو')->getContent();
        $this->confirm($user, $fresh, ['financier_number' => '990015'])->assertSessionHas('import_result');
    }

    public function test_the_preview_is_private_to_its_owner(): void
    {
        $owner = $this->makeUser(self::IMPORTER);
        $other = $this->makeSuperAdmin();
        Financier::create(['financier_number' => '990016', 'name' => 'مؤسسة '.Str::random(5)]);
        $html = $this->preview($owner, $this->upload([$this->row(['name' => 'ملف خاص'])]))->getContent();
        $token = $this->field($html, 'token');
        $this->assertSame(['imports/'.$owner->id.'/'.$token.'.json'], Storage::disk('local')->allFiles('imports'));

        $this->actingAs($other)->get(route('records.import.page', ['preview' => $token]))->assertOk()->assertDontSee('ملف خاص')->assertSee('انتهت صلاحية');
        $this->confirm($other, $html, ['financier_number' => '990016'])->assertSessionMissing('import_result');
        $this->actingAs($other)->post(route('records.import.confirm'), ['token' => $token, 'action' => 'cancel']);
        foreach (['../'.$owner->id.'/'.$token, ['x'], ''] as $bad) {
            $this->actingAs($other)->post(route('records.import.confirm'), ['token' => $bad])->assertRedirect(route('records.import.page'));
        }
        $this->assertSame(0, Record::where('name', 'ملف خاص')->count());
        Storage::disk('local')->assertExists('imports/'.$owner->id.'/'.$token.'.json');
        $this->actingAs($owner)->get(route('records.import.page', ['preview' => $token]))->assertSee('ملف خاص');
    }

    public function test_the_preview_is_cleaned_up_on_cancel_new_upload_and_expiry(): void
    {
        $user = $this->makeUser(self::IMPORTER);
        $files = fn () => Storage::disk('local')->allFiles('imports');

        $first = $this->field($this->preview($user, $this->upload([$this->row()]))->getContent(), 'token');
        $second = $this->field($this->preview($user, $this->upload([$this->row()]))->getContent(), 'token');
        $this->assertSame(['imports/'.$user->id.'/'.$second.'.json'], $files());
        $this->assertNotSame($first, $second);

        $this->actingAs($user)->post(route('records.import.confirm'), ['token' => $second, 'action' => 'cancel'])->assertSessionHas('import_info');
        $this->assertSame([], $files());

        $html = $this->preview($user, $this->upload([$this->row()]))->getContent();
        $this->travel(3)->hours();
        $this->confirm($user, $html, ['organisation_mode' => 'new', 'organisation_name' => 'متأخرة', 'organisation_number' => '990017'])->assertSessionMissing('import_result');
        $this->actingAs($user)->get(route('records.import.page', ['preview' => $this->field($html, 'token')]))->assertSee('انتهت صلاحية');
        $this->assertSame([], $files());
        $this->assertFalse(Financier::where('financier_number', '990017')->exists());
    }

    // ===== قارئ الملف =====

    public function test_the_reader_handles_inline_strings_rich_text_and_missing_references(): void
    {
        $path = $this->tempFile('xlsx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><x:workbook xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><x:workbookPr date1904="1"/><x:sheets><x:sheet name="البيانات" sheetId="1" r:id="rId7"/></x:sheets></x:workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId7" Type="x" Target="/xl/worksheets/s.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><r><t>اسم </t></r><r><t>غني</t></r><rPh><t>نطق</t></rPh></si></sst>');
        $zip->addFromString('xl/worksheets/s.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="2"><c r="B2" t="s"><v>0</v></c><c t="inlineStr"><is><t>مضمن</t></is></c><c r="E2"><v>4.00000001E8</v></c><c r="F2" t="str"><f>1</f><v>ناتج</v></c><c r="G2" s="3"/></row><row r="3"><c r="A3" s="1"/></row></sheetData></worksheet>');
        $zip->close();

        $reader = XlsxSheetReader::open($path);

        $this->assertTrue($reader->usesDate1904());
        $this->assertSame([2 => [2 => 'اسم غني', 3 => 'مضمن', 5 => 400000001, 6 => 'ناتج']], iterator_to_array($reader->rows('البيانات')));
    }

    // ===== أدوات =====

    /** صف صحيح (الحقل => القيمة كما تُكتب في الملف)، والتغييرات فوقه. */
    private function row(array $changes = []): array
    {
        return array_merge([
            'date' => '2025-05-01', 'name' => 'حالة مستوردة', 'patient_ID' => '400000001', 'age' => '30', 'phone_number1' => '0590000001',
            'operation' => 'عملية', 'doctor' => 'طبيب مستورد', 'amount' => '900', 'branch_id' => $this->branchName,
            'address' => 'العنوان الحالي', 'displacement_address' => 'العنوان السابق',
            'displacement_status' => Record::DISPLACEMENT_STATUSES['resident_safe'], 'income_status' => Record::INCOME_STATUSES['unemployed'],
            'family_burden' => Record::FAMILY_BURDENS['none'],
        ], $changes);
    }

    /** ملف بعناوين من أعمدة أول صف (كل الصفوف بنفس الحقول). */
    private function upload(array $rows): UploadedFile
    {
        $fields = array_keys(array_replace(...$rows));
        $sheet = [array_map(ImportColumns::label(...), $fields)];
        foreach ($rows as $row) {
            $sheet[] = array_map(fn (string $field) => $row[$field] ?? '', $fields);
        }

        return $this->sheetFile($sheet);
    }

    /** النصوص تُكتب نصاً والأرقام أرقاماً، كما يخزنها Excel. */
    private function sheetFile(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('البيانات');
        foreach (array_values($rows) as $line => $row) {
            foreach (array_values($row) as $column => $value) {
                if ($value !== '' && $value !== null) {
                    $sheet->setCellValueExplicit([$column + 1, $line + 1], $value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
        }

        return $this->save($book);
    }

    private function save(Spreadsheet $book): UploadedFile
    {
        $path = $this->tempFile('xlsx');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, 'حالات.xlsx', null, null, true);
    }

    private function tempFile(string $extension): string
    {
        $base = tempnam(sys_get_temp_dir(), 'imp');
        $path = $base.'.'.$extension;
        array_push($this->files, $base, $path);

        return $path;
    }

    private function downloadTemplate(User $user): Spreadsheet
    {
        $response = $this->actingAs($user)->get(route('records.import.template'))->assertOk();
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));
        $path = $this->tempFile('xlsx');
        file_put_contents($path, $response->streamedContent());

        return IOFactory::load($path);
    }

    private function headers($sheet): array
    {
        return $sheet->rangeToArray('A1:'.$sheet->getHighestDataColumn().'1', null, false, false, false)[0];
    }

    /** يرفع الملف ويرجع صفحة النتيجة. */
    private function preview(User $user, UploadedFile $file): TestResponse
    {
        $response = $this->actingAs($user)->post(route('records.import.preview'), ['file' => $file])->assertSessionHasNoErrors()->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringContainsString('preview=', $location);

        return $this->actingAs($user)->get($location);
    }

    private function confirm(User $user, string $html, array $input): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($user)->post(route('records.import.confirm'), $this->confirmPayload($html, $input));
    }

    /** ما يرسله نموذج التأكيد في الصفحة، مع اختيار المستخدم (null يحذف الحقل). */
    private function confirmPayload(string $html, array $input): array
    {
        $payload = $input + ['token' => $this->field($html, 'token'), 'signature' => $this->field($html, 'signature'), 'organisation_mode' => 'existing'];
        if (str_contains($html, 'name="only_valid"')) {
            $payload += ['only_valid' => 1];
        }

        return array_filter($payload, fn (mixed $value) => $value !== null);
    }

    private function field(string $html, string $name): string
    {
        $this->assertSame(1, preg_match('/name="'.$name.'" value="([^"]+)"/', $html, $match), $name);

        return $match[1];
    }

    private function assertStat(string $html, string $id, int $expected): void
    {
        $this->assertSame(1, preg_match('/id="'.$id.'">([\d,]+)</', $html, $match), $id);
        $this->assertSame($expected, (int) str_replace(',', '', $match[1]), $id);
    }

    /** @return list<list<string>> خلايا جدول الأخطاء */
    private function errorLines(string $html): array
    {
        $this->assertSame(1, preg_match('/id="importErrors".*?<tbody>(.*?)<\/tbody>/s', $html, $table));
        preg_match_all('/<tr>(.*?)<\/tr>/s', $table[1], $rows);

        return array_map(function (string $row) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $cells);

            return array_map(fn (string $cell) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($cell)))), $cells[1]);
        }, $rows[1]);
    }

    private function newDoctorsIn(string $html): array
    {
        if (! preg_match('/id="importNewDoctors".*?<ul class="imp-chips">(.*?)<\/ul>/s', $html, $list)) {
            return [];
        }
        preg_match_all('/<li/', $list[1], $items);

        return $items[0];
    }

    private function counts(): array
    {
        return ['records' => Record::count(), 'financiers' => Financier::count(), 'doctors' => Doctor::count(), 'logs' => Logs::count()];
    }
}
