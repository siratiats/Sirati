@props(['id', 'title', 'subtitle' => null, 'closeLabel' => 'Close'])

<dialog {{ $attributes->merge(['class' => 'admin-drawer', 'id' => $id]) }}>
    <div class="drawer-body">
        <div class="drawer-header">
            <div>
                <h3>{{ $title }}</h3>
                @if ($subtitle !== null)
                    <p class="muted">{{ $subtitle }}</p>
                @endif
            </div>
            <button class="drawer-close" type="button" data-close-dialog>{{ $closeLabel }}</button>
        </div>
        {{ $slot }}
    </div>
</dialog>
