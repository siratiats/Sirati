<?php

namespace App\Services\Pdf;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

class PdftotextExtractor
{
    public function extract(string $path): ?string
    {
        $realPath = realpath($path);
        if ($realPath === false || ! is_file($realPath) || ! is_readable($realPath)) {
            return null;
        }

        $binary = trim((string) config('services.pdf.pdftotext_binary', 'pdftotext'));
        if ($binary === '') {
            return null;
        }

        $timeout = (float) max(1, (int) config('services.pdf.pdftotext_timeout', 10));
        $process = new Process([$binary, '-enc', 'UTF-8', $realPath, '-']);
        $process->setTimeout($timeout);

        try {
            $process->mustRun();

            $output = trim($process->getOutput());

            return $output !== '' ? $output : null;
        } catch (Throwable $e) {
            Log::warning('pdftotext extraction failed', [
                'exit_code' => $process->getExitCode(),
                'error' => $e::class,
            ]);

            return null;
        }
    }
}
