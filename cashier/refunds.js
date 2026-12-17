(() => {
    const refundModal = document.getElementById('refundModal');
    const refundForm = document.getElementById('refund-form');
    const refundSaleId = document.getElementById('refund-sale-id');
    const refundItemList = document.getElementById('refund-item-list');
    const refundItemsJson = document.getElementById('refund-items-json');
    const refundError = document.getElementById('refund-load-error');
    const refundSaleSummary = document.getElementById('refund-sale-summary');
    const refundPreview = document.getElementById('refund-total-preview');
    const submitRefund = document.getElementById('submit-refund');
    const loadRefundSaleButton = document.getElementById('load-refund-sale');
    let activeRefundSale = null;
    let refundLoadVersion = 0;

    function refundMoney(cents) {
        return '₱' + (cents / 100).toLocaleString(undefined, {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function moneyToCents(amount) {
        const parts = String(amount).split('.');
        return Number(parts[0]) * 100 + Number((parts[1] || '').padEnd(2, '0').slice(0, 2));
    }

    function clearRefundSelection() {
        refundLoadVersion += 1;
        activeRefundSale = null;
        refundItemList.replaceChildren();
        refundItemsJson.value = '';
        refundSaleSummary.textContent = '';
        refundPreview.classList.add('d-none');
        submitRefund.disabled = true;
        loadRefundSaleButton.disabled = false;
        loadRefundSaleButton.textContent = 'Load sale';
    }

    function setRefundError(message) {
        refundError.textContent = message;
        refundError.classList.toggle('d-none', message === '');
    }

    function updateRefundSelection() {
        const selected = [];
        let totalCents = 0;
        refundItemList.querySelectorAll('[data-refund-quantity]').forEach((input) => {
            const quantity = Number(input.value);
            const maxQuantity = Number(input.dataset.maxQuantity);
            if (!Number.isInteger(quantity) || quantity < 0 || quantity > maxQuantity) return;
            if (quantity === 0) return;

            selected.push({
                id: Number(input.dataset.saleItemId),
                quantity
            });
            totalCents += moneyToCents(input.dataset.unitPrice) * quantity;
        });

        refundItemsJson.value = JSON.stringify(selected);
        refundPreview.querySelector('span').textContent = refundMoney(totalCents);
        refundPreview.classList.toggle('d-none', selected.length === 0);
        submitRefund.disabled = selected.length === 0 || !activeRefundSale;
    }

    async function loadRefundSale() {
        const saleId = refundSaleId.value.trim();
        clearRefundSelection();
        setRefundError('');
        const requestVersion = ++refundLoadVersion;
        if (!saleId || !/^\d+$/.test(saleId) || Number(saleId) < 1) {
            setRefundError('Enter a valid receipt number.');
            return;
        }

        loadRefundSaleButton.disabled = true;
        loadRefundSaleButton.textContent = 'Loading...';
        try {
            const itemsUrl = refundForm.dataset.refundItemsUrl || 'refund_items.php';
            const response = await fetch(itemsUrl + '?sale_id=' + encodeURIComponent(saleId), {
                headers: { Accept: 'application/json' }
            });
            const contentType = response.headers.get('Content-Type') || '';
            if (!contentType.toLowerCase().includes('application/json')) {
                throw new Error(response.redirected
                    ? 'Your session expired. Sign in again to continue.'
                    : 'The server returned an unexpected response. Please try again.');
            }
            const result = await response.json();
            if (requestVersion !== refundLoadVersion) return;
            if (!response.ok) throw new Error(result.error || 'Unable to load that sale.');
            if (result.sale.refunded) throw new Error('This sale has already been fully refunded.');

            activeRefundSale = result.sale;
            refundSaleSummary.textContent = 'Sale #' + result.sale.id + ' · ' + result.sale.created_at
                + ' · Total ₱' + Number(result.sale.total).toLocaleString(undefined, {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                });

            const refundableItems = result.items.filter((item) => item.remaining_quantity > 0);
            if (refundableItems.length === 0) {
                activeRefundSale = null;
                throw new Error('This sale has no remaining refundable item quantities.');
            }

            refundableItems.forEach((item) => {
                const row = document.createElement('label');
                row.className = 'd-flex flex-wrap justify-content-between align-items-center gap-2 border rounded p-2 mb-2';

                const description = document.createElement('span');
                description.className = 'flex-grow-1';

                const name = document.createElement('span');
                name.className = 'd-block';
                name.textContent = item.name;

                const unitPrice = document.createElement('span');
                unitPrice.className = 'd-block text-secondary small';
                unitPrice.textContent = '₱' + Number(item.unit_price).toFixed(2) + ' each';

                const available = document.createElement('strong');
                available.className = 'd-block';
                available.textContent = item.remaining_quantity + ' available';

                description.append(name, unitPrice, available);

                const quantity = document.createElement('input');
                quantity.type = 'number';
                quantity.className = 'form-control form-control-sm';
                quantity.style.maxWidth = '100px';
                quantity.min = '0';
                quantity.max = String(item.remaining_quantity);
                quantity.step = '1';
                quantity.value = '0';
                quantity.inputMode = 'numeric';
                quantity.setAttribute('aria-label', 'Quantity of ' + item.name + ' to refund');
                quantity.dataset.refundQuantity = '';
                quantity.dataset.saleItemId = String(item.id);
                quantity.dataset.maxQuantity = String(item.remaining_quantity);
                quantity.dataset.unitPrice = String(item.unit_price);
                quantity.addEventListener('input', updateRefundSelection);
                row.append(description, quantity);
                refundItemList.append(row);
            });
        } catch (error) {
            if (requestVersion !== refundLoadVersion) return;
            activeRefundSale = null;
            setRefundError(error.message || 'Sale details could not be loaded.');
        } finally {
            if (requestVersion === refundLoadVersion) {
                loadRefundSaleButton.disabled = false;
                loadRefundSaleButton.textContent = 'Load sale';
            }
        }
    }

    refundModal.addEventListener('show.bs.modal', (event) => {
        const trigger = event.relatedTarget;
        refundSaleId.value = (trigger && trigger.dataset.refundSaleId) || '';
        document.getElementById('refund-reason').value = '';
        clearRefundSelection();
        setRefundError('');
        if (refundSaleId.value !== '') loadRefundSale();
    });

    refundSaleId.addEventListener('input', () => {
        clearRefundSelection();
        setRefundError('');
    });
    loadRefundSaleButton.addEventListener('click', loadRefundSale);
    refundForm.addEventListener('submit', (event) => {
        updateRefundSelection();
        if (!activeRefundSale || refundItemsJson.value === '') {
            event.preventDefault();
            setRefundError('Select at least one item quantity to refund.');
            return;
        }
        const amount = refundPreview.querySelector('span').textContent;
        if (!window.confirm('Record a refund of ' + amount + ' for sale #' + activeRefundSale.id + '? This cannot be undone.')) {
            event.preventDefault();
        }
    });
})();
