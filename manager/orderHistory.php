<?php
require_once __DIR__ . '/../_session.php';
requireRole('manager');

require_once __DIR__ . '/../_conn.php';

const ORDER_HISTORY_PAGE_SIZE = 10;

$error = '';
$sales = [];
$itemsBySale = [];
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

try {
    $countSql = 'SELECT COUNT(*) AS `total_orders` FROM `pos_sales` AS sales';
    if ($search !== '') {
        $countSql .= " WHERE CAST(sales.`id` AS CHAR) LIKE ?
            OR sales.`cashier_username` LIKE ?
            OR DATE_FORMAT(sales.`created_at`, '%Y-%m-%d %H:%i') LIKE ?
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
            sales.`created_at`
        FROM `pos_sales` AS sales
        ';

    if ($search !== '') {
        $salesSql .= " WHERE CAST(sales.`id` AS CHAR) LIKE ?
            OR sales.`cashier_username` LIKE ?
            OR DATE_FORMAT(sales.`created_at`, '%Y-%m-%d %H:%i') LIKE ?
            OR EXISTS (
                SELECT 1 FROM `pos_sale_items` AS search_items
                WHERE search_items.`sale_id` = sales.`id`
                    AND search_items.`item_name` LIKE ?
            )";
        $salesSql .= ' ORDER BY sales.`created_at` DESC, sales.`id` DESC LIMIT ? OFFSET ?';
        $stmt = $conn->prepare($salesSql);
        $pattern = '%' . $search . '%';
        $stmt->bind_param('ssssii', $pattern, $pattern, $pattern, $pattern, $limit, $offset);
    } else {
        $salesSql .= ' ORDER BY sales.`created_at` DESC, sales.`id` DESC LIMIT ? OFFSET ?';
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
} catch (mysqli_sql_exception $exception) {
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
                <p class="text-secondary mb-0">Browse completed sales, 10 orders per page.</p>
            </div>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= orderHistoryEscape($error) ?></div>
        <?php else: ?>
            <form method="GET" class="order-search mb-3" role="search">
                <label class="visually-hidden" for="order-search">Search orders</label>
                <input type="search" class="form-control" id="order-search" name="search" value="<?= orderHistoryEscape($search) ?>" placeholder="Search sale ID, cashier, item, or date">
                <button class="btn btn-primary" type="submit">Search</button>
                <?php if ($search !== ''): ?><a class="btn btn-outline-secondary" href="orderHistory.php">Clear</a><?php endif; ?>
            </form>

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
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($sales === []): ?>
                            <tr><td colspan="10" class="text-center py-4"><?= $search === '' ? 'No orders found.' : 'No orders match your search.' ?></td></tr>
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
                                            <td rowspan="<?= $lineCount ?>" class="text-nowrap">₱<?= orderHistoryEscape(number_format((float) $sale['amount_paid'], 2)) ?></td>
                                            <td rowspan="<?= $lineCount ?>" class="text-nowrap">₱<?= orderHistoryEscape(number_format((float) $sale['change_due'], 2)) ?></td>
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
                                    <div><dt>Amount paid</dt><dd>₱<?= orderHistoryEscape(number_format((float) $sale['amount_paid'], 2)) ?></dd></div>
                                    <div><dt>Change</dt><dd>₱<?= orderHistoryEscape(number_format((float) $sale['change_due'], 2)) ?></dd></div>
                                </dl>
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
        <?php endif; ?>
    </main>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
</body>
</html>
