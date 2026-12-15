<?php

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

function ensurePosTables(mysqli $conn): void
{
    $conn->query(
        'CREATE TABLE IF NOT EXISTS `pos_sales` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `cashier_username` VARCHAR(50) NOT NULL,
            `total` DECIMAL(10,2) NOT NULL,
            `amount_paid` DECIMAL(10,2) NOT NULL,
            `change_due` DECIMAL(10,2) NOT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `refunded_at` TIMESTAMP NULL DEFAULT NULL,
            `refunded_by` VARCHAR(50) NULL DEFAULT NULL,
            `refund_reason` VARCHAR(255) NULL DEFAULT NULL,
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
}

function ensurePosRefundSchema(mysqli $conn): void
{
    $salesTable = $conn->query("SHOW TABLES LIKE 'pos_sales'");
    if ($salesTable === false) {
        throw new RuntimeException('Unable to inspect POS tables.');
    }
    if ($salesTable->num_rows === 0) {
        return;
    }

    $refundColumns = [
        'refunded_at' => 'TIMESTAMP NULL DEFAULT NULL',
        'refunded_by' => 'VARCHAR(50) NULL DEFAULT NULL',
        'refund_reason' => 'VARCHAR(255) NULL DEFAULT NULL',
    ];
    foreach ($refundColumns as $columnName => $columnDefinition) {
        $columnResult = $conn->query("SHOW COLUMNS FROM `pos_sales` LIKE '{$columnName}'");
        if ($columnResult === false) {
            throw new RuntimeException('Unable to inspect refund columns.');
        }
        if ($columnResult->num_rows === 0 && !$conn->query("ALTER TABLE `pos_sales` ADD COLUMN `{$columnName}` {$columnDefinition}")) {
            throw new RuntimeException('Unable to add a refund column.');
        }
    }

    $saleItemsTable = $conn->query("SHOW TABLES LIKE 'pos_sale_items'");
    if ($saleItemsTable === false) {
        throw new RuntimeException('Unable to inspect POS item tables.');
    }
    if ($saleItemsTable->num_rows === 0) {
        return;
    }

    if (!$conn->query(
        'CREATE TABLE IF NOT EXISTS `pos_refunds` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `sale_id` BIGINT UNSIGNED NOT NULL,
            `cashier_username` VARCHAR(50) NOT NULL,
            `refund_total` DECIMAL(10,2) NOT NULL,
            `refund_reason` VARCHAR(255) NOT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_pos_refunds_sale_id` (`sale_id`),
            CONSTRAINT `fk_pos_refunds_sale`
                FOREIGN KEY (`sale_id`) REFERENCES `pos_sales` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    )) {
        throw new RuntimeException('Unable to create refund records table.');
    }
    if (!$conn->query(
        'CREATE TABLE IF NOT EXISTS `pos_refund_items` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `refund_id` BIGINT UNSIGNED NOT NULL,
            `sale_item_id` BIGINT UNSIGNED NOT NULL,
            `quantity` INT UNSIGNED NOT NULL,
            `unit_price` DECIMAL(10,2) NOT NULL,
            `line_total` DECIMAL(10,2) NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_pos_refund_items_refund_sale_item` (`refund_id`, `sale_item_id`),
            KEY `idx_pos_refund_items_sale_item_id` (`sale_item_id`),
            CONSTRAINT `fk_pos_refund_items_refund`
                FOREIGN KEY (`refund_id`) REFERENCES `pos_refunds` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_pos_refund_items_sale_item`
                FOREIGN KEY (`sale_item_id`) REFERENCES `pos_sale_items` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    )) {
        throw new RuntimeException('Unable to create refund item records table.');
    }
}
