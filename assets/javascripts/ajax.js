/**
 * Shared AJAX helper for BitBoard.
 *
 * Usage:
 *   const data = await BB.ajax('/like', { method: 'POST', body: formData });
 *   const html = await BB.ajax('/search', { responseType: 'text' });
 *
 * Options:
 *   method        HTTP method (default GET)
 *   body          FormData, URLSearchParams, string, Blob, or plain object (JSON)
 *   headers       extra request headers
 *   responseType  'auto' (default), 'json', 'text', or 'html'
 *   csrf          attach X-CSRF-Token for non-GET requests (default true)
 *   notify        show a toast when the request fails (default false)
 *   busy          element or selector to mark busy while the request runs
 *   ...           other fetch() options such as signal, cache, redirect
 *
 * Resolves with parsed JSON or response text. Rejects with BB.AjaxError
 * carrying status, data, body, response, and url. Caller AbortErrors are
 * rethrown unchanged so stale requests can be cancelled with AbortController.
 */
(() => {
    const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);
    const i18n = () => window.BB_I18N || {};
    const t = (key, fallback) => i18n()[key] || fallback;

    const csrfToken = () => {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    };

    class AjaxError extends Error {
        constructor(message, details = {}) {
            super(message || t('requestFailed', 'Request failed. Please try again.'));
            this.name = 'AjaxError';
            this.status = details.status || 0;
            this.data = details.data ?? null;
            this.body = details.body ?? '';
            this.response = details.response ?? null;
            this.url = details.url ?? '';
            this.network = Boolean(details.network);
            this.aborted = Boolean(details.aborted);

            if (details.cause !== undefined)
                this.cause = details.cause;
        }
    }

    const errorFromData = (data, body, response) => {
        if (data && typeof data === 'object') {
            if (typeof data.message === 'string' && data.message.trim() !== '')
                return data.message.trim();

            if (typeof data.error === 'string' && data.error.trim() !== '')
                return data.error.trim();

            if (data.errors && typeof data.errors === 'object') {
                const first = Object.values(data.errors).find(value =>
                    typeof value === 'string' && value.trim() !== ''
                );

                if (first)
                    return first.trim();
            }
        }

        if (body) {
            const text = String(body).trim();

            if (text !== '' && text.length <= 200 && !text.startsWith('<'))
                return text;
        }

        if (response && response.statusText)
            return response.statusText + ' (' + response.status + ')';

        return t('requestFailed', 'Request failed. Please try again.');
    };

    const notifyError = error => {
        if (typeof toast === 'function')
            toast(error.message, 4, '255, 53, 53');
    };

    const setBusy = (target, busy) => {
        if (!target)
            return;

        const elements = typeof target === 'string'
            ? [...document.querySelectorAll(target)]
            : (target instanceof Element ? [target] : [...target]);

        elements.forEach(element => {
            if (!(element instanceof Element))
                return;

            if (busy) {
                if (element.dataset.bbBusy === 'true')
                    return;

                element.dataset.bbBusy = 'true';
                element.dataset.bbBusyDisabled = 'disabled' in element && element.disabled ? 'true' : 'false';

                if ('disabled' in element)
                    element.disabled = true;

                element.setAttribute('aria-busy', 'true');
                return;
            }

            if (element.dataset.bbBusy !== 'true')
                return;

            delete element.dataset.bbBusy;

            if ('disabled' in element && element.dataset.bbBusyDisabled !== 'true')
                element.disabled = false;

            delete element.dataset.bbBusyDisabled;
            element.removeAttribute('aria-busy');
        });
    };

    const ajax = async (url, options = {}) => {
        const {
            method = 'GET',
            body = null,
            headers: inputHeaders,
            responseType = 'auto',
            csrf = true,
            notify = false,
            busy = null,
            ...fetchOptions
        } = options;

        const verb = String(method).toUpperCase();
        const headers = new Headers(inputHeaders || {});

        if (!headers.has('X-Requested-With'))
            headers.set('X-Requested-With', 'XMLHttpRequest');

        if (!headers.has('Accept')) {
            if (responseType === 'json')
                headers.set('Accept', 'application/json');
            else if (responseType === 'html')
                headers.set('Accept', 'text/html');
            else if (responseType === 'text')
                headers.set('Accept', 'text/plain, text/html;q=0.9, */*;q=0.8');
            else
                headers.set('Accept', 'application/json, text/html;q=0.9, */*;q=0.8');
        }

        if (csrf && !SAFE_METHODS.has(verb) && !headers.has('X-CSRF-Token')) {
            const token = csrfToken();

            if (token !== '')
                headers.set('X-CSRF-Token', token);
        }

        let requestBody = body;

        if (body !== null && typeof body === 'object'
            && !(body instanceof FormData)
            && !(body instanceof URLSearchParams)
            && !(body instanceof Blob)
            && !(body instanceof ArrayBuffer)
            && !ArrayBuffer.isView(body)) {
            requestBody = JSON.stringify(body);

            if (!headers.has('Content-Type'))
                headers.set('Content-Type', 'application/json');
        }

        if (busy)
            setBusy(busy, true);

        try {
            let response;

            try {
                response = await fetch(url, {
                    ...fetchOptions,
                    method: verb,
                    headers: headers,
                    body: requestBody,
                    credentials: fetchOptions.credentials || 'same-origin'
                });
            } catch (error) {
                if (error && error.name === 'AbortError')
                    throw error;

                const wrapped = new AjaxError(
                    t('networkError', 'Network error. Check your connection and try again.'),
                    { url: String(url), network: true, cause: error }
                );

                if (notify)
                    notifyError(wrapped);

                throw wrapped;
            }

            const contentType = (response.headers.get('content-type') || '').toLowerCase();
            const text = await response.text();
            const isJson = responseType === 'json'
                || (responseType === 'auto' && contentType.includes('application/json'));
            let data = null;
            let parseFailed = false;

            if (isJson && text !== '') {
                try {
                    data = JSON.parse(text);
                } catch (error) {
                    parseFailed = true;
                }
            }

            if (!response.ok) {
                const error = new AjaxError(errorFromData(data, text, response), {
                    status: response.status,
                    data: data,
                    body: text,
                    response: response,
                    url: String(url)
                });

                if (notify)
                    notifyError(error);

                throw error;
            }

            if (isJson) {
                if (text === '') {
                    data = {};
                } else if (parseFailed) {
                    const error = new AjaxError(
                        t('invalidResponse', 'The server returned an unexpected response.'),
                        { status: response.status, body: text, response: response, url: String(url) }
                    );

                    if (notify)
                        notifyError(error);

                    throw error;
                }

                return data;
            }

            return text;
        } finally {
            if (busy)
                setBusy(busy, false);
        }
    };

    window.BB = Object.assign(window.BB || {}, {
        ajax: ajax,
        csrfToken: csrfToken,
        setBusy: setBusy,
        AjaxError: AjaxError,
        showError: error => {
            if (error && error.name === 'AbortError')
                return;

            notifyError(error instanceof Error ? error : new AjaxError(String(error)));
        }
    });
})();
