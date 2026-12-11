<!DOCTYPE html>
<html lang="@yield('html_lang', 'ar')" dir="@yield('html_dir', 'rtl')">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Siratie')</title>
    @php($siratiCss = public_path('css/sirati.css'))
    <link rel="stylesheet" href="{{ asset('css/sirati.css') }}?v={{ file_exists($siratiCss) ? filemtime($siratiCss) : '1' }}">
</head>
<body class="@yield('body_class')">
    <main class="page @yield('page_class')">
        @hasSection('hide_nav')
        @else
        <nav class="nav">
            <a class="brand" href="{{ route('landing') }}">
                <span class="mark" aria-hidden="true">
                    <svg viewBox="0 0 100 100" role="img" focusable="false">
                        <path d="M22 55 C26 64 34 73 41 73 C47 73 51 66 56 58 C63 47 69 36 75 27"></path>
                        <circle cx="78" cy="23" r="6"></circle>
                    </svg>
                </span>
                <span>Siratie</span>
            </a>
            <div class="links">
                <a href="{{ route('landing') }}">الرئيسية</a>
                <a href="{{ route('analyses.create') }}">فحص السيرة</a>
                <a href="{{ route('generated-cvs.create') }}">إنشاء سيرة متوافقة مع ATS</a>
                <a href="{{ route('admin.index') }}">لوحة الإدارة</a>
                @auth
                    <form method="POST" action="{{ route('admin.logout') }}" style="display: inline;">
                        @csrf
                        <button class="button button-secondary" type="submit" style="padding: 8px 12px; border-radius: 999px; font-size: 14px;">خروج</button>
                    </form>
                @endauth
            </div>
        </nav>
        @endif

        @yield('content')
    </main>
    @php($siratiJs = public_path('js/sirati.js'))
    <script defer src="{{ asset('js/sirati.js') }}?v={{ file_exists($siratiJs) ? filemtime($siratiJs) : '1' }}"></script>
</body>
</html>


