<?php

namespace App\Http\Requests\Cv;

use App\Services\I18n\ServerText;
use App\Services\Subscriptions\SubscriptionGate;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use ZipArchive;

class StoreCvAnalysisRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->is('api/*')) {
            // Fail closed (503) before validation when monetization config is unset/malformed.
            app(SubscriptionGate::class)->isEnforced();
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('target_job_title') && is_string($this->input('target_job_title'))) {
            $merge['target_job_title'] = trim($this->input('target_job_title'));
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
            'target_job_title' => ['required', 'string', 'max:160'],
            'job_description' => ['nullable', 'string', 'max:4000'],
            'resume_text' => ['nullable', 'string', 'max:50000', 'required_without:resume_file'],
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
                        if (! in_array($guessed, ['txt', ''], true) && ! str_starts_with($mime, 'text/')) {
                            $fail(ServerText::t('serverCvFileTypeUnsupported'));
                        }

                        return;
                    }

                    if ($ext === 'docx') {
                        // Valid DOCX files from Google Docs, LibreOffice, Apple Pages, or Flutter Web
                        // are often sniffed as `application/zip` or `application/octet-stream`.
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
            'resume_text.required_without' => ServerText::t('serverAnalysisResumeRequired'),
        ];
    }
}
