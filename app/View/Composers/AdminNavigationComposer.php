<?php

namespace App\View\Composers;

use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class AdminNavigationComposer
{
    public function compose(View $view): void
    {
        $rawGroups = [
            'Monitor' => [
                ['key' => 'overview', 'route' => 'admin.index', 'label' => 'Overview', 'icon' => 'overview'],
                ['key' => 'health', 'route' => 'admin.health.index', 'label' => 'System health', 'icon' => 'health'],
                ['key' => 'users', 'route' => 'admin.users.index', 'label' => 'Users', 'icon' => 'users'],
            ],
            'Content' => [
                ['key' => 'templates', 'route' => 'admin.cv-templates.index', 'label' => 'CV templates', 'icon' => 'file'],
                ['key' => 'education', 'route' => 'admin.education.index', 'label' => 'Education', 'icon' => 'education'],
                ['key' => 'jobs', 'route' => 'admin.jobs.index', 'label' => 'Jobs', 'icon' => 'briefcase'],
                ['key' => 'notifications', 'route' => 'admin.notifications.index', 'label' => 'Notifications', 'icon' => 'bell'],
            ],
            'Localization' => [
                ['key' => 'languages', 'route' => 'admin.languages.index', 'label' => 'Languages', 'icon' => 'languages'],
                ['key' => 'labels', 'route' => 'admin.labels.index', 'label' => 'Labels', 'icon' => 'tag'],
            ],
            'Growth' => [
                ['key' => 'leads', 'route' => 'admin.leads.index', 'label' => 'Leads', 'icon' => 'funnel'],
                ['key' => 'education-waitlist', 'route' => 'admin.education-waitlist.index', 'label' => 'Education waitlist', 'icon' => 'clipboard'],
                ['key' => 'analyses', 'route' => 'admin.analyses.index', 'label' => 'CV analyses', 'icon' => 'bar-chart'],
                ['key' => 'generated-cvs', 'route' => 'admin.generated-cvs.index', 'label' => 'Generated CVs', 'icon' => 'sparkles'],
            ],
        ];

        $adminNavGroups = array_filter(array_map(
            static fn (array $items): array => array_values(array_filter($items, static fn (array $item): bool => Route::has($item['route']))),
            $rawGroups,
        ));

        $adminBottomNavItems = array_values(array_filter([
            ['key' => 'overview', 'route' => 'admin.index', 'label' => 'Overview', 'icon' => 'overview'],
            ['key' => 'jobs', 'route' => 'admin.jobs.index', 'label' => 'Jobs', 'icon' => 'briefcase'],
            ['key' => 'users', 'route' => 'admin.users.index', 'label' => 'Users', 'icon' => 'users'],
            ['key' => 'education-waitlist', 'route' => 'admin.education-waitlist.index', 'label' => 'Waitlist', 'icon' => 'clipboard'],
            ['key' => 'health', 'route' => 'admin.health.index', 'label' => 'Health', 'icon' => 'health'],
        ], static fn (array $item): bool => Route::has($item['route'])));

        $adminQuickRanges = Route::has('admin.index') ? [
            ['label' => 'Overview: Today', 'url' => route('admin.index', ['range' => 'today']), 'keywords' => 'today range overview date'],
            ['label' => 'Overview: Last 7 days', 'url' => route('admin.index', ['range' => '7d']), 'keywords' => '7d 7 days week range overview date'],
            ['label' => 'Overview: Last 30 days', 'url' => route('admin.index', ['range' => '30d']), 'keywords' => '30d 30 days month range overview date'],
        ] : [];

        $environment = (string) app()->environment();
        $environmentClass = in_array($environment, ['production', 'staging', 'local', 'testing'], true)
            ? 'env-'.$environment
            : 'env-other';

        $adminUser = auth()->user();
        $initials = collect(preg_split('/\s+/', trim((string) ($adminUser?->name ?: $adminUser?->email ?: 'Admin'))))
            ->filter()
            ->take(2)
            ->map(static fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))
            ->implode('');

        $publicHost = parse_url((string) config('app.public_url'), PHP_URL_HOST) ?: 'siratie.com';

        $view->with([
            'adminNavGroups' => $adminNavGroups,
            'adminBottomNavItems' => $adminBottomNavItems,
            'adminQuickRanges' => $adminQuickRanges,
            'environment' => $environment,
            'environmentClass' => $environmentClass,
            'adminUser' => $adminUser,
            'initials' => $initials,
            'publicHost' => $publicHost,
        ]);
    }
}
