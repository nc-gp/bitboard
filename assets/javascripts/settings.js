(() => {
    const i18n = window.BB_I18N || {};
    const t = (key, fallback) => i18n[key] || fallback;

    const notify = (message, success = false) => {
        if (typeof toast === 'function')
            toast(message, 4, success ? '53, 255, 53' : '255, 53, 53');
    };

    const setStatus = (element, message, tone = '') => {
        if (!element)
            return;

        element.textContent = message;
        element.classList.toggle('is-success', tone === 'success');
        element.classList.toggle('is-error', tone === 'error');
    };

    const avatarInput = document.getElementById('settings-avatar');
    const avatarFilename = document.getElementById('settings-avatar-filename');

    const updateAvatarLabel = () => {
        if (!avatarFilename)
            return;

        const file = avatarInput && avatarInput.files ? avatarInput.files[0] : null;
        avatarFilename.textContent = file ? file.name : (avatarInput ? (avatarInput.dataset.noFile || '') : '');
    };

    if (avatarInput)
        avatarInput.addEventListener('change', updateAvatarLabel);

    const form = document.querySelector('[data-settings-form]');

    if (form && window.BB && typeof window.BB.ajax === 'function') {
        const status = form.querySelector('[data-settings-status]');
        const submitButton = form.querySelector('button[type="submit"]');
        const currentPassword = form.querySelector('input[name="current_password"]');
        const password = form.querySelector('input[name="password"]');
        const passwordConfirm = form.querySelector('input[name="password_confirm"]');
        const removeAvatar = form.querySelector('input[name="remove_avatar"]');
        const removeAvatarLabel = removeAvatar ? removeAvatar.closest('.settings-remove-avatar') : null;

        const applyAvatar = data => {
            if (!data || !data.avatar_changed || !data.avatar_url)
                return;

            document.querySelectorAll('[data-settings-avatar]').forEach(image => {
                image.src = data.avatar_url;
            });

            if (avatarInput)
                avatarInput.value = '';

            updateAvatarLabel();

            if (removeAvatar)
                removeAvatar.checked = false;

            if (typeof data.avatar_custom === 'boolean' && removeAvatarLabel)
                removeAvatarLabel.hidden = !data.avatar_custom;
        };

        form.addEventListener('submit', async event => {
            if (form.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }

            event.preventDefault();
            setStatus(status, t('saving', 'Saving…'));

            try {
                const data = await window.BB.ajax(form.getAttribute('action') || window.location.href, {
                    method: 'POST',
                    body: new FormData(form),
                    responseType: 'json',
                    busy: [form, submitButton]
                });

                if (data && data.redirect) {
                    window.location.assign(data.redirect);
                    return;
                }

                if (data && data.reload) {
                    window.location.reload();
                    return;
                }

                applyAvatar(data);

                if (currentPassword)
                    currentPassword.value = '';

                if (password)
                    password.value = '';

                if (passwordConfirm)
                    passwordConfirm.value = '';

                const message = data && data.message ? data.message : t('saved', 'Changes saved.');
                setStatus(status, message, 'success');
                notify(message, true);
            } catch (error) {
                if (error && error.name === 'AbortError')
                    return;

                if (error && error.data && error.data.redirect) {
                    window.location.assign(error.data.redirect);
                    return;
                }

                const message = error && error.message
                    ? error.message
                    : t('saveFailed', 'Unable to save your changes. Please try again.');

                setStatus(status, message, 'error');
                notify(message);
            }
        });
    }

    const deleteForm = document.querySelector('[data-settings-delete-form]');

    if (deleteForm) {
        deleteForm.addEventListener('submit', async event => {
            if (!window.confirm(deleteForm.dataset.confirm || 'Continue?')) {
                event.preventDefault();
                return;
            }

            if (!window.BB || typeof window.BB.ajax !== 'function')
                return;

            event.preventDefault();

            if (deleteForm.getAttribute('aria-busy') === 'true')
                return;

            const button = deleteForm.querySelector('button[type="submit"]');

            try {
                const data = await window.BB.ajax(deleteForm.getAttribute('action') || window.location.href, {
                    method: 'POST',
                    body: new FormData(deleteForm),
                    responseType: 'json',
                    busy: [deleteForm, button]
                });

                if (data && data.redirect) {
                    window.location.assign(data.redirect);
                    return;
                }

                notify(data && data.message ? data.message : t('saved', 'Saved.'), true);
            } catch (error) {
                if (error && error.name === 'AbortError')
                    return;

                if (error && error.data && error.data.redirect) {
                    window.location.assign(error.data.redirect);
                    return;
                }

                notify(error && error.message
                    ? error.message
                    : t('deleteFailed', 'Unable to delete your account. Please try again.'));
            }
        });
    }
})();
