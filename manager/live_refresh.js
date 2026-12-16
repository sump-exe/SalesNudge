(() => {
    const target = document.getElementById('manager-live-data') || document.getElementById('order-results');
    if (!target) return;

    let isLoading = false;

    function shouldPauseRefresh() {
        const activeElement = document.activeElement;
        const isEditing = activeElement instanceof HTMLElement
            && activeElement.matches('input, select, textarea, [contenteditable="true"]');
        const searchStatus = document.getElementById('order-search-status');
        return document.visibilityState !== 'visible'
            || isEditing
            || (searchStatus && searchStatus.textContent !== '')
            || document.querySelector('.modal.show, [role="dialog"][aria-modal="true"]');
    }

    async function refreshLiveData() {
        if (isLoading || shouldPauseRefresh()) return;

        isLoading = true;
        try {
            const response = await fetch(window.location.href, {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (response.redirected) {
                window.location.assign(response.url);
                return;
            }
            if (!response.ok) throw new Error('HTTP ' + response.status);

            const document = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updatedTarget = document.getElementById(target.id);
            if (!updatedTarget) throw new Error('Live update response did not contain the expected content.');

            if (shouldPauseRefresh()) return;
            if (target.innerHTML !== updatedTarget.innerHTML) {
                target.replaceChildren(...updatedTarget.childNodes);
                const searchInput = document.getElementById('menu-item-search');
                if (searchInput) searchInput.dispatchEvent(new Event('input', { bubbles: true }));
            }
        } catch (error) {
            console.error('Unable to refresh manager data.', error);
        } finally {
            isLoading = false;
        }
    }

    window.setInterval(refreshLiveData, 1000);
})();
