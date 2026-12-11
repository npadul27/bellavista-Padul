<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

$adminUser = bv_require_admin('login.php');

function bv_dash_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table));
        return ($stmt && $stmt->rowCount() > 0);
    } catch (Throwable $e) {
        return false;
    }
}

function bv_dash_columns(PDO $pdo, string $table): array
{
    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!empty($r['Field'])) {
                $cols[] = (string)$r['Field'];
            }
        }
    } catch (Throwable $e) {
        // Ignore
    }
    return $cols;
}

function bv_calc_sales_growth(float $current, float $previous, string $compareLabel): array
{
    if ($previous <= 0.0) {
        if ($current > 0.0) {
            return [
                'direction'   => 'up',
                'badge_text'  => '▲ Increased (+100%) vs ' . $compareLabel,
                'detail_text' => '+₱' . number_format($current, 2) . ' compared to ₱0.00',
                'bg'          => '#ecfdf5',
                'fg'          => '#065f46',
                'border'      => '#a7f3d0',
            ];
        }
        return [
            'direction'   => 'flat',
            'badge_text'  => '• No Change (0%) vs ' . $compareLabel,
            'detail_text' => 'Both ₱0.00',
            'bg'          => '#f1f5f9',
            'fg'          => '#475569',
            'border'      => '#cbd5e1',
        ];
    }

    $diff = $current - $previous;
    $pct = ($diff / $previous) * 100.0;

    if ($diff > 0.0) {
        return [
            'direction'   => 'up',
            'badge_text'  => sprintf('▲ Increased (+%.1f%%) vs %s', $pct, $compareLabel),
            'detail_text' => '+₱' . number_format($diff, 2) . ' from ₱' . number_format($previous, 2),
            'bg'          => '#ecfdf5',
            'fg'          => '#065f46',
            'border'      => '#a7f3d0',
        ];
    }

    if ($diff < 0.0) {
        return [
            'direction'   => 'down',
            'badge_text'  => sprintf('▼ Decreased (%.1f%%) vs %s', $pct, $compareLabel),
            'detail_text' => '-₱' . number_format(abs($diff), 2) . ' from ₱' . number_format($previous, 2),
            'bg'          => '#fef2f2',
            'fg'          => '#991b1b',
            'border'      => '#fecaca',
        ];
    }

    return [
        'direction'   => 'flat',
        'badge_text'  => '• Flat (0.0%) vs ' . $compareLabel,
        'detail_text' => 'Unchanged at ₱' . number_format($current, 2),
        'bg'          => '#f1f5f9',
        'fg'          => '#475569',
        'border'      => '#cbd5e1',
    ];
}

// Total reservations
$totalReservations = (int)$pdo->query("
    SELECT COUNT(*) FROM reservations
")->fetchColumn();

// Pending reservations
$pendingReservations = (int)$pdo->query("
    SELECT COUNT(*) FROM reservations
    WHERE status = 'Pending'
")->fetchColumn();

// Confirmed reservations
$confirmedReservations = (int)$pdo->query("
    SELECT COUNT(*) FROM reservations
    WHERE status = 'Confirmed'
")->fetchColumn();

// Today's reservations
$todayReservations = (int)$pdo->query("
    SELECT COUNT(*) FROM reservations
    WHERE reservation_date = CURDATE()
")->fetchColumn();

// Table status
$totalTables = (int)$pdo->query("
    SELECT COUNT(*) FROM tables
    WHERE is_active = 1
")->fetchColumn();

// Pending account requests count for navbar badge
$pendingAccountRequests = 0;
if (bv_dash_table_exists($pdo, 'account_requests')) {
    try {
        $stmtReqCnt = $pdo->query("
            SELECT COUNT(*) FROM `account_requests`
            WHERE LOWER(COALESCE(`status`, 'pending')) = 'pending'
        ");
        $pendingAccountRequests = (int)$stmtReqCnt->fetchColumn();
    } catch (Throwable $e) {
        $pendingAccountRequests = 0;
    }
}

// Sales Filter by Month, Year, or All Sales
$filterMode = strtolower(trim((string)($_GET['filter_mode'] ?? 'month')));
if (!in_array($filterMode, ['month', 'year', 'all'], true)) {
    $filterMode = 'month';
}

$salesMonthParam = trim((string)($_GET['sales_month'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $salesMonthParam)) {
    $salesMonthParam = date('Y-m');
}

$salesYearInput = (int)($_GET['sales_year'] ?? (int)substr($salesMonthParam, 0, 4));
if ($salesYearInput < 2000 || $salesYearInput > 2100) {
    $salesYearInput = (int)date('Y');
}

if ($filterMode === 'month') {
    [$selectedYearStr, $selectedMonthStr] = explode('-', $salesMonthParam);
    $selectedYear = (int)$selectedYearStr;
    $selectedMonth = (int)$selectedMonthStr;
} elseif ($filterMode === 'year') {
    $selectedYear = $salesYearInput;
    $selectedMonth = (int)date('m');
    $salesMonthParam = sprintf('%04d-%02d', $selectedYear, $selectedMonth);
} else {
    $selectedYear = (int)date('Y');
    $selectedMonth = (int)date('m');
    $salesMonthParam = sprintf('%04d-%02d', $selectedYear, $selectedMonth);
}

$reportStats = [
    'total_bookings'   => 0,
    'active_bookings'  => 0,
    'pending_count'    => 0,
    'confirmed_count'  => 0,
    'seated_count'     => 0,
    'completed_count'  => 0,
    'cancelled_count'  => 0,
    'no_show_count'    => 0,
    'total_guests'     => 0,
    'gross_sales'      => 0.0,
    'recognized_sales' => 0.0,
];
$filteredRows = [];

$prevMonthDt = new DateTime(sprintf('%04d-%02d-01', $selectedYear, $selectedMonth));
$prevMonthDt->modify('-1 month');
$prevMonthYear = (int)$prevMonthDt->format('Y');
$prevMonthNum  = (int)$prevMonthDt->format('m');
$prevYearNum   = $selectedYear - 1;

$monthlyActiveSales = array_fill(1, 12, 0.0);
$monthlyRecognizedSales = array_fill(1, 12, 0.0);
$statusSalesBreakdown = [
    'Confirmed' => 0.0,
    'Seated'    => 0.0,
    'Completed' => 0.0,
    'Pending'   => 0.0,
];

$currentMonthActiveSales = 0.0;
$currentMonthRecognizedSales = 0.0;
$prevMonthActiveSales = 0.0;

$currentYearActiveSales = 0.0;
$currentYearRecognizedSales = 0.0;
$prevYearActiveSales = 0.0;

if (bv_dash_table_exists($pdo, 'reservations')) {
    $rCols = bv_dash_columns($pdo, 'reservations');
    $hasOrders = bv_dash_table_exists($pdo, 'orders');
    $oCols = $hasOrders ? bv_dash_columns($pdo, 'orders') : [];

    $resIdCol = in_array('reservation_id', $rCols, true) ? 'reservation_id' : (in_array('id', $rCols, true) ? 'id' : null);
    $codeExpr = in_array('reservation_code', $rCols, true)
        ? 'r.`reservation_code`'
        : ($resIdCol !== null ? "CONCAT('RES-', r.`{$resIdCol}`)" : "'RES'");
    $guestNameExpr = in_array('customer_name', $rCols, true) ? 'r.`customer_name`' : "''";
    $guestCountExpr = in_array('guest_count', $rCols, true) ? 'COALESCE(r.`guest_count`, 0)' : '0';
    $statusExpr = in_array('status', $rCols, true) ? "COALESCE(r.`status`, 'Pending')" : "'Pending'";
    $startExpr = in_array('slot_start', $rCols, true) ? 'r.`slot_start`' : "''";
    $endExpr = in_array('slot_end', $rCols, true) ? 'r.`slot_end`' : "''";

    $dateCol = in_array('reservation_date', $rCols, true)
        ? 'r.`reservation_date`'
        : (in_array('created_at', $rCols, true) ? 'DATE(r.`created_at`)' : null);
    $dateSelectExpr = $dateCol !== null ? "{$dateCol} AS res_date" : "NULL AS res_date";

    $resSalesCandidates = [];
    foreach (['preorder_total', 'total_amount', 'grand_total', 'downpayment_amount', 'reservation_fee', 'consumable_credit'] as $cand) {
        if (in_array($cand, $rCols, true)) {
            $resSalesCandidates[] = "COALESCE(r.`{$cand}`, 0)";
        }
    }
    $resSalesExpr = !empty($resSalesCandidates) ? ('GREATEST(' . implode(', ', $resSalesCandidates) . ')') : '0';

    $joinSql = '';
    $saleCalcExpr = $resSalesExpr;
    if ($hasOrders && $resIdCol !== null && in_array('reservation_id', $oCols, true)) {
        $ordAmtCol = in_array('total_amount', $oCols, true)
            ? 'total_amount'
            : (in_array('subtotal', $oCols, true) ? 'subtotal' : null);
        if ($ordAmtCol !== null) {
            $joinSql = "
                LEFT JOIN (
                    SELECT `reservation_id`, SUM(COALESCE(`{$ordAmtCol}`, 0)) AS ord_sum
                    FROM `orders`
                    WHERE `reservation_id` IS NOT NULL
                    GROUP BY `reservation_id`
                ) o ON o.`reservation_id` = r.`{$resIdCol}`
            ";
            $saleCalcExpr = "GREATEST(COALESCE(o.ord_sum, 0), {$resSalesExpr})";
        }
    }

    $orderByParts = [];
    if ($dateCol !== null) {
        $orderByParts[] = "{$dateCol} DESC";
    }
    if (in_array('slot_start', $rCols, true)) {
        $orderByParts[] = 'r.`slot_start` ASC';
    }
    if ($resIdCol !== null) {
        $orderByParts[] = "r.`{$resIdCol}` DESC";
    }
    $orderBySql = !empty($orderByParts) ? ('ORDER BY ' . implode(', ', $orderByParts)) : '';

    if ($dateCol !== null) {
        try {
            if ($filterMode === 'month') {
                $whereFilter = "WHERE YEAR({$dateCol}) = :f_yr AND MONTH({$dateCol}) = :f_mo";
                $filterParams = [
                    ':f_yr' => $selectedYear,
                    ':f_mo' => $selectedMonth,
                ];
            } elseif ($filterMode === 'year') {
                $whereFilter = "WHERE YEAR({$dateCol}) = :f_yr";
                $filterParams = [
                    ':f_yr' => $selectedYear,
                ];
            } else {
                $whereFilter = "";
                $filterParams = [];
            }

            $listSql = "
                SELECT
                    {$codeExpr} AS res_code,
                    {$dateSelectExpr},
                    {$guestNameExpr} AS customer_name,
                    {$guestCountExpr} AS guest_count,
                    {$statusExpr} AS status,
                    {$startExpr} AS slot_start,
                    {$endExpr} AS slot_end,
                    {$saleCalcExpr} AS sales_amount
                FROM `reservations` r
                {$joinSql}
                {$whereFilter}
                {$orderBySql}
            ";
            $stmt = $pdo->prepare($listSql);
            $stmt->execute($filterParams);
            $filteredRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($filteredRows as $row) {
                $st = strtolower(trim((string)($row['status'] ?? 'pending')));
                $amt = (float)($row['sales_amount'] ?? 0);
                $guests = (int)($row['guest_count'] ?? 0);

                $reportStats['total_bookings']++;
                $reportStats['total_guests'] += $guests;

                if ($st === 'pending') {
                    $reportStats['pending_count']++;
                } elseif ($st === 'confirmed') {
                    $reportStats['confirmed_count']++;
                } elseif ($st === 'seated') {
                    $reportStats['seated_count']++;
                } elseif ($st === 'completed') {
                    $reportStats['completed_count']++;
                } elseif ($st === 'cancelled') {
                    $reportStats['cancelled_count']++;
                } elseif ($st === 'no-show' || $st === 'no_show') {
                    $reportStats['no_show_count']++;
                }

                if ($st !== 'cancelled' && $st !== 'no-show' && $st !== 'no_show') {
                    $reportStats['active_bookings']++;
                    $reportStats['gross_sales'] += $amt;
                    if ($st === 'confirmed' || $st === 'seated' || $st === 'completed') {
                        $reportStats['recognized_sales'] += $amt;
                    }

                    $capSt = ucfirst($st);
                    if (array_key_exists($capSt, $statusSalesBreakdown)) {
                        $statusSalesBreakdown[$capSt] += $amt;
                    }
                }
            }
        } catch (Throwable $e) {
            // Non-fatal
        }

        // Monthly & Yearly aggregation query for charts and growth indicators
        try {
            $aggSql = "
                SELECT
                    YEAR({$dateCol}) AS yr,
                    MONTH({$dateCol}) AS mo,
                    {$statusExpr} AS status,
                    SUM({$saleCalcExpr}) AS sales_sum
                FROM `reservations` r
                {$joinSql}
                WHERE {$dateCol} IS NOT NULL
                  AND LOWER(TRIM({$statusExpr})) NOT IN ('cancelled', 'no-show', 'no_show')
                  AND YEAR({$dateCol}) IN (:cur_yr, :prev_mo_yr, :prev_yr)
                GROUP BY YEAR({$dateCol}), MONTH({$dateCol}), {$statusExpr}
            ";
            $aggStmt = $pdo->prepare($aggSql);
            $aggStmt->execute([
                ':cur_yr'     => $selectedYear,
                ':prev_mo_yr' => $prevMonthYear,
                ':prev_yr'    => $prevYearNum,
            ]);

            foreach ($aggStmt->fetchAll(PDO::FETCH_ASSOC) as $aRow) {
                $yr = (int)($aRow['yr'] ?? 0);
                $mo = (int)($aRow['mo'] ?? 0);
                $stNorm = strtolower(trim((string)($aRow['status'] ?? 'pending')));
                $amt = (float)($aRow['sales_sum'] ?? 0);
                $isRecognized = in_array($stNorm, ['confirmed', 'seated', 'completed'], true);

                if ($yr === $selectedYear && $mo >= 1 && $mo <= 12) {
                    $monthlyActiveSales[$mo] += $amt;
                    $currentYearActiveSales += $amt;

                    if ($isRecognized) {
                        $monthlyRecognizedSales[$mo] += $amt;
                        $currentYearRecognizedSales += $amt;
                    }

                    if ($mo === $selectedMonth) {
                        $currentMonthActiveSales += $amt;
                        if ($isRecognized) {
                            $currentMonthRecognizedSales += $amt;
                        }
                    }
                }

                if ($yr === $prevMonthYear && $mo === $prevMonthNum) {
                    $prevMonthActiveSales += $amt;
                }

                if ($yr === $prevYearNum) {
                    $prevYearActiveSales += $amt;
                }
            }
        } catch (Throwable $e) {
            // Non-fatal
        }
    }
}

$monthLabel = date('F Y', mktime(0, 0, 0, $selectedMonth, 1, $selectedYear));
$prevMonthLabel = date('M Y', mktime(0, 0, 0, $prevMonthNum, 1, $prevMonthYear));
if ($filterMode === 'month') {
    $activePeriodLabel = $monthLabel;
    $filterModeLabel = 'MONTH';
} elseif ($filterMode === 'year') {
    $activePeriodLabel = 'Year ' . $selectedYear;
    $filterModeLabel = 'YEAR';
} else {
    $activePeriodLabel = 'All Time (All Sales)';
    $filterModeLabel = 'ALL SALES';
}

$monthGrowth = bv_calc_sales_growth($currentMonthActiveSales, $prevMonthActiveSales, $prevMonthLabel);
$yearGrowth  = bv_calc_sales_growth($currentYearActiveSales, $prevYearActiveSales, (string)$prevYearNum);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | Bella Vista</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Playfair+Display:wght@400;500;600;700&display=swap" rel="stylesheet">

    <style>
        :root {
            --bv-card: #ffffff;
            --bv-text: #1f2937;
            --bv-muted: #6b7280;
            --bv-border: #e5e7eb;
            --bv-accent: #c59b5f;
            --bv-accent-hover: #b0864a;
        }

        *, *::before, *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            background-color: #E6EDF5;
            color: var(--bv-text);
            font-family: "Poppins", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            line-height: 1.5;
        }

        .navbar {
            background-color: #ffffff;
            border-bottom: 1px solid var(--bv-border);
        }

        .navbar-content {
            max-width: 1120px;
            margin: 0 auto;
            padding: 14px 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
        }

        .logo {
            text-decoration: none;
            color: #111827;
            font-family: "Playfair Display", Georgia, serif;
            font-size: 1.5rem;
            letter-spacing: 0.12em;
            font-weight: 700;
        }

        .logo span {
            color: #E3A857;
        }

        .nav-links {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 18px;
        }

        .nav-links a {
            text-decoration: none;
            color: #374151;
            font-size: 0.88rem;
            font-weight: 500;
            transition: color 0.2s ease;
        }

        .nav-links a:hover,
        .nav-links a.active {
            color: #c59b5f;
            font-weight: 600;
        }

        .bv-nav-badge {
            display: inline-block;
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            border-radius: 999px;
            padding: 1px 7px;
            font-size: 0.72rem;
            font-weight: 700;
            margin-left: 4px;
            line-height: 1.3;
        }

        .bv-btn-unread-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #dc2626;
            display: inline-block;
            flex-shrink: 0;
        }

        .bv-btn-unread-dot.is-empty {
            display: none;
        }

        .bv-menu-notif-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 9px 12px;
            border-radius: 7px;
            color: #1f2937;
            cursor: pointer;
            transition: background 0.15s ease;
        }

        .bv-menu-notif-row:hover {
            background: #f8fafc;
        }

        .bv-menu-notif-row strong {
            font-size: 0.85rem;
            display: block;
        }

        .bv-menu-notif-row span {
            font-size: 0.74rem;
            color: #6b7280;
            font-weight: 400;
            display: block;
        }

        .bv-unread-badge {
            background: #dc2626;
            color: #ffffff;
            font-size: 0.7rem;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 999px;
            line-height: 1.3;
            flex-shrink: 0;
        }

        .bv-unread-badge.is-empty {
            display: none;
        }

        .bv-notif-drawer {
            position: fixed;
            top: 66px;
            right: 20px;
            width: 390px;
            max-width: calc(100% - 32px);
            max-height: 76vh;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 14px;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.18);
            z-index: 9998;
            display: none;
            flex-direction: column;
            overflow: hidden;
            font-family: "Poppins", sans-serif;
            color: #1f2937;
        }

        .bv-notif-drawer.is-open {
            display: flex;
        }

        .bv-drawer-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 16px;
            border-bottom: 1px solid #e5e7eb;
            background: #f8fafc;
        }

        .bv-drawer-head h3 {
            margin: 0;
            font-size: 0.95rem;
            font-weight: 700;
        }

        .bv-mark-all-btn {
            background: #ffffff;
            border: 1px solid #cbd5e1;
            color: #334155;
            font-size: 0.74rem;
            font-weight: 600;
            padding: 4px 9px;
            border-radius: 6px;
            cursor: pointer;
        }

        .bv-mark-all-btn:hover {
            background: #e2e8f0;
        }

        .bv-drawer-list {
            overflow-y: auto;
            padding: 8px;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .bv-feed-item {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1px solid #e5e7eb;
            background: #ffffff;
            cursor: pointer;
            transition: background 0.15s ease;
        }

        .bv-feed-item.is-unread {
            background: #fffbeb;
            border-color: #fde68a;
        }

        .bv-feed-dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: #dc2626;
            margin-top: 5px;
            flex-shrink: 0;
        }

        .bv-feed-item:not(.is-unread) .bv-feed-dot {
            opacity: 0;
        }

        .bv-feed-content {
            flex: 1;
            min-width: 0;
        }

        .bv-feed-tag {
            display: inline-block;
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            color: #6b7280;
            margin-bottom: 2px;
        }

        .bv-feed-title {
            font-size: 0.84rem;
            font-weight: 600;
            color: #111827;
        }

        .bv-feed-item.is-unread .bv-feed-title {
            font-weight: 700;
        }

        .bv-feed-body {
            font-size: 0.76rem;
            color: #4b5563;
            margin-top: 2px;
        }

        .bv-feed-link {
            display: inline-block;
            margin-top: 5px;
            font-size: 0.74rem;
            font-weight: 700;
            color: #92400e;
            text-decoration: none;
        }

        .bv-notif-stack {
            position: fixed;
            bottom: 20px;
            right: 20px;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            gap: 10px;
            max-width: 370px;
            width: calc(100% - 32px);
        }

        .bv-notif-popup {
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-left: 5px solid #E3A857;
            border-radius: 12px;
            padding: 13px 15px;
            box-shadow: 0 14px 30px rgba(15, 23, 42, 0.16);
            font-family: "Poppins", sans-serif;
            color: #1f2937;
            opacity: 1;
            transform: translateX(0);
            transition: opacity 0.25s ease, transform 0.25s ease;
            animation: bvSlideInRight 0.25s ease-out;
        }

        .bv-notif-popup.is-hiding {
            opacity: 0;
            transform: translateX(24px);
        }

        .bv-notif-popup.alert-danger { border-left-color: #dc2626; }
        .bv-notif-popup.alert-info { border-left-color: #2563eb; }

        @keyframes bvSlideInRight {
            from { opacity: 0; transform: translateX(28px); }
            to { opacity: 1; transform: translateX(0); }
        }

        .bv-notif-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 4px;
        }

        .bv-notif-tag {
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #92400e;
            background: #fffbeb;
            border: 1px solid #fde68a;
            padding: 2px 8px;
            border-radius: 999px;
        }

        .bv-notif-popup.alert-danger .bv-notif-tag {
            color: #991b1b;
            background: #fef2f2;
            border-color: #fecaca;
        }

        .bv-notif-popup.alert-info .bv-notif-tag {
            color: #1e40af;
            background: #eff6ff;
            border-color: #bfdbfe;
        }

        .bv-notif-close {
            background: transparent;
            border: none;
            color: #6b7280;
            font-size: 1rem;
            line-height: 1;
            cursor: pointer;
            padding: 0 4px;
        }

        .bv-notif-title {
            font-size: 0.9rem;
            font-weight: 700;
            margin: 2px 0;
        }

        .bv-notif-body {
            font-size: 0.79rem;
            color: #4b5563;
            line-height: 1.45;
        }

        .bv-notif-link {
            display: inline-block;
            margin-top: 7px;
            font-size: 0.76rem;
            font-weight: 700;
            color: #1f2937;
            background: #E3A857;
            text-decoration: none;
            padding: 4px 10px;
            border-radius: 7px;
        }

        .bv-settings-wrap {
            position: relative;
        }

        .bv-settings-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            color: #1f2937;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 0.85rem;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }

        .bv-settings-btn:hover {
            background: #f1f5f9;
        }

        .bv-settings-menu {
            display: none;
            position: absolute;
            right: 0;
            top: calc(100% + 8px);
            min-width: 235px;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            box-shadow: 0 12px 24px rgba(15, 23, 42, 0.14);
            padding: 6px;
            z-index: 50;
        }

        .bv-settings-menu.open {
            display: block;
        }

        .bv-settings-menu a {
            display: flex;
            flex-direction: column;
            padding: 9px 12px;
            border-radius: 7px;
            text-decoration: none;
            color: #1f2937;
        }

        .bv-settings-menu a:hover {
            background: #f8fafc;
        }

        .bv-settings-menu a strong {
            font-size: 0.85rem;
        }

        .bv-settings-menu a span {
            font-size: 0.74rem;
            color: #6b7280;
            font-weight: 400;
        }

        .nav-links a.bv-logout-btn {
            text-decoration: none;
            color: #dc2626 !important;
            font-size: 0.88rem;
            font-weight: 600;
            transition: color 0.2s ease;
        }

        .nav-links a.bv-logout-btn:hover {
            color: #991b1b !important;
        }

        .admin-reservations {
            padding: 28px 16px 64px;
            background: transparent;
        }

        .container {
            max-width: 1120px;
            margin: 0 auto;
            background: transparent;
        }

        .admin-header {
            text-align: center;
            margin-bottom: 32px;
            background: transparent;
        }

        .admin-header h1 {
            margin: 0 0 8px;
            font-family: Georgia, "Times New Roman", Times, serif;
            font-size: clamp(1.85rem, 3vw, 2.45rem);
            font-weight: 700;
            color: #111827;
            letter-spacing: -0.01em;
        }

        .admin-header p {
            margin: 0;
            font-size: 0.98rem;
            color: var(--bv-muted);
        }

        .dashboard-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(195px, 1fr));
            gap: 18px;
            margin-bottom: 24px;
        }

        .dashboard-card {
            background-color: var(--bv-card);
            border: 1px solid var(--bv-border);
            border-radius: 14px;
            padding: 22px 24px;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.05);
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }

        .dashboard-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 16px 34px rgba(15, 23, 42, 0.08);
        }

        .dashboard-card h3 {
            margin: 0 0 10px;
            font-size: 0.82rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--bv-muted);
        }

        .dashboard-card p {
            margin: 0;
            font-family: Georgia, "Times New Roman", Times, serif;
            font-size: 2rem;
            font-weight: 700;
            color: #111827;
            line-height: 1.2;
        }

        .reservation-card {
            background-color: var(--bv-card);
            border: 1px solid var(--bv-border);
            border-radius: 14px;
            padding: 28px 32px;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.05);
            margin-bottom: 24px;
        }

        .reservation-card h2 {
            margin: 0 0 18px;
            padding-bottom: 12px;
            border-bottom: 1px solid var(--bv-border);
            font-family: Georgia, "Times New Roman", Times, serif;
            font-size: 1.35rem;
            font-weight: 700;
            color: #111827;
        }

        .bv-report-head {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            margin-bottom: 18px;
        }

        .bv-report-filter {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
        }

        .bv-filter-group {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .bv-report-filter select,
        .bv-report-filter input[type="month"],
        .bv-report-filter input[type="number"] {
            padding: 8px 11px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 0.86rem;
            font-family: inherit;
            color: var(--bv-text);
            background: #ffffff;
        }

        .bv-report-filter input[type="number"] {
            width: 105px;
        }

        .bv-report-filter button {
            background-color: var(--bv-accent);
            color: #ffffff;
            border: none;
            padding: 9px 16px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.86rem;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }

        .bv-report-filter button:hover {
            background-color: var(--bv-accent-hover);
        }

        .bv-kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(185px, 1fr));
            gap: 14px;
            margin-bottom: 18px;
        }

        .bv-kpi-box {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 14px 16px;
        }

        .bv-kpi-label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--bv-muted);
        }

        .bv-kpi-val {
            font-family: Georgia, "Times New Roman", Times, serif;
            font-size: 1.35rem;
            font-weight: 700;
            color: #111827;
            margin-top: 4px;
        }

        .bv-sales-analytics-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }

        .bv-sales-metric-card {
            background-color: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 12px;
            padding: 18px;
        }

        .bv-growth-pill {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 0.76rem;
            font-weight: 700;
            border: 1px solid transparent;
            margin-top: 8px;
        }

        .bv-growth-sub {
            font-size: 0.78rem;
            color: var(--bv-muted);
            margin-top: 6px;
        }

        .bv-charts-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 18px;
            margin-bottom: 22px;
        }

        .bv-chart-box {
            background-color: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px;
        }

        .bv-chart-box h4 {
            margin: 0 0 10px;
            font-size: 0.92rem;
            font-weight: 700;
            color: #111827;
        }

        .bv-chart-canvas-wrap {
            position: relative;
            height: 260px;
        }

        .bv-report-table-wrap {
            overflow-x: auto;
        }

        .bv-report-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.86rem;
        }

        .bv-report-table th,
        .bv-report-table td {
            padding: 10px 12px;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
        }

        .bv-report-table th {
            background-color: #f8fafc;
            font-size: 0.74rem;
            font-weight: 700;
            text-transform: uppercase;
            color: #475569;
        }

        @media (max-width: 768px) {
            .admin-reservations {
                padding: 20px 12px 48px;
            }

            .dashboard-card {
                padding: 18px 20px;
                border-radius: 12px;
            }

            .reservation-card {
                padding: 22px 18px;
                border-radius: 12px;
            }
        }
    </style>
</head>
<body>

<header class="navbar">
    <div class="navbar-content">
        <a href="dashboard.php" class="logo">
            BELLA <span>VISTA</span>
        </a>
        <nav class="nav-links">
            <a href="dashboard.php" class="active">Dashboard</a>
            <a href="reservations.php">Reservations</a>
            <a href="menu.php">Menu</a>
            <a href="tables.php">Tables</a>
            <a href="account_requests.php">
                Account Requests<?php if ($pendingAccountRequests > 0): ?><span class="bv-nav-badge"><?= $pendingAccountRequests ?></span><?php endif; ?>
            </a>
            <div class="bv-settings-wrap">
                <button type="button" class="bv-settings-btn" id="bvSettingsBtn" aria-expanded="false" onclick="toggleBvSettings(event)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="3"></circle>
                        <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l-.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                    </svg>
                    <span>Settings &amp; Privacy</span>
                    <span id="bvSettingsUnreadDot" class="bv-btn-unread-dot is-empty" title="Unread notifications"></span>
                </button>
                <div class="bv-settings-menu" id="bvSettingsMenu">
                    <div id="bvMenuNotifBtn" class="bv-menu-notif-row" role="button" tabindex="0">
                        <div>
                            <strong>Notifications</strong>
                            <span>View alerts &amp; unread updates</span>
                        </div>
                        <span id="bvNavUnreadBadge" class="bv-unread-badge is-empty">0</span>
                    </div>
                    <a href="change_password.php">
                        <strong>Change Password</strong>
                        <span>Update account password</span>
                    </a>
                    <a href="accounts.php">
                        <strong>Privacy &amp; Role Access</strong>
                        <span>Manage admin &amp; staff roles</span>
                    </a>
                </div>
            </div>
            <a href="../logout.php?role=admin" class="bv-logout-btn">Logout</a>
        </nav>
    </div>
</header>

<div id="bvNotifDrawer" class="bv-notif-drawer" role="region" aria-label="Admin Notifications">
    <div class="bv-drawer-head">
        <h3>Notifications</h3>
        <button type="button" id="bvMarkAllReadBtn" class="bv-mark-all-btn">Mark all as read</button>
    </div>
    <div id="bvNotifDrawerList" class="bv-drawer-list">
        <div style="padding:14px;font-size:0.8rem;color:#6b7280;">Loading notifications...</div>
    </div>
</div>

<div id="bvAdminNotifStack" class="bv-notif-stack" aria-live="polite"></div>

<section class="admin-reservations">
    <div class="container">

        <div class="admin-header">
            <h1>Admin Dashboard</h1>
            <p>Welcome, <?= htmlspecialchars((string)($adminUser['name'] ?? 'Admin')) ?> &mdash; Bella Vista Dining Administration.</p>
        </div>

        <div class="dashboard-cards">

            <div class="dashboard-card">
                <h3>Total Reservations</h3>
                <p><?= number_format($totalReservations) ?></p>
            </div>

            <div class="dashboard-card">
                <h3>Pending Reservations</h3>
                <p><?= number_format($pendingReservations) ?></p>
            </div>

            <div class="dashboard-card">
                <h3>Confirmed Reservations</h3>
                <p><?= number_format($confirmedReservations) ?></p>
            </div>

            <div class="dashboard-card">
                <h3>Today's Reservations</h3>
                <p><?= number_format($todayReservations) ?></p>
            </div>

            <div class="dashboard-card">
                <h3>Active Tables</h3>
                <p><?= number_format($totalTables) ?></p>
            </div>

        </div>

        <div class="reservation-card" id="sales-report">
            <div class="bv-report-head">
                <div>
                    <h2 style="margin:0 0 6px;padding:0;border:none;">Sales Report</h2>
                    <p style="margin:0;color:var(--bv-muted);font-size:0.85rem;">
                        Filter Mode: <strong><?= htmlspecialchars($filterModeLabel) ?></strong> &bull;
                        Selected Period: <strong><?= htmlspecialchars($activePeriodLabel) ?></strong> &bull;
                        Pending: <?= (int)$reportStats['pending_count'] ?> &bull;
                        Confirmed: <?= (int)$reportStats['confirmed_count'] ?> &bull;
                        Seated: <?= (int)$reportStats['seated_count'] ?> &bull;
                        Completed: <?= (int)$reportStats['completed_count'] ?> &bull;
                        Cancelled/No-Show: <?= (int)($reportStats['cancelled_count'] + $reportStats['no_show_count']) ?>
                    </p>
                </div>
                <form method="GET" action="dashboard.php#sales-report" class="bv-report-filter">
                    <div class="bv-filter-group">
                        <label for="filter_mode" style="font-size:0.84rem;font-weight:600;">Filter By:</label>
                        <select id="filter_mode" name="filter_mode" onchange="toggleSalesFilterInput()">
                            <option value="month" <?= $filterMode === 'month' ? 'selected' : '' ?>>Month</option>
                            <option value="year" <?= $filterMode === 'year' ? 'selected' : '' ?>>Year</option>
                            <option value="all" <?= $filterMode === 'all' ? 'selected' : '' ?>>All Sales</option>
                        </select>
                    </div>

                    <div class="bv-filter-group" id="monthFilterWrap" style="<?= $filterMode === 'month' ? '' : 'display:none;' ?>">
                        <label for="sales_month" style="font-size:0.84rem;font-weight:600;">Month:</label>
                        <input type="month" id="sales_month" name="sales_month" value="<?= htmlspecialchars($salesMonthParam) ?>">
                    </div>

                    <div class="bv-filter-group" id="yearFilterWrap" style="<?= $filterMode === 'year' ? '' : 'display:none;' ?>">
                        <label for="sales_year" style="font-size:0.84rem;font-weight:600;">Year:</label>
                        <input type="number" id="sales_year" name="sales_year" min="2000" max="2100" value="<?= (int)$selectedYear ?>">
                    </div>

                    <button type="submit">Apply Filter</button>
                </form>
            </div>

            <div class="bv-kpi-grid">
                <div class="bv-kpi-box">
                    <div class="bv-kpi-label"><?= $filterMode === 'all' ? 'All-Time Sales (Active)' : 'Filtered Sales (Active)' ?></div>
                    <div class="bv-kpi-val">&#8369;<?= number_format($reportStats['gross_sales'], 2) ?></div>
                </div>
                <div class="bv-kpi-box">
                    <div class="bv-kpi-label">Confirmed / Completed Sales</div>
                    <div class="bv-kpi-val">&#8369;<?= number_format($reportStats['recognized_sales'], 2) ?></div>
                </div>
                <div class="bv-kpi-box">
                    <div class="bv-kpi-label">Active Reservations</div>
                    <div class="bv-kpi-val"><?= (int)$reportStats['active_bookings'] ?> <span style="font-size:0.8rem;font-weight:500;color:var(--bv-muted);">/ <?= (int)$reportStats['total_bookings'] ?> total</span></div>
                </div>
                <div class="bv-kpi-box">
                    <div class="bv-kpi-label">Total Guests</div>
                    <div class="bv-kpi-val"><?= (int)$reportStats['total_guests'] ?></div>
                </div>
            </div>

            <!-- Monthly & Yearly Sales Growth Cards -->
            <div class="bv-sales-analytics-grid">
                <div class="bv-sales-metric-card">
                    <div class="bv-kpi-label">Monthly Sales (<?= htmlspecialchars($monthLabel) ?>)</div>
                    <div class="bv-kpi-val">&#8369;<?= number_format($currentMonthActiveSales, 2) ?></div>
                    <div class="bv-growth-sub">
                        Confirmed / Seated / Completed: <strong>&#8369;<?= number_format($currentMonthRecognizedSales, 2) ?></strong>
                    </div>
                    <div>
                        <span
                            class="bv-growth-pill"
                            style="background-color:<?= $monthGrowth['bg'] ?>;color:<?= $monthGrowth['fg'] ?>;border-color:<?= $monthGrowth['border'] ?>;"
                        >
                            <?= htmlspecialchars($monthGrowth['badge_text']) ?>
                        </span>
                    </div>
                    <div class="bv-growth-sub"><?= htmlspecialchars($monthGrowth['detail_text']) ?></div>
                </div>

                <div class="bv-sales-metric-card">
                    <div class="bv-kpi-label">Yearly Sales (<?= (int)$selectedYear ?>)</div>
                    <div class="bv-kpi-val">&#8369;<?= number_format($currentYearActiveSales, 2) ?></div>
                    <div class="bv-growth-sub">
                        Confirmed / Seated / Completed: <strong>&#8369;<?= number_format($currentYearRecognizedSales, 2) ?></strong>
                    </div>
                    <div>
                        <span
                            class="bv-growth-pill"
                            style="background-color:<?= $yearGrowth['bg'] ?>;color:<?= $yearGrowth['fg'] ?>;border-color:<?= $yearGrowth['border'] ?>;"
                        >
                            <?= htmlspecialchars($yearGrowth['badge_text']) ?>
                        </span>
                    </div>
                    <div class="bv-growth-sub"><?= htmlspecialchars($yearGrowth['detail_text']) ?></div>
                </div>

                <div class="bv-sales-metric-card">
                    <div class="bv-kpi-label">Previous Period Reference</div>
                    <div style="margin-top:8px;font-size:0.86rem;line-height:1.7;color:var(--bv-text);">
                        <div><strong>Prev. Month (<?= htmlspecialchars($prevMonthLabel) ?>):</strong> &#8369;<?= number_format($prevMonthActiveSales, 2) ?></div>
                        <div><strong>Prev. Year (<?= (int)$prevYearNum ?>):</strong> &#8369;<?= number_format($prevYearActiveSales, 2) ?></div>
                    </div>
                </div>
            </div>

            <!-- Bar Graph & Doughnut / Pie Graph -->
            <div class="bv-charts-grid">
                <div class="bv-chart-box">
                    <h4>Monthly Sales Bar Graph (<?= (int)$selectedYear ?>)</h4>
                    <div class="bv-chart-canvas-wrap">
                        <canvas id="bvMonthlySalesChart"></canvas>
                    </div>
                </div>

                <div class="bv-chart-box">
                    <h4>Sales by Status &mdash; <?= htmlspecialchars($activePeriodLabel) ?></h4>
                    <div class="bv-chart-canvas-wrap">
                        <canvas id="bvStatusSalesChart"></canvas>
                    </div>
                </div>
            </div>

            <div class="bv-report-table-wrap">
                <table class="bv-report-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Date</th>
                            <th>Guest</th>
                            <th>Time Slot</th>
                            <th>Guests</th>
                            <th>Status</th>
                            <th style="text-align:right;">Sales Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($filteredRows)): ?>
                            <tr>
                                <td colspan="7" style="text-align:center;color:var(--bv-muted);padding:18px;">
                                    No reservations found for <?= htmlspecialchars($activePeriodLabel) ?>.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($filteredRows as $r): ?>
                                <?php
                                $stText = (string)($r['status'] ?? 'Pending');
                                $isExcluded = in_array(strtolower(trim($stText)), ['cancelled', 'no-show', 'no_show'], true);
                                $slotLabel = trim((string)($r['slot_start'] ?? ''));
                                if (!empty($r['slot_end'])) {
                                    $slotLabel .= ($slotLabel !== '' ? ' – ' : '') . (string)$r['slot_end'];
                                }
                                ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars((string)($r['res_code'] ?? '')) ?></strong></td>
                                    <td><?= htmlspecialchars((string)($r['res_date'] ?? '—')) ?></td>
                                    <td><?= htmlspecialchars((string)($r['customer_name'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars($slotLabel !== '' ? $slotLabel : '—') ?></td>
                                    <td><?= (int)($r['guest_count'] ?? 0) ?></td>
                                    <td><?= htmlspecialchars($stText) ?></td>
                                    <td style="text-align:right;font-weight:700;">
                                        &#8369;<?= number_format((float)($r['sales_amount'] ?? 0), 2) ?>
                                        <?php if ($isExcluded): ?>
                                            <span style="display:block;font-size:0.72rem;font-weight:500;color:#dc2626;">Excluded from sales</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</section>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
function toggleBvSettings(e) {
    e.stopPropagation();
    const menu = document.getElementById('bvSettingsMenu');
    const btn = document.getElementById('bvSettingsBtn');
    if (!menu || !btn) return;
    const isOpen = menu.classList.toggle('open');
    btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
}
document.addEventListener('click', function () {
    const menu = document.getElementById('bvSettingsMenu');
    const btn = document.getElementById('bvSettingsBtn');
    if (menu) menu.classList.remove('open');
    if (btn) btn.setAttribute('aria-expanded', 'false');
});

function toggleSalesFilterInput() {
    const modeEl = document.getElementById('filter_mode');
    const monthWrap = document.getElementById('monthFilterWrap');
    const yearWrap = document.getElementById('yearFilterWrap');
    if (!modeEl || !monthWrap || !yearWrap) return;

    if (modeEl.value === 'year') {
        monthWrap.style.display = 'none';
        yearWrap.style.display = 'inline-flex';
    } else if (modeEl.value === 'all') {
        monthWrap.style.display = 'none';
        yearWrap.style.display = 'none';
    } else {
        monthWrap.style.display = 'inline-flex';
        yearWrap.style.display = 'none';
    }
}

(function initSalesCharts() {
    if (typeof Chart === 'undefined') return;

    const monthlyActive = <?= json_encode(array_values($monthlyActiveSales)) ?>;
    const monthlyRecognized = <?= json_encode(array_values($monthlyRecognizedSales)) ?>;
    const statusLabels = <?= json_encode(array_keys($statusSalesBreakdown)) ?>;
    const statusTotals = <?= json_encode(array_values($statusSalesBreakdown)) ?>;

    const barEl = document.getElementById('bvMonthlySalesChart');
    if (barEl) {
        new Chart(barEl.getContext('2d'), {
            type: 'bar',
            data: {
                labels: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
                datasets: [
                    {
                        label: 'Active Sales (₱)',
                        data: monthlyActive,
                        backgroundColor: '#c59b5f',
                        borderColor: '#8f6b36',
                        borderWidth: 1,
                        borderRadius: 6
                    },
                    {
                        label: 'Confirmed / Seated / Completed (₱)',
                        data: monthlyRecognized,
                        backgroundColor: '#2F353F',
                        borderColor: '#111827',
                        borderWidth: 1,
                        borderRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { boxWidth: 12, font: { size: 11 } }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function (val) {
                                return '₱' + Number(val).toLocaleString();
                            }
                        }
                    }
                }
            }
        });
    }

    const pieEl = document.getElementById('bvStatusSalesChart');
    if (pieEl) {
        new Chart(pieEl.getContext('2d'), {
            type: 'doughnut',
            data: {
                labels: statusLabels,
                datasets: [{
                    data: statusTotals,
                    backgroundColor: ['#10b981', '#3b82f6', '#2F353F', '#f59e0b'],
                    borderWidth: 1
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { boxWidth: 12, font: { size: 11 } }
                    }
                }
            }
        });
    }
})();

document.addEventListener('DOMContentLoaded', function () {
    const stack = document.getElementById('bvAdminNotifStack');
    const drawer = document.getElementById('bvNotifDrawer');
    const drawerList = document.getElementById('bvNotifDrawerList');
    const menuNotifBtn = document.getElementById('bvMenuNotifBtn');
    const settingsMenu = document.getElementById('bvSettingsMenu');
    const settingsBtn = document.getElementById('bvSettingsBtn');
    const settingsDot = document.getElementById('bvSettingsUnreadDot');
    const badgeEl = document.getElementById('bvNavUnreadBadge');
    const markAllBtn = document.getElementById('bvMarkAllReadBtn');

    const KEY_RES = 'bv_admin_last_res_id';
    const KEY_RAT = 'bv_admin_last_rating_id';
    const KEY_REQ = 'bv_admin_last_req_id';
    const KEY_READ = 'bv_admin_read_notif_ids';
    const KEY_STOCK_SHOWN = 'bv_admin_shown_low_stock';

    let lastResId = parseInt(sessionStorage.getItem(KEY_RES) || '0', 10) || 0;
    let lastRatingId = parseInt(sessionStorage.getItem(KEY_RAT) || '0', 10) || 0;
    let lastReqId = parseInt(sessionStorage.getItem(KEY_REQ) || '0', 10) || 0;
    let currentFeed = [];

    let readIds = new Set();
    try {
        const parsedRead = JSON.parse(localStorage.getItem(KEY_READ) || '[]');
        if (Array.isArray(parsedRead)) readIds = new Set(parsedRead.map(String));
    } catch (e) {
        readIds = new Set();
    }

    let shownLowStock = {};
    try {
        shownLowStock = JSON.parse(sessionStorage.getItem(KEY_STOCK_SHOWN) || '{}') || {};
    } catch (e) {
        shownLowStock = {};
    }

    function saveReadIds() {
        localStorage.setItem(KEY_READ, JSON.stringify(Array.from(readIds)));
    }

    function esc(s) {
        return String(s || '').replace(/[&<>"']/g, function (m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[m];
        });
    }

    function markAsRead(notifId) {
        if (!notifId) return;
        readIds.add(String(notifId));
        saveReadIds();
        renderFeed();
    }

    function renderFeed() {
        let unreadCount = 0;
        for (const item of currentFeed) {
            if (!readIds.has(String(item.notif_id))) unreadCount++;
        }

        if (badgeEl) {
            badgeEl.textContent = String(unreadCount);
            badgeEl.classList.toggle('is-empty', unreadCount === 0);
        }

        if (settingsDot) {
            settingsDot.classList.toggle('is-empty', unreadCount === 0);
        }

        if (!drawerList) return;
        if (!currentFeed.length) {
            drawerList.innerHTML = '<div style="padding:14px;font-size:0.8rem;color:#6b7280;">No notifications yet.</div>';
            return;
        }

        drawerList.innerHTML = '';
        for (const item of currentFeed) {
            const nid = String(item.notif_id || '');
            const isUnread = !readIds.has(nid);
            const row = document.createElement('div');
            row.className = 'bv-feed-item' + (isUnread ? ' is-unread' : '');
            row.dataset.notifId = nid;

            row.innerHTML = `
                <span class="bv-feed-dot" title="Unread"></span>
                <div class="bv-feed-content">
                    <div class="bv-feed-tag">${esc(item.tag)}</div>
                    <div class="bv-feed-title">${esc(item.title)}</div>
                    <div class="bv-feed-body">${esc(item.body)}</div>
                    ${item.href ? `<a href="${esc(item.href)}" class="bv-feed-link">${esc(item.linkText || 'Open')}</a>` : ''}
                </div>
            `;

            row.addEventListener('click', function () {
                markAsRead(nid);
            });

            drawerList.appendChild(row);
        }
    }

    function openNotifDrawer(e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        if (settingsMenu) settingsMenu.classList.remove('open');
        if (settingsBtn) settingsBtn.setAttribute('aria-expanded', 'false');
        if (drawer) {
            drawer.classList.toggle('is-open');
            renderFeed();
        }
    }

    if (menuNotifBtn) {
        menuNotifBtn.addEventListener('click', openNotifDrawer);
        menuNotifBtn.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                openNotifDrawer(e);
            }
        });
    }

    if (drawer) {
        drawer.addEventListener('click', function (e) {
            e.stopPropagation();
        });
    }

    document.addEventListener('click', function (e) {
        if (drawer && !drawer.contains(e.target) && (!menuNotifBtn || !menuNotifBtn.contains(e.target))) {
            drawer.classList.remove('is-open');
        }
    });

    if (markAllBtn) {
        markAllBtn.addEventListener('click', function () {
            for (const item of currentFeed) {
                if (item.notif_id) readIds.add(String(item.notif_id));
            }
            saveReadIds();
            renderFeed();
        });
    }

    function pushPopup({ notifId = '', tag, title, body, href = '', linkText = 'View', variant = '' }) {
        if (!stack) return;
        const card = document.createElement('div');
        card.className = 'bv-notif-popup' + (variant ? ' ' + variant : '');
        card.innerHTML = `
            <div class="bv-notif-top">
                <span class="bv-notif-tag">${esc(tag)}</span>
                <button type="button" class="bv-notif-close" aria-label="Close">&times;</button>
            </div>
            <div class="bv-notif-title">${esc(title)}</div>
            <div class="bv-notif-body">${esc(body)}</div>
            ${href ? `<a href="${esc(href)}" class="bv-notif-link">${esc(linkText)}</a>` : ''}
        `;

        function dismissCard() {
            if (!card.parentNode || card.classList.contains('is-hiding')) return;
            card.classList.add('is-hiding');
            setTimeout(() => {
                if (card.parentNode) card.remove();
            }, 260);
        }

        const btn = card.querySelector('.bv-notif-close');
        if (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                dismissCard();
            });
        }

        card.addEventListener('click', function () {
            if (notifId) markAsRead(notifId);
        });

        stack.prepend(card);
        setTimeout(dismissCard, 3000);
    }

    async function pollAdmin() {
        try {
            const params = new URLSearchParams({
                since_res_id: String(lastResId),
                since_rating_id: String(lastRatingId),
                since_req_id: String(lastReqId)
            });
            const res = await fetch('../api/admin_notif.php?' + params.toString(), { cache: 'no-store' });
            if (!res.ok) return;
            const data = await res.json();
            if (!data || !data.ok) return;

            if (Array.isArray(data.recent_feed)) {
                currentFeed = data.recent_feed;
                renderFeed();
            }

            const isBaseline = (lastResId === 0 && lastRatingId === 0 && lastReqId === 0);
            lastResId = Math.max(lastResId, parseInt(data.latest_res_id || 0, 10) || 0);
            lastRatingId = Math.max(lastRatingId, parseInt(data.latest_rating_id || 0, 10) || 0);
            lastReqId = Math.max(lastReqId, parseInt(data.latest_req_id || 0, 10) || 0);

            sessionStorage.setItem(KEY_RES, String(lastResId));
            sessionStorage.setItem(KEY_RAT, String(lastRatingId));
            sessionStorage.setItem(KEY_REQ, String(lastReqId));

            if (isBaseline) return;

            for (const r of (data.new_reservations || [])) {
                const code = r.reservation_code || ('RES #' + r.id);
                pushPopup({
                    notifId: 'res_' + r.id,
                    tag: 'New Reservation',
                    title: `${code} • ${r.customer_name || 'Guest'}`,
                    body: `${r.guest_count || 1} guests • ${r.reservation_date || ''} (${r.slot_start || ''})`,
                    href: r.reservation_code ? `reservations.php?code=${encodeURIComponent(r.reservation_code)}` : 'reservations.php',
                    linkText: 'Inspect Booking'
                });
            }

            for (const c of (data.new_cancellations || [])) {
                const code = c.reservation_code || ('RES #' + c.id);
                pushPopup({
                    notifId: 'cancel_' + c.id,
                    tag: 'Cancelled Booking',
                    title: `${code} • ${c.customer_name || 'Guest'}`,
                    body: `Cancelled reservation on ${c.reservation_date || ''} (${c.slot_start || ''})`,
                    variant: 'alert-danger'
                });
            }

            for (const rt of (data.new_ratings || [])) {
                const stars = parseInt(rt.rating_stars || 5, 10) || 5;
                pushPopup({
                    notifId: 'rat_' + rt.rating_id,
                    tag: 'New Rating',
                    title: `${rt.reservation_code || 'Booking'} • ${stars}/5 Stars`,
                    body: rt.comment_text || 'Guest submitted a rating.',
                    variant: 'alert-info'
                });
            }

            for (const req of (data.new_account_requests || [])) {
                pushPopup({
                    notifId: 'req_' + req.id,
                    tag: 'Account Request',
                    title: req.label || 'New Account Request',
                    body: 'A new user account request is awaiting approval.',
                    variant: 'alert-info'
                });
            }

            for (const st of (data.low_stock_items || [])) {
                const nid = 'stock_' + st.id + '_' + st.stock_qty;
                if (!shownLowStock[nid]) {
                    shownLowStock[nid] = true;
                    sessionStorage.setItem(KEY_STOCK_SHOWN, JSON.stringify(shownLowStock));
                    pushPopup({
                        notifId: nid,
                        tag: 'Low Ingredient Stock',
                        title: `${st.name} (${st.stock_qty} ${st.unit || 'servings'})`,
                        body: 'Ingredient stock is at or below reorder threshold.',
                        variant: 'alert-danger'
                    });
                }
            }
        } catch (e) {
            // Silent retry
        }
    }

    pollAdmin();
    setInterval(pollAdmin, 5000);
});
</script>

</body>
</html>