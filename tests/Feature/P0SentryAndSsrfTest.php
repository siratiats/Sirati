<?php

namespace Tests\Feature;

use App\Models\JobNews;
use App\Services\Jobs\ApplyLinkExtractor;
use App\Support\ErrorTrackingPrivacy;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\UserDataBag;
use Tests\TestCase;

class P0SentryAndSsrfTest extends TestCase
{
    use RefreshDatabase;

    public function test_sentry_config_wires_static_before_send_callbacks_with_zero_closures(): void
    {
        $config = require config_path('sentry.php');

        $this->assertSame(
            [ErrorTrackingPrivacy::class, 'scrubEvent'],
            $config['before_send'] ?? null,
        );
        $this->assertSame(
            [ErrorTrackingPrivacy::class, 'scrubTransaction'],
            $config['before_send_transaction'] ?? null,
        );
        $this->assertTrue(is_callable($config['before_send']));
        $this->assertTrue(is_callable($config['before_send_transaction']));
        $this->assertFalse($this->containsClosure($config));
    }

    public function test_all_eight_sentry_vectors_are_scrubbed_for_protected_ai_cv_and_vault_files(): void
    {
        $protectedPaths = [
            '/var/www/sirati/app/Services/GeminiCvService.php',
            '/var/www/sirati/app/Services/Pdf/GeminiPdfExtractor.php',
            'D:\\Sirati\\app\\Services\\DeepInfraCvService.php',
            '/var/www/sirati/app/Services/Vault/VaultStorageService.php',
            '/var/www/sirati/app/Services/CvImprover/CvImproverApplyService.php',
            '/var/www/sirati/app/Services/Ai/FutureUntestedAiHelper.php',
        ];

        $piiPayload = 'Candidate Tariq Al-Harbi tariq@example.sa +966501234567';

        foreach ($protectedPaths as $index => $filePath) {
            $exceptionFrame = new Frame(
                'extract',
                $filePath,
                42,
                vars: ['resume_text' => $piiPayload, 'prompt' => "Secret CV {$index}"],
            );
            $eventFrame = new Frame(
                'handle',
                '/var/www/sirati/app/Http/Controllers/SomeController.php',
                15,
                vars: ['full_name' => $piiPayload],
            );
            $span = new Span(
                (new SpanContext())
                    ->setOp('http.client')
                    ->setDescription("POST https://ai.provider/v1?input={$piiPayload}")
                    ->setData(['body' => $piiPayload, 'resume_text' => $piiPayload])
                    ->setTags(['email' => 'tariq@example.sa'])
            );

            $event = Event::createEvent()
                ->setRequest(['url' => '', 'data' => ['resume_text' => $piiPayload]])
                ->setExceptions([
                    new ExceptionDataBag(
                        new RuntimeException("Provider failed with {$piiPayload}"),
                        new Stacktrace([$exceptionFrame]),
                    ),
                ])
                ->setStacktrace(new Stacktrace([$eventFrame]))
                ->setMessage(
                    'Failed parsing %s',
                    [$piiPayload],
                    "Failed parsing {$piiPayload}",
                )
                ->setBreadcrumb([
                    new Breadcrumb(
                        Breadcrumb::LEVEL_INFO,
                        Breadcrumb::TYPE_DEFAULT,
                        'ai',
                        $piiPayload,
                        ['email' => 'tariq@example.sa'],
                    ),
                ])
                ->setExtra(['cv_draft' => $piiPayload, 'phone' => '+966501234567'])
                ->setContext('candidate', ['full_name' => $piiPayload, 'nested' => ['raw' => $piiPayload]])
                ->setContext('trace', [
                    'trace_id' => '0123456789abcdef0123456789abcdef',
                    'span_id' => '0123456789abcdef',
                    'op' => 'queue.process',
                    'description' => $piiPayload,
                    'data' => ['resume_text' => $piiPayload],
                ])
                ->setTags(['candidate_email' => 'tariq@example.sa', 'full_name' => $piiPayload])
                ->setUser(new UserDataBag(99, 'tariq@example.sa', '203.0.113.10', 'tariq'))
                ->setTransaction("POST /api/cv-extract/{$piiPayload}")
                ->setSpans([$span]);

            $scrubbed = ErrorTrackingPrivacy::scrubEvent($event);

            // 1. Exception value
            $this->assertSame(
                'AI/CV operation failed; payload omitted.',
                $scrubbed->getExceptions()[0]->getValue(),
                $filePath,
            );
            // 2. Message, params, and formatted message
            $this->assertSame('AI/CV operation failed; payload omitted.', $scrubbed->getMessage(), $filePath);
            $this->assertSame([], $scrubbed->getMessageParams(), $filePath);
            $this->assertNull($scrubbed->getMessageFormatted(), $filePath);
            // 3. Breadcrumbs
            $this->assertSame([], $scrubbed->getBreadcrumbs(), $filePath);
            // 4. Frame vars (exception stacktrace and event stacktrace)
            $this->assertSame([], $scrubbed->getExceptions()[0]->getStacktrace()->getFrames()[0]->getVars(), $filePath);
            $this->assertSame([], $scrubbed->getStacktrace()->getFrames()[0]->getVars(), $filePath);
            // 5. Extra & contexts (trace keeps only correlation IDs; other contexts fully redacted)
            $this->assertSame([], $scrubbed->getExtra(), $filePath);
            $this->assertSame(
                ['full_name' => '[Filtered]', 'nested' => ['raw' => '[Filtered]']],
                $scrubbed->getContexts()['candidate'],
                $filePath,
            );
            $this->assertSame(
                [
                    'trace_id' => '0123456789abcdef0123456789abcdef',
                    'span_id' => '0123456789abcdef',
                    'op' => 'queue.process',
                ],
                $scrubbed->getContexts()['trace'],
                $filePath,
            );
            // 6. Tags
            $this->assertSame([], $scrubbed->getTags(), $filePath);
            // 7. User info
            $this->assertNull($scrubbed->getUser(), $filePath);
            // 8. Transaction name & spans
            $this->assertSame('[Filtered]', $scrubbed->getTransaction(), $filePath);
            $this->assertSame([], $scrubbed->getSpans(), $filePath);
            // Request body also dropped
            $this->assertSame([], $scrubbed->getRequest(), $filePath);
            // Serialized state must contain zero fragments of the PII payload
            $this->assertStringNotContainsString($piiPayload, serialize($scrubbed), $filePath);
        }
    }

    public function test_scrub_transaction_protects_matching_transactions_and_redacts_unprotected_deny_listed_fields(): void
    {
        $secret = 'Candidate Secret CV Text 9988';

        // Protected transaction detected via transaction name even with empty URL and no stacktrace
        $protected = Event::createTransaction()
            ->setTransaction('App\\Jobs\\GenerateCvContentJob')
            ->setUser(new UserDataBag(42, 'secret@example.sa', '198.51.100.5'))
            ->setTags(['email' => 'secret@example.sa'])
            ->setExtra(['resume_text' => $secret])
            ->setContext('trace', ['description' => $secret, 'data' => ['resume_text' => $secret]])
            ->setSpans([
                new Span((new SpanContext())->setOp('ai.call')->setData(['prompt' => $secret])),
            ]);

        $sanitizedProtected = ErrorTrackingPrivacy::scrubTransaction($protected);

        $this->assertSame('[Filtered]', $sanitizedProtected->getTransaction());
        $this->assertNull($sanitizedProtected->getUser());
        $this->assertSame([], $sanitizedProtected->getTags());
        $this->assertSame([], $sanitizedProtected->getExtra());
        $this->assertSame(['omitted' => '[Filtered]'], $sanitizedProtected->getContexts()['trace']);
        $this->assertSame([], $sanitizedProtected->getSpans());

        // Unprotected transaction retains non-PII metadata while scrubbing deny-listed keys
        $span = new Span(
            (new SpanContext())
                ->setOp('db.sql.query')
                ->setData(['resume_text' => $secret, 'duration_ms' => 12])
                ->setTags(['email' => 'secret@example.sa', 'env' => 'production'])
        );

        $unprotected = Event::createTransaction()
            ->setTransaction('GET /api/mobile/job-news')
            ->setExtra(['phone' => '+966501111111', 'page' => 2])
            ->setTags(['full_name' => 'Tariq', 'route' => 'jobs.index'])
            ->setSpans([$span]);

        $sanitizedPublic = ErrorTrackingPrivacy::scrubTransaction($unprotected);

        $this->assertSame('GET /api/mobile/job-news', $sanitizedPublic->getTransaction());
        $this->assertSame('[Filtered]', $sanitizedPublic->getExtra()['phone']);
        $this->assertSame(2, $sanitizedPublic->getExtra()['page']);
        $this->assertSame('[Filtered]', $sanitizedPublic->getTags()['full_name']);
        $this->assertSame('jobs.index', $sanitizedPublic->getTags()['route']);
        $this->assertSame('[Filtered]', $sanitizedPublic->getSpans()[0]->getData()['resume_text']);
        $this->assertSame(12, $sanitizedPublic->getSpans()[0]->getData()['duration_ms']);
        $this->assertSame('[Filtered]', $sanitizedPublic->getSpans()[0]->getTags()['email']);
        $this->assertSame('production', $sanitizedPublic->getSpans()[0]->getTags()['env']);
    }

    public function test_ssrf_bypass_vectors_are_rejected_and_public_https_urls_allowed(): void
    {
        $extractor = new ApplyLinkExtractor();

        $blocked = [
            // Non-canonical IPv4
            'https://127.1/jobs/1',
            'https://127.0.1/jobs/1',
            'https://0177.0.0.1/apply',
            'https://0177.0.0.01/jobs',
            'https://0x7f000001/jobs/1',
            'https://0x7f.0.0.1/jobs/1',
            'https://0x7f.0x0.0x0.0x1/jobs',
            'https://2130706433/jobs/1',
            'https://017700000001/jobs/1',
            'https://0177.0x0.1/jobs/1',
            // Private, loopback, link-local, reserved IPv4
            'https://127.0.0.1/jobs',
            'https://127.0.0.1./jobs',
            'https://169.254.169.254/latest/meta-data',
            'https://10.0.0.1/jobs',
            'https://172.16.0.5/jobs',
            'https://192.168.1.10/jobs',
            'https://100.64.0.1/jobs',
            'https://0.0.0.0/jobs',
            // IPv6 and IPv4-mapped IPv6
            'https://[::1]/jobs',
            'https://[::ffff:127.0.0.1]/jobs',
            'https://[::ffff:169.254.169.254]/latest/meta-data',
            'https://[::ffff:a9fe:a9fe]/latest/meta-data',
            'https://[fe80::1]/jobs',
            // Local, internal, arpa, and wildcard DNS suffixes
            'https://localhost/jobs/1',
            'https://localhost.localdomain/jobs/1',
            'https://localhost.localdomain./jobs/1',
            'https://admin.localhost/jobs/1',
            'https://printer.local/jobs/1',
            'https://metadata.google.internal/computeMetadata/v1/',
            'https://1.0.0.127.in-addr.arpa/jobs',
            'https://foo.nip.io/jobs/1',
            'https://127.0.0.1.nip.io/jobs/1',
            'https://bar.sslip.io/jobs/1',
            'https://169.254.169.254.xip.io/latest/meta-data',
        ];

        foreach ($blocked as $url) {
            $this->assertFalse($extractor->isAllowedApplyUrl($url), "Expected SSRF target to be blocked: {$url}");
        }

        $allowed = [
            'https://jadarat.sa/ExploreJobs?JobTab=4',
            'https://careers.example-co.com/jobs/12345',
            'https://123.example-employer.com/careers/apply',
            'https://boards.greenhouse.io/acme/jobs/99',
            'https://www.linkedin.com/jobs/view/4012345678',
        ];

        foreach ($allowed as $url) {
            $this->assertTrue($extractor->isAllowedApplyUrl($url), "Expected valid employer HTTPS URL to be allowed: {$url}");
        }
    }

    public function test_check_dead_job_links_command_does_not_follow_redirects_and_unpublishes_404_410(): void
    {
        $redirectToLocal = JobNews::create([
            'language' => 'en',
            'title' => 'Redirecting Job 1',
            'body' => 'Details',
            'apply_url' => 'https://careers.redirect-local.example/jobs/1',
            'is_published' => true,
            'published_at' => now(),
            'valid_until' => now()->addDays(10)->toDateString(),
        ]);
        $redirectToMetadata = JobNews::create([
            'language' => 'en',
            'title' => 'Redirecting Job 2',
            'body' => 'Details',
            'apply_url' => 'https://careers.redirect-meta.example/jobs/2',
            'is_published' => true,
            'published_at' => now(),
            'valid_until' => now()->addDays(10)->toDateString(),
        ]);
        $goneJob = JobNews::create([
            'language' => 'en',
            'title' => 'Gone Job',
            'body' => 'Details',
            'apply_url' => 'https://careers.gone-employer.example/jobs/3',
            'is_published' => true,
            'published_at' => now(),
            'valid_until' => now()->addDays(10)->toDateString(),
        ]);

        Http::fake([
            'https://careers.redirect-local.example/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/internal-secret']),
            'https://careers.redirect-meta.example/*' => Http::response('', 301, ['Location' => 'https://169.254.169.254/latest/meta-data']),
            'https://careers.gone-employer.example/*' => Http::response('', 410),
            '*' => Http::response('Unexpected redirect follow', 200),
        ]);

        $this->artisan('jobs:check-dead-links', ['--limit' => 10])
            ->assertSuccessful();

        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254.169.254'));

        $this->assertTrue((bool) $redirectToLocal->fresh()->is_published);
        $this->assertNotNull($redirectToLocal->fresh()->link_checked_at);
        $this->assertTrue((bool) $redirectToMetadata->fresh()->is_published);
        $this->assertNotNull($redirectToMetadata->fresh()->link_checked_at);
        $this->assertFalse((bool) $goneJob->fresh()->is_published);
        $this->assertNotNull($goneJob->fresh()->link_checked_at);
    }

    private function containsClosure(mixed $value): bool
    {
        if ($value instanceof Closure) {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if ($this->containsClosure($item)) {
                return true;
            }
        }

        return false;
    }
}
