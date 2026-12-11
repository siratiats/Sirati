@extends('layouts.admin')

@section('html_lang', 'en')
@section('html_dir', 'ltr')
@section('title', trim($__env->yieldContent('admin_title', 'Admin')).' | Siratie Admin')
@section('body_class', 'admin-body')

@section('content')
    @php($activeAdminPage = trim($__env->yieldContent('admin_active', 'overview')))

    <div class="admin-shell">
        <button class="admin-backdrop" type="button" data-admin-menu-close aria-label="Close navigation"></button>

        <aside class="admin-sidebar" id="admin-sidebar" aria-label="Admin navigation">
            <a class="admin-brand" href="{{ route('admin.index') }}">
                <span class="admin-brand-mark">@include('admin.partials.icon', ['name' => 'logo'])</span>
                <span>
                    <strong>Siratie Admin</strong>
                    <small>Application management</small>
                </span>
            </a>

            <nav class="admin-nav" aria-label="Admin sections">
                @foreach ($adminNavGroups as $group => $items)
                    <div class="admin-nav-group">
                        <h2>{{ $group }}</h2>
                        <ul>
                            @foreach ($items as $item)
                                <li>
                                    <a href="{{ route($item['route']) }}" @if ($activeAdminPage === $item['key']) aria-current="page" @endif>
                                        @include('admin.partials.icon', ['name' => $item['icon']])
                                        <span>{{ $item['label'] }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </nav>

            <div class="admin-sidebar-footer">
                <a href="{{ route('landing') }}" target="_blank" rel="noopener">
                    <span>@include('admin.partials.icon', ['name' => 'external']) View site</span>
                    <small>{{ $publicHost }}</small>
                </a>
                <form method="POST" action="{{ route('admin.logout') }}">
                    @csrf
                    <button type="submit"><span>@include('admin.partials.icon', ['name' => 'logout']) Logout</span></button>
                </form>
            </div>
        </aside>

        <div class="admin-main">
            <header class="admin-topbar">
                <div class="admin-topbar-title">
                    <button class="icon-button admin-menu-button" type="button" data-admin-menu-toggle aria-controls="admin-sidebar" aria-expanded="false" aria-label="Open navigation">
                        @include('admin.partials.icon', ['name' => 'menu', 'class' => 'icon-lg'])
                    </button>
                    <h1>@hasSection('admin_heading') @yield('admin_heading') @else @yield('admin_title', 'Admin') @endif</h1>
                    @hasSection('admin_eyebrow')
                        <span class="admin-crumb-sep" aria-hidden="true">/</span>
                        <span class="admin-crumb">@yield('admin_eyebrow')</span>
                    @endif
                    <span class="env-badge {{ $environmentClass }}" title="Application environment">
                        @if ($environment === 'production')
                            <span class="live-dot" aria-hidden="true"></span>
                        @endif
                        {{ ucfirst($environment) }}
                    </span>
                </div>
                <div class="admin-topbar-tools">
                    <button class="cmd-trigger" type="button" data-cmd-open aria-label="Open command palette (Ctrl+K)" aria-haspopup="dialog" aria-controls="admin-command-palette">
                        @include('admin.partials.icon', ['name' => 'search', 'class' => 'icon-sm'])
                        <span class="cmd-trigger-label">Search…</span>
                        <kbd class="cmd-kbd">⌘K</kbd>
                    </button>
                    @yield('admin_toolbar')
                    @hasSection('admin_actions')
                        @yield('admin_actions')
                    @endif
                    <span class="vr" aria-hidden="true"></span>
                    <span class="admin-avatar" title="{{ $adminUser?->email }}">{{ $initials ?: 'SA' }}</span>
                </div>
            </header>

            @if (session('status') || session('error') || session('jobs_import_error'))
                <div class="toast-stack" aria-live="polite">
                    @if (session('status'))
                        <section class="toast toast-success" data-toast><p>{{ session('status') }}</p></section>
                    @endif
                    @if (session('error'))
                        <section class="toast toast-error" data-toast role="alert"><p>{{ session('error') }}</p></section>
                    @endif
                    @if (session('jobs_import_error'))
                        <section class="toast toast-error" data-toast role="alert"><p>{{ session('jobs_import_error') }}</p></section>
                    @endif
                </div>
            @endif

            <main class="admin-content" id="admin-content">
                @if ($errors->any())
                    <section class="flash-panel" role="alert">
                        <h3>Validation error</h3>
                        <p>{{ $errors->first() }}</p>
                    </section>
                @endif

                @if (session('jobs_import_errors') && count(session('jobs_import_errors')) > 0)
                    <section class="flash-panel">
                        <h3>Job Import Warnings</h3>
                        <ul>
                            @foreach (session('jobs_import_errors') as $error)
                                <li>Row {{ $error['row'] ?? '?' }}: {{ $error['message'] ?? '' }}</li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @hasSection('admin_description')
                    <div class="admin-intro"><p>@yield('admin_description')</p></div>
                @endif

                @yield('admin_content')
            </main>
        </div>

        @if (count($adminBottomNavItems) > 0)
            <nav class="admin-bottom-nav" aria-label="Quick navigation">
                @foreach ($adminBottomNavItems as $item)
                    <a href="{{ route($item['route']) }}" @if ($activeAdminPage === $item['key']) aria-current="page" @endif>
                        @include('admin.partials.icon', ['name' => $item['icon']])
                        <span>{{ $item['label'] }}</span>
                    </a>
                @endforeach
            </nav>
        @endif
    </div>

    <dialog class="admin-drawer admin-cmd-dialog" id="admin-command-palette" closedby="any" aria-label="Command palette">
        <div class="cmd-head">
            @include('admin.partials.icon', ['name' => 'search', 'class' => 'icon-sm'])
            <input
                type="search"
                class="cmd-input"
                id="admin-cmd-input"
                role="combobox"
                aria-expanded="true"
                aria-autocomplete="list"
                aria-controls="admin-cmd-list"
                aria-activedescendant=""
                placeholder="Jump to page, switch range, or run action…"
                autocomplete="off"
                aria-label="Search commands"
            >
            <button class="drawer-close" type="button" data-cmd-close aria-label="Close command palette">Close</button>
        </div>
        @php($cmdOptIndex = 0)
        <div class="cmd-list" role="listbox" id="admin-cmd-list">
            @foreach ($adminNavGroups as $group => $items)
                @foreach ($items as $item)
                    <a
                        id="cmd-opt-{{ $cmdOptIndex++ }}"
                        class="cmd-item"
                        role="option"
                        aria-selected="false"
                        href="{{ route($item['route']) }}"
                        data-cmd-keywords="{{ strtolower($item['label'].' '.$group.' '.$item['key']) }}"
                    >
                        @include('admin.partials.icon', ['name' => $item['icon'], 'class' => 'icon-sm'])
                        <span>{{ $item['label'] }}</span>
                        <span class="cmd-item-group">{{ $group }}</span>
                    </a>
                @endforeach
            @endforeach
            @foreach ($adminQuickRanges as $quickRange)
                <a
                    id="cmd-opt-{{ $cmdOptIndex++ }}"
                    class="cmd-item"
                    role="option"
                    aria-selected="false"
                    href="{{ $quickRange['url'] }}"
                    data-cmd-keywords="{{ $quickRange['keywords'] }}"
                >
                    @include('admin.partials.icon', ['name' => 'calendar', 'class' => 'icon-sm'])
                    <span>{{ $quickRange['label'] }}</span>
                    <span class="cmd-item-group">Date range</span>
                </a>
            @endforeach
        </div>
        <p class="cmd-empty" hidden>No matching commands.</p>
    </dialog>

    <dialog class="admin-drawer admin-confirm-dialog" id="admin-confirm-dialog" closedby="any" aria-labelledby="admin-confirm-title" aria-describedby="admin-confirm-message">
        <div class="drawer-body">
            <div class="drawer-header">
                <div>
                    <h2 id="admin-confirm-title">Confirm action</h2>
                    <p class="muted" id="admin-confirm-message"></p>
                </div>
                <button class="drawer-close" type="button" data-confirm-cancel aria-label="Close confirmation">Close</button>
            </div>
            <div class="confirm-dialog-actions">
                <button class="button button-secondary" type="button" data-confirm-cancel>Cancel</button>
                <button class="button button-danger" type="button" data-confirm-accept>Confirm</button>
            </div>
        </div>
    </dialog>
@endsection
