<?php

namespace App\Services\Pdf;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class PdftotextExtractor
{
    private bool $lastBinaryAvailable = false;

    public function wasBinaryAvailable(): bool
    {
        return $this->lastBinaryAvailable;
    }

    /**
     * Fast (~10ms) preflight via `pdfinfo` to detect password-locked PDFs,
     * page count, and corrupt files before running heavier extractors or paid OCR.
     *
     * Note: PDFs with owner edit-restrictions only (`Encrypted: yes (copy:yes ...)`)
     * exit `0` from `pdfinfo` and are still readable by `pdftotext` — only exit code
     * `3` / `incorrect password` indicates a user-password-locked PDF.
     *
     * @return array{ok: bool, encrypted: bool, pages: int|null, binary_available: bool}
     */
    public function preflight(string $path): array
    {
        $realPath = realpath($path);
        if ($realPath === false || ! is_file($realPath) || ! is_readable($realPath)) {
            return ['ok' => false, 'encrypted' => false, 'pages' => null, 'binary_available' => false];
        }

        $binary = $this->resolveBinary((string) config('services.pdf.pdfinfo_binary', 'pdfinfo'));
        if ($binary === null) {
            return ['ok' => true, 'encrypted' => false, 'pages' => null, 'binary_available' => false];
        }

        $process = new Process([$binary, $realPath]);
        $process->setTimeout(5);

        try {
            $process->run();
            $exit = $process->getExitCode();

            if ($exit === 127 || $exit === 126) {
                return ['ok' => true, 'encrypted' => false, 'pages' => null, 'binary_available' => false];
            }

            $stderr = strtolower($process->getErrorOutput());
            if ($exit === 3 || str_contains($stderr, 'incorrect password')) {
                return ['ok' => false, 'encrypted' => true, 'pages' => null, 'binary_available' => true];
            }

            if (! $process->isSuccessful()) {
                return ['ok' => false, 'encrypted' => false, 'pages' => null, 'binary_available' => true];
            }

            $output = $process->getOutput();
            $pages = null;
            if (preg_match('/^Pages:\s+(\d+)/mi', $output, $m) === 1) {
                $pages = (int) $m[1];
            }

            return [
                'ok' => true,
                'encrypted' => false,
                'pages' => $pages,
                'binary_available' => true,
            ];
        } catch (Throwable) {
            return ['ok' => true, 'encrypted' => false, 'pages' => null, 'binary_available' => false];
        }
    }

    public function extract(string $path): ?string
    {
        $this->lastBinaryAvailable = false;
        $realPath = realpath($path);
        if ($realPath === false || ! is_file($realPath) || ! is_readable($realPath)) {
            return null;
        }

        $binary = $this->resolveBinary((string) config('services.pdf.pdftotext_binary', 'pdftotext'));
        if ($binary === null) {
            return null;
        }

        $timeout = (float) max(1, (int) config('services.pdf.pdftotext_timeout', 10));
        $process = new Process([$binary, '-nopgbrk', '-enc', 'UTF-8', $realPath, '-']);
        $process->setTimeout($timeout);

        try {
            $process->mustRun();
            $this->lastBinaryAvailable = true;

            $output = trim($process->getOutput());

            return $output !== '' ? $output : null;
        } catch (Throwable $e) {
            $exit = $process->getExitCode();
            $stderr = strtolower($process->getErrorOutput());
            if ($exit !== null && $exit !== 127 && $exit !== 126 && ! str_contains($stderr, 'not recognized')) {
                $this->lastBinaryAvailable = true;
            }
            Log::warning('pdftotext extraction failed', [
                'exit_code' => $exit,
                'error' => $e::class,
            ]);

            return null;
        }
    }

    private function resolveBinary(string $configured): ?string
    {
        $binary = trim($configured);
        if ($binary === '') {
            return null;
        }

        if (is_file($binary)) {
            return $binary;
        }

        return (new ExecutableFinder)->find($binary);
    }
}
