(() => {
    const body = document.body;
    const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const numFmt = new Intl.NumberFormat('en-US');

    // Mobile sidebar drawer toggle
    const toggle = document.querySelector('[data-admin-menu-toggle]');
    const setMenu = (open) => {
        body.classList.toggle('admin-menu-open', open);
        toggle?.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    toggle?.addEventListener('click', () => setMenu(!body.classList.contains('admin-menu-open')));
    document.querySelectorAll('[data-admin-menu-close], .admin-nav a').forEach((el) => el.addEventListener('click', () => setMenu(false)));
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') setMenu(false); });

    // Delegated declarative dialog open/close triggers (CSP-safe replacement for inline onclick)
    const isBackdropClick = (dialog, event) => {
        if (event.target !== dialog) return false;
        const rect = dialog.getBoundingClientRect();
        return event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom;
    };

    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-open-dialog]');
        if (opener) {
            opener.closest('details')?.removeAttribute('open');
            const target = document.getElementById(opener.dataset.openDialog || '');
            if (target && typeof target.showModal === 'function' && !target.open) target.showModal();
            return;
        }
        const closer = event.target.closest('[data-close-dialog]');
        if (closer) {
            const id = closer.dataset.closeDialog;
            const target = id ? document.getElementById(id) : closer.closest('dialog');
            if (target && target.open) target.close();
            return;
        }
        if (event.target instanceof HTMLDialogElement && event.target.classList.contains('admin-drawer') && !event.target.classList.contains('admin-confirm-dialog') && !event.target.classList.contains('admin-cmd-dialog') && isBackdropClick(event.target, event)) {
            event.target.close();
        }
    });
    document.querySelectorAll('dialog[data-open-on-load]').forEach((dialog) => {
        if (typeof dialog.showModal === 'function' && !dialog.open) dialog.showModal();
    });

    // Toast choreography with pause-on-hover/focus and smooth exit
    const scheduleToastDismiss = (toast, duration = 6000) => {
        let remaining = duration;
        let startedAt = Date.now();
        let timer = null;
        let hovered = false;
        let focused = false;
        const dismiss = () => {
            if (!toast.isConnected) return;
            if (reducedMotion) {
                toast.remove();
                return;
            }
            toast.classList.add('toast-leaving');
            setTimeout(() => toast.remove(), 230);
        };
        const start = () => {
            if (timer || hovered || focused) return;
            startedAt = Date.now();
            timer = setTimeout(dismiss, Math.max(250, remaining));
        };
        const pause = () => {
            if (!timer) return;
            clearTimeout(timer);
            timer = null;
            remaining -= Date.now() - startedAt;
        };
        toast.addEventListener('mouseenter', () => { hovered = true; pause(); });
        toast.addEventListener('mouseleave', () => { hovered = false; start(); });
        toast.addEventListener('focusin', () => { focused = true; pause(); });
        toast.addEventListener('focusout', () => { focused = false; start(); });
        start();
    };

    window.adminToast = (message, type = 'success') => {
        let stack = document.querySelector('.toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'toast-stack';
            stack.setAttribute('aria-live', 'polite');
            body.appendChild(stack);
        }
        const toast = document.createElement('section');
        toast.className = 'toast toast-' + type;
        const text = document.createElement('p');
        text.textContent = message;
        toast.appendChild(text);
        stack.appendChild(toast);
        scheduleToastDismiss(toast, 6000);
    };
    document.querySelectorAll('[data-toast]').forEach((toast) => scheduleToastDismiss(toast, 6000));

    // Loading forms
    document.querySelectorAll('[data-loading-form]').forEach((form) => {
        let timer = null;
        let activeButton = null;
        let activeLabel = null;
        let originalText = '';
        let submitting = false;

        const reset = () => {
            if (timer !== null) {
                clearInterval(timer);
                timer = null;
            }
            if (activeButton) {
                activeButton.disabled = false;
                activeButton.classList.remove('button-loading');
            }
            if (activeLabel) {
                activeLabel.textContent = originalText;
            }
            activeButton = null;
            activeLabel = null;
            originalText = '';
            submitting = false;
        };

        form.addEventListener('submit', (event) => {
            if (submitting) {
                event.preventDefault();
                return;
            }

            const submitter = event.submitter instanceof HTMLButtonElement || event.submitter instanceof HTMLInputElement
                ? event.submitter
                : null;
            const button = submitter || form.querySelector('[data-loading-button]');
            if (!button) return;

            const label = button.querySelector('[data-loading-label]')
                || (button.hasAttribute('data-loading-button') ? form.querySelector('[data-loading-label]') : null)
                || (button instanceof HTMLButtonElement ? button : null);

            // Defer disabling until after submit listeners (including data-confirm) run and form data is serialized.
            setTimeout(() => {
                if (event.defaultPrevented) {
                    submitting = false;
                    return;
                }
                reset();
                submitting = true;
                activeButton = button;
                activeLabel = label;
                originalText = label ? label.textContent : '';
                button.disabled = true;
                button.classList.add('button-loading');
                if (label) {
                    let seconds = 0;
                    const render = () => {
                        label.textContent = `Working… ${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
                        seconds += 1;
                    };
                    render();
                    timer = setInterval(render, 1000);
                }
            }, 0);
        });

        window.addEventListener('pageshow', reset);
    });

    // AJAX drawer forms
    const clearAjaxFieldErrors = (form) => {
        form.querySelectorAll('[data-ajax-field-error]').forEach((el) => el.remove());
        form.querySelectorAll('[data-ajax-invalid]').forEach((el) => {
            el.removeAttribute('aria-invalid');
            el.removeAttribute('data-ajax-invalid');
        });
    };

    const showAjaxFieldErrors = (form, errors) => {
        if (!errors || typeof errors !== 'object') return;
        Object.entries(errors).forEach(([field, messages]) => {
            const text = Array.isArray(messages) ? messages.filter(Boolean).join(' ') : String(messages || '');
            if (!text) return;
            const escaped = typeof CSS !== 'undefined' && typeof CSS.escape === 'function' ? CSS.escape(field) : field.replace(/["\\]/g, '\\$&');
            const input = form.querySelector(`[name="${escaped}"], [name="${escaped}[]"]`);
            if (!input) return;
            input.setAttribute('aria-invalid', 'true');
            input.setAttribute('data-ajax-invalid', '1');
            const hint = document.createElement('span');
            hint.className = 'error';
            hint.setAttribute('data-ajax-field-error', field);
            hint.setAttribute('role', 'alert');
            hint.textContent = text;
            const wrapper = input.closest('label') || input.parentElement;
            if (wrapper) wrapper.appendChild(hint);
        });
    };

    const csrfTokenForForm = (form) => (
        document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || form.querySelector('input[name="_token"]')?.value
        || ''
    );

    document.querySelectorAll('[data-ajax-form]').forEach((form) => form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        if (button) button.disabled = true;
        clearAjaxFieldErrors(form);
        try {
            const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
            const csrfToken = csrfTokenForForm(form);
            if (csrfToken) headers['X-CSRF-TOKEN'] = csrfToken;

            const response = await fetch(form.action, {
                method: form.method,
                body: new FormData(form),
                headers,
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                if (response.status === 422 && payload.errors) {
                    showAjaxFieldErrors(form, payload.errors);
                }
                const firstError = payload.errors && typeof payload.errors === 'object'
                    ? Object.values(payload.errors).flat().find(Boolean)
                    : null;
                adminToast(payload.message || firstError || 'Request failed', 'error');
                return;
            }
            const ajaxTarget = form.dataset.ajaxTarget ? document.querySelector(form.dataset.ajaxTarget) : null;
            if (!ajaxTarget) {
                adminToast(payload.message || 'Saved');
                form.reset();
                form.closest('dialog')?.close();
                window.location.reload();
                return;
            }
            ajaxTarget.insertAdjacentHTML(form.dataset.ajaxPrepend === 'false' ? 'beforeend' : 'afterbegin', payload.row_html || '');
            document.querySelector(form.dataset.ajaxDialogTarget)?.insertAdjacentHTML('beforeend', payload.dialog_html || '');
            document.querySelector(form.dataset.ajaxEmptyTarget)?.remove();
            adminToast(payload.message || 'Saved');
            form.reset();
            form.closest('dialog')?.close();
        } catch (error) {
            adminToast('Request failed', 'error');
        } finally {
            if (button) button.disabled = false;
        }
    }));

    // Bulk check-all
    document.querySelectorAll('[data-check-all]').forEach((checkbox) => {
        checkbox.addEventListener('change', () => {
            document.querySelectorAll(checkbox.dataset.checkAll).forEach((item) => { item.checked = checkbox.checked; });
        });
    });

    // Custom confirmation dialog replacing native window.confirm()
    const confirmDialog = document.getElementById('admin-confirm-dialog');
    const confirmMessage = document.getElementById('admin-confirm-message');
    const confirmAccept = confirmDialog?.querySelector('[data-confirm-accept]');
    const confirmCancel = confirmDialog?.querySelector('.confirm-dialog-actions [data-confirm-cancel]');
    let pendingConfirmForm = null;
    let pendingConfirmSubmitter = null;

    const closeConfirmDialog = () => {
        pendingConfirmForm = null;
        pendingConfirmSubmitter = null;
        if (confirmDialog?.open) confirmDialog.close();
    };

    confirmDialog?.querySelectorAll('[data-confirm-cancel]').forEach((btn) => {
        btn.addEventListener('click', closeConfirmDialog);
    });
    confirmDialog?.addEventListener('click', (event) => {
        if (confirmDialog && isBackdropClick(confirmDialog, event)) closeConfirmDialog();
    });
    confirmDialog?.addEventListener('cancel', () => {
        pendingConfirmForm = null;
        pendingConfirmSubmitter = null;
    });
    confirmAccept?.addEventListener('click', () => {
        const form = pendingConfirmForm;
        const submitter = pendingConfirmSubmitter;
        closeConfirmDialog();
        if (!form) return;
        form.dataset.confirmBypass = '1';
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(submitter instanceof HTMLElement ? submitter : undefined);
        } else {
            form.submit();
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;
        const confirmText = submitter?.dataset?.confirm || form.dataset.confirm;
        if (!confirmText) return;
        if (form.dataset.confirmBypass === '1') {
            delete form.dataset.confirmBypass;
            return;
        }
        if (confirmDialog && typeof confirmDialog.showModal === 'function' && confirmMessage) {
            event.preventDefault();
            pendingConfirmForm = form;
            pendingConfirmSubmitter = submitter;
            confirmMessage.textContent = confirmText;
            confirmDialog.showModal();
            // Focus Cancel by default so an accidental Enter never triggers a destructive action.
            confirmCancel?.focus();
            return;
        }
        if (!window.confirm(confirmText)) event.preventDefault();
    });

    // Segmented control sliding pill
    document.querySelectorAll('.segmented').forEach((nav) => {
        const items = Array.from(nav.querySelectorAll('a, button'));
        if (!items.length) return;
        const indicator = document.createElement('span');
        indicator.className = 'segmented-indicator';
        indicator.setAttribute('aria-hidden', 'true');
        nav.prepend(indicator);

        const moveTo = (el, instant = false) => {
            if (!el) return;
            const navRect = nav.getBoundingClientRect();
            const elRect = el.getBoundingClientRect();
            const width = elRect.width || el.offsetWidth;
            if (width === 0) return;
            const offset = navRect.width > 0 && elRect.width > 0
                ? (elRect.left - navRect.left - nav.clientLeft + nav.scrollLeft)
                : el.offsetLeft;
            if (instant || reducedMotion) indicator.style.transition = 'none';
            indicator.style.width = `${width}px`;
            indicator.style.transform = `translateX(${offset}px)`;
            if (instant && !reducedMotion) {
                indicator.getBoundingClientRect();
                indicator.style.transition = '';
            }
        };
        const activeEl = () => nav.querySelector('[aria-current="true"], [aria-pressed="true"]') || items[0];
        const syncIndicator = () => {
            const current = activeEl();
            if (!current || current.offsetWidth === 0) return;
            nav.classList.add('segmented-ready');
            moveTo(current, true);
        };
        syncIndicator();
        document.fonts?.ready?.then(syncIndicator);
        if (typeof ResizeObserver === 'function') {
            new ResizeObserver(syncIndicator).observe(nav);
        } else {
            window.addEventListener('resize', syncIndicator);
        }

        items.forEach((item) => {
            item.addEventListener('click', () => moveTo(item));
        });
    });

    // Main chart line draw-in (uniform viewBox; sparklines use CSS clip-path reveal)
    if (!reducedMotion) {
        document.querySelectorAll('.chart-line:not(.chart-line-dashed)').forEach((path) => {
            if (typeof path.getTotalLength !== 'function') return;
            const length = Math.ceil(path.getTotalLength());
            if (length > 0) {
                path.style.setProperty('--path-length', String(length));
                path.classList.add('is-drawn');
            }
        });
    }

    // KPI count-up (400ms ease-out cubic, skipped when reduced-motion)
    if (!reducedMotion) {
        document.querySelectorAll('[data-countup]').forEach((el) => {
            const target = Number.parseInt(el.dataset.countup || '', 10);
            if (!Number.isFinite(target) || target <= 0) return;
            const duration = 400;
            const startTime = performance.now();
            const step = (now) => {
                const t = Math.min(1, (now - startTime) / duration);
                const eased = 1 - Math.pow(1 - t, 3);
                el.textContent = numFmt.format(Math.round(target * eased));
                if (t < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        });
    }

    // Activity chart: interactive legend toggles + mouse & keyboard tooltip
    document.querySelectorAll('[data-chart]').forEach((wrap) => {
        const svg = wrap.querySelector('svg');
        const tip = wrap.querySelector('.chart-tooltip');
        const line = wrap.querySelector('.hover-line');
        let points = [];
        try {
            const parsed = JSON.parse(wrap.dataset.chart || '[]');
            points = Array.isArray(parsed) ? parsed : [];
        } catch (_) {
            points = [];
        }
        if (!svg || !tip || !points.length) return;

        const card = wrap.closest('.card') || wrap.parentElement;
        const hiddenSeries = new Set();

        const toggleButtons = Array.from(card?.querySelectorAll('[data-series-toggle]') || []);
        toggleButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const key = btn.dataset.seriesToggle;
                if (!key) return;
                const nextVisible = btn.getAttribute('aria-pressed') !== 'true';
                // Keep at least one series visible so the chart is never left blank.
                if (!nextVisible && hiddenSeries.size >= toggleButtons.length - 1) return;
                btn.setAttribute('aria-pressed', nextVisible ? 'true' : 'false');
                btn.classList.toggle('chip-active', nextVisible);
                if (nextVisible) {
                    hiddenSeries.delete(key);
                } else {
                    hiddenSeries.add(key);
                }
                svg.querySelectorAll(`[data-series="${CSS.escape(key)}"]`).forEach((path) => {
                    path.classList.toggle('is-series-hidden', !nextVisible);
                });
            });
        });

        let activeIndex = -1;
        const hide = () => {
            activeIndex = -1;
            tip.hidden = true;
            line?.setAttribute('visibility', 'hidden');
        };

        const showAt = (index) => {
            const clamped = Math.max(0, Math.min(points.length - 1, index));
            activeIndex = clamped;
            const nearest = points[clamped];
            const box = svg.getBoundingClientRect();
            const viewWidth = svg.viewBox.baseVal.width || 680;

            if (line) {
                line.style.transform = `translateX(${nearest.x}px)`;
                line.setAttribute('visibility', 'visible');
            }

            tip.replaceChildren();
            const title = document.createElement('strong');
            title.textContent = nearest.label;
            tip.appendChild(title);

            nearest.rows.forEach((entry, idx) => {
                const name = entry[0];
                const value = entry[1];
                const key = entry[2] || null;
                if (key && hiddenSeries.has(key)) return;
                const row = document.createElement('div');
                if (idx === 0) row.className = 't-teal';
                const a = document.createElement('span');
                a.textContent = name;
                const b = document.createElement('span');
                b.textContent = value;
                row.append(a, b);
                tip.appendChild(row);
            });

            tip.hidden = false;
            const left = (nearest.x / viewWidth) * box.width + (wrap.clientWidth - box.width) / 2;
            tip.style.left = Math.min(Math.max(8, left - tip.offsetWidth - 12), wrap.clientWidth - tip.offsetWidth - 8) + 'px';
            tip.style.top = '24px';
        };

        const inspectClientX = (clientX) => {
            const box = svg.getBoundingClientRect();
            if (!box.width) return;
            const viewWidth = svg.viewBox.baseVal.width || 680;
            const x = (clientX - box.left) / box.width * viewWidth;
            let nearestIdx = 0;
            points.forEach((p, idx) => {
                if (Math.abs(p.x - x) < Math.abs(points[nearestIdx].x - x)) nearestIdx = idx;
            });
            showAt(nearestIdx);
        };

        svg.addEventListener('mouseleave', hide);
        svg.addEventListener('mousemove', (event) => inspectClientX(event.clientX));
        const handleTouch = (event) => {
            const touch = event.touches && event.touches[0];
            if (!touch) return;
            inspectClientX(touch.clientX);
        };
        svg.addEventListener('touchstart', handleTouch, { passive: true });
        svg.addEventListener('touchmove', handleTouch, { passive: true });
        document.addEventListener('touchstart', (event) => {
            if (activeIndex >= 0 && !wrap.contains(event.target)) hide();
        }, { passive: true });

        wrap.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowRight') {
                event.preventDefault();
                showAt(activeIndex < 0 ? 0 : activeIndex + 1);
            } else if (event.key === 'ArrowLeft') {
                event.preventDefault();
                showAt(activeIndex < 0 ? points.length - 1 : activeIndex - 1);
            } else if (event.key === 'Home') {
                event.preventDefault();
                showAt(0);
            } else if (event.key === 'End') {
                event.preventDefault();
                showAt(points.length - 1);
            } else if (event.key === 'Escape') {
                hide();
            }
        });
        wrap.addEventListener('blur', hide);
    });

    // Command palette (Ctrl+K / Cmd+K)
    const cmdDialog = document.getElementById('admin-command-palette');
    const cmdInput = document.getElementById('admin-cmd-input');
    const cmdList = document.getElementById('admin-cmd-list');
    const cmdEmpty = cmdDialog?.querySelector('.cmd-empty');
    if (cmdDialog && cmdInput && cmdList) {
        const cmdItems = Array.from(cmdList.querySelectorAll('.cmd-item'));
        let cmdActiveIdx = -1;

        const visibleCmdItems = () => cmdItems.filter((item) => !item.hidden);
        const setCmdActive = (index) => {
            const visible = visibleCmdItems();
            cmdItems.forEach((item) => {
                item.classList.remove('is-active');
                item.setAttribute('aria-selected', 'false');
            });
            if (!visible.length || index < 0) {
                cmdActiveIdx = -1;
                return;
            }
            const wrapped = ((index % visible.length) + visible.length) % visible.length;
            cmdActiveIdx = wrapped;
            const active = visible[wrapped];
            active.classList.add('is-active');
            active.setAttribute('aria-selected', 'true');
            active.scrollIntoView({ block: 'nearest' });
        };

        const filterCmdItems = (rawQuery) => {
            const tokens = rawQuery.trim().toLowerCase().split(/\s+/).filter(Boolean);
            let visibleCount = 0;
            cmdItems.forEach((item) => {
                const haystack = `${item.textContent || ''} ${item.dataset.cmdKeywords || ''}`.toLowerCase();
                const matched = tokens.every((token) => haystack.includes(token));
                item.hidden = !matched;
                if (matched) visibleCount += 1;
            });
            if (cmdEmpty) cmdEmpty.hidden = visibleCount > 0;
            setCmdActive(visibleCount > 0 ? 0 : -1);
        };

        const openCmdPalette = () => {
            if (typeof cmdDialog.showModal !== 'function') return;
            if (cmdDialog.open) {
                cmdInput.focus();
                return;
            }
            cmdInput.value = '';
            filterCmdItems('');
            cmdDialog.showModal();
            cmdInput.focus();
        };

        const closeCmdPalette = () => {
            if (cmdDialog.open) cmdDialog.close();
        };

        document.querySelectorAll('[data-cmd-open]').forEach((btn) => {
            btn.addEventListener('click', (event) => {
                event.preventDefault();
                openCmdPalette();
            });
        });
        cmdDialog.querySelectorAll('[data-cmd-close]').forEach((btn) => {
            btn.addEventListener('click', closeCmdPalette);
        });
        cmdDialog.addEventListener('click', (event) => {
            if (isBackdropClick(cmdDialog, event)) closeCmdPalette();
        });
        cmdInput.addEventListener('input', () => filterCmdItems(cmdInput.value));
        cmdDialog.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                setCmdActive(cmdActiveIdx + 1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                setCmdActive(cmdActiveIdx <= 0 ? visibleCmdItems().length - 1 : cmdActiveIdx - 1);
            } else if (event.key === 'Enter') {
                const visible = visibleCmdItems();
                const active = cmdActiveIdx >= 0 ? visible[cmdActiveIdx] : visible[0];
                if (active) {
                    event.preventDefault();
                    active.click();
                }
            }
        });
        cmdItems.forEach((item) => {
            item.addEventListener('mouseenter', () => {
                const idx = visibleCmdItems().indexOf(item);
                if (idx >= 0) setCmdActive(idx);
            });
        });
        document.addEventListener('keydown', (event) => {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                if (cmdDialog.open) {
                    closeCmdPalette();
                } else {
                    openCmdPalette();
                }
            }
        });
    }

    // Custom date range dialog (#admin-custom-range-dialog)
    const customRangeDialog = document.getElementById('admin-custom-range-dialog');
    if (customRangeDialog) {
        const closeCustomRange = () => {
            if (customRangeDialog.open) customRangeDialog.close();
        };
        document.querySelectorAll('[data-custom-range-open]').forEach((trigger) => {
            trigger.addEventListener('click', (event) => {
                if (typeof customRangeDialog.showModal !== 'function') return;
                event.preventDefault();
                if (!customRangeDialog.open) customRangeDialog.showModal();
                customRangeDialog.querySelector('input[type="date"], input')?.focus();
            });
        });
        customRangeDialog.querySelectorAll('[data-custom-range-close]').forEach((btn) => {
            btn.addEventListener('click', closeCustomRange);
        });
        customRangeDialog.addEventListener('click', (event) => {
            if (isBackdropClick(customRangeDialog, event)) closeCustomRange();
        });
    }

    // Live 60s JSON metrics poll on Overview (paused when tab is hidden)
    const liveUpdatedEl = document.querySelector('[data-live-metrics-url]');
    if (liveUpdatedEl) {
        const liveUrl = liveUpdatedEl.dataset.liveMetricsUrl;
        const liveTextEl = liveUpdatedEl.querySelector('[data-live-updated-text]') || liveUpdatedEl;
        let inFlight = false;
        let pollTimer = null;

        const setLiveState = (stateClass) => {
            liveUpdatedEl.classList.remove('is-live-ok', 'is-live-warn', 'is-live-paused');
            if (stateClass) liveUpdatedEl.classList.add(stateClass);
        };

        const formatMetric = (el, rawValue) => {
            if (rawValue === null || rawValue === undefined) return '–';
            const suffix = el.dataset.liveSuffix || '';
            if (el.dataset.liveFormat === 'percent' && typeof rawValue === 'number') {
                return `${rawValue.toFixed(2)}%${suffix}`;
            }
            const base = typeof rawValue === 'number' ? numFmt.format(rawValue) : String(rawValue);
            return `${base}${suffix}`;
        };

        const pollMetrics = async () => {
            if (!liveUrl || document.hidden || inFlight) return;
            inFlight = true;
            try {
                const response = await fetch(liveUrl, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                const contentType = response.headers.get('content-type') || '';
                if (response.redirected || response.status === 401 || response.status === 403 || !contentType.includes('application/json')) {
                    setLiveState('is-live-paused');
                    liveTextEl.textContent = 'Live updates paused';
                    if (pollTimer) clearInterval(pollTimer);
                    return;
                }
                if (!response.ok) {
                    setLiveState('is-live-warn');
                    return;
                }
                const payload = await response.json();
                setLiveState('is-live-ok');
                if (payload.updated_ago) {
                    liveTextEl.textContent = `Updated ${payload.updated_ago} ago`;
                }
                const metrics = payload.metrics || {};
                Object.entries(metrics).forEach(([key, rawValue]) => {
                    document.querySelectorAll(`[data-live-metric="${CSS.escape(key)}"]`).forEach((el) => {
                        const formatted = formatMetric(el, rawValue);
                        const changed = el.textContent.trim() !== formatted;
                        if (changed) {
                            el.textContent = formatted;
                            if (!reducedMotion) {
                                const container = el.closest('.kpi, .stat, .op-cell');
                                if (container) {
                                    container.classList.remove('kpi-flash');
                                    container.getBoundingClientRect();
                                    container.classList.add('kpi-flash');
                                    setTimeout(() => container.classList.remove('kpi-flash'), 900);
                                }
                            }
                        }
                        const stat = el.closest('.stat');
                        if (stat && key === 'queue_pending') {
                            stat.classList.toggle('stat-warn', Number(rawValue || 0) > 0);
                        }
                        if (stat && key === 'queue_failed') {
                            stat.classList.toggle('stat-bad', Number(rawValue || 0) > 0);
                        }
                    });
                    if (key === 'paid_conversion_rate' && typeof rawValue === 'number') {
                        const clamped = Math.min(100, Math.max(0, rawValue));
                        const displayWidth = clamped > 0 ? Math.max(2, clamped) : 0;
                        document.querySelectorAll('[data-live-bar="paid_conversion_rate"]').forEach((bar) => {
                            bar.style.width = `${displayWidth}%`;
                        });
                    }
                });
            } catch (_) {
                setLiveState('is-live-warn');
            } finally {
                inFlight = false;
            }
        };
        pollTimer = setInterval(pollMetrics, 60000);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) pollMetrics();
        });
    }
})();
