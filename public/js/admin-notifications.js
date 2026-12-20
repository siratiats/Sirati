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
    const citySelect = form.querySelector('[data-target-city]');
    const langSelect = form.querySelector('[data-target-language]');
    const segmentSelect = form.querySelector('[data-target-segment]');

    function syncAudience() {
        if (!emailsField || !audienceSelect) return;
        emailsField.style.display = audienceSelect.value === 'emails' ? '' : 'none';
    }

    function syncAction() {
        if (!actionSelect || !urlField || !urlInput || !urlHint) return;
        const v = actionSelect.value;
        const show = v === 'screen' || v === 'url';
        urlField.style.display = show ? '' : 'none';
        urlInput.required = show;
        if (v === 'url') {
            urlInput.placeholder = 'https://example.com/page';
            urlHint.textContent = 'Full web link (opens in the browser).';
        } else {
            urlInput.placeholder = 'analysis/15';
            const code = document.createElement('code');
            code.textContent = 'analysis/15';
            urlHint.replaceChildren(document.createTextNode('Screen route like '), code, document.createTextNode('.'));
        }
    }

    let previewTimer = null;
    let previewController = null;
    let previewSeq = 0;

    function refreshPreview() {
        if (!countEl || !countUrl || !audienceSelect) return;
        if (previewController) {
            previewController.abort();
        }
        const controller = new AbortController();
        previewController = controller;
        const seq = ++previewSeq;

        countEl.textContent = '…';
        const body = new URLSearchParams();
        body.set('_token', token ? token.value : '');
        body.set('audience', audienceSelect.value);
        body.set('emails', emailsInput ? emailsInput.value : '');
        body.set('job_title_category', categorySelect ? categorySelect.value : '');
        if (citySelect && citySelect.value) body.set('target_city', citySelect.value);
        if (langSelect && langSelect.value) body.set('target_language', langSelect.value);
        if (segmentSelect && segmentSelect.value) body.set('target_segment', segmentSelect.value);
        if (jobTitleSelect) {
            Array.prototype.forEach.call(jobTitleSelect.selectedOptions, (opt) => {
                body.append('job_title_ids[]', opt.value);
            });
        }
        const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        if (token && token.value) {
            headers['X-CSRF-TOKEN'] = token.value;
        }
        fetch(countUrl, {
            method: 'POST',
            headers,
            body,
            signal: controller.signal,
        })
            .then((r) => {
                if (!r.ok) {
                    throw new Error(`Recipient preview failed with status ${r.status}`);
                }
                return r.json();
            })
            .then((p) => {
                if (seq !== previewSeq) return;
                countEl.textContent = (p && typeof p.count === 'number') ? p.count : '—';
            })
            .catch((err) => {
                if (err && err.name === 'AbortError') return;
                if (seq !== previewSeq) return;
                countEl.textContent = '—';
            })
            .finally(() => {
                if (previewController === controller) {
                    previewController = null;
                }
            });
    }

    function queuePreview() {
        clearTimeout(previewTimer);
        previewTimer = setTimeout(refreshPreview, 350);
    }

    if (audienceSelect) audienceSelect.addEventListener('change', () => { syncAudience(); queuePreview(); });
    if (emailsInput) emailsInput.addEventListener('input', queuePreview);
    if (jobTitleSelect) jobTitleSelect.addEventListener('change', queuePreview);
    if (categorySelect) categorySelect.addEventListener('change', queuePreview);
    if (citySelect) citySelect.addEventListener('change', queuePreview);
    if (langSelect) langSelect.addEventListener('change', queuePreview);
    if (segmentSelect) segmentSelect.addEventListener('change', queuePreview);
    if (actionSelect) actionSelect.addEventListener('change', syncAction);

    syncAudience();
    syncAction();
    refreshPreview();
})();
