<?php
$pageTitle = 'Dashboard';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();

$tz = new DateTimeZone('Asia/Manila');
$now = new DateTimeImmutable('now', $tz);
$currentYear = (int)$now->format('Y');
$todayYmd = $now->format('Y-m-d');
$todayDt = new DateTimeImmutable($todayYmd, $tz);

// Discover available historical order years
$yearRangeRow = $conn->query("SELECT MIN(YEAR(created_at)) AS min_year FROM orders")->fetch_assoc();
$earliestYear = (!empty($yearRangeRow['min_year']) && (int)$yearRangeRow['min_year'] > 0)
    ? min((int)$yearRangeRow['min_year'], $currentYear)
    : $currentYear;
$availableYears = range($currentYear, $earliestYear);

$allowedPeriods = ['day', 'week', 'month', 'year', 'custom', 'all'];
$period = $_GET['period'] ?? 'all';
if (!in_array($period, $allowedPeriods, true)) {
    $period = 'all';
}

$dateError = '';
$startDateStr = null;
$endDateStr = null;
$periodLabel = 'All Time';
$selectedYear = null;
$customStartInput = '';
$customEndInput = '';

if ($period === 'day') {
    $start = $now->setTime(0, 0, 0);
    $end = $start->modify('+1 day');
    $startDateStr = $start->format('Y-m-d H:i:s');
    $endDateStr = $end->format('Y-m-d H:i:s');
    $periodLabel = 'Today (' . $start->format('M d, Y') . ')';
} elseif ($period === 'week') {
    $dayOfWeek = (int)$now->format('N'); // 1 (Mon) to 7 (Sun)
    $start = $now->modify('-' . ($dayOfWeek - 1) . ' days')->setTime(0, 0, 0);
    $end = $start->modify('+7 days');
    $startDateStr = $start->format('Y-m-d H:i:s');
    $endDateStr = $end->format('Y-m-d H:i:s');
    $periodLabel = 'This Week (' . $start->format('M d') . ' – ' . $end->modify('-1 day')->format('M d, Y') . ')';
} elseif ($period === 'month') {
    $start = $now->modify('first day of this month')->setTime(0, 0, 0);
    $end = $start->modify('+1 month');
    $startDateStr = $start->format('Y-m-d H:i:s');
    $endDateStr = $end->format('Y-m-d H:i:s');
    $periodLabel = 'This Month (' . $start->format('F Y') . ')';
} elseif ($period === 'year') {
    if (isset($_GET['year']) && $_GET['year'] !== '') {
        $yearParam = filter_var($_GET['year'], FILTER_VALIDATE_INT);
        if ($yearParam === false || $yearParam < $earliestYear || $yearParam > $currentYear) {
            $dateError = "Invalid year selected. Showing All Time instead.";
            $period = 'all';
        } else {
            $selectedYear = (int)$yearParam;
        }
    } else {
        $selectedYear = $currentYear;
    }

    if ($period === 'year' && $selectedYear !== null) {
        $start = $now->setDate($selectedYear, 1, 1)->setTime(0, 0, 0);
        $end = $start->modify('+1 year');
        $startDateStr = $start->format('Y-m-d H:i:s');
        $endDateStr = $end->format('Y-m-d H:i:s');
        $periodLabel = 'Year ' . $selectedYear;
    }
} elseif ($period === 'custom') {
    $rawStart = trim((string)($_GET['start_date'] ?? ''));
    $rawEnd = trim((string)($_GET['end_date'] ?? ''));

    if ($rawStart === '' || $rawEnd === '') {
        $dateError = 'Both From and To dates are required for a custom range. Showing All Time instead.';
        $period = 'all';
    } else {
        $startDt = DateTimeImmutable::createFromFormat('!Y-m-d', $rawStart, $tz);
        $endDt = DateTimeImmutable::createFromFormat('!Y-m-d', $rawEnd, $tz);

        if (
            !$startDt || $startDt->format('Y-m-d') !== $rawStart ||
            !$endDt || $endDt->format('Y-m-d') !== $rawEnd
        ) {
            $dateError = 'Please enter valid dates in YYYY-MM-DD format. Showing All Time instead.';
            $period = 'all';
        } elseif ($startDt > $endDt) {
            $dateError = 'The From date cannot be later than the To date. Showing All Time instead.';
            $period = 'all';
        } elseif ($endDt > $todayDt) {
            $dateError = 'The To date cannot be in the future. Showing All Time instead.';
            $period = 'all';
        } else {
            $customStartInput = $rawStart;
            $customEndInput = $rawEnd;
            $start = $startDt->setTime(0, 0, 0);
            $end = $endDt->modify('+1 day')->setTime(0, 0, 0);
            $startDateStr = $start->format('Y-m-d H:i:s');
            $endDateStr = $end->format('Y-m-d H:i:s');
            $periodLabel = $startDt->format('M d, Y') . ' to ' . $endDt->format('M d, Y');
        }
    }
}

$ordersKpiLabel = match ($period) {
    'custom' => 'Custom Range',
    'year' => $selectedYear !== null ? 'Year ' . $selectedYear : 'Year',
    'all' => 'All Time',
    default => ucfirst($period),
};

// KPI summary for selected period
if ($startDateStr !== null && $endDateStr !== null) {
    $kpiStmt = $conn->prepare("
        SELECT
            COUNT(*) AS total_orders,
            COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_orders,
            COALESCE(SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END), 0) AS delivered_orders,
            COALESCE(SUM(CASE WHEN status = 'delivered' THEN total_amount ELSE 0 END), 0) AS total_revenue
        FROM orders
        WHERE created_at >= ? AND created_at < ?
    ");
    $kpiStmt->bind_param("ss", $startDateStr, $endDateStr);
} else {
    $kpiStmt = $conn->prepare("
        SELECT
            COUNT(*) AS total_orders,
            COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_orders,
            COALESCE(SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END), 0) AS delivered_orders,
            COALESCE(SUM(CASE WHEN status = 'delivered' THEN total_amount ELSE 0 END), 0) AS total_revenue
        FROM orders
    ");
}

$kpiStmt->execute();
$kpi = $kpiStmt->get_result()->fetch_assoc();
$kpiStmt->close();

$totalOrders = (int)($kpi['total_orders'] ?? 0);
$pendingOrders = (int)($kpi['pending_orders'] ?? 0);
$deliveredOrders = (int)($kpi['delivered_orders'] ?? 0);
$totalRevenue = (float)($kpi['total_revenue'] ?? 0);

$totalUsers = (int)$conn->query("SELECT COUNT(*) n FROM users WHERE role='customer'")->fetch_assoc()['n'];

// Recent orders in selected period
if ($startDateStr !== null && $endDateStr !== null) {
    $recentStmt = $conn->prepare("
        SELECT o.order_id, o.order_code, o.order_number, o.total_amount, o.status, o.created_at,
               CONCAT(u.first_name,' ',u.last_name) AS customer
        FROM orders o
        JOIN users u ON o.user_id = u.user_id
        WHERE o.created_at >= ? AND o.created_at < ?
        ORDER BY o.created_at DESC
        LIMIT 8
    ");
    $recentStmt->bind_param("ss", $startDateStr, $endDateStr);
} else {
    $recentStmt = $conn->prepare("
        SELECT o.order_id, o.order_code, o.order_number, o.total_amount, o.status, o.created_at,
               CONCAT(u.first_name,' ',u.last_name) AS customer
        FROM orders o
        JOIN users u ON o.user_id = u.user_id
        ORDER BY o.created_at DESC
        LIMIT 8
    ");
}
$recentStmt->execute();
$recent = $recentStmt->get_result();
$recentStmt->close();

// Product Sales Report (delivered orders only, matching dashboard revenue)
// Use a subquery so ONLY delivered orders within the period contribute to quantity_sold & revenue
if ($startDateStr !== null && $endDateStr !== null) {
    $reportStmt = $conn->prepare("
        SELECT
            p.product_id,
            p.product_name,
            p.is_active,
            COALESCE(SUM(s.quantity), 0) AS quantity_sold,
            COALESCE(SUM(s.subtotal), 0) AS pre_tax_revenue,
            COALESCE(SUM(s.subtotal * 1.12), 0) AS tax_inclusive_revenue
        FROM products p
        LEFT JOIN (
            SELECT oi.product_id, oi.quantity, oi.subtotal
            FROM order_items oi
            INNER JOIN orders o ON oi.order_id = o.order_id
            WHERE o.status = 'delivered'
              AND o.created_at >= ?
              AND o.created_at < ?
        ) s ON p.product_id = s.product_id
        GROUP BY p.product_id, p.product_name, p.is_active
        HAVING p.is_active = 1 OR COALESCE(SUM(s.quantity), 0) > 0
        ORDER BY tax_inclusive_revenue DESC, quantity_sold DESC, p.product_name ASC
    ");
    $reportStmt->bind_param("ss", $startDateStr, $endDateStr);
} else {
    $reportStmt = $conn->prepare("
        SELECT
            p.product_id,
            p.product_name,
            p.is_active,
            COALESCE(SUM(s.quantity), 0) AS quantity_sold,
            COALESCE(SUM(s.subtotal), 0) AS pre_tax_revenue,
            COALESCE(SUM(s.subtotal * 1.12), 0) AS tax_inclusive_revenue
        FROM products p
        LEFT JOIN (
            SELECT oi.product_id, oi.quantity, oi.subtotal
            FROM order_items oi
            INNER JOIN orders o ON oi.order_id = o.order_id
            WHERE o.status = 'delivered'
        ) s ON p.product_id = s.product_id
        GROUP BY p.product_id, p.product_name, p.is_active
        HAVING p.is_active = 1 OR COALESCE(SUM(s.quantity), 0) > 0
        ORDER BY tax_inclusive_revenue DESC, quantity_sold DESC, p.product_name ASC
    ");
}

$reportStmt->execute();
$reportResult = $reportStmt->get_result();
$productSales = [];
$reportTotalQty = 0;
$reportTotalPreTax = 0.0;
$reportTotalTaxIncl = 0.0;

while ($row = $reportResult->fetch_assoc()) {
    $productSales[] = $row;
    $reportTotalQty += (int)$row['quantity_sold'];
    $reportTotalPreTax += (float)$row['pre_tax_revenue'];
    $reportTotalTaxIncl += (float)$row['tax_inclusive_revenue'];
}
$reportStmt->close();
?>

<div class="dashboard-header-row">
    <div>
        <h1>Dashboard</h1>
        <p class="dashboard-period-subtitle">
            Showing metrics for: <strong><?= sanitize($periodLabel) ?></strong> (Asia/Manila)
        </p>
    </div>

    <div class="dashboard-controls-stack">
        <div class="category-filter dashboard-period-filter">
            <a href="index.php?period=day" class="<?= $period === 'day' ? 'active' : '' ?>">Day</a>
            <a href="index.php?period=week" class="<?= $period === 'week' ? 'active' : '' ?>">Week</a>
            <a href="index.php?period=month" class="<?= $period === 'month' ? 'active' : '' ?>">Month</a>
            <a href="index.php?period=year&year=<?= (int)($selectedYear ?? $currentYear) ?>" class="<?= $period === 'year' ? 'active' : '' ?>">Year</a>
            <a href="index.php?period=all" class="<?= $period === 'all' ? 'active' : '' ?>">All Time</a>
        </div>

        <div class="dashboard-advanced-filters">
            <form method="GET" action="index.php" class="dashboard-year-form">
                <input type="hidden" name="period" value="year">
                <label for="dashboardYearSelect">Year:</label>
                <select id="dashboardYearSelect" name="year" onchange="this.form.submit()" class="<?= $period === 'year' ? 'active-input' : '' ?>">
                    <?php foreach ($availableYears as $yr): ?>
                        <option value="<?= (int)$yr ?>" <?= ($period === 'year' && $selectedYear === (int)$yr) ? 'selected' : '' ?>>
                            <?= (int)$yr ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <form method="GET" action="index.php" class="dashboard-range-form">
                <input type="hidden" name="period" value="custom">
                <div class="range-field">
                    <label for="start_date">From</label>
                    <input type="date" id="start_date" name="start_date" value="<?= sanitize($customStartInput) ?>" max="<?= sanitize($todayYmd) ?>" required>
                </div>
                <div class="range-field">
                    <label for="end_date">To</label>
                    <input type="date" id="end_date" name="end_date" value="<?= sanitize($customEndInput) ?>" max="<?= sanitize($todayYmd) ?>" required>
                </div>
                <button type="submit" class="btn-filter-apply <?= $period === 'custom' ? 'active' : '' ?>">Apply</button>
                <a href="index.php?period=all" class="btn-filter-reset">Reset</a>
            </form>
        </div>
    </div>
</div>

<?php if ($dateError !== ''): ?>
    <div class="alert alert-error" style="margin-bottom: 18px;">
        <?= sanitize($dateError) ?>
    </div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <h3>Orders (<?= sanitize($ordersKpiLabel) ?>)</h3>
        <div class="stat-value"><?= $totalOrders ?></div>
    </div>
    <div class="stat-card gold">
        <h3>Pending</h3>
        <div class="stat-value"><?= $pendingOrders ?></div>
    </div>
    <div class="stat-card green">
        <h3>Sales Total (Delivered: <?= $deliveredOrders ?>)</h3>
        <div class="stat-value"><?= formatPrice($totalRevenue) ?></div>
    </div>
    <div class="stat-card">
        <h3>Total Customers</h3>
        <div class="stat-value"><?= $totalUsers ?></div>
    </div>
</div>

<h2 class="admin-section-heading">Product Sales Report — <?= sanitize($periodLabel) ?></h2>
<p class="admin-section-note">
    Includes delivered orders only (cancelled and incomplete orders are excluded). Tax-inclusive revenue includes 12% VAT to reconcile with the Dashboard Sales Total.
</p>

<table class="admin-table" style="margin-bottom: 35px;">
    <thead>
        <tr>
            <th>Product Name</th>
            <th>Quantity Sold</th>
            <th>Pre-Tax Item Revenue</th>
            <th>Tax-Inclusive Revenue (12% VAT)</th>
        </tr>
    </thead>
    <tbody>
        <?php if (empty($productSales)): ?>
            <tr>
                <td colspan="4" style="text-align:center; color:var(--text-muted);">No product data available.</td>
            </tr>
        <?php else: ?>
            <?php foreach ($productSales as $ps): ?>
                <tr>
                    <td>
                        <?= sanitize($ps['product_name']) ?>
                        <?php if (!(int)$ps['is_active']): ?>
                            <small style="color:var(--text-muted);">(Hidden)</small>
                        <?php endif; ?>
                    </td>
                    <td><?= (int)$ps['quantity_sold'] ?></td>
                    <td><?= formatPrice((float)$ps['pre_tax_revenue']) ?></td>
                    <td><?= formatPrice((float)$ps['tax_inclusive_revenue']) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="report-total-row">
                <td><strong>Total</strong></td>
                <td><strong><?= $reportTotalQty ?></strong></td>
                <td><strong><?= formatPrice($reportTotalPreTax) ?></strong></td>
                <td><strong><?= formatPrice($reportTotalTaxIncl) ?></strong></td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>

<h2 class="admin-section-heading">Recent Orders — <?= sanitize($periodLabel) ?></h2>
<table class="admin-table">
    <thead>
        <tr>
            <th>Order #</th>
            <th>Customer</th>
            <th>Total</th>
            <th>Status</th>
            <th>Date</th>
            <th>Receipt</th>
        </tr>
    </thead>
    <tbody>
    <?php if ($recent->num_rows === 0): ?>
        <tr><td colspan="6" style="text-align:center;">No orders found for this period.</td></tr>
    <?php endif; ?>
    <?php while ($o = $recent->fetch_assoc()): ?>
        <tr>
            <td>
                <?= sanitize($o['order_number']) ?>
                <?php if (!empty($o['order_code'])): ?>
                    <br><span class="admin-ref-badge"><?= sanitize($o['order_code']) ?></span>
                <?php endif; ?>
            </td>
            <td><?= sanitize($o['customer']) ?></td>
            <td><?= formatPrice((float)$o['total_amount']) ?></td>
            <td><span class="status <?= sanitize($o['status']) ?>"><?= sanitize($o['status']) ?></span></td>
            <td><?= date('M d, Y g:ia', strtotime($o['created_at'])) ?></td>
            <td>
                <a href="../receipt.php?id=<?= (int)$o['order_id'] ?>&from=admin" class="btn-receipt-sm">
                    <i class="fas fa-receipt"></i> View
                </a>
            </td>
        </tr>
    <?php endwhile; ?>
    </tbody>
</table>

<?php
$conn->close();
require __DIR__ . '/includes/admin_footer.php';
