(() => {
    const i18n = () => window.BB_I18N || {};
    const t = (key, fallback) => i18n()[key] || fallback;

    const formatBytes = bytes => {
        if (bytes >= 1048576)
            return (bytes / 1048576).toFixed(1).replace(/\.0$/, '') + ' MB';

        if (bytes >= 1024)
            return Math.round(bytes / 1024) + ' KB';

        return bytes + ' B';
    };

    document.querySelectorAll('[data-attachment-upload]').forEach(widget => {
        const input = widget.querySelector('input[type="file"]');
        const list = widget.querySelector('[data-attachment-selected]');
        const message = widget.querySelector('[data-attachment-message]');

        if (!input || !list)
            return;

        const maxFiles = parseInt(widget.dataset.maxFiles, 10) || 0;
        const maxSizeKb = parseInt(widget.dataset.maxSizeKb, 10) || 0;
        const maxSizeLabel = widget.dataset.maxSizeLabel || '';

        const update = () => {
            const files = [...(input.files || [])];
            list.replaceChildren();

            let error = '';

            if (maxFiles > 0 && files.length > maxFiles) {
                error = t('tooManyAttachments', 'Too many files selected. The limit is {count}.')
                    .replace('{count}', String(maxFiles));
            } else if (maxSizeKb > 0 && files.some(file => file.size > maxSizeKb * 1024)) {
                error = t('tooLargeAttachments', 'Some files are larger than {size}.')
                    .replace('{size}', maxSizeLabel || (maxSizeKb + ' KB'));
            }

            files.forEach(file => {
                const item = document.createElement('li');
                item.className = 'attachment-selected-item';

                if (maxSizeKb > 0 && file.size > maxSizeKb * 1024)
                    item.classList.add('is-invalid');

                const name = document.createElement('span');
                name.className = 'attachment-selected-name';
                name.textContent = file.name;

                const size = document.createElement('span');
                size.className = 'attachment-selected-size';
                size.textContent = formatBytes(file.size);

                item.append(name, size);
                list.appendChild(item);
            });

            list.hidden = files.length === 0;

            if (message) {
                message.textContent = error;
                message.hidden = error === '';
                message.classList.toggle('is-error', error !== '');
            }
        };

        input.addEventListener('change', update);
        update();
    });
})();
