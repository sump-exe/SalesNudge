(() => {
    const cart = new Map();
    const productButtons = document.querySelectorAll('[data-product-id]');
    const productSearchEmpty = document.getElementById('product-search-empty');
    const cartItems = document.getElementById('cart-items-list');
    const emptyCart = document.getElementById('empty-cart');
    const cartTotal = document.getElementById('cart-total');
    const amountPaid = document.getElementById('amount-paid');
    const changeDue = document.getElementById('change-due');
    const checkoutButton = document.getElementById('checkout-button');
    const cartData = document.getElementById('cart-data');
    const cartPanel = document.getElementById('cart-sheet');
    const cartBar = document.getElementById('cart-bar');
    const cartOpen = document.getElementById('cart-open');
    const cartClose = document.getElementById('cart-close');
    const cartBackdrop = document.getElementById('cart-backdrop');
    const cartAddToast = document.getElementById('cart-add-toast');
    const barCount = document.getElementById('bar-count');
    const barTotal = document.getElementById('bar-total');
    const phoneQuery = window.matchMedia('(max-width: 991.98px)');
    const menuHeading = document.getElementById('menu-heading');
    const cartBackground = [
        document.querySelector('nav.navbar'),
        document.getElementById('receipt'),
        document.querySelector('#checkout-form > .row > section[aria-labelledby="menu-heading"]'),
        cartBar
    ].filter(Boolean);
    let cartReturnFocus = null;
    let cartAddToastTimer = null;
    let cartAddToastHideTimer = null;

    function showCartAddToast() {
        if (!cartAddToast) return;

        window.clearTimeout(cartAddToastTimer);
        window.clearTimeout(cartAddToastHideTimer);
        cartAddToast.hidden = false;
        cartAddToast.classList.remove('is-visible');
        void cartAddToast.offsetWidth;
        cartAddToast.classList.add('is-visible');

        cartAddToastTimer = window.setTimeout(() => {
            cartAddToast.classList.remove('is-visible');
            cartAddToastHideTimer = window.setTimeout(() => {
                cartAddToast.hidden = true;
            }, 180);
        }, 1800);
    }

    function setCartBackgroundInert(isInert) {
        cartBackground.forEach((element) => {
            element.inert = isInert;
        });
    }

    function formatMoney(cents) {
        return '₱' + (cents / 100).toLocaleString(undefined, {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function renderCart() {
        cartItems.replaceChildren();
        let totalCents = 0;

        for (const [id, item] of cart) {
            const lineCents = item.priceCents * item.quantity;
            totalCents += lineCents;

            const row = document.createElement('tr');

            const name = document.createElement('td');
            name.className = 'cart-item-name';
            name.textContent = item.name;

            const quantity = document.createElement('div');
            quantity.className = 'btn-group btn-group-sm';

            const decrease = document.createElement('button');
            decrease.type = 'button';
            decrease.className = 'btn btn-outline-secondary';
            decrease.textContent = '−';
            decrease.setAttribute('aria-label', 'Decrease ' + item.name);
            decrease.addEventListener('click', () => {
                if (item.quantity <= 1) {
                    cart.delete(id);
                } else {
                    item.quantity -= 1;
                }
                renderCart();
            });

            const count = document.createElement('input');
            count.type = 'number';
            count.className = 'form-control form-control-sm cart-quantity';
            count.min = '1';
            count.max = '999';
            count.step = '1';
            count.required = true;
            count.inputMode = 'numeric';
            count.value = String(item.quantity);
            count.setAttribute('aria-label', 'Quantity for ' + item.name);
            count.addEventListener('input', () => {
                checkoutButton.disabled = true;
            });
            count.addEventListener('change', () => {
                const nextQuantity = Number(count.value);
                if (!Number.isInteger(nextQuantity) || nextQuantity < 1 || nextQuantity > 999) {
                    count.reportValidity();
                    count.value = String(item.quantity);
                    renderCart();
                    return;
                }
                item.quantity = nextQuantity;
                renderCart();
            });

            const increase = document.createElement('button');
            increase.type = 'button';
            increase.className = 'btn btn-outline-secondary';
            increase.textContent = '+';
            increase.setAttribute('aria-label', 'Increase ' + item.name);
            increase.disabled = item.quantity >= 999;
            increase.addEventListener('click', () => {
                if (item.quantity < 999) {
                    item.quantity += 1;
                    renderCart();
                }
            });

            quantity.append(decrease, count, increase);

            const quantityCell = document.createElement('td');
            quantityCell.className = 'cart-item-quantity-cell';
            quantityCell.append(quantity);

            const lineTotalCell = document.createElement('td');
            lineTotalCell.className = 'cart-item-total-cell';
            const lineTotal = document.createElement('strong');
            lineTotal.textContent = formatMoney(lineCents);
            lineTotalCell.append(lineTotal);

            row.append(name, quantityCell, lineTotalCell);
            cartItems.append(row);
        }

        emptyCart.classList.toggle('d-none', cart.size > 0);
        cartTotal.textContent = formatMoney(totalCents);
        const paidCents = Math.round((Number(amountPaid.value) || 0) * 100);
        changeDue.textContent = formatMoney(Math.max(0, paidCents - totalCents));
        checkoutButton.disabled = cart.size === 0 || paidCents < totalCents;
        cartData.value = JSON.stringify(Array.from(cart, ([id, item]) => ({
            id: Number(id),
            quantity: item.quantity
        })));

        // Cart bar sa ibaba (phone lang): bilang ng items at total
        let itemCount = 0;
        for (const item of cart.values()) itemCount += item.quantity;
        barCount.textContent = itemCount;
        barTotal.textContent = formatMoney(totalCents);
        cartBar.hidden = cart.size === 0;

        // Kapag naubos ang laman ng order, isara ang sheet
        if (cart.size === 0) closeCart();
    }

    // Bottom sheet ng cart (phone lang). Hindi nawawala ang order kapag isinara, nasa cart Map pa rin ito
    function openCart() {
        if (!phoneQuery.matches) return;
        cartReturnFocus = cartOpen;
        cartPanel.classList.add('open');
        cartBackdrop.classList.add('show');
        document.body.classList.add('cart-open');
        cartPanel.setAttribute('role', 'dialog');
        cartPanel.setAttribute('aria-modal', 'true');
        cartPanel.setAttribute('aria-label', 'Current Sale');
        cartOpen.setAttribute('aria-expanded', 'true');
        setCartBackgroundInert(true);
        cartClose.focus();
    }

    function closeCart() {
        if (!cartPanel.classList.contains('open')) return;
        cartPanel.classList.remove('open');
        cartBackdrop.classList.remove('show');
        document.body.classList.remove('cart-open');
        cartPanel.removeAttribute('role');
        cartPanel.removeAttribute('aria-modal');
        cartPanel.removeAttribute('aria-label');
        cartOpen.setAttribute('aria-expanded', 'false');
        setCartBackgroundInert(false);

        if (cartReturnFocus instanceof HTMLElement && cartReturnFocus.isConnected && cartReturnFocus.getClientRects().length > 0) {
            cartReturnFocus.focus();
        } else {
            const firstVisibleProduct = Array.from(productButtons).find((button) => button.getClientRects().length > 0);
            (firstVisibleProduct || menuHeading).focus();
        }
        cartReturnFocus = null;
    }

    productButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const id = button.dataset.productId;
            const priceCents = Math.round(Number(button.dataset.productPrice) * 100);
            const current = cart.get(id);
            let addedSuccessfully = true;

            if (current) {
                if (current.quantity < 999) current.quantity += 1;
                else addedSuccessfully = false;
            } else {
                cart.set(id, {
                    name: button.dataset.productName,
                    priceCents,
                    quantity: 1
                });
            }
            renderCart();
            if (addedSuccessfully && cart.has(id)) showCartAddToast();
        });
    });

    document.getElementById('clear-cart').addEventListener('click', () => {
        cart.clear();
        amountPaid.value = '';
        renderCart();
    });

    amountPaid.addEventListener('input', renderCart);

    document.getElementById('product-search').addEventListener('input', (event) => {
        const search = event.target.value.trim().toLowerCase();
        let matchCount = 0;
        document.querySelectorAll('.product-column').forEach((column) => {
            const matches = column.dataset.search.includes(search);
            column.classList.toggle('d-none', !matches);
            if (matches) matchCount += 1;
        });
        if (productSearchEmpty) productSearchEmpty.classList.toggle('d-none', matchCount !== 0);
    });

    document.getElementById('checkout-form').addEventListener('submit', (event) => {
        if (cart.size === 0 || checkoutButton.disabled) {
            event.preventDefault();
        }
    });

    cartOpen.addEventListener('click', openCart);
    cartClose.addEventListener('click', closeCart);
    cartBackdrop.addEventListener('click', closeCart);

    document.addEventListener('keydown', (event) => {
        if (!cartPanel.classList.contains('open')) return;

        if (event.key === 'Escape') {
            event.preventDefault();
            closeCart();
            return;
        }

        if (event.key !== 'Tab') return;
        const focusable = Array.from(cartPanel.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter((element) => !element.hidden && element.getClientRects().length > 0);
        if (focusable.length === 0) {
            event.preventDefault();
            cartPanel.focus();
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && (document.activeElement === first || !cartPanel.contains(document.activeElement))) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && (document.activeElement === last || !cartPanel.contains(document.activeElement))) {
            event.preventDefault();
            first.focus();
        }
    });

    // Kapag lumaki ang screen habang bukas ang sheet (hal. ini-rotate), isara ito
    phoneQuery.addEventListener('change', () => {
        if (!phoneQuery.matches) closeCart();
    });

    renderCart();
})();
