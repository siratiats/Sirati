<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Models\VaultFile;
use App\Models\VaultFolder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class DocumentVaultTest extends TestCase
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

    private function verifiedUser(bool $premium = false): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_premium' => $premium,
            'premium_until' => $premium ? now()->addMonth() : null,
        ]);

        return $user;
    }

    public function test_free_user_sees_system_my_cvs_folder_and_is_blocked_from_vault_writes_with_402(): void
    {
        $user = $this->verifiedUser(premium: false);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/vault/overview')
            ->assertOk()
            ->assertJsonPath('data.access_state', 'free')
            ->assertJsonPath('data.can_use_vault', false)
            ->assertJsonPath('data.system_folder.is_system', true)
            ->assertJsonPath('data.system_folder.system_key', 'my_cvs');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/vault/folders', ['name' => 'الشهادات', 'icon' => 'certificate', 'color' => 'green'])
            ->assertStatus(402)
            ->assertJsonPath('feature', 'vault');
    }

    public function test_pro_user_can_create_folder_upload_pdf_and_docx_dedup_and_download_privately(): void
    {
        $user = $this->verifiedUser(premium: true);

        $folderRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/vault/folders', [
                'name' => 'الشهادات',
                'icon' => 'certificate',
                'color' => 'green',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'الشهادات')
            ->assertJsonPath('data.icon', 'certificate')
            ->assertJsonPath('data.color', 'green');

        $folderId = (int) $folderRes->json('data.id');

        $pdf = UploadedFile::fake()->createWithContent('cert.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $idemp = 'vault-upload-idemp-1';

        $uploadRes = $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $idemp)
            ->post("/api/vault/folders/{$folderId}/files", [
                'file' => $pdf,
                'display_name' => 'شهادة القيادة',
                'source' => 'scan',
            ])
            ->assertCreated()
            ->assertJsonPath('data.display_name', 'شهادة القيادة')
            ->assertJsonPath('data.extension', 'pdf')
            ->assertJsonPath('data.source', 'scan');

        $fileId = (int) $uploadRes->json('data.id');

        // Idempotent retry returns the same file without duplicating bytes.
        $pdf2 = UploadedFile::fake()->createWithContent('cert.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $retryRes = $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $idemp)
            ->post("/api/vault/folders/{$folderId}/files", [
                'file' => $pdf2,
                'display_name' => 'شهادة القيادة',
            ])
            ->assertCreated();
        $this->assertSame($fileId, (int) $retryRes->json('data.id'));
        $this->assertSame(1, VaultFile::where('user_id', $user->id)->count());

        // Download streams privately with nosniff + no-store.
        $dl = $this->actingAs($user, 'sanctum')
            ->get("/api/vault/files/{$fileId}/download")
            ->assertOk();
        $this->assertSame('nosniff', $dl->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $dl->headers->get('Cache-Control'));

        // Macro-bearing DOCX (`word/vbaProject.bin`) is rejected with 422.
        $macroPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'macro_'.bin2hex(random_bytes(4)).'.docx';
        $zip = new ZipArchive;
        $zip->open($macroPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', '<w:document/>');
        $zip->addFromString('word/vbaProject.bin', 'macro-payload');
        $zip->close();
        try {
            $macroFile = new UploadedFile($macroPath, 'evil.docx', 'application/zip', null, true);
            $this->actingAs($user, 'sanctum')
                ->withHeader('Idempotency-Key', 'vault-upload-macro-1')
                ->postJson("/api/vault/folders/{$folderId}/files", ['file' => $macroFile])
                ->assertStatus(422);
        } finally {
            @unlink($macroPath);
        }
    }

    public function test_pro_quota_is_strictly_enforced(): void
    {
        config()->set('monetization.vault.max_storage_bytes', 64);
        $user = $this->verifiedUser(premium: true);
        $folder = VaultFolder::create([
            'user_id' => $user->id,
            'name' => 'الدورات',
            'icon' => 'graduation',
            'color' => 'blue',
        ]);

        $pdf = UploadedFile::fake()->createWithContent('big.pdf', "%PDF-1.4\n".str_repeat('A', 200));
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/vault/folders/{$folder->id}/files", ['file' => $pdf])
            ->assertStatus(422);
        $this->assertSame(0, VaultFile::where('user_id', $user->id)->count());
    }

    public function test_expired_pro_freezes_after_grace_blocks_download_allows_manual_delete_and_auto_prunes_after_365_days_without_touching_cvs(): void
    {
        $user = $this->verifiedUser(premium: true);
        $folder = VaultFolder::create([
            'user_id' => $user->id,
            'name' => 'عقود العمل',
            'icon' => 'briefcase',
            'color' => 'purple',
        ]);

        $pdf1 = UploadedFile::fake()->createWithContent('contract1.pdf', "%PDF-1.4\ncontract-1");
        $pdf2 = UploadedFile::fake()->createWithContent('contract2.pdf', "%PDF-1.4\ncontract-2");
        $f1 = (int) $this->actingAs($user, 'sanctum')->post("/api/vault/folders/{$folder->id}/files", ['file' => $pdf1])->json('data.id');
        $f2 = (int) $this->actingAs($user, 'sanctum')->post("/api/vault/folders/{$folder->id}/files", ['file' => $pdf2])->json('data.id');

        // User also has a generated CV (must NEVER be deleted by vault retention!).
        $cv = GeneratedCv::create([
            'user_id' => $user->id,
            'full_name' => 'أبوبكر',
            'target_job_title' => 'مهندس برمجيات',
            'skills_input' => 'PHP, Laravel, Flutter',
            'experience_input' => '5 years',
            'education_input' => 'BSc CS',
            'language' => 'ar',
            'template' => 'ats-classic-professional',
            'generated_markdown' => '# أبوبكر',
            'form_payload' => ['full_name' => 'أبوبكر'],
            'resume_text' => 'سيرة ذاتية',
        ]);

        // Expire subscription 4 days ago (past 3-day billing retry grace).
        $expiredAt = Carbon::now('UTC')->subDays(4);
        $user->forceFill(['is_premium' => false, 'premium_until' => $expiredAt])->save();

        // Run daily prune command -> freezes vault for 365 days.
        $this->artisan('vault:prune-expired')->assertExitCode(0);
        $user->refresh();
        $this->assertNotNull($user->vault_frozen_since);
        $this->assertNotNull($user->vault_delete_after);

        // Overview shows frozen state; download is blocked with 402; manual delete is allowed (Apple 5.1.1 / PDPL).
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/vault/overview')
            ->assertOk()
            ->assertJsonPath('data.access_state', 'frozen');

        $this->actingAs($user, 'sanctum')
            ->get("/api/vault/files/{$f1}/download")
            ->assertStatus(402);

        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/vault/files/{$f2}")
            ->assertOk();
        $this->assertDatabaseMissing('vault_files', ['id' => $f2]);

        // Fast-forward past 365-day deadline -> auto-delete purges remaining vault files & folders, keeps GeneratedCv!
        $file1Path = VaultFile::findOrFail($f1)->storage_path;
        Storage::disk('vault_local')->assertExists($file1Path);

        $this->travel(366)->days();
        $this->artisan('vault:prune-expired')->assertExitCode(0);

        Storage::disk('vault_local')->assertMissing($file1Path);
        $this->assertSame(0, VaultFile::where('user_id', $user->id)->count());
        $this->assertSame(0, VaultFolder::where('user_id', $user->id)->count());
        $this->assertDatabaseHas('generated_cvs', ['id' => $cv->id]);
    }

    public function test_vault_limits_scale_by_subscription_plan_tier_and_enforce_file_cap(): void
    {
        $tiers = [
            ['plan_id' => 'monthly', 'expected_key' => 'monthly', 'max_files' => 50, 'quota_mb' => 150],
            ['plan_id' => 'com.sirati.pro.monthly', 'expected_key' => 'monthly', 'max_files' => 50, 'quota_mb' => 150],
            ['plan_id' => 'semiannual', 'expected_key' => 'semiannual', 'max_files' => 80, 'quota_mb' => 300],
            ['plan_id' => 'com.sirati.pro.semiannual', 'expected_key' => 'semiannual', 'max_files' => 80, 'quota_mb' => 300],
            ['plan_id' => 'annual', 'expected_key' => 'annual', 'max_files' => 120, 'quota_mb' => 500],
            ['plan_id' => 'com.sirati.pro.annual', 'expected_key' => 'annual', 'max_files' => 120, 'quota_mb' => 500],
        ];

        foreach ($tiers as $tier) {
            $user = User::factory()->create([
                'email_verified_at' => now(),
                'is_premium' => true,
                'premium_until' => now()->addMonth(),
                'subscription_plan_id' => $tier['plan_id'],
            ]);

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/vault/overview')
                ->assertOk()
                ->assertJsonPath('data.plan_key', $tier['expected_key'])
                ->assertJsonPath('data.max_files', $tier['max_files'])
                ->assertJsonPath('data.remaining_files', $tier['max_files'])
                ->assertJsonPath('data.quota_bytes', $tier['quota_mb'] * 1024 * 1024);
        }

        // Monthly user hits hard cap at 50 files, then upgrading to semiannual unlocks file #51.
        $monthlyUser = User::factory()->create([
            'email_verified_at' => now(),
            'is_premium' => true,
            'premium_until' => now()->addMonth(),
            'subscription_plan_id' => 'com.sirati.pro.monthly',
        ]);
        $folder = VaultFolder::create([
            'user_id' => $monthlyUser->id,
            'name' => 'الشهادات',
            'icon' => 'certificate',
            'color' => 'green',
        ]);

        // Seed 49 vault files cleanly, then verify #50 succeeds at the exact boundary and #51 is blocked.
        for ($i = 1; $i <= 49; $i++) {
            VaultFile::create([
                'user_id' => $monthlyUser->id,
                'folder_id' => $folder->id,
                'display_name' => "doc{$i}",
                'original_filename' => "doc{$i}.pdf",
                'disk' => 'vault_local',
                'storage_path' => "{$monthlyUser->id}/seed-{$i}.pdf",
                'mime_type' => 'application/pdf',
                'extension' => 'pdf',
                'size_bytes' => 128,
                'sha256' => hash('sha256', "seed-{$i}"),
                'source' => 'upload',
            ]);
        }

        $fiftieth = UploadedFile::fake()->createWithContent('doc50.pdf', "%PDF-1.4\nfile-50");
        $this->actingAs($monthlyUser, 'sanctum')
            ->postJson("/api/vault/folders/{$folder->id}/files", ['file' => $fiftieth])
            ->assertCreated();

        $this->actingAs($monthlyUser, 'sanctum')
            ->getJson('/api/vault/overview')
            ->assertOk()
            ->assertJsonPath('data.files_count', 50)
            ->assertJsonPath('data.max_files', 50)
            ->assertJsonPath('data.remaining_files', 0);

        $fiftyFirst = UploadedFile::fake()->createWithContent('doc51.pdf', "%PDF-1.4\nfile-51");
        $this->actingAs($monthlyUser, 'sanctum')
            ->postJson("/api/vault/folders/{$folder->id}/files", ['file' => $fiftyFirst])
            ->assertStatus(422);

        // Upgrade to 6-month plan -> limit raises from 50 to 80, 51st file succeeds.
        $monthlyUser->forceFill(['subscription_plan_id' => 'com.sirati.pro.semiannual'])->save();
        $this->actingAs($monthlyUser, 'sanctum')
            ->postJson("/api/vault/folders/{$folder->id}/files", ['file' => $fiftyFirst])
            ->assertCreated();

        $this->actingAs($monthlyUser, 'sanctum')
            ->getJson('/api/vault/overview')
            ->assertOk()
            ->assertJsonPath('data.plan_key', 'semiannual')
            ->assertJsonPath('data.files_count', 51)
            ->assertJsonPath('data.max_files', 80)
            ->assertJsonPath('data.remaining_files', 29);
    }

    public function test_generated_cvs_and_cv_analyses_never_affect_vault_quota_counters(): void
    {
        $plans = [
            ['plan_id' => 'com.sirati.pro.monthly', 'max_files' => 50],
            ['plan_id' => 'com.sirati.pro.semiannual', 'max_files' => 80],
            ['plan_id' => 'com.sirati.pro.annual', 'max_files' => 120],
        ];

        foreach ($plans as $plan) {
            $user = User::factory()->create([
                'email_verified_at' => now(),
                'is_premium' => true,
                'premium_until' => now()->addMonth(),
                'subscription_plan_id' => $plan['plan_id'],
            ]);

            $folder = VaultFolder::create([
                'user_id' => $user->id,
                'name' => 'الشهادات',
                'icon' => 'certificate',
                'color' => 'green',
            ]);

            // Create multiple GeneratedCv and CvAnalysis records BEFORE any vault uploads.
            for ($i = 1; $i <= 3; $i++) {
                GeneratedCv::create([
                    'user_id' => $user->id,
                    'full_name' => "User {$i}",
                    'target_job_title' => $i % 2 === 0 ? 'مهندس برمجيات' : 'Senior Backend Engineer',
                    'skills_input' => 'PHP, Laravel, Flutter',
                    'experience_input' => str_repeat("Built APIs {$i}. ", 20),
                    'education_input' => 'BSc Computer Science',
                    'language' => $i % 2 === 0 ? 'ar' : 'en',
                    'template' => 'ats-classic-professional',
                    'generated_markdown' => str_repeat("# CV {$i}\n", 50),
                    'form_payload' => ['full_name' => "User {$i}"],
                    'resume_text' => str_repeat("Resume body {$i} ", 40),
                ]);

                CvAnalysis::create([
                    'user_id' => $user->id,
                    'target_job_title' => "Role {$i}",
                    'original_filename' => "resume-{$i}.pdf",
                    'input_method' => $i % 2 === 0 ? 'file' : 'text',
                    'resume_text' => str_repeat("Analyzed resume text {$i} ", 60),
                    'score_total' => 75 + $i,
                    'grade' => 'B',
                    'job_match' => 70,
                    'criteria' => ['format' => ['score' => 10, 'max' => 15]],
                    'strengths' => ['Clear structure'],
                    'weaknesses' => ['Add metrics'],
                    'keywords_found' => ['laravel'],
                    'keywords_missing' => ['redis'],
                    'quick_wins' => ['Quantify outcomes'],
                    'ai_status' => AiStatus::Completed,
                    'ai_feedback' => ['summary' => "Feedback {$i}"],
                ]);
            }

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/vault/overview')
                ->assertOk()
                ->assertJsonPath('data.files_count', 0)
                ->assertJsonPath('data.remaining_files', $plan['max_files'])
                ->assertJsonPath('data.used_bytes', 0)
                ->assertJsonPath('data.system_folder.files_count', 3);

            // Upload one real vault file and record exact counters.
            $pdfPayload = "%PDF-1.4\nvault-doc-for-{$plan['plan_id']}\n%%EOF";
            $upload = $this->actingAs($user, 'sanctum')
                ->postJson("/api/vault/folders/{$folder->id}/files", [
                    'file' => UploadedFile::fake()->createWithContent('certificate.pdf', $pdfPayload),
                ])
                ->assertCreated();

            $expectedBytes = (int) $upload->json('data.size_bytes');
            $this->assertGreaterThan(0, $expectedBytes);

            // Add more GeneratedCv and CvAnalysis records AFTER vault upload.
            for ($j = 4; $j <= 6; $j++) {
                GeneratedCv::create([
                    'user_id' => $user->id,
                    'full_name' => "User {$j}",
                    'target_job_title' => 'Product Manager',
                    'skills_input' => 'Strategy, Analytics',
                    'experience_input' => 'Led cross-functional launches',
                    'education_input' => 'MBA',
                    'language' => 'en',
                    'template' => 'ats-classic-professional',
                    'generated_markdown' => str_repeat("# CV {$j}\n", 40),
                    'form_payload' => ['full_name' => "User {$j}"],
                    'resume_text' => str_repeat("Post-upload CV {$j} ", 40),
                ]);

                CvAnalysis::create([
                    'user_id' => $user->id,
                    'target_job_title' => "Post Role {$j}",
                    'input_method' => 'text',
                    'resume_text' => str_repeat("Post-upload analysis {$j} ", 60),
                    'score_total' => 80,
                    'grade' => 'B',
                    'job_match' => 78,
                    'criteria' => [],
                    'strengths' => [],
                    'weaknesses' => [],
                    'keywords_found' => [],
                    'keywords_missing' => [],
                    'quick_wins' => [],
                    'ai_status' => AiStatus::Completed,
                ]);
            }

            // Vault counters remain strictly governed by VaultFile records alone.
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/vault/overview')
                ->assertOk()
                ->assertJsonPath('data.files_count', 1)
                ->assertJsonPath('data.remaining_files', $plan['max_files'] - 1)
                ->assertJsonPath('data.used_bytes', $expectedBytes)
                ->assertJsonPath('data.system_folder.files_count', 6);
        }
    }
}
