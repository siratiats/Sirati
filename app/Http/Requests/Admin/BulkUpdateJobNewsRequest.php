<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\AdminAllowList;
use Illuminate\Foundation\Http\FormRequest;

class BulkUpdateJobNewsRequest extends FormRequest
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
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'distinct', 'exists:job_news,id'],
            'action' => ['required', 'in:publish,unpublish,delete'],
        ];
    }
}
