(() => {
    const form = document.getElementById('notification-compose-form');
    if (!form) return;

    const countUrl = form.dataset.countUrl;
    const audienceSelect = form.querySelector('[data-audience-select]');
    const emailsField = form.querySelector('[data-audience-emails]');
    const emailsInput = emailsField ? emailsField.querySelector('textarea') : null;
    const actionSelect = form.querySelector('[data-action-type-select]');
    const urlField = form.querySelector('[data-action-url-field]');
    const urlInput = form.querySelector('[data-action-url-input]');
    const urlHint = form.querySelector('[data-action-url-hint]');
    const countEl = form.querySelector('[data-recipient-count]');
    const token = form.querySelector('input[name="_token"]');
    const jobTitleSelect = form.querySelector('[data-job-title-ids]');
    const categorySelect = form.querySelector('[data-job-title-category]');

    function syncAudience() {
        emailsField.style.display = audienceSelect.value === 'emails' ? '' : 'none';
    }

    function syncAction() {
        const v = actionSelect.value;
        const show = v === 'screen' || v === 'url';
        urlField.style.display = show ? '' : 'none';
        urlInput.required = show;
        if (v === 'url') {
            urlInput.placeholder = 'https://example.com/page';
            urlHint.textContent = 'Full web link (opens in the browser).';
        } else {
            urlInput.placeholder = 'analysis/15';
            urlHint.innerHTML = 'Screen route like <code>analysis/15</code>.';
        }
    }

    let previewTimer = null;
    function refreshPreview() {
        if (!countEl || !countUrl) return;
        countEl.textContent = '…';
        const body = new URLSearchParams();
        body.set('_token', token ? token.value : '');
        body.set('audience', audienceSelect.value);
        body.set('emails', emailsInput ? emailsInput.value : '');
        body.set('job_title_category', categorySelect ? categorySelect.value : '');
        if (jobTitleSelect) {
            Array.prototype.forEach.call(jobTitleSelect.selectedOptions, (opt) => {
                body.append('job_title_ids[]', opt.value);
            });
        }
        fetch(countUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body,
        })
            .then((r) => r.json())
            .then((p) => { countEl.textContent = (p && typeof p.count === 'number') ? p.count : '—'; })
            .catch(() => { countEl.textContent = '—'; });
    }

    function queuePreview() {
        clearTimeout(previewTimer);
        previewTimer = setTimeout(refreshPreview, 350);
    }

    audienceSelect.addEventListener('change', () => { syncAudience(); queuePreview(); });
    if (emailsInput) emailsInput.addEventListener('input', queuePreview);
    if (jobTitleSelect) jobTitleSelect.addEventListener('change', queuePreview);
    if (categorySelect) categorySelect.addEventListener('change', queuePreview);
    actionSelect.addEventListener('change', syncAction);

    syncAudience();
    syncAction();
    refreshPreview();
})();
