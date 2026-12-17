<?php
require_once __DIR__ . '/../_session.php';
requireRole('manager');

require_once __DIR__ . '/../_conn.php';
require_once __DIR__ . '/../_pos.php';

if (empty($_SESSION['manager_csrf_token'])) {
    $_SESSION['manager_csrf_token'] = bin2hex(random_bytes(32));
}

$periodOptions = [
    'all' => 'All time',
    '7' => 'Last 7 days',
    '30' => 'Last 30 days',
    '90' => 'Last 90 days',
];
$requestedPeriod = $_GET['period'] ?? 'all';
$period = is_string($requestedPeriod) && isset($periodOptions[$requestedPeriod]) ? $requestedPeriod : 'all';
$isAllTime = $period === 'all';
$periodDays = $isAllTime ? 30 : (int) $period;
$periodDaysMinusOne = $periodDays - 1;
$previousPeriodStart = ($periodDays * 2) - 1;

$error = '';
$summary = null;
$dailySales = [];
$topItems = [];
$cashierSales = [];
$forecastByWeekday = [];
$latestForecastSaleDate = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($_SESSION['manager_csrf_token'], $submittedToken)) {
        $error = 'Your session has expired. Refresh the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'logout') {
        destroyAppSession();
        header('Location: ../login.php');
        exit;
    } else {
        $error = 'Invalid action.';
    }
}

if ($error === '') {
    $currentDateFilter = $isAllTime
        ? '1 = 1'
        : "sales.`created_at` >= DATE_SUB(CURRENT_DATE, INTERVAL {$periodDaysMinusOne} DAY)
            AND sales.`created_at` < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)";
    $currentItemDateFilter = $isAllTime
        ? '1 = 1'
        : "item_sales.`created_at` >= DATE_SUB(CURRENT_DATE, INTERVAL {$periodDaysMinusOne} DAY)
            AND item_sales.`created_at` < DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY)";
    $salesDateExpression = $isAllTime
        ? "DATE_FORMAT(sales.`created_at`, '%Y-%m')"
        : 'DATE(sales.`created_at`)';

    try {
        ensurePosRefundSchema($conn);
        $conn->query("SET time_zone = '+08:00'");

        $summaryResult = $conn->query(
            "SELECT
                COALESCE(SUM(
                    CASE
                        WHEN sales.`refunded_at` IS NOT NULL
                            OR sales.`total` <= COALESCE(refunds.`refunded_total`, 0) THEN 0
                        ELSE 1
                    END
                ), 0) AS `sale_count`,
                COALESCE(SUM(
                    CASE
                        WHEN sales.`refunded_at` IS NOT NULL THEN 0
                        ELSE sales.`total` - COALESCE(refunds.`refunded_total`, 0)
                    END
                ), 0) AS `revenue`,
                COALESCE((
                    SELECT SUM(items.`quantity` - COALESCE(item_refunds.`refunded_quantity`, 0))
                    FROM `pos_sale_items` AS items
                    INNER JOIN `pos_sales` AS item_sales ON item_sales.`id` = items.`sale_id`
                    LEFT JOIN (
                        SELECT `sale_item_id`, SUM(`quantity`) AS `refunded_quantity`
                        FROM `pos_refund_items`
                        GROUP BY `sale_item_id`
                    ) AS item_refunds ON item_refunds.`sale_item_id` = items.`id`
                    WHERE {$currentItemDateFilter}
                        AND item_sales.`refunded_at` IS NULL
                ), 0) AS `units_sold`,
                COALESCE((
                    SELECT SUM(
                        CASE
                            WHEN previous_sales.`refunded_at` IS NOT NULL THEN 0
                            ELSE previous_sales.`total` - COALESCE(previous_refunds.`refunded_total`, 0)
                        END
                    )
                    FROM `pos_sales` AS previous_sales
                    LEFT JOIN (
                        SELECT `sale_id`, SUM(`refund_total`) AS `refunded_total`
                        FROM `pos_refunds`
                        GROUP BY `sale_id`
                    ) AS previous_refunds ON previous_refunds.`sale_id` = previous_sales.`id`
                    WHERE previous_sales.`created_at` >= DATE_SUB(CURRENT_DATE, INTERVAL {$previousPeriodStart} DAY)
                        AND previous_sales.`created_at` < DATE_SUB(CURRENT_DATE, INTERVAL {$periodDaysMinusOne} DAY)
                ), 0) AS `previous_revenue`
            FROM `pos_sales` AS sales
            LEFT JOIN (
                SELECT `sale_id`, SUM(`refund_total`) AS `refunded_total`
                FROM `pos_refunds`
                GROUP BY `sale_id`
            ) AS refunds ON refunds.`sale_id` = sales.`id`
            WHERE {$currentDateFilter}"
        );
        $summary = $summaryResult->fetch_assoc();

        $dailySalesResult = $conn->query(
            "SELECT
                {$salesDateExpression} AS `sales_date`,
                COALESCE(SUM(
                    CASE
                        WHEN sales.`refunded_at` IS NOT NULL
                            OR sales.`total` <= COALESCE(refunds.`refunded_total`, 0) THEN 0
                        ELSE 1
                    END
                ), 0) AS `sale_count`,
                COALESCE(SUM(
                    CASE
                        WHEN sales.`refunded_at` IS NOT NULL THEN 0
                        ELSE sales.`total` - COALESCE(refunds.`refunded_total`, 0)
                    END
                ), 0) AS `revenue`
            FROM `pos_sales` AS sales
            LEFT JOIN (
                SELECT `sale_id`, SUM(`refund_total`) AS `refunded_total`
                FROM `pos_refunds`
                GROUP BY `sale_id`
            ) AS refunds ON refunds.`sale_id` = sales.`id`
            WHERE {$currentDateFilter}
            GROUP BY {$salesDateExpression}
            ORDER BY `sales_date`"
        );
        foreach ($dailySalesResult->fetch_all(MYSQLI_ASSOC) as $day) {
            $dailySales[$day['sales_date']] = $day;
        }

        $topItemsResult = $conn->query(
            "SELECT
                items.`item_name`,
                SUM(items.`quantity` - COALESCE(item_refunds.`refunded_quantity`, 0)) AS `quantity_sold`,
                SUM(items.`line_total` - COALESCE(item_refunds.`refunded_total`, 0)) AS `income`
            FROM `pos_sale_items` AS items
            INNER JOIN `pos_sales` AS sales ON sales.`id` = items.`sale_id`
            INNER JOIN `menu_items` AS menu ON menu.`id` = items.`menu_item_id`
            LEFT JOIN (
                SELECT
                    `sale_item_id`,
                    SUM(`quantity`) AS `refunded_quantity`,
                    SUM(`line_total`) AS `refunded_total`
                FROM `pos_refund_items`
                GROUP BY `sale_item_id`
            ) AS item_refunds ON item_refunds.`sale_item_id` = items.`id`
            WHERE {$currentDateFilter}
                AND sales.`refunded_at` IS NULL
                AND menu.`category` = 'Main'
                AND menu.`sub_category` = 'Main'
                AND LOWER(TRIM(items.`item_name`)) NOT LIKE '%rice%'
            GROUP BY items.`menu_item_id`, items.`item_name`
            HAVING `quantity_sold` > 0
            ORDER BY `income` DESC, `quantity_sold` DESC, items.`item_name` ASC
            LIMIT 10"
        );
        $topItems = $topItemsResult->fetch_all(MYSQLI_ASSOC);

        $cashierSalesResult = $conn->query(
            "SELECT
                sales.`cashier_username`,
                COALESCE(SUM(
                    CASE
                        WHEN sales.`refunded_at` IS NOT NULL
                            OR sales.`total` <= COALESCE(refunds.`refunded_total`, 0) THEN 0
                        ELSE 1
                    END
                ), 0) AS `sale_count`,
                SUM(
                    CASE
                        WHEN sales.`refunded_at` IS NOT NULL THEN 0
                        ELSE sales.`total` - COALESCE(refunds.`refunded_total`, 0)
                    END
                ) AS `revenue`
            FROM `pos_sales` AS sales
            LEFT JOIN (
                SELECT `sale_id`, SUM(`refund_total`) AS `refunded_total`
                FROM `pos_refunds`
                GROUP BY `sale_id`
            ) AS refunds ON refunds.`sale_id` = sales.`id`
            WHERE {$currentDateFilter}
            GROUP BY sales.`cashier_username`
            ORDER BY `revenue` DESC, `sale_count` DESC, sales.`cashier_username` ASC
            LIMIT 10"
        );
        $cashierSales = $cashierSalesResult->fetch_all(MYSQLI_ASSOC);

        $forecastHistoryResult = $conn->query(
            'SELECT
                DAYOFWEEK(sales.`created_at`) AS `weekday_number`,
                COALESCE(SUM(
                    CASE
                        WHEN sales.`refunded_at` IS NOT NULL THEN 0
                        ELSE sales.`total` - COALESCE(refunds.`refunded_total`, 0)
                    END
                ), 0) AS `revenue`,
                COALESCE(SUM(
                    CASE
                        WHEN sales.`refunded_at` IS NOT NULL
                            OR sales.`total` <= COALESCE(refunds.`refunded_total`, 0) THEN 0
                        ELSE 1
                    END
                ), 0) AS `sale_count`,
                MAX(CASE
                    WHEN sales.`refunded_at` IS NULL
                        AND sales.`total` > COALESCE(refunds.`refunded_total`, 0)
                    THEN DATE(sales.`created_at`)
                END) AS `latest_sale_date`
            FROM `pos_sales` AS sales
            LEFT JOIN (
                SELECT `sale_id`, SUM(`refund_total`) AS `refunded_total`
                FROM `pos_refunds`
                GROUP BY `sale_id`
            ) AS refunds ON refunds.`sale_id` = sales.`id`
            WHERE sales.`created_at` >= DATE_SUB(CURRENT_DATE, INTERVAL 56 DAY)
                AND sales.`created_at` < CURRENT_DATE
            GROUP BY DAYOFWEEK(sales.`created_at`)'
        );
        foreach ($forecastHistoryResult->fetch_all(MYSQLI_ASSOC) as $weekdaySales) {
            $weekdayNumber = (int) $weekdaySales['weekday_number'];
            $forecastByWeekday[$weekdayNumber] = [
                'revenue' => (float) $weekdaySales['revenue'] / 8,
                'sale_count' => (float) $weekdaySales['sale_count'] / 8,
            ];
            if ($latestForecastSaleDate === null || $weekdaySales['latest_sale_date'] > $latestForecastSaleDate) {
                $latestForecastSaleDate = $weekdaySales['latest_sale_date'];
            }
        }
    } catch (RuntimeException $exception) {
        error_log('Unable to load manager sales analytics: ' . $exception->getMessage());
        $error = 'Sales analytics are currently unavailable. Ensure the point-of-sale tables have been initialized, then try again.';
    }
}

$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
$trend = [];
$bestDay = null;
$maxRevenue = 0.0;
if ($isAllTime) {
    $months = array_keys($dailySales);
    sort($months);
    if ($months !== []) {
        $timezone = new DateTimeZone('Asia/Manila');
        $month = DateTimeImmutable::createFromFormat('!Y-m', $months[0], $timezone);
        $lastMonthKey = max($months[count($months) - 1], $today->format('Y-m'));
        $lastMonth = DateTimeImmutable::createFromFormat('!Y-m', $lastMonthKey, $timezone);
        while ($month !== false && $month <= $lastMonth) {
            $monthKey = $month->format('Y-m');
            $revenue = isset($dailySales[$monthKey]) ? (float) $dailySales[$monthKey]['revenue'] : 0.0;
            $trend[] = [
                'date' => $month,
                'revenue' => $revenue,
                'sale_count' => isset($dailySales[$monthKey]) ? (int) $dailySales[$monthKey]['sale_count'] : 0,
            ];

            if ($revenue > $maxRevenue) {
                $maxRevenue = $revenue;
                $bestDay = $month;
            }
            $month = $month->modify('+1 month');
        }
    }
} else {
    for ($daysAgo = $periodDaysMinusOne; $daysAgo >= 0; $daysAgo--) {
        $day = $today->modify("-{$daysAgo} days");
        $dateKey = $day->format('Y-m-d');
        $revenue = isset($dailySales[$dateKey]) ? (float) $dailySales[$dateKey]['revenue'] : 0.0;
        $trend[] = [
            'date' => $day,
            'revenue' => $revenue,
            'sale_count' => isset($dailySales[$dateKey]) ? (int) $dailySales[$dateKey]['sale_count'] : 0,
        ];

        if ($revenue > $maxRevenue) {
            $maxRevenue = $revenue;
            $bestDay = $day;
        }
    }
}

$chartScale = $maxRevenue > 0 ? $maxRevenue : 1.0;
$trendCount = count($trend);
$chartWidth = max($trendCount * 48, 480);
$chartPoints = [];
$chartFirstX = null;
$chartLastX = null;
foreach ($trend as $index => $day) {
    $x = ($index + 0.5) * ($chartWidth / max($trendCount, 1));
    $y = 12 + (1 - ($day['revenue'] / $chartScale)) * 156;
    $x = number_format($x, 2, '.', '');
    $y = number_format($y, 2, '.', '');
    $chartPoints[] = $x . ',' . $y;
    $chartFirstX = $chartFirstX ?? $x;
    $chartLastX = $x;
}
$chartLabelInterval = $isAllTime
    ? max(1, (int) ceil(count($trend) / 12))
    : ($periodDays <= 7 ? 1 : ($periodDays <= 30 ? 5 : 14));
$forecast = [];
$forecastRevenue = 0.0;
$forecastSaleCount = 0.0;
for ($dayOffset = 1; $dayOffset <= 7; $dayOffset++) {
    $forecastDate = $today->modify("+{$dayOffset} days");
    $weekdayNumber = (int) $forecastDate->format('w') + 1;
    $weekdayForecast = $forecastByWeekday[$weekdayNumber] ?? ['revenue' => 0.0, 'sale_count' => 0.0];
    $forecast[] = [
        'date' => $forecastDate,
        'revenue' => $weekdayForecast['revenue'],
        'sale_count' => $weekdayForecast['sale_count'],
    ];
    $forecastRevenue += $weekdayForecast['revenue'];
    $forecastSaleCount += $weekdayForecast['sale_count'];
}

$forecastHistoryStale = false;
if ($latestForecastSaleDate !== null) {
    $latestForecastDate = new DateTimeImmutable($latestForecastSaleDate, new DateTimeZone('Asia/Manila'));
    $forecastHistoryStale = (int) $latestForecastDate->diff($today)->days > 7;
}

$revenue = (float) ($summary['revenue'] ?? 0);
$saleCount = (int) ($summary['sale_count'] ?? 0);
$unitsSold = (int) ($summary['units_sold'] ?? 0);
$previousRevenue = (float) ($summary['previous_revenue'] ?? 0);
$averageSale = $saleCount > 0 ? $revenue / $saleCount : 0;

if ($isAllTime) {
    $comparisonText = 'All recorded sales';
} elseif ($previousRevenue > 0) {
    $revenueChange = (($revenue - $previousRevenue) / $previousRevenue) * 100;
    if ($revenueChange > 0) {
        $comparisonText = number_format($revenueChange, 1) . '% higher than the previous ' . $periodDays . ' days';
    } elseif ($revenueChange < 0) {
        $comparisonText = number_format(abs($revenueChange), 1) . '% lower than the previous ' . $periodDays . ' days';
    } else {
        $comparisonText = 'Same as the previous ' . $periodDays . ' days';
    }
} elseif ($revenue > 0) {
    $comparisonText = 'Sales recorded; none in the previous ' . $periodDays . ' days';
} else {
    $comparisonText = 'No revenue in either period';
}

function analyticsEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function analyticsMoney($value): string
{
    return number_format((float) $value, 2);
}

$csrfToken = $_SESSION['manager_csrf_token'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="idle-csrf-token" content="<?= analyticsEscape((string) $_SESSION['idle_csrf_token']) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="../styles.css">
    <script src="../_idle_timeout.js" defer></script>
    <title>Manager | Sales Analytics</title>
</head>
<body>
    <?php $navActive = 'analytics'; require __DIR__ . '/_nav.php'; ?>
    <main class="container analytics-page py-4 py-lg-5">
        <section class="analytics-hero mb-4 mb-lg-5" aria-labelledby="analytics-page-heading">
            <div class="analytics-hero-copy">
                <span class="analytics-eyebrow">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-5 5"/></svg>
                    Your business at a glance
                </span>
                <h1 id="analytics-page-heading">Sales Analytics</h1>
                <p class="text-secondary mb-0">Report data updates live without reloading the page.</p>
                <p>Make every day count. Explore your sales performance, discover your bestsellers, and plan what’s next.</p>
                <a href="index.php" class="analytics-back-link">
                    <span aria-hidden="true">&larr;</span> Back to sales summary
                </a>
            </div>
            <svg class="analytics-hero-art" viewBox="0 0 280 205" role="img" aria-label="Illustration of growing sales shown in a chart">
                <title>Growing sales illustration</title>
                <circle cx="142" cy="100" r="87" fill="#F9E6C9"/>
                <circle cx="142" cy="100" r="68" fill="#FFF9F0"/>
                <rect x="69" y="52" width="143" height="100" rx="13" fill="#fff" stroke="#EAD7BD" stroke-width="2"/>
                <path d="M87 129h107" stroke="#EAD7BD" stroke-width="2" stroke-linecap="round"/>
                <path d="M92 121V99h17v22M121 121V84h17v37M150 121V69h17v52M179 121V91h8v30" fill="#E9A23B"/>
                <path d="m89 91 29-13 25 4 38-25" fill="none" stroke="#9E2A1F" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="m172 56 10 1-3 10" fill="none" stroke="#9E2A1F" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
                <circle cx="90" cy="48" r="13" fill="#7B1E12"/>
                <path d="m84 48 4 4 8-9" fill="none" stroke="#fff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                <circle cx="207" cy="142" r="15" fill="#E9A23B"/>
                <path d="M207 134v16m-5-11h7a3 3 0 0 1 0 6h-5a3 3 0 0 0 0 6h8" fill="none" stroke="#5E160D" stroke-width="2" stroke-linecap="round"/>
                <path d="M52 119c-7 0-11-4-11-10 0-5 4-9 9-10 2-9 10-15 19-14" fill="none" stroke="#E9A23B" stroke-width="3" stroke-linecap="round" opacity=".8"/>
                <path d="M218 44h10m-5-5v10" stroke="#9E2A1F" stroke-width="3" stroke-linecap="round" opacity=".7"/>
            </svg>
        </section>

        <section class="analytics-toolbar mb-4" aria-label="Analytics reporting period">
            <form method="GET" class="row g-3 align-items-end">
                    <div class="col-12 col-sm-6 col-md-4">
                        <label for="analytics-period" class="form-label">Reporting period</label>
                        <select id="analytics-period" name="period" class="form-select">
                            <?php foreach ($periodOptions as $days => $label): ?>
                                <option value="<?= analyticsEscape($days) ?>"<?= $period === $days ? ' selected' : '' ?>><?= analyticsEscape($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-primary">Update report</button>
                    </div>
                    <p class="col-12 mb-0 text-secondary small">
                        <?php if ($isAllTime): ?>
                            All recorded sales
                        <?php else: ?>
                            <?= analyticsEscape($today->modify("-{$periodDaysMinusOne} days")->format('M j, Y')) ?>
                            through <?= analyticsEscape($today->format('M j, Y')) ?>
                        <?php endif; ?>
                    </p>
            </form>
        </section>

        <div id="manager-live-data">
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= analyticsEscape($error) ?></div>
        <?php else: ?>
            <div class="row analytics-row g-3 mb-4">
                <div class="col-12 col-sm-6 col-xl-3">
                    <section class="analytics-stat analytics-stat-revenue">
                        <div class="card-body">
                            <div class="analytics-stat-top">
                                <h2>Total Revenue</h2>
                                <span class="analytics-stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 2v20m5-15H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
                            </div>
                            <p class="h3">₱<?= analyticsMoney($revenue) ?></p>
                            <p class="small text-secondary mb-0"><?= analyticsEscape($comparisonText) ?></p>
                        </div>
                    </section>
                </div>
                <div class="col-12 col-sm-6 col-xl-3">
                    <section class="analytics-stat analytics-stat-sales">
                        <div class="card-body">
                            <div class="analytics-stat-top">
                                <h2>Completed Sales</h2>
                                <span class="analytics-stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 3v18h18"/><path d="m7 14 4-4 3 3 6-7"/><path d="M16 6h4v4"/></svg></span>
                            </div>
                            <p class="h3 mb-0"><?= number_format($saleCount) ?></p>
                        </div>
                    </section>
                </div>
                <div class="col-12 col-sm-6 col-xl-3">
                    <section class="analytics-stat analytics-stat-average">
                        <div class="card-body">
                            <div class="analytics-stat-top">
                                <h2>Average Sale</h2>
                                <span class="analytics-stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 19V5m0 14h16"/><path d="m7 15 4-4 3 3 6-7"/><circle cx="20" cy="7" r="1"/></svg></span>
                            </div>
                            <p class="h3 mb-0">₱<?= analyticsMoney($averageSale) ?></p>
                        </div>
                    </section>
                </div>
                <div class="col-12 col-sm-6 col-xl-3">
                    <section class="analytics-stat analytics-stat-items">
                        <div class="card-body">
                            <div class="analytics-stat-top">
                                <h2>Items Sold</h2>
                                <span class="analytics-stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12v9"/><path d="m8 5.2 8 4.6"/></svg></span>
                            </div>
                            <p class="h3 mb-0"><?= number_format($unitsSold) ?></p>
                        </div>
                    </section>
                </div>
            </div>

            <section class="card analytics-panel mb-4" aria-labelledby="sales-forecast-heading">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2 mb-3">
                        <div>
                            <h2 id="sales-forecast-heading" class="h4 mb-1 analytics-section-title">
                                <span class="analytics-title-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 3v18h18"/><path d="m7 14 4-4 3 3 6-7"/><path d="M16 6h4v4"/></svg></span>
                                7-Day Sales Forecast
                            </h2>
                            <p class="text-secondary mb-0">Estimates use the average for each weekday over the previous 8 complete weeks.</p>
                        </div>
                        <?php if ($latestForecastSaleDate !== null): ?>
                            <span class="small text-secondary">Latest sale in baseline: <?= analyticsEscape((new DateTimeImmutable($latestForecastSaleDate))->format('M j, Y')) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($forecastByWeekday === []): ?>
                        <div class="alert alert-info mb-0" role="status">There is not enough recent sales history to calculate a forecast.</div>
                    <?php else: ?>
                        <?php if ($forecastHistoryStale): ?>
                            <div class="alert alert-info" role="status">The latest sale in the forecast baseline is more than 7 days old. Treat these estimates cautiously; they may not reflect current trading.</div>
                        <?php endif; ?>
                        <div class="row g-3 mb-3">
                            <div class="col-12 col-md-6">
                                <div class="analytics-forecast-summary h-100">
                                    <h3 class="h6 text-secondary">Expected Revenue</h3>
                                    <p class="h3 mb-0">₱<?= analyticsMoney($forecastRevenue) ?></p>
                                    <span class="small text-secondary">Next 7 days</span>
                                </div>
                            </div>
                            <div class="col-12 col-md-6">
                                <div class="analytics-forecast-summary h-100">
                                    <h3 class="h6 text-secondary">Expected Transactions</h3>
                                    <p class="h3 mb-0"><?= number_format($forecastSaleCount, 1) ?></p>
                                    <span class="small text-secondary">Next 7 days</span>
                                </div>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-striped align-middle">
                                <thead class="table-dark">
                                    <tr>
                                        <th scope="col">Forecast Date</th>
                                        <th scope="col" class="text-end">Expected Transactions</th>
                                        <th scope="col" class="text-end">Expected Revenue</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($forecast as $forecastDay): ?>
                                        <tr>
                                            <th scope="row"><?= analyticsEscape($forecastDay['date']->format('D, M j')) ?></th>
                                            <td class="text-end"><?= number_format($forecastDay['sale_count'], 1) ?></td>
                                            <td class="text-end">₱<?= analyticsMoney($forecastDay['revenue']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="small text-secondary mt-2 mb-0">This is a historical weekday-average baseline, not a guarantee. It includes zero-sale days in the 8-week average.</p>
                    <?php endif; ?>
                </div>
            </section>

            <section class="card analytics-panel mb-4" aria-labelledby="daily-trend-heading">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2 mb-3">
                        <div>
                            <h2 id="daily-trend-heading" class="h4 mb-1 analytics-section-title">
                                <span class="analytics-title-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 19V5m0 14h16"/><path d="M7 15v-4m4 4V8m4 7v-6m4 6V5"/></svg></span>
                                <?= $isAllTime ? 'Monthly Revenue Trend' : 'Daily Revenue Trend' ?>
                            </h2>
                            <p class="text-secondary mb-0"><?= $isAllTime ? 'Sales revenue by month across all recorded orders.' : 'Sales revenue by day, including days with no sales.' ?></p>
                        </div>
                        <span class="small text-secondary">Peak: ₱<?= analyticsMoney($maxRevenue) ?></span>
                    </div>
                    <div class="analytics-chart-scroll" tabindex="0" role="region" aria-label="<?= $isAllTime ? 'Monthly' : 'Daily' ?> revenue chart. Scroll horizontally to view every period.">
                        <div class="analytics-chart" style="min-width: <?= $chartWidth ?>px" role="img" aria-label="<?= $isAllTime ? 'Monthly' : 'Daily' ?> sales revenue over the selected reporting period">
                            <svg class="analytics-chart-line" viewBox="0 0 <?= $chartWidth ?> 180" preserveAspectRatio="none" aria-hidden="true">
                                <defs>
                                    <linearGradient id="analytics-chart-area" x1="0" y1="0" x2="0" y2="1">
                                        <stop offset="0%" stop-color="#9E2A1F" stop-opacity=".12" />
                                        <stop offset="100%" stop-color="#9E2A1F" stop-opacity=".015" />
                                    </linearGradient>
                                </defs>
                                <?php if ($chartPoints): ?>
                                    <polygon class="analytics-chart-area" points="<?= implode(' ', $chartPoints) ?> <?= $chartLastX ?>,168 <?= $chartFirstX ?>,168" />
                                <?php endif; ?>
                                <?php foreach ([12, 51, 90, 129, 168] as $gridY): ?>
                                    <line class="analytics-chart-gridline" x1="0" y1="<?= $gridY ?>" x2="<?= $chartWidth ?>" y2="<?= $gridY ?>" />
                                <?php endforeach; ?>
                                <?php if ($chartPoints): ?>
                                    <polyline class="analytics-chart-series" points="<?= implode(' ', $chartPoints) ?>" />
                                    <?php foreach ($trend as $index => $day): ?>
                                        <?php
                                        $pointX = ($index + 0.5) * ($chartWidth / max($trendCount, 1));
                                        $pointY = 12 + (1 - ($day['revenue'] / $chartScale)) * 156;
                                        ?>
                                        <circle class="analytics-chart-point" cx="<?= number_format($pointX, 2, '.', '') ?>" cy="<?= number_format($pointY, 2, '.', '') ?>" r="3.5">
                                            <title><?= analyticsEscape($day['date']->format($isAllTime ? 'M Y' : 'M j, Y')) ?>: ₱<?= analyticsMoney($day['revenue']) ?> revenue, <?= number_format($day['sale_count']) ?> sales</title>
                                        </circle>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </svg>
                            <div class="analytics-chart-labels" style="grid-template-columns: repeat(<?= max($trendCount, 1) ?>, minmax(0, 1fr))">
                            <?php foreach ($trend as $index => $day): ?>
                                <?php $showDateLabel = $index % $chartLabelInterval === 0 || $index === $trendCount - 1; ?>
                                <span class="analytics-chart-label"><?= $showDateLabel ? analyticsEscape($day['date']->format($isAllTime ? 'M y' : 'M j')) : '&nbsp;' ?></span>
                            <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <details class="analytics-data-disclosure mt-3">
                        <summary>View <?= $isAllTime ? 'monthly' : 'daily' ?> sales data (newest first)</summary>
                        <div class="table-responsive analytics-daily-table-wrap mt-2" tabindex="0" role="region" aria-label="<?= $isAllTime ? 'Monthly' : 'Daily' ?> sales data table; scroll horizontally to view every column.">
                            <table class="table table-sm table-striped align-middle mb-0">
                                <caption class="visually-hidden"><?= $isAllTime ? 'Monthly sales count and revenue for all recorded sales.' : 'Daily sales count and revenue for the selected ' . $periodDays . '-day reporting period.' ?></caption>
                                <thead class="table-dark">
                                    <tr>
                                        <th scope="col"><?= $isAllTime ? 'Month' : 'Date' ?></th>
                                        <th scope="col" class="text-end">Sales</th>
                                        <th scope="col" class="text-end">Revenue (PHP)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach (array_reverse($trend) as $day): ?>
                                        <tr>
                                            <th scope="row"><?= analyticsEscape($day['date']->format($isAllTime ? 'M Y' : 'M j, Y')) ?></th>
                                            <td class="text-end"><?= number_format($day['sale_count']) ?></td>
                                            <td class="text-end text-nowrap">₱<?= analyticsMoney($day['revenue']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                    <?php if ($bestDay !== null): ?>
                        <p class="small text-secondary mt-2 mb-0">Highest revenue <?= $isAllTime ? 'month' : 'day' ?>: <?= analyticsEscape($bestDay->format($isAllTime ? 'M Y' : 'M j, Y')) ?> (₱<?= analyticsMoney($maxRevenue) ?>).</p>
                    <?php else: ?>
                        <p class="small text-secondary mt-2 mb-0">No sales recorded in this period.</p>
                    <?php endif; ?>
                </div>
            </section>

            <div class="row g-4">
                <div class="col-12 col-xl-7">
                    <section class="card analytics-panel h-100" aria-labelledby="top-items-heading">
                        <div class="card-body">
                            <h2 id="top-items-heading" class="h4 mb-3 analytics-section-title">
                                <span class="analytics-title-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12v9"/></svg></span>
                                Top Main Dishes by Revenue
                            </h2>
                            <div class="analytics-data-table">
                                <div class="table-responsive">
                                    <table class="table table-striped align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th scope="col">Item</th>
                                                <th scope="col" class="text-end">Units Sold</th>
                                                <th scope="col" class="text-end">Revenue</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if ($topItems === []): ?>
                                                <tr><td colspan="3" class="text-center">No item sales in this period.</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($topItems as $item): ?>
                                                    <tr>
                                                        <td><?= analyticsEscape($item['item_name']) ?></td>
                                                        <td class="text-end"><?= number_format((int) $item['quantity_sold']) ?></td>
                                                        <td class="text-end">₱<?= analyticsMoney($item['income']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
                <div class="col-12 col-xl-5">
                    <section class="card analytics-panel h-100" aria-labelledby="cashier-performance-heading">
                        <div class="card-body">
                            <h2 id="cashier-performance-heading" class="h4 mb-3 analytics-section-title">
                                <span class="analytics-title-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-9a3 3 0 1 0-2-5.2M17 14a5 5 0 0 1 4 4.9v1h-3"/></svg></span>
                                Sales by Cashier
                            </h2>
                            <div class="analytics-data-table">
                                <div class="table-responsive">
                                    <table class="table table-striped align-middle">
                                        <thead class="table-dark">
                                            <tr>
                                                <th scope="col">Cashier</th>
                                                <th scope="col" class="text-end">Sales</th>
                                                <th scope="col" class="text-end">Revenue</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if ($cashierSales === []): ?>
                                                <tr><td colspan="3" class="text-center">No cashier sales in this period.</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($cashierSales as $cashier): ?>
                                                    <tr>
                                                        <td><?= analyticsEscape($cashier['cashier_username']) ?></td>
                                                        <td class="text-end"><?= number_format((int) $cashier['sale_count']) ?></td>
                                                        <td class="text-end">₱<?= analyticsMoney($cashier['revenue']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        <?php endif; ?>
        </div>
    </main>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="live_refresh.js"></script>
</body>
</html>
