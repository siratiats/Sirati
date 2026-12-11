<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\AdminAllowList;
use Illuminate\Foundation\Http\FormRequest;

class StoreEducationContentRequest extends FormRequest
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
            'type' => ['required', 'in:study,certificate,news'],
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:2000'],
            'duration_label' => ['nullable', 'string', 'max:80'],
            'target_role' => ['nullable', 'string', 'max:120'],
            'badge' => ['nullable', 'string', 'max:80'],
            'button_label' => ['nullable', 'string', 'max:80'],
            'icon' => ['nullable', 'string', 'max:40'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_featured' => ['nullable', 'boolean'],
            'is_published' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizedData(): array
    {
        $validated = $this->validated();
        $validated['sort_order'] = (int) ($validated['sort_order'] ?? 0);
        $validated['is_featured'] = $this->boolean('is_featured');
        $validated['is_published'] = $this->boolean('is_published');

        return $validated;
    }
}
