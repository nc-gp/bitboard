(() => {
    const i18n = () => window.BB_I18N || {};
    const t = (key, fallback) => i18n()[key] || fallback;

    const hasAjax = () => window.BB && typeof window.BB.ajax === 'function';

    document.addEventListener('submit', async event => {
        const form = event.target.closest('[data-subscribe-form]');

        if (!form || !hasAjax())
            return;

        event.preventDefault();

        if (form.getAttribute('aria-busy') === 'true')
            return;

        const button = form.querySelector('button[type="submit"]');

        try {
            const data = await window.BB.ajax(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                body: new FormData(form),
                responseType: 'json',
                busy: [form, button]
            });

            const actionInput = form.querySelector('input[name="action"]');
            if (actionInput && data.action)
                actionInput.value = data.action;

            if (button) {
                const label = button.querySelector('.subscribe-button-label');
                if (label && data.label)
                    label.textContent = data.label;

                const icon = button.querySelector('i');
                if (icon && data.icon)
                    icon.className = 'ti ' + data.icon;

                button.classList.toggle('is-active', Boolean(data.active));
            }

            if (typeof toast === 'function')
                toast(data.message || t('saved', 'Saved.'), 4, '53, 255, 53');
        } catch (error) {
            if (error && error.name === 'AbortError')
                return;

            if (error && error.data && error.data.redirect) {
                window.location.assign(error.data.redirect);
                return;
            }

            if (typeof toast === 'function') {
                toast(error && error.message
                    ? error.message
                    : t('requestFailed', 'Request failed. Please try again.'), 4, '255, 53, 53');
            }
        }
    });
})();
