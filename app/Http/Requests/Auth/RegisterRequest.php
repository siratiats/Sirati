<?php

namespace App\Http\Requests\Auth;

use App\Models\JobTitle;
use App\Services\I18n\ServerText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('email')) {
            $raw = $this->input('email');
            $merge['email'] = is_string($raw) ? strtolower(trim($raw)) : $raw;
        }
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
        if ($this->has('phone')) {
            $raw = $this->input('phone');
            $merge['phone'] = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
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
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'city_code' => ['nullable', 'string', 'max:64', Rule::exists('cities', 'code')->where('is_active', true)],
            'location' => [
                'nullable',
                'string',
                'max:120',
                Rule::requiredIf(fn (): bool => trim((string) $this->input('city_code')) === 'other'),
            ],
            'job_title_id' => ['nullable', 'integer', 'exists:job_titles,id'],
            'job_title_other' => [
                'nullable',
                'string',
                'max:120',
                Rule::requiredIf(fn (): bool => $this->selectedJobTitleIsOther()),
            ],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            'device_name' => ['nullable', 'string', 'max:120'],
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
