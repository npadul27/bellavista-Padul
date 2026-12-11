<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';

function bv_notif_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE '{$table}'");
        return ($stmt && $stmt->rowCount() > 0);
    } catch (Throwable $e) {
        return false;
    }
}

function bv_notif_columns(PDO $pdo, string $table): array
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

try {
    $sinceResId = isset($_GET['since_res_id']) ? max(0, (int)$_GET['since_res_id']) : 0;
    $sinceRatingId = isset($_GET['since_rating_id']) ? max(0, (int)$_GET['since_rating_id']) : 0;
    $sinceReqId = isset($_GET['since_req_id']) ? max(0, (int)$_GET['since_req_id']) : 0;

    $latestResId = 0;
    $latestRatingId = 0;
    $latestReqId = 0;

    $newReservations = [];
    $newCancellations = [];
    $lowStockItems = [];
    $newRatings = [];
    $newAccountRequests = [];
    $recentFeed = [];

    // 1. Reservations (New + Cancelled + Recent Feed)
    if (bv_notif_table_exists($pdo, 'reservations')) {
        $rCols = bv_notif_columns($pdo, 'reservations');
        $idCol = in_array('reservation_id', $rCols, true) ? 'reservation_id' : 'id';
        $codeCol = in_array('reservation_code', $rCols, true) ? 'reservation_code' : "''";
        $nameCol = in_array('customer_name', $rCols, true) ? 'customer_name' : "'Guest'";
        $dateCol = in_array('reservation_date', $rCols, true) ? 'reservation_date' : "''";
        $startCol = in_array('slot_start', $rCols, true) ? 'slot_start' : "''";
        $guestsCol = in_array('guest_count', $rCols, true) ? 'guest_count' : '1';
        $statusCol = in_array('status', $rCols, true) ? 'status' : "'Pending'";

        $latestResId = (int)$pdo->query("SELECT COALESCE(MAX(`{$idCol}`), 0) FROM `reservations`")->fetchColumn();

        if ($sinceResId > 0) {
            $stmt = $pdo->prepare("
                SELECT
                    `{$idCol}` AS id,
                    {$codeCol} AS reservation_code,
                    {$nameCol} AS customer_name,
                    {$dateCol} AS reservation_date,
                    {$startCol} AS slot_start,
                    {$guestsCol} AS guest_count,
                    {$statusCol} AS status
                FROM `reservations`
                WHERE `{$idCol}` > :since_id
                ORDER BY `{$idCol}` ASC
                LIMIT 20
            ");
            $stmt->execute([':since_id' => $sinceResId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $st = strtolower(trim((string)($row['status'] ?? '')));
                if ($st === 'cancelled') {
                    $newCancellations[] = $row;
                } else {
                    $newReservations[] = $row;
                }
            }
        }

        $recentStmt = $pdo->query("
            SELECT
                `{$idCol}` AS id,
                {$codeCol} AS reservation_code,
                {$nameCol} AS customer_name,
                {$dateCol} AS reservation_date,
                {$startCol} AS slot_start,
                {$guestsCol} AS guest_count,
                {$statusCol} AS status
            FROM `reservations`
            ORDER BY `{$idCol}` DESC
            LIMIT 12
        ");
        foreach ($recentStmt->fetchAll(PDO::FETCH_ASSOC) as $rRow) {
            $isCancel = strtolower(trim((string)($rRow['status'] ?? ''))) === 'cancelled';
            $code = (string)($rRow['reservation_code'] ?? ('RES #' . $rRow['id']));
            $recentFeed[] = [
                'notif_id' => ($isCancel ? 'cancel_' : 'res_') . (string)$rRow['id'],
                'tag'      => $isCancel ? 'Cancelled Booking' : 'New Reservation',
                'variant'  => $isCancel ? 'alert-danger' : '',
                'title'    => $code . ' • ' . (string)($rRow['customer_name'] ?? 'Guest'),
                'body'     => (string)($rRow['guest_count'] ?? 1) . ' guests • ' . (string)($rRow['reservation_date'] ?? '') . ' (' . (string)($rRow['slot_start'] ?? '') . ')',
                'href'     => $code !== '' ? ('reservations.php?code=' . urlencode($code)) : 'reservations.php',
                'linkText' => 'Inspect Booking',
                'sort_key' => (int)$rRow['id'] * 10,
            ];
        }
    }

    // 2. Low / Depleted Ingredient Stock
    if (bv_notif_table_exists($pdo, 'ingredients')) {
        $iCols = bv_notif_columns($pdo, 'ingredients');
        $iIdCol = in_array('ingredient_id', $iCols, true) ? 'ingredient_id' : 'id';
        $iNameCol = in_array('name', $iCols, true) ? 'name' : 'ingredient_name';
        $stockCol = in_array('stock_qty', $iCols, true) ? 'stock_qty' : 'stock_quantity';
        $reorderCol = in_array('reorder_level', $iCols, true) ? 'reorder_level' : null;
        $unitCol = in_array('unit', $iCols, true) ? 'unit' : "'servings'";

        $cond = $reorderCol
            ? "COALESCE(`{$stockCol}`, 0) <= COALESCE(`{$reorderCol}`, 5)"
            : "COALESCE(`{$stockCol}`, 0) <= 5";

        $stmtLow = $pdo->query("
            SELECT
                `{$iIdCol}` AS id,
                `{$iNameCol}` AS name,
                COALESCE(`{$stockCol}`, 0) AS stock_qty,
                {$unitCol} AS unit
            FROM `ingredients`
            WHERE {$cond}
            ORDER BY `{$stockCol}` ASC
            LIMIT 10
        ");
        $lowStockItems = $stmtLow->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($lowStockItems as $st) {
            $recentFeed[] = [
                'notif_id' => 'stock_' . (string)$st['id'] . '_' . (string)$st['stock_qty'],
                'tag'      => 'Low Ingredient Stock',
                'variant'  => 'alert-danger',
                'title'    => (string)$st['name'] . ' (' . (string)$st['stock_qty'] . ' ' . (string)($st['unit'] ?? 'servings') . ')',
                'body'     => 'Ingredient stock is at or below reorder threshold.',
                'href'     => '',
                'linkText' => '',
                'sort_key' => 50,
            ];
        }
    }

    // 3. New Customer Ratings
    if (bv_notif_table_exists($pdo, 'reservation_ratings')) {
        $latestRatingId = (int)$pdo->query("SELECT COALESCE(MAX(rating_id), 0) FROM `reservation_ratings`")->fetchColumn();
        if ($sinceRatingId > 0) {
            $stmtRat = $pdo->prepare("
                SELECT rating_id, reservation_id, reservation_code, rating_stars, comment_text
                FROM `reservation_ratings`
                WHERE rating_id > :since_rating
                ORDER BY rating_id ASC
                LIMIT 15
            ");
            $stmtRat->execute([':since_rating' => $sinceRatingId]);
            $newRatings = $stmtRat->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $recRatStmt = $pdo->query("
            SELECT rating_id, reservation_id, reservation_code, rating_stars, comment_text
            FROM `reservation_ratings`
            ORDER BY rating_id DESC
            LIMIT 8
        ");
        foreach ($recRatStmt->fetchAll(PDO::FETCH_ASSOC) as $rt) {
            $code = (string)($rt['reservation_code'] ?? 'Booking');
            $stars = (int)($rt['rating_stars'] ?? 5);
            $recentFeed[] = [
                'notif_id' => 'rat_' . (string)$rt['rating_id'],
                'tag'      => 'New Rating',
                'variant'  => 'alert-info',
                'title'    => $code . ' • ' . $stars . '/5 Stars',
                'body'     => (string)($rt['comment_text'] ?: 'Guest submitted a rating.'),
                'href'     => ($code !== '' && $code !== 'Booking') ? ('reservations.php?code=' . urlencode($code)) : 'reservations.php',
                'linkText' => 'View Booking',
                'sort_key' => (int)$rt['rating_id'] * 8,
            ];
        }
    }

    // 4. New Account Requests (if table exists)
    if (bv_notif_table_exists($pdo, 'account_requests')) {
        $arCols = bv_notif_columns($pdo, 'account_requests');
        $arIdCol = in_array('request_id', $arCols, true) ? 'request_id' : (in_array('id', $arCols, true) ? 'id' : null);
        if ($arIdCol !== null) {
            $latestReqId = (int)$pdo->query("SELECT COALESCE(MAX(`{$arIdCol}`), 0) FROM `account_requests`")->fetchColumn();
            if ($sinceReqId > 0) {
                $stmtReq = $pdo->prepare("SELECT * FROM `account_requests` WHERE `{$arIdCol}` > :since_req ORDER BY `{$arIdCol}` ASC LIMIT 15");
                $stmtReq->execute([':since_req' => $sinceReqId]);
                $rowsReq = $stmtReq->fetchAll(PDO::FETCH_ASSOC) ?: [];
                foreach ($rowsReq as $rq) {
                    $newAccountRequests[] = [
                        'id'    => (int)($rq[$arIdCol] ?? 0),
                        'label' => (string)($rq['full_name'] ?? $rq['username'] ?? $rq['email'] ?? 'New User Request'),
                    ];
                }
            }

            $recReqStmt = $pdo->query("SELECT * FROM `account_requests` ORDER BY `{$arIdCol}` DESC LIMIT 8");
            foreach ($recReqStmt->fetchAll(PDO::FETCH_ASSOC) as $rq) {
                $label = (string)($rq['full_name'] ?? $rq['username'] ?? $rq['email'] ?? 'New User Request');
                $recentFeed[] = [
                    'notif_id' => 'req_' . (string)($rq[$arIdCol] ?? 0),
                    'tag'      => 'Account Request',
                    'variant'  => 'alert-info',
                    'title'    => $label,
                    'body'     => 'Account request record.',
                    'href'     => 'account_requests.php',
                    'linkText' => 'Review Request',
                    'sort_key' => ((int)($rq[$arIdCol] ?? 0)) * 7,
                ];
            }
        }
    }

    usort($recentFeed, static function ($a, $b) {
        return ($b['sort_key'] ?? 0) <=> ($a['sort_key'] ?? 0);
    });
    $recentFeed = array_slice($recentFeed, 0, 20);

    echo json_encode([
        'ok'                   => true,
        'latest_res_id'        => $latestResId,
        'latest_rating_id'     => $latestRatingId,
        'latest_req_id'        => $latestReqId,
        'new_reservations'     => $newReservations,
        'new_cancellations'    => $newCancellations,
        'low_stock_items'      => $lowStockItems,
        'new_ratings'          => $newRatings,
        'new_account_requests' => $newAccountRequests,
        'recent_feed'          => $recentFeed,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok'      => false,
        'message' => 'Unable to fetch admin notifications.',
    ]);
}