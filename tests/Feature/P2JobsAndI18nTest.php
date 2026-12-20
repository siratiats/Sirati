<?php

namespace Tests\Feature;

use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\User;
use App\Services\I18n\IcuMessageParser;
use App\Services\I18n\LabelScreenCatalog;
use App\Services\I18n\ServerText;
use App\Services\Jobs\ApplyLinkExtractor;
use App\Services\Jobs\JobPostClassifier;
use App\Services\Jobs\JobProfileMatcherService;
use App\Services\Jobs\JobTaxonomyMatcher;
use App\Services\Jobs\SaudiCities;
use App\Services\Jobs\SaudiJobAggregatorService;
use App\Services\JobsGoogleSheetSyncService;
use App\Services\JobsImportService;
use Database\Seeders\JobTitleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Wave 1B (B40-B43, B45): job ingestion, sheet import, apply-link extraction,
 * city detection and i18n parsing. Each test states an invariant over a family
 * of inputs rather than one reported example.
 */
class P2JobsAndI18nTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(JobTitleSeeder::class);
    }

    // ------------------------------------------------------------------ B40

    private function telegramPost(string $id, string $replyBlock, string $body, string $datetime): string
    {
        return <<<HTML
<div class="tgme_widget_message_wrap js-widget_message_wrap">
  <div class="tgme_widget_message js-widget_message" data-post="jobmag/{$id}">
    {$replyBlock}
    <div class="tgme_widget_message_text js-message_text">{$body}</div>
    <time datetime="{$datetime}"></time>
  </div>
</div>
HTML;
    }

    public function test_b40_telegram_reply_preview_never_replaces_the_post_body_and_bad_dates_do_not_throw(): void
    {
        $reply = '<a class="tgme_widget_message_reply js-message_reply" href="https://t.me/jobmag/1">'
            .'<div class="tgme_widget_message_text js-message_reply_text">REPLYPREVIEWMARKER quoted text</div></a>';

        $posts = [
            ['7701', $reply, 'شركة تقنية رائدة تعلن عن شاغر بمسمى مطور برمجيات ولارفيل للعمل في مدينة الرياض.<br/>رابط التقديم: <a href="https://example.com/careers/apply-7701">https://example.com/careers/apply-7701</a>', '2026-09-03T12:00:00+03:00'],
            // No reply block, unparsable datetime: still ingested, never an exception.
            ['7702', '', 'شركة الحلول المتقدمة تعلن عن شاغر بمسمى محاسب مالي للعمل في مدينة جدة.<br/>رابط التقديم: <a href="https://example.com/careers/apply-7702">https://example.com/careers/apply-7702</a>', 'definitely-not-a-date'],
        ];

        $html = '<html><body>'.implode("\n", array_map(fn (array $p) => $this->telegramPost(...$p), $posts)).'</body></html>';
        Http::fake(['https://t.me/s/jobmag*' => Http::response($html, 200), '*' => Http::response('', 200)]);

        $result = app(SaudiJobAggregatorService::class)->aggregateFeed([
            'source' => 'telegram_jobmag', 'name' => 'jobmag', 'channel' => 'jobmag', 'type' => 'telegram', 'language' => 'ar',
        ]);

        $this->assertSame(2, $result['fetched']);
        foreach (['7701', '7702'] as $id) {
            $job = JobNews::where('external_id', $id)->first();
            $this->assertNotNull($job, "post {$id} ingested");
            $this->assertStringNotContainsString('REPLYPREVIEWMARKER', $job->body.$job->title);
            $this->assertSame("https://example.com/careers/apply-{$id}", $job->apply_url);
        }
        $this->assertStringContainsString('مطور برمجيات', JobNews::where('external_id', '7701')->first()->body);
    }

    private function joobleFeed(): array
    {
        return ['source' => 'jooble_sa', 'name' => 'Jooble', 'type' => 'jooble_api', 'language' => 'en'];
    }

    public function test_b40_jooble_with_every_request_rejected_throws_and_keeps_the_failure_streak(): void
    {
        config(['services.jooble.api_key' => 'k-b40-test']);
        foreach ([401, 403, 500] as $status) {
            Cache::flush();
            Http::swap(new HttpFactory);
            Http::fake(['https://jooble.org/api/*' => Http::response('', $status)]);
            $service = app(SaudiJobAggregatorService::class);

            try {
                $service->aggregateJoobleApi($this->joobleFeed());
                $this->fail("HTTP {$status} on every call must throw");
            } catch (RuntimeException $e) {
                $this->assertStringNotContainsString('k-b40-test', $e->getMessage());
            }

            $service->recordFeedFailure('jooble_sa', 'previous failure');
            $before = (int) Cache::get('job_feed:jooble_sa:consecutive_failures');
            $service->aggregateAll([$this->joobleFeed()]);
            $this->assertSame($before + 1, (int) Cache::get('job_feed:jooble_sa:consecutive_failures'), "HTTP {$status}");
        }
    }

    public function test_b40_jooble_with_one_successful_response_is_not_a_failure(): void
    {
        config(['services.jooble.api_key' => 'k-b40-test']);
        Http::swap(new HttpFactory);
        Http::fake(['https://jooble.org/api/*' => Http::sequence()
            ->push('', 401)->push(['jobs' => []], 200)->push('', 401)]);

        $result = app(SaudiJobAggregatorService::class)->aggregateJoobleApi($this->joobleFeed());
        $this->assertSame(0, $result['fetched']);
    }

    public function test_b40_duplicate_check_considers_every_active_row_with_the_same_fingerprint(): void
    {
        $fingerprint = JobNews::fingerprintFor('Backend Engineer', 'Acme', 'riyadh');
        $this->assertNotNull($fingerprint);

        $base = [
            'language' => 'en', 'title' => 'Backend Engineer', 'company' => 'Acme', 'location' => 'Riyadh', 'city' => 'riyadh',
            'body' => 'Build APIs', 'is_published' => true, 'published_at' => now(), 'fingerprint' => $fingerprint,
        ];
        // Two real requisitions share the fingerprint but have different destinations.
        JobNews::create($base + ['apply_url' => 'https://acme.example.com/jobs/1', 'external_source' => 's', 'external_id' => 'a']);
        JobNews::create($base + ['apply_url' => 'https://acme.example.com/jobs/2', 'external_source' => 's', 'external_id' => 'b']);

        $persist = new ReflectionMethod(SaudiJobAggregatorService::class, 'persistAggregatedJob');
        $incoming = fn (string $url, string $externalId) => $base + [
            'url' => $url, 'apply_url' => $url, 'apply_email' => null,
            'valid_from' => today()->toDateString(), 'valid_until' => today()->addDays(30)->toDateString(),
            'source' => 'direct', 'external_source' => 'other_feed', 'external_id' => $externalId,
            'job_title_id' => null, 'category' => null, 'is_remote' => false,
        ];

        $service = app(SaudiJobAggregatorService::class);
        // Same as the SECOND row: a duplicate, never a third row.
        $this->assertSame('duplicate', $persist->invoke($service, $incoming('https://acme.example.com/jobs/2', 'x1')));
        $this->assertSame('duplicate', $persist->invoke($service, $incoming('https://acme.example.com/jobs/1', 'x2')));
        $this->assertSame(2, JobNews::count());
        // A genuinely different requisition is still created.
        $this->assertSame('created', $persist->invoke($service, $incoming('https://acme.example.com/jobs/3', 'x3')));
        $this->assertSame(3, JobNews::count());
    }

    public function test_b40_remotive_ignores_stale_posts_and_rss_survives_invalid_pub_dates(): void
    {
        $remotive = fn (string $id, string $date) => [
            'id' => $id, 'title' => "Senior Platform Engineer {$id}", 'company_name' => "Globex {$id}",
            'url' => "https://remotive.com/job/{$id}", 'description' => 'Remote platform role.',
            'publication_date' => $date, 'candidate_required_location' => 'Worldwide',
        ];
        $ages = [45 => false, 31 => false, 2 => true, 0 => true];
        $items = [];
        foreach ($ages as $days => $_) {
            $items[] = $remotive("age{$days}", now()->subDays($days)->toIso8601String());
        }
        Http::fake(['https://remotive.com/*' => Http::response(['jobs' => $items], 200), '*' => Http::response('', 200)]);

        $result = app(SaudiJobAggregatorService::class)->aggregateFeed([
            'source' => 'remotive_remote', 'name' => 'Remotive', 'url' => 'https://remotive.com/api/remote-jobs?limit=25',
            'type' => 'remotive_api', 'language' => 'en',
        ]);
        foreach ($ages as $days => $kept) {
            $this->assertSame($kept, JobNews::where('external_id', "age{$days}")->exists(), "{$days} days old");
        }
        $this->assertSame(2, $result['rejected']['expired'] ?? 0);

        foreach (['not a real date', '32 Foo 2026', 'tomorrow-ish'] as $i => $bad) {
            $xml = '<?xml version="1.0"?><rss version="2.0"><channel><title>t</title><item>'
                ."<title>Laravel Backend Developer role number {$i}</title><link>https://wazaif.example.com/job/{$i}</link>"
                .'<description>Riyadh based backend developer position</description>'
                ."<pubDate>{$bad}</pubDate><guid>bad-date-{$i}</guid></item></channel></rss>";
            Http::swap(new HttpFactory);
            Http::fake(['*' => Http::response($xml, 200)]);

            $result = app(SaudiJobAggregatorService::class)->aggregateRssFeed([
                'source' => 'wazaif_sa', 'name' => 'Wazaif', 'url' => 'https://wazaif.example.com/rss.xml', 'type' => 'rss', 'language' => 'en',
            ]);
            $this->assertSame(1, $result['fetched'], $bad);
            $job = JobNews::where('external_id', "bad-date-{$i}")->first();
            $this->assertNotNull($job, $bad);
            $this->assertTrue($job->published_at->greaterThan(now()->subDay()), $bad);
        }
    }

    // ------------------------------------------------------------------ B41

    public function test_b41_google_sheet_html_responses_fail_loudly(): void
    {
        $url = 'https://docs.google.com/spreadsheets/d/e/abc/pub?output=csv';
        $login = '<!DOCTYPE html><html><head><title>Sign in</title></head><body>Sign in to continue</body></html>';
        $cases = [
            'html content-type' => [$login, ['Content-Type' => 'text/html; charset=utf-8']],
            'html body, csv content-type' => [$login, ['Content-Type' => 'text/csv']],
            'html body, no content-type' => ["\xEF\xBB\xBF  <html lang=\"en\"><body>login</body></html>", []],
        ];

        foreach ($cases as $label => [$body, $headers]) {
            Http::swap(new HttpFactory);
            Http::fake([$url => Http::response($body, 200, $headers)]);
            try {
                app(JobsGoogleSheetSyncService::class)->sync($url);
                $this->fail("{$label}: must throw");
            } catch (RuntimeException $e) {
                $this->assertStringContainsStringIgnoringCase('html', $e->getMessage(), $label);
            }
            $this->assertSame(0, JobNews::count(), $label);
        }

        Http::swap(new HttpFactory);
        Http::fake([$url => Http::response("job_id,language,title,body\nS-1,en,Real Title,Real body text\n", 200, ['Content-Type' => 'text/csv'])]);
        $this->assertSame(1, app(JobsGoogleSheetSyncService::class)->sync($url)['created']);
    }

    public function test_b41_csv_cells_that_look_like_formulas_stay_literal_text(): void
    {
        $cells = ['=SUM(10,20)', '= Build APIs', '=A1+B1 Engineer', '=HYPERLINK("http://x.example","y")', '@cmd', '+5 years'];
        $csv = "job_id,language,title,body\n";
        foreach ($cells as $i => $cell) {
            $csv .= "F-{$i},en,\"".str_replace('"', '""', $cell)."\",\"body of {$i}\"\n";
        }

        $result = app(JobsImportService::class)->importCsvString($csv, JobsImportService::SOURCE_SHEET);
        $this->assertSame([], $result['errors']);
        foreach ($cells as $i => $cell) {
            $this->assertSame($cell, JobNews::where('source_row_key', "F-{$i}")->firstOrFail()->title);
        }
    }

    public function test_b41_every_supported_date_format_is_reachable(): void
    {
        $dates = [
            '2026-05-10' => '2026-05-10',
            '2026-05-10 14:30:00' => '2026-05-10',
            '10/05/2026' => '2026-05-10',
            '10-05-2026' => '2026-05-10',
            '10/05/2026 14:30' => '2026-05-10',
            '2026-05-10T14:30:00+00:00' => '2026-05-10',
        ];
        $csv = "job_id,language,title,body,valid_from\n";
        $n = 0;
        foreach (array_keys($dates) as $input) {
            $csv .= 'D-'.$n++.",en,Dated title {$n},body,\"{$input}\"\n";
        }

        $result = app(JobsImportService::class)->importCsvString($csv, JobsImportService::SOURCE_SHEET);
        $this->assertSame([], $result['errors']);
        $n = 0;
        foreach ($dates as $input => $expected) {
            $this->assertSame($expected, JobNews::where('source_row_key', 'D-'.$n++)->firstOrFail()->valid_from->toDateString(), $input);
        }
    }

    // ------------------------------------------------------------------ B42

    public function test_b42_escaped_text_survives_tag_stripping_while_real_markup_is_removed(): void
    {
        $links = app(ApplyLinkExtractor::class);

        foreach ([1, 3, 5, 10, 25] as $n) {
            $this->assertSame("Min <{$n} years", $links->htmlToText("Min &lt;{$n} years"));
            $this->assertSame("{$n} x", $links->htmlToText("<b>&lt;b&gt;{$n}&lt;/b&gt;</b> x"));
        }
        $this->assertSame('x <3 y', $links->htmlToText('<p>x</p> &lt;3 <i>y</i>'));
        $this->assertSame('Mail <hr@acme.com>', $links->htmlToText('Mail &lt;hr@acme.com&gt;'));
        $this->assertStringNotContainsString('<', $links->htmlToText('<script>alert(1)</script><p>Hello</p><br/>'));
        // Entity-encoded markup (Greenhouse style) is still unwrapped.
        $this->assertSame('Hello', $links->htmlToText('&lt;p&gt;Hello&lt;/p&gt;'));

        foreach (['hr@acme.com', 'jobs@example.org', 'a.b+c@sub.example.co'] as $email) {
            $apply = $links->fromMessageHtml("Send your CV to &lt;{$email}&gt;");
            $this->assertSame($email, $apply['email'], $email);
        }
    }

    public function test_b42_only_the_real_href_attribute_is_an_apply_link(): void
    {
        $links = app(ApplyLinkExtractor::class);
        $real = 'https://careers.example.com/apply/42';
        $evil = 'https://evil.example.com/steal';

        foreach (['data-href', 'x-href', 'data-original-href'] as $attr) {
            $before = $links->fromMessageHtml("Apply now: <a {$attr}=\"{$evil}\" href=\"{$real}\">link</a>");
            $after = $links->fromMessageHtml("Apply now: <a href=\"{$real}\" {$attr}=\"{$evil}\">link</a>");
            $this->assertSame($real, $before['url'], $attr);
            $this->assertSame($real, $after['url'], $attr);

            $this->assertNull($links->fromMessageHtml("Apply now: <a {$attr}=\"{$evil}\">link</a>")['url'], $attr);
        }
    }

    public function test_b42_remote_jobs_closed_to_saudi_are_not_open_to_saudi(): void
    {
        $classifier = app(JobPostClassifier::class);

        $this->assertFalse($classifier->remoteOpenToSaudi('EU only (EMEA timezones)'));
        $this->assertFalse($classifier->remoteOpenToSaudi('Worldwide (no Saudi Arabia)'));
        foreach (['worldwide', 'emea', 'mena', 'saudi arabia', 'ksa', 'gcc', 'middle east'] as $open) {
            $this->assertTrue($classifier->remoteOpenToSaudi($open), $open);
            $this->assertTrue($classifier->remoteOpenToSaudi(strtoupper($open).' only'), $open);
            $this->assertFalse($classifier->remoteOpenToSaudi("no {$open}"), "no {$open}");
            $this->assertFalse($classifier->remoteOpenToSaudi("{$open} (excluding saudi arabia)"), $open);
            $this->assertFalse($classifier->remoteOpenToSaudi("EU only ({$open} timezones)"), $open);
        }
    }

    // ------------------------------------------------------------------ B43

    public function test_b43_matched_filter_keeps_the_callers_ordering_bindings_attached_to_their_sql(): void
    {
        $title = JobTitle::where('slug', 'software-engineer')->firstOrFail();
        $user = User::factory()->create(['job_title_id' => $title->id, 'location' => 'riyadh']);

        foreach (['Alpha', 'Beta', 'Gamma'] as $company) {
            JobNews::create([
                'language' => 'en', 'title' => "Software Engineer at {$company}", 'company' => $company,
                'location' => 'Riyadh', 'city' => 'riyadh', 'job_title_id' => $title->id,
                'body' => 'Build things', 'is_published' => true, 'published_at' => now(),
            ]);
        }

        foreach (['Alpha', 'Beta', 'Gamma'] as $preferred) {
            $query = JobNews::query()->orderByRaw('CASE WHEN company = ? THEN 0 ELSE 1 END', [$preferred]);
            $query = app(JobProfileMatcherService::class)->applyMatchedFilter($query, $user);

            $this->assertSame($preferred, $query->first()->company, "caller prefers {$preferred}");
            $this->assertSame($preferred, last($query->getQuery()->getRawBindings()['order']));
            $this->assertSame(
                substr_count($query->toSql(), '?'),
                count($query->getBindings()),
            );
        }
    }

    public function test_b43_city_detection_handles_lil_prefix_provinces_and_hyphenated_names(): void
    {
        $matcher = app(JobTaxonomyMatcher::class);

        // "ال" collapses to "لل" after the preposition ل, for every city named with ال.
        foreach (SaudiCities::CITIES as $code => [, , $names]) {
            foreach ($names as $name) {
                $normalized = $matcher->normalizeText($name);
                if (! str_starts_with($normalized, 'ال')) {
                    continue;
                }
                $lil = 'لل'.substr($normalized, strlen('ال'));
                foreach (["مطلوب موظف {$lil}", "{$lil}، السعودية", "للعمل في {$lil}"] as $text) {
                    $this->assertSame($code, $matcher->detectCity($text)['city'], "{$text} ({$code})");
                }
            }
        }

        // A province qualifier never hides the city named after it.
        foreach (SaudiCities::PROVINCES as $provinceCode => [, , $provinceNames]) {
            foreach ($provinceNames as $province) {
                $normalizedProvince = $matcher->normalizeText($province);
                foreach (SaudiCities::CITIES as $code => [, , $names]) {
                    $city = $names[0];
                    $normalizedCity = $matcher->normalizeText($city);
                    if (str_contains($normalizedProvince, $normalizedCity) || str_contains($normalizedCity, $normalizedProvince)) {
                        continue;
                    }
                    $this->assertSame($code, $matcher->detectCity("$province - $city")['city'], "$province - $city");
                }
                // ...and a province alone still resolves to the province.
                $this->assertSame($provinceCode, $matcher->detectCity($province)['city'], $province);
            }
        }
        $this->assertSame('jeddah', $matcher->detectCity('منطقة مكة المكرمة - جدة')['city']);

        // Hyphenated spellings are the same city as their spaced ones.
        foreach (['Hafar Al-Batin' => 'hafar_albatin', 'Hafr Al-Batin' => 'hafar_albatin', 'Al-Baha' => 'baha', 'AL-BAHA, KSA' => 'baha'] as $text => $code) {
            $this->assertSame($code, $matcher->detectCity($text)['city'], $text);
        }
    }

    // ------------------------------------------------------------------ B45

    public function test_b45_doubled_apostrophes_inside_quoted_text_are_literal_apostrophes(): void
    {
        $parser = new IcuMessageParser(true);

        foreach ([
            "'don''t' {name}" => "don't Ali",
            "'it''s' {name}" => "it's Ali",
            "'''' {name}" => "'' Ali",
            "x '{' {name} '}'" => 'x { Ali }',
            "'a''b''c' {name}" => "a'b'c Ali",
            "don''t {name}" => "don't Ali",
        ] as $message => $expected) {
            $this->assertSame($expected, $parser->formatSimple($message, ['name' => 'Ali']), $message);
        }
        $this->assertNull($parser->formatSimple("'never closed {name}", ['name' => 'Ali']));
    }

    public function test_b45_numeric_looking_screen_ids_and_keys_stay_strings(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'b45_'.uniqid();
        File::ensureDirectoryExists($dir);
        $label = fn (string $key) => ['key' => $key, 'x' => 1, 'y' => 1, 'w' => 10, 'h' => 10];
        $capture = fn (array $keys) => ['image' => 'a.png', 'width' => 390, 'height' => 844, 'labels' => array_map($label, $keys)];
        File::put($dir.'/manifest.json', json_encode(['version' => 1, 'screens' => [
            ['id' => '0', 'name' => 'Zero', 'order' => 1, 'locales' => ['en' => $capture(['alpha', '123'])]],
            ['id' => '123', 'name' => 'Num', 'order' => 2, 'locales' => ['en' => $capture(['beta'])]],
            ['id' => 'home', 'name' => 'Home', 'order' => 3, 'locales' => ['en' => $capture(['alpha'])]],
        ]]));

        try {
            $catalog = new LabelScreenCatalog($dir);
            $this->assertSame(['0', '123', 'home'], $catalog->screenIds());
            foreach ($catalog->screenIds() as $id) {
                $this->assertIsString($id);
                $this->assertNotNull($catalog->screen($id), $id);
            }
            foreach ($catalog->allKeys() as $key) {
                $this->assertIsString($key);
            }
            $this->assertContains('123', $catalog->allKeys());
            $this->assertSame(['alpha', '123'], $catalog->keysOnScreen('0'));
            $this->assertSame(['0', 'home'], $catalog->screensForKey('alpha'));
            $this->assertSame(['0'], $catalog->screensForKey('123'));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_b45_placeholders_tolerate_inner_whitespace(): void
    {
        foreach (['{name}', '{ name }', '{  name}', "{\tname\n}"] as $placeholder) {
            $this->assertSame('Hello Ali!', ServerText::format("Hello {$placeholder}!", ['name' => 'Ali']), json_encode($placeholder));
        }
        $this->assertSame('Hello { other }!', ServerText::format('Hello { other }!', ['name' => 'Ali']));
    }

    public function test_b45_bundled_catalog_is_found_for_language_and_region_tags(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'b45arb_'.uniqid();
        File::ensureDirectoryExists($dir);
        File::put($dir.'/app_pt_BR.arb', json_encode(['@@locale' => 'pt_BR', 'greeting' => 'Olá']));
        File::put($dir.'/app_fr.arb', json_encode(['@@locale' => 'fr', 'greeting' => 'Bonjour']));
        config(['i18n.arb_path' => $dir]);

        try {
            $bundled = new ReflectionMethod(ServerText::class, 'bundled');
            foreach (['pt-br', 'pt_BR', 'PT-BR', 'pt_br'] as $code) {
                $text = app()->make(ServerText::class);
                $this->assertSame('Olá', $bundled->invoke($text, $code)['greeting'] ?? null, $code);
            }
            $this->assertSame('Bonjour', $bundled->invoke(app()->make(ServerText::class), 'fr')['greeting'] ?? null);
            $this->assertSame([], $bundled->invoke(app()->make(ServerText::class), 'de-ch'));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    // ------------------------------------------------------------- B4 / B5

    public function test_b4_regression_feed_success_clears_stale_state_and_jooble_key_is_redacted(): void
    {
        $service = app(SaudiJobAggregatorService::class);
        $source = 'telegram_jobmag';
        $service->recordFeedFailure($source, 'boom');
        $service->recordFeedWarning($source, 'warn');
        $service->recordFeedSuccess($source, 3);

        foreach (['last_error', 'last_failure_at', 'last_warning', 'last_warning_at', 'consecutive_failures'] as $key) {
            $this->assertNull(Cache::get("job_feed:{$source}:{$key}"), $key);
        }

        $secret = 'jb-secret-key-b4-regress';
        config(['services.jooble.api_key' => $secret]);
        Http::swap(new HttpFactory);
        Http::fake(['https://jooble.org/api/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException("timeout for https://jooble.org/api/{$secret}")]);
        try {
            $service->aggregateJoobleApi($this->joobleFeed());
            $this->fail('expected exception');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringContainsString('[REDACTED]', $e->getMessage());
        }
    }

    public function test_b5_regression_internal_hosts_are_never_apply_urls(): void
    {
        $links = app(ApplyLinkExtractor::class);

        foreach (['http://localhost/apply', 'http://127.0.0.1/apply', 'http://10.0.0.5/apply', 'http://192.168.1.1/x', 'http://169.254.169.254/latest', 'http://[::1]/x', 'http://service.internal/apply'] as $url) {
            $this->assertFalse($links->isAllowedApplyUrl($url), $url);
        }
        $this->assertTrue($links->isAllowedApplyUrl('https://careers.example.com/apply/1'));
    }
}
