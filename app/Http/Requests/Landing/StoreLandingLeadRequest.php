<?php

namespace App\Http\Requests\Landing;

use Illuminate\Foundation\Http\FormRequest;

class StoreLandingLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('email')) {
            $merge['email'] = strtolower(trim((string) $this->input('email')));
        }
        if ($this->has('full_name')) {
            $merge['full_name'] = trim((string) $this->input('full_name'));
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
            'full_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'role_interest' => ['required', 'in:analyze,create,both'],
            'target_job_title' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // Honeypot trap: real visitors never send this field; bots filling it are rejected.
            'website' => ['nullable', 'max:0'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function leadAttributes(): array
    {
        $data = $this->validated();
        unset($data['website']);

        return $data;
    }
}
