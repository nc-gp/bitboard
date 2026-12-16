(() => {
    const i18n = () => window.BB_I18N || {};
    const t = (key, fallback) => i18n()[key] || fallback;
    const hasAjax = () => window.BB && typeof window.BB.ajax === 'function';

    const notify = (message, success = false) => {
        if (typeof toast === 'function')
            toast(message, 4, success ? '53, 255, 53' : '255, 53, 53');
    };

    const removeDraft = form => {
        const editor = form.querySelector('[data-editor]');

        if (!editor || !editor.dataset.draftKey)
            return;

        try {
            window.localStorage.removeItem('bitboard-editor-draft:' + editor.dataset.draftKey);
        } catch (error) {
            // Ignore storage failures.
        }
    };

    const closeInlineForm = (form, restoreFocus = false) => {
        const post = form.closest('.prepost');
        const contentNode = post ? post.querySelector('.post-content > .post-content') : null;

        removeDraft(form);
        form.remove();

        if (contentNode)
            contentNode.hidden = false;

        if (post) {
            post.classList.remove('is-inline-editing');

            if (restoreFocus) {
                const link = post.querySelector('a[data-inline-edit]');
                if (link)
                    link.focus();
            }
        }
    };

    document.addEventListener('click', async event => {
        const cancel = event.target.closest('[data-inline-edit-cancel]');

        if (cancel) {
            const form = cancel.closest('[data-inline-edit-form]');

            if (form) {
                event.preventDefault();
                closeInlineForm(form, true);
            }

            return;
        }

        const link = event.target.closest('a[data-inline-edit]');

        if (!link || !hasAjax())
            return;

        const post = link.closest('.prepost');

        if (!post)
            return;

        event.preventDefault();

        const existing = post.querySelector('[data-inline-edit-form]');

        if (existing) {
            const textarea = existing.querySelector('textarea');
            if (textarea)
                textarea.focus();
            return;
        }

        if (link.getAttribute('aria-busy') === 'true')
            return;

        link.setAttribute('aria-busy', 'true');

        try {
            const html = await window.BB.ajax(link.getAttribute('href') || link.href, {
                headers: { 'Accept': 'text/html' }
            });

            if (typeof html !== 'string' || !html.includes('data-inline-edit-form'))
                throw new Error(t('requestFailed', 'Request failed. Please try again.'));

            const container = document.createElement('div');
            container.innerHTML = html;
            const form = container.querySelector('[data-inline-edit-form]');
            const contentNode = post.querySelector('.post-content > .post-content');

            if (!form || !contentNode)
                throw new Error(t('requestFailed', 'Request failed. Please try again.'));

            contentNode.hidden = true;
            contentNode.insertAdjacentElement('afterend', form);
            post.classList.add('is-inline-editing');

            if (window.BB && typeof window.BB.initEditors === 'function')
                window.BB.initEditors(form);

            const textarea = form.querySelector('textarea');

            if (textarea) {
                textarea.focus();
                const length = textarea.value.length;
                textarea.setSelectionRange(length, length);
            }
        } catch (error) {
            if (error && error.data && error.data.redirect) {
                window.location.assign(error.data.redirect);
                return;
            }

            if (error && error.status && error.status !== 404) {
                notify(error.message || t('requestFailed', 'Request failed. Please try again.'), false);
                return;
            }

            window.location.href = link.href;
        } finally {
            link.removeAttribute('aria-busy');
        }
    });

    document.addEventListener('submit', async event => {
        const form = event.target.closest('[data-inline-edit-form]');

        if (!form || !hasAjax())
            return;

        event.preventDefault();

        if (form.getAttribute('aria-busy') === 'true')
            return;

        const post = form.closest('.prepost');
        const button = form.querySelector('button[type="submit"]');

        try {
            const data = await window.BB.ajax(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                body: new FormData(form),
                responseType: 'json',
                busy: [form, button]
            });

            const contentNode = post ? post.querySelector('.post-content > .post-content') : null;

            if (post && contentNode) {
                contentNode.innerHTML = data.content_html || '';
                contentNode.hidden = false;

                const editedLabel = post.querySelector('.post-edited-label');
                if (editedLabel && typeof data.edited_label === 'string')
                    editedLabel.textContent = data.edited_label;

                removeDraft(form);
                form.remove();
                post.classList.remove('is-inline-editing');
                post.classList.add('is-edited-post');
                window.setTimeout(() => post.classList.remove('is-edited-post'), 1500);
            } else if (data.redirect) {
                window.location.assign(data.redirect);
                return;
            }

            notify(data.message || t('saved', 'Saved.'), true);
            document.dispatchEvent(new CustomEvent('bb:post-edited', {
                detail: { post: post, data: data }
            }));
        } catch (error) {
            if (error && error.name === 'AbortError')
                return;

            if (error && error.data && error.data.redirect) {
                window.location.assign(error.data.redirect);
                return;
            }

            notify(error && error.message
                ? error.message
                : t('saveFailed', 'Unable to save your changes. Please try again.'), false);
        }
    });
})();
