const deleteForm = document.querySelector('#delete-content-form');

if (deleteForm) {
    deleteForm.addEventListener('submit', event => {
        const message = deleteForm.dataset.confirm || (window.BB_I18N && window.BB_I18N.deleteContent) || 'Delete this content?';
        if (!confirm(message))
            event.preventDefault();
    });
}
