<?php

namespace App\Http\Requests\Cv;

use App\Services\I18n\ServerText;
use App\Services\Subscriptions\SubscriptionGate;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use ZipArchive;

class StoreCvImproverSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Rule 7: Fail closed (503) before validation when monetization config is unset/malformed.
        app(SubscriptionGate::class)->isEnforced();

        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('target_job_title') && is_string($this->input('target_job_title'))) {
            $trimmed = trim($this->input('target_job_title'));
            $merge['target_job_title'] = $trimmed !== '' ? $trimmed : null;
        }

        if ($this->has('resume_text')) {
            $raw = $this->input('resume_text');
            $merge['resume_text'] = is_string($raw) && trim($raw) !== '' ? $raw : null;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'analysis_id' => ['nullable', 'integer', 'min:1'],
            'target_job_title' => ['nullable', 'string', 'max:160'],
            'job_description' => ['nullable', 'string', 'max:4000'],
            'language' => ['nullable', 'in:ar,en'],
            'resume_text' => ['nullable', 'string', 'max:50000', 'required_without_all:resume_file,analysis_id'],
            'resume_file' => [
                'nullable',
                'file',
                'max:5120',
                'extensions:pdf,docx,txt',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    $ext = mb_strtolower((string) $value->getClientOriginalExtension());
                    $mime = mb_strtolower((string) $value->getMimeType());
                    $guessed = mb_strtolower((string) $value->guessExtension());

                    if ($ext === 'pdf') {
                        if ($guessed !== 'pdf' && $mime !== 'application/pdf') {
                            $fail(ServerText::t('serverCvFileTypeUnsupported'));
                        }

                        return;
                    }

                    if ($ext === 'txt') {
                        $isTextMime = str_starts_with($mime, 'text/')
                            || in_array($mime, ['application/x-empty', 'inode/x-empty'], true)
                            || $guessed === 'txt';

                        $realPath = $value->getRealPath();
                        $sample = is_string($realPath) && is_file($realPath)
                            ? (string) @file_get_contents($realPath, false, null, 0, 4096)
                            : '';

                        if (! $isTextMime || str_contains($sample, "\0")) {
                            $fail(ServerText::t('serverCvFileTypeUnsupported'));
                        }

                        return;
                    }

                    if ($ext === 'docx') {
                        $allowedMimes = [
                            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                            'application/zip',
                            'application/x-zip-compressed',
                            'application/octet-stream',
                        ];
                        if (! in_array($mime, $allowedMimes, true) && ! in_array($guessed, ['docx', 'zip'], true)) {
                            $fail(ServerText::t('serverCvFileTypeUnsupported'));

                            return;
                        }

                        $realPath = $value->getRealPath();
                        if ($realPath === false || ! class_exists(ZipArchive::class)) {
                            $fail(ServerText::t('serverCvPdfUnreadable'));

                            return;
                        }

                        $zip = new ZipArchive;
                        if ($zip->open($realPath) !== true) {
                            $fail(ServerText::t('serverCvPdfUnreadable'));

                            return;
                        }

                        $hasWordDoc = $zip->locateName('word/document.xml') !== false
                            && $zip->locateName('[Content_Types].xml') !== false;
                        $zip->close();

                        if (! $hasWordDoc) {
                            $fail(ServerText::t('serverCvFileTypeUnsupported'));
                        }
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'resume_text.required_without_all' => ServerText::t('serverAnalysisResumeRequired'),
        ];
    }
}
