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
    var counter = root.querySelector('[data-bb-chat-count]');
    var online = root.querySelector('[data-bb-chat-online]');
    var typing = root.querySelector('[data-bb-chat-typing]');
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
        var count = list.querySelectorAll('[data-message-id]').length;

        if (empty)
            empty.hidden = count > 0;

        if (counter)
            counter.textContent = String(count);
    }

    function createMessage(message) {
        var article = document.createElement('article');
        article.className = 'bb-chat-message';
        article.dataset.messageId = text(message.id);
        article.dataset.userId = text(message.user_id);

        var avatar = document.createElement('img');
        avatar.className = 'bb-chat-avatar';
        avatar.src = text(message.avatar);
        avatar.alt = text(message.username);
        avatar.loading = 'lazy';

        var body = document.createElement('div');
        body.className = 'bb-chat-body';

        var meta = document.createElement('div');
        meta.className = 'bb-chat-meta';

        var name = document.createElement('strong');
        name.className = 'bb-chat-name';

        if (message.username_html)
            name.innerHTML = message.username_html;
        else
            name.textContent = text(message.username);

        var rank = document.createElement('span');
        rank.className = 'bb-chat-rank';
        rank.textContent = text(message.rank);

        meta.appendChild(name);
        meta.appendChild(rank);

        var textElement = document.createElement('p');
        textElement.className = 'bb-chat-text';
        textElement.textContent = text(message.message);

        body.appendChild(meta);
        body.appendChild(textElement);

        var time = document.createElement('time');
        time.className = 'bb-chat-time';
        time.textContent = text(message.time);

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'bb-chat-delete';
        button.dataset.bbChatDelete = text(message.id);
        button.setAttribute('aria-label', dataset.deleteLabel || 'Delete');
        button.innerHTML = '<i class="ti ti-trash" aria-hidden="true"></i>';
        button.hidden = !message.can_delete;

        article.appendChild(avatar);
        article.appendChild(body);
        article.appendChild(time);
        article.appendChild(button);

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

            if (typing)
                typing.textContent = data.typing || '';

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

    updateEmpty();
    load();
    window.setInterval(load, refresh * 1000);
})();
