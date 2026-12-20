(() => {
    document.querySelectorAll('[data-loading-form]').forEach((form) => {
        let timer = null;
        let activeButton = null;
        let activeLabel = null;
        let originalText = '';
        let submitting = false;

        const reset = () => {
            if (timer !== null) {
                window.clearInterval(timer);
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

            window.setTimeout(() => {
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
                    const loadingText = document.documentElement.dir === 'ltr' ? 'Working' : 'جاري التنفيذ… / Working';
                    const render = () => {
                        label.textContent = `${loadingText}… ${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
                        seconds += 1;
                    };
                    render();
                    timer = window.setInterval(render, 1000);
                }
            }, 0);
        });

        window.addEventListener('pageshow', reset);
    });

    document.querySelectorAll('[data-toast]').forEach((toast) => {
        window.setTimeout(() => toast.remove(), 6000);
    });
})();
