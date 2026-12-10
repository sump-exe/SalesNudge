(() => {
    const menuItemSearch = document.getElementById('menu-item-search');
    if (menuItemSearch) {
        const searchableMenuItems = document.querySelectorAll('[data-menu-search]');
        const noMenuMatches = document.getElementById('menu-search-empty');
        menuItemSearch.addEventListener('input', () => {
            const query = menuItemSearch.value.trim().toLocaleLowerCase();
            let hasMatches = false;
            searchableMenuItems.forEach((item) => {
                const matches = item.dataset.menuSearch.toLocaleLowerCase().includes(query);
                item.classList.toggle('d-none', !matches);
                if (matches) hasMatches = true;
            });
            noMenuMatches.classList.toggle('d-none', hasMatches);
        });
    }

    document.getElementById('editMenuItemModal').addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        document.getElementById('edit-menu-item-id').value = button.getAttribute('data-item-id');
        document.getElementById('edit-menu-item-name').value = button.getAttribute('data-item-name');
        document.getElementById('edit-menu-item-price').value = button.getAttribute('data-item-price');
        document.getElementById('edit-menu-item-availability').value = button.getAttribute('data-item-availability');
    });

    document.getElementById('deleteMenuItemModal').addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        document.getElementById('delete-menu-item-id').value = button.getAttribute('data-item-id');
        document.getElementById('delete-menu-item-name').textContent = button.getAttribute('data-item-name');
    });
})();
