<?php
require_once __DIR__ . '/../_session.php';
requireRole('cashier');

require_once __DIR__ . '/../_conn.php';
require_once __DIR__ . '/../_pos.php';

$menuAvailabilityColumn = $conn->query("SHOW COLUMNS FROM `menu_items` LIKE 'is_available'");
if ($menuAvailabilityColumn === false || $menuAvailabilityColumn->num_rows === 0) {
    $conn->query("ALTER TABLE `menu_items` ADD COLUMN `is_available` TINYINT(1) NOT NULL DEFAULT 1");
}

ensurePosTables($conn);

$error = '';

if (empty($_SESSION['pos_csrf_token'])) {
    $_SESSION['pos_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['pos_csrf_token'];
$receipt = $_SESSION['pos_receipt'] ?? null;
unset($_SESSION['pos_receipt']);
$message = $_SESSION['pos_message'] ?? '';
unset($_SESSION['pos_message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your session expired. Refresh the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'logout') {
        destroyAppSession();
        header('Location: ../login.php');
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
                    'unit_price' => posFormatDecimal($unitPriceCents),
                    'line_total' => posFormatDecimal($lineTotalCents),
                ];
            }

            $itemQuery->close();

            if ($error === '' && $amountPaidCents < $totalCents) {
                $error = 'The payment amount is less than the total.';
            }

            if ($error === '') {
                $changeCents = $amountPaidCents - $totalCents;
                $total = posFormatDecimal($totalCents);
                $amountPaid = posFormatDecimal($amountPaidCents);
                $changeDue = posFormatDecimal($changeCents);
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
                    VALUES (?, ?, ?, ?, ?, CAST(? AS DECIMAL(10,2)) * ?)'
                );

                foreach ($saleItems as $saleItem) {
                    $lineInsert->bind_param(
                        'iisissi',
                        $saleId,
                        $saleItem['id'],
                        $saleItem['name'],
                        $saleItem['quantity'],
                        $saleItem['unit_price'],
                        $saleItem['unit_price'],
                        $saleItem['quantity']
                    );
                    $lineInsert->execute();
                }

                $lineInsert->close();

                // Let MySQL calculate the saved total from the saved line items,
                // then use that value for payment and change as well.
                $totalQuery = $conn->prepare(
                    'SELECT COALESCE(SUM(ROUND(`line_total` * 100)), 0) AS `total_cents`
                    FROM `pos_sale_items` WHERE `sale_id` = ?'
                );
                $totalQuery->bind_param('i', $saleId);
                $totalQuery->execute();
                $totalQuery->bind_result($persistedTotalCents);
                $totalQuery->fetch();
                $totalQuery->close();
                $persistedTotalCents = (int) $persistedTotalCents;

                if ($amountPaidCents < $persistedTotalCents) {
                    $conn->rollback();
                    $error = 'The payment amount is less than the verified sale total. Review the cart and payment.';
                } else {
                    $totalCents = $persistedTotalCents;
                    $changeCents = $amountPaidCents - $totalCents;
                    $total = posFormatDecimal($totalCents);
                    $amountPaid = posFormatDecimal($amountPaidCents);
                    $changeDue = posFormatDecimal($changeCents);
                    $saleUpdate = $conn->prepare(
                        'UPDATE `pos_sales` SET `total` = ?, `amount_paid` = ?, `change_due` = ? WHERE `id` = ?'
                    );
                    $saleUpdate->bind_param('sssi', $total, $amountPaid, $changeDue, $saleId);
                    $saleUpdate->execute();
                    $saleUpdate->close();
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
    <link rel="stylesheet" href="../styles.css?v=<?= filemtime(__DIR__ . '/../styles.css') ?>">
    <title>Point of Sale</title>
</head>
<body>
    <?php $activeCashierTab = 'pos'; require __DIR__ . '/_nav.php'; ?>

    <div id="cart-add-toast" class="pos-add-toast" role="status" aria-live="polite" aria-atomic="true" hidden>
        <span class="pos-add-toast-icon" aria-hidden="true">✓</span>
        <span>Item added to order!</span>
    </div>

    <main class="container py-4">
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= posEscape($error) ?></div>
        <?php endif; ?>
        <?php if ($message !== ''): ?>
            <div class="alert alert-success" role="status"><?= posEscape($message) ?></div>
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
                                        <td>&#8369;<?= posEscape(number_format((float) $item['unit_price'], 2)) ?></td>
                                        <td class="text-end">&#8369;<?= posEscape(number_format((float) $item['line_total'], 2)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="ms-auto cash-payment">
                        <div class="d-flex justify-content-between"><span>Total</span><strong>₱<?= posEscape(number_format((float) $receipt['total'], 2)) ?></strong></div>
                        <div class="d-flex justify-content-between"><span>Paid</span><span>₱<?= posEscape(number_format((float) $receipt['amount_paid'], 2)) ?></span></div>
                        <div class="d-flex justify-content-between"><span>Change</span><span>₱<?= posEscape(number_format((float) $receipt['change_due'], 2)) ?></span></div>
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
                        <h1 class="h3 mb-0" id="menu-heading" tabindex="-1">Menu</h1>
                        <input type="search" class="form-control pos-search" id="product-search" placeholder="Search menu" aria-label="Search menu">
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
                        <div id="product-search-empty" class="alert alert-light border pos-search-empty d-none mt-3" role="status" aria-live="polite">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.3"/><path d="m15.5 15.5 4.2 4.2"/></svg>
                            <span>No menu items match your search.</span>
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
                            <div id="cart-items" class="mb-3">
                                <table class="table table-sm mb-0 cart-items-table">
                                    <thead class="visually-hidden">
                                        <tr>
                                            <th scope="col">Item</th>
                                            <th scope="col">Quantity</th>
                                            <th scope="col">Line total</th>
                                        </tr>
                                    </thead>
                                    <tbody id="cart-items-list"></tbody>
                                </table>
                            </div>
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="pos.js?v=<?= filemtime(__DIR__ . '/pos.js') ?>"></script>
</body>
</html>
