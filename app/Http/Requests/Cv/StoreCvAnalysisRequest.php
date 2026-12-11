<?php

namespace App\Http\Requests\Cv;

use App\Services\I18n\ServerText;
use App\Services\Subscriptions\SubscriptionGate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\File;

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

        if ($this->has('target_job_title')) {
            $merge['target_job_title'] = trim((string) $this->input('target_job_title'));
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
            'resume_file' => ['nullable', File::types(['pdf', 'txt'])->max(5 * 1024)],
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
