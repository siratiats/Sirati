<!doctype html>
<html lang="@yield('html_lang', 'en')" dir="@yield('html_dir', 'ltr')">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Siratie Admin')</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600&family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap">
    @php($adminCss = public_path('css/admin.css'))
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}?v={{ file_exists($adminCss) ? filemtime($adminCss) : '1' }}">
</head>
<body class="@yield('body_class', 'admin-body')">
    @yield('content')

    @php($adminJs = public_path('js/admin.js'))
    <script defer src="{{ asset('js/admin.js') }}?v={{ file_exists($adminJs) ? filemtime($adminJs) : '1' }}"></script>
    @stack('admin_scripts')
</body>
</html>
