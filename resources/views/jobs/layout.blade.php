<!DOCTYPE html>
<html lang="{{ ($english ?? false) ? 'en' : 'ar' }}" dir="{{ ($english ?? false) ? 'ltr' : 'rtl' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', ($english ?? false) ? 'Saudi Jobs — Siratie' : 'وظائف السعودية — سيرتي')</title>
    <meta name="description" content="@yield('meta_description', ($english ?? false) ? 'Verified direct Saudi jobs and AI CV tailoring on Siratie.' : 'وظائف سعودية موثوقة بتقديم مباشر وتخصيص السيرة الذاتية بالذكاء الاصطناعي في تطبيق سيرتي.')">
    <meta name="robots" content="{{ ($indexable ?? true) ? 'index, follow' : 'noindex, follow' }}">
    @if(!empty($canonicalUrl))
        <link rel="canonical" href="{{ $canonicalUrl }}">
    @endif
    @if(!empty($iosAppId) && !empty($canonicalUrl))
        <meta name="apple-itunes-app" content="app-id={{ $iosAppId }}, app-argument={{ $canonicalUrl }}">
    @endif
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:site_name" content="{{ ($english ?? false) ? 'Siratie | سيرتي' : 'سيرتي | Siratie' }}">
    <meta property="og:title" content="@yield('og_title', ($english ?? false) ? 'Saudi Jobs — Siratie' : 'وظائف السعودية — سيرتي')">
    <meta property="og:description" content="@yield('og_description', ($english ?? false) ? 'Verified direct Saudi jobs and AI CV tailoring.' : 'فرص عمل مباشرة في السعودية وتخصيص سيرة ذاتية متوافقة مع ATS.')">
    @if(!empty($canonicalUrl))
        <meta property="og:url" content="{{ $canonicalUrl }}">
    @endif
    <meta property="og:image" content="{{ $ogImage ?? (rtrim((string) config('app.public_url', 'https://siratie.com'), '/').'/assets/images/og-siratie-ar.webp') }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="@yield('og_title', ($english ?? false) ? 'Saudi Jobs — Siratie' : 'وظائف السعودية — سيرتي')">
    <meta name="twitter:description" content="@yield('og_description', ($english ?? false) ? 'Verified direct Saudi jobs and AI CV tailoring.' : 'فرص عمل مباشرة في السعودية وتخصيص سيرة ذاتية متوافقة مع ATS.')">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <style>
        @font-face {
            font-family: 'IBM Plex Sans Arabic';
            src: url('/assets/fonts/IBMPlexSansArabic-Regular.ttf') format('truetype');
            font-weight: 400;
            font-display: swap;
        }
        @font-face {
            font-family: 'IBM Plex Sans Arabic';
            src: url('/assets/fonts/IBMPlexSansArabic-SemiBold.ttf') format('truetype');
            font-weight: 600;
            font-display: swap;
        }
        @font-face {
            font-family: 'IBM Plex Sans Arabic';
            src: url('/assets/fonts/IBMPlexSansArabic-Bold.ttf') format('truetype');
            font-weight: 700;
            font-display: swap;
        }
        :root {
            --bg: #F2F2F7;
            --surface: #FFFFFF;
            --ink: #171D1B;
            --ink-muted: #3C4947;
            --brand: #006A60;
            --brand-fill: #007F73;
            --brand-soft: #DDF6F3;
            --amber-soft: #FDE9C7;
            --amber-ink: #8A5612;
            --border: #E5E5EA;
            --radius: 20px;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--ink);
            font-family: 'IBM Plex Sans Arabic', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            line-height: 1.65;
            -webkit-font-smoothing: antialiased;
        }
        a { color: var(--brand); text-decoration: none; }
        a:hover { text-decoration: underline; }
        .app-banner {
            position: sticky;
            top: 0;
            z-index: 40;
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            border-bottom: 1px solid var(--border);
        }
        .app-banner-inner, .container {
            max-width: 860px;
            margin: 0 auto;
            padding: 12px 18px;
        }
        .app-banner-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .brand-row {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
        }
        .brand-badge {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            background: linear-gradient(135deg, #12384F, #0E8F86);
            color: #FFF;
            font-weight: 700;
            font-size: 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .brand-title { font-weight: 700; font-size: 15px; color: var(--ink); }
        .brand-sub { font-size: 12.5px; color: var(--ink-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 44px;
            padding: 10px 18px;
            border-radius: 999px;
            font-weight: 700;
            font-size: 14.5px;
            border: none;
            cursor: pointer;
            transition: transform 0.15s ease, opacity 0.15s ease;
        }
        .btn:active { transform: scale(0.98); }
        .btn-primary { background: var(--brand-fill); color: #FFFFFF; }
        .btn-primary:hover { text-decoration: none; opacity: 0.94; }
        .btn-soft { background: var(--brand-soft); color: var(--brand); }
        .btn-soft:hover { text-decoration: none; background: #cdeee9; }
        .btn-outline { background: var(--surface); color: var(--ink); border: 1px solid #C8D4D0; }
        .btn-sm { min-height: 36px; padding: 6px 14px; font-size: 13px; flex-shrink: 0; }
        .card {
            background: var(--surface);
            border-radius: var(--radius);
            border: 1px solid var(--border);
            padding: 22px;
            margin-bottom: 16px;
        }
        .chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 12px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 600;
            background: var(--brand-soft);
            color: var(--brand);
        }
        .chip-amber { background: var(--amber-soft); color: var(--amber-ink); }
        .meta-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 10px;
            margin-top: 16px;
        }
        .meta-item {
            background: var(--bg);
            border-radius: 12px;
            padding: 10px 14px;
            font-size: 14px;
        }
        .meta-label { display: block; font-size: 12px; color: var(--ink-muted); }
        .meta-val { font-weight: 600; color: var(--ink); }
        .cta-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 18px;
        }
        .cta-row .btn { flex: 1 1 220px; }
        .prose h2 {
            font-size: 17px;
            margin: 18px 0 8px;
            color: var(--ink);
            font-weight: 700;
        }
        .prose h2:first-child { margin-top: 0; }
        .prose p { margin: 0 0 12px; color: var(--ink); }
        .prose ul { margin: 0 0 14px; padding-inline-start: 22px; }
        .prose li { margin-bottom: 6px; color: var(--ink); }
        .job-list-item {
            display: block;
            padding: 16px 18px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 16px;
            margin-bottom: 10px;
            color: var(--ink);
        }
        .job-list-item:hover { text-decoration: none; border-color: var(--brand-fill); }
        footer {
            max-width: 860px;
            margin: 24px auto 40px;
            padding: 0 18px;
            font-size: 13px;
            color: var(--ink-muted);
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 10px;
        }
    </style>
    @stack('head')
</head>
<body>
    <header class="app-banner">
        <div class="app-banner-inner">
            <a href="/jobs" class="brand-row" style="text-decoration:none;">
                <span class="brand-badge">س</span>
                <div style="min-width:0;">
                    <div class="brand-title">{{ ($english ?? false) ? 'Siratie (سيرتي)' : 'سيرتي — Siratie' }}</div>
                    <div class="brand-sub">{{ ($english ?? false) ? 'AI CV Builder, ATS Scan & Direct Saudi Jobs' : 'وظائف سعودية مباشرة + تخصيص السيرة بالذكاء الاصطناعي' }}</div>
                </div>
            </a>
            <a href="{{ $storeUrl ?? 'https://siratie.com/' }}" class="btn btn-primary btn-sm">
                {{ ($english ?? false) ? 'Get the App' : 'حمّل التطبيق' }}
            </a>
        </div>
    </header>

    <main class="container">
        @yield('content')
    </main>

    <footer>
        <div>© {{ date('Y') }} Siratie (سيرتي) · <a href="/">{{ ($english ?? false) ? 'Home' : 'الرئيسية' }}</a> · <a href="/jobs">{{ ($english ?? false) ? 'All Jobs' : 'كل الوظائف' }}</a></div>
        <div>
            <a href="/privacy/">{{ ($english ?? false) ? 'Privacy' : 'الخصوصية' }}</a> ·
            <a href="/terms/">{{ ($english ?? false) ? 'Terms' : 'الشروط' }}</a> ·
            <a href="/#footer">{{ ($english ?? false) ? 'Report / Employer Removal' : 'إبلاغ أو طلب إزالة وظيفة' }}</a>
        </div>
    </footer>
    <script>
        document.querySelectorAll('[data-app-open][data-scheme]').forEach((link) => {
            link.addEventListener('click', (event) => {
                const scheme = link.getAttribute('data-scheme') || '';
                const fallback = link.getAttribute('href') || '';
                if (!scheme.startsWith('sirati://') || !fallback) return;
                event.preventDefault();
                let leftPage = false;
                const onLeave = () => { leftPage = true; };
                const timer = window.setTimeout(() => {
                    window.removeEventListener('pagehide', onLeave);
                    document.removeEventListener('visibilitychange', onVis);
                    if (!leftPage && !document.hidden) {
                        window.location.href = fallback;
                    }
                }, 900);
                const onVis = () => {
                    if (document.hidden) {
                        leftPage = true;
                        window.clearTimeout(timer);
                    }
                };
                window.addEventListener('pagehide', onLeave, { once: true });
                document.addEventListener('visibilitychange', onVis);
                window.location.href = scheme;
            });
        });
    </script>
    @stack('scripts')
</body>
</html>
