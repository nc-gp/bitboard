(() => {
    const i18n = () => window.BB_I18N || {};
    const t = (key, fallback) => i18n()[key] || fallback;
    const registry = new WeakMap();

    const formatBytes = bytes => {
        if (bytes >= 1048576)
            return (bytes / 1048576).toFixed(1).replace(/\.0$/, '') + ' MB';

        if (bytes >= 1024)
            return Math.round(bytes / 1024) + ' KB';

        return bytes + ' B';
    };

    const replaceTokens = (template, values) => String(template).replace(/\{(\w+)\}/g, (match, key) => (
        Object.prototype.hasOwnProperty.call(values, key) ? String(values[key]) : match
    ));

    const fileExtension = name => {
        const index = name.lastIndexOf('.');
        return index >= 0 ? name.slice(index).toLowerCase() : '';
    };

    const createIcon = icon => {
        const element = document.createElement('i');
        element.className = 'ti ' + icon;
        element.setAttribute('aria-hidden', 'true');
        return element;
    };

    const fileIcon = file => {
        const extension = fileExtension(file.name);
        const type = typeof file.type === 'string' ? file.type : '';

        if (type.startsWith('image/') || ['.jpg', '.jpeg', '.png', '.gif', '.webp', '.svg', '.bmp'].includes(extension))
            return 'ti-photo';

        if (extension === '.pdf')
            return 'ti-file-type-pdf';

        if (['.zip', '.rar', '.7z', '.tar', '.gz'].includes(extension))
            return 'ti-file-zip';

        if (['.doc', '.docx', '.odt', '.rtf'].includes(extension))
            return 'ti-file-type-doc';

        if (['.xls', '.xlsx', '.ods', '.csv'].includes(extension))
            return 'ti-file-spreadsheet';

        if (type.startsWith('audio/'))
            return 'ti-music';

        if (type.startsWith('video/'))
            return 'ti-video';

        if (type.startsWith('text/') || ['.txt', '.md', '.log'].includes(extension))
            return 'ti-file-text';

        return 'ti-file';
    };

    const isImageFile = file => (
        (typeof file.type === 'string' && file.type.startsWith('image/'))
        || ['.jpg', '.jpeg', '.png', '.gif', '.webp', '.svg', '.bmp'].includes(fileExtension(file.name))
    );

    const hasDraggedFiles = event => {
        const transfer = event.dataTransfer;
        if (!transfer)
            return false;

        const types = Array.from(transfer.types || []).map(type => String(type).toLowerCase());
        return types.includes('files') || types.includes('application/x-moz-file');
    };

    const createProgress = form => {
        const widget = form.querySelector('[data-attachment-upload]');
        const container = widget ? widget.querySelector('[data-attachment-progress]') : null;
        const bar = widget ? widget.querySelector('[data-attachment-progress-bar]') : null;
        const track = container ? container.querySelector('[role="progressbar"]') : null;
        const text = widget ? widget.querySelector('[data-attachment-progress-text]') : null;
        const message = widget ? widget.querySelector('[data-attachment-message]') : null;

        return {
            start() {
                if (message) {
                    message.textContent = '';
                    message.hidden = true;
                    message.classList.remove('is-error');
                }

                if (!container)
                    return;

                container.hidden = false;

                if (bar)
                    bar.style.width = '0%';

                if (track)
                    track.setAttribute('aria-valuenow', '0');

                if (text) {
                    text.textContent = replaceTokens(t('uploadingProgress', 'Uploading {percent}% ({loaded} of {total})'), {
                        percent: 0,
                        loaded: formatBytes(0),
                        total: formatBytes(0),
                    });
                }
            },
            update(loaded, total) {
                const percent = total > 0 ? Math.min(100, Math.max(0, Math.round((loaded / total) * 100))) : 0;

                if (bar)
                    bar.style.width = percent + '%';

                if (track)
                    track.setAttribute('aria-valuenow', String(percent));

                if (text) {
                    text.textContent = replaceTokens(t('uploadingProgress', 'Uploading {percent}% ({loaded} of {total})'), {
                        percent: percent,
                        loaded: formatBytes(loaded),
                        total: formatBytes(total),
                    });
                }
            },
            processing() {
                if (text)
                    text.textContent = t('processingUpload', 'Processing upload…');
            },
            hide() {
                if (container)
                    container.hidden = true;
            },
        };
    };

    const makeError = (message, status, data, response) => {
        const error = new Error(message);
        error.name = 'AjaxError';
        error.status = status || 0;
        error.data = data ?? null;
        error.response = response || { status: status || 0, redirected: false, url: '' };
        return error;
    };

    const uploadForm = (form, options = {}) => new Promise((resolve, reject) => {
        if (typeof XMLHttpRequest === 'undefined') {
            reject(makeError(t('requestFailed', 'Request failed. Please try again.'), 0, null));
            return;
        }

        const xhr = new XMLHttpRequest();
        const action = form.getAttribute('action') || window.location.href;
        let requestUrl = action;

        try {
            requestUrl = new URL(action, window.location.href).href;
        } catch (error) {
            requestUrl = action;
        }

        const progress = createProgress(form);
        progress.start();
        xhr.open('POST', action, true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.setRequestHeader('Accept', 'application/json, text/html;q=0.9, */*;q=0.8');

        xhr.upload.addEventListener('progress', event => {
            if (!event.lengthComputable)
                return;

            progress.update(event.loaded, event.total);

            if (typeof options.onProgress === 'function')
                options.onProgress(event);
        });

        xhr.upload.addEventListener('load', () => {
            progress.processing();
        });

        xhr.addEventListener('load', () => {
            progress.hide();
            const contentType = xhr.getResponseHeader('Content-Type') || '';
            let data = null;

            if (contentType.toLowerCase().includes('application/json')) {
                try {
                    data = JSON.parse(xhr.responseText);
                } catch (error) {
                    data = null;
                }
            }

            const responseURL = xhr.responseURL || '';

            if (xhr.status >= 200 && xhr.status < 300) {
                resolve({ data: data, status: xhr.status, responseURL: responseURL });
                return;
            }

            const message = data && (data.error || data.message)
                ? String(data.error || data.message)
                : t('uploadFailed', 'Upload failed. Please try again.');

            reject(makeError(message, xhr.status, data, {
                status: xhr.status,
                redirected: responseURL !== '' && responseURL !== requestUrl,
                url: responseURL,
            }));
        });

        xhr.addEventListener('error', () => {
            progress.hide();
            reject(makeError(t('networkError', 'Network error. Please try again.'), 0, null));
        });

        xhr.addEventListener('abort', () => {
            progress.hide();
            reject(makeError(t('requestFailed', 'Request failed. Please try again.'), 0, null));
        });

        xhr.send(options.body instanceof FormData ? options.body : new FormData(form));
    });

    window.BB = Object.assign(window.BB || {}, { uploadForm: uploadForm });

    const setWidgetMessage = (widget, message) => {
        if (!widget)
            return;

        const element = widget.querySelector('[data-attachment-message]');

        if (!element)
            return;

        element.textContent = message;
        element.hidden = message === '';
        element.classList.toggle('is-error', message !== '');
    };

    const showUploadError = (widget, message) => {
        setWidgetMessage(widget, message);

        if (typeof toast === 'function')
            toast(message, 4, '255, 53, 53');
    };

    document.querySelectorAll('[data-attachment-upload]').forEach(widget => {
        const input = widget.querySelector('input[type="file"]');
        const list = widget.querySelector('[data-attachment-selected]');
        const summary = widget.querySelector('[data-attachment-summary]');
        const toolbar = widget.querySelector('[data-attachment-toolbar]');
        const form = widget.closest('form');

        if (!input || !list)
            return;

        const maxFiles = parseInt(widget.dataset.maxFiles, 10) || 0;
        const maxSizeKb = parseInt(widget.dataset.maxSizeKb, 10) || 0;
        const maxSizeBytes = maxSizeKb > 0 ? maxSizeKb * 1024 : 0;
        const maxSizeLabel = widget.dataset.maxSizeLabel || (maxSizeKb + ' KB');
        const acceptedExtensions = (input.getAttribute('accept') || '')
            .split(',')
            .map(value => value.trim().toLowerCase())
            .filter(value => value.startsWith('.'));
        const canEdit = typeof DataTransfer !== 'undefined';
        const editor = form ? form.querySelector('[data-editor] textarea') : null;
        let entries = [];
        let nextID = 1;
        let syncingInput = false;
        let dragDepth = 0;

        const clearMessage = () => setWidgetMessage(widget, '');

        const syncInput = () => {
            if (!canEdit)
                return;

            const transfer = new DataTransfer();
            entries.forEach(entry => {
                try {
                    transfer.items.add(entry.file);
                } catch (error) {
                    // Ignore files the browser refuses to re-add.
                }
            });

            syncingInput = true;

            try {
                input.files = transfer.files;
            } catch (error) {
                // Fall back to the native selection.
            }

            syncingInput = false;

            if (entries.length === 0) {
                try {
                    input.value = '';
                } catch (error) {
                    // Ignore cleanup failures.
                }
            }
        };

        const render = () => {
            list.replaceChildren();

            entries.forEach(entry => {
                const item = document.createElement('li');
                item.className = 'attachment-selected-item';

                const thumb = document.createElement('span');
                thumb.className = 'attachment-selected-thumb';

                if (entry.url !== '') {
                    const image = document.createElement('img');
                    image.src = entry.url;
                    image.alt = '';
                    image.loading = 'lazy';
                    image.addEventListener('error', () => {
                        thumb.replaceChildren(createIcon(fileIcon(entry.file)));
                    });
                    thumb.appendChild(image);
                } else {
                    thumb.appendChild(createIcon(fileIcon(entry.file)));
                }

                const body = document.createElement('span');
                body.className = 'attachment-selected-body';

                const name = document.createElement('span');
                name.className = 'attachment-selected-name';
                name.textContent = entry.file.name;
                name.title = entry.file.name;

                const size = document.createElement('span');
                size.className = 'attachment-selected-size';
                size.textContent = formatBytes(entry.file.size);

                body.append(name, size);

                const actions = document.createElement('span');
                actions.className = 'attachment-selected-actions';

                if (canEdit && editor) {
                    const insert = document.createElement('button');
                    insert.type = 'button';
                    insert.className = 'attachment-selected-action attachment-selected-insert';
                    insert.title = t('insertAttachmentAtCursor', 'Insert at cursor');
                    insert.setAttribute('aria-label', replaceTokens(t('insertAttachmentAtCursor', 'Insert at cursor'), { name: entry.file.name }));
                    insert.append(createIcon('ti-plus'), document.createTextNode(t('insertAttachment', 'Insert')));
                    insert.addEventListener('click', () => {
                        insertToken(entry.id);
                    });
                    actions.appendChild(insert);
                }

                if (canEdit) {
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'attachment-selected-action attachment-selected-remove';
                    remove.title = replaceTokens(t('removeAttachment', 'Remove {name}'), { name: entry.file.name });
                    remove.setAttribute('aria-label', replaceTokens(t('removeAttachment', 'Remove {name}'), { name: entry.file.name }));
                    remove.appendChild(createIcon('ti-x'));
                    remove.addEventListener('click', () => {
                        removeEntry(entry.id);
                    });
                    actions.appendChild(remove);
                }

                item.append(thumb, body, actions);
                list.appendChild(item);
            });

            list.hidden = entries.length === 0;

            if (toolbar)
                toolbar.hidden = entries.length === 0;

            if (summary) {
                const totalSize = entries.reduce((total, entry) => total + entry.file.size, 0);
                summary.textContent = replaceTokens(t('selectedSummary', '{count} of {max} files · {size}'), {
                    count: entries.length,
                    max: maxFiles > 0 ? maxFiles : 0,
                    size: formatBytes(totalSize),
                });
            }
        };

        const clearEntries = () => {
            entries.forEach(entry => {
                if (entry.url !== '')
                    URL.revokeObjectURL(entry.url);
            });
            entries = [];
            syncInput();
            render();
            clearMessage();
            const progress = widget.querySelector('[data-attachment-progress]');

            if (progress)
                progress.hidden = true;
        };

        const addFiles = fileList => {
            const files = Array.from(fileList || []);

            if (files.length === 0)
                return;

            if (!canEdit) {
                entries.forEach(entry => {
                    if (entry.url !== '')
                        URL.revokeObjectURL(entry.url);
                });
                entries = files.map(file => ({ id: nextID++, file: file, url: isImageFile(file) ? URL.createObjectURL(file) : '' }));
                render();
                return;
            }

            let added = 0;
            let tooMany = false;
            let tooLarge = false;
            let invalidType = false;

            files.forEach(file => {
                if (maxFiles > 0 && entries.length >= maxFiles) {
                    tooMany = true;
                    return;
                }

                if (maxSizeBytes > 0 && file.size > maxSizeBytes) {
                    tooLarge = true;
                    return;
                }

                const extension = fileExtension(file.name);

                if (acceptedExtensions.length > 0 && !acceptedExtensions.includes(extension)) {
                    invalidType = true;
                    return;
                }

                const duplicate = entries.some(entry => (
                    entry.file.name === file.name
                    && entry.file.size === file.size
                    && (entry.file.lastModified || 0) === (file.lastModified || 0)
                ));

                if (duplicate)
                    return;

                let url = '';

                if (isImageFile(file)) {
                    try {
                        url = URL.createObjectURL(file);
                    } catch (error) {
                        url = '';
                    }
                }

                entries.push({ id: nextID++, file: file, url: url });
                added++;
            });

            if (added > 0)
                syncInput();

            render();

            if (invalidType) {
                setWidgetMessage(widget, t('invalidAttachmentType', 'Some files have an unsupported type and were skipped.'));
            } else if (tooLarge) {
                setWidgetMessage(widget, replaceTokens(t('tooLargeAttachments', 'Some files are larger than {size}.'), { size: maxSizeLabel }));
            } else if (tooMany) {
                setWidgetMessage(widget, replaceTokens(t('tooManyAttachments', 'Too many files selected. The limit is {count}.'), { count: maxFiles }));
            } else if (added > 0) {
                clearMessage();
            }
        };

        const renumberTokens = removedNumber => {
            if (!form)
                return;

            form.querySelectorAll('[data-editor] textarea').forEach(textarea => {
                const previous = textarea.value;
                const updated = previous.replace(/\{\{attachment:(\d+)\}\}/g, (match, digits) => {
                    const number = parseInt(digits, 10);

                    if (number === removedNumber)
                        return '';

                    if (number > removedNumber)
                        return '{{attachment:' + (number - 1) + '}}';

                    return match;
                });

                if (updated !== previous) {
                    textarea.value = updated;
                    textarea.dispatchEvent(new Event('input', { bubbles: true }));
                }
            });
        };

        const removeEntry = id => {
            const index = entries.findIndex(entry => entry.id === id);

            if (index < 0)
                return;

            const [removed] = entries.splice(index, 1);

            if (removed.url !== '')
                URL.revokeObjectURL(removed.url);

            renumberTokens(index + 1);
            syncInput();
            render();
            clearMessage();
        };

        const insertToken = id => {
            if (!editor)
                return;

            const index = entries.findIndex(entry => entry.id === id);

            if (index < 0)
                return;

            const token = '{{attachment:' + (index + 1) + '}}';
            const start = editor.selectionStart ?? editor.value.length;
            const end = editor.selectionEnd ?? start;

            editor.value = editor.value.slice(0, start) + token + editor.value.slice(end);

            const cursor = start + token.length;
            editor.focus();
            editor.setSelectionRange(cursor, cursor);
            editor.dispatchEvent(new Event('input', { bubbles: true }));
        };

        input.addEventListener('change', () => {
            if (syncingInput)
                return;

            if (!input.files || input.files.length === 0) {
                entries.forEach(entry => {
                    if (entry.url !== '')
                        URL.revokeObjectURL(entry.url);
                });
                entries = [];
                render();
                clearMessage();
                return;
            }

            addFiles(input.files);
        });

        widget.addEventListener('dragenter', event => {
            if (!canEdit || !hasDraggedFiles(event))
                return;

            event.preventDefault();
            dragDepth++;
            widget.classList.add('is-dragover');
        });

        widget.addEventListener('dragover', event => {
            if (!canEdit || !hasDraggedFiles(event))
                return;

            event.preventDefault();

            if (event.dataTransfer)
                event.dataTransfer.dropEffect = 'copy';

            widget.classList.add('is-dragover');
        });

        widget.addEventListener('dragleave', () => {
            dragDepth = Math.max(0, dragDepth - 1);

            if (dragDepth === 0)
                widget.classList.remove('is-dragover');
        });

        widget.addEventListener('drop', event => {
            if (!canEdit || !hasDraggedFiles(event))
                return;

            event.preventDefault();
            event.stopPropagation();
            dragDepth = 0;
            widget.classList.remove('is-dragover');
            addFiles(event.dataTransfer ? event.dataTransfer.files : []);
        });

        registry.set(widget, { addFiles: addFiles, clear: clearEntries });
        render();
    });

    const findEditorWidget = target => {
        if (!(target instanceof Element))
            return null;

        const editor = target.closest('[data-editor]');

        if (!editor)
            return null;

        const form = editor.closest('form');

        if (!form)
            return null;

        const widget = form.querySelector('[data-attachment-upload]');
        const api = widget ? registry.get(widget) : null;

        return api ? { editor: editor, widget: widget, api: api } : null;
    };

    document.addEventListener('dragover', event => {
        if (!hasDraggedFiles(event))
            return;

        const target = findEditorWidget(event.target);

        if (!target)
            return;

        event.preventDefault();

        if (event.dataTransfer)
            event.dataTransfer.dropEffect = 'copy';

        target.widget.classList.add('is-dragover');
    });

    document.addEventListener('dragleave', event => {
        const target = findEditorWidget(event.target);

        if (target)
            target.widget.classList.remove('is-dragover');
    });

    document.addEventListener('drop', event => {
        if (!hasDraggedFiles(event))
            return;

        const target = findEditorWidget(event.target);

        if (!target)
            return;

        event.preventDefault();
        target.widget.classList.remove('is-dragover');
        target.api.addFiles(event.dataTransfer ? event.dataTransfer.files : []);
    });

    document.addEventListener('paste', event => {
        const target = findEditorWidget(event.target);

        if (!target || !event.clipboardData)
            return;

        let files = Array.from(event.clipboardData.files || []);

        if (files.length === 0 && event.clipboardData.items) {
            files = [];
            Array.from(event.clipboardData.items).forEach(item => {
                if (item.kind === 'file') {
                    const file = item.getAsFile();

                    if (file)
                        files.push(file);
                }
            });
        }

        if (files.length === 0)
            return;

        event.preventDefault();
        target.api.addFiles(files);
    });

    document.addEventListener('submit', event => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement))
            return;

        if (form.id === 'fast-reply-form' || form.hasAttribute('data-inline-edit-form'))
            return;

        const widget = form.querySelector('[data-attachment-upload]');

        if (!widget)
            return;

        const input = widget.querySelector('input[type="file"]');

        if (!input || !input.files || input.files.length === 0)
            return;

        if (form.dataset.attachmentUploading === '1') {
            event.preventDefault();
            return;
        }

        if (!window.BB || typeof window.BB.uploadForm !== 'function')
            return;

        event.preventDefault();
        form.dataset.attachmentUploading = '1';

        const buttons = Array.from(form.querySelectorAll('button[type="submit"], input[type="submit"]'));
        const buttonStates = buttons.map(button => ({ button: button, disabled: button.disabled }));

        buttons.forEach(button => {
            button.disabled = true;
        });

        const restoreForm = () => {
            delete form.dataset.attachmentUploading;
            buttonStates.forEach(state => {
                state.button.disabled = state.disabled;
            });
        };

        window.BB.uploadForm(form).then(result => {
            const data = result ? result.data : null;

            if (data && (data.error || data.ok === false)) {
                showUploadError(widget, String(data.error || data.message || t('uploadFailed', 'Upload failed. Please try again.')));
                restoreForm();
                return;
            }

            const destination = data && (data.redirect || data.thread_url || data.post_url)
                ? String(data.redirect || data.thread_url || data.post_url)
                : '';

            if (destination !== '') {
                window.location.assign(destination);
                return;
            }

            if (result && result.responseURL && result.responseURL !== window.location.href) {
                window.location.assign(result.responseURL);
                return;
            }

            window.location.reload();
        }).catch(error => {
            if (error && error.data && error.data.redirect) {
                window.location.assign(String(error.data.redirect));
                return;
            }

            showUploadError(widget, error && error.message
                ? error.message
                : t('uploadFailed', 'Upload failed. Please try again.'));
            restoreForm();
        });
    });
})();
