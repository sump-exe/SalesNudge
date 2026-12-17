<?php
require_once __DIR__ . '/../_session.php';
startAppSession();
$isManager = ($_SESSION['role'] ?? '') === 'manager';
requireRole($isManager ? 'manager' : 'cashier');
if ($isManager && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../manager/orderHistory.php');
    exit;
}

require_once __DIR__ . '/../_conn.php';
require_once __DIR__ . '/../_pos.php';

ensurePosTables($conn);
$error = '';
$refundSetupAvailable = true;
try {
    ensurePosRefundSchema($conn);
} catch (RuntimeException $exception) {
    error_log('Unable to initialize cashier refund tracking: ' . $exception->getMessage());
    $error = 'Refunds are temporarily unavailable because refund tracking could not be initialized.';
    $refundSetupAvailable = false;
}

if (empty($_SESSION['pos_csrf_token'])) {
    $_SESSION['pos_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['pos_csrf_token'];
$message = $_SESSION['pos_message'] ?? '';
unset($_SESSION['pos_message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'refund') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your session expired. Refresh the page and try again.';
    } else {
        $saleId = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
        $reasonInput = $_POST['refund_reason'] ?? null;
        $reason = is_string($reasonInput) ? trim($reasonInput) : '';
        $itemsInput = $_POST['refund_items'] ?? null;
        $itemsPayload = is_string($itemsInput) ? json_decode($itemsInput, true) : null;
        $requestedQuantities = [];

        if (!$refundSetupAvailable) {
            $error = 'Refunds are temporarily unavailable because refund tracking could not be initialized.';
        } elseif (!is_array($itemsPayload) || $itemsPayload === [] || count($itemsPayload) > 100) {
            $error = 'Select at least one item to refund.';
        } else {
            foreach ($itemsPayload as $item) {
                if (!is_array($item)) {
                    $error = 'The selected refund items are invalid.';
                    break;
                }
                $saleItemId = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
                $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
                if ($saleItemId === false || $saleItemId < 1 || $quantity === false || $quantity < 1
                    || isset($requestedQuantities[$saleItemId])) {
                    $error = 'The selected refund items are invalid.';
                    break;
                }
                $requestedQuantities[$saleItemId] = $quantity;
            }
        }

        if ($error === '' && ($saleId === false || $saleId < 1)) {
            $error = 'Enter a valid receipt number.';
        } elseif ($error === '' && ($reason === '' || !preg_match('/^.{1,255}$/us', $reason))) {
            $error = 'Enter a refund reason of no more than 255 characters.';
        } elseif ($error === '') {
            $transactionStarted = false;
            try {
                $conn->begin_transaction();
                $transactionStarted = true;
                $saleQuery = $conn->prepare(
                    'SELECT `refunded_at` FROM `pos_sales` WHERE `id` = ? FOR UPDATE'
                );
                $saleQuery->bind_param('i', $saleId);
                $saleQuery->execute();
                $saleQuery->bind_result($refundedAt);
                $saleFound = $saleQuery->fetch();
                $saleQuery->close();

                if (!$saleFound) {
                    $conn->rollback();
                    $transactionStarted = false;
                    $error = 'No sale was found for that receipt number.';
                } elseif ($refundedAt !== null) {
                    $conn->rollback();
                    $transactionStarted = false;
                    $error = 'This sale has already been refunded.';
                } else {
                    $saleItemsQuery = $conn->prepare(
                        'SELECT
                            items.`id`,
                            items.`quantity`,
                            items.`unit_price`,
                            COALESCE(refunded.`refunded_quantity`, 0) AS `refunded_quantity`
                        FROM `pos_sale_items` AS items
                        LEFT JOIN (
                            SELECT `sale_item_id`, SUM(`quantity`) AS `refunded_quantity`
                            FROM `pos_refund_items`
                            GROUP BY `sale_item_id`
                        ) AS refunded ON refunded.`sale_item_id` = items.`id`
                        WHERE items.`sale_id` = ?'
                    );
                    $saleItemsQuery->bind_param('i', $saleId);
                    $saleItemsQuery->execute();
                    $saleItems = $saleItemsQuery->get_result()->fetch_all(MYSQLI_ASSOC);
                    $saleItemsQuery->close();
                    $itemsById = [];
                    foreach ($saleItems as $saleItem) {
                        $itemsById[(int) $saleItem['id']] = $saleItem;
                    }

                    if ($saleItems === []) {
                        $conn->rollback();
                        $transactionStarted = false;
                        $error = 'This receipt has no refundable item details.';
                    } else {
                        $refundCents = 0;
                        $refundLines = [];
                        foreach ($requestedQuantities as $saleItemId => $quantity) {
                            if (!isset($itemsById[$saleItemId])) {
                                $error = 'A selected item does not belong to this receipt.';
                                break;
                            }
                            $saleItem = $itemsById[$saleItemId];
                            $remainingQuantity = (int) $saleItem['quantity'] - (int) $saleItem['refunded_quantity'];
                            $unitPriceCents = posMoneyToCents((string) $saleItem['unit_price']);
                            if ($quantity > $remainingQuantity || $unitPriceCents === null) {
                                $error = 'An item quantity is no longer refundable. Reload the receipt and try again.';
                                break;
                            }
                            $lineCents = $unitPriceCents * $quantity;
                            if ($refundCents > 9999999999 - $lineCents) {
                                $error = 'The refund amount exceeds the supported amount.';
                                break;
                            }
                            $refundCents += $lineCents;
                            $refundLines[] = [
                                'id' => $saleItemId,
                                'quantity' => $quantity,
                                'unit_price' => posFormatDecimal($unitPriceCents),
                                'line_total' => posFormatDecimal($lineCents),
                            ];
                        }

                        if ($error !== '') {
                            $conn->rollback();
                            $transactionStarted = false;
                        } else {
                            $refundTotal = posFormatDecimal($refundCents);
                            $cashierUsername = (string) ($_SESSION['username'] ?? '');
                            $refundInsert = $conn->prepare(
                                'INSERT INTO `pos_refunds`
                                (`sale_id`, `cashier_username`, `refund_total`, `refund_reason`)
                                VALUES (?, ?, ?, ?)'
                            );
                            $refundInsert->bind_param('isss', $saleId, $cashierUsername, $refundTotal, $reason);
                            $refundInsert->execute();
                            $refundId = $conn->insert_id;
                            $refundInsert->close();

                            $refundItemInsert = $conn->prepare(
                                'INSERT INTO `pos_refund_items`
                                (`refund_id`, `sale_item_id`, `quantity`, `unit_price`, `line_total`)
                                VALUES (?, ?, ?, ?, ?)'
                            );
                            foreach ($refundLines as $refundLine) {
                                $refundItemInsert->bind_param(
                                    'iiiss',
                                    $refundId,
                                    $refundLine['id'],
                                    $refundLine['quantity'],
                                    $refundLine['unit_price'],
                                    $refundLine['line_total']
                                );
                                $refundItemInsert->execute();
                            }
                            $refundItemInsert->close();

                            $fullyRefunded = true;
                            foreach ($saleItems as $saleItem) {
                                $itemId = (int) $saleItem['id'];
                                $selectedQuantity = $requestedQuantities[$itemId] ?? 0;
                                if ((int) $saleItem['refunded_quantity'] + $selectedQuantity < (int) $saleItem['quantity']) {
                                    $fullyRefunded = false;
                                    break;
                                }
                            }

                            if ($fullyRefunded) {
                                $saleRefundUpdate = $conn->prepare(
                                    'UPDATE `pos_sales`
                                    SET `refunded_at` = CURRENT_TIMESTAMP, `refunded_by` = ?, `refund_reason` = ?
                                    WHERE `id` = ? AND `refunded_at` IS NULL'
                                );
                                $saleRefundUpdate->bind_param('ssi', $cashierUsername, $reason, $saleId);
                                $saleRefundUpdate->execute();
                                $saleRefundUpdate->close();
                            }

                            $conn->commit();
                            $transactionStarted = false;
                            $_SESSION['pos_message'] = 'Refund recorded for Sale #' . $saleId . '. Return ₱'
                                . posFormatMoney($refundCents) . ' to the customer.';
                            header('Location: ' . ($isManager ? '../manager/orderHistory.php' : 'refunds.php'));
                            exit;
                        }
                    }
                }
            } catch (mysqli_sql_exception $exception) {
                if ($transactionStarted) {
                    $conn->rollback();
                }
                error_log('Unable to refund cashier sale: ' . $exception->getMessage());
                $error = 'The refund could not be completed. Please try again.';
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'logout') {
    $error = 'Invalid action.';
}

if ($isManager && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($error !== '') {
        $_SESSION['pos_error'] = $error;
    }
    header('Location: ../manager/orderHistory.php');
    exit;
}

$recentSales = [];
if ($refundSetupAvailable) {
    try {
        $recentSalesResult = $conn->query(
            'SELECT
                sales.`id`,
                sales.`total`,
                sales.`created_at`,
                sales.`refunded_at`,
                CASE
                    WHEN sales.`refunded_at` IS NOT NULL THEN sales.`total`
                    ELSE COALESCE(refunds.`refunded_total`, 0)
                END AS `refunded_total`
            FROM `pos_sales` AS sales
            LEFT JOIN (
                SELECT `sale_id`, SUM(`refund_total`) AS `refunded_total`
                FROM `pos_refunds`
                GROUP BY `sale_id`
            ) AS refunds ON refunds.`sale_id` = sales.`id`
            ORDER BY sales.`created_at` DESC, sales.`id` DESC
            LIMIT 10'
        );
        $recentSales = $recentSalesResult->fetch_all(MYSQLI_ASSOC);
    } catch (mysqli_sql_exception $exception) {
        error_log('Unable to load cashier recent sales: ' . $exception->getMessage());
        $error = 'Recent sales are temporarily unavailable.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="../styles.css">
    <title>Cashier | Refunds</title>
    <script src="../_live_refresh.js" defer></script>
</head>
<body>
    <?php $activeCashierTab = 'refunds'; require __DIR__ . '/_nav.php'; ?>
    <main class="container py-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h1 class="h2 mb-1">Refunds</h1>
                <p class="text-secondary mb-0">Select a receipt, then choose the item quantities to refund. Sales update automatically every 15 seconds.</p>
            </div>
            <button type="button" class="btn btn-warning" data-bs-toggle="modal" data-bs-target="#refundModal" <?= $refundSetupAvailable ? '' : 'disabled' ?>>Refund sale</button>
        </div>
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= posEscape($error) ?></div>
        <?php endif; ?>
        <?php if ($message !== ''): ?>
            <div class="alert alert-success" role="status"><?= posEscape($message) ?></div>
        <?php endif; ?>

        <section class="card" aria-labelledby="recent-sales-heading">
            <div class="card-body">
                <h2 class="h4" id="recent-sales-heading">Recent sales</h2>
                <?php if ($recentSales === []): ?>
                    <p class="text-secondary mb-0">No sales have been recorded yet.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped align-middle mb-0">
                            <thead>
                                <tr><th scope="col">Receipt</th><th scope="col">Date</th><th scope="col">Total</th><th scope="col">Refunded</th><th scope="col">Status</th><th scope="col">Action</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentSales as $sale): ?>
                                    <?php
                                    $saleTotalCents = posMoneyToCents((string) $sale['total']) ?? 0;
                                    $refundedTotalCents = posMoneyToCents((string) $sale['refunded_total']) ?? 0;
                                    ?>
                                    <tr>
                                        <td>#<?= (int) $sale['id'] ?></td>
                                        <td class="text-nowrap"><?= posEscape($sale['created_at']) ?></td>
                                        <td class="text-nowrap">₱<?= posEscape(number_format((float) $sale['total'], 2)) ?></td>
                                        <td class="text-nowrap">₱<?= posEscape(number_format((float) $sale['refunded_total'], 2)) ?></td>
                                        <td>
                                            <?php if ($refundedTotalCents === 0): ?>
                                                Completed
                                            <?php elseif ($sale['refunded_at'] !== null || $refundedTotalCents >= $saleTotalCents): ?>
                                                Fully refunded
                                            <?php else: ?>
                                                Partially refunded
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($refundedTotalCents < $saleTotalCents && $sale['refunded_at'] === null && $refundSetupAvailable): ?>
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-outline-warning"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#refundModal"
                                                    data-refund-sale-id="<?= (int) $sale['id'] ?>"
                                                >Refund</button>
                                            <?php elseif ($sale['refunded_at'] !== null || $refundedTotalCents >= $saleTotalCents): ?>
                                                <button type="button" class="btn btn-sm btn-secondary" disabled>Refunded</button>
                                            <?php else: ?>
                                                <span class="text-secondary">No refundable amount</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <div class="modal fade" id="refundModal" tabindex="-1" aria-labelledby="refundModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <form method="POST" id="refund-form">
                        <input type="hidden" name="csrf_token" value="<?= posEscape($csrfToken) ?>">
                        <input type="hidden" name="action" value="refund">
                        <input type="hidden" name="refund_items" id="refund-items-json">
                        <div class="modal-header">
                            <h2 class="modal-title fs-5" id="refundModalLabel">Refund sale items</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="refund-sale-id" class="form-label">Receipt number</label>
                                <div class="input-group">
                                    <input type="number" class="form-control" id="refund-sale-id" name="sale_id" min="1" step="1" required>
                                    <button type="button" class="btn btn-outline-secondary" id="load-refund-sale">Load sale</button>
                                </div>
                            </div>
                            <div id="refund-load-error" class="alert alert-danger d-none" role="alert"></div>
                            <div id="refund-sale-summary" class="small text-secondary mb-3" aria-live="polite"></div>
                            <div id="refund-item-list" class="mb-3"></div>
                            <p id="refund-total-preview" class="fw-semibold d-none">Refund amount: <span>₱0.00</span></p>
                            <div>
                                <label for="refund-reason" class="form-label">Refund reason</label>
                                <input type="text" class="form-control" id="refund-reason" name="refund_reason" maxlength="255" required>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-warning" id="submit-refund" disabled>Record refund</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </main>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="refunds.js?v=<?= filemtime(__DIR__ . '/refunds.js') ?>"></script>
</body>
</html>
