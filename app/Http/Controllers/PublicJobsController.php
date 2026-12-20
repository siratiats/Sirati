<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsStringInput;
use App\Models\JobNews;
use App\Services\AtsScoringService;
use App\Services\Jobs\ApplyLinkExtractor;
use App\Services\Jobs\JobProfileMatcherService;
use App\Services\Jobs\SaudiCities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PublicJobsController extends Controller
{
    use ReadsStringInput;
    public const MIN_HUB_INDEX_COUNT = 5;
    public const MAX_SITEMAP_JOBS = 1000;

    private const CATEGORY_LABELS = [
        'software' => ['ar' => 'البرمجة وتطوير البرمجيات', 'en' => 'Software Engineering & Development'],
        'data' => ['ar' => 'البيانات والذكاء الاصطناعي', 'en' => 'Data, BI & AI'],
        'finance' => ['ar' => 'المالية والمحاسبة', 'en' => 'Finance & Accounting'],
        'hr' => ['ar' => 'الموارد البشرية', 'en' => 'Human Resources'],
        'sales' => ['ar' => 'المبيعات وتطوير الأعمال', 'en' => 'Sales & Business Development'],
        'marketing' => ['ar' => 'التسويق والإعلام الرقمي', 'en' => 'Marketing & Digital Growth'],
        'engineering' => ['ar' => 'الهندسة والمشاريع', 'en' => 'Engineering'],
        'healthcare' => ['ar' => 'الرعاية الصحية والطب', 'en' => 'Healthcare & Medical'],
        'pharmacy' => ['ar' => 'الصيدلة', 'en' => 'Pharmacy'],
        'legal' => ['ar' => 'القانون والامتثال', 'en' => 'Legal & Compliance'],
        'supply_chain' => ['ar' => 'سلاسل الإمداد واللوجستيات', 'en' => 'Supply Chain & Logistics'],
        'hospitality' => ['ar' => 'الضيافة والسياحة', 'en' => 'Hospitality & Tourism'],
        'administration' => ['ar' => 'الإدارة وخدمة العملاء', 'en' => 'Administration & Operations'],
        'education' => ['ar' => 'التعليم والتدريب', 'en' => 'Education & Training'],
        'creative' => ['ar' => 'التصميم والإبداع', 'en' => 'Design & Creative'],
        'ecommerce' => ['ar' => 'التجارة الإلكترونية والتجزئة', 'en' => 'E-Commerce & Retail'],
        'management' => ['ar' => 'الإدارة التنفيذية والمشاريع', 'en' => 'Management'],
        'general' => ['ar' => 'وظائف متنوعة في السعودية', 'en' => 'General Vacancies in Saudi Arabia'],
    ];

    public function __construct(
        private readonly ApplyLinkExtractor $applyLinks,
        private readonly JobProfileMatcherService $formatter,
    ) {}

    public function index(Request $request): Response
    {
        $english = $this->isEnglishRequest($request);
        $city = trim($this->queryString($request, 'city'));
        $category = trim($this->queryString($request, 'category'));
        $search = trim($this->queryString($request, 'q'));

        $query = JobNews::query()->active();
        if ($city !== '' && SaudiCities::label($city) !== null) {
            $query->where('city', $city);
        } else {
            $city = '';
        }
        if ($category !== '' && array_key_exists($category, AtsScoringService::jobKeywords())) {
            $query->where('category', $category);
        } else {
            $category = '';
        }
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(fn ($q) => $q->where('title', 'like', $like)
                ->orWhere('company', 'like', $like)
                ->orWhere('location', 'like', $like));
        }

        $jobs = $query->orderByDesc('is_verified')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $indexable = $search === ''
            && $city === ''
            && $category === ''
            && $jobs->currentPage() === 1
            && $jobs->total() > 0;
        $heading = $english ? 'Direct Saudi Jobs — Siratie' : 'وظائف السعودية المباشرة — سيرتي';
        $subtitle = $english
            ? 'Verified Saudi job openings with direct employer application and AI CV tailoring.'
            : 'فرص وظيفية في المملكة بتقديم مباشر لدى أصحاب العمل مع تخصيص فوري للسيرة الذاتية بالذكاء الاصطناعي.';

        return response()->view('jobs.index', [
            'jobs' => $jobs,
            'english' => $english,
            'heading' => $heading,
            'subtitle' => $subtitle,
            'canonicalUrl' => $this->baseUrl().($english ? '/en/jobs' : '/jobs'),
            'indexable' => $indexable,
            'activeCity' => $city,
            'activeCategory' => $category,
            'searchQuery' => $search,
            'cityLinks' => $this->topCityHubs(),
            'categoryLinks' => $this->topCategoryHubs(),
            'storeUrl' => $this->storeUrlForUserAgent((string) $request->userAgent()),
        ]);
    }

    public function city(Request $request, string $city): Response
    {
        $city = strtolower(trim($city));
        $labelAr = SaudiCities::label($city);
        if ($labelAr === null) {
            abort(404);
        }

        $english = $this->isEnglishRequest($request);
        $cityLabelEn = Str::headline($city);
        $jobs = JobNews::query()
            ->active()
            ->where('city', $city)
            ->orderByDesc('is_verified')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(20);

        $indexable = $jobs->currentPage() === 1 && $jobs->total() >= self::MIN_HUB_INDEX_COUNT;

        return response()->view('jobs.index', [
            'jobs' => $jobs,
            'english' => $english,
            'heading' => $english ? "Jobs in {$cityLabelEn}, Saudi Arabia" : "وظائف {$labelAr} اليوم — تقديم مباشر",
            'subtitle' => $english
                ? "Latest verified opportunities in {$cityLabelEn}. Apply directly or tailor your CV in seconds."
                : "أحدث الفرص الوظيفية المتاحة في {$labelAr} مع روابط تقديم مباشرة وفحص توافق السيرة الذاتية.",
            'canonicalUrl' => $this->baseUrl()."/jobs/city/{$city}",
            'indexable' => $indexable,
            'activeCity' => $city,
            'activeCategory' => '',
            'searchQuery' => '',
            'cityLinks' => $this->topCityHubs(),
            'categoryLinks' => $this->topCategoryHubs(),
            'storeUrl' => $this->storeUrlForUserAgent((string) $request->userAgent()),
        ]);
    }

    public function category(Request $request, string $category): Response
    {
        $category = strtolower(trim($category));
        if (! array_key_exists($category, AtsScoringService::jobKeywords())) {
            abort(404);
        }

        $english = $this->isEnglishRequest($request);
        $labels = self::CATEGORY_LABELS[$category] ?? ['ar' => $category, 'en' => Str::headline($category)];

        $jobs = JobNews::query()
            ->active()
            ->where('category', $category)
            ->orderByDesc('is_verified')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(20);

        $indexable = $jobs->currentPage() === 1 && $jobs->total() >= self::MIN_HUB_INDEX_COUNT;

        return response()->view('jobs.index', [
            'jobs' => $jobs,
            'english' => $english,
            'heading' => $english ? "{$labels['en']} Jobs in Saudi Arabia" : "وظائف {$labels['ar']} في السعودية",
            'subtitle' => $english
                ? "Browse active {$labels['en']} openings across Saudi Arabia and match your CV."
                : "تصفح أحدث وظائف {$labels['ar']} المتاحة في المملكة وقدّم مباشرة.",
            'canonicalUrl' => $this->baseUrl()."/jobs/category/{$category}",
            'indexable' => $indexable,
            'activeCity' => '',
            'activeCategory' => $category,
            'searchQuery' => '',
            'cityLinks' => $this->topCityHubs(),
            'categoryLinks' => $this->topCategoryHubs(),
            'storeUrl' => $this->storeUrlForUserAgent((string) $request->userAgent()),
        ]);
    }

    public function show(Request $request, int $jobId, ?string $slug = null): Response|RedirectResponse
    {
        $job = JobNews::query()->find($jobId);
        $english = $job !== null
            ? $job->language === 'en'
            : $this->isEnglishRequest($request);

        if ($job === null || ! $this->isActive($job)) {
            $similar = $this->similarActiveJobs($job);

            return response()->view('jobs.expired', [
                'english' => $english,
                'job' => $job,
                'similarJobs' => $similar,
                'canonicalUrl' => $this->baseUrl().'/jobs',
                'storeUrl' => $this->storeUrlForUserAgent((string) $request->userAgent(), $jobId, $this->sanitizeRef($request->query('ref'))),
            ], 410);
        }

        $canonicalSlug = $job->publicSlug();
        if ($canonicalSlug !== '' && $slug !== $canonicalSlug) {
            $target = $job->publicPath();
            $query = $request->getQueryString();
            if (is_string($query) && $query !== '') {
                $target .= '?'.$query;
            }

            return redirect($target, 301);
        }

        $refCode = $this->sanitizeRef($request->query('ref'));
        $utmSource = $this->sanitizeUtm($request->query('utm_source'));
        $this->recordClick($job->id, 'view', $refCode, $utmSource, $this->detectPlatform((string) $request->userAgent()));

        $atsVerified = $job->isAtsVerifiedForSeo();
        $cleanBody = $this->applyLinks->sanitizeBodyForDisplay((string) $job->body);
        if (! $atsVerified) {
            $cleanBody = $this->maskPhoneNumbers($cleanBody, $english);
        }

        $apply = $this->applyLinks->resolve($job->apply_url, $job->apply_email);
        $directApplyUrl = null;
        if ($apply['method'] === ApplyLinkExtractor::METHOD_URL && $apply['url'] !== null) {
            $directApplyUrl = route('public.jobs.go', [
                'jobId' => $job->id,
                'action' => 'apply',
            ], false).($refCode ? '?ref='.urlencode($refCode) : '');
        } elseif ($apply['method'] === ApplyLinkExtractor::METHOD_EMAIL && $apply['email'] !== null) {
            $directApplyUrl = 'mailto:'.$apply['email'].'?subject='.rawurlencode($job->title);
        }

        $salaryRange = $this->formatter->formatSalary($job->salary_min, $job->salary_max);
        $cityLabel = $job->city ? SaudiCities::label($job->city) : null;
        $metaSummary = implode(' · ', array_filter([
            $job->company,
            $job->location ?: $cityLabel,
            $salaryRange,
        ]));

        $plainExcerpt = Str::limit(
            trim((string) preg_replace('/\s+/u', ' ', preg_replace('/^#{1,6}\s+|[#*`_]/mu', '', $cleanBody))),
            155,
            '...'
        );

        $similarJobs = $this->similarActiveJobs($job, 4);
        $storeUrl = $this->storeUrlForUserAgent((string) $request->userAgent(), $job->id, $refCode);
        $tailorUrl = route('public.jobs.go', ['jobId' => $job->id, 'action' => 'tailor'], false)
            .($refCode ? '?ref='.urlencode($refCode) : '');
        $openAppUrl = route('public.jobs.go', ['jobId' => $job->id, 'action' => 'app'], false)
            .($refCode ? '?ref='.urlencode($refCode) : '');

        $iosAppId = trim((string) config('services.mobile_links.ios_app_store_id', ''));

        return response()->view('jobs.show', [
            'job' => $job,
            'english' => $english,
            'atsVerified' => $atsVerified,
            'indexable' => $atsVerified,
            'canonicalUrl' => $job->publicUrl(),
            'descriptionHtml' => $this->markdownToSafeHtml($cleanBody),
            'metaSummary' => $metaSummary,
            'ogDescription' => $metaSummary !== '' ? "{$metaSummary} — {$plainExcerpt}" : $plainExcerpt,
            'ogImage' => $this->baseUrl().($english ? '/assets/images/og-siratie-en.webp' : '/assets/images/og-siratie-ar.webp'),
            'salaryRange' => $salaryRange,
            'applyMethod' => $apply['method'],
            'directApplyUrl' => $directApplyUrl,
            'tailorUrl' => $tailorUrl,
            'openAppUrl' => $openAppUrl,
            'deepLinkSchemeUrl' => "sirati://app/jobs/{$job->id}".($refCode ? '?ref='.urlencode($refCode) : ''),
            'universalLinkUrl' => $job->publicUrl().($refCode ? '?ref='.urlencode($refCode) : ''),
            'storeUrl' => $storeUrl,
            'iosAppId' => $iosAppId,
            'similarJobs' => $similarJobs,
            'jobPostingJsonLd' => $atsVerified ? $this->buildJobPostingSchema($job, $cleanBody) : null,
        ]);
    }

    public function trackClick(Request $request, int $jobId, string $action): RedirectResponse
    {
        $job = JobNews::query()->find($jobId);
        if ($job === null || ! $this->isActive($job)) {
            return redirect('/jobs', 302);
        }

        $refCode = $this->sanitizeRef($request->query('ref'));
        $utmSource = $this->sanitizeUtm($request->query('utm_source'));
        $platform = $this->detectPlatform((string) $request->userAgent());

        if ($action === 'apply') {
            $apply = $this->applyLinks->resolve($job->apply_url, $job->apply_email);
            if ($apply['method'] === ApplyLinkExtractor::METHOD_URL && $apply['url'] !== null) {
                $this->recordClick($job->id, 'apply', $refCode, $utmSource, $platform);

                return redirect()->away($this->appendUtm($apply['url'], $job->id));
            }
            if ($apply['method'] === ApplyLinkExtractor::METHOD_EMAIL && $apply['email'] !== null) {
                $this->recordClick($job->id, 'apply', $refCode, $utmSource, $platform);

                return redirect()->away('mailto:'.$apply['email'].'?subject='.rawurlencode($job->title));
            }

            return redirect($job->publicPath(), 302);
        }

        $event = $action === 'tailor' ? 'tailor_cv' : 'open_app';
        $this->recordClick($job->id, $event, $refCode, $utmSource, $platform);

        return redirect()->away($this->storeUrlForUserAgent((string) $request->userAgent(), $job->id, $refCode));
    }

    public function sitemap(): Response
    {
        $base = $this->baseUrl();
        $urls = [
            [
                'loc' => "{$base}/jobs",
                'lastmod' => now()->toAtomString(),
                'changefreq' => 'hourly',
                'priority' => '0.9',
            ],
        ];

        foreach ($this->topCityHubs(self::MIN_HUB_INDEX_COUNT) as $hub) {
            $urls[] = [
                'loc' => "{$base}/jobs/city/{$hub['code']}",
                'lastmod' => now()->toAtomString(),
                'changefreq' => 'daily',
                'priority' => '0.8',
            ];
        }

        foreach ($this->topCategoryHubs(self::MIN_HUB_INDEX_COUNT) as $hub) {
            $urls[] = [
                'loc' => "{$base}/jobs/category/{$hub['code']}",
                'lastmod' => now()->toAtomString(),
                'changefreq' => 'daily',
                'priority' => '0.8',
            ];
        }

        $added = 0;
        JobNews::query()
            ->active()
            ->whereNotNull('apply_url')
            ->where(function ($query): void {
                $query->where(function ($verified): void {
                    $verified->where(fn ($empty) => $empty->whereNull('external_source')->orWhere('external_source', ''))
                        ->where('is_verified', true);
                });
                foreach (JobNews::ATS_SEO_PREFIXES as $prefix) {
                    $query->orWhere('external_source', $prefix)
                        ->orWhere('external_source', 'like', $prefix.'_%');
                }
            })
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->lazy(200)
            ->each(function (JobNews $job) use (&$urls, &$added): bool {
                if ($added >= self::MAX_SITEMAP_JOBS) {
                    return false;
                }
                if (! $job->isAtsVerifiedForSeo()) {
                    return true;
                }
                $lastmod = ($job->updated_at ?? $job->published_at ?? now())->toAtomString();
                $urls[] = [
                    'loc' => $job->publicUrl(),
                    'lastmod' => $lastmod,
                    'changefreq' => 'daily',
                    'priority' => '0.7',
                ];
                $added++;

                return $added < self::MAX_SITEMAP_JOBS;
            });

        return response()
            ->view('jobs.sitemap', ['urls' => $urls])
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    public function appleAppSiteAssociation(): JsonResponse
    {
        $teamId = trim((string) config('services.mobile_links.ios_team_id', ''));
        $bundleId = trim((string) config('services.mobile_links.ios_bundle_id', 'com.sirati.sirati'));

        $details = $teamId !== ''
            ? [[
                'appIDs' => ["{$teamId}.{$bundleId}"],
                'components' => [
                    ['/' => '/jobs/city/*', 'exclude' => true, 'comment' => 'Keep SEO city hub pages in browser'],
                    ['/' => '/jobs/category/*', 'exclude' => true, 'comment' => 'Keep SEO category hub pages in browser'],
                    ['/' => '/jobs/*', 'comment' => 'Job detail deep links'],
                    ['/' => '/job-news/*', 'comment' => 'Legacy notification job links'],
                ],
            ]]
            : [];

        return response()->json([
            'applinks' => [
                'details' => $details,
            ],
            'webcredentials' => [
                'apps' => $teamId !== '' ? ["{$teamId}.{$bundleId}"] : [],
            ],
        ], 200, ['Content-Type' => 'application/json']);
    }

    public function assetLinks(): JsonResponse
    {
        $package = trim((string) config('services.mobile_links.android_package', 'com.sirati.sirati'));
        $fingerprints = config('services.mobile_links.android_sha256_fingerprints', []);
        $fingerprints = is_array($fingerprints) ? array_values(array_filter($fingerprints)) : [];

        if ($fingerprints === []) {
            return response()->json([], 200, ['Content-Type' => 'application/json']);
        }

        return response()->json([[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => $package,
                'sha256_cert_fingerprints' => $fingerprints,
            ],
        ]], 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Converts sanitized Markdown into strict semantic HTML with all untrusted
     * content escaped via `e()`.
     */
    private function markdownToSafeHtml(string $markdown): string
    {
        $lines = preg_split('/\R/u', $markdown) ?: [];
        $html = [];
        $inList = false;

        $closeList = static function () use (&$html, &$inList): void {
            if ($inList) {
                $html[] = '</ul>';
                $inList = false;
            }
        };

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                $closeList();
                continue;
            }

            if (preg_match('/^#{1,4}\s+(.+)$/u', $line, $m)) {
                $closeList();
                $html[] = '<h2>'.$this->inlineBoldHtml($m[1]).'</h2>';
                continue;
            }

            if (preg_match('/^(?:[-*•]|\d{1,2}\.)\s+(.+)$/u', $line, $m)) {
                if (! $inList) {
                    $html[] = '<ul>';
                    $inList = true;
                }
                $html[] = '<li>'.$this->inlineBoldHtml($m[1]).'</li>';
                continue;
            }

            $closeList();
            $html[] = '<p>'.$this->inlineBoldHtml($line).'</p>';
        }

        $closeList();

        return implode("\n", $html);
    }

    private function inlineBoldHtml(string $text): string
    {
        $escaped = e($text);

        return (string) preg_replace_callback('/\*\*(.+?)\*\*/u', static fn (array $m): string => '<strong>'.$m[1].'</strong>', $escaped);
    }

    private function maskPhoneNumbers(string $text, bool $english): string
    {
        $replacement = $english ? '[Contact inside employer page]' : '[التواصل عبر رابط التقديم المباشر]';

        return (string) preg_replace('/(?<!\d)(?:\+?966[\s\-]?|0)?5\d[\d\s\-]{6,9}\d(?!\d)/u', $replacement, $text);
    }

    /** @return array<string, mixed> */
    private function buildJobPostingSchema(JobNews $job, string $cleanBody): array
    {
        $employmentMap = [
            'full_time' => 'FULL_TIME',
            'part_time' => 'PART_TIME',
            'contract' => 'CONTRACTOR',
            'internship' => 'INTERN',
            'temporary' => 'TEMPORARY',
        ];
        $empType = $employmentMap[strtolower((string) ($job->employment_type ?? 'full_time'))] ?? 'FULL_TIME';
        $cityName = $job->city ? (SaudiCities::label($job->city) ?? Str::headline($job->city)) : ($job->location ?: 'Saudi Arabia');

        $schema = [
            '@context' => 'https://schema.org/',
            '@type' => 'JobPosting',
            'title' => $job->title,
            'description' => $this->markdownToSafeHtml($cleanBody),
            'datePosted' => ($job->published_at ?? $job->created_at ?? now())->toIso8601String(),
            'validThrough' => ($job->valid_until ?? now()->addDays(21))->endOfDay()->toIso8601String(),
            'employmentType' => $empType,
            'directApply' => true,
            'hiringOrganization' => [
                '@type' => 'Organization',
                'name' => $job->company ?: 'Verified Saudi Employer',
            ],
            'jobLocation' => [
                '@type' => 'Place',
                'address' => [
                    '@type' => 'PostalAddress',
                    'addressLocality' => $cityName,
                    'addressCountry' => 'SA',
                ],
            ],
        ];

        if ($job->is_remote) {
            $schema['jobLocationType'] = 'TELECOMMUTE';
        }

        return $schema;
    }

    private function appendUtm(string $url, int $jobId): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $url;
        }

        $keptPairs = [];
        if (isset($parts['query']) && $parts['query'] !== '') {
            $utmKeys = ['utm_source', 'utm_medium', 'utm_campaign'];
            foreach (explode('&', $parts['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $eqPos = strpos($pair, '=');
                $rawKey = $eqPos === false ? $pair : substr($pair, 0, $eqPos);
                if (in_array(urldecode($rawKey), $utmKeys, true)) {
                    continue;
                }
                $keptPairs[] = $pair;
            }
        }

        $keptPairs[] = 'utm_source=siratie';
        $keptPairs[] = 'utm_medium=job_share';
        $keptPairs[] = 'utm_campaign=job_'.$jobId;

        $auth = '';
        if (isset($parts['user'])) {
            $auth = $parts['user'];
            if (isset($parts['pass'])) {
                $auth .= ':'.$parts['pass'];
            }
            $auth .= '@';
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '';
        $queryString = '?'.implode('&', $keptPairs);
        $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#'.$parts['fragment'] : '';

        return $parts['scheme'].'://'.$auth.$parts['host'].$port.$path.$queryString.$fragment;
    }

    private function storeUrlForUserAgent(string $ua, ?int $jobId = null, ?string $ref = null): string
    {
        if ($this->detectPlatform($ua) === 'ios') {
            return (string) config('services.mobile_links.ios_app_store_url', 'https://apps.apple.com/app/siratie');
        }

        $play = (string) config('services.mobile_links.android_play_url', 'https://play.google.com/store/apps/details?id=com.sirati.sirati');
        if ($jobId === null && $ref === null) {
            return $play;
        }

        $refParts = array_filter([
            $jobId !== null ? "job_{$jobId}" : null,
            $ref !== null ? "ref_{$ref}" : null,
        ]);

        $sep = str_contains($play, '?') ? '&' : '?';

        return $play.$sep.'referrer='.rawurlencode(implode('&', $refParts));
    }

    private function isActive(JobNews $job): bool
    {
        if (! $job->is_published) {
            return false;
        }
        $today = today();
        if ($job->valid_from !== null && $job->valid_from->gt($today)) {
            return false;
        }
        if ($job->valid_until !== null && $job->valid_until->lt($today)) {
            return false;
        }

        return true;
    }

    private function similarActiveJobs(?JobNews $job, int $limit = 5)
    {
        $query = JobNews::query()->active();
        if ($job !== null) {
            $query->where('id', '!=', $job->id)
                ->when($job->category || $job->city, function ($q) use ($job): void {
                    $q->where(function ($sub) use ($job): void {
                        if ($job->category) {
                            $sub->orWhere('category', $job->category);
                        }
                        if ($job->city) {
                            $sub->orWhere('city', $job->city);
                        }
                    });
                });
        }

        $results = $query->orderByDesc('is_verified')->orderByDesc('published_at')->limit($limit)->get();
        if ($results->isEmpty() && $job !== null) {
            $results = JobNews::query()
                ->active()
                ->where('id', '!=', $job->id)
                ->orderByDesc('is_verified')
                ->orderByDesc('published_at')
                ->limit($limit)
                ->get();
        }

        return $results;
    }

    /** @return list<array{code: string, label: string, count: int}> */
    private function topCityHubs(int $minCount = 1): array
    {
        return JobNews::query()
            ->active()
            ->whereNotNull('city')
            ->select('city', DB::raw('COUNT(*) as total'))
            ->groupBy('city')
            ->havingRaw('COUNT(*) >= ?', [$minCount])
            ->orderByDesc('total')
            ->limit(12)
            ->get()
            ->map(fn ($row): array => [
                'code' => (string) $row->city,
                'label' => SaudiCities::label((string) $row->city) ?? Str::headline((string) $row->city),
                'count' => (int) $row->total,
            ])
            ->values()
            ->all();
    }

    /** @return list<array{code: string, label_ar: string, label_en: string, count: int}> */
    private function topCategoryHubs(int $minCount = 1): array
    {
        return JobNews::query()
            ->active()
            ->whereNotNull('category')
            ->where('category', '!=', 'general')
            ->select('category', DB::raw('COUNT(*) as total'))
            ->groupBy('category')
            ->havingRaw('COUNT(*) >= ?', [$minCount])
            ->orderByDesc('total')
            ->limit(12)
            ->get()
            ->map(function ($row): array {
                $code = (string) $row->category;
                $labels = self::CATEGORY_LABELS[$code] ?? ['ar' => $code, 'en' => Str::headline($code)];

                return [
                    'code' => $code,
                    'label_ar' => $labels['ar'],
                    'label_en' => $labels['en'],
                    'count' => (int) $row->total,
                ];
            })
            ->values()
            ->all();
    }

    private function recordClick(?int $jobId, string $event, ?string $refCode, ?string $utmSource, string $platform): void
    {
        try {
            DB::table('job_share_clicks')->insert([
                'job_news_id' => $jobId,
                'event' => $event,
                'ref_code' => $refCode,
                'utm_source' => $utmSource,
                'platform' => $platform,
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // Telemetry failure must never interrupt a job page load.
        }
    }

    private function detectPlatform(string $ua): string
    {
        $lower = strtolower($ua);
        if (str_contains($lower, 'iphone') || str_contains($lower, 'ipad') || str_contains($lower, 'ipod')) {
            return 'ios';
        }
        if (str_contains($lower, 'android')) {
            return 'android';
        }

        return 'web';
    }

    private function sanitizeRef(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $clean = preg_replace('/[^A-Za-z0-9_\-]/', '', trim($value));

        return $clean !== '' ? Str::limit($clean, 32, '') : null;
    }

    private function sanitizeUtm(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $clean = preg_replace('/[^A-Za-z0-9_\-\.]/', '', trim($value));

        return $clean !== '' ? Str::limit($clean, 64, '') : null;
    }

    private function isEnglishRequest(Request $request): bool
    {
        if (str_starts_with(ltrim($request->getPathInfo(), '/'), 'en/') || $request->query('lang') === 'en') {
            return true;
        }

        return false;
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('app.public_url', 'https://siratie.com'), '/');
    }
}
