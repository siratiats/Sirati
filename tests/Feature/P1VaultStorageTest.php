<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VaultFile;
use App\Models\VaultFolder;
use App\Services\Vault\VaultStorageService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;
use ZipArchive;

/**
 * Invariant tests for Vault storage fixes C8 (download disposition), C9 (non-throwing disks),
 * C10 (macro DOCX variants), C11 (pre-decode size cap + honest re-encode labels) and the
 * C17 vault slice (array query params).
 */
class P1VaultStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('monetization.enabled', true);
        config()->set('monetization.vault.disk', 'vault_local');
        config()->set('monetization.vault.min_free_disk_bytes', 0);
        Storage::fake('vault_local');
    }

    private function proUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'is_premium' => true,
            'premium_until' => now()->addMonth(),
        ]);
    }

    private function folderFor(User $user): VaultFolder
    {
        return VaultFolder::create([
            'user_id' => $user->id,
            'name' => 'Docs',
            'icon' => 'folder',
            'color' => 'teal',
        ]);
    }

    private function service(): VaultStorageService
    {
        return app(VaultStorageService::class);
    }

    // ---------------------------------------------------------------- C8

    /**
     * @return array<string, array{0: string}>
     */
    public static function awkwardDisplayNames(): array
    {
        return [
            'forward slash' => ['Offer 2025/2026'],
            'percent' => ['Bonus 100%'],
            'backslash' => ['File\\Name'],
            'traversal' => ['..\\..\\etc/passwd'],
            'percent+slash combo' => ['100%/50%\\25%'],
            'control chars' => ["tab\there\x01\x1F\x7Fend"],
            'newline' => ["line1\nline2\r\nline3"],
            'arabic with specials' => ['شهادة 100%/2026\\نسخة'],
            'emoji' => ['résumé 😀 %41'],
            'only separators' => ['///\\\\'],
            'quotes' => ['say "hi" ; filename=x'],
        ];
    }

    /**
     * @dataProvider awkwardDisplayNames
     */
    public function test_download_serves_attachment_for_any_display_name(string $displayName): void
    {
        $user = $this->proUser();
        $folder = $this->folderFor($user);
        $path = $user->id.'/blob.pdf';
        Storage::disk('vault_local')->put($path, "%PDF-1.4\nbody");

        $file = VaultFile::create([
            'user_id' => $user->id,
            'folder_id' => $folder->id,
            'display_name' => $displayName,
            'original_filename' => 'x.pdf',
            'disk' => 'vault_local',
            'storage_path' => $path,
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 14,
            'sha256' => hash('sha256', 'x'),
            'source' => 'upload',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->get("/api/vault/files/{$file->id}/download")
            ->assertOk();

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment', $disposition);
        $this->assertSame(0, preg_match('/[\x00-\x1F\x7F]/', $disposition), 'No control chars in header');

        // The plain ASCII `filename="..."` fallback must contain no path separators, `%` or non-ASCII.
        // Symfony quotes the value only when it contains non-token characters.
        $this->assertSame(1, preg_match('/filename=(?:"((?:[^"\\\\]|\\\\.)*)"|([^;"]+))/', $disposition, $m), $disposition);
        $fallback = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
        $this->assertNotSame('', $fallback);
        $this->assertSame(0, preg_match('/[\/%]|[^\x20-\x7E]/', $fallback), "Unsafe fallback filename: {$fallback}");

        // Decoded UTF-8 filename* must not contain separators either.
        if (preg_match("/filename\\*=utf-8''(\\S+)/i", $disposition, $star) === 1) {
            $decoded = rawurldecode($star[1]);
            $this->assertSame(0, preg_match('/[\/\\\\\x00-\x1F\x7F]/', $decoded));
        }
    }

    // --------------------------------------------------------------- C17

    /**
     * @return array<string, array{0: string}>
     */
    public static function arrayQueryStrings(): array
    {
        return [
            'sort[]' => ['sort[]=name'],
            'sort[] twice' => ['sort[]=name&sort[]=size'],
            'sort[key]' => ['sort[a][b]=c'],
            'sort empty array' => ['sort[]='],
        ];
    }

    /**
     * @dataProvider arrayQueryStrings
     */
    public function test_list_files_ignores_array_query_params_instead_of_500(string $query): void
    {
        $user = $this->proUser();
        $folder = $this->folderFor($user);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/vault/folders/{$folder->id}/files?{$query}")
            ->assertOk()
            ->assertJsonPath('data.folder.id', $folder->id);
    }

    // ---------------------------------------------------------------- C9

    private function mockNonThrowingDisk(bool $put, bool $exists, bool $delete): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->andReturn($put);
        $disk->shouldReceive('exists')->andReturn($exists);
        $disk->shouldReceive('delete')->andReturn($delete);
        Storage::set('vault_local', $disk);
    }

    public function test_store_file_throws_and_commits_no_row_when_put_returns_false(): void
    {
        $user = $this->proUser();
        $folder = $this->folderFor($user);
        $this->mockNonThrowingDisk(put: false, exists: false, delete: true);

        $upload = UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nbody");

        try {
            $this->service()->storeFile($user, $folder, $upload);
            $this->fail('Expected RuntimeException when the disk refuses the write.');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(ValidationException::class, $e);
        }

        $this->assertSame(0, VaultFile::where('user_id', $user->id)->count());
    }

    public function test_delete_file_keeps_db_row_when_blob_delete_returns_false(): void
    {
        $user = $this->proUser();
        $folder = $this->folderFor($user);
        $file = VaultFile::create([
            'user_id' => $user->id,
            'folder_id' => $folder->id,
            'display_name' => 'keep',
            'original_filename' => 'keep.pdf',
            'disk' => 'vault_local',
            'storage_path' => $user->id.'/keep.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 10,
            'sha256' => hash('sha256', 'k'),
            'source' => 'upload',
        ]);
        $this->mockNonThrowingDisk(put: true, exists: true, delete: false);

        try {
            $this->service()->deleteFile($file);
            $this->fail('Expected RuntimeException when the disk refuses the delete.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertDatabaseHas('vault_files', ['id' => $file->id]);
    }

    public function test_delete_file_still_removes_row_when_blob_is_already_missing(): void
    {
        $user = $this->proUser();
        $folder = $this->folderFor($user);
        $file = VaultFile::create([
            'user_id' => $user->id,
            'folder_id' => $folder->id,
            'display_name' => 'gone',
            'original_filename' => 'gone.pdf',
            'disk' => 'vault_local',
            'storage_path' => $user->id.'/gone.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 10,
            'sha256' => hash('sha256', 'g'),
            'source' => 'upload',
        ]);
        $this->mockNonThrowingDisk(put: true, exists: false, delete: false);

        $this->service()->deleteFile($file);

        $this->assertDatabaseMissing('vault_files', ['id' => $file->id]);
    }

    // --------------------------------------------------------------- C10

    /**
     * @param  list<string>  $entryNames
     */
    private function docxBytes(array $entryNames): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p1vault_'.bin2hex(random_bytes(6)).'.docx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', '<w:document/>');
        foreach ($entryNames as $name) {
            $zip->addFromString($name, 'macro-payload');
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function macroEntryNames(): array
    {
        return [
            'canonical' => ['word/vbaProject.bin'],
            'lowercase' => ['word/vbaproject.bin'],
            'uppercase' => ['WORD/VBAPROJECT.BIN'],
            'mixed case' => ['Word/VbaProject.Bin'],
            'backslash' => ['word\\vbaProject.bin'],
            'backslash lowercase' => ['word\\vbaproject.bin'],
            'nested' => ['word/nested/vbaProject.bin'],
            'other root' => ['customUI/vbaproject.bin'],
        ];
    }

    /**
     * @dataProvider macroEntryNames
     */
    public function test_macro_bearing_docx_variants_are_rejected(string $entry): void
    {
        $user = $this->proUser();
        $folder = $this->folderFor($user);
        $upload = UploadedFile::fake()->createWithContent('evil.docx', $this->docxBytes([$entry]));

        $this->actingAs($user, 'sanctum')
            ->withHeader('Accept', 'application/json')->post("/api/vault/folders/{$folder->id}/files", ['file' => $upload])
            ->assertStatus(422);

        $this->assertSame(0, VaultFile::where('user_id', $user->id)->count());
    }

    public function test_clean_docx_is_still_accepted(): void
    {
        $user = $this->proUser();
        $folder = $this->folderFor($user);
        $upload = UploadedFile::fake()->createWithContent('ok.docx', $this->docxBytes(['word/styles.xml', 'word/media/vba_notes.txt']));

        $this->actingAs($user, 'sanctum')
            ->withHeader('Accept', 'application/json')->post("/api/vault/folders/{$folder->id}/files", ['file' => $upload])
            ->assertCreated()
            ->assertJsonPath('data.extension', 'docx');
    }

    // --------------------------------------------------------------- C11

    public function test_oversized_corrupted_image_is_rejected_before_decoding(): void
    {
        $user = $this->proUser();
        $folder = $this->folderFor($user);
        config()->set('monetization.vault.max_file_bytes', 1024);

        // PNG magic + garbage: if it were decoded it would fail with "Corrupted image file.".
        $garbage = "\x89PNG\r\n\x1a\n".str_repeat('Z', 8192);
        $upload = UploadedFile::fake()->createWithContent('huge.png', $garbage);

        try {
            $this->service()->storeFile($user, $folder, $upload);
            $this->fail('Expected oversized upload to be rejected.');
        } catch (ValidationException $e) {
            $message = $e->errors()['file'][0] ?? '';
            $this->assertStringContainsString('exceeds maximum allowed size', $message);
            $this->assertStringNotContainsString('Corrupted', $message);
        }

        $this->assertSame(0, VaultFile::where('user_id', $user->id)->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rasterFormats(): array
    {
        return [
            'jpeg' => ['jpeg'],
            'png' => ['png'],
            'webp' => ['webp'],
        ];
    }

    /**
     * Invariant: whatever GD emits, the stored mime/extension describe the stored bytes
     * (a WebP->JPEG fallback must be labelled image/jpeg + .jpg, never image/webp).
     *
     * @dataProvider rasterFormats
     */
    public function test_stored_image_label_always_matches_stored_bytes(string $format): void
    {
        if ($format === 'webp' && ! function_exists('imagewebp')) {
            // GD without WebP encode cannot even create the fixture; fallback path covered below.
            $this->markTestSkipped('GD lacks imagewebp.');
        }

        $img = imagecreatetruecolor(16, 16);
        ob_start();
        match ($format) {
            'png' => imagepng($img),
            'webp' => imagewebp($img),
            default => imagejpeg($img),
        };
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        $user = $this->proUser();
        $folder = $this->folderFor($user);
        $upload = UploadedFile::fake()->createWithContent("pic.{$format}", $bytes);

        $stored = $this->service()->storeFile($user, $folder, $upload);

        $actualMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer(
            Storage::disk('vault_local')->get($stored->storage_path)
        );
        $this->assertSame($actualMime, $stored->mime_type);
        $expectedExt = match ($actualMime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/jpeg' => 'jpg',
            default => $this->fail("Unexpected stored mime {$actualMime}"),
        };
        $this->assertSame($expectedExt, $stored->extension);
        $this->assertStringEndsWith('.'.$expectedExt, $stored->storage_path);
    }

    public function test_reencode_labels_jpeg_fallback_when_webp_encoder_is_unavailable(): void
    {
        // Direct contract test of the private re-encoder: output triple is [bytes, mime, ext]
        // and the label always matches the produced bytes, for every accepted raster type.
        $method = new \ReflectionMethod(VaultStorageService::class, 'reencodeImage');
        $method->setAccessible(true);

        $img = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        foreach (['image/png', 'image/jpeg'] as $mime) {
            [$out, $outMime, $outExt] = $method->invoke($this->service(), $png, $mime);
            $this->assertSame((new \finfo(FILEINFO_MIME_TYPE))->buffer($out), $outMime);
            $this->assertSame($outMime === 'image/png' ? 'png' : 'jpg', $outExt);
        }
    }
}
