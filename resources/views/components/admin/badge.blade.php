@props(['variant' => 'neutral', 'dot' => false, 'square' => false])

<span {{ $attributes->class(['badge', "badge-{$variant}", 'badge-dot' => $dot, 'badge-square' => $square]) }}>{{ $slot }}</span>
