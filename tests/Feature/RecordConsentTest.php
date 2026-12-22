<?php

namespace Tests\Feature;

use App\Http\Controllers\RecordConsentController;
use App\Models\Logs;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;
use ZipArchive;

/** المالك: E. ملف الإقرار (خطة 2.5). */
class RecordConsentTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private const JPG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    private const GIF = 'R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==';

    private const WEBP = 'UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA';

    private const OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** @var string[] */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Record::CONSENT_DISK);
    }

    protected function tearDown(): void
    {
        array_map(fn (string $path) => @unlink($path), $this->temporary);
        parent::tearDown();
    }

    // ===== الرفع =====

    public function test_a_holder_of_the_consent_ability_uploads_a_pdf_to_the_private_disk(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();

        $response = $this->upload($user, $record, $this->upload_file('إقرار المريض.pdf', self::PDF))->assertOk();

        $fresh = $this->freshRecord($record);
        $this->assertMatchesRegularExpression('#\Aconsents/[A-Za-z0-9]{40}\.pdf\z#', $fresh->consent_path);
        Storage::disk(Record::CONSENT_DISK)->assertExists($fresh->consent_path);
        $this->assertSame('إقرار المريض.pdf', $fresh->consent_name);
        $this->assertSame($user->id, (int) $fresh->consent_uploaded_by);
        $this->assertNotNull($fresh->consent_uploaded_at);
        $response->assertJson([
            'record_id' => $record->id,
            'consent' => 'مرفوع',
            'consent_name' => 'إقرار المريض.pdf',
            'consent_url' => route('records.consent.show', $record->id),
            'consent_upload_url' => route('records.consent.store', $record->id),
        ]);
        $this->assertStringNotContainsString('consents/', $response->getContent());
        // لا يتغير شيء من بيانات الحالة
        $this->assertSame(
            $this->snapshot($record, ['consent_path', 'consent_name', 'consent_uploaded_at', 'consent_uploaded_by']),
            array_diff_key($record->getAttributes(), array_flip(['consent_path', 'consent_name', 'consent_uploaded_at', 'consent_uploaded_by', 'updated_at'])),
        );
        $this->assertTrue(Logs::where('user_id', $user->id)->where('type', 'update')->exists());
        $this->assertStringContainsString('Require all denied', Storage::disk(Record::CONSENT_DISK)->get('consents/.htaccess'));
    }

    public function test_upload_needs_the_consent_or_the_done_ability_and_works_before_and_after_done(): void
    {
        $user = $this->uploader();
        $this->assertFalse($user->can('done', Record::class));

        $this->upload($user, $this->openRecord(), $this->upload_file('a.pdf', self::PDF))->assertOk();
        $this->upload($user, $this->openRecord(['done' => 1]), $this->upload_file('a.pdf', self::PDF))->assertOk();

        // من يحدد «تمت» يرفق ملف الخروج دون صلاحية الإقرار
        $doner = $this->makeUser(['records.view', 'records.done']);
        $this->assertFalse($doner->can('consent', Record::class));
        $this->upload($doner, $this->openRecord(), $this->upload_file('a.pdf', self::PDF))->assertOk();
    }

    public function test_every_allowed_type_is_stored_and_served_with_its_own_content_type(): void
    {
        $user = $this->uploader();
        $cases = [
            ['scan.pdf', self::PDF, 'pdf', 'application/pdf', 'inline'],
            ['scan.JPG', base64_decode(self::JPG), 'jpg', 'image/jpeg', 'inline'],
            ['scan.jpeg', base64_decode(self::JPG), 'jpg', 'image/jpeg', 'inline'],
            ['scan.png', base64_decode(self::PNG), 'png', 'image/png', 'inline'],
            // صورة بامتداد صورة أخرى تُحفظ بامتداد محتواها
            ['photo.jpg', base64_decode(self::PNG), 'png', 'image/png', 'inline'],
            ['scan.gif', base64_decode(self::GIF), 'gif', 'image/gif', 'inline'],
            ['scan.webp', base64_decode(self::WEBP), 'webp', 'image/webp', 'inline'],
            ['form.docx', $this->docx(), 'docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'attachment'],
            ['form.doc', $this->doc(['WordDocument']), 'doc', 'application/msword', 'attachment'],
        ];

        foreach ($cases as [$name, $content, $extension, $type, $disposition]) {
            $record = $this->openRecord();
            $this->upload($user, $record, $this->upload_file($name, $content))->assertOk();
            $fresh = $this->freshRecord($record);
            $this->assertStringEndsWith('.'.$extension, $fresh->consent_path, $name);
            $this->assertStringEndsWith('.'.$extension, $fresh->consent_name, $name);

            $response = $this->actingAs($user)->get(route('records.consent.show', $record->id))->assertOk();
            $response->assertHeader('Content-Type', $type);
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
            $response->assertHeader('Referrer-Policy', 'no-referrer');
            $this->assertStringStartsWith($disposition.';', $response->headers->get('Content-Disposition'), $name);
            $cache = $response->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cache);
            $this->assertStringContainsString('private', $cache);
            $this->assertStringNotContainsString('public', $cache);
            $policy = $response->headers->get('Content-Security-Policy');
            $this->assertStringContainsString('frame-ancestors', $policy);
            $this->assertSame($extension !== 'pdf', str_contains($policy, 'sandbox'), $name);
            $this->assertSame($content, $response->baseResponse->getFile()->getContent(), $name);
        }
    }

    public function test_dangerous_or_disguised_files_are_rejected_and_nothing_is_stored(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();
        $html = '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>';
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>';
        $php = '<?php echo shell_exec($_GET["c"]);';
        $exe = "MZ\x90\x00\x03\x00\x00\x00".str_repeat("\x00", 200);
        $cases = [
            // امتداد ممنوع
            ['page.html', $html], ['image.svg', $svg], ['shell.php', $php], ['setup.exe', $exe],
            ['macro.docm', $this->docx(['word/vbaProject.bin' => 'x'])], ['page.pdf.html', self::PDF],
            ['noextension', self::PDF], ['script.js', 'alert(1)'], ['sheet.xlsx', $this->docx()],
            ['trailing.php ', self::PDF],
            // محتوى لا يطابق الامتداد
            ['page.pdf', $html], ['image.png', $svg], ['shell.jpg', $php], ['setup.pdf', $exe],
            ['late.pdf', $html.self::PDF], ['picture.pdf', base64_decode(self::PNG)], ['paper.png', self::PDF],
            ['broken.png', "\x89PNG\r\n\x1A\n<script>alert(1)</script>"], ['broken.gif', 'GIF89a'],
            // حاويات ليست مستند Word سليماً
            ['archive.docx', $this->zip(['payload.exe' => $exe])], ['fake.docx', $html],
            ['macro.docx', $this->docx(['word/vbaProject.bin' => 'x'])],
            ['activex.docx', $this->docx(['word/activeX/activeX1.xml' => '<x/>'])],
            ['object.docx', $this->docx(['word/embeddings/oleObject1.bin' => $exe])],
            ['renamed.docx', $this->docx([], 'application/vnd.ms-word.document.macroEnabled.main+xml')],
            ['installer.doc', $this->doc(['SummaryInformation'])],
            ['macro.doc', $this->doc(['WordDocument', '_VBA_PROJECT'])],
            ['package.doc', $this->doc(['WordDocument', 'Ole10Native'])],
            ['fake.doc', $html],
            ['empty.pdf', ''],
        ];

        foreach ($cases as [$name, $content]) {
            $this->upload($user, $record, $this->upload_file($name, $content))
                ->assertStatus(422)->assertJsonValidationErrors('consent');
        }

        $this->assertSame([], Storage::disk(Record::CONSENT_DISK)->allFiles());
        $this->assertNull($this->freshRecord($record)->consent_path);
    }

    public function test_the_declared_browser_type_is_ignored(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();
        $path = $this->temporaryFile('<html><script>alert(1)</script></html>');

        $this->upload($user, $record, new UploadedFile($path, 'a.pdf', 'application/pdf', null, true))->assertStatus(422);
    }

    public function test_the_size_limit_is_25_megabytes(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();
        $exact = self::PDF.str_repeat(' ', RecordConsentController::MAX_BYTES - strlen(self::PDF));

        $this->upload($user, $record, $this->upload_file('big.pdf', $exact.' '))
            ->assertStatus(422)->assertJsonPath('errors.consent.0', RecordConsentController::REASON_TOO_LARGE);
        $this->assertSame([], Storage::disk(Record::CONSENT_DISK)->allFiles());

        $this->upload($user, $record, $this->upload_file('big.pdf', $exact))->assertOk();
    }

    public function test_a_file_php_refused_or_cut_gets_a_clear_arabic_message(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();
        $path = $this->temporaryFile(self::PDF);

        foreach ([UPLOAD_ERR_INI_SIZE => RecordConsentController::REASON_SERVER_LIMIT, UPLOAD_ERR_PARTIAL => RecordConsentController::REASON_INCOMPLETE] as $error => $reason) {
            $this->upload($user, $record, new UploadedFile($path, 'a.pdf', null, $error, true))
                ->assertStatus(422)->assertJsonPath('errors.consent.0', $reason);
        }
        $this->ajaxAs($user)->post(route('records.consent.store', $record->id))
            ->assertStatus(422)->assertJsonPath('errors.consent.0', RecordConsentController::REASON_MISSING);
    }

    public function test_a_request_larger_than_post_max_size_is_refused_with_413(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();

        $this->actingAs($user)->call('POST', route('records.consent.store', $record->id), [], [], [], [
            'CONTENT_LENGTH' => (string) (ini_parse_quantity(ini_get('post_max_size')) + 1),
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ])->assertStatus(413);
    }

    public function test_only_one_file_is_accepted(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();
        $file = fn () => $this->upload_file('a.pdf', self::PDF);

        foreach ([['consent' => [$file(), $file()]], ['consent' => $file(), 'other' => $file()]] as $data) {
            $this->ajaxAs($user)->post(route('records.consent.store', $record->id), $data)
                ->assertStatus(422)->assertJsonPath('errors.consent.0', RecordConsentController::REASON_ONE_FILE);
        }
        $this->assertSame([], Storage::disk(Record::CONSENT_DISK)->allFiles());
    }

    public function test_a_new_upload_replaces_the_old_file(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();
        $this->upload($user, $record, $this->upload_file('first.pdf', self::PDF))->assertOk();
        $first = $this->freshRecord($record)->consent_path;

        $this->upload($user, $record, $this->upload_file('second.png', base64_decode(self::PNG)))->assertOk();

        $second = $this->freshRecord($record)->consent_path;
        Storage::disk(Record::CONSENT_DISK)->assertMissing($first);
        Storage::disk(Record::CONSENT_DISK)->assertExists($second);
        $this->assertCount(2, Storage::disk(Record::CONSENT_DISK)->allFiles()); // الملف و.htaccess
    }

    public function test_a_rejected_replacement_keeps_the_old_file(): void
    {
        $user = $this->uploader();
        $record = $this->openRecord();
        $this->upload($user, $record, $this->upload_file('first.pdf', self::PDF))->assertOk();
        $first = $this->freshRecord($record)->consent_path;

        $this->upload($user, $record, $this->upload_file('evil.pdf', '<html></html>'))->assertStatus(422);

        $this->assertSame($first, $this->freshRecord($record)->consent_path);
        Storage::disk(Record::CONSENT_DISK)->assertExists($first);
    }

    public function test_the_client_file_name_never_reaches_the_storage_path_and_is_cleaned(): void
    {
        $user = $this->uploader();
        $cases = [
            '../../../public/shell.pdf' => 'shell.pdf',
            '..\\..\\.env.pdf' => 'env.pdf',
            "invoice\u{202E}fdp.pdf" => 'invoice fdp.pdf',
            'a"<script>:*?|%.pdf' => 'a script.pdf',
            '.pdf' => 'إقرار.pdf',
            str_repeat('م', 400).'.pdf' => str_repeat('م', 150).'.pdf',
        ];

        foreach ($cases as $sent => $stored) {
            $record = $this->openRecord();
            $this->upload($user, $record, $this->upload_file($sent, self::PDF))->assertOk();
            $fresh = $this->freshRecord($record);
            $this->assertMatchesRegularExpression('#\Aconsents/[A-Za-z0-9]{40}\.pdf\z#', $fresh->consent_path);
            $this->assertSame($stored, $fresh->consent_name);
            $this->actingAs($user)->get(route('records.consent.show', $record->id))->assertOk();
        }
    }

    // ===== الصلاحيات =====

    public function test_upload_needs_the_consent_ability_and_page_access(): void
    {
        $record = $this->openRecord();

        foreach ([['records.view', 'records.update'], ['records.consent']] as $abilities) {
            $this->upload($this->makeUser($abilities), $record, $this->upload_file('a.pdf', self::PDF))->assertForbidden();
        }
        $this->assertNull($this->freshRecord($record)->consent_path);
        $this->assertSame([], Storage::disk(Record::CONSENT_DISK)->allFiles());

        $this->upload($this->makeSuperAdmin(), $record, $this->upload_file('a.pdf', self::PDF))->assertOk();
    }

    public function test_nothing_is_uploaded_to_an_archived_record(): void
    {
        $record = $this->openRecord(['archived' => 1]);

        foreach ([$this->uploader(['records.archive']), $this->makeSuperAdmin()] as $user) {
            $this->upload($user, $record, $this->upload_file('a.pdf', self::PDF))
                ->assertForbidden()->assertJsonPath('message', RecordConsentController::REASON_ARCHIVED);
        }
        $this->assertSame([], Storage::disk(Record::CONSENT_DISK)->allFiles());
    }

    public function test_guests_cannot_open_or_upload(): void
    {
        $record = $this->withFile($this->openRecord());

        $this->get(route('records.consent.show', $record->id))->assertRedirect(route('login'));
        $this->getJson(route('records.consent.show', $record->id))->assertUnauthorized();
        $this->post(route('records.consent.store', $record->id), [], ['Accept' => 'application/json'])->assertUnauthorized();
    }

    public function test_the_private_disk_route_does_not_serve_the_file_without_a_signature(): void
    {
        $record = $this->withFile($this->openRecord());

        $this->actingAs($this->makeSuperAdmin());
        $this->assertContains($this->get('/storage/'.$record->consent_path)->getStatusCode(), [403, 404]);
    }

    public function test_branch_users_reach_neither_route_even_when_granted(): void
    {
        $branch = $this->branch();
        $user = $this->makeUser(['records.view', 'records.consent', 'records.update', 'records.archive'], ['branch_id' => $branch->id]);
        $own = $this->withFile($this->openRecord(['branch_id' => $branch->id]));
        $other = $this->withFile($this->openRecord(['branch_id' => $this->branch()->id]));

        foreach ([[$own, 403], [$other, 404]] as [$record, $status]) {
            $this->ajaxAs($user)->get(route('records.consent.show', $record->id))->assertStatus($status);
            $this->upload($user, $record, $this->upload_file('a.pdf', self::PDF))->assertStatus($status);
            $this->assertSame($record->consent_path, $this->freshRecord($record)->consent_path);
        }
    }

    public function test_viewing_needs_page_access_but_not_the_upload_ability(): void
    {
        $record = $this->withFile($this->openRecord());

        $this->actingAs($this->makeUser(['records.view']))->get(route('records.consent.show', $record->id))->assertOk();
        $this->actingAs($this->makeUser(['records.consent', 'records.create']))->get(route('records.consent.show', $record->id))->assertForbidden();
    }

    public function test_a_column_profile_without_consent_cannot_open_the_file(): void
    {
        $record = $this->withFile($this->openRecord());
        $hidden = $this->makeUser(['records.view'], ['column_profile_id' => $this->restrictedProfile(['date'])->id]);
        $shown = $this->makeUser(['records.view'], ['column_profile_id' => $this->restrictedProfile(['consent'])->id]);

        $this->actingAs($hidden)->get(route('records.consent.show', $record->id))->assertForbidden();
        $this->actingAs($shown)->get(route('records.consent.show', $record->id))->assertOk();
    }

    public function test_an_archived_record_file_needs_the_archive_ability(): void
    {
        $record = $this->withFile($this->openRecord(['archived' => 1]));

        $this->actingAs($this->makeUser(['records.view']))->get(route('records.consent.show', $record->id))->assertForbidden();
        $this->actingAs($this->makeUser(['records.view', 'records.archive']))->get(route('records.consent.show', $record->id))->assertOk();
    }

    public function test_only_files_inside_the_consent_directory_are_ever_served(): void
    {
        $admin = $this->makeSuperAdmin();
        $disk = Storage::disk(Record::CONSENT_DISK);
        $disk->put('backups/secret.pdf', self::PDF);
        $disk->put('consents/page.html', '<script></script>');
        $disk->put('consents/sub/a.pdf', self::PDF);

        foreach (['backups/secret.pdf', 'consents/../backups/secret.pdf', '../../.env', 'consents/page.html', 'consents/.htaccess', 'consents/sub/a.pdf', "consents/a.pdf\n", 'consents/missing.pdf', null] as $path) {
            $record = $this->openRecord(['consent_path' => $path]);
            $this->actingAs($admin)->get(route('records.consent.show', $record->id))->assertNotFound();
        }
        $this->actingAs($admin)->get(route('records.consent.show', 999999999))->assertNotFound();
    }

    // ===== الصفحة =====

    public function test_the_page_has_the_column_and_upload_controls_by_permission(): void
    {
        $page = fn (User $user, string $route = 'records.index') => $this->actingAs($user)->get(route($route))->assertOk()->getContent();

        $html = $page($this->uploader());
        foreach (['data-label="الملفات"', 'id="consentField"', 'id="consentFormFile"', 'id="consentDoneFile"', 'js/records/consent.js', 'css/records-consent.css'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $config = $this->pageSettings($html);
        $this->assertTrue($config['canView']);
        $this->assertTrue($config['canUpload']);
        $this->assertSame(RecordConsentController::MAX_BYTES, $config['maxBytes']);
        $this->assertSame(RecordConsentController::uploadLimit(), $config['serverMaxBytes']);
        $this->assertSame(route('records.consent.store', ':id'), $config['storeUrl']);

        // مشاهدة فقط: العمود والقسم بلا خانات رفع
        $html = $page($this->makeUser(['records.view', 'records.update']));
        $this->assertStringContainsString('data-label="الملفات"', $html);
        $this->assertStringContainsString('id="consentField"', $html);
        $this->assertStringNotContainsString('id="consentFormFile"', $html);
        $this->assertStringNotContainsString('id="consentDoneFile"', $html);
        $this->assertFalse($this->pageSettings($html)['canUpload']);
        $this->assertNull($this->pageSettings($html)['storeUrl']);

        $branch = $this->makeUser(['records.view', 'records.consent', 'records.update'], ['branch_id' => $this->branch()->id]);
        $html = $page($branch);
        foreach (['data-label="الملفات"', 'id="consentField"', 'id="consentFormFile"', 'id="consentDoneFile"', 'js/records/consent.js', 'RecordsPage.config.consent'] as $part) {
            $this->assertStringNotContainsString($part, $html);
        }

        // رأس الجدول وذيله بنفس عدد الخلايا مع العمود وبدونه
        foreach ([$this->uploader(), $branch] as $user) {
            $html = $page($user);
            preg_match('#<table id="records-table".*?</table>#s', $html, $table);
            preg_match('#<thead>(.*?)</thead>#s', $table[0], $head);
            preg_match('#<tfoot>(.*?)</tfoot>#s', $table[0], $foot);
            $this->assertSame(preg_match_all('#<th[ >]#', $head[1]), preg_match_all('#<td[ >]#', $foot[1]));
        }
    }

    // ===== مساعدات =====

    private function pageSettings(string $html): array
    {
        $this->assertSame(1, preg_match('/RecordsPage\.config\.consent = (\{.*?\});<\/script>/s', $html, $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function uploader(array $extra = []): User
    {
        return $this->makeUser(['records.view', 'records.consent', ...$extra]);
    }

    private function openRecord(array $attributes = []): Record
    {
        return $this->fullRecord($attributes + ['done' => 0]);
    }

    private function withFile(Record $record): Record
    {
        Storage::disk(Record::CONSENT_DISK)->put($path = 'consents/file'.$record->id.'.pdf', self::PDF);
        $record->forceFill(['consent_path' => $path, 'consent_name' => 'إقرار.pdf'])->saveQuietly();

        return $this->freshRecord($record);
    }

    /** ملف فعلي على القرص (لا ملف وهمي يخمن نوعه من اسمه). */
    private function upload_file(string $name, string $content): UploadedFile
    {
        return new UploadedFile($this->temporaryFile($content), $name, null, null, true);
    }

    private function temporaryFile(string $content): string
    {
        $this->temporary[] = $path = tempnam(sys_get_temp_dir(), 'consent');
        file_put_contents($path, $content);

        return $path;
    }

    private function upload(User $user, Record $record, UploadedFile $file): TestResponse
    {
        return $this->ajaxAs($user)->post(route('records.consent.store', $record->id), ['consent' => $file]);
    }

    private function zip(array $entries): string
    {
        $this->temporary[] = $path = tempnam(sys_get_temp_dir(), 'consent');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return file_get_contents($path);
    }

    private function docx(array $extra = [], string $mainType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'): string
    {
        return $this->zip($extra + [
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="'.$mainType.'"/></Types>',
            'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>',
        ]);
    }

    /** حاوية OLE مصغرة بأسماء الأجزاء المطلوبة. */
    private function doc(array $entries): string
    {
        $content = self::OLE.str_repeat("\x00", 504);
        foreach ($entries as $entry) {
            $content .= str_pad(mb_convert_encoding($entry, 'UTF-16LE', 'UTF-8'), 128, "\x00");
        }

        return $content;
    }
}
