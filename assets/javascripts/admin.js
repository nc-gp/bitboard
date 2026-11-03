(() => {
    document.querySelectorAll('form[data-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.confirm || (window.BB_I18N && window.BB_I18N.continue) || 'Continue?'))
                event.preventDefault();
        });
    });
})();
