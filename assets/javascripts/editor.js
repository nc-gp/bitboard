(() => {
    const draftPrefix = 'bitboard-editor-draft:';
    const draftMaxAge = 1000 * 60 * 60 * 24 * 30;
    const initialized = new WeakSet();
    let mentionMenuCounter = 0;
    const mentionDismissers = new Set();
    const dismissMentionMenus = () => {
        [...mentionDismissers].forEach(dismiss => dismiss());
    };

    document.addEventListener('scroll', event => {
        if (event.target instanceof Element && event.target.closest('.bb-mention-menu'))
            return;

        dismissMentionMenus();
    }, true);
    window.addEventListener('resize', dismissMentionMenus);

    const initEditor = editor => {
        if (initialized.has(editor))
            return;

        initialized.add(editor);

        const i18n = () => window.BB_I18N || {};
        const t = (key, fallback) => i18n()[key] || fallback;

        const notify = (message, rgb = '255, 53, 53') => {
            if (typeof toast === 'function')
                toast(message, 4, rgb);
        };

        const textarea = editor.querySelector('textarea');
        const preview = editor.querySelector('.bb-editor-preview');
        const status = editor.querySelector('.bb-editor-status');
        const draftBar = editor.querySelector('.bb-editor-draft');
        const previewToggle = editor.querySelector('[data-editor-action="preview"]');
        const form = textarea ? textarea.closest('form') : null;

        if (!textarea || !form)
            return;

        const draftKey = editor.dataset.draftKey ? draftPrefix + editor.dataset.draftKey : '';
        const previewUrl = editor.dataset.previewUrl || '';
        const titleInput = form.querySelector('[name="thread_title"]');
        const prefixInput = form.querySelector('[name="prefix_id"]');

        let suppressSave = false;
        let draftTimer = null;
        let previewTimer = null;
        let previewing = false;

        if (preview)
            textarea.insertAdjacentElement('afterend', preview);

        const items = [...editor.querySelectorAll('[data-editor-action]')];

        const setStatus = text => {
            if (status)
                status.textContent = text;
        };

        const dispatchInput = () => {
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        };

        const wrapSelection = (before, after) => {
            const value = textarea.value;
            const start = textarea.selectionStart;
            const end = textarea.selectionEnd;
            const selected = value.slice(start, end);
            const replacement = before + selected + after;

            textarea.value = value.slice(0, start) + replacement + value.slice(end);

            const cursorStart = start + before.length;
            const cursorEnd = cursorStart + selected.length;

            textarea.focus();
            textarea.setSelectionRange(cursorStart, cursorEnd);
            dispatchInput();
        };

        const applyLinePrefix = prefix => {
            const value = textarea.value;
            const start = textarea.selectionStart;
            const end = textarea.selectionEnd;

            const lineStart = value.lastIndexOf('\n', start - 1) + 1;
            let lineEnd = value.indexOf('\n', end);

            if (lineEnd === -1)
                lineEnd = value.length;

            const block = value.slice(lineStart, lineEnd);
            const lines = block.split('\n');
            const allPrefixed = lines.every(line => line.startsWith(prefix));

            const updated = lines.map(line => {
                if (allPrefixed)
                    return line.slice(prefix.length);

                if (line.trim() === '')
                    return line;

                return prefix + line;
            }).join('\n');

            textarea.value = value.slice(0, lineStart) + updated + value.slice(lineEnd);

            const delta = updated.length - block.length;
            textarea.focus();
            textarea.setSelectionRange(Math.max(lineStart, start + (allPrefixed ? -prefix.length : prefix.length)), Math.max(lineStart, end + delta));
            dispatchInput();
        };

        const insertLink = () => {
            const value = textarea.value;
            const start = textarea.selectionStart;
            const end = textarea.selectionEnd;
            const selected = value.slice(start, end) || t('linkText', 'link text');
            const url = window.prompt(t('linkUrl', 'Link URL'), 'https://');

            if (!url)
                return;

            const replacement = '[' + selected + '](' + url.trim() + ')';

            textarea.value = value.slice(0, start) + replacement + value.slice(end);
            textarea.focus();
            textarea.setSelectionRange(start + replacement.length, start + replacement.length);
            dispatchInput();
        };

        const exitPreview = () => {
            if (!previewing)
                return;

            previewing = false;
            editor.classList.remove('is-previewing');
            textarea.hidden = false;

            if (preview)
                preview.hidden = true;

            if (previewToggle) {
                previewToggle.setAttribute('aria-pressed', 'false');
                previewToggle.title = t('showPreview', 'Show preview');
                previewToggle.setAttribute('aria-label', t('showPreview', 'Show preview'));
                previewToggle.classList.remove('is-active');
                previewToggle.innerHTML = '<i class="ti ti-eye" aria-hidden="true"></i>';
            }
        };

        const renderPreview = async () => {
            if (!preview || !previewUrl)
                return;

            preview.hidden = false;
            preview.innerHTML = '<p class="bb-editor-preview-empty">' + t('loadingPreview', 'Loading preview…') + '</p>';

            try {
                const body = new URLSearchParams();
                body.set('content', textarea.value);

                const data = await BB.ajax(previewUrl, {
                    method: 'POST',
                    body: body,
                    responseType: 'json'
                });

                preview.innerHTML = data && data.html
                    ? data.html
                    : '<p class="bb-editor-preview-empty">' + t('nothingPreview', 'Nothing to preview yet.') + '</p>';

                if (data && data.html)
                    renderPreviewAttachments();
            } catch (error) {
                preview.innerHTML = '<p class="bb-editor-preview-empty">' + t('previewFailed', 'Unable to render the preview.') + '</p>';
                notify(error && error.message ? error.message : t('previewFailed', 'Unable to render the preview.'));
            }
        };

        const renderPreviewAttachments = () => {
            if (!preview)
                return;

            const upload = form.querySelector('[data-attachment-upload] input[type="file"]');
            const files = upload && upload.files ? Array.from(upload.files) : [];
            const walker = document.createTreeWalker(preview, NodeFilter.SHOW_TEXT);
            const textNodes = [];

            while (walker.nextNode())
                textNodes.push(walker.currentNode);

            textNodes.forEach(node => {
                if (!node.nodeValue || !node.nodeValue.includes('{{attachment:'))
                    return;

                const fragment = document.createDocumentFragment();
                const pattern = /\{\{attachment:(\d+)\}\}/g;
                let cursor = 0;
                let match;

                while ((match = pattern.exec(node.nodeValue)) !== null) {
                    if (match.index > cursor)
                        fragment.appendChild(document.createTextNode(node.nodeValue.slice(cursor, match.index)));

                    const index = parseInt(match[1], 10) - 1;
                    const file = files[index];
                    const chip = document.createElement('span');
                    chip.className = 'bb-editor-attachment-preview';

                    const icon = document.createElement('i');
                    icon.className = 'ti ti-paperclip';
                    icon.setAttribute('aria-hidden', 'true');

                    const label = document.createElement('span');
                    label.textContent = file ? file.name : 'Attachment ' + (index + 1);

                    chip.append(icon, label);
                    fragment.appendChild(chip);
                    cursor = pattern.lastIndex;
                }

                if (cursor < node.nodeValue.length)
                    fragment.appendChild(document.createTextNode(node.nodeValue.slice(cursor)));

                if (node.parentNode)
                    node.parentNode.replaceChild(fragment, node);
            });
        };

        const togglePreview = () => {
            if (previewing) {
                exitPreview();
                return;
            }

            previewing = true;
            editor.classList.add('is-previewing');
            textarea.hidden = true;

            if (previewToggle) {
                previewToggle.setAttribute('aria-pressed', 'true');
                previewToggle.title = t('hidePreview', 'Hide preview');
                previewToggle.setAttribute('aria-label', t('hidePreview', 'Hide preview'));
                previewToggle.classList.add('is-active');
                previewToggle.innerHTML = '<i class="ti ti-eye-off" aria-hidden="true"></i>';
            }

            renderPreview();
        };

        const readDraft = () => {
            if (!draftKey)
                return null;

            try {
                const raw = window.localStorage.getItem(draftKey);
                const draft = raw ? JSON.parse(raw) : null;

                if (!draft || typeof draft !== 'object')
                    return null;

                if (draft.savedAt && Date.now() - draft.savedAt > draftMaxAge) {
                    window.localStorage.removeItem(draftKey);
                    return null;
                }

                return draft;
            } catch (error) {
                return null;
            }
        };

        const collectDraft = () => ({
            content: textarea.value,
            title: titleInput ? titleInput.value : '',
            prefix: prefixInput ? prefixInput.value : '',
            savedAt: Date.now()
        });

        const draftIsEmpty = draft => draft.content.trim() === ''
            && (!titleInput || draft.title.trim() === '');

        const saveDraftNow = () => {
            if (!draftKey || suppressSave)
                return;

            const draft = collectDraft();

            if (draftIsEmpty(draft)) {
                window.localStorage.removeItem(draftKey);
                setStatus('');
                return;
            }

            try {
                window.localStorage.setItem(draftKey, JSON.stringify(draft));
                const savedTime = new Date(draft.savedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                setStatus(t('draftSaved', 'Draft saved {time}').replace('{time}', savedTime));
            } catch (error) {
                // Ignore quota and privacy-mode failures.
            }
        };

        const scheduleSave = () => {
            suppressSave = false;

            if (draftTimer)
                window.clearTimeout(draftTimer);

            draftTimer = window.setTimeout(saveDraftNow, 400);
        };

        const clearDraft = () => {
            suppressSave = true;

            if (draftTimer)
                window.clearTimeout(draftTimer);

            if (draftKey) {
                try {
                    window.localStorage.removeItem(draftKey);
                } catch (error) {
                    // Ignore storage failures.
                }
            }

            if (draftBar)
                draftBar.hidden = true;

            setStatus('');
        };

        const restoreDraft = draft => {
            if (!draft)
                return;

            textarea.value = typeof draft.content === 'string' ? draft.content : '';

            if (titleInput && typeof draft.title === 'string')
                titleInput.value = draft.title;

            if (prefixInput && typeof draft.prefix === 'string') {
                const option = [...prefixInput.options].find(item => item.value === draft.prefix);
                if (option)
                    prefixInput.value = draft.prefix;
            }

            if (draftBar)
                draftBar.hidden = true;

            setStatus(t('draftRestored', 'Draft restored.'));
            dispatchInput();
            textarea.focus();
        };

        const showDraftNotice = draft => {
            if (!draftBar || !draft)
                return;

            const differs = (draft.content || '') !== textarea.value
                || (titleInput && (draft.title || '') !== titleInput.value);

            if (!differs)
                return;

            const saved = draft.savedAt
                ? new Date(draft.savedAt).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })
                : t('draftEarlier', 'earlier');

            const text = draftBar.querySelector('.bb-editor-draft-text');
            if (text)
                text.textContent = t('draftSavedAt', 'Draft saved {date}.').replace('{date}', saved);

            draftBar.hidden = false;
        };

        const mentionUrl = editor.dataset.mentionUrl || '';
        let mentionMenu = null;
        let mentionItems = [];
        let mentionIndex = -1;
        let mentionRange = null;
        let mentionTimer = 0;
        let mentionController = null;
        let mentionRequestId = 0;
        let lastMentionQuery = '';
        const mentionCache = new Map();

        const ensureMentionMenu = () => {
            if (mentionMenu)
                return mentionMenu;

            mentionMenu = document.createElement('div');
            mentionMenu.className = 'bb-mention-menu';
            mentionMenu.id = 'bb-mention-menu-' + (++mentionMenuCounter);
            mentionMenu.hidden = true;
            mentionMenu.setAttribute('role', 'listbox');
            mentionMenu.setAttribute('aria-label', t('mentionSuggestions', 'Mention suggestions'));
            mentionMenu.addEventListener('pointerdown', event => {
                if (event.target instanceof Element && event.target.closest('[data-mention-index]'))
                    event.preventDefault();
            });
            mentionMenu.addEventListener('click', event => {
                const option = event.target instanceof Element ? event.target.closest('[data-mention-index]') : null;

                if (!option)
                    return;

                event.preventDefault();
                selectMention(parseInt(option.dataset.mentionIndex || '-1', 10));
            });
            editor.appendChild(mentionMenu);

            return mentionMenu;
        };

        const caretPosition = position => {
            const mirror = document.createElement('div');
            const style = mirror.style;
            const computed = window.getComputedStyle(textarea);
            const properties = [
                'boxSizing', 'overflowX', 'overflowY', 'borderTopWidth', 'borderRightWidth',
                'borderBottomWidth', 'borderLeftWidth', 'borderStyle', 'paddingTop', 'paddingRight',
                'paddingBottom', 'paddingLeft', 'fontStyle', 'fontVariant', 'fontWeight', 'fontStretch',
                'fontSize', 'fontSizeAdjust', 'lineHeight', 'fontFamily', 'textAlign', 'textTransform',
                'textIndent', 'textDecoration', 'letterSpacing', 'wordSpacing', 'tabSize', 'MozTabSize'
            ];

            style.position = 'absolute';
            style.visibility = 'hidden';
            style.whiteSpace = 'pre-wrap';
            style.wordWrap = 'break-word';
            style.top = '0';
            style.left = '-9999px';
            style.height = 'auto';
            properties.forEach(property => {
                if (property in computed)
                    style[property] = computed[property];
            });
            style.width = textarea.getBoundingClientRect().width + 'px';
            mirror.textContent = textarea.value.slice(0, position);

            const marker = document.createElement('span');
            marker.textContent = textarea.value.slice(position) || '\u200b';
            mirror.appendChild(marker);
            document.body.appendChild(mirror);

            const markerRect = marker.getBoundingClientRect();
            const mirrorRect = mirror.getBoundingClientRect();
            const textareaRect = textarea.getBoundingClientRect();
            const coords = {
                left: textareaRect.left + (markerRect.left - mirrorRect.left) - textarea.scrollLeft,
                top: textareaRect.top + (markerRect.top - mirrorRect.top) - textarea.scrollTop,
                bottom: textareaRect.top + (markerRect.bottom - mirrorRect.top) - textarea.scrollTop
            };

            mirror.remove();

            return coords;
        };

        const positionMentionMenu = position => {
            if (!mentionMenu || mentionMenu.hidden)
                return;

            const coords = caretPosition(position);
            const rect = mentionMenu.getBoundingClientRect();
            const margin = 8;
            const viewportWidth = document.documentElement.clientWidth || window.innerWidth;
            const viewportHeight = document.documentElement.clientHeight || window.innerHeight;
            const left = Math.min(Math.max(margin, coords.left), Math.max(margin, viewportWidth - rect.width - margin));
            let top = coords.bottom + 4;

            if (top + rect.height > viewportHeight - margin) {
                const above = coords.top - rect.height - 4;

                top = above >= margin
                    ? above
                    : Math.max(margin, viewportHeight - rect.height - margin);
            }

            mentionMenu.style.left = Math.round(left) + 'px';
            mentionMenu.style.top = Math.round(top) + 'px';
        };

        const updateActiveMention = () => {
            if (!mentionMenu)
                return;

            const options = [...mentionMenu.querySelectorAll('[data-mention-index]')];

            options.forEach((option, index) => {
                const active = index === mentionIndex;
                option.classList.toggle('is-active', active);
                option.setAttribute('aria-selected', active ? 'true' : 'false');

                if (active) {
                    textarea.setAttribute('aria-activedescendant', option.id);
                    const optionTop = option.offsetTop;
                    const optionBottom = optionTop + option.offsetHeight;

                    if (optionTop < mentionMenu.scrollTop)
                        mentionMenu.scrollTop = optionTop;
                    else if (optionBottom > mentionMenu.scrollTop + mentionMenu.clientHeight)
                        mentionMenu.scrollTop = optionBottom - mentionMenu.clientHeight;
                }
            });

            if (mentionIndex < 0)
                textarea.removeAttribute('aria-activedescendant');
        };

        const hideMentionMenu = () => {
            if (mentionTimer) {
                window.clearTimeout(mentionTimer);
                mentionTimer = 0;
            }

            if (mentionController) {
                mentionController.abort();
                mentionController = null;
            }

            mentionRequestId++;
            lastMentionQuery = '';
            mentionItems = [];
            mentionIndex = -1;
            mentionRange = null;

            if (mentionMenu) {
                mentionMenu.hidden = true;
                mentionMenu.replaceChildren();
            }

            textarea.setAttribute('aria-expanded', 'false');
            textarea.removeAttribute('aria-activedescendant');
            mentionDismissers.delete(hideMentionMenu);
        };

        const renderMentionLoading = range => {
            const menu = ensureMentionMenu();
            mentionItems = [];
            mentionIndex = -1;
            mentionRange = range;
            menu.replaceChildren();

            const loading = document.createElement('div');
            loading.className = 'bb-mention-empty';
            loading.textContent = t('mentionLoading', 'Searching members…');
            menu.appendChild(loading);
            menu.hidden = false;
            textarea.setAttribute('aria-expanded', 'true');
            textarea.removeAttribute('aria-activedescendant');
            positionMentionMenu(range.end);
            mentionDismissers.add(hideMentionMenu);
        };

        const renderMentionMenu = (users, range, query) => {
            if (users.length === 0 && query === '') {
                hideMentionMenu();
                return;
            }

            const menu = ensureMentionMenu();
            mentionItems = users;
            mentionIndex = users.length > 0 ? 0 : -1;
            mentionRange = range;
            menu.replaceChildren();

            if (users.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'bb-mention-empty';
                empty.textContent = t('mentionNoResults', 'No members found.');
                menu.appendChild(empty);
            } else {
                users.forEach((user, index) => {
                    const option = document.createElement('button');
                    option.type = 'button';
                    option.className = 'bb-mention-option';
                    option.id = menu.id + '-option-' + index;
                    option.dataset.mentionIndex = String(index);
                    option.setAttribute('role', 'option');
                    option.setAttribute('aria-selected', index === mentionIndex ? 'true' : 'false');

                    const avatar = document.createElement('img');
                    avatar.className = 'bb-mention-avatar';
                    avatar.src = typeof user.avatar === 'string' ? user.avatar : '';
                    avatar.alt = '';
                    avatar.loading = 'lazy';
                    avatar.addEventListener('error', () => {
                        avatar.hidden = true;
                    });

                    const name = document.createElement('span');
                    name.className = 'bb-mention-name';
                    name.textContent = '@' + (typeof user.username === 'string' ? user.username : '');

                    option.append(avatar, name);

                    if (typeof user.rank === 'string' && user.rank !== '') {
                        const meta = document.createElement('span');
                        meta.className = 'bb-mention-meta';
                        meta.textContent = user.rank;
                        option.appendChild(meta);
                    }

                    menu.appendChild(option);
                });
            }

            menu.hidden = false;
            textarea.setAttribute('aria-expanded', 'true');
            updateActiveMention();
            positionMentionMenu(range.end);
            mentionDismissers.add(hideMentionMenu);
        };

        const selectMention = index => {
            const user = mentionItems[index];
            const range = mentionRange;

            if (!user || !range || typeof user.username !== 'string' || user.username === '')
                return;

            const insertion = '@' + user.username + ' ';
            const value = textarea.value;
            textarea.value = value.slice(0, range.start) + insertion + value.slice(range.end);
            const cursor = range.start + insertion.length;
            textarea.focus();
            textarea.setSelectionRange(cursor, cursor);
            hideMentionMenu();
            dispatchInput();
        };

        const findMentionQuery = () => {
            const value = textarea.value;
            const caret = textarea.selectionStart;

            if (caret === null || caret !== textarea.selectionEnd)
                return null;

            const before = value.slice(0, caret);
            const match = before.match(/(?:^|[^\p{L}\p{N}_.@-])@([\p{L}\p{N}_.-]{0,31})$/u);

            if (!match)
                return null;

            const query = match[1];

            if (query !== '' && !/^[\p{L}\p{N}]/u.test(query))
                return null;

            return {
                query: query,
                start: caret - query.length - 1,
                end: caret
            };
        };

        const requestMentions = (query, range) => {
            if (!mentionUrl)
                return;

            const key = query.toLowerCase();

            if (mentionCache.has(key)) {
                if (mentionController) {
                    mentionController.abort();
                    mentionController = null;
                }

                mentionRequestId++;
                renderMentionMenu(mentionCache.get(key), range, query);
                return;
            }

            if (mentionController) {
                mentionController.abort();
                mentionController = null;
            }

            const requestId = ++mentionRequestId;
            const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
            mentionController = controller;
            renderMentionLoading(range);

            if (!window.BB || typeof window.BB.ajax !== 'function') {
                hideMentionMenu();
                return;
            }

            const url = new URL(mentionUrl, window.location.href);
            url.searchParams.set('q', query);

            window.BB.ajax(url.toString(), {
                responseType: 'json',
                signal: controller ? controller.signal : undefined
            }).then(data => {
                if (requestId !== mentionRequestId)
                    return;

                mentionController = null;
                const users = data && Array.isArray(data.users) ? data.users : [];
                mentionCache.set(key, users);

                if (mentionCache.size > 40)
                    mentionCache.delete(mentionCache.keys().next().value);

                renderMentionMenu(users, range, query);
            }).catch(error => {
                if (error && error.name === 'AbortError')
                    return;

                if (requestId !== mentionRequestId)
                    return;

                mentionController = null;
                hideMentionMenu();
            });
        };

        const updateMentionQuery = () => {
            if (!mentionUrl)
                return;

            const found = findMentionQuery();

            if (!found) {
                hideMentionMenu();
                return;
            }

            if (mentionMenu && !mentionMenu.hidden && found.query === lastMentionQuery) {
                mentionRange = { start: found.start, end: found.end };
                return;
            }

            lastMentionQuery = found.query;

            if (mentionTimer)
                window.clearTimeout(mentionTimer);

            const range = { start: found.start, end: found.end };
            mentionTimer = window.setTimeout(() => {
                mentionTimer = 0;
                requestMentions(found.query, range);
            }, 150);
        };

        textarea.setAttribute('aria-autocomplete', 'list');
        textarea.setAttribute('aria-expanded', 'false');
        textarea.addEventListener('blur', hideMentionMenu);
        textarea.addEventListener('click', updateMentionQuery);

        items.forEach(item => {
            item.addEventListener('click', event => {
                event.preventDefault();

                const action = item.dataset.editorAction;

                if (action !== 'preview')
                    exitPreview();

                switch (action) {
                    case 'bold':
                        wrapSelection('**', '**');
                        break;
                    case 'italic':
                        wrapSelection('*', '*');
                        break;
                    case 'strike':
                        wrapSelection('~~', '~~');
                        break;
                    case 'code':
                        wrapSelection('`', '`');
                        break;
                    case 'heading':
                        applyLinePrefix('## ');
                        break;
                    case 'quote':
                        applyLinePrefix('> ');
                        break;
                    case 'list':
                        applyLinePrefix('- ');
                        break;
                    case 'ordered':
                        applyLinePrefix('1. ');
                        break;
                    case 'link':
                        insertLink();
                        break;
                    case 'preview':
                        togglePreview();
                        break;
                }
            });
        });

        if (draftBar) {
            draftBar.addEventListener('click', event => {
                const button = event.target.closest('[data-editor-draft]');

                if (!button)
                    return;

                const draft = readDraft();

                if (button.dataset.editorDraft === 'restore')
                    restoreDraft(draft);
                else
                    clearDraft();
            });
        }

        textarea.addEventListener('input', () => {
            scheduleSave();
            updateMentionQuery();

            if (previewing) {
                if (previewTimer)
                    window.clearTimeout(previewTimer);

                previewTimer = window.setTimeout(renderPreview, 350);
            }
        });

        [titleInput, prefixInput].forEach(field => {
            if (!field)
                return;

            field.addEventListener('input', scheduleSave);
            field.addEventListener('change', scheduleSave);
        });

        textarea.addEventListener('keydown', event => {
            if (mentionMenu && !mentionMenu.hidden) {
                if (event.key === 'ArrowDown' && mentionItems.length > 0) {
                    event.preventDefault();
                    mentionIndex = (mentionIndex + 1) % mentionItems.length;
                    updateActiveMention();
                    return;
                }

                if (event.key === 'ArrowUp' && mentionItems.length > 0) {
                    event.preventDefault();
                    mentionIndex = (mentionIndex - 1 + mentionItems.length) % mentionItems.length;
                    updateActiveMention();
                    return;
                }

                if ((event.key === 'Enter' || event.key === 'Tab') && mentionIndex >= 0 && mentionItems.length > 0) {
                    event.preventDefault();
                    selectMention(mentionIndex);
                    return;
                }

                if (event.key === 'Escape') {
                    event.preventDefault();
                    hideMentionMenu();
                    return;
                }
            }

            if (!(event.ctrlKey || event.metaKey) || event.altKey)
                return;

            const key = event.key.toLowerCase();

            if (key === 'b' || key === 'i' || key === 'k') {
                event.preventDefault();
                exitPreview();

                if (key === 'b')
                    wrapSelection('**', '**');
                else if (key === 'i')
                    wrapSelection('*', '*');
                else
                    insertLink();
            }
        });

        form.addEventListener('submit', () => {
            hideMentionMenu();

            if (form.id !== 'fast-reply-form')
                clearDraft();
        });

        document.addEventListener('bb:post-posted', clearDraft);

        window.addEventListener('pagehide', saveDraftNow);
        document.addEventListener('visibilitychange', () => {
            if (document.hidden)
                saveDraftNow();
        });

        showDraftNotice(readDraft());
    };

    const initEditors = root => {
        const container = root && root.querySelectorAll ? root : document;

        if (container.matches && container.matches('[data-editor]'))
            initEditor(container);

        container.querySelectorAll('[data-editor]').forEach(initEditor);
    };

    initEditors(document);
    window.BB = Object.assign(window.BB || {}, { initEditors });
})();
