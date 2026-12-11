<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/db.php';
if (file_exists(__DIR__ . '/config/unique_features.php')) {
    require_once __DIR__ . '/config/unique_features.php';
}

function bv_track_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table));
        return ($stmt && $stmt->rowCount() > 0);
    } catch (PDOException $e) {
        return false;
    }
}

function bv_track_columns(PDO $pdo, string $table): array
{
    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['Field'])) {
                $cols[] = (string)$row['Field'];
            }
        }
    } catch (PDOException $e) {
        // Ignore
    }
    return $cols;
}

function bv_resolve_logged_in_identity(PDO $pdo): array
{
    $email = '';
    $userId = 0;
    $username = '';

    if (!empty($_SESSION['bv_customer']) && is_array($_SESSION['bv_customer'])) {
        $c = $_SESSION['bv_customer'];
        if (!empty($c['email']) && is_string($c['email'])) {
            $email = trim($c['email']);
        }
        if (!empty($c['id']) && is_numeric($c['id']) && (int)$c['id'] > 0) {
            $userId = (int)$c['id'];
        }
        if (!empty($c['name']) && is_string($c['name'])) {
            $username = trim($c['name']);
        }
    }

    foreach ($_SESSION as $val) {
        if (!is_array($val)) {
            continue;
        }
        if ($email === '' && !empty($val['email']) && is_string($val['email'])) {
            $email = trim($val['email']);
        }
        if ($userId === 0) {
            foreach (['user_id', 'customer_id', 'id'] as $idK) {
                if (!empty($val[$idK]) && is_numeric($val[$idK]) && (int)$val[$idK] > 0) {
                    $userId = (int)$val[$idK];
                    break;
                }
            }
        }
        if ($username === '') {
            foreach (['username', 'user_name', 'name', 'full_name'] as $uK) {
                if (!empty($val[$uK]) && is_string($val[$uK])) {
                    $username = trim($val[$uK]);
                    break;
                }
            }
        }
    }

    if ($email === '') {
        foreach (['user_email', 'customer_email', 'email', 'bv_last_customer_email'] as $eK) {
            if (!empty($_SESSION[$eK]) && is_string($_SESSION[$eK]) && filter_var(trim($_SESSION[$eK]), FILTER_VALIDATE_EMAIL)) {
                $email = trim($_SESSION[$eK]);
                break;
            }
        }
    }
    if ($userId === 0) {
        foreach (['user_id', 'customer_id', 'uid', 'id'] as $idK) {
            if (!empty($_SESSION[$idK]) && is_numeric($_SESSION[$idK]) && (int)$_SESSION[$idK] > 0) {
                $userId = (int)$_SESSION[$idK];
                break;
            }
        }
    }
    if ($username === '') {
        foreach (['username', 'user_name', 'customer_name', 'name'] as $uK) {
            if (!empty($_SESSION[$uK]) && is_string($_SESSION[$uK])) {
                $username = trim($_SESSION[$uK]);
                break;
            }
        }
    }

    if ($email === '' && bv_track_table_exists($pdo, 'users')) {
        $uCols = bv_track_columns($pdo, 'users');
        $emailCol = in_array('email', $uCols, true) ? 'email' : (in_array('user_email', $uCols, true) ? 'user_email' : '');
        $idCol = in_array('user_id', $uCols, true) ? 'user_id' : (in_array('id', $uCols, true) ? 'id' : '');
        $userCol = in_array('username', $uCols, true) ? 'username' : (in_array('full_name', $uCols, true) ? 'full_name' : (in_array('name', $uCols, true) ? 'name' : ''));

        if ($emailCol !== '') {
            try {
                if ($userId > 0 && $idCol !== '') {
                    $stmt = $pdo->prepare("SELECT `{$emailCol}` FROM `users` WHERE `{$idCol}` = :uid LIMIT 1");
                    $stmt->execute([':uid' => $userId]);
                    $found = $stmt->fetchColumn();
                    if (is_string($found) && trim($found) !== '') {
                        $email = trim($found);
                    }
                }
                if ($email === '' && $username !== '' && $userCol !== '') {
                    $stmt = $pdo->prepare("SELECT `{$emailCol}` FROM `users` WHERE LOWER(`{$userCol}`) = LOWER(:uname) LIMIT 1");
                    $stmt->execute([':uname' => $username]);
                    $found = $stmt->fetchColumn();
                    if (is_string($found) && trim($found) !== '') {
                        $email = trim($found);
                    }
                }
            } catch (Throwable $e) {
                // Ignore
            }
        }
    }

    return [
        'email'    => $email,
        'user_id'  => $userId,
        'username' => $username,
    ];
}

$identity = bv_resolve_logged_in_identity($pdo);
$sessionEmail = $identity['email'];
$sessionUserId = $identity['user_id'];
$sessionUsername = $identity['username'];

$reservationCode = strtoupper(trim((string)($_GET['code'] ?? $_POST['reservation_code'] ?? '')));
$customerEmail = trim((string)($_GET['email'] ?? $_POST['email'] ?? $sessionEmail));
$openReceipt = (
    isset($_GET['receipt']) && in_array(strtolower((string)$_GET['receipt']), ['1', 'true', 'open'], true)
) || (
    ($_POST['action'] ?? '') === 'cancel_reservation'
    || ($_POST['action'] ?? '') === 'submit_rating'
);

$searched = false;
$errorMessage = '';
$successMessage = '';
$userReservations = [];
$selectedReservation = null;
$preorderRows = [];
$billSplitInfo = null;
$ambienceZones = [];
$receiptData = null;
$existingRating = null;

function bv_track_parse_payment_details(array $row): array
{
    $allNotesParts = [];
    foreach (['special_requests', 'notes', 'remarks', 'admin_notes', 'payment_notes', 'cancellation_note'] as $col) {
        if (!empty($row[$col])) {
            $allNotesParts[] = (string)$row[$col];
        }
    }
    $notes = implode(' | ', $allNotesParts);
    $notesPlain = html_entity_decode($notes, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $dpAmount = isset($row['downpayment_amount']) && is_numeric($row['downpayment_amount']) ? (float)$row['downpayment_amount'] : null;
    $resFee = isset($row['reservation_fee']) && is_numeric($row['reservation_fee'])
        ? (float)$row['reservation_fee']
        : (isset($row['consumable_credit']) && is_numeric($row['consumable_credit']) ? (float)$row['consumable_credit'] : null);
    $secDeposit = isset($row['security_deposit']) && is_numeric($row['security_deposit']) ? (float)$row['security_deposit'] : null;
    $qrRef = trim((string)($row['payment_reference'] ?? ''));

    if ($dpAmount === null && preg_match('/Total Downpayment:\s*(?:₱|&#8369;)?\s*([\d,]+(?:\.\d{1,2})?)/iu', $notesPlain, $m)) {
        $dpAmount = (float)str_replace(',', '', $m[1]);
    }
    if ($resFee === null && preg_match('/Res Fee:\s*(?:₱|&#8369;)?\s*([\d,]+(?:\.\d{1,2})?)/iu', $notesPlain, $m)) {
        $resFee = (float)str_replace(',', '', $m[1]);
    }
    if ($secDeposit === null && preg_match('/Sec Deposit:\s*(?:₱|&#8369;)?\s*([\d,]+(?:\.\d{1,2})?)/iu', $notesPlain, $m)) {
        $secDeposit = (float)str_replace(',', '', $m[1]);
    }
    if ($qrRef === '' && preg_match('/\(Ref:\s*([^)]+)\)/iu', $notesPlain, $m)) {
        $qrRef = trim($m[1]);
    }

    $payStatusVal = strtolower(trim((string)($row['payment_status'] ?? '')));
    $colPaid = in_array($payStatusVal, ['paid', 'dp paid', 'verified', 'completed'], true);
    $notePaid = (stripos($notesPlain, '[DP PAID') !== false);
    $confirmedWithFee = (strtolower(trim((string)($row['status'] ?? ''))) === 'confirmed')
        && (($resFee !== null && $resFee > 0) || ($dpAmount !== null && $dpAmount > 0));
    $isPaid = ($colPaid || $notePaid || $confirmedWithFee || ($dpAmount !== null && $dpAmount <= 0.0));

    $depositStatus = 'Held';
    if (isset($row['deposit_status']) && trim((string)$row['deposit_status']) !== '') {
        $depositStatus = trim((string)$row['deposit_status']);
    } elseif (stripos($notesPlain, '[DEPOSIT REFUNDED') !== false) {
        $depositStatus = 'Refunded';
    } elseif (stripos($notesPlain, '[DEPOSIT FORFEITED') !== false) {
        $depositStatus = 'Forfeited';
    }

    return [
        'dp_amount'      => $dpAmount,
        'res_fee'        => $resFee,
        'sec_deposit'    => $secDeposit,
        'qr_ref'         => $qrRef,
        'is_paid'        => $isPaid,
        'deposit_status' => $depositStatus,
        'has_any'        => ($dpAmount !== null || $resFee !== null || $secDeposit !== null || $qrRef !== ''),
    ];
}

function bv_parse_reservation_start(?string $resDate, ?string $slotStart): ?DateTime
{
    $dateStr = trim((string)$resDate);
    if ($dateStr === '') {
        return null;
    }

    $timeStr = trim((string)$slotStart);
    if ($timeStr === '') {
        $timeStr = '10:00:00';
    } elseif (preg_match('/^\d{2}:\d{2}$/', $timeStr)) {
        $timeStr .= ':00';
    }

    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $dateStr . ' ' . $timeStr);
    if ($dt instanceof DateTime) {
        return $dt;
    }

    $dtDateOnly = DateTime::createFromFormat('Y-m-d', $dateStr);
    if ($dtDateOnly instanceof DateTime) {
        $dtDateOnly->setTime(10, 0, 0);
        return $dtDateOnly;
    }

    return null;
}

function bv_evaluate_24h_cancellation(?string $resDate, ?string $slotStart): array
{
    $startDt = bv_parse_reservation_start($resDate, $slotStart);
    if (!$startDt) {
        return [
            'allowed' => false,
            'reason' => 'Unable to verify reservation schedule for the 24-hour cancellation rule.',
        ];
    }

    $nowDt = new DateTime('now');
    $secondsUntilStart = $startDt->getTimestamp() - $nowDt->getTimestamp();
    $minSeconds = 24 * 3600;

    if ($secondsUntilStart < $minSeconds) {
        if ($secondsUntilStart <= 0) {
            return [
                'allowed' => false,
                'reason' => 'Online cancellation is closed because the reservation time has already started or passed.',
            ];
        }

        $hoursLeft = floor($secondsUntilStart / 3600);
        $minsLeft = floor(($secondsUntilStart % 3600) / 60);
        return [
            'allowed' => false,
            'reason' => "Online cancellation requires at least 24 hours notice ({$hoursLeft}h {$minsLeft}m remaining until your reservation). Please contact Bella Vista Dining directly for urgent changes.",
        ];
    }

    return [
        'allowed' => true,
        'reason' => '',
    ];
}

function fetchReservationRecords(PDO $pdo, string $code, string $email, int $userId = 0, string $customerName = '', int $limit = 50): array
{
    if (!bv_track_table_exists($pdo, 'reservations')) {
        return [];
    }

    $rCols = bv_track_columns($pdo, 'reservations');
    $hasTables = bv_track_table_exists($pdo, 'tables');
    $tCols = $hasTables ? bv_track_columns($pdo, 'tables') : [];

    $tableJoin = '';
    $tableSelect = ", NULL AS table_code, NULL AS table_category";
    if ($hasTables && in_array('table_id', $rCols, true) && in_array('table_id', $tCols, true)) {
        $tableJoin = " LEFT JOIN tables t ON r.table_id = t.table_id ";
        $tCodeCol = in_array('table_code', $tCols, true) ? 't.table_code' : 'NULL';
        $tCatCol = in_array('category', $tCols, true) ? 't.category' : 'NULL';
        $tableSelect = ", {$tCodeCol} AS table_code, {$tCatCol} AS table_category";
    }

    $sql = "SELECT r.* {$tableSelect} FROM reservations r {$tableJoin} WHERE 1=1";
    $params = [];

    if ($code !== '' && in_array('reservation_code', $rCols, true)) {
        $sql .= " AND UPPER(r.reservation_code) = :code";
        $params[':code'] = $code;
    }

    $identityParts = [];
    if ($email !== '' && in_array('customer_email', $rCols, true)) {
        $identityParts[] = "LOWER(r.customer_email) = LOWER(:email)";
        $params[':email'] = $email;
    }
    if ($userId > 0 && in_array('user_id', $rCols, true)) {
        $identityParts[] = "r.user_id = :uid";
        $params[':uid'] = $userId;
    }
    if ($email === '' && $userId === 0 && $customerName !== '' && in_array('customer_name', $rCols, true)) {
        $identityParts[] = "LOWER(r.customer_name) = LOWER(:cname)";
        $params[':cname'] = $customerName;
    }
    if (!empty($identityParts)) {
        $sql .= " AND (" . implode(' OR ', $identityParts) . ")";
    }

    $orderCol = in_array('reservation_id', $rCols, true) ? 'r.reservation_id' : (in_array('id', $rCols, true) ? 'r.id' : '1');
    $sql .= " ORDER BY {$orderCol} DESC LIMIT " . max(1, (int)$limit);

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}

function bv_collect_user_own_reservations(PDO $pdo, string $sessionEmail, int $sessionUserId = 0, string $sessionUsername = ''): array
{
    $collected = [];
    $seenCodes = [];

    $sessionRecords = [];
    if (!empty($_SESSION['bv_reservation_records']) && is_array($_SESSION['bv_reservation_records'])) {
        foreach (array_reverse($_SESSION['bv_reservation_records']) as $sRec) {
            if (is_array($sRec)) {
                $sessionRecords[] = $sRec;
            }
        }
    }
    if (!empty($_SESSION['bv_last_reservation']) && is_array($_SESSION['bv_last_reservation'])) {
        array_unshift($sessionRecords, $_SESSION['bv_last_reservation']);
    }

    foreach ($sessionRecords as $sRec) {
        $cKey = strtoupper(trim((string)($sRec['reservation_code'] ?? '')));
        if ($cKey === '' || isset($seenCodes[$cKey])) {
            continue;
        }
        $recEmail = trim((string)($sRec['customer_email'] ?? ''));

        $fromDb = fetchReservationRecords($pdo, $cKey, '', 0, '', 1);
        if (!empty($fromDb[0])) {
            $seenCodes[$cKey] = true;
            $collected[] = $fromDb[0];
        } else {
            $seenCodes[$cKey] = true;
            $collected[] = [
                'reservation_id'    => (int)($sRec['reservation_id'] ?? 0),
                'reservation_code'  => $cKey,
                'customer_name'     => (string)($sRec['customer_name'] ?? 'Guest'),
                'customer_email'    => $recEmail,
                'customer_phone'    => (string)($sRec['customer_phone'] ?? ''),
                'reservation_date'  => (string)($sRec['reservation_date'] ?? ''),
                'slot_start'        => (string)($sRec['slot_start'] ?? ''),
                'slot_end'          => (string)($sRec['slot_end'] ?? ''),
                'guest_count'       => (int)($sRec['guest_count'] ?? 1),
                'table_code'        => !empty($sRec['table_id']) ? ('Table #' . (int)$sRec['table_id']) : 'TBA',
                'table_category'    => '',
                'status'            => (string)($sRec['status'] ?? 'Pending'),
                'consumable_credit' => (float)($sRec['fees']['reservation_fee'] ?? 0),
                'reservation_fee'   => (float)($sRec['fees']['reservation_fee'] ?? 0),
                'security_deposit'  => (float)($sRec['fees']['security_deposit'] ?? 0),
                'downpayment_amount'=> (float)($sRec['fees']['total_downpayment'] ?? 0),
                'payment_reference' => (string)($sRec['payment_ref'] ?? ''),
                'special_requests'  => (string)($sRec['notes'] ?? ''),
            ];
        }
    }

    if ($sessionEmail !== '' || $sessionUserId > 0 || $sessionUsername !== '') {
        $dbRows = fetchReservationRecords($pdo, '', $sessionEmail, $sessionUserId, $sessionUsername, 50);
        foreach ($dbRows as $r) {
            $cKey = strtoupper(trim((string)($r['reservation_code'] ?? '')));
            if ($cKey !== '' && !isset($seenCodes[$cKey])) {
                $seenCodes[$cKey] = true;
                $collected[] = $r;
            }
        }
    }

    return $collected;
}

function bv_build_fallback_receipt(array $reservation, array $preorderRows): array
{
    $items = [];
    $subtotal = 0.0;
    foreach ($preorderRows as $pRow) {
        $qty = max(1, (int)($pRow['quantity'] ?? 1));
        $lineTotal = (float)($pRow['line_total'] ?? ($qty * (float)($pRow['unit_price'] ?? 0)));
        $subtotal += $lineTotal;
        $items[] = [
            'item_name'  => (string)($pRow['item_name'] ?? 'Dish'),
            'quantity'   => $qty,
            'line_total' => $lineTotal,
        ];
    }

    $payInfo = bv_track_parse_payment_details($reservation);
    $credit = max(0.0, (float)($payInfo['res_fee'] ?? ($reservation['consumable_credit'] ?? 0)));
    $netBalance = max(0.0, round($subtotal - $credit, 2));
    $code = (string)($reservation['reservation_code'] ?? 'RES');

    return [
        'receipt_no'     => 'RCPT-' . $code,
        'items'          => $items,
        'preorder_total' => round($subtotal, 2),
        'credit'         => round($credit, 2),
        'net_balance'    => $netBalance,
    ];
}

function fetchBillSplitForReservation(PDO $pdo, int $reservationId): ?array
{
    if ($reservationId <= 0 || !bv_track_table_exists($pdo, 'bill_splits')) {
        return null;
    }

    try {
        $bsCols = bv_track_columns($pdo, 'bill_splits');
        $whereParts = [];
        $params = [];

        if (in_array('reservation_id', $bsCols, true)) {
            $whereParts[] = "reservation_id = :rid";
            $params[':rid'] = $reservationId;
        }

        if (in_array('order_id', $bsCols, true) && bv_track_table_exists($pdo, 'orders')) {
            $oCols = bv_track_columns($pdo, 'orders');
            if (in_array('reservation_id', $oCols, true)) {
                $whereParts[] = "order_id IN (SELECT order_id FROM orders WHERE reservation_id = :rid_ord)";
                $params[':rid_ord'] = $reservationId;
            }
        }

        if (empty($whereParts)) {
            return null;
        }

        $sql = "SELECT * FROM bill_splits WHERE (" . implode(' OR ', $whereParts) . ") ORDER BY 1 DESC LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $details = [];
        if (!empty($row['split_details'])) {
            $decoded = json_decode((string)$row['split_details'], true);
            if (is_array($decoded)) {
                $details = $decoded;
            }
        }

        return [
            'mode' => (string)($row['split_mode'] ?? $row['mode'] ?? ($details['mode'] ?? 'even')),
            'guests' => (int)($row['guest_count'] ?? ($details['guests'] ?? 2)),
            'total_amount' => (float)($row['total_amount'] ?? 0),
            'even_share' => isset($details['even_share']) ? (float)$details['even_share'] : null,
            'selected_total' => isset($details['selected_total']) ? (float)$details['selected_total'] : null,
            'custom_shares' => isset($details['custom_shares']) && is_array($details['custom_shares']) ? $details['custom_shares'] : [],
        ];
    } catch (PDOException $e) {
        return null;
    }
}

try {
    if (function_exists('bv_ensure_unique_feature_tables')) {
        bv_ensure_unique_feature_tables($pdo);
    }
    if (bv_track_table_exists($pdo, 'ambience_settings')) {
        $ambienceZones = $pdo->query("SELECT * FROM ambience_settings ORDER BY setting_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    // Non-fatal
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_reservation') {
    $searched = true;
    $openReceipt = true;
    $targetId = (int)($_POST['reservation_id'] ?? 0);

    try {
        $pdo->beginTransaction();

        $checkStmt = $pdo->prepare("
            SELECT reservation_id, reservation_code, customer_email, reservation_date, slot_start, status
            FROM reservations
            WHERE reservation_id = :rid
            LIMIT 1
            FOR UPDATE
        ");
        $checkStmt->execute([':rid' => $targetId]);
        $current = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$current) {
            $pdo->rollBack();
            $errorMessage = 'Reservation record could not be found.';
        } else {
            if ($reservationCode === '') {
                $reservationCode = strtoupper(trim((string)($current['reservation_code'] ?? '')));
            }
            if ($customerEmail === '') {
                $customerEmail = trim((string)($current['customer_email'] ?? ''));
            }

            $currentStatus = (string)($current['status'] ?? '');
            if (!in_array($currentStatus, ['Pending', 'Confirmed'], true)) {
                $pdo->rollBack();
                $errorMessage = 'This reservation can no longer be cancelled because its status is already "' . htmlspecialchars($currentStatus) . '".';
            } else {
                $ruleCheck = bv_evaluate_24h_cancellation(
                    (string)($current['reservation_date'] ?? ''),
                    (string)($current['slot_start'] ?? '')
                );
                if (!$ruleCheck['allowed']) {
                    $pdo->rollBack();
                    $errorMessage = $ruleCheck['reason'];
                } else {
                    $upd = $pdo->prepare("
                        UPDATE reservations
                        SET status = 'Cancelled'
                        WHERE reservation_id = :rid
                    ");
                    $upd->execute([':rid' => $targetId]);
                    $pdo->commit();
                    $successMessage = 'Reservation ' . htmlspecialchars((string)$current['reservation_code']) . ' has been cancelled.';
                }
            }
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMessage = 'Unable to cancel reservation right now. Please try again.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_rating') {
    $searched = true;
    $openReceipt = true;
    $targetId = (int)($_POST['reservation_id'] ?? 0);
    $targetCode = strtoupper(trim((string)($_POST['reservation_code'] ?? $reservationCode)));
    $stars = (int)($_POST['rating_stars'] ?? 5);
    $comment = trim((string)($_POST['rating_comment'] ?? ''));

    try {
        if ($targetId <= 0) {
            $errorMessage = 'Invalid reservation selected for rating.';
        } elseif (!function_exists('bv_save_reservation_rating')) {
            $errorMessage = 'Rating service is unavailable.';
        } else {
            $saved = bv_save_reservation_rating($pdo, $targetId, $targetCode, $stars, $comment);
            if ($saved) {
                $successMessage = 'Thank you! Your ' . max(1, min(5, $stars)) . '-star rating for ' . htmlspecialchars($targetCode) . ' has been saved.';
            } else {
                $errorMessage = 'Unable to save your rating right now.';
            }
        }
    } catch (Throwable $e) {
        $errorMessage = 'Unable to save your rating right now. Please try again.';
    }
}

try {
    $userReservations = bv_collect_user_own_reservations($pdo, $sessionEmail, $sessionUserId, $sessionUsername);
} catch (Throwable $e) {
    $userReservations = [];
}

if ($openReceipt && $reservationCode !== '') {
    foreach ($userReservations as $uRes) {
        if (strcasecmp((string)($uRes['reservation_code'] ?? ''), $reservationCode) === 0) {
            $selectedReservation = $uRes;
            break;
        }
    }
    if ($selectedReservation === null) {
        $byCode = fetchReservationRecords($pdo, $reservationCode, '', 0, '', 1);
        if (!empty($byCode[0])) {
            $selectedReservation = $byCode[0];
        }
    }
}

if ($selectedReservation) {
    $rid = (int)($selectedReservation['reservation_id'] ?? 0);
    $resCodeKey = (string)($selectedReservation['reservation_code'] ?? '');

    try {
        if ($rid > 0 && bv_track_table_exists($pdo, 'orders') && bv_track_table_exists($pdo, 'order_items')) {
            $oiCols = bv_track_columns($pdo, 'order_items');
            $hasMenuItems = bv_track_table_exists($pdo, 'menu_items');
            $miCols = $hasMenuItems ? bv_track_columns($pdo, 'menu_items') : [];

            $hasSnap = in_array('item_name_snapshot', $oiCols, true);
            $hasMenuFk = in_array('menu_item_id', $oiCols, true);

            $joinSql = '';
            $miNameExpr = 'NULL';
            if ($hasMenuItems && ($hasMenuFk || $hasSnap)) {
                $miIdCol = in_array('menu_item_id', $miCols, true)
                    ? 'menu_item_id'
                    : (in_array('item_id', $miCols, true) ? 'item_id' : (in_array('id', $miCols, true) ? 'id' : ''));
                $miNameCol = in_array('item_name', $miCols, true)
                    ? 'item_name'
                    : (in_array('dish_name', $miCols, true) ? 'dish_name' : (in_array('name', $miCols, true) ? 'name' : ''));

                if ($miIdCol !== '' && $miNameCol !== '') {
                    $fkExpr = $hasMenuFk ? "NULLIF(oi.menu_item_id, 0)" : "NULL";
                    if ($hasSnap) {
                        $fkExpr = "COALESCE({$fkExpr}, CASE WHEN TRIM(oi.item_name_snapshot) REGEXP '^[0-9]+$' THEN CAST(TRIM(oi.item_name_snapshot) AS UNSIGNED) ELSE NULL END)";
                    }
                    $joinSql = " LEFT JOIN menu_items mi ON {$fkExpr} = mi.`{$miIdCol}` ";
                    $miNameExpr = "NULLIF(TRIM(mi.`{$miNameCol}`), '')";
                }
            }

            $snapExpr = 'NULL';
            if ($hasSnap) {
                $snapExpr = "CASE WHEN TRIM(oi.item_name_snapshot) <> '' AND TRIM(oi.item_name_snapshot) NOT REGEXP '^[0-9]+$' THEN TRIM(oi.item_name_snapshot) ELSE NULL END";
            }

            $nameExpr = "COALESCE({$miNameExpr}, {$snapExpr}, 'Dish')";
            $notesSelect = in_array('kitchen_notes', $oiCols, true) ? ", oi.kitchen_notes" : "";

            $itemStmt = $pdo->prepare("
                SELECT
                    {$nameExpr} AS item_name,
                    oi.quantity,
                    oi.unit_price,
                    oi.line_total
                    {$notesSelect}
                FROM order_items oi
                INNER JOIN orders o ON oi.order_id = o.order_id
                {$joinSql}
                WHERE o.reservation_id = :rid
                ORDER BY oi.order_item_id ASC
            ");
            $itemStmt->execute([':rid' => $rid]);
            $preorderRows = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($preorderRows as &$pRow) {
                if (!empty($pRow['kitchen_notes'])) {
                    $pRow['item_name'] .= ' (' . (string)$pRow['kitchen_notes'] . ')';
                }
            }
            unset($pRow);
        } elseif ($rid > 0 && bv_track_table_exists($pdo, 'reservation_items')) {
            $itemStmt = $pdo->prepare("
                SELECT item_name, quantity, unit_price, line_total
                FROM reservation_items
                WHERE reservation_id = :rid
            ");
            $itemStmt->execute([':rid' => $rid]);
            $preorderRows = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        if (empty($preorderRows) && $resCodeKey !== '' && !empty($_SESSION['bv_reservation_records'][$resCodeKey]['preorder_items'])) {
            foreach ($_SESSION['bv_reservation_records'][$resCodeKey]['preorder_items'] as $sItem) {
                $qty = max(1, (int)($sItem['qty'] ?? 1));
                $unit = (float)($sItem['unit_price'] ?? 0);
                $line = (float)($sItem['line_total'] ?? ($qty * $unit));
                $label = (string)($sItem['dish_name'] ?? 'Dish');
                if (!empty($sItem['modifier_label'])) {
                    $label .= ' (' . (string)$sItem['modifier_label'] . ')';
                }
                $preorderRows[] = [
                    'item_name'  => $label,
                    'quantity'   => $qty,
                    'unit_price' => $unit,
                    'line_total' => $line,
                ];
            }
        }

        $billSplitInfo = fetchBillSplitForReservation($pdo, $rid);

        if ($billSplitInfo !== null && (float)($billSplitInfo['total_amount'] ?? 0) <= 0 && !empty($preorderRows)) {
            $calcTotal = 0.0;
            foreach ($preorderRows as $pRow) {
                $calcTotal += (float)($pRow['line_total'] ?? ((int)($pRow['quantity'] ?? 1) * (float)($pRow['unit_price'] ?? 0)));
            }
            $billSplitInfo['total_amount'] = round($calcTotal, 2);
            if (($billSplitInfo['mode'] ?? 'even') === 'even' && (int)($billSplitInfo['guests'] ?? 0) > 0) {
                $billSplitInfo['even_share'] = round($calcTotal / (int)$billSplitInfo['guests'], 2);
            }
        }

        if ($billSplitInfo === null && $resCodeKey !== '' && !empty($_SESSION['bv_reservation_records'][$resCodeKey]['bill_split'])) {
            $sessSplit = $_SESSION['bv_reservation_records'][$resCodeKey]['bill_split'];
            $billSplitInfo = [
                'mode' => (string)($sessSplit['mode'] ?? 'even'),
                'guests' => (int)($sessSplit['guests'] ?? 2),
                'total_amount' => (float)($_SESSION['bv_reservation_records'][$resCodeKey]['preorder_subtotal'] ?? 0),
                'even_share' => isset($sessSplit['even_share']) ? (float)$sessSplit['even_share'] : null,
                'selected_total' => isset($sessSplit['selected_total']) ? (float)$sessSplit['selected_total'] : null,
                'custom_shares' => isset($sessSplit['custom_shares']) && is_array($sessSplit['custom_shares']) ? $sessSplit['custom_shares'] : [],
            ];
        }

        if (function_exists('bv_build_receipt_data')) {
            $receiptData = bv_build_receipt_data($selectedReservation, $preorderRows, $billSplitInfo);
        }
        if (!is_array($receiptData)) {
            $receiptData = bv_build_fallback_receipt($selectedReservation, $preorderRows);
        }

        if ($rid > 0 && function_exists('bv_get_reservation_rating')) {
            $existingRating = bv_get_reservation_rating($pdo, $rid);
        }
    } catch (Throwable $e) {
        $receiptData = bv_build_fallback_receipt($selectedReservation, $preorderRows);
    }
}

function formatSlotTime(string $slotStart, string $slotEnd): string
{
    $startObj = DateTime::createFromFormat('H:i:s', $slotStart) ?: DateTime::createFromFormat('H:i', $slotStart);
    $endObj = DateTime::createFromFormat('H:i:s', $slotEnd) ?: DateTime::createFromFormat('H:i', $slotEnd);
    if ($startObj && $endObj) {
        return $startObj->format('g:i A') . ' - ' . $endObj->format('g:i A');
    }
    return htmlspecialchars($slotStart . ' - ' . $slotEnd);
}

function getStatusStyle(string $status): array
{
    switch ($status) {
        case 'Confirmed':
            return ['bg' => '#ecfdf5', 'fg' => '#065f46', 'border' => '#a7f3d0'];
        case 'Seated':
            return ['bg' => '#eff6ff', 'fg' => '#1e40af', 'border' => '#bfdbfe'];
        case 'Completed':
            return ['bg' => '#f1f5f9', 'fg' => '#334155', 'border' => '#cbd5e1'];
        case 'Cancelled':
        case 'No-show':
        case 'No-Show':
            return ['bg' => '#fef2f2', 'fg' => '#991b1b', 'border' => '#fecaca'];
        case 'Pending':
        default:
            return ['bg' => '#fffbeb', 'fg' => '#92400e', 'border' => '#fde68a'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Track Reservation | Bella Vista Dining</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Playfair+Display:wght@400;500;600;700&display=swap" rel="stylesheet">

    <style>
        :root {
            --bv-bg: #E6EDF5;
            --bv-surface: #ffffff;
            --bv-ink: #2F353F;
            --bv-slate: #5F6B7C;
            --bv-border: #B7C7DA;
            --bv-amber: #E3A857;
        }

        *, *::before, *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background-color: var(--bv-bg);
            color: var(--bv-ink);
            font-family: "Poppins", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            line-height: 1.5;
        }

        .track-page {
            padding: 44px 16px 64px;
            min-height: 100vh;
        }

        .container-narrow {
            max-width: 780px;
            margin: 0 auto;
        }

        .track-header {
            text-align: center;
            margin-bottom: 26px;
        }

        .track-header h1 {
            margin: 0 0 8px;
            font-family: "Playfair Display", Georgia, serif;
            font-size: clamp(1.85rem, 3vw, 2.4rem);
            color: var(--bv-ink);
        }

        .track-header p {
            margin: 0;
            color: var(--bv-slate);
            font-size: 0.95rem;
        }

        .track-card {
            background-color: var(--bv-surface);
            border: 1px solid var(--bv-border);
            border-radius: 14px;
            padding: 24px;
            box-shadow: 0 10px 24px rgba(47, 53, 63, 0.05);
            margin-bottom: 22px;
        }

        .btn-track {
            background-color: var(--bv-slate);
            color: #ffffff;
            border: none;
            padding: 10px 20px;
            border-radius: 8px;
            font-size: 0.9rem;
            font-weight: 600;
            cursor: pointer;
        }

        .btn-track:hover {
            background-color: var(--bv-ink);
        }

        .btn-view-rcpt {
            display: inline-block;
            background-color: var(--bv-amber);
            color: #1f2937;
            border: none;
            padding: 7px 14px;
            border-radius: 8px;
            font-size: 0.82rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .btn-view-rcpt:hover {
            filter: brightness(0.97);
        }

        .btn-close-rcpt {
            display: inline-block;
            background-color: #e2e8f0;
            color: #1e293b;
            border: none;
            padding: 7px 12px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }

        .btn-print-rcpt {
            background-color: var(--bv-amber);
            color: #1f2937;
            border: none;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 0.84rem;
            font-weight: 600;
            cursor: pointer;
        }

        .btn-print-rcpt:hover {
            filter: brightness(0.97);
        }

        .res-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .res-summary-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            padding: 13px 16px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            background-color: #f8fafc;
        }

        .res-summary-meta {
            display: flex;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
        }

        .res-summary-code {
            font-weight: 700;
            font-size: 0.96rem;
            color: var(--bv-ink);
        }

        .res-summary-date {
            font-size: 0.86rem;
            color: var(--bv-slate);
            font-weight: 500;
        }

        .alert-box {
            background-color: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 12px 16px;
            border-radius: 10px;
            font-size: 0.9rem;
            margin-bottom: 18px;
        }

        .success-box {
            background-color: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
            padding: 12px 16px;
            border-radius: 10px;
            font-size: 0.9rem;
            font-weight: 500;
            margin-bottom: 18px;
        }

        .result-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            padding-bottom: 14px;
            border-bottom: 1px solid #e2e8f0;
            margin-bottom: 16px;
        }

        .res-code {
            margin: 0;
            font-size: 1.2rem;
            font-weight: 700;
            color: var(--bv-ink);
        }

        .status-badge {
            padding: 4px 11px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
            border: 1px solid transparent;
        }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 14px;
            margin-bottom: 16px;
        }

        .detail-item small {
            display: block;
            font-size: 0.76rem;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: var(--bv-slate);
        }

        .detail-item strong {
            font-size: 0.95rem;
            color: var(--bv-ink);
        }

        .items-box {
            background-color: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 14px 16px;
            margin-top: 12px;
        }

        .items-box h4 {
            margin: 0 0 8px;
            font-size: 0.95rem;
        }

        .items-box ul {
            margin: 0;
            padding-left: 18px;
            font-size: 0.88rem;
        }

        .receipt-box {
            background-color: #ffffff;
            border: 1px dashed #94a3b8;
            border-radius: 12px;
            padding: 16px 18px;
            margin-top: 14px;
        }

        .receipt-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }

        .receipt-line {
            display: flex;
            justify-content: space-between;
            font-size: 0.86rem;
            padding: 3px 0;
        }

        .receipt-total {
            border-top: 1px solid #cbd5e1;
            margin-top: 8px;
            padding-top: 8px;
            font-weight: 700;
            font-size: 0.94rem;
        }

        .rating-box {
            background-color: #fffbeb;
            border: 1px solid #fde68a;
            border-radius: 12px;
            padding: 16px 18px;
            margin-top: 14px;
        }

        .rating-box select,
        .rating-box textarea {
            width: 100%;
            padding: 9px 11px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 0.88rem;
            font-family: inherit;
            background: #ffffff;
        }

        .cancel-panel {
            margin-top: 18px;
            padding-top: 16px;
            border-top: 1px solid #e2e8f0;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .cancel-policy-note {
            margin: 0;
            font-size: 0.82rem;
            color: var(--bv-slate);
            max-width: 470px;
        }

        .cancel-locked-note {
            margin: 0;
            font-size: 0.82rem;
            font-weight: 600;
            color: #991b1b;
            background-color: #fef2f2;
            border: 1px solid #fecaca;
            border-radius: 8px;
            padding: 8px 12px;
        }

        .btn-cancel-res {
            background-color: #dc2626;
            color: #ffffff;
            border: none;
            padding: 9px 16px;
            border-radius: 8px;
            font-size: 0.86rem;
            font-weight: 600;
            cursor: pointer;
        }

        .btn-cancel-res:hover {
            background-color: #b91c1c;
        }

        @media print {
            *, *::before, *::after {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            body {
                background: #ffffff;
            }
            header.navbar,
            footer.footer,
            .no-print {
                display: none !important;
            }
            .track-page {
                padding: 0;
            }
            .track-card {
                box-shadow: none;
                border: 1px solid #cbd5e1;
            }
        }

        .nav-links a:hover,
        .nav-links a.active {
            color: #E3A857;
            font-weight: 600;
        }

        .nav-links a.bv-logout-btn {
            color: #dc2626 !important;
            font-weight: 600;
        }
        .nav-links a.bv-logout-btn:hover {
            color: #991b1b !important;
        }
    </style>
</head>
<body>

<header class="navbar">
    <div class="container navbar-content">
        <a href="index.php" class="logo">
            BELLA <span>VISTA</span>
        </a>
        <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
            <nav class="nav-links">
                <a href="index.php">Home</a>
                <a href="menu.php">Menu</a>
                <a href="reserve.php">Reserve</a>
                <a href="track.php" class="active">Track</a>
                <a href="logout.php" class="bv-logout-btn">Logout</a>
            </nav>
            <?php
            $bvShowNotifNav = true;
            include __DIR__ . '/customer_notif.php';
            ?>
        </div>
    </div>
</header>

<section class="track-page">
    <div class="container-narrow">

        <div class="track-header no-print">
            <h1>Track Your Reservation</h1>
            <?php if ($selectedReservation !== null): ?>
                <p>Viewing receipt and details for <strong><?= htmlspecialchars((string)$selectedReservation['reservation_code']) ?></strong>.</p>
            <?php else: ?>
                <p>Your reservations appear by code and date below. Click <strong>View Receipt</strong> on any booking to open its full receipt and details.</p>
            <?php endif; ?>
        </div>

        <?php if ($successMessage !== ''): ?>
            <div class="success-box">
                <?= $successMessage ?>
            </div>
        <?php endif; ?>

        <?php if ($searched && $errorMessage !== ''): ?>
            <div class="alert-box">
                <?= htmlspecialchars($errorMessage) ?>
            </div>
        <?php endif; ?>

        <?php if ($selectedReservation === null): ?>
            <?php if (!empty($userReservations)): ?>
                <div class="track-card no-print">
                    <h2 style="margin:0 0 12px;font-size:1.1rem;">Your Reservations</h2>
                    <div class="res-list">
                        <?php foreach ($userReservations as $uRow): ?>
                            <?php
                                $rowCode = strtoupper(trim((string)($uRow['reservation_code'] ?? '')));
                                $rowDate = (string)($uRow['reservation_date'] ?? '');
                                $rowStatus = (string)($uRow['status'] ?? 'Pending');
                                $rowStyle = getStatusStyle($rowStatus);

                                $queryParts = ['code=' . urlencode($rowCode), 'receipt=1'];
                                if ($customerEmail !== '') {
                                    $queryParts[] = 'email=' . urlencode($customerEmail);
                                }
                                $viewUrl = 'track.php?' . implode('&', $queryParts);
                            ?>
                            <div class="res-summary-row">
                                <div class="res-summary-meta">
                                    <span class="res-summary-code"><?= htmlspecialchars($rowCode) ?></span>
                                    <span class="res-summary-date"><?= htmlspecialchars($rowDate) ?></span>
                                    <span
                                        class="status-badge"
                                        style="background-color:<?= $rowStyle['bg'] ?>;color:<?= $rowStyle['fg'] ?>;border-color:<?= $rowStyle['border'] ?>;"
                                    >
                                        <?= htmlspecialchars($rowStatus) ?>
                                    </span>
                                </div>
                                <a href="<?= htmlspecialchars($viewUrl) ?>" class="btn-view-rcpt">View Receipt</a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="track-card no-print">
                    <p style="margin:0;color:var(--bv-slate);font-size:0.9rem;">
                        No reservations found for your account yet. Go to <a href="reserve.php" style="color:var(--bv-ink);font-weight:600;">Reserve</a> to create a booking.
                    </p>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($selectedReservation): ?>
            <?php
                $statusVal = (string)($selectedReservation['status'] ?? 'Pending');
                $st = getStatusStyle($statusVal);
                $isCancellableStatus = in_array($statusVal, ['Pending', 'Confirmed'], true);
                $cancelRule = bv_evaluate_24h_cancellation(
                    (string)($selectedReservation['reservation_date'] ?? ''),
                    (string)($selectedReservation['slot_start'] ?? '')
                );
                $canCancel = $isCancellableStatus && $cancelRule['allowed'];
                $notesText = (string)($selectedReservation['special_requests'] ?? $selectedReservation['notes'] ?? $selectedReservation['cancellation_note'] ?? '');
                $payInfo = bv_track_parse_payment_details($selectedReservation);
                $closeHref = 'track.php' . ($customerEmail !== '' ? ('?email=' . urlencode($customerEmail)) : '');
            ?>

            <div class="track-card">
                <div class="result-top">
                    <h2 class="res-code"><?= htmlspecialchars((string)$selectedReservation['reservation_code']) ?></h2>
                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                        <a href="<?= htmlspecialchars($closeHref) ?>" class="btn-close-rcpt no-print">Back to Reservations</a>
                        <button type="button" class="btn-print-rcpt no-print" onclick="window.print();">Print Receipt</button>
                        <span
                            class="status-badge"
                            style="background-color:<?= $st['bg'] ?>;color:<?= $st['fg'] ?>;border-color:<?= $st['border'] ?>;"
                        >
                            <?= htmlspecialchars($statusVal) ?>
                        </span>
                        <?php if ($payInfo['is_paid']): ?>
                            <span
                                class="status-badge"
                                style="background-color:#ecfdf5;color:#065f46;border-color:#a7f3d0;"
                            >
                                DP Paid
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="detail-grid">
                    <div class="detail-item">
                        <small>Guest Name</small>
                        <strong><?= htmlspecialchars((string)$selectedReservation['customer_name']) ?></strong>
                    </div>
                    <div class="detail-item">
                        <small>Assigned Table</small>
                        <strong>
                            <?= htmlspecialchars((string)($selectedReservation['table_code'] ?? 'TBA')) ?>
                            <?php if (!empty($selectedReservation['table_category'])): ?>
                                (<?= htmlspecialchars((string)$selectedReservation['table_category']) ?>)
                            <?php endif; ?>
                        </strong>
                    </div>
                    <div class="detail-item">
                        <small>Date</small>
                        <strong><?= htmlspecialchars((string)$selectedReservation['reservation_date']) ?></strong>
                    </div>
                    <div class="detail-item">
                        <small>Time Slot</small>
                        <strong><?= formatSlotTime((string)($selectedReservation['slot_start'] ?? ''), (string)($selectedReservation['slot_end'] ?? '')) ?></strong>
                    </div>
                    <div class="detail-item">
                        <small>Guests</small>
                        <strong><?= (int)($selectedReservation['guest_count'] ?? 0) ?> guests</strong>
                    </div>
                    <div class="detail-item">
                        <small>Consumable Credit</small>
                        <strong>&#8369;<?= number_format((float)($payInfo['res_fee'] ?? ($selectedReservation['consumable_credit'] ?? 0)), 2) ?></strong>
                    </div>
                </div>

                <?php if ($payInfo['has_any']): ?>
                    <div class="items-box">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                            <h4 style="margin:0;">Downpayment, Reservation Fee &amp; Security Deposit</h4>
                            <?php if ($payInfo['is_paid']): ?>
                                <span class="status-badge" style="background-color:#ecfdf5;color:#065f46;border-color:#a7f3d0;">Verified</span>
                            <?php else: ?>
                                <span class="status-badge" style="background-color:#fffbeb;color:#92400e;border-color:#fde68a;">Pending Verification</span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:0.86rem;line-height:1.55;">
                            <?php if ($payInfo['res_fee'] !== null): ?>
                                <div><strong>Reservation Fee (Consumable Credit):</strong> &#8369;<?= number_format($payInfo['res_fee'], 2) ?></div>
                            <?php endif; ?>
                            <?php if ($payInfo['sec_deposit'] !== null && $payInfo['sec_deposit'] > 0): ?>
                                <div>
                                    <strong>Security Deposit (Refundable):</strong> &#8369;<?= number_format($payInfo['sec_deposit'], 2) ?>
                                    (Status: <strong><?= htmlspecialchars($payInfo['deposit_status']) ?></strong>)
                                </div>
                            <?php endif; ?>
                            <?php if ($payInfo['dp_amount'] !== null): ?>
                                <div><strong>Total Downpayment:</strong> &#8369;<?= number_format($payInfo['dp_amount'], 2) ?></div>
                            <?php endif; ?>
                            <?php if ($payInfo['qr_ref'] !== ''): ?>
                                <div><strong>QR Reference No.:</strong> <?= htmlspecialchars($payInfo['qr_ref']) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($receiptData !== null): ?>
                    <?php
                        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
                        $scriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/track.php'))), '/');
                        $cleanCodeParam = urlencode((string)($selectedReservation['reservation_code'] ?? ''));
                        $qrTargetUrl = $protocol . '://' . $host . ($scriptDir === '' || $scriptDir === '.' ? '' : $scriptDir) . '/track.php?code=' . $cleanCodeParam . '&receipt=1';
                        $qrImgSrc = 'https://quickchart.io/qr?size=140&text=' . urlencode($qrTargetUrl);
                    ?>
                    <div class="receipt-box">
                        <div class="receipt-head">
                            <strong>Official Booking &amp; Pre-Order Receipt</strong>
                            <span style="font-size:0.8rem;color:#5F6B7C;font-weight:600;"><?= htmlspecialchars((string)$receiptData['receipt_no']) ?></span>
                        </div>
                        <?php if (!empty($receiptData['items'])): ?>
                            <?php
                                $bvPriceMap = [];
                                try {
                                    if (isset($pdo) && $pdo instanceof PDO) {
                                        $mStmt = $pdo->query("SELECT item_name, price FROM menu_items");
                                        if ($mStmt) {
                                            foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mRow) {
                                                $mKey = number_format((float)($mRow['price'] ?? 0), 2, '.', '');
                                                if ($mKey !== '0.00' && !isset($bvPriceMap[$mKey])) {
                                                    $bvPriceMap[$mKey] = (string)$mRow['item_name'];
                                                }
                                            }
                                        }
                                    }
                                } catch (Throwable $e) {
                                    // Ignore
                                }
                            ?>
                            <?php foreach ($receiptData['items'] as $rItem): ?>
                                <?php
                                    $qtyVal = max(1, (int)($rItem['quantity'] ?? 1));
                                    $lineVal = (float)($rItem['line_total'] ?? 0);
                                    $unitKey = number_format($lineVal / $qtyVal, 2, '.', '');
                                    $dishTitle = trim((string)($rItem['item_name'] ?? ''));
                                    if ($dishTitle === '' || strcasecmp($dishTitle, 'Dish') === 0) {
                                        $dishTitle = $bvPriceMap[$unitKey] ?? 'Dish';
                                    }
                                ?>
                                <div class="receipt-line">
                                    <span><?= $qtyVal ?>x <?= htmlspecialchars($dishTitle) ?></span>
                                    <span>&#8369;<?= number_format($lineVal, 2) ?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <div class="receipt-line" style="margin-top:6px;">
                            <span>Pre-Order Subtotal</span>
                            <strong>&#8369;<?= number_format((float)$receiptData['preorder_total'], 2) ?></strong>
                        </div>
                        <div class="receipt-line">
                            <span>Consumable Credit</span>
                            <span>-&#8369;<?= number_format((float)$receiptData['credit'], 2) ?></span>
                        </div>
                        <div class="receipt-line receipt-total">
                            <span>Estimated Net Balance</span>
                            <span>&#8369;<?= number_format((float)$receiptData['net_balance'], 2) ?></span>
                        </div>

                        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:12px;padding-top:12px;border-top:1px dashed #cbd5e1;">
                            <div style="font-size:0.78rem;color:#475569;max-width:440px;">
                                <strong>Receipt Verification QR</strong><br>
                                Scan to open reservation tracking &amp; receipt details:<br>
                                <span style="word-break:break-all;color:#1e293b;"><?= htmlspecialchars($qrTargetUrl) ?></span>
                            </div>
                            <div style="text-align:center;">
                                <img
                                    src="<?= htmlspecialchars($qrImgSrc) ?>"
                                    alt="Receipt QR Code for <?= htmlspecialchars((string)($selectedReservation['reservation_code'] ?? '')) ?>"
                                    width="112"
                                    height="112"
                                    style="display:block;border:1px solid #cbd5e1;border-radius:8px;padding:4px;background:#ffffff;"
                                >
                                <small style="font-size:0.7rem;color:#64748b;"><?= htmlspecialchars((string)$receiptData['receipt_no']) ?></small>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($billSplitInfo !== null): ?>
                    <div class="items-box">
                        <h4>Digital Bill Splitter Summary</h4>
                        <div style="font-size:0.86rem;">
                            <strong>Mode:</strong> <?= strtoupper(htmlspecialchars((string)$billSplitInfo['mode'])) ?>
                            &bull; <strong>Diners:</strong> <?= (int)$billSplitInfo['guests'] ?>
                            &bull; <strong>Total Bill:</strong> &#8369;<?= number_format((float)$billSplitInfo['total_amount'], 2) ?>
                        </div>
                        <?php if (($billSplitInfo['mode'] ?? '') === 'even' && $billSplitInfo['even_share'] !== null): ?>
                            <div style="font-size:0.86rem;margin-top:4px;">
                                <strong>Share per Diner:</strong> &#8369;<?= number_format((float)$billSplitInfo['even_share'], 2) ?> each
                            </div>
                        <?php elseif (($billSplitInfo['mode'] ?? '') === 'by_item' && $billSplitInfo['selected_total'] !== null): ?>
                            <?php $remVal = max(0.0, round((float)$billSplitInfo['total_amount'] - (float)$billSplitInfo['selected_total'], 2)); ?>
                            <div style="font-size:0.86rem;margin-top:4px;">
                                <strong>Selected Items Share:</strong> &#8369;<?= number_format((float)$billSplitInfo['selected_total'], 2) ?>
                                | <strong>Remaining:</strong> &#8369;<?= number_format($remVal, 2) ?>
                            </div>
                        <?php elseif (!empty($billSplitInfo['custom_shares'])): ?>
                            <div style="font-size:0.86rem;margin-top:4px;">
                                <strong>Custom Shares:</strong>
                                <?php foreach ($billSplitInfo['custom_shares'] as $idxShare => $cAmt): ?>
                                    Diner <?= (int)$idxShare + 1 ?>: &#8369;<?= number_format((float)$cAmt, 2) ?><?= $idxShare < count($billSplitInfo['custom_shares']) - 1 ? ', ' : '' ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($notesText !== ''): ?>
                    <div class="items-box">
                        <h4>Booking Notes, Modifiers &amp; Zone Sync</h4>
                        <div style="font-size:0.85rem;color:#334155;"><?= htmlspecialchars($notesText) ?></div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($ambienceZones)): ?>
                    <?php
                        $currentCodeKey = trim((string)($selectedReservation['reservation_code'] ?? ''));
                        $selectedZoneName = trim((string)($selectedReservation['zone_name'] ?? ''));
                        if (
                            $selectedZoneName === ''
                            && $currentCodeKey !== ''
                            && isset($_SESSION['bv_reservation_records'][$currentCodeKey]['zone_name'])
                        ) {
                            $selectedZoneName = trim((string)$_SESSION['bv_reservation_records'][$currentCodeKey]['zone_name']);
                        }
                        if ($selectedZoneName === '' && preg_match('/\bZone:\s*([^|]+)/i', $notesText, $zoneMatch)) {
                            $selectedZoneName = trim((string)$zoneMatch[1]);
                        }

                        $matchedZones = [];
                        if ($selectedZoneName !== '') {
                            foreach ($ambienceZones as $az) {
                                if (strcasecmp(trim((string)($az['zone_name'] ?? '')), $selectedZoneName) === 0) {
                                    $matchedZones[] = $az;
                                }
                            }
                        }
                    ?>
                    <?php if (!empty($matchedZones)): ?>
                        <div class="items-box">
                            <h4>Selected Dining Zone Ambience &amp; Climate</h4>
                            <ul style="list-style:none;padding-left:0;">
                                <?php foreach ($matchedZones as $az): ?>
                                    <li style="margin-bottom:4px;">
                                        <strong><?= htmlspecialchars((string)$az['zone_name']) ?>:</strong>
                                        <?= htmlspecialchars((string)$az['profile_name']) ?>
                                        (<?= number_format((float)$az['temperature_c'], 1) ?>&deg;C &bull; <?= htmlspecialchars((string)$az['lighting_mode']) ?>)
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <div class="rating-box no-print">
                    <h4 style="margin:0 0 6px;font-size:0.95rem;">Rate Your Dining Experience</h4>
                    <?php if ($existingRating !== null): ?>
                        <div style="font-size:0.84rem;color:#78350f;margin-bottom:10px;">
                            <strong>Current Rating:</strong> <?= (int)$existingRating['rating_stars'] ?> / 5 Stars
                            <?php if (!empty($existingRating['comment_text'])): ?>
                                — &ldquo;<?= htmlspecialchars((string)$existingRating['comment_text']) ?>&rdquo;
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="track.php?code=<?= urlencode((string)$selectedReservation['reservation_code']) ?>&receipt=1">
                        <input type="hidden" name="action" value="submit_rating">
                        <input type="hidden" name="reservation_id" value="<?= (int)$selectedReservation['reservation_id'] ?>">
                        <input type="hidden" name="reservation_code" value="<?= htmlspecialchars((string)$selectedReservation['reservation_code']) ?>">
                        <input type="hidden" name="email" value="<?= htmlspecialchars((string)$selectedReservation['customer_email']) ?>">

                        <div style="display:grid;grid-template-columns:160px 1fr;gap:10px;margin-bottom:10px;">
                            <div>
                                <label for="rating_stars" style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Stars (1–5)</label>
                                <?php $curStars = (int)($existingRating['rating_stars'] ?? 5); ?>
                                <select id="rating_stars" name="rating_stars">
                                    <?php for ($s = 5; $s >= 1; $s--): ?>
                                        <option value="<?= $s ?>" <?= $curStars === $s ? 'selected' : '' ?>><?= $s ?> Star<?= $s > 1 ? 's' : '' ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                            <div>
                                <label for="rating_comment" style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:4px;">Feedback / Comment (optional)</label>
                                <textarea id="rating_comment" name="rating_comment" rows="2" placeholder="Share feedback on food, ambience, or service..."><?= htmlspecialchars((string)($existingRating['comment_text'] ?? '')) ?></textarea>
                            </div>
                        </div>
                        <button type="submit" class="btn-track" style="padding:8px 16px;font-size:0.84rem;">
                            <?= $existingRating !== null ? 'Update Rating' : 'Submit Rating' ?>
                        </button>
                    </form>
                </div>

                <?php if ($isCancellableStatus): ?>
                    <div class="cancel-panel no-print">
                        <?php if ($canCancel): ?>
                            <p class="cancel-policy-note">
                                Cancellations must be made at least 24 hours before the reservation. Family and VIP reservation fees are non-refundable for same-day cancellations.
                            </p>
                            <form
                                method="POST"
                                action="track.php?code=<?= urlencode((string)$selectedReservation['reservation_code']) ?>&receipt=1"
                                style="margin:0;"
                                onsubmit="return confirm('Are you sure you want to cancel this reservation?');"
                            >
                                <input type="hidden" name="action" value="cancel_reservation">
                                <input type="hidden" name="reservation_id" value="<?= (int)$selectedReservation['reservation_id'] ?>">
                                <input type="hidden" name="reservation_code" value="<?= htmlspecialchars((string)$selectedReservation['reservation_code']) ?>">
                                <input type="hidden" name="email" value="<?= htmlspecialchars((string)$selectedReservation['customer_email']) ?>">
                                <button type="submit" class="btn-cancel-res">Cancel Reservation</button>
                            </form>
                        <?php else: ?>
                            <p class="cancel-locked-note">
                                <?= htmlspecialchars($cancelRule['reason']) ?>
                            </p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </div>
</section>

<footer class="footer">
    <div class="container">
        <p>&copy; <?= date('Y') ?> Bella Vista Dining. All Rights Reserved.</p>
    </div>
</footer>

</body>
</html>