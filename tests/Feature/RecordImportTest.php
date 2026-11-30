<?php

namespace Tests\Feature;

use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** 0-أ.6: استيراد الإكسيل الحالي. */
class RecordImportTest extends TestCase
{
    use DatabaseTransactions;

    private const ROW = [
        'التاريخ' => '2025-05-01', 'الاسم' => 'مستورد', 'ممول' => '12', 'العمر' => '30', 'هوية' => '123456789',
        'جوال1' => '0590000001', 'جوال2' => '0590000002', 'العملية' => 'عملية', 'الطبيب' => 'طبيب', 'التكلفة' => '900',
        'حصة الطبيب' => '300', 'طبيب التخدير' => 'د. تخدير', 'حصة التخدير' => '70', 'المبيت' => '40', 'خاص' => '20',
        'ملاحظات' => 'ملاحظة', 'ملاحظات ثانوية' => 'ثانوية', 'تمت العملية' => '1',
    ];

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_anesthesia_doctor_and_share_go_to_their_own_columns(): void
    {
        $this->import($this->makeUser(['records.import', 'records.financial']), self::ROW);

        $record = Record::where('name', 'مستورد')->firstOrFail();
        $this->assertSame('د. تخدير', $record->anesthesia);
        $this->assertEquals(70, $record->anesthesiologists_share);
        $this->assertEquals(300, $record->doctor_share);
        $this->assertEquals(40, $record->bed);
        $this->assertEquals(20, $record->private);
    }

    public function test_the_non_financial_template_imports(): void
    {
        $this->importTemplate($this->makeUser(['records.import']), 'records_template2.xlsx');

        $record = Record::where('name', 'مستورد')->firstOrFail();
        $this->assertEquals(900, $record->amount);
        // «تمت العملية» لا تُستورد: كل سجل جديد يبدأ في «جديد»
        $this->assertEquals(0, $record->done);
        $this->assertSame('new', $record->stage);
        $this->assertNull($record->anesthesia);
        foreach (['doctor_share', 'anesthesiologists_share', 'bed', 'private'] as $column) {
            $this->assertNull($record->{$column}, $column);
        }
    }

    public function test_the_financial_template_imports(): void
    {
        $this->importTemplate($this->makeUser(['records.import', 'records.financial']), 'records_template.xlsx');

        $record = Record::where('name', 'مستورد')->firstOrFail();
        $this->assertSame('د. تخدير', $record->anesthesia);
        $this->assertEquals(70, $record->anesthesiologists_share);
    }

    public function test_missing_optional_columns_do_not_break_the_import(): void
    {
        $this->import($this->makeUser(['records.import']), ['التاريخ' => '2025-05-01', 'الاسم' => 'أعمدة قليلة']);

        $record = Record::where('name', 'أعمدة قليلة')->firstOrFail();
        $this->assertEquals(0, $record->done);
        $this->assertNull($record->doctor);
    }

    public function test_financial_columns_are_ignored_without_the_ability(): void
    {
        $this->import($this->makeUser(['records.import']), self::ROW);

        $record = Record::where('name', 'مستورد')->firstOrFail();
        foreach (['doctor_share', 'anesthesiologists_share', 'bed', 'private'] as $column) {
            $this->assertNull($record->{$column}, $column);
        }
        // التكلفة وطبيب التخدير بسلوكهما الحالي
        $this->assertEquals(900, $record->amount);
        $this->assertSame('د. تخدير', $record->anesthesia);
    }

    public function test_imported_records_never_skip_the_workflow(): void
    {
        $row = self::ROW + ['management_status' => 'موافق', 'ملاحظات الإدارة' => 'من الملف'];

        foreach ([$this->makeUser(['records.import', 'records.management', 'records.done']), $this->makeSuperAdmin()] as $index => $user) {
            $this->import($user, ['الاسم' => 'مستورد '.$index] + $row);
            $record = Record::where('name', 'مستورد '.$index)->firstOrFail();
            $this->assertNull($record->management_status);
            $this->assertNull($record->management_notes);
            $this->assertNull($record->eligible);
            $this->assertEquals(0, $record->done);
            $this->assertSame(Record::SOURCE_SECRETARIAT, $record->nomination_source);
            $this->assertSame('new', $record->stage);
        }
    }

    private function import(User $user, array $row): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([array_keys($row), array_values($row)], null, 'A1', true);
        $this->upload($user, $spreadsheet);
    }

    /** تعبئة صف في نموذج الإستيراد الفعلي الذي يحمّله المستخدم. */
    private function importTemplate(User $user, string $template): void
    {
        $spreadsheet = IOFactory::load(public_path('files/'.$template));
        $sheet = $spreadsheet->getActiveSheet();
        $headers = $sheet->toArray(null, false, false, false)[0];
        $sheet->fromArray([array_map(fn ($header) => self::ROW[$header] ?? null, $headers)], null, 'A2', true);
        $this->upload($user, $spreadsheet);
    }

    private function upload(User $user, Spreadsheet $spreadsheet): void
    {
        $base = tempnam(sys_get_temp_dir(), 'imp');
        $path = $base.'.xlsx';
        array_push($this->files, $base, $path);
        (new Xlsx($spreadsheet))->save($path);

        $this->withoutExceptionHandling()->actingAs($user)
            ->post(route('records.import'), ['file' => new UploadedFile($path, 'import.xlsx', null, null, true)])
            ->assertRedirect(route('records.index'));
    }
}
