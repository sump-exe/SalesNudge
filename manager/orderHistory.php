<?php
require_once __DIR__ . '/../_session.php';
requireRole('manager');

require_once __DIR__ . '/../_conn.php';
require_once __DIR__ . '/../_pos.php';

const ORDER_HISTORY_PAGE_SIZE = 10;

$error = '';
$sales = [];
$itemsBySale = [];
if (empty($_SESSION['pos_csrf_token'])) {
    $_SESSION['pos_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['pos_csrf_token'];
$refundError = $_SESSION['pos_error'] ?? '';
$refundMessage = $_SESSION['pos_message'] ?? '';
unset($_SESSION['pos_error']);
unset($_SESSION['pos_message']);
$searchInput = $_GET['search'] ?? '';
$search = is_string($searchInput) ? trim($searchInput) : '';
$requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $requestedPage !== false && $requestedPage > 0 ? $requestedPage : 1;
$totalOrders = 0;
$totalPages = 0;
$offset = 0;
$limit = ORDER_HISTORY_PAGE_SIZE;
$pageRangeStart = 1;
$pageRangeEnd = 1;

function orderHistoryEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function orderHistoryPaidAmount(array $sale): string
{
    return number_format((float) $sale['total'] + (float) $sale['change_due'], 2);
}

try {
    ensurePosRefundSchema($conn);
    $countSql = 'SELECT COUNT(*) AS `total_orders` FROM `pos_sales` AS sales';
    if ($search !== '') {
        $countSql .= " WHERE CAST(sales.`id` AS CHAR) LIKE ?
            OR sales.`cashier_username` LIKE ?
            OR CAST(sales.`created_at` AS CHAR) LIKE ?
            OR EXISTS (
                SELECT 1 FROM `pos_sale_items` AS search_items
                WHERE search_items.`sale_id` = sales.`id`
                    AND search_items.`item_name` LIKE ?
            )";
        $stmt = $conn->prepare($countSql);
        $pattern = '%' . $search . '%';
        $stmt->bind_param('ssss', $pattern, $pattern, $pattern, $pattern);
        $stmt->execute();
        $totalOrders = (int) $stmt->get_result()->fetch_assoc()['total_orders'];
        $stmt->close();
    } else {
        $countResult = $conn->query($countSql);
        $totalOrders = (int) $countResult->fetch_assoc()['total_orders'];
    }

    $totalPages = (int) ceil($totalOrders / ORDER_HISTORY_PAGE_SIZE);
    $page = $totalPages === 0 ? 1 : min($page, $totalPages);
    $pageRangeStart = max(1, $page - 2);
    $pageRangeEnd = min($totalPages, $page + 2);
    $offset = ($page - 1) * ORDER_HISTORY_PAGE_SIZE;

    $salesSql = 'SELECT
            sales.`id` AS `sale_id`,
            sales.`cashier_username`,
            sales.`total`,
            sales.`amount_paid`,
            sales.`change_due`,
            sales.`created_at`,
            CASE
                WHEN sales.`refunded_at` IS NOT NULL THEN sales.`total`
                ELSE COALESCE(refunds.`refund_total`, 0)
            END AS `refund_total`,
            COALESCE(latest_refund.`created_at`, sales.`refunded_at`) AS `latest_refund_at`,
            COALESCE(latest_refund.`cashier_username`, sales.`refunded_by`) AS `refunded_by`,
            COALESCE(latest_refund.`refund_reason`, sales.`refund_reason`) AS `refund_reason`
        FROM `pos_sales` AS sales
        LEFT JOIN (
            SELECT `sale_id`, SUM(`refund_total`) AS `refund_total`, MAX(`id`) AS `latest_refund_id`
            FROM `pos_refunds`
            GROUP BY `sale_id`
        ) AS refunds ON refunds.`sale_id` = sales.`id`
        LEFT JOIN `pos_refunds` AS latest_refund ON latest_refund.`id` = refunds.`latest_refund_id`
        ';

    if ($search !== '') {
        $salesSql .= " WHERE CAST(sales.`id` AS CHAR) LIKE ?
            OR sales.`cashier_username` LIKE ?
            OR CAST(sales.`created_at` AS CHAR) LIKE ?
            OR EXISTS (
                SELECT 1 FROM `pos_sale_items` AS search_items
                WHERE search_items.`sale_id` = sales.`id`
                    AND search_items.`item_name` LIKE ?
            )";
        $salesSql .= ' ORDER BY sales.`id` DESC LIMIT ? OFFSET ?';
        $stmt = $conn->prepare($salesSql);
        $pattern = '%' . $search . '%';
        $stmt->bind_param('ssssii', $pattern, $pattern, $pattern, $pattern, $limit, $offset);
    } else {
        $salesSql .= ' ORDER BY sales.`id` DESC LIMIT ? OFFSET ?';
        $stmt = $conn->prepare($salesSql);
        $limit = ORDER_HISTORY_PAGE_SIZE;
        $stmt->bind_param('ii', $limit, $offset);
    }
    $stmt->execute();
    $sales = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if ($sales !== []) {
        $saleIds = array_map(static fn (array $sale): int => (int) $sale['sale_id'], $sales);
        $placeholders = implode(', ', array_fill(0, count($saleIds), '?'));
        $itemsStmt = $conn->prepare(
            "SELECT `sale_id`, `item_name`, `quantity`, `unit_price`, `line_total`
            FROM `pos_sale_items`
            WHERE `sale_id` IN ({$placeholders})
            ORDER BY `sale_id`, `id`"
        );
        $types = str_repeat('i', count($saleIds));
        $bindings = [$types];
        foreach ($saleIds as $index => $saleId) {
            $bindings[] = &$saleIds[$index];
        }
        call_user_func_array([$itemsStmt, 'bind_param'], $bindings);
        $itemsStmt->execute();
        foreach ($itemsStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $saleItem) {
            $itemsBySale[(int) $saleItem['sale_id']][] = $saleItem;
        }
        $itemsStmt->close();
    }
} catch (RuntimeException $exception) {
    error_log('Unable to load manager order history: ' . $exception->getMessage());
    $error = 'Order history is currently unavailable. Ensure the point-of-sale tables have been initialized, then try again.';
}

$firstRecord = $totalOrders === 0 ? 0 : $offset + 1;
$lastRecord = $offset + count($sales);
$queryForPage = static function (int $targetPage) use ($search): string {
    return '?' . http_build_query(['search' => $search, 'page' => $targetPage]);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="idle-csrf-token" content="<?= orderHistoryEscape($_SESSION['idle_csrf_token']) ?>">
    <title>Manager | Order History</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="../styles.css">
    <script src="../_idle_timeout.js" defer></script>
</head>
<body>
    <?php $navActive = 'orders'; require __DIR__ . '/_nav.php'; ?>
    <main class="container py-4 py-lg-5">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            <div>
                <h1 class="h2 mb-1">Order History</h1>
                <p class="text-secondary mb-0">Browse sales and refund records, 10 orders per page. Order data updates live without reloading the page.</p>
            </div>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= orderHistoryEscape($error) ?></div>
        <?php else: ?>
            <?php if ($refundError !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= orderHistoryEscape((string) $refundError) ?></div>
            <?php endif; ?>
            <?php if ($refundMessage !== ''): ?>
                <div class="alert alert-success" role="status"><?= orderHistoryEscape((string) $refundMessage) ?></div>
            <?php endif; ?>
            <form method="GET" class="order-search mb-3" role="search">
                <label class="visually-hidden" for="order-search">Search orders</label>
                <input type="search" class="form-control" id="order-search" name="search" value="<?= orderHistoryEscape($search) ?>" placeholder="Search sale ID, cashier, item, or date">
                <?php if ($search !== ''): ?><a class="btn btn-outline-secondary" href="orderHistory.php">Clear</a><?php endif; ?>
            </form>

            <p id="order-search-status" class="small text-secondary mb-2" role="status" aria-live="polite"></p>

            <div id="order-results">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <p class="small text-secondary mb-0" aria-live="polite">Showing <?= $firstRecord ?>–<?= $lastRecord ?> of <?= number_format($totalOrders) ?> orders</p>
            </div>

            <div class="table-responsive order-history-desktop d-none d-lg-block">
                <table class="table table-striped table-bordered align-middle">
                    <thead class="table-dark">
                        <tr>
                            <th scope="col">Sale ID</th>
                            <th scope="col">Date</th>
                            <th scope="col">Cashier</th>
                            <th scope="col">Item</th>
                            <th scope="col">Quantity</th>
                            <th scope="col">Unit Price (PHP)</th>
                            <th scope="col">Line Total (PHP)</th>
                            <th scope="col">Sale Total (PHP)</th>
                            <th scope="col">Amount Paid (PHP)</th>
                            <th scope="col">Change (PHP)</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($sales === []): ?>
                            <tr><td colspan="11" class="text-center py-4"><?= $search === '' ? 'No orders found.' : 'No orders match your search.' ?></td></tr>
                        <?php else: ?>
                            <?php foreach ($sales as $sale): ?>
                                <?php $lineItems = $itemsBySale[(int) $sale['sale_id']] ?? []; ?>
                                <?php $lineCount = max(1, count($lineItems)); ?>
                                <?php for ($lineIndex = 0; $lineIndex < $lineCount; $lineIndex++): ?>
                                    <?php $saleItem = $lineItems[$lineIndex] ?? null; ?>
                                    <tr>
                                        <?php if ($lineIndex === 0): ?>
                                            <td rowspan="<?= $lineCount ?>"><?= (int) $sale['sale_id'] ?></td>
                                            <td rowspan="<?= $lineCount ?>" class="text-nowrap"><?= orderHistoryEscape($sale['created_at']) ?></td>
                                            <td rowspan="<?= $lineCount ?>"><?= orderHistoryEscape($sale['cashier_username']) ?></td>
                                        <?php endif; ?>
                                        <td><?= $saleItem === null ? '—' : orderHistoryEscape($saleItem['item_name']) ?></td>
                                        <td><?= $saleItem === null ? '—' : (int) $saleItem['quantity'] ?></td>
                                        <td class="text-nowrap"><?= $saleItem === null ? '—' : '₱' . orderHistoryEscape(number_format((float) $saleItem['unit_price'], 2)) ?></td>
                                        <td class="text-nowrap"><?= $saleItem === null ? '—' : '₱' . orderHistoryEscape(number_format((float) $saleItem['line_total'], 2)) ?></td>
                                        <?php if ($lineIndex === 0): ?>
                                            <td rowspan="<?= $lineCount ?>" class="text-nowrap">₱<?= orderHistoryEscape(number_format((float) $sale['total'], 2)) ?></td>
                                            <td rowspan="<?= $lineCount ?>" class="text-nowrap">₱<?= orderHistoryEscape(orderHistoryPaidAmount($sale)) ?></td>
                                            <td rowspan="<?= $lineCount ?>" class="text-nowrap">₱<?= orderHistoryEscape(number_format((float) $sale['change_due'], 2)) ?></td>
                                            <td rowspan="<?= $lineCount ?>">
                                                <?php
                                                $saleTotalCents = posMoneyToCents((string) $sale['total']) ?? 0;
                                                $refundTotalCents = posMoneyToCents((string) $sale['refund_total']) ?? 0;
                                                ?>
                                                <?php if ($refundTotalCents < $saleTotalCents): ?>
                                                    <button
                                                        type="button"
                                                        class="btn btn-sm btn-outline-warning"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#refundModal"
                                                        data-refund-sale-id="<?= (int) $sale['sale_id'] ?>"
                                                    >Refund</button>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-sm btn-secondary" disabled>Refunded</button>
                                                <?php endif; ?>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endfor; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="order-mobile-list d-lg-none">
                <?php if ($sales === []): ?>
                    <div class="alert alert-secondary mb-0"><?= $search === '' ? 'No orders found.' : 'No orders match your search.' ?></div>
                <?php else: ?>
                    <?php foreach ($sales as $sale): ?>
                        <?php $lineItems = $itemsBySale[(int) $sale['sale_id']] ?? []; ?>
                        <details class="order-mobile-sale">
                            <summary>
                                <span class="order-mobile-sale-heading">
                                    <strong>Sale #<?= (int) $sale['sale_id'] ?></strong>
                                    <strong class="text-nowrap">₱<?= orderHistoryEscape(number_format((float) $sale['total'], 2)) ?></strong>
                                </span>
                                <span class="order-mobile-sale-meta"><?= orderHistoryEscape($sale['created_at']) ?> · <?= orderHistoryEscape($sale['cashier_username']) ?></span>
                            </summary>
                            <div class="order-mobile-sale-details">
                                <?php if ($lineItems === []): ?>
                                    <p class="text-secondary mb-3">No item details recorded.</p>
                                <?php else: ?>
                                    <?php foreach ($lineItems as $saleItem): ?>
                                        <article class="order-mobile-item">
                                            <div class="d-flex justify-content-between align-items-start gap-2">
                                                <h3 class="h6 mb-2 text-break"><?= orderHistoryEscape($saleItem['item_name']) ?></h3>
                                                <span class="badge text-bg-light text-nowrap">Qty <?= (int) $saleItem['quantity'] ?></span>
                                            </div>
                                            <dl class="order-mobile-item-prices mb-0">
                                                <div><dt>Unit price</dt><dd>₱<?= orderHistoryEscape(number_format((float) $saleItem['unit_price'], 2)) ?></dd></div>
                                                <div><dt>Line total</dt><dd>₱<?= orderHistoryEscape(number_format((float) $saleItem['line_total'], 2)) ?></dd></div>
                                            </dl>
                                        </article>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <dl class="order-mobile-payment mb-0">
                                    <div><dt>Amount paid</dt><dd>₱<?= orderHistoryEscape(orderHistoryPaidAmount($sale)) ?></dd></div>
                                    <div><dt>Change</dt><dd>₱<?= orderHistoryEscape(number_format((float) $sale['change_due'], 2)) ?></dd></div>
                                </dl>
                                <?php if ((float) $sale['refund_total'] > 0): ?>
                                    <p class="small text-danger mt-3 mb-0">
                                        Refund total: ₱<?= orderHistoryEscape(number_format((float) $sale['refund_total'], 2)) ?>.
                                        Refunded by <?= orderHistoryEscape((string) $sale['refunded_by']) ?> on <?= orderHistoryEscape((string) $sale['latest_refund_at']) ?>.
                                        Reason: <?= orderHistoryEscape((string) $sale['refund_reason']) ?>
                                    </p>
                                <?php endif; ?>
                                <?php
                                $saleTotalCents = posMoneyToCents((string) $sale['total']) ?? 0;
                                $refundTotalCents = posMoneyToCents((string) $sale['refund_total']) ?? 0;
                                ?>
                                <?php if ($refundTotalCents < $saleTotalCents): ?>
                                    <button
                                        type="button"
                                        class="btn btn-outline-warning mt-3"
                                        data-bs-toggle="modal"
                                        data-bs-target="#refundModal"
                                        data-refund-sale-id="<?= (int) $sale['sale_id'] ?>"
                                    >Refund</button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm btn-secondary mt-3" disabled>Refunded</button>
                                <?php endif; ?>
                            </div>
                        </details>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <?php if ($totalPages > 1): ?>
                <nav class="mt-3" aria-label="Order history pages">
                    <ul class="pagination flex-wrap mb-0">
                        <li class="page-item<?= $page <= 1 ? ' disabled' : '' ?>">
                            <?php if ($page <= 1): ?><span class="page-link">Previous</span><?php else: ?><a class="page-link" href="<?= orderHistoryEscape($queryForPage($page - 1)) ?>">Previous</a><?php endif; ?>
                        </li>
                        <?php if ($pageRangeStart > 1): ?>
                            <li class="page-item"><a class="page-link" href="<?= orderHistoryEscape($queryForPage(1)) ?>">1</a></li>
                            <?php if ($pageRangeStart > 2): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                        <?php endif; ?>
                        <?php for ($pageNumber = $pageRangeStart; $pageNumber <= $pageRangeEnd; $pageNumber++): ?>
                            <li class="page-item<?= $pageNumber === $page ? ' active' : '' ?>">
                                <?php if ($pageNumber === $page): ?><span class="page-link" aria-current="page"><?= $pageNumber ?></span><?php else: ?><a class="page-link" href="<?= orderHistoryEscape($queryForPage($pageNumber)) ?>"><?= $pageNumber ?></a><?php endif; ?>
                            </li>
                        <?php endfor; ?>
                        <?php if ($pageRangeEnd < $totalPages): ?>
                            <?php if ($pageRangeEnd < $totalPages - 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                            <li class="page-item"><a class="page-link" href="<?= orderHistoryEscape($queryForPage($totalPages)) ?>"><?= $totalPages ?></a></li>
                        <?php endif; ?>
                        <li class="page-item<?= $page >= $totalPages ? ' disabled' : '' ?>">
                            <?php if ($page >= $totalPages): ?><span class="page-link">Next</span><?php else: ?><a class="page-link" href="<?= orderHistoryEscape($queryForPage($page + 1)) ?>">Next</a><?php endif; ?>
                        </li>
                    </ul>
                </nav>
            <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="modal fade" id="refundModal" tabindex="-1" aria-labelledby="refundModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <form method="POST" action="../cashier/refunds.php" id="refund-form" class="refund-modal-form" data-refund-items-url="../cashier/refund_items.php">
                        <input type="hidden" name="csrf_token" value="<?= orderHistoryEscape($csrfToken) ?>">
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
    <script src="../cashier/refunds.js?v=<?= filemtime(__DIR__ . '/../cashier/refunds.js') ?>"></script>
    <script>
        (() => {
            const form = document.querySelector('.order-search');
            const input = document.getElementById('order-search');
            const results = document.getElementById('order-results');
            const status = document.getElementById('order-search-status');

            if (!form || !input || !results || !status) {
                return;
            }

            let debounceTimer;
            let activeRequest;

            const updateResults = async () => {
                if (activeRequest) {
                    activeRequest.abort();
                }

                activeRequest = new AbortController();
                const request = activeRequest;
                const url = new URL(window.location.href);
                const search = input.value.trim();
                url.searchParams.delete('page');
                if (search === '') {
                    url.searchParams.delete('search');
                } else {
                    url.searchParams.set('search', search);
                }

                status.textContent = 'Updating order results.';

                try {
                    const response = await fetch(url, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        signal: request.signal
                    });
                    if (!response.ok) {
                        throw new Error('Order search request failed.');
                    }

                    const document = new DOMParser().parseFromString(await response.text(), 'text/html');
                    const updatedResults = document.getElementById('order-results');
                    if (!updatedResults) {
                        throw new Error('Order search response did not contain results.');
                    }
                    if (request.signal.aborted) {
                        return;
                    }

                    results.replaceChildren(...updatedResults.childNodes);
                    window.history.replaceState(null, '', url);
                    status.textContent = '';
                } catch (error) {
                    if (error.name !== 'AbortError') {
                        // Some hosts or security layers reject fetch requests even
                        // though the same GET works as a normal page navigation.
                        // Fall back to the form's regular GET behavior so search
                        // remains usable without the in-place update.
                        window.location.assign(url);
                    }
                }
            };

            input.addEventListener('input', () => {
                window.clearTimeout(debounceTimer);
                if (activeRequest) {
                    activeRequest.abort();
                }
                debounceTimer = window.setTimeout(updateResults, 250);
            });

            form.addEventListener('submit', (event) => {
                event.preventDefault();
                window.clearTimeout(debounceTimer);
                updateResults();
            });
        })();
    </script>
    <script src="live_refresh.js"></script>
</body>
</html>
