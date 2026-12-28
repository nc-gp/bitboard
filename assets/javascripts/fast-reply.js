(() => {
    const form = document.getElementById('fast-reply-form');
    if (!form)
        return;

    const i18n = () => window.BB_I18N || {};
    const t = (key, fallback) => i18n()[key] || fallback;

    const button = form.querySelector('button[type="submit"]');
    const textarea = form.querySelector('#fast-reply-content');
    const pageInput = form.querySelector('input[name="page"]');
    const posts = document.getElementById('posts');
    const currentPage = pageInput ? (parseInt(pageInput.value, 10) || 1) : 1;

    const notify = (message, rgb = '255, 53, 53') => {
        if (typeof toast === 'function')
            toast(message, 4, rgb);
    };

    const clearForm = () => {
        const fileInput = form.querySelector('input[type="file"]');

        textarea.value = '';
        textarea.dispatchEvent(new Event('input', { bubbles: true }));

        if (fileInput) {
            fileInput.value = '';
            fileInput.dispatchEvent(new Event('change', { bubbles: true }));
        }

        const quoteClear = document.querySelector('.fast-reply-quote-bar .quote-clear');
        if (quoteClear)
            quoteClear.click();
    };

    form.addEventListener('submit', async event => {
        if (!textarea || !posts)
            return;

        event.preventDefault();

        if (textarea.value.trim() === '') {
            notify(t('messageRequired', 'Please enter a message.'));
            textarea.focus();
            return;
        }

        const originalLabel = button ? button.textContent : '';
        const fileInput = form.querySelector('input[type="file"]');
        const hasFiles = fileInput && fileInput.files && fileInput.files.length > 0;

        if (button) {
            button.disabled = true;
            button.textContent = hasFiles
                ? t('uploading', 'Uploading…')
                : t('posting', 'Posting…');
        }

        try {
            let data = null;

            if (hasFiles && window.BB && typeof window.BB.uploadForm === 'function') {
                const result = await window.BB.uploadForm(form);
                data = result ? result.data : null;

                if ((!data || data.error) && result && result.data === null && result.responseURL) {
                    window.location.assign(result.responseURL);
                    return;
                }
            } else {
                const body = new FormData(form);
                body.set('ajax', '1');

                data = await BB.ajax(form.getAttribute('action') || window.location.href, {
                    method: 'POST',
                    body: body,
                    responseType: 'json'
                });
            }

            if (!data || data.error) {
                notify(data && data.error ? data.error : t('postFailed', 'Unable to post your reply.'));
                return;
            }

            document.dispatchEvent(new CustomEvent('bb:post-posted'));

            if (data.pending) {
                clearForm();
                notify(data.message, '53, 255, 53');
                return;
            }

            if (!data.post_id || !data.post_url) {
                window.location.reload();
                return;
            }

            if (Number(data.page) !== currentPage) {
                window.location.href = data.post_url;
                return;
            }

            let html;

            try {
                html = await BB.ajax(window.location.href.split('#')[0], {
                    responseType: 'text',
                    cache: 'no-store'
                });
            } catch (pageError) {
                window.location.href = data.post_url;
                return;
            }
            const documentPage = new DOMParser().parseFromString(html, 'text/html');
            const post = documentPage.getElementById('post-' + data.post_id);

            if (!post) {
                window.location.href = data.post_url;
                return;
            }

            posts.appendChild(post);
            clearForm();

            document.dispatchEvent(new CustomEvent('bb:post-appended', {
                detail: { post: post }
            }));

            post.classList.add('is-new-post');
            window.setTimeout(() => post.classList.remove('is-new-post'), 1700);
            post.scrollIntoView({ behavior: 'smooth', block: 'center' });

            notify(t('replyPosted', 'Reply posted.'), '53, 255, 53');
        } catch (error) {
            if (error && error.response && error.response.redirected && error.response.url) {
                window.location.href = error.response.url;
                return;
            }

            notify(error && error.message
                ? error.message
                : t('postFailedRetry', 'Unable to post your reply. Please try again.'));
        } finally {
            if (button) {
                button.disabled = false;
                button.textContent = originalLabel;
            }
        }
    });
})();
