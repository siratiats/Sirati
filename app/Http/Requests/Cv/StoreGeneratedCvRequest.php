<?php

namespace App\Http\Requests\Cv;

use App\Models\GeneratedCv;
use App\Services\Cv\TypstCvPdfRenderer;
use App\Services\Subscriptions\SubscriptionGate;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreGeneratedCvRequest extends FormRequest
{
    public function authorize(): bool
    {
        $generatedCv = $this->route('generatedCv');
        if ($generatedCv instanceof GeneratedCv) {
            abort_unless($this->user() !== null && $generatedCv->user_id === $this->user()->id, 404);
        } elseif ($this->is('api/*')) {
            // Fail closed (503) before validation when monetization config is unset/malformed.
            app(SubscriptionGate::class)->isEnforced();
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('email') && is_string($this->input('email'))) {
            $merge['email'] = strtolower(trim(str_replace("\0", '', $this->input('email'))));
        }
        if ($this->has('full_name') && is_string($this->input('full_name'))) {
            $merge['full_name'] = trim(str_replace("\0", '', $this->input('full_name')));
        }
        if ($this->has('linkedin')) {
            $raw = $this->input('linkedin');
            if (is_string($raw)) {
                $trimmed = trim(str_replace("\0", '', $raw));
                if ($trimmed === '') {
                    $merge['linkedin'] = null;
                } elseif (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $trimmed) !== 1) {
                    $normalized = TypstCvPdfRenderer::normalizeHttpUrl($trimmed);
                    $merge['linkedin'] = $normalized ?? $trimmed;
                } else {
                    $merge['linkedin'] = $trimmed;
                }
            }
            // Leave non-string values (e.g., arrays) untouched so Laravel's `string` rule returns 422.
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
        $projectsRaw = $this->input('projects_input', '');
        $hasProjects = is_string($projectsRaw) && mb_strlen(trim($projectsRaw)) >= 40;
        $relaxExperience = $this->boolean('is_fresh_graduate') || $hasProjects;

        return [
            'full_name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:40'],
            'linkedin' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || $value === '') {
                        return;
                    }

                    if (
                        preg_match('/^https?:\/\//i', $value) !== 1
                        || TypstCvPdfRenderer::normalizeHttpUrl($value) === null
                    ) {
                        $fail('The :attribute must be a valid http or https URL.');
                    }
                },
            ],
            'location' => ['nullable', 'string', 'max:160'],
            'target_job_title' => ['required', 'string', 'max:160'],
            'job_description_input' => ['nullable', 'string', 'max:4000'],
            'language' => ['required', 'in:ar,en'],
            'summary_input' => ['nullable', 'string', 'max:2000'],
            'skills_input' => ['required', 'string', 'max:3000'],
            'is_fresh_graduate' => ['nullable', 'boolean'],
            'experience_input' => $relaxExperience
                ? ['nullable', 'string', 'max:12000']
                : ['required', 'string', 'min:80', 'max:12000'],
            'education_input' => ['required', 'string', 'max:3000'],
            'certifications_input' => ['nullable', 'string', 'max:3000'],
            'languages_input' => ['nullable', 'string', 'max:1000'],
            'projects_input' => ['nullable', 'string', 'max:6000'],
            'document' => ['nullable', 'array', 'max:30'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validatedPayload(): array
    {
        $validated = $this->validated();

        return array_merge([
            'email' => null,
            'phone' => null,
            'linkedin' => null,
            'location' => null,
            'job_description_input' => null,
            'summary_input' => null,
            'is_fresh_graduate' => false,
            'experience_input' => '',
            'certifications_input' => null,
            'languages_input' => null,
            'projects_input' => null,
        ], $validated, [
            'is_fresh_graduate' => (bool) ($validated['is_fresh_graduate'] ?? false),
            'experience_input' => (string) ($validated['experience_input'] ?? ''),
        ]);
    }
}
