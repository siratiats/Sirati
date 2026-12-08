<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppInstall;
use App\Models\SiteVisit;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TelemetryController extends Controller
{
    private const BOT_PATTERN = '/bot|crawler|spider|slurp|headless|curl|wget|python|postman|lighthouse|pagespeed|pingdom|uptimerobot|bingpreview|facebookexternalhit|whatsapp|telegrambot/i';

    public function recordAppInstall(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'install_id' => ['required', 'string', 'min:8', 'max:64'],
            'platform' => ['required', 'string', Rule::in(AppInstall::PLATFORMS)],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        $installId = trim($validated['install_id']);
        $user = auth('sanctum')->user();

        $existing = AppInstall::where('install_id', $installId)->first();
        if ($existing !== null) {
            if ($existing->user_id === null && $user !== null) {
                $existing->update(['user_id' => $user->id]);
            }

            return response()->json([
                'recorded' => true,
                'already_recorded' => true,
            ], 200);
        }

        try {
            AppInstall::create([
                'install_id' => $installId,
                'platform' => $validated['platform'],
                'app_version' => $validated['app_version'] ?? null,
                'user_id' => $user?->id,
                'source' => 'app_launch',
            ]);
        } catch (QueryException $exception) {
            // Only treat as idempotent if the unique install_id already exists.
            if (! AppInstall::where('install_id', $installId)->exists()) {
                throw $exception;
            }

            return response()->json([
                'recorded' => true,
                'already_recorded' => true,
            ], 200);
        }

        return response()->json([
            'recorded' => true,
            'already_recorded' => false,
        ], 201);
    }

    public function recordSiteVisit(Request $request): Response
    {
        $userAgent = (string) $request->userAgent();
        if (trim($userAgent) === '' || preg_match(self::BOT_PATTERN, $userAgent) === 1) {
            return response()->noContent();
        }

        $payload = $request->all();
        if ($payload === [] && $request->getContent() !== '') {
            $decoded = json_decode($request->getContent(), true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $rawPath = is_string($payload['path'] ?? null) ? $payload['path'] : '/';
        $path = (string) (parse_url($rawPath, PHP_URL_PATH) ?: '/');
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }
        $path = Str::limit($path, 255, '');

        // Never count admin or API paths as public site visits.
        if (str_starts_with($path, '/admin') || str_starts_with($path, '/api')) {
            return response()->noContent();
        }

        $rawLocale = is_string($payload['locale'] ?? null) ? strtolower(trim($payload['locale'])) : '';
        $locale = in_array($rawLocale, ['ar', 'en'], true)
            ? $rawLocale
            : (str_starts_with($path, '/en') ? 'en' : 'ar');

        $referrerHost = null;
        if (is_string($payload['referrer'] ?? null) && trim($payload['referrer']) !== '') {
            $host = parse_url($payload['referrer'], PHP_URL_HOST);
            $selfHost = parse_url((string) config('app.url'), PHP_URL_HOST);
            if (is_string($host) && $host !== '' && strcasecmp($host, (string) $selfHost) !== 0) {
                $referrerHost = Str::limit(strtolower($host), 190, '');
            }
        }

        $deviceType = $this->detectDeviceType($userAgent);
        $visitorHash = hash(
            'sha256',
            now()->toDateString().'|'.(string) config('app.key').'|'.(string) $request->ip().'|'.$userAgent
        );

        SiteVisit::create([
            'path' => $path,
            'locale' => $locale,
            'device_type' => $deviceType,
            'referrer_host' => $referrerHost,
            'visitor_hash' => $visitorHash,
        ]);

        return response()->noContent();
    }

    private function detectDeviceType(string $userAgent): string
    {
        $ua = strtolower($userAgent);

        if (str_contains($ua, 'iphone') || str_contains($ua, 'ipad') || str_contains($ua, 'ipod')) {
            return 'ios';
        }
        if (str_contains($ua, 'android')) {
            return 'android';
        }
        if (str_contains($ua, 'windows') || str_contains($ua, 'macintosh') || str_contains($ua, 'linux')) {
            return 'desktop';
        }

        return 'other';
    }
}
