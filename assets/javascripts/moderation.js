(() => {
    const i18n = () => window.BB_I18N || {};
    const t = (key, fallback) => i18n()[key] || fallback;

    const notify = (message, success = false) => {
        if (typeof toast === 'function')
            toast(message, 4, success ? '53, 255, 53' : '255, 53, 53');
    };

    const hasAjax = () => window.BB && typeof window.BB.ajax === 'function';

    const confirmAction = (title, message, opener) => new Promise(resolve => {
        if (typeof modal === 'function') {
            modal(title, message, () => resolve(true), opener, () => resolve(false));
            return;
        }

        resolve(window.confirm(message));
    });

    const buildStatusBadge = (modifier, iconClass, label) => {
        const badge = document.createElement('span');
        badge.className = 'thread-moderation-status ' + modifier;

        const icon = document.createElement('i');
        icon.className = 'ti ' + iconClass;
        icon.setAttribute('aria-hidden', 'true');

        badge.append(icon, document.createTextNode(' ' + (label || '')));

        return badge;
    };

    const updateThreadModeration = (form, data) => {
        const moderation = form.closest('.thread-moderation') || document.querySelector('.thread-moderation');

        if (!moderation)
            return;

        moderation.querySelectorAll('[data-moderation-form]').forEach(item => {
            const actionInput = item.querySelector('input[name="action"]');

            if (!actionInput)
                return;

            const action = actionInput.value;
            const label = item.querySelector('.thread-moderation-button-label');
            const icon = item.querySelector('button i');

            if (action === 'pin' || action === 'unpin') {
                actionInput.value = data.next_pin_action;
                if (label)
                    label.textContent = data.next_pin_label;
                if (icon)
                    icon.className = 'ti ' + (data.next_pin_icon || 'ti-pin');
            } else if (action === 'lock' || action === 'unlock') {
                actionInput.value = data.next_lock_action;
                if (label)
                    label.textContent = data.next_lock_label;
                if (icon)
                    icon.className = 'ti ' + (data.next_lock_icon || 'ti-lock');
            }
        });

        const statuses = moderation.querySelector('[data-moderation-statuses]');

        if (statuses) {
            statuses.replaceChildren();

            if (data.pinned)
                statuses.appendChild(buildStatusBadge('is-pinned', 'ti-pin', data.pinned_label));

            if (data.locked)
                statuses.appendChild(buildStatusBadge('is-locked', 'ti-lock', data.locked_label));
        }

        const replyHint = document.querySelector('#fast-reply [data-reply-hint]');

        if (replyHint && typeof data.locked === 'boolean') {
            replyHint.textContent = data.locked
                ? (data.reply_hint_staff || replyHint.textContent)
                : (data.reply_hint_open || replyHint.textContent);
        }

        if (data.locked && !document.querySelector('.thread-closed-notice') && !document.querySelector('#fast-reply')) {
            const replyArea = document.getElementById('thread-reply-area');

            if (replyArea && data.closed_notice_html)
                replyArea.innerHTML = data.closed_notice_html;
        }

        if (!data.locked)
            document.querySelectorAll('.thread-closed-notice').forEach(node => node.remove());
    };

    document.addEventListener('submit', async event => {
        const form = event.target.closest('[data-moderation-form]');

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

            updateThreadModeration(form, data);
            notify(data.message || t('saved', 'Saved.'), true);
        } catch (error) {
            if (error && error.name === 'AbortError')
                return;

            if (error && error.data && error.data.redirect) {
                window.location.assign(error.data.redirect);
                return;
            }

            notify(error && error.message
                ? error.message
                : t('moderationFailed', 'Unable to update this thread. Please try again.'), false);
        }
    });

    document.addEventListener('submit', async event => {
        const form = event.target.closest('[data-inline-delete]');

        if (!form)
            return;

        const button = form.querySelector('button[type="submit"]');
        const message = form.dataset.confirm || 'Continue?';

        if (!hasAjax()) {
            if (!window.confirm(message))
                event.preventDefault();
            return;
        }

        event.preventDefault();

        if (form.getAttribute('aria-busy') === 'true')
            return;

        const confirmed = await confirmAction(t('delete', 'Delete'), message, button);

        if (!confirmed)
            return;

        try {
            const data = await window.BB.ajax(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                body: new FormData(form),
                responseType: 'json',
                busy: [form, button]
            });

            notify(data.message || t('saved', 'Deleted.'), true);

            if (data.type === 'post' && data.id) {
                const post = document.getElementById('post-' + data.id);

                if (post) {
                    post.remove();
                    return;
                }
            }

            if (data.redirect)
                window.location.assign(data.redirect);
        } catch (error) {
            if (error && error.name === 'AbortError')
                return;

            if (error && error.data && error.data.redirect) {
                window.location.assign(error.data.redirect);
                return;
            }

            notify(error && error.message
                ? error.message
                : t('contentDeleteFailed', 'Unable to delete this content. Please try again.'), false);
        }
    });

    document.addEventListener('submit', async event => {
        const form = event.target.closest('[data-report-action-form]');

        if (!form)
            return;

        const submitter = event.submitter || form.querySelector('button[type="submit"]');

        if (!submitter || !submitter.value)
            return;

        if (!hasAjax())
            return;

        event.preventDefault();

        if (form.getAttribute('aria-busy') === 'true')
            return;

        const body = new FormData(form);
        body.set('decision', submitter.value);
        const buttons = [...form.querySelectorAll('button')];

        try {
            const data = await window.BB.ajax(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                body: body,
                responseType: 'json',
                busy: [form, ...buttons]
            });

            notify(data.message || t('saved', 'Saved.'), true);

            if (data.counts) {
                document.querySelectorAll('.report-tab[data-status]').forEach(tab => {
                    const key = tab.dataset.status;

                    if (key && Object.prototype.hasOwnProperty.call(data.counts, key)) {
                        const count = tab.querySelector('.report-tab-count');

                        if (count)
                            count.textContent = String(data.counts[key]);
                    }
                });
            }

            const summary = document.querySelector('[data-reports-summary]');

            if (summary && data.summary)
                summary.textContent = data.summary;

            const card = data.report_id
                ? document.querySelector('.report-card[data-report-id="' + String(data.report_id) + '"]')
                : null;

            if (card) {
                if (data.remove) {
                    card.remove();

                    const list = document.getElementById('reports-list');

                    if (list && !list.querySelector('.report-card') && data.empty_html)
                        list.innerHTML = data.empty_html;
                } else {
                    card.classList.remove('is-open', 'is-resolved', 'is-dismissed');

                    if (data.status_class)
                        card.classList.add(data.status_class);

                    const status = card.querySelector('.report-status');

                    if (status && data.status_label)
                        status.textContent = data.status_label;

                    const actions = card.querySelector('.report-actions');

                    if (actions)
                        actions.remove();

                    const resolution = card.querySelector('.report-resolution');

                    if (resolution)
                        resolution.textContent = data.resolution || '';

                    const note = card.querySelector('.report-note');

                    if (note)
                        note.textContent = data.note || '';
                }
            }
        } catch (error) {
            if (error && error.name === 'AbortError')
                return;

            if (error && error.data && error.data.redirect) {
                window.location.assign(error.data.redirect);
                return;
            }

            notify(error && error.message
                ? error.message
                : t('reportActionFailed', 'Unable to update this report. Please try again.'), false);
        }
    });
})();
