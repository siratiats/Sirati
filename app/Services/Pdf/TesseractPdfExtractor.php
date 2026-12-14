<?php

namespace App\Services\Pdf;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Resource-bounded local OCR fallback (pdftoppm + tesseract ara+eng).
 *
 * Guards the 4-vCPU VPS against CPU saturation via:
 * - OMP_THREAD_LIMIT=1 (disables Tesseract OpenMP multithreading)
 * - Redis single-flight semaphore (max 1 concurrent OCR job VPS-wide, 95s TTL)
 * - Strict page cap (first 4 pages), per-page timeout, & overall deadline (75s)
 * - Guaranteed cleanup of all rendered PNGs in `finally` (PDPL compliance)
 */
class TesseractPdfExtractor
{
    private const MAX_PAGES = 4;

    private const DPI = 200;

    private const LOCK_KEY = 'sirati:ocr:tesseract_semaphore';

    private const LOCK_SECONDS = 95;

    private const LOCK_WAIT_SECONDS = 5;

    private const OVERALL_BUDGET_SECONDS = 75.0;

    public function extract(string $path): ?string
    {
        $realPath = realpath($path);
        if ($realPath === false || ! is_file($realPath) || ! is_readable($realPath)) {
            return null;
        }

        if (! (bool) config('services.pdf.tesseract_enabled', true)) {
            return null;
        }

        $pdftoppm = trim((string) config('services.pdf.pdftoppm_binary', 'pdftoppm'));
        $tesseract = trim((string) config('services.pdf.tesseract_binary', 'tesseract'));
        if ($pdftoppm === '' || $tesseract === '') {
            return null;
        }

        $lock = null;
        $lockAcquired = false;
        try {
            $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);
            $lock->block(self::LOCK_WAIT_SECONDS);
            $lockAcquired = true;
        } catch (LockTimeoutException) {
            Log::info('Tesseract OCR skipped: semaphore busy');

            return null;
        } catch (Throwable) {
            // Cache store does not support atomic locks (e.g. array driver in unit tests).
        }

        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sirati-ocr-'.bin2hex(random_bytes(8));
        $deadline = microtime(true) + self::OVERALL_BUDGET_SECONDS;

        try {
            if (! @mkdir($tmpDir, 0700, true) && ! is_dir($tmpDir)) {
                return null;
            }

            $prefix = $tmpDir.DIRECTORY_SEPARATOR.'page';
            $renderProcess = new Process([
                $pdftoppm,
                '-r', (string) self::DPI,
                '-f', '1',
                '-l', (string) self::MAX_PAGES,
                '-png',
                $realPath,
                $prefix,
            ]);
            $renderProcess->setTimeout(15);
            $renderProcess->run();

            if (! $renderProcess->isSuccessful()) {
                return null;
            }

            $images = glob($tmpDir.DIRECTORY_SEPARATOR.'page-*.png') ?: [];
            sort($images);
            if ($images === []) {
                return null;
            }

            $pagesText = [];
            foreach ($images as $imagePath) {
                $remaining = $deadline - microtime(true);
                if ($remaining < 2.0) {
                    break;
                }

                $ocrProcess = new Process(
                    [$tesseract, $imagePath, 'stdout', '-l', 'ara+eng', '--psm', '6'],
                    null,
                    ['OMP_THREAD_LIMIT' => '1'],
                );
                $ocrProcess->setTimeout(min(18.0, $remaining));

                try {
                    $ocrProcess->run();
                    if ($ocrProcess->isSuccessful()) {
                        $pageOut = trim($ocrProcess->getOutput());
                        if ($pageOut !== '') {
                            $pagesText[] = $pageOut;
                        }
                    }
                } catch (ProcessTimedOutException) {
                    Log::warning('Tesseract OCR page timed out; keeping earlier pages');
                    break;
                }
            }

            $combined = trim(implode("\n\n", $pagesText));

            return $combined !== '' ? $combined : null;
        } catch (Throwable $e) {
            Log::warning('Tesseract OCR extraction failed', ['error' => $e::class]);

            return null;
        } finally {
            $this->cleanupDir($tmpDir);
            if ($lockAcquired && $lock !== null) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // Ignore release failures.
                }
            }
        }
    }

    private function cleanupDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $files = glob($dir.DIRECTORY_SEPARATOR.'*') ?: [];
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }
}
