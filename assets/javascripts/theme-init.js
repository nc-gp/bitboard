// Loaded in <head> before the stylesheets so the saved scheme applies before the first paint.
// main.js (themeSwitcher) handles switching and uses the same storage key.
(function () {
    var choice = null;
    try {
        choice = window.localStorage.getItem('picoPreferedColorScheme');
    } catch (error) {
        // Storage can be blocked; fall back to the system scheme.
    }
    if (choice !== 'dark' && choice !== 'light') {
        choice = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    document.documentElement.setAttribute('data-theme', choice);
})();
