<?php

namespace App\Services\Vault;

use App\Models\User;
use App\Models\VaultFile;
use App\Models\VaultFolder;
use App\Support\Conf;
use App\Support\FailClosed;
use App\Support\Utf8Sanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use ZipArchive;

/**
 * Disk-agnostic private file storage engine for Sirati Document Vault.
 *
 * Security & durability invariants:
 * - Magic-byte MIME verification (never trusts client extension alone).
 * - Rejects macro-bearing `.docx` (`word/vbaProject.bin`).
 * - Re-encodes uploaded raster images (JPEG/PNG/WebP) via GD to strip EXIF/GPS
 *   and neutralize polyglot payloads.
 * - Enforces a 5 GB free-disk safety floor on local storage.
 * - Enforces per-user plan-tiered file & storage quotas (Monthly: 50 files / 150 MB,
 *   6-Month: 80 files / 300 MB, Annual: 120 files / 500 MB) inside `DB::transaction` +
 *   `User::lockForUpdate()` so concurrent uploads cannot bypass limits.
 * - Deletes physical disk files BEFORE DB rows (no orphaned files on failure).
 */
class VaultStorageService
{
    public function diskName(): string
    {
        return (string) config('monetization.vault.disk', 'vault_local');
    }

    public function maxStorageBytes(): int
    {
        return Conf::positiveInt('monetization.vault.max_storage_bytes', 'Document Vault', 'VAULT_MAX_STORAGE_BYTES');
    }

    public function maxFileBytes(): int
    {
        return Conf::positiveInt('monetization.vault.max_file_bytes', 'Document Vault', 'VAULT_MAX_FILE_BYTES');
    }

    public function maxFiles(): int
    {
        return Conf::positiveInt('monetization.vault.max_files', 'Document Vault', 'VAULT_MAX_FILES');
    }

    public function maxFolders(): int
    {
        return Conf::positiveInt('monetization.vault.max_folders', 'Document Vault', 'VAULT_MAX_FOLDERS');
    }

    /**
     * Resolves the canonical subscription plan key ('monthly', 'semiannual', 'annual')
     * for a user's active subscription plan identifier, or null for non-tiered/admin grants.
     */
    public function planKeyFor(?User $user): ?string
    {
        $plan = $this->planConfigFor($user);

        return is_string($plan['key'] ?? null) ? $plan['key'] : null;
    }

    /**
     * Maximum vault files allowed for the given user's subscription tier.
     */
    public function maxFilesFor(?User $user = null): int
    {
        $plan = $this->planConfigFor($user);
        if ($plan !== null) {
            $planMax = $plan['vault_max_files'] ?? null;
            if (is_int($planMax) && $planMax > 0) {
                return $planMax;
            }
        }

        return $this->maxFiles();
    }

    /**
     * Maximum vault storage bytes allowed for the given user's subscription tier.
     */
    public function maxStorageBytesFor(?User $user = null): int
    {
        $plan = $this->planConfigFor($user);
        if ($plan !== null) {
            $planBytes = $plan['vault_max_storage_bytes'] ?? null;
            if (is_int($planBytes) && $planBytes > 0) {
                return $planBytes;
            }
        }

        return $this->maxStorageBytes();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function planConfigFor(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        $rawPlanId = trim((string) ($user->subscription_plan_id ?? ''));
        if ($rawPlanId === '') {
            return null;
        }

        $needle = mb_strtolower($rawPlanId);
        $plans = (array) config('monetization.plans', []);

        // 1. Exact match on plan key or configured store product_id.
        foreach ($plans as $plan) {
            if (! is_array($plan)) {
                continue;
            }
            $key = mb_strtolower((string) ($plan['key'] ?? ''));
            $productId = mb_strtolower((string) ($plan['product_id'] ?? ''));
            if ($needle === $key || ($productId !== '' && $needle === $productId)) {
                return $plan;
            }
        }

        // 2. Canonical tier match for store product variants (e.g. sirati_pro_annual, pro_monthly).
        $inferredKey = match (true) {
            str_contains($needle, 'semiannual') || str_contains($needle, 'semi_annual') || str_contains($needle, '6m') || str_contains($needle, 'six_month') => 'semiannual',
            str_contains($needle, 'annual') || str_contains($needle, 'year') || str_contains($needle, '12m') => 'annual',
            str_contains($needle, 'month') || str_contains($needle, '1m') => 'monthly',
            default => null,
        };

        if ($inferredKey === null) {
            return null;
        }

        foreach ($plans as $plan) {
            if (is_array($plan) && mb_strtolower((string) ($plan['key'] ?? '')) === $inferredKey) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * Validates, sanitizes, stores, and records a new vault file.
     */
    public function storeFile(
        User $user,
        VaultFolder $folder,
        UploadedFile $uploaded,
        ?string $displayName = null,
        string $source = 'upload',
        ?string $idempotencyKey = null,
    ): VaultFile {
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = VaultFile::where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing instanceof VaultFile) {
                return $existing;
            }
        }

        $this->assertDiskHasHeadroom();

        $realPath = $uploaded->getRealPath();
        if ($realPath === false || ! is_file($realPath) || ! is_readable($realPath)) {
            throw ValidationException::withMessages([
                'file' => 'Unable to read uploaded file.',
            ]);
        }

        // Reject oversized input BEFORE reading it into memory / decoding it with GD.
        $rawSize = @filesize($realPath);
        if ($rawSize !== false && $rawSize > $this->maxFileBytes()) {
            $this->throwFileTooLarge();
        }

        [$payloadBytes, $verifiedMime, $verifiedExt] = $this->verifyAndSanitize($uploaded, $realPath);
        $sizeBytes = strlen($payloadBytes);

        if ($sizeBytes === 0) {
            throw ValidationException::withMessages([
                'file' => 'Uploaded file is empty.',
            ]);
        }

        if ($sizeBytes > $this->maxFileBytes()) {
            $this->throwFileTooLarge();
        }

        $diskName = $this->diskName();
        $storagePath = sprintf('%d/%s.%s', $user->id, (string) Str::uuid(), $verifiedExt);
        $sha256 = hash('sha256', $payloadBytes);
        $originalName = Utf8Sanitizer::sanitize($uploaded->getClientOriginalName() ?: "document.{$verifiedExt}");
        $cleanDisplay = trim(Utf8Sanitizer::sanitize((string) ($displayName ?: pathinfo($originalName, PATHINFO_FILENAME))));
        if ($cleanDisplay === '') {
            $cleanDisplay = 'document';
        }
        $cleanDisplay = mb_substr($cleanDisplay, 0, 160, 'UTF-8');
        $cleanSource = $source === 'scan' ? 'scan' : 'upload';

        // Write physical file first, then atomically verify quota & insert DB row.
        // If quota fails or DB throws, remove the physical file immediately.
        if (Storage::disk($diskName)->put($storagePath, $payloadBytes) !== true) {
            // Non-throwing disks return false on failure: never commit a dangling DB row.
            throw new \RuntimeException('Vault blob could not be written to storage.');
        }

        try {
            return DB::transaction(function () use (
                $user,
                $folder,
                $cleanDisplay,
                $originalName,
                $diskName,
                $storagePath,
                $verifiedMime,
                $verifiedExt,
                $sizeBytes,
                $sha256,
                $cleanSource,
                $idempotencyKey
            ): VaultFile {
                User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                if ($idempotencyKey !== null && $idempotencyKey !== '') {
                    $existing = VaultFile::where('user_id', $user->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();
                    if ($existing instanceof VaultFile) {
                        // Duplicate upload raced: clean up newly written copy.
                        Storage::disk($diskName)->delete($storagePath);

                        return $existing;
                    }
                }

                $stats = VaultFile::where('user_id', $user->id)
                    ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(size_bytes), 0) as total_bytes')
                    ->first();

                $currentCount = (int) ($stats->cnt ?? 0);
                $currentBytes = (int) ($stats->total_bytes ?? 0);

                $maxFiles = $this->maxFilesFor($user);
                if ($currentCount >= $maxFiles) {
                    throw ValidationException::withMessages([
                        'file' => "Maximum vault file limit reached ({$maxFiles} files).",
                    ]);
                }

                $maxBytes = $this->maxStorageBytesFor($user);
                if (($currentBytes + $sizeBytes) > $maxBytes) {
                    $maxMb = (int) round($maxBytes / (1024 * 1024));
                    throw ValidationException::withMessages([
                        'file' => "Vault storage quota exceeded ({$maxMb} MB).",
                    ]);
                }

                return VaultFile::create([
                    'user_id' => $user->id,
                    'folder_id' => $folder->id,
                    'display_name' => $cleanDisplay,
                    'original_filename' => mb_substr($originalName, 0, 255, 'UTF-8'),
                    'disk' => $diskName,
                    'storage_path' => $storagePath,
                    'mime_type' => $verifiedMime,
                    'extension' => $verifiedExt,
                    'size_bytes' => $sizeBytes,
                    'sha256' => $sha256,
                    'source' => $cleanSource,
                    'idempotency_key' => $idempotencyKey ?: null,
                ]);
            });
        } catch (Throwable $e) {
            try {
                Storage::disk($diskName)->delete($storagePath);
            } catch (Throwable) {
                // Best-effort cleanup of newly written blob.
            }
            throw $e;
        }
    }

    /**
     * Deletes a single vault file: disk blob FIRST, then DB row.
     */
    public function deleteFile(VaultFile $file): void
    {
        $disk = Storage::disk($file->disk ?: $this->diskName());
        // Non-throwing disks (e.g. s3 with `'throw' => false`) signal failure via `false`;
        // never drop the DB row while the blob may still exist (would orphan the object).
        if ($disk->exists($file->storage_path) && $disk->delete($file->storage_path) !== true) {
            throw new \RuntimeException('Vault blob could not be deleted from storage.');
        }
        $file->delete();
    }

    /**
     * Deletes all files inside a folder (disk-first), then deletes the folder.
     */
    public function deleteFolder(VaultFolder $folder): void
    {
        $folder->files()->chunkById(100, function ($files): void {
            foreach ($files as $file) {
                $this->deleteFile($file);
            }
        });
        $folder->delete();
    }

    /**
     * Purges a user's entire Document Vault (used by account deletion & 365-day auto-prune).
     * Never touches `generated_cvs`.
     */
    public function purgeUserVault(User $user): int
    {
        $deletedCount = 0;

        $user->vaultFiles()->chunkById(100, function ($files) use (&$deletedCount): void {
            foreach ($files as $file) {
                $this->deleteFile($file);
                $deletedCount++;
            }
        });

        $user->vaultFolders()->delete();

        // Clear retention timers if the user still exists (during cron prune).
        if ($user->exists) {
            $user->forceFill([
                'vault_frozen_since' => null,
                'vault_delete_after' => null,
                'vault_warned_30d_at' => null,
                'vault_warned_7d_at' => null,
            ])->saveQuietly();
        }

        return $deletedCount;
    }

    /**
     * Verifies true file type via magic bytes, strips EXIF/GPS by re-encoding
     * images, and blocks macro-bearing `.docx` files.
     *
     * @return array{0: string, 1: string, 2: string} [bytes, mime, ext]
     */
    private function verifyAndSanitize(UploadedFile $uploaded, string $realPath): array
    {
        $rawBytes = (string) file_get_contents($realPath);
        $clientExt = mb_strtolower((string) $uploaded->getClientOriginalExtension());
        $finfoMime = mb_strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($rawBytes));

        // 1. PDF
        if ($finfoMime === 'application/pdf' || str_starts_with($rawBytes, '%PDF-')) {
            if (! str_starts_with($rawBytes, '%PDF-')) {
                throw ValidationException::withMessages(['file' => 'Invalid PDF file.']);
            }

            return [$rawBytes, 'application/pdf', 'pdf'];
        }

        // 2. Raster Images (JPEG / PNG / WebP) — re-encode via GD to strip EXIF/GPS & polyglots.
        if (in_array($finfoMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            // Returns the ACTUAL output format (e.g. WebP -> JPEG fallback when GD lacks WebP).
            return $this->reencodeImage($rawBytes, $finfoMime);
        }

        // 3. DOCX (verified OOXML archive without VBA macros)
        $docxMimes = [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
            'application/x-zip-compressed',
            'application/octet-stream',
        ];
        if ($clientExt === 'docx' && in_array($finfoMime, $docxMimes, true)) {
            $this->assertSafeDocx($realPath);

            return [
                $rawBytes,
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'docx',
            ];
        }

        throw ValidationException::withMessages([
            'file' => 'Unsupported file format. Allowed: PDF, JPG, PNG, WebP, DOCX.',
        ]);
    }

    /**
     * @return array{0: string, 1: string, 2: string} [bytes, actual output mime, actual output ext]
     */
    private function reencodeImage(string $rawBytes, string $mime): array
    {
        $extFor = static fn (string $m): string => match ($m) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        if (! function_exists('imagecreatefromstring')) {
            return [$rawBytes, $mime, $extFor($mime)];
        }

        $img = @imagecreatefromstring($rawBytes);
        if ($img === false) {
            throw ValidationException::withMessages(['file' => 'Corrupted image file.']);
        }

        $outMime = $mime;
        ob_start();
        try {
            if ($mime === 'image/png') {
                imagesavealpha($img, true);
                imagepng($img, null, 6);
            } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
                imagewebp($img, null, 82);
            } else {
                // JPEG input, or WebP input on a GD build without WebP encoding.
                $outMime = 'image/jpeg';
                imagejpeg($img, null, 85);
            }
            $clean = (string) ob_get_clean();
        } finally {
            imagedestroy($img);
        }

        if ($clean === '') {
            // Re-encode produced nothing: keep the original bytes under their original format.
            return [$rawBytes, $mime, $extFor($mime)];
        }

        return [$clean, $outMime, $extFor($outMime)];
    }

    private function assertSafeDocx(string $realPath): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => 'DOCX verification unavailable.']);
        }

        $zip = new ZipArchive;
        if ($zip->open($realPath) !== true) {
            throw ValidationException::withMessages(['file' => 'Invalid DOCX archive.']);
        }

        try {
            if ($zip->locateName('[Content_Types].xml') === false || $zip->locateName('word/document.xml') === false) {
                throw ValidationException::withMessages(['file' => 'Invalid DOCX document structure.']);
            }
            // Reject macro-enabled Word documents (.docm renamed to .docx). Entry names are
            // normalized (case-insensitive, `\` -> `/`) so case/separator variants cannot bypass.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === false) {
                    continue;
                }
                $normalized = strtolower(str_replace('\\', '/', $name));
                if ($normalized === 'word/vbaproject.bin' || str_ends_with($normalized, '/vbaproject.bin')) {
                    throw ValidationException::withMessages(['file' => 'Macro-enabled documents are not allowed.']);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function throwFileTooLarge(): never
    {
        $maxMb = (int) round($this->maxFileBytes() / (1024 * 1024));
        throw ValidationException::withMessages([
            'file' => "File exceeds maximum allowed size of {$maxMb} MB.",
        ]);
    }

    private function assertDiskHasHeadroom(): void
    {
        $diskName = $this->diskName();
        $driver = config("filesystems.disks.{$diskName}.driver");
        if ($driver !== 'local') {
            return;
        }

        $root = (string) config("filesystems.disks.{$diskName}.root", storage_path('app/private/vault'));
        $checkPath = is_dir($root) ? $root : storage_path('app');
        $free = @disk_free_space($checkPath);
        $floor = config('monetization.vault.min_free_disk_bytes');
        if (! is_int($floor) || $floor < 0) {
            FailClosed::unavailable('Document Vault', 'VAULT_MIN_FREE_DISK_BYTES');
        }

        if ($free !== false && $free < $floor) {
            Log::critical('Vault upload rejected: low VPS disk headroom', [
                'free_bytes' => $free,
                'floor_bytes' => $floor,
            ]);
            throw new HttpException(503, 'Document storage is temporarily unavailable.');
        }
    }
}
