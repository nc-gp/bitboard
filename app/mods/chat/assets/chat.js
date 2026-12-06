(function () {
    'use strict';

    var root = document.querySelector('[data-bb-chat]');

    if (!root)
        return;

    var dataset = root.dataset;
    var list = root.querySelector('[data-bb-chat-list]');
    var empty = root.querySelector('[data-bb-chat-empty]');
    var form = root.querySelector('[data-bb-chat-form]');
    var input = form ? form.querySelector('input[name="message"]') : null;
    var feedback = root.querySelector('[data-bb-chat-feedback]');
    var online = root.querySelector('[data-bb-chat-online]');
    var people = root.querySelector('[data-bb-chat-people]');
    var typing = root.querySelector('[data-bb-chat-typing]');
    var typingText = root.querySelector('[data-bb-chat-typing-text]');
    var room = root.querySelector('[data-bb-chat-room]');
    var collapse = root.querySelector('[data-bb-chat-collapse]');
    var collapseIcon = root.querySelector('[data-bb-chat-collapse-icon]');
    var emojiButton = root.querySelector('[data-bb-chat-emoji]');
    var emojiPicker = root.querySelector('[data-bb-chat-emoji-picker]');
    var submit = form ? form.querySelector('button[type="submit"]') : null;

    if (!list || !form || !input || !feedback)
        return;

    var urls = {
        messages: dataset.messagesUrl,
        post: dataset.postUrl,
        delete: dataset.deleteUrl,
        typing: dataset.typingUrl,
        login: dataset.loginUrl
    };
    var csrf = dataset.csrf || '';
    var refresh = Math.max(5, parseInt(dataset.refresh, 10) || 10);
    var maxLength = Math.max(1, parseInt(dataset.maxLength, 10) || 500);
    var loading = false;
    var typingSentAt = 0;

    function text(value) {
        return value === null || value === undefined ? '' : String(value);
    }

    function setFeedback(message) {
        feedback.textContent = message || '';
    }

    function nearBottom() {
        return list.scrollTop + list.clientHeight >= list.scrollHeight - 24;
    }

    function scrollToBottom() {
        list.scrollTop = list.scrollHeight;
    }

    function updateEmpty() {
        if (empty)
            empty.hidden = list.querySelectorAll('[data-message-id]').length > 0;
    }

    function createOnlineAvatar(user) {
        var avatar = document.createElement('span');
        avatar.className = 'bb-chat-online-avatar bb-chat-avatar--' + text(user.variant || 0);
        avatar.textContent = text(user.initials) || '?';
        avatar.title = text(user.username);
        avatar.setAttribute('aria-label', text(user.username));

        return avatar;
    }

    function renderOnlineUsers(users) {
        if (!people)
            return;

        people.textContent = '';

        users.forEach(function (user) {
            people.appendChild(createOnlineAvatar(user));
        });
    }

    function createMessage(message) {
        var article = document.createElement('article');
        article.className = 'bb-chat-message' + (message.is_own ? ' is-own' : '');
        article.dataset.messageId = text(message.id);
        article.dataset.userId = text(message.user_id);

        var avatar = document.createElement('div');
        avatar.className = 'bb-chat-avatar bb-chat-avatar--' + text(message.avatar_variant || 0);
        avatar.textContent = text(message.initials) || '?';
        avatar.title = text(message.username);
        avatar.setAttribute('aria-hidden', 'true');

        var content = document.createElement('div');
        content.className = 'bb-chat-content';

        var meta = document.createElement('div');
        meta.className = 'bb-chat-meta';

        var name = document.createElement('strong');
        name.className = 'bb-chat-name';

        if (message.is_own)
            name.textContent = dataset.youLabel || 'You';
        else if (message.username_html)
            name.innerHTML = message.username_html;
        else
            name.textContent = text(message.username);

        var rank = document.createElement('span');
        rank.className = 'bb-chat-rank' + (message.rank_class ? ' ' + message.rank_class : '');
        rank.textContent = text(message.rank);

        if (message.is_own)
            rank.hidden = true;

        var time = document.createElement('time');
        time.className = 'bb-chat-time';
        time.textContent = text(message.time);

        meta.appendChild(name);
        meta.appendChild(rank);
        meta.appendChild(time);

        var bubble = document.createElement('div');
        bubble.className = 'bb-chat-bubble';

        var textElement = document.createElement('p');
        textElement.className = 'bb-chat-text';
        textElement.textContent = text(message.message);

        bubble.appendChild(textElement);

        var actions = document.createElement('div');
        actions.className = 'bb-chat-actions';

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'bb-chat-delete';
        button.dataset.bbChatDelete = text(message.id);
        button.setAttribute('aria-label', dataset.deleteLabel || 'Delete');
        button.innerHTML = '<i class="ti ti-trash" aria-hidden="true"></i>';
        button.hidden = !message.can_delete;

        actions.appendChild(button);
        content.appendChild(meta);
        content.appendChild(bubble);
        content.appendChild(actions);
        article.appendChild(avatar);
        article.appendChild(content);

        return article;
    }

    function render(messages) {
        list.querySelectorAll('[data-message-id]').forEach(function (node) {
            node.remove();
        });

        var fragment = document.createDocumentFragment();

        messages.forEach(function (message) {
            fragment.appendChild(createMessage(message));
        });

        list.appendChild(fragment);

        if (empty)
            list.appendChild(empty);

        updateEmpty();
    }

    async function load() {
        if (loading)
            return;

        loading = true;

        try {
            var response = await fetch(urls.messages, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin'
            });
            var data = await response.json().catch(function () { return {}; });

            if (response.status === 401) {
                window.location.assign(urls.login);
                return;
            }

            if (!response.ok || !data.ok) {
                setFeedback(data.message || dataset.error);
                return;
            }

            var stick = nearBottom();
            var offset = list.scrollTop;
            render(Array.isArray(data.messages) ? data.messages : []);

            if (online && data.online)
                online.textContent = data.online;

            if (Array.isArray(data.online_users))
                renderOnlineUsers(data.online_users);

            if (typing) {
                var typingValue = data.typing || '';
                typing.hidden = typingValue === '';

                if (typingText)
                    typingText.textContent = typingValue;
            }

            if (stick)
                scrollToBottom();
            else
                list.scrollTop = offset;

            setFeedback('');
        } catch (error) {
            setFeedback(dataset.networkError);
        } finally {
            loading = false;
        }
    }

    async function deleteMessage(id) {
        if (!id || !window.confirm(dataset.deleteConfirm))
            return;

        try {
            var response = await fetch(urls.delete, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': csrf,
                    Accept: 'application/json'
                },
                body: new URLSearchParams({ message_id: String(id) })
            });
            var data = await response.json().catch(function () { return {}; });

            if (response.status === 401) {
                window.location.assign(urls.login);
                return;
            }

            if (!response.ok || !data.ok) {
                setFeedback(data.message || dataset.deleteFailed);
                return;
            }

            var node = Array.prototype.slice.call(list.querySelectorAll('[data-message-id]')).filter(function (item) {
                return item.dataset.messageId === String(id);
            })[0];

            if (node)
                node.remove();

            updateEmpty();
            setFeedback('');
        } catch (error) {
            setFeedback(dataset.networkError);
        }
    }

    input.addEventListener('input', function () {
        if (!input.value.trim())
            return;

        var now = Date.now();

        if (now - typingSentAt < 3000)
            return;

        typingSentAt = now;

        fetch(urls.typing, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-Token': csrf,
                Accept: 'application/json'
            },
            body: new URLSearchParams()
        }).catch(function () {
            // Typing hints are best-effort.
        });
    });

    form.addEventListener('submit', async function (event) {
        event.preventDefault();

        var value = input.value.trim();

        if (!value) {
            setFeedback(dataset.emptyMessage);
            input.focus();
            return;
        }

        if (value.length > maxLength) {
            setFeedback(dataset.tooLong);
            return;
        }

        if (submit)
            submit.disabled = true;

        try {
            var response = await fetch(urls.post, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': csrf,
                    Accept: 'application/json'
                },
                body: new URLSearchParams({ message: value })
            });
            var data = await response.json().catch(function () { return {}; });

            if (response.status === 401) {
                window.location.assign(urls.login);
                return;
            }

            if (!response.ok || !data.ok) {
                setFeedback(data.message || dataset.error);
                return;
            }

            input.value = '';

            if (data.message) {
                var stick = nearBottom();
                list.appendChild(createMessage(data.message));
                updateEmpty();

                if (stick)
                    scrollToBottom();
            }

            setFeedback('');
            input.focus();
        } catch (error) {
            setFeedback(dataset.networkError);
        } finally {
            if (submit)
                submit.disabled = false;
        }
    });

    list.addEventListener('click', function (event) {
        var button = event.target.closest('[data-bb-chat-delete]');

        if (!button)
            return;

        deleteMessage(button.getAttribute('data-bb-chat-delete'));
    });

    if (collapse && room) {
        collapse.addEventListener('click', function () {
            var expanded = collapse.getAttribute('aria-expanded') !== 'false';
            var next = !expanded;

            room.hidden = !next;
            collapse.setAttribute('aria-expanded', next ? 'true' : 'false');
            collapse.setAttribute('aria-label', next ? dataset.collapseLabel : dataset.expandLabel);

            if (collapseIcon)
                collapseIcon.className = 'ti ' + (next ? 'ti-chevron-up' : 'ti-chevron-down');
        });
    }

    if (emojiButton && emojiPicker) {
        emojiButton.addEventListener('click', function (event) {
            event.stopPropagation();
            emojiPicker.hidden = !emojiPicker.hidden;
        });

        emojiPicker.addEventListener('click', function (event) {
            var button = event.target.closest('[data-bb-chat-emoji-value]');

            if (!button)
                return;

            input.value += button.getAttribute('data-bb-chat-emoji-value');
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.focus();
            emojiPicker.hidden = true;
        });

        document.addEventListener('click', function (event) {
            if (!emojiPicker.hidden && !emojiPicker.contains(event.target) && event.target !== emojiButton)
                emojiPicker.hidden = true;
        });
    }

    updateEmpty();
    load();
    window.setInterval(load, refresh * 1000);
})();
