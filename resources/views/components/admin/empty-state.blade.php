@props(['title', 'description' => null, 'icon' => null])

<div {{ $attributes->class(['empty-state']) }}>
    @if ($icon !== null)
        <div class="empty-state-icon">{{ $icon }}</div>
    @endif
    <h3>{{ $title }}</h3>
    @if ($description !== null)
        <p class="muted">{{ $description }}</p>
    @endif
    {{ $slot }}
</div>
