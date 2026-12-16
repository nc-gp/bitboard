(() => {
    const TRIGGER_SELECTOR = '[data-hover-card]';
    const SHOW_DELAY = 280;
    const HIDE_DELAY = 180;
    const MAX_CACHE = 60;
    const cache = new Map();

    let card = null;
    let activeTrigger = null;
    let activeKey = '';
    let showTimer = 0;
    let hideTimer = 0;
    let controller = null;
    let requestToken = 0;

    const i18n = () => window.BB_I18N || {};

    const ensureCard = () => {
        if (card)
            return card;

        card = document.createElement('div');
        card.className = 'bb-hover-card';
        card.id = 'bb-hover-card';
        card.hidden = true;
        document.body.appendChild(card);

        card.addEventListener('pointerenter', event => {
            if (event.pointerType !== 'touch')
                cancelHide();
        });

        card.addEventListener('pointerleave', event => {
            if (event.pointerType !== 'touch')
                scheduleHide();
        });

        card.addEventListener('focusin', cancelHide);

        card.addEventListener('focusout', event => {
            if (card.contains(event.relatedTarget))
                return;

            if (activeTrigger && activeTrigger.contains(event.relatedTarget))
                return;

            scheduleHide();
        });

        return card;
    };

    const loadingCard = () => {
        const wrap = document.createElement('div');
        wrap.className = 'bb-hover-card-inner bb-hover-loading';

        const spinner = document.createElement('span');
        spinner.className = 'bb-hover-spinner';
        spinner.setAttribute('aria-hidden', 'true');

        const label = document.createElement('span');
        label.textContent = i18n().hoverLoading || 'Loading…';

        wrap.append(spinner, label);

        return wrap;
    };

    const resolveTrigger = trigger => {
        const kind = trigger.getAttribute('data-hover-card');

        if (kind !== 'member' && kind !== 'thread')
            return null;

        let url;

        try {
            url = new URL(trigger.getAttribute('href') || trigger.href || '', window.location.href);
        } catch (error) {
            return null;
        }

        const pattern = kind === 'member'
            ? /^(.*\/)profile\/(\d+)(?:\/|$)/
            : /^(.*\/)thread\/(\d+)(?:\/|$)/;
        const match = url.pathname.match(pattern);

        if (!match)
            return null;

        return {
            kind: kind,
            id: match[2],
            key: kind + ':' + match[2],
            endpoint: match[1] + 'hover/' + kind + '/' + match[2]
        };
    };

    const positionCard = trigger => {
        const element = ensureCard();
        const rect = trigger.getBoundingClientRect();
        const cardRect = element.getBoundingClientRect();
        const margin = 10;
        const viewportWidth = document.documentElement.clientWidth || window.innerWidth;
        const viewportHeight = document.documentElement.clientHeight || window.innerHeight;

        let top = rect.bottom + margin;
        let placement = 'below';

        if (top + cardRect.height > viewportHeight - 8) {
            const above = rect.top - cardRect.height - margin;

            if (above >= 8) {
                top = above;
                placement = 'above';
            }
        }

        const left = Math.max(8, Math.min(rect.left, viewportWidth - cardRect.width - 8));
        const arrow = Math.max(18, Math.min(cardRect.width - 18, (rect.left + rect.width / 2) - left));

        element.classList.toggle('is-above', placement === 'above');
        element.style.left = Math.round(left) + 'px';
        element.style.top = Math.round(top) + 'px';
        element.style.setProperty('--bb-hover-arrow', Math.round(arrow) + 'px');
    };

    const renderCard = (trigger, html) => {
        const element = ensureCard();

        element.classList.remove('is-loading');
        element.removeAttribute('aria-busy');
        element.innerHTML = html;
        element.hidden = false;
        positionCard(trigger);
    };

    const clearShowTimer = () => {
        if (showTimer) {
            window.clearTimeout(showTimer);
            showTimer = 0;
        }
    };

    const cancelHide = () => {
        if (hideTimer) {
            window.clearTimeout(hideTimer);
            hideTimer = 0;
        }
    };

    const hideNow = () => {
        clearShowTimer();
        cancelHide();

        if (controller) {
            controller.abort();
            controller = null;
        }

        requestToken++;
        activeTrigger = null;
        activeKey = '';

        if (card) {
            card.hidden = true;
            card.replaceChildren();
            card.classList.remove('is-loading', 'is-above');
            card.removeAttribute('aria-busy');
        }
    };

    const scheduleHide = () => {
        clearShowTimer();
        cancelHide();

        hideTimer = window.setTimeout(() => {
            hideTimer = 0;

            if (card && card.matches(':hover'))
                return;

            if (card && card.contains(document.activeElement))
                return;

            hideNow();
        }, HIDE_DELAY);
    };

    const show = async trigger => {
        const target = resolveTrigger(trigger);

        if (!target)
            return;

        if (activeTrigger === trigger && activeKey === target.key && card && !card.hidden) {
            cancelHide();
            return;
        }

        clearShowTimer();
        cancelHide();

        if (controller) {
            controller.abort();
            controller = null;
        }

        const token = ++requestToken;
        activeTrigger = trigger;
        activeKey = target.key;

        const cached = cache.get(target.key);

        if (cached) {
            renderCard(trigger, cached);
            return;
        }

        const element = ensureCard();
        element.classList.add('is-loading');
        element.setAttribute('aria-busy', 'true');
        element.replaceChildren(loadingCard());
        element.hidden = false;
        positionCard(trigger);

        if (!window.BB || typeof window.BB.ajax !== 'function') {
            hideNow();
            return;
        }

        controller = typeof AbortController !== 'undefined' ? new AbortController() : null;

        try {
            const html = await window.BB.ajax(target.endpoint, {
                responseType: 'text',
                headers: { 'Accept': 'text/html' },
                signal: controller ? controller.signal : undefined
            });

            if (token !== requestToken || activeTrigger !== trigger)
                return;

            if (typeof html !== 'string' || !html.includes('bb-hover-card-inner'))
                throw new Error('Invalid hover card response');

            cache.set(target.key, html);

            if (cache.size > MAX_CACHE)
                cache.delete(cache.keys().next().value);

            renderCard(trigger, html);
        } catch (error) {
            if (error && error.name === 'AbortError')
                return;

            if (token !== requestToken || activeTrigger !== trigger)
                return;

            hideNow();
        }
    };

    const scheduleShow = (trigger, immediate = false) => {
        if (!resolveTrigger(trigger))
            return;

        cancelHide();

        if (activeTrigger === trigger && card && !card.hidden)
            return;

        clearShowTimer();

        if (immediate) {
            show(trigger);
            return;
        }

        showTimer = window.setTimeout(() => {
            showTimer = 0;
            show(trigger);
        }, SHOW_DELAY);
    };

    document.addEventListener('pointerover', event => {
        if (event.pointerType === 'touch')
            return;

        const trigger = event.target instanceof Element ? event.target.closest(TRIGGER_SELECTOR) : null;

        if (!trigger)
            return;

        if (event.relatedTarget instanceof Node && trigger.contains(event.relatedTarget))
            return;

        scheduleShow(trigger);
    });

    document.addEventListener('pointerout', event => {
        if (event.pointerType === 'touch')
            return;

        const trigger = event.target instanceof Element ? event.target.closest(TRIGGER_SELECTOR) : null;

        if (!trigger)
            return;

        if (event.relatedTarget instanceof Node && trigger.contains(event.relatedTarget))
            return;

        if (card && event.relatedTarget instanceof Node && card.contains(event.relatedTarget))
            return;

        scheduleHide();
    });

    document.addEventListener('focusin', event => {
        const trigger = event.target instanceof Element ? event.target.closest(TRIGGER_SELECTOR) : null;

        if (trigger)
            scheduleShow(trigger, true);
    });

    document.addEventListener('focusout', event => {
        if (!activeTrigger)
            return;

        const next = event.relatedTarget;

        if (next instanceof Node && (activeTrigger.contains(next) || (card && card.contains(next))))
            return;

        scheduleHide();
    });

    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !card || card.hidden)
            return;

        if (activeTrigger && card.contains(document.activeElement))
            activeTrigger.focus();

        hideNow();
    });

    window.addEventListener('scroll', () => {
        if (card && !card.hidden)
            hideNow();
    }, { capture: true, passive: true });

    window.addEventListener('resize', () => {
        if (activeTrigger && card && !card.hidden)
            positionCard(activeTrigger);
    });
})();
