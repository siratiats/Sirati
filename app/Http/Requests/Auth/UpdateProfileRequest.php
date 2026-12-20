<?php

namespace App\Http\Requests\Auth;

use App\Models\JobTitle;
use App\Services\I18n\ServerText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('name')) {
            $raw = $this->input('name');
            $merge['name'] = is_string($raw) ? trim($raw) : $raw;
        }
        if ($this->has('city_code')) {
            $raw = $this->input('city_code');
            $merge['city_code'] = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
        }
        if ($this->has('location')) {
            $raw = $this->input('location');
            $merge['location'] = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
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
            'name' => ['required', 'string', 'max:255'],
            'city_code' => ['sometimes', 'nullable', 'string', 'max:64', Rule::exists('cities', 'code')->where('is_active', true)],
            'location' => [
                Rule::requiredIf(fn (): bool => trim((string) $this->input('city_code')) === 'other'),
                'nullable',
                'string',
                'max:120',
            ],
            'job_title_id' => ['nullable', 'integer', 'exists:job_titles,id'],
            'job_title_other' => [
                'nullable',
                'string',
                'max:120',
                Rule::requiredIf(fn (): bool => $this->selectedJobTitleIsOther()),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'job_title_other.required' => ServerText::t('serverAuthJobTitleOtherRequired'),
        ];
    }

    private function selectedJobTitleIsOther(): bool
    {
        $jobTitleId = $this->input('job_title_id');
        if ($jobTitleId === null || $jobTitleId === '' || ! is_scalar($jobTitleId)) {
            return false;
        }

        return JobTitle::query()
            ->whereKey($jobTitleId)
            ->where('slug', 'other')
            ->exists();
    }
}
