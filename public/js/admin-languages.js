(() => {
    document.addEventListener('click', (event) => {
        if (event.target.matches('dialog.l10n-drawer')) event.target.close();
        document.querySelectorAll('details.l10n-menu[open]').forEach((menu) => {
            if (!menu.contains(event.target)) menu.removeAttribute('open');
        });
    });

    const filter = document.querySelector('[data-language-filter]');
    const empty = document.querySelector('[data-filter-empty]');
    filter?.addEventListener('click', (event) => {
        const button = event.target.closest('[data-filter-value]');
        if (!button) return;
        filter.querySelectorAll('[data-filter-value]').forEach((b) => b.setAttribute('aria-pressed', b === button ? 'true' : 'false'));
        let shown = 0;
        document.querySelectorAll('.i18n-language-row').forEach((row) => {
            const value = button.dataset.filterValue;
            const visible = value === 'all' || (value === 'enabled' && row.dataset.enabled === '1') || (value === 'drafts' && Number(row.dataset.drafts) > 0);
            row.hidden = !visible;
            if (visible) shown += 1;
        });
        if (empty) empty.hidden = shown > 0;
    });
})();
