document.querySelectorAll('[data-loading-form]').forEach((form) => {
    form.addEventListener('submit', () => {
        const button = form.querySelector('[data-loading-button]');
        const label = form.querySelector('[data-loading-label]');
        let seconds = 0;

        if (!button || !label) return;

        button.disabled = true;
        button.classList.add('button-loading');
        const render = () => {
            const loadingText = document.body.classList.contains('admin-body') ? 'Working' : 'جاري التنفيذ… / Working';
            label.textContent = `${loadingText}… ${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
            seconds += 1;
        };
        render();
        window.setInterval(render, 1000);
    });
});

document.querySelectorAll('[data-toast]').forEach((toast) => {
    window.setTimeout(() => toast.remove(), 6000);
});

const adminToast = (m, t = 'success') => {
    const s = document.querySelector('.toast-stack') || document.body.appendChild(Object.assign(document.createElement('div'), { className: 'toast-stack' }));
    const n = document.createElement('section');
    n.className = 'toast toast-' + t;
    const p = document.createElement('p');
    p.textContent = m;
    n.appendChild(p);
    s.appendChild(n);
    setTimeout(() => n.remove(), 6000);
};

document.querySelectorAll('[data-ajax-form]').forEach((f) => f.addEventListener('submit', async (e) => {
    e.preventDefault();
    const b = f.querySelector('button[type="submit"]');
    if (b) b.disabled = true;
    try {
        const r = await fetch(f.action, { method: f.method, body: new FormData(f), headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        const p = await r.json().catch(() => ({}));
        if (!r.ok) {
            adminToast(p.message || 'Request failed', 'error');
            return;
        }
        document.querySelector(f.dataset.ajaxTarget)?.insertAdjacentHTML(f.dataset.ajaxPrepend === 'false' ? 'beforeend' : 'afterbegin', p.row_html || '');
        document.querySelector(f.dataset.ajaxDialogTarget)?.insertAdjacentHTML('beforeend', p.dialog_html || '');
        document.querySelector(f.dataset.ajaxEmptyTarget)?.remove();
        adminToast(p.message || 'Saved');
        f.reset();
        f.closest('dialog')?.close();
    } finally {
        if (b) b.disabled = false;
    }
}));

document.querySelector('[data-admin-menu-toggle]')?.addEventListener('click', () => {
    document.body.classList.toggle('admin-menu-open');
    document.querySelector('[data-admin-menu-toggle]')?.setAttribute('aria-expanded', document.body.classList.contains('admin-menu-open') ? 'true' : 'false');
});
document.querySelectorAll('[data-admin-menu-close], .admin-side-nav a').forEach((x) => x.addEventListener('click', () => {
    document.body.classList.remove('admin-menu-open');
    document.querySelector('[data-admin-menu-toggle]')?.setAttribute('aria-expanded', 'false');
}));

document.querySelectorAll('[data-check-all]').forEach((checkbox) => {
    checkbox.addEventListener('change', () => {
        document.querySelectorAll(checkbox.dataset.checkAll).forEach((item) => {
            item.checked = checkbox.checked;
        });
    });
});
