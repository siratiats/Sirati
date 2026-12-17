<?php

namespace App\Http\Requests\Cv;

use App\Models\CvAnalysis;
use App\Services\Subscriptions\SubscriptionGate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApplyCvImproverSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Rule 7: Fail closed (503) when monetization config is unset/malformed.
        app(SubscriptionGate::class)->isEnforced();

        $analysis = $this->route('analysis');
        if (! $analysis instanceof CvAnalysis || $analysis->user_id !== $this->user()?->id) {
            abort(404);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'suggestion_keys' => ['sometimes', 'array', 'max:50'],
            'suggestion_keys.*' => ['required', 'string', 'max:128', 'distinct'],
            'confirmed_fact_keys' => ['sometimes', 'array', 'max:50'],
            'confirmed_fact_keys.*' => ['required', 'string', 'max:128', 'distinct'],
            'template' => [
                'nullable',
                'string',
                'max:120',
                Rule::exists('cv_templates', 'slug')->where('is_active', true),
            ],
            'language' => ['nullable', Rule::in(['ar', 'en'])],
            'full_name' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'linkedin' => ['nullable', 'string', 'max:255', 'not_regex:/^\s*(javascript|data|vbscript|file):/i'],
            'location' => ['nullable', 'string', 'max:160'],
            'gap_answers' => ['nullable', 'array'],
            'gap_answers.linkedin' => ['nullable', 'string', 'max:255', 'not_regex:/^\s*(javascript|data|vbscript|file):/i'],
            'gap_answers.experience_dates' => ['nullable', 'string', 'max:120'],
            'gap_answers.metric_answers' => ['nullable', 'array', 'max:5'],
            'gap_answers.metric_answers.*.id' => ['required_with:gap_answers.metric_answers', 'string', 'max:64'],
            'gap_answers.metric_answers.*.original_bullet' => ['nullable', 'string', 'max:400'],
            'gap_answers.metric_answers.*.metric' => ['required_with:gap_answers.metric_answers', 'string', 'max:200'],
            'gap_answers.confirmed_keywords' => ['nullable', 'array', 'max:15'],
            'gap_answers.confirmed_keywords.*' => ['string', 'max:80'],
            'gap_answers.transferable_skills' => ['nullable', 'array', 'max:10'],
            'gap_answers.transferable_skills.*' => ['string', 'max:80'],
            'gap_answers.target_job_title' => ['nullable', 'string', 'max:160'],
            'gap_answers.job_description' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
