<?php

namespace App\Http\Resources;

use App\Cv\CvExportGuard;
use App\Enums\AiStatus;
use App\Models\CvAnalysis;
use App\Services\AtsScoringService;
use App\Services\I18n\ServerText;
use App\Services\Subscriptions\SubscriptionGate;
use App\Support\SafeAiError;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class GeneratedCvResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $publicBaseUrl = rtrim((string) config('app.public_url', 'https://siratie.com'), '/');
        $signedPath = URL::temporarySignedRoute(
            'api.generated-cvs.pdf',
            now()->addDays(7),
            ['generatedCv' => $this->id],
            false
        );

        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'linkedin' => $this->linkedin,
            'location' => $this->location,
            'target_job_title' => $this->target_job_title,
            'job_description_input' => $this->job_description_input,
            'language' => $this->language,
            'summary_input' => $this->summary_input,
            'skills_input' => $this->skills_input,
            'experience_input' => $this->experience_input,
            'education_input' => $this->education_input,
            'certifications_input' => $this->certifications_input,
            'is_fresh_graduate' => (bool) ($this->form_payload['is_fresh_graduate'] ?? false),
            'languages_input' => $this->form_payload['languages_input'] ?? null,
            'projects_input' => $this->form_payload['projects_input'] ?? null,
            'document' => $this->cvDocument()->toArray(),
            'missing_translations' => $this->cvDocument()->missingTranslations(),
            'generated_markdown' => $this->generated_markdown,
            'ai_status' => $this->ai_status instanceof AiStatus
                ? $this->ai_status->value
                : $this->ai_status,
            'ai_output' => $this->ai_output,
            'ai_error' => SafeAiError::sanitize($this->ai_error, $this->language ?? 'ar'),
            'score_total' => $this->score_total,
            'grade' => $this->grade,
            'scorer_version' => $this->scorer_version,
            'source_analysis_id' => $this->source_analysis_id,
            'score_comparison' => $this->scoreComparison(),
            'criteria' => $this->mobileList($this->criteria),
            'pdf_url' => $publicBaseUrl.$signedPath,
            'template_pdf_url' => $publicBaseUrl.$signedPath,
            'access' => $this->accessBlock($request),
            'export' => CvExportGuard::exportState($this->resource),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /**
     * The download button should look locked before it is tapped, not after a
     * 402 comes back. pdf_url stays in the payload because it is still the
     * correct URL the moment the subscription starts.
     *
     * @return array<string, mixed>
     */
    private function accessBlock(Request $request): array
    {
        $gate = app(SubscriptionGate::class);
        $user = $request->user() ?? $this->user;
        $canDownload = $gate->allowsDownload($user);

        return [
            'can_preview' => true,
            'can_download' => $canDownload,
            'is_watermarked' => ! $canDownload,
            'download_locked_reason' => $canDownload ? null : 'subscription_required',
            'message' => $canDownload ? null : ServerText::t('serverCvDownloadLocked'),
            'message_ar' => $canDownload ? null : ServerText::t('serverCvDownloadLocked', [], 'ar'),
            'message_en' => $canDownload ? null : ServerText::t('serverCvDownloadLocked', [], 'en'),
        ];
    }

    private function mobileList(?array $value): array
    {
        if ($value === null) {
            return [];
        }

        return array_is_list($value) ? $value : array_values($value);
    }

    /**
     * Version-gated before/after score comparison against the linked source CvAnalysis.
     * Returns null unless sourceAnalysis exists AND both records share the exact same non-empty scorer_version.
     *
     * @return array{
     *     before_score: int,
     *     after_score: int,
     *     delta: int,
     *     before_grade: string,
     *     after_grade: string,
     *     scorer_version: string,
     *     criteria_deltas: list<array{key: string, label: string, before: int, after: int, delta: int, max: int}>
     * }|null
     */
    private function scoreComparison(): ?array
    {
        if ($this->source_analysis_id === null || ! filled($this->scorer_version)) {
            return null;
        }

        $source = $this->sourceAnalysis;
        if (! $source instanceof CvAnalysis) {
            return null;
        }

        if ((string) $this->scorer_version !== (string) $source->scorer_version) {
            return null;
        }

        $beforeByKey = $this->indexCriteriaByKey($source->criteria);
        $afterByKey = $this->indexCriteriaByKey($this->criteria);
        $criteriaDeltas = [];

        foreach (AtsScoringService::CRITERIA_META as $key => $meta) {
            $beforeScore = (int) ($beforeByKey[$key]['score'] ?? 0);
            $afterScore = (int) ($afterByKey[$key]['score'] ?? 0);
            $label = (string) ($afterByKey[$key]['label'] ?? $beforeByKey[$key]['label'] ?? $meta['label']);
            $max = (int) ($afterByKey[$key]['max'] ?? $beforeByKey[$key]['max'] ?? $meta['max']);

            $criteriaDeltas[] = [
                'key' => $key,
                'label' => $label,
                'before' => $beforeScore,
                'after' => $afterScore,
                'delta' => $afterScore - $beforeScore,
                'max' => $max,
            ];
        }

        $beforeTotal = (int) $source->score_total;
        $afterTotal = (int) $this->score_total;

        return [
            'before_score' => $beforeTotal,
            'after_score' => $afterTotal,
            'delta' => $afterTotal - $beforeTotal,
            'before_grade' => (string) $source->grade,
            'after_grade' => (string) $this->grade,
            'scorer_version' => (string) $this->scorer_version,
            'criteria_deltas' => $criteriaDeltas,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function indexCriteriaByKey(?array $criteria): array
    {
        if (! is_array($criteria)) {
            return [];
        }

        $indexed = [];
        foreach ($criteria as $key => $item) {
            if (! is_array($item)) {
                continue;
            }
            $criterionKey = (string) ($item['key'] ?? $key);
            if ($criterionKey !== '') {
                $indexed[$criterionKey] = $item;
            }
        }

        return $indexed;
    }
}
