/*
 * bb-action: declarative actions on any element.
 *
 *   bb-action="display" target="#id"  show an element in the embedder overlay
 *   bb-action="web"     target="url"  show a URL in an iframe in the embedder
 *   bb-action="window"  target="url"  open a URL in a new window
 *   bb-action="close"                  close the embedder
 *   bb-action="modal" title message    confirmation; dispatches bb:modal-confirm
 *
 * Clicks are handled on the document, so elements added after page load work
 * too. A hidden element (a modal template) is moved into the embedder and put
 * back on close, keeping its listeners, IDs, and labels intact. A visible
 * element (such as the avatar) is shown as a copy. The embedder behaves as a
 * modal dialog: focus moves in, Tab stays inside, Escape or a click on the
 * backdrop closes it, and focus returns to the trigger.
 */
const embedder = document.querySelector('embedder')
const embed = document.querySelector('#embed')

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), '
    + 'select:not([disabled]), textarea:not([disabled]), iframe, [tabindex]:not([tabindex="-1"])'

let embedState = null

const isEmbedOpen = () => embedder !== null && embedder.getAttribute('visibility') === 'true'

const visibleFocusables = (root) => [...root.querySelectorAll(FOCUSABLE)]
    .filter(element => element.getClientRects().length > 0)

/** Put a moved element back and empty the embedder, without touching focus. */
const resetEmbed = () => {
    if (embedState !== null && embedState.placeholder !== null) {
        embedState.node.setAttribute('hidden', '')
        embedState.placeholder.replaceWith(embedState.node)
    }

    embedState = null
    embed.innerHTML = ''
}

const openEmbed = (opener, fill) => {
    const previousOpener = embedState !== null ? embedState.opener : null
    resetEmbed()
    embedState = fill()
    embedState.opener = opener ?? previousOpener ?? document.activeElement

    embedder.setAttribute('role', 'dialog')
    embedder.setAttribute('aria-modal', 'true')
    embedder.setAttribute('visibility', true)

    const first = visibleFocusables(embed).find(element => !element.matches('button[bb-action="close"]'))
        ?? visibleFocusables(embedder)[0]

    if (first !== undefined)
        first.focus()
}

const closeEmbed = () => {
    if (embedder === null)
        return

    const opener = embedState !== null ? embedState.opener : null
    resetEmbed()
    embedder.setAttribute('visibility', false)

    if (opener instanceof HTMLElement && opener.isConnected)
        opener.focus()
}

const display = (identifier, opener = null) => {
    const target = identifier ? document.querySelector(identifier) : null

    if (target === null || embedder === null)
        return

    openEmbed(opener, () => {
        if (target.hasAttribute('hidden')) {
            const placeholder = document.createComment('bb-action display')
            target.replaceWith(placeholder)
            target.removeAttribute('hidden')
            embed.appendChild(target)

            return { node: target, placeholder: placeholder }
        }

        const clone = target.cloneNode(true)
        clone.removeAttribute('id')
        clone.removeAttribute('bb-action')
        clone.removeAttribute('tabindex')
        clone.removeAttribute('role')
        embed.appendChild(clone)

        return { node: clone, placeholder: null }
    })
}

const web = (target, opener = null) => {
    if (!target || target === 'none' || embedder === null)
        return

    openEmbed(opener, () => {
        const iframe = document.createElement('iframe')
        iframe.setAttribute('allow', 'autoplay')
        iframe.setAttribute('src', target)
        embed.appendChild(iframe)

        return { node: iframe, placeholder: null }
    })
}

const runAction = (trigger) => {
    const action = trigger.getAttribute('bb-action')
    const target = trigger.getAttribute('target')

    switch (action) {
        case 'web':
            web(target, trigger)
            break
        case 'display':
            display(target, trigger)
            break
        case 'close':
            closeEmbed()
            break
        case 'window':
            if (target)
                window.open(target)
            break
        case 'modal':
            modal(trigger.getAttribute('title') ?? '', trigger.getAttribute('message') ?? '', () => {
                trigger.dispatchEvent(new CustomEvent('bb:modal-confirm', {
                    bubbles: true,
                    detail: {
                        trigger: trigger,
                        action: trigger.getAttribute('data-confirm-action'),
                        value: trigger.getAttribute('data-confirm-value')
                    }
                }))
            }, trigger)
            break
        default:
            return false
    }

    return true
}

document.addEventListener('click', event => {
    const trigger = event.target.closest('[bb-action]')

    if (trigger !== null) {
        if (runAction(trigger))
            event.preventDefault()

        return
    }

    // A click on the backdrop: the embed itself or a .modal wrapper, not its content.
    if (isEmbedOpen() && (event.target === embed || (event.target.classList.contains('modal') && event.target.parentElement === embed)))
        closeEmbed()
})

// Elements that are not native controls get keyboard support: focusable, and
// Enter or Space runs the action.
const NATIVE_CONTROL = 'a[href], button, input, select, textarea, summary'

const prepareTriggers = (root = document) => {
    root.querySelectorAll('[bb-action]').forEach(element => {
        if (element.matches(NATIVE_CONTROL))
            return

        if (!element.hasAttribute('tabindex'))
            element.setAttribute('tabindex', '0')

        if (!element.hasAttribute('role'))
            element.setAttribute('role', 'button')
    })
}

prepareTriggers()

document.addEventListener('keydown', event => {
    const trigger = event.target instanceof Element ? event.target.closest('[bb-action]') : null

    if (trigger !== null && trigger === event.target && !trigger.matches(NATIVE_CONTROL)
        && (event.key === 'Enter' || event.key === ' ')) {
        event.preventDefault()
        runAction(trigger)
        return
    }

    if (!isEmbedOpen())
        return

    if (event.key === 'Escape') {
        event.preventDefault()
        closeEmbed()
        return
    }

    // Keep Tab inside the embedder while it is open.
    if (event.key === 'Tab') {
        const focusables = visibleFocusables(embedder)

        if (focusables.length === 0) {
            event.preventDefault()
            return
        }

        const first = focusables[0]
        const last = focusables[focusables.length - 1]

        if (!embedder.contains(document.activeElement)) {
            event.preventDefault()
            first.focus()
        } else if (event.shiftKey && document.activeElement === first) {
            event.preventDefault()
            last.focus()
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault()
            first.focus()
        }
    }
})

if (embedder !== null) {
    new MutationObserver(() => {
        document.body.style.overflow = isEmbedOpen() ? 'hidden' : 'auto'
    }).observe(embedder, { attributes: true, attributeFilter: ['visibility'] })
}

window.BB = Object.assign(window.BB || {}, {
    display: display,
    web: web,
    closeEmbed: closeEmbed
})

/**
 * Function makes an API call to the specified URL with the method.
 * @param {String}      method      Method request type
 * @param {String}      url         URL to call
 * @param {String}      data        Data to send to the API
 * @param {Function}    callback    Callback returns data or error from the call
 */
const req = (method, url, data = null, callback = null) => {
    const xhr = new XMLHttpRequest();
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');

    xhr.onload = () => {
        if (xhr.status >= 200 && xhr.status < 300) {
            if (callback !== null) {
                callback(null, xhr.responseText);
            }
        } else {
            if (callback !== null) {
                let message = `Request failed with status ${xhr.status}`;

                try {
                    const response = JSON.parse(xhr.responseText);
                    if (response !== null && response.data !== null && response.data.message) {
                        message = response.data.message;
                    }
                } catch (error) {
                    // Keep the HTTP status message when the body is not JSON.
                }

                callback(message, null);
            }
        }
    };

    xhr.onerror = () => {
        if (callback !== null) {
            callback('Request failed due to a network error', null);
        }
    };

    xhr.open(method, url);

    if (csrfMeta !== null) {
        xhr.setRequestHeader('X-CSRF-Token', csrfMeta.getAttribute('content'));
    }

    xhr.send(data);
};

/**
 * Show a confirmation modal.
 *
 * Declarative modal buttons dispatch `bb:modal-confirm` on the trigger after
 * confirmation. The event detail contains the trigger, `action`, and `value`
 * from `data-confirm-action` / `data-confirm-value`. Attribute values are never
 * executed as code.
 *
 * @param {String} title Modal title.
 * @param {String} message Modal message.
 * @param {Function|null} onConfirm Optional callback invoked on confirmation.
 */
const modal = (title, message, onConfirm = null, opener = null, onCancel = null) => {
    const i18n = window.BB_I18N || {};
    const returnFocus = opener ?? document.activeElement;
    document.body.style.overflow = 'hidden';
    let confirmed = false;

    const overlay = document.createElement('div');
    overlay.classList.add('modal');

    const content = document.createElement('div');
    content.classList.add('modal-content');
    content.setAttribute('role', 'alertdialog');
    content.setAttribute('aria-modal', 'true');

    const heading = document.createElement('h2');
    heading.id = 'bb-modal-title-' + Date.now();
    heading.textContent = title ?? '';
    content.setAttribute('aria-labelledby', heading.id);

    const text = document.createElement('p');
    text.textContent = message ?? '';

    const okButton = document.createElement('button');
    okButton.type = 'button';
    okButton.textContent = i18n.continue || 'Continue';

    const cancelButton = document.createElement('button');
    cancelButton.type = 'button';
    cancelButton.textContent = i18n.close || 'Close';

    const close = () => {
        document.removeEventListener('keydown', onKey, true);
        document.body.style.overflow = isEmbedOpen() ? 'hidden' : '';
        overlay.remove();

        if (!confirmed && typeof onCancel === 'function')
            onCancel();

        if (returnFocus instanceof HTMLElement && returnFocus.isConnected)
            returnFocus.focus();
    };

    // Escape cancels, Tab stays between the two buttons.
    const onKey = event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close();
        } else if (event.key === 'Tab') {
            event.preventDefault();
            (document.activeElement === okButton ? cancelButton : okButton).focus();
        }
    };

    cancelButton.addEventListener('click', close);
    okButton.addEventListener('click', () => {
        confirmed = true;

        try {
            if (typeof onConfirm === 'function')
                onConfirm();
        } finally {
            close();
        }
    });
    overlay.addEventListener('click', event => {
        if (event.target === overlay)
            close();
    });
    document.addEventListener('keydown', onKey, true);

    content.append(heading, text, okButton, cancelButton);
    overlay.appendChild(content);
    document.body.appendChild(overlay);
    okButton.focus();
}
//Theme switcher
const themeSwitcher = {

    // Config
    _scheme: "auto",
    _choice: "auto",
    buttonsTarget: "a[data-theme-switcher]",
    buttonAttribute: "data-theme-switcher",
    rootAttribute: "data-theme",
    localStorageKey: "picoPreferedColorScheme",

    // Init
    init() {
        this.scheme = this.schemeFromLocalStorage;
        this.initSwitchers();
    },

    // Get color scheme from local storage
    get schemeFromLocalStorage() {
        if (typeof window.localStorage !== "undefined") {
            if (window.localStorage.getItem(this.localStorageKey) !== null) {
                return window.localStorage.getItem(this.localStorageKey);
            }
        }
        return this._scheme;
    },

    // Prefered color scheme
    get preferedColorScheme() {
        return window.matchMedia("(prefers-color-scheme: dark)").matches
            ? "dark"
            : "light";
    },

    // Init switchers
    initSwitchers() {
        const buttons = document.querySelectorAll(this.buttonsTarget);
        buttons.forEach((button) => {
            button.addEventListener("click", event => {
                event.preventDefault();
                this.scheme = button.getAttribute(this.buttonAttribute);
                this.closeMenu(button.closest(".nav-drop"));
            }, false);
        });

        document.querySelectorAll(".nav-drop").forEach((drop) => {
            const toggle = drop.querySelector(":scope > button");
            if (!toggle) return;
            toggle.addEventListener("pointerdown", () => drop.classList.remove("is-closed"));
            drop.addEventListener("mouseleave", () => drop.classList.remove("is-closed"));
        });

        this.markActive();
    },

    // Close a dropdown, including one kept open by a touch "hover"
    closeMenu(drop) {
        if (!drop) return;
        drop.classList.add("is-closed");
        if (drop.contains(document.activeElement)) {
            document.activeElement.blur();
        }
    },

    // Highlight the chosen option
    markActive() {
        document.querySelectorAll(this.buttonsTarget).forEach((button) => {
            const active = button.getAttribute(this.buttonAttribute) === this._choice;
            button.classList.toggle("is-active", active);
            button.setAttribute("aria-pressed", active ? "true" : "false");
        });
    },

    // Set scheme
    set scheme(scheme) {
        if (scheme == "auto" || scheme == "dark" || scheme == "light") {
            this._choice = scheme;
        }
        if (scheme == "auto") {
            this.preferedColorScheme == "dark"
                ? (this._scheme = "dark")
                : (this._scheme = "light");
        } else if (scheme == "dark" || scheme == "light") {
            this._scheme = scheme;
        }
        this.applyScheme();
        this.schemeToLocalStorage();
        this.markActive();
    },

    // Get scheme
    get scheme() {
        return this._scheme;
    },

    // Apply scheme
    applyScheme() {
        document
            .querySelector("html")
            .setAttribute(this.rootAttribute, this.scheme);
    },

    // Store scheme to local storage
    schemeToLocalStorage() {
        if (typeof window.localStorage !== "undefined") {
            window.localStorage.setItem(this.localStorageKey, this._choice);
        }
    },
};

// Init
themeSwitcher.init();

// Give normal form submissions a visible busy state. AJAX handlers prevent the
// default action, so the deferred check leaves their own loading UI alone.
(() => {
    document.addEventListener("submit", event => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement) || form.dataset.noBusy !== undefined)
            return;

        const submitter = event.submitter
            || form.querySelector('button[type="submit"], input[type="submit"]');

        if (!submitter || submitter.disabled)
            return;

        window.setTimeout(() => {
            if (event.defaultPrevented || !form.isConnected || form.dataset.noBusy !== undefined)
                return;

            form.classList.add("is-busy");
            form.setAttribute("aria-busy", "true");
            submitter.disabled = true;
            submitter.setAttribute("aria-busy", "true");
        }, 0);
    }, true);

    // The browser can bring the page back exactly as it was left, still busy
    window.addEventListener("pageshow", event => {
        if (!event.persisted)
            return;

        document.querySelectorAll("form.is-busy").forEach(form => {
            form.classList.remove("is-busy");
            form.removeAttribute("aria-busy");
            form.querySelectorAll('[type="submit"][aria-busy="true"]').forEach(button => {
                button.disabled = false;
                button.removeAttribute("aria-busy");
            });
        });
    });
})();


// Floating back-to-top button with scroll progress
(() => {
    const button = document.querySelector(".back-to-top");
    if (!button) return;
    let queued = false;
    const update = () => {
        queued = false;
        const max = document.documentElement.scrollHeight - innerHeight;
        const y = scrollY;
        button.classList.toggle("is-visible", y > innerHeight * 0.6);
        button.style.setProperty("--progress", max > 0 ? Math.min(y / max, 1).toFixed(3) : 0);
    };
    addEventListener("scroll", () => {
        if (!queued) { queued = true; requestAnimationFrame(update); }
    }, { passive: true });
    addEventListener("resize", update);
    button.addEventListener("click", (event) => {
        event.preventDefault();
        const reduce = matchMedia("(prefers-reduced-motion: reduce)").matches;
        scrollTo({ top: 0, behavior: reduce ? "auto" : "smooth" });
        button.blur();
    });
    update();
})();

// Search page: collapsible filters on narrow screens
(() => {
    const form = document.getElementById("search_form");
    const toggle = form && form.querySelector(".search-filters-toggle");
    if (!toggle) return;
    const count = toggle.querySelector(".search-filters-count");
    const fields = [...form.querySelectorAll(".search-filters select, .search-filters input")];
    const active = fields.filter((field) => field.name !== "sort" && field.value !== (field.tagName === "SELECT" ? field.options[0]?.value : "")).length;
    if (active) {
        count.textContent = active;
        count.hidden = false;
    }
    toggle.addEventListener("click", () => {
        const open = form.classList.toggle("filters-open");
        toggle.setAttribute("aria-expanded", open ? "true" : "false");
    });
})();
