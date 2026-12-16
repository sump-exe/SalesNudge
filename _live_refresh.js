(() => {
    const refreshIntervalMs = 15000;

    window.setInterval(() => {
        if (document.visibilityState !== 'visible') return;

        const activeElement = document.activeElement;
        const userIsEditing = activeElement instanceof HTMLElement
            && activeElement.matches('input, select, textarea, [contenteditable="true"]');
        const modalIsOpen = document.querySelector('.modal.show, [role="dialog"][aria-modal="true"]');

        if (!userIsEditing && !modalIsOpen) {
            window.location.reload();
        }
    }, refreshIntervalMs);
})();
