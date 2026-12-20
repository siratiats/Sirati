(() => {
    // Hovering or focusing a label row outlines the same label on the phone preview.
    const selectedRow = document.querySelector('[data-label-key].is-selected');
    if (selectedRow && !window.location.hash) selectedRow.scrollIntoView({ block: 'center' });

    const phoneScreen = document.querySelector('[data-phone-screen]');
    if (phoneScreen) {
        const hint = (key, on) => phoneScreen.querySelectorAll('[data-hotspot-key]').forEach((box) => {
            if (box.dataset.hotspotKey === key) box.classList.toggle('is-hinted', on);
        });
        ['mouseover', 'focusin'].forEach((type) => document.addEventListener(type, (event) => {
            const row = event.target.closest?.('[data-label-key]');
            if (row) hint(row.dataset.labelKey, true);
        }));
        ['mouseout', 'focusout'].forEach((type) => document.addEventListener(type, (event) => {
            const row = event.target.closest?.('[data-label-key]');
            if (row && !row.contains(event.relatedTarget)) hint(row.dataset.labelKey, false);
        }));
    }
})();

(() => {
    const screen = document.querySelector('[data-phone-screen]');
    if (!screen) return;

    const checkFit = (patch) => {
        const text = patch.querySelector('.l10n-patch__text');
        const lineHeight = text ? parseFloat(getComputedStyle(text).lineHeight) : 0;
        if (!lineHeight) return;
        const needed = Math.round(text.scrollHeight / lineHeight);
        const over = needed > (parseInt(patch.dataset.lines, 10) || 1);
        const warn = patch.querySelector('.l10n-patch__warn');
        if (warn) warn.hidden = !over;
        patch.classList.toggle('is-overflowing', over);
    };
    const checkAll = () => screen.querySelectorAll('.l10n-patch').forEach(checkFit);
    checkAll();
    document.fonts?.ready.then(checkAll);

    const data = document.querySelector('[data-phone-labels]');
    const liveLang = screen.dataset.liveLang;
    if (!data || !liveLang) return;
    let entries = [];
    try { entries = JSON.parse(data.textContent) || []; } catch (error) { return; }
    const escaping = screen.dataset.icuEscaping === '1';
    const NOTE = screen.dataset.previewNote || 'This label cannot be previewed live.';

    const formatSimple = (message, args) => {
        const chars = Array.from(message);
        const isSpace = (c) => c !== undefined && /\s/u.test(c);
        let out = '';
        let i = 0;
        while (i < chars.length) {
            const c = chars[i];
            if (escaping && c === "'") {
                if (chars[i + 1] === "'") { out += "'"; i += 2; continue; }
                const end = chars.indexOf("'", i + 1);
                if (end === -1) return null;
                out += chars.slice(i + 1, end).join('');
                i = end + 1;
                continue;
            }
            if (c === '}') return null;
            if (c !== '{') { out += c; i++; continue; }
            i++;
            while (isSpace(chars[i])) i++;
            let name = '';
            while (i < chars.length && (/^[A-Za-z_]$/.test(chars[i]) || (name !== '' && /^[0-9]$/.test(chars[i])))) name += chars[i++];
            while (isSpace(chars[i])) i++;
            if (name === '' || chars[i] !== '}') return null;
            if (!Object.prototype.hasOwnProperty.call(args, name)) return null;
            out += String(args[name]);
            i++;
        }
        return out;
    };

    const isBlank = (value) => value === null || value === undefined || /^[\s\u200B-\u200F\u2060\uFEFF]*$/u.test(value);
    const firstHotspot = () => screen.querySelector('[data-hotspot-key]');

    const buildPatch = (entry) => {
        const patch = document.createElement('div');
        patch.className = 'l10n-patch';
        patch.dataset.patchKey = entry.key;
        patch.dataset.patchIndex = entry.index;
        patch.dataset.lines = entry.lines;
        patch.setAttribute('style', entry.css);
        patch.setAttribute('aria-hidden', 'true');
        patch.dir = entry.dir;
        patch.lang = liveLang;
        patch.innerHTML = '<span class="l10n-patch__text"></span><span class="l10n-patch__warn" hidden>Text may not fit</span>';
        return screen.insertBefore(patch, firstHotspot());
    };
    const buildNote = (entry) => {
        const note = document.createElement('div');
        note.className = 'l10n-patch-note';
        note.dataset.noteKey = entry.key;
        note.dataset.noteIndex = entry.index;
        note.setAttribute('style', entry.boxCss);
        note.textContent = NOTE;
        return screen.insertBefore(note, firstHotspot());
    };

    const repaint = (entry, current) => {
        const formatted = current === null ? null : formatSimple(current, entry.args || {});
        let edited = false;
        if (current !== null && formatted !== null && entry.value != null) edited = formatted !== entry.value;
        else if (current !== null && entry.bundled != null) edited = current !== entry.bundled;
        const mode = edited && entry.css ? (formatted !== null ? 'patch' : 'note') : null;

        let patch = screen.querySelector(`[data-patch-index="${entry.index}"]`);
        if (mode === 'patch') {
            patch ??= buildPatch(entry);
            const at = entry.text.indexOf(entry.value);
            patch.querySelector('.l10n-patch__text').textContent = at === -1
                ? formatted
                : entry.text.slice(0, at) + formatted + entry.text.slice(at + entry.value.length);
            checkFit(patch);
        } else {
            patch?.remove();
        }

        const note = screen.querySelector(`[data-note-index="${entry.index}"]`);
        if (mode === 'note') { if (!note) buildNote(entry); } else note?.remove();

        return edited;
    };

    const onChange = (event) => {
        const article = event.target.closest?.('[data-label-key]');
        const input = article?.querySelector('textarea');
        if (!input) return;
        const key = article.dataset.labelKey;
        const own = entries.filter((entry) => entry.key === key);
        if (own.length === 0) return;
        const typed = [input.value, input.dataset.published].find((value) => !isBlank(value));
        let edited = false;
        own.forEach((entry) => {
            const current = typed ?? (isBlank(entry.bundled) ? null : entry.bundled);
            edited = repaint(entry, current) || edited;
        });
        screen.querySelectorAll('[data-hotspot-key]').forEach((box) => {
            if (box.dataset.hotspotKey === key) box.classList.toggle('is-edited', edited);
        });
    };
    document.addEventListener('input', onChange);
    document.addEventListener('l10n:value', onChange);
})();

(() => {
    document.addEventListener('click', (event) => {
        if (event.target.matches('dialog.l10n-modal')) event.target.close();
        document.querySelectorAll('details.l10n-menu[open]').forEach((menu) => {
            if (!menu.contains(event.target)) menu.removeAttribute('open');
        });
    });

    document.querySelectorAll('form[data-autosubmit]').forEach((form) => {
        form.querySelectorAll('[data-autosubmit-field]').forEach((field) => field.addEventListener('change', () => {
            if (field.name === 'lang') form.querySelector('select[name="base"]')?.setAttribute('disabled', 'disabled');
            form.submit();
        }));
    });

    const editor = document.querySelector('[data-labels-editor]');
    if (!editor) return;
    const csrf = editor.dataset.csrf;
    const saveAll = editor.querySelector('[data-save-all]');
    const publishButton = document.querySelector('[data-publish-button]');

    const request = async (url, body) => {
        const response = await fetch(url, {
            method: body._method || 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body),
            credentials: 'same-origin',
        });
        const data = await response.json().catch(() => ({}));
        return { ok: response.ok, status: response.status, data };
    };

    const parts = (article) => ({
        input: article.querySelector('textarea'),
        error: article.querySelector('[data-error]'),
        errorText: article.querySelector('[data-error-text]'),
        status: article.querySelector('[data-status]'),
        chip: article.querySelector('[data-status-chip]'),
        discard: article.querySelector('[data-discard]'),
    });

    const hasDraft = (article) => article.classList.contains('is-draft');

    const escapeRegExp = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const refreshTokens = (article) => {
        const value = parts(article).input.value;
        article.querySelectorAll('[data-placeholder-name]').forEach((token) => {
            const present = new RegExp('\\{\\s*' + escapeRegExp(token.dataset.placeholderName) + '\\s*[,}]', 'u').test(value);
            token.classList.toggle('is-present', present);
            token.classList.toggle('is-missing', !present);
            token.querySelector('.l10n-token__mark').textContent = present ? '✓' : '✕';
            token.querySelector('[data-token-state]').textContent = present ? 'present' : 'missing';
        });
    };

    const showError = (article, messages) => {
        const { error, errorText, input } = parts(article);
        errorText.textContent = (messages || []).join(' ');
        error.hidden = !errorText.textContent;
        if (errorText.textContent) input.setAttribute('aria-invalid', 'true'); else input.removeAttribute('aria-invalid');
    };

    const setStatusChip = (article, status) => {
        const { chip } = parts(article);
        chip.classList.remove('badge-warning', 'badge-danger', 'badge-success');
        chip.classList.add({ draft: 'badge-warning', missing: 'badge-danger', published: 'badge-success' }[status] || 'badge-success');
        chip.textContent = { draft: 'Draft', missing: 'Missing', published: 'Live' }[status] || 'Live';
    };

    const applyRow = (article, row) => {
        const { input, status, discard } = parts(article);
        const shown = row.draft_value ?? row.value ?? '';
        input.value = shown;
        input.dataset.original = shown;
        input.dataset.published = row.value ?? '';
        discard.hidden = !row.has_draft;
        article.classList.toggle('is-draft', row.has_draft);
        article.classList.toggle('is-missing', row.value === null || row.value === '');
        setStatusChip(article, row.status || (row.has_draft ? 'draft' : 'published'));
        status.textContent = row.has_draft ? 'Draft saved' : 'Matches published';
        showError(article, []);
        refreshTokens(article);
        refreshDirty();
        article.dispatchEvent(new CustomEvent('l10n:value', { bubbles: true }));
    };

    const dirtyArticles = () => [...editor.querySelectorAll('[data-label-key]')].filter((article) => {
        const input = article.querySelector('textarea');
        return input.value !== input.dataset.original;
    });

    const refreshDirty = () => {
        const count = dirtyArticles().length;
        saveAll.disabled = count === 0;
        document.querySelectorAll('[data-unsaved-count]').forEach((el) => { el.textContent = count; });
        document.querySelectorAll('[data-unsaved-plural]').forEach((el) => { el.textContent = count === 1 ? '' : 's'; });
    };

    const bumpDraftCount = (delta) => {
        const counters = document.querySelectorAll('[data-draft-count]');
        if (counters.length === 0) return;
        const next = Math.max(0, (parseInt(counters[0].textContent, 10) || 0) + delta);
        counters.forEach((el) => { el.textContent = next; });
        document.querySelectorAll('[data-draft-plural]').forEach((el) => { el.textContent = next === 1 ? '' : 's'; });
        if (publishButton) publishButton.disabled = next === 0;
    };

    editor.querySelectorAll('[data-label-key]').forEach(refreshTokens);

    editor.addEventListener('input', (event) => {
        if (event.target.matches('textarea')) {
            const article = event.target.closest('[data-label-key]');
            parts(article).status.textContent = event.target.value !== event.target.dataset.original ? 'Unsaved' : '';
            refreshTokens(article);
            refreshDirty();
        }
    });

    window.addEventListener('beforeunload', (event) => {
        if (dirtyArticles().length > 0) { event.preventDefault(); event.returnValue = ''; }
    });

    const saveAllChanged = async () => {
        const articles = dirtyArticles();
        if (articles.length === 0) return;
        const values = {};
        articles.forEach((article) => { values[article.dataset.labelKey] = article.querySelector('textarea').value; });
        saveAll.disabled = true;
        try {
            const result = await request(editor.dataset.bulkUrl, { values });
            if (result.ok) {
                articles.forEach((article) => {
                    const hadDraft = hasDraft(article);
                    const row = result.data.data?.[article.dataset.labelKey];
                    if (row) { applyRow(article, row); bumpDraftCount((row.has_draft ? 1 : 0) - (hadDraft ? 1 : 0)); }
                });
                window.adminToast?.(`Saved ${result.data.saved} label(s) as drafts.`);
            } else {
                articles.forEach((article) => showError(article, result.data.errors?.[article.dataset.labelKey] || []));
                window.adminToast?.(result.data.message || 'Nothing was saved.', 'error');
            }
        } catch (_) {
            window.adminToast?.('Network error while saving drafts. Please try again.', 'error');
        } finally {
            refreshDirty();
        }
    };

    editor.addEventListener('click', async (event) => {
        const article = event.target.closest('[data-label-key]');
        if (!article) {
            if (event.target.closest('[data-save-all]')) await saveAllChanged();
            return;
        }
        const key = article.dataset.labelKey;
        const { input, status } = parts(article);

        const chip = event.target.closest('[data-insert-placeholder]');
        if (chip) {
            const text = chip.dataset.insertPlaceholder;
            const start = input.selectionStart ?? input.value.length;
            const end = input.selectionEnd ?? input.value.length;
            input.setRangeText(text, start, end, 'end');
            input.focus();
            input.dispatchEvent(new Event('input', { bubbles: true }));
            return;
        }

        if (event.target.closest('[data-save]')) {
            const hadDraft = hasDraft(article);
            status.textContent = 'Saving…';
            try {
                const result = await request(editor.dataset.updateUrl, { _method: 'PUT', key, value: input.value });
                if (result.ok) {
                    applyRow(article, result.data);
                    bumpDraftCount((result.data.has_draft ? 1 : 0) - (hadDraft ? 1 : 0));
                } else {
                    status.textContent = 'Not saved';
                    showError(article, result.data.errors?.value || result.data.errors?.key || [result.data.message || 'Could not save.']);
                }
            } catch (_) {
                status.textContent = 'Not saved';
                showError(article, ['Network error. Please try again.']);
                window.adminToast?.('Network error while saving draft.', 'error');
            }
            return;
        }

        if (event.target.closest('[data-discard]')) {
            status.textContent = 'Discarding…';
            try {
                const result = await request(editor.dataset.discardUrl, { key });
                if (result.ok && result.data.data) {
                    applyRow(article, result.data.data);
                    const discarded = Number.isFinite(Number(result.data.discarded)) ? Number(result.data.discarded) : 0;
                    if (discarded > 0) bumpDraftCount(-discarded);
                } else {
                    status.textContent = 'Could not discard';
                }
            } catch (_) {
                status.textContent = 'Could not discard';
                window.adminToast?.('Network error while discarding draft.', 'error');
            }
        }
    });
})();
