<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\AdminAllowList;
use App\Services\AtsScoringService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendNotificationRequest extends FormRequest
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
        $actionType = $this->input('action_type');

        return array_merge([
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:1000'],
            'type' => ['nullable', 'string', 'max:60'],
            'action_type' => ['nullable', 'in:screen,url,notifications'],
            'action_url' => [
                'nullable',
                'required_if:action_type,screen',
                'required_if:action_type,url',
                'string',
                'max:255',
                Rule::when($actionType === 'url', ['url:http,https']),
            ],
            'mode' => ['nullable', 'in:send,test'],
        ], self::audienceRules());
    }

    /**
     * Shared audience validation rules used by both send and recipient-count preview.
     *
     * @return array<string, mixed>
     */
    public static function audienceRules(): array
    {
        $categories = array_keys(AtsScoringService::jobKeywords());

        return [
            'audience' => ['required', 'in:all,emails'],
            'emails' => ['nullable', 'string', 'max:5000'],
            'job_title_ids' => ['nullable', 'array', 'max:100'],
            'job_title_ids.*' => ['integer', 'distinct', 'exists:job_titles,id'],
            'job_title_category' => ['nullable', 'string', Rule::in($categories)],
        ];
    }
}
