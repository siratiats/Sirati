<?php

namespace App\Support;

use App\Services\I18n\ServerText;

/**
 * Maps internal AI exception/error messages to safe, user-facing localized copy
 * so raw HTTP/provider traces never reach end users.
 */
final class SafeAiError
{
    public static function sanitize(?string $rawError, string $language = 'ar'): ?string
    {
        $trimmed = trim((string) $rawError);
        if ($trimmed === '') {
            return null;
        }

        $lang = $language === 'en' ? 'en' : 'ar';
        $lower = mb_strtolower($trimmed, 'UTF-8');

        if (str_contains($lower, 'not configured') || str_contains($lower, 'api key') || str_contains($lower, 'api_key')) {
            return ServerText::t('serverCvEnhanceUnavailable', [], $lang);
        }

        if (str_contains($lower, 'rate limit') || str_contains($lower, '429') || str_contains($lower, 'quota')) {
            return $lang === 'en'
                ? 'The AI service is busy right now. Please wait a moment and try again.'
                : 'خدمة الذكاء الاصطناعي مزدحمة حالياً. انتظر قليلاً ثم أعد المحاولة.';
        }

        if (str_contains($lower, 'timed out') || str_contains($lower, 'timeout') || str_contains($lower, 'curl error 28')) {
            return $lang === 'en'
                ? 'The AI request took too long. Your draft was preserved—please try again.'
                : 'استغرق طلب الذكاء الاصطناعي وقتاً أطول من المعتاد. تم حفظ بياناتك—حاول مرة أخرى.';
        }

        return ServerText::t('serverCvEnhanceFailed', [], $lang);
    }
}
