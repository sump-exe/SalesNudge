<?php
require_once __DIR__ . '/../_session.php';
requireRole('cashier');

require_once __DIR__ . '/../_conn.php';

$menuAvailabilityColumn = $conn->query("SHOW COLUMNS FROM `menu_items` LIKE 'is_available'");
if ($menuAvailabilityColumn === false || $menuAvailabilityColumn->num_rows === 0) {
    $conn->query("ALTER TABLE `menu_items` ADD COLUMN `is_available` TINYINT(1) NOT NULL DEFAULT 1");
}

$conn->query(
    'CREATE TABLE IF NOT EXISTS `pos_sales` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `cashier_username` VARCHAR(50) NOT NULL,
        `total` DECIMAL(10,2) NOT NULL,
        `amount_paid` DECIMAL(10,2) NOT NULL,
        `change_due` DECIMAL(10,2) NOT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
$conn->query(
    'CREATE TABLE IF NOT EXISTS `pos_sale_items` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `sale_id` BIGINT UNSIGNED NOT NULL,
        `menu_item_id` INT NOT NULL,
        `item_name` VARCHAR(100) NOT NULL,
        `quantity` INT UNSIGNED NOT NULL,
        `unit_price` DECIMAL(10,2) NOT NULL,
        `line_total` DECIMAL(10,2) NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_pos_sale_items_sale_id` (`sale_id`),
        CONSTRAINT `fk_pos_sale_items_sale`
            FOREIGN KEY (`sale_id`) REFERENCES `pos_sales` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

if (empty($_SESSION['pos_csrf_token'])) {
    $_SESSION['pos_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['pos_csrf_token'];
$error = '';
$receipt = $_SESSION['pos_receipt'] ?? null;
unset($_SESSION['pos_receipt']);

function posEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function posMoneyToCents(string $amount): ?int
{
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $amount)) {
        return null;
    }

    $parts = explode('.', $amount, 2);
    $fraction = str_pad($parts[1] ?? '', 2, '0');

    return ((int) $parts[0] * 100) + (int) $fraction;
}

function posFormatMoney(int $cents): string
{
    return number_format($cents / 100, 2, '.', ',');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your session expired. Refresh the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'logout') {
        destroyAppSession();
        header('Location: ../index.php');
        exit;
    } elseif (($_POST['action'] ?? '') !== 'checkout') {
        $error = 'Invalid action.';
    } elseif (!is_string($_POST['cart'] ?? null) || !is_string($_POST['amount_paid'] ?? null)) {
        $error = 'Invalid checkout details.';
    } else {
        $cartInput = $_POST['cart'];
        $amountPaidInput = $_POST['amount_paid'];
        $cart = json_decode($cartInput, true);
        $amountPaidCents = posMoneyToCents($amountPaidInput);

        if (!is_array($cart) || $cart === [] || count($cart) > 100) {
            $error = 'Add at least one item to the cart.';
        } elseif ($amountPaidCents === null) {
            $error = 'Enter a valid payment amount.';
        } else {
            $saleItems = [];
            $totalCents = 0;
            $itemQuery = $conn->prepare('SELECT `name`, `price`, `is_available` FROM `menu_items` WHERE `id` = ?');

            foreach ($cart as $cartLine) {
                if (!is_array($cartLine)) {
                    $error = 'The cart contains an invalid item.';
                    break;
                }

                $itemId = filter_var($cartLine['id'] ?? null, FILTER_VALIDATE_INT);
                $quantity = filter_var($cartLine['quantity'] ?? null, FILTER_VALIDATE_INT);

                if (!$itemId || !$quantity || $quantity > 999) {
                    $error = 'The cart contains an invalid item or quantity.';
                    break;
                }

                $itemQuery->bind_param('i', $itemId);
                $itemQuery->execute();
                $itemQuery->bind_result($itemName, $itemPrice, $itemAvailable);

                if (!$itemQuery->fetch()) {
                    $itemQuery->free_result();
                    $error = 'A selected menu item could not be found. Refresh and try again.';
                    break;
                }

                $itemQuery->free_result();
                if ((int) $itemAvailable !== 1) {
                    $error = 'An item in the cart is no longer available. Refresh and try again.';
                    break;
                }
                $unitPriceCents = posMoneyToCents((string) $itemPrice);

                if ($unitPriceCents === null) {
                    $error = 'A menu item has an invalid price.';
                    break;
                }

                $lineTotalCents = $unitPriceCents * $quantity;
                if ($lineTotalCents > 9999999999 || $totalCents > 9999999999 - $lineTotalCents) {
                    $error = 'The sale total exceeds the supported amount.';
                    break;
                }

                $totalCents += $lineTotalCents;
                $saleItems[] = [
                    'id' => $itemId,
                    'name' => $itemName,
                    'quantity' => $quantity,
                    'unit_price' => posFormatMoney($unitPriceCents),
                    'line_total' => posFormatMoney($lineTotalCents),
                ];
            }

            $itemQuery->close();

            if ($error === '' && $amountPaidCents < $totalCents) {
                $error = 'The payment amount is less than the total.';
            }

            if ($error === '') {
                $changeCents = $amountPaidCents - $totalCents;
                $total = posFormatMoney($totalCents);
                $amountPaid = posFormatMoney($amountPaidCents);
                $changeDue = posFormatMoney($changeCents);
                $cashierUsername = (string) ($_SESSION['username'] ?? '');

                $conn->begin_transaction();

                $saleInsert = $conn->prepare(
                    'INSERT INTO `pos_sales` (`cashier_username`, `total`, `amount_paid`, `change_due`)
                    VALUES (?, ?, ?, ?)'
                );
                $saleInsert->bind_param('ssss', $cashierUsername, $total, $amountPaid, $changeDue);
                $saleInsert->execute();
                $saleId = $conn->insert_id;
                $saleInsert->close();

                $lineInsert = $conn->prepare(
                    'INSERT INTO `pos_sale_items`
                    (`sale_id`, `menu_item_id`, `item_name`, `quantity`, `unit_price`, `line_total`)
                    VALUES (?, ?, ?, ?, ?, ?)'
                );

                foreach ($saleItems as $saleItem) {
                    $lineInsert->bind_param(
                        'iisiss',
                        $saleId,
                        $saleItem['id'],
                        $saleItem['name'],
                        $saleItem['quantity'],
                        $saleItem['unit_price'],
                        $saleItem['line_total']
                    );
                    $lineInsert->execute();
                }

                $lineInsert->close();
                $conn->commit();

                $_SESSION['pos_receipt'] = [
                    'id' => $saleId,
                    'items' => $saleItems,
                    'total' => $total,
                    'amount_paid' => $amountPaid,
                    'change_due' => $changeDue,
                ];
                header('Location: index.php');
                exit;
            }
        }
    }
}

$productsResult = $conn->query('SELECT `id`, `name`, `price` FROM `menu_items` WHERE `is_available` = 1 ORDER BY `name`');
$products = $productsResult->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="../styles.css">
    <title>Point of Sale</title>
    <style>
        body { background: #f5f7fb; }
        .product-card { cursor: pointer; transition: transform .12s ease, box-shadow .12s ease; }
        .product-card:hover { transform: translateY(-2px); box-shadow: 0 .5rem 1rem #00000014; }
        .cart-panel { position: sticky; top: 1rem; }
        .cart-item-name { min-width: 0; overflow-wrap: anywhere; }
        @media print {
            body * { visibility: hidden; }
            #receipt, #receipt * { visibility: visible; }
            #receipt { position: absolute; inset: 0; width: 100%; }
            .no-print { display: none !important; }
        }

        /* ===== MOBILE LANG. Desktop (992px pataas) ay walang binago ===== */
        /* Itinatago sa desktop ang mga bagong element (cart bar, backdrop, close button) */
        .cart-bar, .cart-backdrop, .cart-close { display: none; }

        /* Phone at tablet: nasa ibaba ng menu ang cart kaya gagawin itong bottom sheet */
        @media (max-width: 991.98px) {
            /* Para hindi matakpan ng cart bar ang mga huling item sa menu */
            #checkout-form { padding-bottom: 5.5rem; }
            .navbar .btn { min-height: 2.75rem; white-space: nowrap; }
            .product-card:hover { transform: none; box-shadow: none; }
            .product-card:active { transform: scale(.97); }

            /* Ang dating .cart-panel mismo ang bottom sheet, pareho pa rin ang laman */
            .cart-panel {
                position: fixed; top: auto; left: 0; right: 0; bottom: 0; z-index: 1060;
                max-width: 40rem; margin: 0 auto;
                max-height: 90vh; max-height: 90dvh;
                display: flex; flex-direction: column;
                border-radius: 1rem 1rem 0 0;
                box-shadow: 0 -.5rem 1.5rem #00000040;
                transform: translateY(105%); visibility: hidden;
                transition: transform .25s ease, visibility 0s linear .25s;
            }
            .cart-panel.open { transform: none; visibility: visible; transition: transform .25s ease; }
            .cart-panel .card-header { flex: 0 0 auto; border-radius: 1rem 1rem 0 0; }
            .cart-panel .card-body {
                flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column;
                overflow-y: auto; overscroll-behavior: contain; padding-bottom: calc(1rem + env(safe-area-inset-bottom));
            }
            .cart-panel .card-body > * { flex: 0 0 auto; }
            /* Ang listahan ng items lang ang nag-i-scroll. Laging kita ang total, bayad at Complete Sale */
            #cart-items { flex: 1 1 auto; min-height: 5.5rem; overflow-y: auto; }
            /* Maikling screen (maliit na phone o naka-landscape): siksik na espasyo para mas maraming items ang kita */
            @media (max-height: 600px) {
                .cart-panel .card-header { padding-top: .35rem !important; padding-bottom: .35rem !important; }
                .cart-panel .card-body { padding: .5rem 1rem calc(.5rem + env(safe-area-inset-bottom)); }
                .cart-panel hr { margin: .35rem 0; }
                .cart-panel .card-body .mb-3 { margin-bottom: .4rem !important; }
                .cart-panel .form-label { margin-bottom: .15rem; }
                #amount-paid { min-height: 2.75rem; }
                #checkout-button { min-height: 2.9rem; }
                #cart-items { min-height: 3.5rem; }
            }
            /* Phone na naka-landscape: halos buong taas ang sheet */
            @media (max-height: 480px) and (orientation: landscape) {
                .cart-panel { max-height: 100vh; max-height: 100dvh; border-radius: .75rem .75rem 0 0; }
            }

            /* Pangalan sa taas, quantity at amount sa baba, para hindi sumikip */
            #cart-items > div { flex-wrap: wrap; }
            #cart-items .cart-item-name { flex: 1 1 100%; }
            #cart-items > div > strong { margin-left: auto; }

            /* Mas malalaking button para madaling pindutin */
            .cart-panel .btn-group-sm > .btn { min-width: 2.75rem; min-height: 2.75rem; font-size: 1.15rem; }
            /* Ang bilang ng quantity (naka-disable na button) ay dapat madaling mabasa */
            .cart-panel .btn-group-sm > .btn.disabled { opacity: 1; color: var(--tr-text, #2B1D16); font-weight: 600; }
            .cart-panel .card-header .btn { min-height: 2.75rem; }
            #amount-paid { min-height: 3rem; font-size: 1.15rem; }
            #checkout-button { min-height: 3.25rem; font-size: 1.1rem; }

            /* Floating cart bar sa ibaba: bilang ng items at total */
            .cart-bar {
                display: flex; position: fixed; left: 0; right: 0; bottom: 0; z-index: 1040;
                padding: .75rem .75rem calc(.75rem + env(safe-area-inset-bottom));
                pointer-events: none;
            }
            .cart-bar[hidden] { display: none; }
            .cart-bar button {
                pointer-events: auto; display: flex; align-items: center; gap: .75rem;
                width: 100%; max-width: 40rem; margin: 0 auto; min-height: 3.5rem;
                border: 0; border-radius: .9rem; padding: .5rem 1rem;
                background: var(--tr-maroon, #7B1E12); color: #fff; font-weight: 600;
                box-shadow: 0 .5rem 1.25rem #2b161659;
            }
            .cart-bar button:active { background: var(--tr-maroon-dark, #5E160D); }
            .cart-bar-count { min-width: 1.9rem; height: 1.9rem; line-height: 1.9rem; text-align: center; border-radius: 50%; background: var(--tr-gold, #E9A23B); color: var(--tr-text, #2B1D16); }
            .cart-bar-label { flex: 1; text-align: left; }

            .cart-backdrop {
                display: block; position: fixed; inset: 0; z-index: 1050; background: #2b1d168c;
                opacity: 0; visibility: hidden; transition: opacity .25s ease, visibility 0s linear .25s;
            }
            .cart-backdrop.show { opacity: 1; visibility: visible; transition: opacity .25s ease; }
            .cart-close { display: inline-block; }
            body.cart-open { overflow: hidden; }
        }

        /* Maliit na phone: siksik na header at buong lapad na search */
        @media (max-width: 575.98px) {
            .navbar { padding-top: .35rem; padding-bottom: .35rem; }
            .navbar > .container { flex-wrap: nowrap; gap: .5rem; }
            .navbar-brand { font-size: 1.05rem; margin-right: 0; white-space: nowrap; }
            .navbar .gap-3 { gap: .5rem !important; min-width: 0; }
            .navbar .text-secondary { min-width: 0; max-width: 7.5rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .9rem; }
            #product-search { flex: 1 1 auto; max-width: none !important; margin-left: .75rem; }
            .product-card .card-body { padding: .75rem; }
        }
        @media (prefers-reduced-motion: reduce) {
            .cart-panel, .cart-backdrop { transition: none !important; }
        }
    </style>
</head>
<body>
    <nav class="navbar bg-white border-bottom">
        <div class="container">
            <span class="navbar-brand fw-semibold">Point of Sale</span>
            <div class="d-flex align-items-center gap-3">
                <span class="text-secondary">Cashier: <?= posEscape((string) ($_SESSION['username'] ?? '')) ?></span>
                <form method="POST" class="m-0">
                    <input type="hidden" name="csrf_token" value="<?= posEscape($csrfToken) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit" class="btn btn-outline-danger btn-sm">Log out</button>
                </form>
            </div>
        </div>
    </nav>

    <main class="container py-4">
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= posEscape($error) ?></div>
        <?php endif; ?>

        <?php if (is_array($receipt)): ?>
            <section id="receipt" class="card mb-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <h2 class="h4">Sale complete</h2>
                            <p class="text-secondary mb-3">Receipt #<?= (int) $receipt['id'] ?></p>
                        </div>
                        <button type="button" class="btn btn-outline-secondary no-print" onclick="window.print()">Print</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead><tr><th>Item</th><th>Qty</th><th>Price</th><th class="text-end">Amount</th></tr></thead>
                            <tbody>
                                <?php foreach ($receipt['items'] as $item): ?>
                                    <tr>
                                        <td><?= posEscape($item['name']) ?></td>
                                        <td><?= (int) $item['quantity'] ?></td>
                                        <td>$<?= posEscape($item['unit_price']) ?></td>
                                        <td class="text-end">$<?= posEscape($item['line_total']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="ms-auto" style="max-width: 18rem;">
                        <div class="d-flex justify-content-between"><span>Total</span><strong>₱<?= posEscape($receipt['total']) ?></strong></div>
                        <div class="d-flex justify-content-between"><span>Paid</span><span>₱<?= posEscape($receipt['amount_paid']) ?></span></div>
                        <div class="d-flex justify-content-between"><span>Change</span><span>₱<?= posEscape($receipt['change_due']) ?></span></div>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <form method="POST" id="checkout-form">
            <input type="hidden" name="csrf_token" value="<?= posEscape($csrfToken) ?>">
            <input type="hidden" name="action" value="checkout">
            <input type="hidden" name="cart" id="cart-data">
            <div class="row g-4">
                <section class="col-lg-7" aria-labelledby="menu-heading">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h1 class="h3 mb-0" id="menu-heading">Menu</h1>
                        <input type="search" class="form-control" id="product-search" placeholder="Search menu" aria-label="Search menu" style="max-width: 16rem;">
                    </div>
                    <?php if ($products === []): ?>
                        <div class="alert alert-info">No menu items are available.</div>
                    <?php else: ?>
                        <div class="row row-cols-2 row-cols-sm-2 row-cols-xl-3 g-3" id="product-list">
                            <?php foreach ($products as $product): ?>
                                <div class="col product-column" data-search="<?= posEscape(strtolower($product['name'])) ?>">
                                    <button
                                        type="button"
                                        class="card product-card text-start w-100 h-100 border-0"
                                        data-product-id="<?= (int) $product['id'] ?>"
                                        data-product-name="<?= posEscape($product['name']) ?>"
                                        data-product-price="<?= posEscape((string) $product['price']) ?>"
                                    >
                                        <span class="card-body">
                                            <span class="d-block fw-semibold"><?= posEscape($product['name']) ?></span>
                                            <span class="d-block text-success mt-2">₱<?= posEscape(number_format((float) $product['price'], 2)) ?></span>
                                        </span>
                                    </button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <aside class="col-lg-5">
                    <div class="card cart-panel" id="cart-sheet">
                        <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
                            <h2 class="h5 mb-0">Current Sale</h2>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-sm btn-outline-danger" id="clear-cart">Clear</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary cart-close" id="cart-close" aria-label="Close the order and go back to the menu">Close</button>
                            </div>
                        </div>
                        <div class="card-body">
                            <div id="empty-cart" class="text-center text-secondary py-4">Select menu items to start a sale.</div>
                            <div id="cart-items" class="mb-3"></div>
                            <hr>
                            <div class="d-flex justify-content-between fs-5 mb-3">
                                <span>Total</span><strong id="cart-total">$0.00</strong>
                            </div>
                            <label for="amount-paid" class="form-label">Amount paid</label>
                            <div class="input-group mb-2">
                                <span class="input-group-text">₱</span>
                                <input type="number" class="form-control" id="amount-paid" name="amount_paid" min="0" step="0.01" placeholder="0.00" required>
                            </div>
                            <div class="d-flex justify-content-between text-secondary mb-3">
                                <span>Change</span><span id="change-due">$0.00</span>
                            </div>
                            <button type="submit" class="btn btn-success w-100" id="checkout-button" disabled>Complete Sale</button>
                        </div>
                    </div>
                </aside>
            </div>

            <!-- Para sa phone lang: cart bar sa ibaba at backdrop ng bottom sheet -->
            <div class="cart-backdrop" id="cart-backdrop"></div>
            <div class="cart-bar" id="cart-bar" hidden>
                <button type="button" id="cart-open" aria-controls="cart-sheet" aria-expanded="false">
                    <span class="cart-bar-count" id="bar-count">0</span>
                    <span class="cart-bar-label">View order</span>
                    <strong id="bar-total">₱0.00</strong>
                </button>
            </div>
        </form>
    </main>

    <script>
        const cart = new Map();
        const productButtons = document.querySelectorAll('[data-product-id]');
        const cartItems = document.getElementById('cart-items');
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
        const barCount = document.getElementById('bar-count');
        const barTotal = document.getElementById('bar-total');
        const phoneQuery = window.matchMedia('(max-width: 991.98px)');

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

                const row = document.createElement('div');
                row.className = 'd-flex align-items-center gap-2 py-2 border-bottom';

                const name = document.createElement('div');
                name.className = 'cart-item-name flex-grow-1';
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

                const count = document.createElement('span');
                count.className = 'btn btn-outline-secondary disabled';
                count.textContent = item.quantity;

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

                const lineAmount = document.createElement('strong');
                lineAmount.className = 'text-nowrap';
                lineAmount.textContent = formatMoney(lineCents);

                row.append(name, quantity, lineAmount);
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
            cartPanel.classList.add('open');
            cartBackdrop.classList.add('show');
            document.body.classList.add('cart-open');
            cartPanel.setAttribute('role', 'dialog');
            cartPanel.setAttribute('aria-modal', 'true');
            cartPanel.setAttribute('aria-label', 'Current Sale');
            cartOpen.setAttribute('aria-expanded', 'true');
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
            if (!cartBar.hidden) cartOpen.focus();
        }

        productButtons.forEach((button) => {
            button.addEventListener('click', () => {
                const id = button.dataset.productId;
                const priceCents = Math.round(Number(button.dataset.productPrice) * 100);
                const current = cart.get(id);

                if (current) {
                    if (current.quantity < 999) current.quantity += 1;
                } else {
                    cart.set(id, {
                        name: button.dataset.productName,
                        priceCents,
                        quantity: 1
                    });
                }
                renderCart();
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
            document.querySelectorAll('.product-column').forEach((column) => {
                column.classList.toggle('d-none', !column.dataset.search.includes(search));
            });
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
            if (event.key === 'Escape') closeCart();
        });

        // Kapag lumaki ang screen habang bukas ang sheet (hal. ini-rotate), isara ito
        phoneQuery.addEventListener('change', () => {
            if (!phoneQuery.matches) closeCart();
        });

        renderCart();
    </script>
</body>
</html>
