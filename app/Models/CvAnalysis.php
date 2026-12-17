<?php

namespace App\Models;

use App\Enums\AiStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CvAnalysis extends Model
{
    /**
     * Transient (non-persisted) warning set when the document classification
     * is uncertain. Only populated on the initial submission response.
     */
    public ?string $classification_warning = null;

    protected $fillable = [
        'user_id',
        'idempotency_key',
        'target_job_title',
        'job_description_input',
        'original_filename',
        'file_hash',
        'input_method',
        'resume_text',
        'score_total',
        'grade',
        'scorer_version',
        'job_match',
        'keyword_source',
        'category',
        'criteria',
        'strengths',
        'weaknesses',
        'keywords_found',
        'keywords_missing',
        'quick_wins',
        'ai_status',
        'ai_feedback',
        'ai_error',
    ];

    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'strengths' => 'array',
            'weaknesses' => 'array',
            'keywords_found' => 'array',
            'keywords_missing' => 'array',
            'quick_wins' => 'array',
            'ai_feedback' => 'array',
            'ai_status' => AiStatus::class,
        ];
    }

    public function setResumeTextAttribute(?string $value): void
    {
        $this->attributes['resume_text'] = $value !== null ? \App\Support\Utf8Sanitizer::sanitize($value) : null;
    }

    public function setOriginalFilenameAttribute(?string $value): void
    {
        $this->attributes['original_filename'] = $value !== null
            ? mb_substr(\App\Support\Utf8Sanitizer::sanitize($value), 0, 255, 'UTF-8')
            : null;
    }

    public function setTargetJobTitleAttribute(?string $value): void
    {
        $this->attributes['target_job_title'] = $value !== null
            ? mb_substr(\App\Support\Utf8Sanitizer::sanitize($value), 0, 160, 'UTF-8')
            : null;
    }

    public function setJobDescriptionInputAttribute(?string $value): void
    {
        $this->attributes['job_description_input'] = $value !== null
            ? \App\Support\Utf8Sanitizer::sanitize($value)
            : null;
    }

    public function setAiErrorAttribute(?string $value): void
    {
        $this->attributes['ai_error'] = $value !== null
            ? \App\Support\Utf8Sanitizer::sanitize($value)
            : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getCategoryLabelAttribute(): string
    {
        return match ($this->category) {
            'software' => 'تقنية وبرمجيات',
            'data' => 'علم وتحليل البيانات',
            'ecommerce' => 'التجارة الإلكترونية',
            'marketing' => 'التسويق الرقمي',
            'sales' => 'المبيعات وتطوير الأعمال',
            'finance' => 'المالية والمحاسبة',
            'hr' => 'الموارد البشرية',
            'management' => 'الإدارة والعمليات',
            'pharmacy' => 'الصيدلة',
            'healthcare' => 'الرعاية الصحية والطب',
            'engineering' => 'الهندسة',
            'legal' => 'القانون والامتثال',
            'supply_chain' => 'سلاسل الإمداد واللوجستيات',
            'hospitality' => 'الضيافة والسياحة والفعاليات',
            'administration' => 'الإدارة المساندة وخدمة العملاء',
            'education' => 'التعليم والتدريب والترجمة',
            'creative' => 'التصميم الإبداعي والإعلام',
            default => 'تقييم عام (مهارات مهنية مشتركة)',
        };
    }

    public function getCategoryLabelEnAttribute(): string
    {
        return match ($this->category) {
            'software' => 'Software & Engineering',
            'data' => 'Data Science & Analytics',
            'ecommerce' => 'E-Commerce',
            'marketing' => 'Marketing',
            'sales' => 'Sales & Business Development',
            'finance' => 'Finance & Accounting',
            'hr' => 'Human Resources',
            'management' => 'Management & Operations',
            'pharmacy' => 'Pharmacy',
            'healthcare' => 'Healthcare & Medical',
            'engineering' => 'Engineering',
            'legal' => 'Legal & Compliance',
            'supply_chain' => 'Supply Chain & Logistics',
            'hospitality' => 'Hospitality, Tourism & Events',
            'administration' => 'Administration & Customer Support',
            'education' => 'Education, Training & Translation',
            'creative' => 'Creative Design & Media',
            default => 'General Profile (Transferable Skills)',
        };
    }
}
