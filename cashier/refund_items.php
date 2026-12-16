<?php
require_once __DIR__ . '/../_session.php';
startAppSession();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function refundItemsRespond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

if (!isLoggedIn()) {
    refundItemsRespond(['error' => 'Your session has expired. Sign in again to continue.'], 401);
}
if (isIdleTooLong()) {
    destroyAppSession($_SESSION['last_activity'] ?? null);
    refundItemsRespond(['error' => 'Your session has expired. Sign in again to continue.'], 401);
}
$role = $_SESSION['role'];
if (!in_array($role, ['manager', 'cashier'], true)) {
    refundItemsRespond(['error' => 'You are not authorized to load sale details.'], 403);
}
$_SESSION['last_activity'] = time();

require_once __DIR__ . '/../_conn.php';
require_once __DIR__ . '/../_pos.php';

$saleId = filter_var($_GET['sale_id'] ?? null, FILTER_VALIDATE_INT);
if ($saleId === false || $saleId < 1) {
    refundItemsRespond(['error' => 'Enter a valid receipt number.'], 400);
}

try {
    ensurePosRefundSchema($conn);

    $saleQuery = $conn->prepare(
        'SELECT `id`, `total`, `created_at`, `refunded_at`
        FROM `pos_sales`
        WHERE `id` = ?'
    );
    $saleQuery->bind_param('i', $saleId);
    $saleQuery->execute();
    $sale = $saleQuery->get_result()->fetch_assoc();
    $saleQuery->close();

    if ($sale === null) {
        refundItemsRespond(['error' => 'No sale was found for that receipt number.'], 404);
    }

    $itemsQuery = $conn->prepare(
        'SELECT
            items.`id`,
            items.`item_name`,
            items.`quantity`,
            items.`unit_price`,
            COALESCE(refunded.`refunded_quantity`, 0) AS `refunded_quantity`
        FROM `pos_sale_items` AS items
        LEFT JOIN (
            SELECT `sale_item_id`, SUM(`quantity`) AS `refunded_quantity`
            FROM `pos_refund_items`
            GROUP BY `sale_item_id`
        ) AS refunded ON refunded.`sale_item_id` = items.`id`
        WHERE items.`sale_id` = ?
        ORDER BY items.`id`'
    );
    $itemsQuery->bind_param('i', $saleId);
    $itemsQuery->execute();
    $items = [];
    foreach ($itemsQuery->get_result()->fetch_all(MYSQLI_ASSOC) as $item) {
        $quantity = (int) $item['quantity'];
        $refundedQuantity = (int) $item['refunded_quantity'];
        $items[] = [
            'id' => (int) $item['id'],
            'name' => $item['item_name'],
            'quantity' => $quantity,
            'refunded_quantity' => $refundedQuantity,
            'remaining_quantity' => $sale['refunded_at'] === null
                ? max(0, $quantity - $refundedQuantity)
                : 0,
            'unit_price' => (string) $item['unit_price'],
        ];
    }
    $itemsQuery->close();

    refundItemsRespond([
        'sale' => [
            'id' => (int) $sale['id'],
            'total' => (string) $sale['total'],
            'created_at' => $sale['created_at'],
            'refunded' => $sale['refunded_at'] !== null,
        ],
        'items' => $items,
    ]);
} catch (RuntimeException $exception) {
    error_log('Unable to load cashier refund items: ' . $exception->getMessage());
    refundItemsRespond(['error' => 'Sale details are temporarily unavailable.'], 500);
}
