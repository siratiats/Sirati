<?php

namespace App\Http\Requests\Admin;

use App\Models\CvTemplate;
use App\Services\Admin\AdminAllowList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreCvTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(AdminAllowList::class)->allows($this->user()?->email);
    }

    protected function prepareForValidation(): void
    {
        if (! filled($this->input('slug'))) {
            $name = $this->input('name_en') ?: $this->input('name_ar');
            $derived = is_string($name) ? Str::slug($name) : '';
            if ($derived !== '') {
                $this->merge(['slug' => $derived]);
            }
        }
    }

    /**
     * A name without Latin letters or digits cannot derive a slug; a new template then needs one.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->route('cvTemplate') === null && ! filled($this->input('slug')) && ! $validator->errors()->has('slug')) {
                    $validator->errors()->add('slug', 'The slug field is required when the template name has no Latin letters or digits.');
                }
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var CvTemplate|null $template */
        $template = $this->route('cvTemplate');

        return [
            'name_ar' => ['required', 'string', 'max:120'],
            'name_en' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'alpha_dash', 'max:140', Rule::unique('cv_templates', 'slug')->ignore($template?->id)],
            'renderer_key' => ['required', Rule::in(array_keys(config('cv_templates.renderers', [])))],
            'preview_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'language_direction' => ['required', 'in:rtl,ltr,both'],
            'supported_languages' => ['required', 'array', 'min:1'],
            'supported_languages.*' => ['in:ar,en'],
            'supported_sections' => ['nullable', 'array'],
            'supported_sections.*' => ['string', 'max:60'],
            'primary_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'is_active' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'style' => ['nullable', 'array'],
            'style.text_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'style.muted_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'style.divider_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'style.font_size' => ['nullable', 'numeric', 'min:7', 'max:14'],
            'style.name_size' => ['nullable', 'numeric', 'min:12', 'max:36'],
            'style.section_title_size' => ['nullable', 'numeric', 'min:8', 'max:18'],
            'style.uppercase_name' => ['nullable', 'boolean'],
            'style.uppercase_section_titles' => ['nullable', 'boolean'],
            'section_order' => ['nullable', 'string', 'max:300'],
            'hidden_sections' => ['nullable', 'array'],
            'hidden_sections.*' => ['string', Rule::in(config('cv_templates.section_order', []))],
            'section_titles' => ['nullable', 'array'],
            'section_titles.*.ar' => ['nullable', 'string', 'max:80'],
            'section_titles.*.en' => ['nullable', 'string', 'max:80'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizedData(?CvTemplate $template = null): array
    {
        $validated = $this->validated();

        $validated['slug'] = ($validated['slug'] ?? '') ?: ($template?->slug ?? '') ?: Str::slug($validated['name_en'] ?: $validated['name_ar']);
        $validated['supported_sections'] = array_values($validated['supported_sections'] ?? []);
        $validated['color_tokens'] = array_filter([
            'primary' => $validated['primary_color'] ?? null,
            'accent' => $validated['accent_color'] ?? null,
        ]);
        $validated['config_json'] = $this->cvTemplateConfig($validated, $template);
        $validated['is_active'] = $this->boolean('is_active');
        $validated['is_default'] = $this->boolean('is_default');
        $validated['sort_order'] = (int) ($validated['sort_order'] ?? 0);

        unset(
            $validated['preview_image'],
            $validated['primary_color'],
            $validated['accent_color'],
            $validated['style'],
            $validated['section_order'],
            $validated['hidden_sections'],
            $validated['section_titles'],
        );

        return $validated;
    }

    /**
     * Merge admin layout settings into config_json, keeping unrelated metadata.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function cvTemplateConfig(array $validated, ?CvTemplate $template): array
    {
        $config = $template?->config_json ?: [];

        // Older forms without layout fields must not wipe saved settings.
        if (! $this->has('style_form')) {
            return $config;
        }

        $style = array_filter(
            (array) ($validated['style'] ?? []),
            fn (mixed $value): bool => $value !== null && $value !== '',
        );
        foreach (['uppercase_name', 'uppercase_section_titles'] as $flag) {
            $style[$flag] = (bool) ($validated['style'][$flag] ?? false);
        }
        foreach (['font_size', 'name_size', 'section_title_size'] as $size) {
            if (isset($style[$size])) {
                $style[$size] = (float) $style[$size];
            }
        }

        $known = config('cv_templates.section_order', []);
        $order = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string) ($validated['section_order'] ?? ''))),
            fn (string $key): bool => in_array($key, $known, true),
        )));

        $titles = [];
        foreach ((array) ($validated['section_titles'] ?? []) as $key => $labels) {
            if (! in_array($key, $known, true)) {
                continue;
            }
            $labels = array_filter(array_map(fn ($v) => trim((string) $v), (array) $labels));
            if ($labels !== []) {
                $titles[$key] = $labels;
            }
        }

        $config['style'] = $style;
        $config['section_order'] = $order;
        $config['hidden_sections'] = array_values($validated['hidden_sections'] ?? []);
        $config['section_titles'] = $titles;

        return $config;
    }
}
