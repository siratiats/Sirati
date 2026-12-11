<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\AdminAllowList;
use Illuminate\Foundation\Http\FormRequest;

class StoreJobNewsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(AdminAllowList::class)->allows($this->user()?->email);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'language' => ['required', 'in:ar,en'],
            'title' => ['required', 'string', 'max:180'],
            'company' => ['nullable', 'string', 'max:160'],
            'location' => ['nullable', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:3000'],
            'url' => ['nullable', 'url:http,https', 'max:255'],
            'apply_url' => ['nullable', 'url:http,https', 'max:500'],
            'published_at' => ['nullable', 'date'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_published' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Explicit casting prevents null values from bypassing "+" array defaults.
     *
     * @return array<string, mixed>
     */
    public function normalizedData(): array
    {
        $validated = $this->validated();
        $validated['sort_order'] = (int) ($validated['sort_order'] ?? 0);
        $validated['is_published'] = $this->boolean('is_published');

        return $validated;
    }
}
