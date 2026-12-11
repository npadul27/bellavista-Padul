<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once '../config/db.php';
if (file_exists('../config/unique_features.php')) {
    require_once '../config/unique_features.php';
}

$isAdminLoggedIn =
    !empty($_SESSION['admin_id']) ||
    !empty($_SESSION['admin_logged_in']) ||
    (!empty($_SESSION['user_role']) && strtolower((string)$_SESSION['user_role']) === 'admin') ||
    (!empty($_SESSION['role']) && strtolower((string)$_SESSION['role']) === 'admin');

if (!$isAdminLoggedIn) {
    header('Location: ../login.php?role=admin');
    exit;
}

$allowedStatuses = ['Pending', 'Confirmed', 'Seated', 'Completed', 'Cancelled', 'No-show'];

function bv_admin_res_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE '{$table}'");
        return ($stmt && $stmt->rowCount() > 0);
    } catch (PDOException $e) {
        return false;
    }
}

function bv_admin_res_columns(PDO $pdo, string $table): array
{
    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!empty($r['Field'])) {
                $cols[] = (string)$r['Field'];
            }
        }
    } catch (PDOException $e) {
        // Ignore
    }
    return $cols;
}

/**
 * Automatically syncs the linked table's status in `tables` when a reservation's
 * status changes (e.g., Confirmed -> Reserved, Seated -> Occupied, Completed/Cancelled -> Available).
 */
function bv_sync_table_status_from_reservation(PDO $pdo, int $reservationId, string $newReservationStatus): ?string
{
    if ($reservationId <= 0 || !bv_admin_res_table_exists($pdo, 'reservations') || !bv_admin_res_table_exists($pdo, 'tables')) {
        return null;
    }

    $rCols = bv_admin_res_columns($pdo, 'reservations');
    $tCols = bv_admin_res_columns($pdo, 'tables');

    $resPk = in_array('reservation_id', $rCols, true) ? 'reservation_id' : (in_array('id', $rCols, true) ? 'id' : null);
    $tblPk = in_array('table_id', $tCols, true) ? 'table_id' : (in_array('id', $tCols, true) ? 'id' : null);
    $tblStatusCol = in_array('status', $tCols, true)
        ? 'status'
        : (in_array('table_status', $tCols, true) ? 'table_status' : null);

    if ($resPk === null || $tblPk === null || $tblStatusCol === null) {
        return null;
    }

    $targetTableId = 0;
    $targetTableCode = '';

    $selectCols = [];
    if (in_array('table_id', $rCols, true)) {
        $selectCols[] = '`table_id`';
    }
    foreach (['table_code', 'table_name', 'assigned_table'] as $cCol) {
        if (in_array($cCol, $rCols, true)) {
            $selectCols[] = "`{$cCol}`";
        }
    }

    if (!empty($selectCols)) {
        $stmt = $pdo->prepare("SELECT " . implode(', ', $selectCols) . " FROM `reservations` WHERE `{$resPk}` = :rid LIMIT 1");
        $stmt->execute([':rid' => $reservationId]);
        $resRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($resRow) {
            if (isset($resRow['table_id']) && (int)$resRow['table_id'] > 0) {
                $targetTableId = (int)$resRow['table_id'];
            }
            foreach (['table_code', 'table_name', 'assigned_table'] as $cCol) {
                if (!empty($resRow[$cCol])) {
                    $targetTableCode = trim((string)$resRow[$cCol]);
                    break;
                }
            }
        }
    }

    if ($targetTableId <= 0 && $targetTableCode === '' && bv_admin_res_table_exists($pdo, 'reservation_tables')) {
        $rtCols = bv_admin_res_columns($pdo, 'reservation_tables');
        if (in_array('reservation_id', $rtCols, true) && in_array('table_id', $rtCols, true)) {
            $rtStmt = $pdo->prepare("SELECT `table_id` FROM `reservation_tables` WHERE `reservation_id` = :rid LIMIT 1");
            $rtStmt->execute([':rid' => $reservationId]);
            $targetTableId = (int)$rtStmt->fetchColumn();
        }
    }

    if ($targetTableId <= 0 && $targetTableCode !== '') {
        foreach (['table_code', 'table_name', 'name'] as $lookupCol) {
            if (in_array($lookupCol, $tCols, true)) {
                $lStmt = $pdo->prepare("SELECT `{$tblPk}` FROM `tables` WHERE LOWER(TRIM(`{$lookupCol}`)) = LOWER(:tval) LIMIT 1");
                $lStmt->execute([':tval' => $targetTableCode]);
                $foundId = (int)$lStmt->fetchColumn();
                if ($foundId > 0) {
                    $targetTableId = $foundId;
                    break;
                }
            }
        }
    }

    if ($targetTableId <= 0) {
        return null;
    }

    $resSt = strtolower(trim($newReservationStatus));
    $nextTableStatus = null;

    if ($resSt === 'confirmed') {
        $nextTableStatus = 'Reserved';
    } elseif ($resSt === 'seated') {
        $nextTableStatus = 'Occupied';
    } elseif (in_array($resSt, ['completed', 'cancelled', 'no-show', 'no_show', 'pending'], true)) {
        $nextTableStatus = 'Available';

        if (in_array('table_id', $rCols, true) && in_array('status', $rCols, true)) {
            $activeSql = "
                SELECT LOWER(TRIM(`status`))
                FROM `reservations`
                WHERE `table_id` = :tid
                  AND `{$resPk}` <> :rid
                  AND LOWER(TRIM(`status`)) IN ('seated', 'confirmed')
            ";
            $activeParams = [':tid' => $targetTableId, ':rid' => $reservationId];
            if (in_array('reservation_date', $rCols, true)) {
                $activeSql .= " AND `reservation_date` = CURDATE()";
            }
            $actStmt = $pdo->prepare($activeSql);
            $actStmt->execute($activeParams);
            $otherStatuses = $actStmt->fetchAll(PDO::FETCH_COLUMN);

            if (in_array('seated', $otherStatuses, true)) {
                $nextTableStatus = 'Occupied';
            } elseif (in_array('confirmed', $otherStatuses, true)) {
                $nextTableStatus = 'Reserved';
            }
        }
    }

    if ($nextTableStatus === null) {
        return null;
    }

    $upd = $pdo->prepare("UPDATE `tables` SET `{$tblStatusCol}` = :tstatus WHERE `{$tblPk}` = :tid");
    $upd->execute([
        ':tstatus' => $nextTableStatus,
        ':tid'     => $targetTableId,
    ]);

    return $nextTableStatus;
}

function bv_admin_res_hours_until_slot(?string $resDate, ?string $slotStart): ?float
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

    $slotDt = DateTime::createFromFormat('Y-m-d H:i:s', $dateStr . ' ' . $timeStr);
    if (!$slotDt) {
        $slotDt = DateTime::createFromFormat('Y-m-d', $dateStr);
        if ($slotDt) {
            $slotDt->setTime(10, 0, 0);
        }
    }
    if (!$slotDt) {
        return null;
    }

    $nowDt = new DateTime('now');
    return ($slotDt->getTimestamp() - $nowDt->getTimestamp()) / 3600.0;
}

function bv_admin_parse_payment_info(array $row): array
{
    $allNotes = [];
    foreach (['special_requests', 'notes', 'cancellation_note'] as $noteKey) {
        if (!empty($row[$noteKey])) {
            $allNotes[] = (string)$row[$noteKey];
        }
    }
    $notes = implode(' | ', $allNotes);

    $dpAmount = isset($row['downpayment_amount']) && is_numeric($row['downpayment_amount']) ? (float)$row['downpayment_amount'] : null;
    $resFee = isset($row['reservation_fee']) && is_numeric($row['reservation_fee'])
        ? (float)$row['reservation_fee']
        : (isset($row['consumable_credit']) && is_numeric($row['consumable_credit']) ? (float)$row['consumable_credit'] : null);
    $secDeposit = isset($row['security_deposit']) && is_numeric($row['security_deposit']) ? (float)$row['security_deposit'] : null;
    $qrRef = trim((string)($row['payment_reference'] ?? ''));

    if ($dpAmount === null && preg_match('/Total Downpayment:\s*₱?([\d,]+(?:\.\d{1,2})?)/u', $notes, $m)) {
        $dpAmount = (float)str_replace(',', '', $m[1]);
    }
    if ($resFee === null && preg_match('/Res Fee:\s*₱?([\d,]+(?:\.\d{1,2})?)/u', $notes, $m)) {
        $resFee = (float)str_replace(',', '', $m[1]);
    }
    if ($secDeposit === null && preg_match('/Sec Deposit:\s*₱?([\d,]+(?:\.\d{1,2})?)/u', $notes, $m)) {
        $secDeposit = (float)str_replace(',', '', $m[1]);
    }
    if ($qrRef === '' && preg_match('/\(Ref:\s*([^)]+)\)/u', $notes, $m)) {
        $qrRef = trim($m[1]);
    }

    $colPaid = isset($row['payment_status']) && in_array(strtolower(trim((string)$row['payment_status'])), ['paid', 'dp paid', 'verified', 'completed'], true);
    $notePaid = (stripos($notes, '[DP PAID') !== false);
    $confirmedWithFee = (strtolower(trim((string)($row['status'] ?? ''))) === 'confirmed')
        && (($resFee !== null && $resFee > 0) || ($dpAmount !== null && $dpAmount > 0));
    $isPaid = ($colPaid || $notePaid || $confirmedWithFee || ($dpAmount !== null && $dpAmount <= 0.0));

    $depositStatus = 'Held';
    if (isset($row['deposit_status']) && trim((string)$row['deposit_status']) !== '') {
        $depositStatus = trim((string)$row['deposit_status']);
    } elseif (stripos($notes, '[DEPOSIT REFUNDED') !== false) {
        $depositStatus = 'Refunded';
    } elseif (stripos($notes, '[DEPOSIT FORFEITED') !== false) {
        $depositStatus = 'Forfeited';
    }

    return [
        'dp_amount'      => $dpAmount,
        'res_fee'        => $resFee,
        'sec_deposit'    => $secDeposit,
        'qr_ref'         => $qrRef,
        'is_paid'        => $isPaid,
        'deposit_status' => $depositStatus,
    ];
}

function redirectReservations(?string $notice, ?string $error, string $statusFilter = 'All', string $searchQuery = ''): void
{
    if ($notice !== null && $notice !== '') {
        $_SESSION['bv_res_notice'] = $notice;
    }
    if ($error !== null && $error !== '') {
        $_SESSION['bv_res_error'] = $error;
    }

    $queryParams = [];
    if ($statusFilter !== '' && $statusFilter !== 'All') {
        $queryParams['status'] = $statusFilter;
    }
    if ($searchQuery !== '') {
        $queryParams['q'] = $searchQuery;
    }

    $qs = !empty($queryParams) ? ('?' . http_build_query($queryParams)) : '';
    header('Location: reservations.php' . $qs);
    exit;
}

$notice = (string)($_SESSION['bv_res_notice'] ?? '');
$error = (string)($_SESSION['bv_res_error'] ?? '');
unset($_SESSION['bv_res_notice'], $_SESSION['bv_res_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_dp_paid') {
    $resId = (int)($_POST['reservation_id'] ?? 0);
    $returnStatus = trim((string)($_POST['return_status'] ?? 'All'));
    $returnQuery = trim((string)($_POST['return_q'] ?? ''));

    if ($returnStatus !== 'All' && !in_array($returnStatus, $allowedStatuses, true)) {
        $returnStatus = 'All';
    }

    if ($resId <= 0) {
        redirectReservations(null, 'Invalid reservation selected.', $returnStatus, $returnQuery);
    }

    try {
        $rCols = bv_admin_res_columns($pdo, 'reservations');
        $stmt = $pdo->prepare("SELECT * FROM reservations WHERE reservation_id = :id LIMIT 1");
        $stmt->execute([':id' => $resId]);
        $targetRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetRow) {
            redirectReservations(null, 'Reservation record not found.', $returnStatus, $returnQuery);
        }

        $sets = [];
        $params = [':id' => $resId];

        if (in_array('payment_status', $rCols, true)) {
            $sets[] = "`payment_status` = 'Paid'";
        }
        if (in_array('paid_at', $rCols, true)) {
            $sets[] = "`paid_at` = NOW()";
        }
        $currentResStatus = (string)($targetRow['status'] ?? 'Pending');
        $becameConfirmed = false;
        if ($currentResStatus === 'Pending' && in_array('status', $rCols, true)) {
            $sets[] = "`status` = 'Confirmed'";
            $becameConfirmed = true;
        }

        $stamp = '[DP PAID: Verified by Admin on ' . date('Y-m-d H:i') . ']';
        foreach (['special_requests', 'notes', 'cancellation_note'] as $noteCol) {
            if (in_array($noteCol, $rCols, true)) {
                $existingNote = (string)($targetRow[$noteCol] ?? '');
                if (stripos($existingNote, '[DP PAID') === false) {
                    $updatedNote = $existingNote !== '' ? ($existingNote . ' | ' . $stamp) : $stamp;
                    $ph = ':note_' . $noteCol;
                    $sets[] = "`{$noteCol}` = {$ph}";
                    $params[$ph] = $updatedNote;
                }
            }
        }

        if (!empty($sets)) {
            $upd = $pdo->prepare("UPDATE reservations SET " . implode(', ', $sets) . " WHERE reservation_id = :id");
            $upd->execute($params);
        }

        $tableSyncMsg = '';
        if ($becameConfirmed) {
            $syncedTableStatus = bv_sync_table_status_from_reservation($pdo, $resId, 'Confirmed');
            if ($syncedTableStatus !== null) {
                $tableSyncMsg = " and linked table set to {$syncedTableStatus}";
            }
        }

        $codeLabel = (string)($targetRow['reservation_code'] ?? ('#' . $resId));
        $statusMsg = $becameConfirmed ? ' and status updated to CONFIRMED' : '';
        redirectReservations("Downpayment marked as PAID{$statusMsg}{$tableSyncMsg} for reservation {$codeLabel}.", null, $returnStatus, $returnQuery);
    } catch (PDOException $e) {
        redirectReservations(null, 'Failed to mark downpayment as paid: ' . $e->getMessage(), $returnStatus, $returnQuery);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_deposit_status') {
    $resId = (int)($_POST['reservation_id'] ?? 0);
    $depositAction = trim((string)($_POST['deposit_action'] ?? 'Refunded'));
    $returnStatus = trim((string)($_POST['return_status'] ?? 'All'));
    $returnQuery = trim((string)($_POST['return_q'] ?? ''));

    if (!in_array($depositAction, ['Refunded', 'Forfeited'], true)) {
        $depositAction = 'Refunded';
    }
    if ($returnStatus !== 'All' && !in_array($returnStatus, $allowedStatuses, true)) {
        $returnStatus = 'All';
    }

    if ($resId <= 0) {
        redirectReservations(null, 'Invalid reservation selected.', $returnStatus, $returnQuery);
    }

    try {
        $rCols = bv_admin_res_columns($pdo, 'reservations');
        $stmt = $pdo->prepare("SELECT * FROM reservations WHERE reservation_id = :id LIMIT 1");
        $stmt->execute([':id' => $resId]);
        $targetRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetRow) {
            redirectReservations(null, 'Reservation record not found.', $returnStatus, $returnQuery);
        }

        $sets = [];
        $params = [':id' => $resId];

        if (in_array('deposit_status', $rCols, true)) {
            $sets[] = "`deposit_status` = :dep_status";
            $params[':dep_status'] = $depositAction;
        }

        $tag = '[DEPOSIT ' . strtoupper($depositAction) . ' by Admin on ' . date('Y-m-d H:i') . ']';
        foreach (['special_requests', 'notes', 'cancellation_note'] as $noteCol) {
            if (in_array($noteCol, $rCols, true)) {
                $existingNote = (string)($targetRow[$noteCol] ?? '');
                $cleanNote = preg_replace('/\s*\|\s*\[DEPOSIT (REFUNDED|FORFEITED)[^\]]*\]/', '', $existingNote);
                $cleanNote = preg_replace('/\[DEPOSIT (REFUNDED|FORFEITED)[^\]]*\]/', '', (string)$cleanNote);
                $cleanNote = trim((string)$cleanNote, " |\t\n\r");
                $updatedNote = $cleanNote !== '' ? ($cleanNote . ' | ' . $tag) : $tag;
                $ph = ':dep_note_' . $noteCol;
                $sets[] = "`{$noteCol}` = {$ph}";
                $params[$ph] = $updatedNote;
            }
        }

        if (!empty($sets)) {
            $upd = $pdo->prepare("UPDATE reservations SET " . implode(', ', $sets) . " WHERE reservation_id = :id");
            $upd->execute($params);
        }

        $codeLabel = (string)($targetRow['reservation_code'] ?? ('#' . $resId));
        redirectReservations("Security deposit marked as {$depositAction} for reservation {$codeLabel}.", null, $returnStatus, $returnQuery);
    } catch (PDOException $e) {
        redirectReservations(null, 'Failed to update security deposit status: ' . $e->getMessage(), $returnStatus, $returnQuery);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    $resId = (int)($_POST['reservation_id'] ?? 0);
    $newStatus = trim((string)($_POST['status'] ?? ''));
    $returnStatus = trim((string)($_POST['return_status'] ?? 'All'));
    $returnQuery = trim((string)($_POST['return_q'] ?? ''));

    if ($returnStatus !== 'All' && !in_array($returnStatus, $allowedStatuses, true)) {
        $returnStatus = 'All';
    }

    if ($resId <= 0 || !in_array($newStatus, $allowedStatuses, true)) {
        redirectReservations(null, 'Invalid reservation or status selected.', $returnStatus, $returnQuery);
    }

    try {
        $infoStmt = $pdo->prepare("
            SELECT reservation_code, reservation_date, slot_start, status
            FROM reservations
            WHERE reservation_id = :id
            LIMIT 1
        ");
        $infoStmt->execute([':id' => $resId]);
        $targetRow = $infoStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetRow) {
            redirectReservations(null, 'Reservation record not found.', $returnStatus, $returnQuery);
        }

        $upd = $pdo->prepare("UPDATE reservations SET status = :status WHERE reservation_id = :id");
        $upd->execute([
            ':status' => $newStatus,
            ':id'     => $resId,
        ]);

        $syncedTableStatus = bv_sync_table_status_from_reservation($pdo, $resId, $newStatus);

        $codeLabel = (string)($targetRow['reservation_code'] ?? ('#' . $resId));
        $msg = "Reservation {$codeLabel} updated to {$newStatus}.";
        if ($syncedTableStatus !== null) {
            $msg .= " Linked table status updated to {$syncedTableStatus}.";
        }

        if ($newStatus === 'Cancelled') {
            $hoursLeft = bv_admin_res_hours_until_slot(
                (string)($targetRow['reservation_date'] ?? ''),
                (string)($targetRow['slot_start'] ?? '')
            );
            if ($hoursLeft !== null && $hoursLeft < 24.0) {
                $msg .= ' Note: Cancelled within the 24-hour window (admin override applied).';
            }
        }

        redirectReservations($msg, null, $returnStatus, $returnQuery);
    } catch (PDOException $e) {
        redirectReservations(null, 'Failed to update reservation status: ' . $e->getMessage(), $returnStatus, $returnQuery);
    }
}

$statusFilter = trim((string)($_GET['status'] ?? 'All'));
if ($statusFilter !== 'All' && !in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'All';
}
$searchQuery = trim((string)($_GET['q'] ?? ''));

$reservations = [];
$itemsByReservation = [];
$splitsByReservation = [];

try {
    $sql = "
        SELECT
            r.*,
            t.table_code,
            t.category AS table_category
        FROM reservations r
        LEFT JOIN tables t ON r.table_id = t.table_id
        WHERE 1=1
    ";
    $params = [];

    if ($statusFilter !== 'All') {
        $sql .= " AND r.status = :status";
        $params[':status'] = $statusFilter;
    }

    if ($searchQuery !== '') {
        $sql .= " AND (
            r.reservation_code LIKE :q
            OR r.customer_name LIKE :q
            OR r.customer_email LIKE :q
            OR r.customer_phone LIKE :q
            OR t.table_code LIKE :q
        )";
        $params[':q'] = '%' . $searchQuery . '%';
    }

    $sql .= " ORDER BY r.reservation_date DESC, r.slot_start DESC, r.reservation_id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($reservations)) {
        $resIds = [];
        foreach ($reservations as $rRow) {
            $rid = (int)($rRow['reservation_id'] ?? 0);
            if ($rid > 0) {
                $resIds[] = $rid;
            }
        }
        $resIds = array_values(array_unique($resIds));

        if (!empty($resIds) && bv_admin_res_table_exists($pdo, 'orders') && bv_admin_res_table_exists($pdo, 'order_items')) {
            $oiCols = bv_admin_res_columns($pdo, 'order_items');
            $hasMenuItems = bv_admin_res_table_exists($pdo, 'menu_items');
            $miCols = $hasMenuItems ? bv_admin_res_columns($pdo, 'menu_items') : [];

            $snapExpr = in_array('item_name_snapshot', $oiCols, true)
                ? "NULLIF(oi.item_name_snapshot, '')"
                : "NULL";

            $joinSql = '';
            $nameExpr = "COALESCE({$snapExpr}, 'Dish')";

            if ($hasMenuItems && in_array('menu_item_id', $oiCols, true)) {
                $miIdCol = in_array('menu_item_id', $miCols, true)
                    ? 'menu_item_id'
                    : (in_array('item_id', $miCols, true) ? 'item_id' : (in_array('id', $miCols, true) ? 'id' : ''));
                $miNameCol = in_array('item_name', $miCols, true)
                    ? 'item_name'
                    : (in_array('name', $miCols, true) ? 'name' : '');

                if ($miIdCol !== '' && $miNameCol !== '') {
                    $joinSql = " LEFT JOIN menu_items mi ON oi.menu_item_id = mi.`{$miIdCol}` ";
                    $nameExpr = "COALESCE(NULLIF(mi.`{$miNameCol}`, ''), {$snapExpr}, 'Dish')";
                }
            }

            $notesSelect = in_array('kitchen_notes', $oiCols, true) ? ", oi.kitchen_notes" : "";
            $placeholders = implode(',', array_fill(0, count($resIds), '?'));

            $itemStmt = $pdo->prepare("
                SELECT
                    o.reservation_id,
                    {$nameExpr} AS item_name,
                    oi.quantity,
                    oi.unit_price,
                    oi.line_total
                    {$notesSelect}
                FROM order_items oi
                INNER JOIN orders o ON oi.order_id = o.order_id
                {$joinSql}
                WHERE o.reservation_id IN ({$placeholders})
                ORDER BY oi.order_item_id ASC
            ");
            $itemStmt->execute($resIds);
            foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $pItem) {
                $rid = (int)($pItem['reservation_id'] ?? 0);
                if ($rid > 0) {
                    if (!empty($pItem['kitchen_notes'])) {
                        $pItem['item_name'] = (string)$pItem['item_name'] . ' (' . (string)$pItem['kitchen_notes'] . ')';
                    }
                    $itemsByReservation[$rid][] = $pItem;
                }
            }
        } elseif (!empty($resIds) && bv_admin_res_table_exists($pdo, 'reservation_items')) {
            $placeholders = implode(',', array_fill(0, count($resIds), '?'));
            $itemStmt = $pdo->prepare("
                SELECT reservation_id, item_name, quantity, unit_price, line_total
                FROM reservation_items
                WHERE reservation_id IN ({$placeholders})
            ");
            $itemStmt->execute($resIds);
            foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $pItem) {
                $rid = (int)($pItem['reservation_id'] ?? 0);
                if ($rid > 0) {
                    $itemsByReservation[$rid][] = $pItem;
                }
            }
        }

        if (!empty($resIds) && bv_admin_res_table_exists($pdo, 'bill_splits')) {
            $bsCols = bv_admin_res_columns($pdo, 'bill_splits');
            $placeholders = implode(',', array_fill(0, count($resIds), '?'));
            if (in_array('reservation_id', $bsCols, true)) {
                $bsStmt = $pdo->prepare("SELECT * FROM bill_splits WHERE reservation_id IN ({$placeholders})");
                $bsStmt->execute($resIds);
                foreach ($bsStmt->fetchAll(PDO::FETCH_ASSOC) as $bsRow) {
                    $rid = (int)($bsRow['reservation_id'] ?? 0);
                    if ($rid > 0) {
                        $splitsByReservation[$rid] = $bsRow;
                    }
                }
            }
        }
    }
} catch (PDOException $e) {
    $error = 'Unable to load reservations: ' . $e->getMessage();
}

$ratingsSummary = function_exists('bv_get_ratings_summary')
    ? bv_get_ratings_summary($pdo, 5)
    : ['avg_stars' => 0.0, 'total_ratings' => 0, 'recent' => []];

function formatSlotRange(string $start, string $end): string
{
    $s = DateTime::createFromFormat('H:i:s', $start) ?: DateTime::createFromFormat('H:i', $start);
    $e = DateTime::createFromFormat('H:i:s', $end) ?: DateTime::createFromFormat('H:i', $end);
    if ($s && $e) {
        return $s->format('g:i A') . ' - ' . $e->format('g:i A');
    }
    return htmlspecialchars($start . ' - ' . $end);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Reservations | Bella Vista Dining</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Playfair+Display:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            margin: 0;
            background-color: #E6EDF5;
            color: #2F353F;
            font-family: "Poppins", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        .navbar {
            background-color: #ffffff;
            border-bottom: 1px solid #e5e7eb;
        }
        .navbar-content {
            max-width: 1280px;
            margin: 0 auto;
            padding: 14px 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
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
            gap: 20px;
            flex-wrap: wrap;
        }
        .nav-links a {
            text-decoration: none;
            color: #374151;
            font-size: 0.92rem;
            font-weight: 500;
            transition: color 0.2s ease, background-color 0.2s ease;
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
        .admin-wrap {
            max-width: 1280px;
            margin: 0 auto;
            padding: 36px 16px 60px;
        }
        .admin-top {
            margin-bottom: 24px;
        }
        .card {
            background: #ffffff;
            border: 1px solid #B7C7DA;
            border-radius: 14px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 10px 24px rgba(47, 53, 63, 0.05);
        }
        .filter-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            justify-content: space-between;
        }
        .status-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .status-pill-link {
            text-decoration: none;
            padding: 6px 12px;
            border-radius: 999px;
            border: 1px solid #B7C7DA;
            background: #f8fafc;
            color: #2F353F;
            font-size: 0.8rem;
            font-weight: 600;
        }
        .status-pill-link.active {
            background: #5F6B7C;
            border-color: #5F6B7C;
            color: #ffffff;
        }
        .search-form {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .search-form input {
            padding: 7px 11px;
            border: 1px solid #B7C7DA;
            border-radius: 8px;
            font-size: 0.86rem;
            min-width: 210px;
        }
        .btn-sm {
            padding: 7px 13px;
            border-radius: 8px;
            border: none;
            background: #5F6B7C;
            color: #ffffff;
            font-size: 0.84rem;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-paid {
            padding: 5px 10px;
            border-radius: 6px;
            border: none;
            background: #059669;
            color: #ffffff;
            font-size: 0.76rem;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-dep-soft {
            padding: 4px 8px;
            border-radius: 6px;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #1e293b;
            font-size: 0.72rem;
            font-weight: 600;
            cursor: pointer;
        }
        .badge-paid {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            background: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
        }
        .badge-unpaid {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            background: #fffbeb;
            color: #92400e;
            border: 1px solid #fde68a;
        }
        .pay-summary {
            font-size: 0.78rem;
            line-height: 1.45;
        }
        .notice-ok {
            background: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-size: 0.88rem;
            font-weight: 500;
        }
        .notice-err {
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-size: 0.88rem;
            font-weight: 500;
        }
        table.res-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.86rem;
        }
        table.res-table th, table.res-table td {
            padding: 11px 10px;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
            vertical-align: top;
        }
        .preorder-box {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 8px 10px;
            font-size: 0.8rem;
        }
        .preorder-box ul {
            margin: 0;
            padding-left: 16px;
        }
        .preorder-subtotal {
            margin-top: 6px;
            font-weight: 700;
            color: #1f2937;
        }
        .extra-meta {
            margin-top: 6px;
            padding-top: 6px;
            border-top: 1px dashed #cbd5e1;
            font-size: 0.77rem;
            color: #334155;
        }
        .muted-note {
            color: #64748b;
            font-size: 0.8rem;
        }
        .window-tag-ok {
            display: inline-block;
            margin-top: 4px;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 0.72rem;
            font-weight: 600;
            background: #ecfdf5;
            color: #065f46;
        }
        .window-tag-warn {
            display: inline-block;
            margin-top: 4px;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 0.72rem;
            font-weight: 600;
            background: #fef2f2;
            color: #991b1b;
        }
        .inline-status-form {
            display: flex;
            gap: 6px;
            align-items: center;
        }
        .inline-status-form select {
            padding: 5px 8px;
            border: 1px solid #B7C7DA;
            border-radius: 6px;
            font-size: 0.8rem;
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
            <a href="dashboard.php">Dashboard</a>
            <a href="reservations.php" class="active">Reservations</a>
            <a href="menu.php">Menu</a>
            <a href="tables.php">Tables</a>
            <a href="../logout.php" class="bv-logout-btn">Logout</a>
        </nav>
    </div>
</header>

<div class="admin-wrap">
    <div class="admin-top">
        <div>
            <h1 style="margin:0;">Reservations Management</h1>
            <p style="margin:4px 0 0;color:#5F6B7C;font-size:0.9rem;">View bookings, pre-ordered dishes, modifiers, bill splits, assigned tables, and reservation status.</p>
        </div>
    </div>

    <?php if ($notice !== ''): ?>
        <div class="notice-ok"><?= htmlspecialchars($notice) ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="notice-err"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="card">
        <h2 style="margin:0 0 6px;font-size:1.08rem;">Guest Ratings Summary</h2>
        <p style="margin:0;font-size:0.88rem;color:#475569;">
            Average Rating: <strong><?= number_format((float)$ratingsSummary['avg_stars'], 1) ?> / 5.0</strong>
            (<?= (int)$ratingsSummary['total_ratings'] ?> review<?= (int)$ratingsSummary['total_ratings'] === 1 ? '' : 's' ?>)
        </p>
        <?php if (!empty($ratingsSummary['recent'])): ?>
            <ul style="margin:10px 0 0;padding-left:18px;font-size:0.86rem;color:#334155;">
                <?php foreach ($ratingsSummary['recent'] as $rev): ?>
                    <li style="margin-bottom:4px;">
                        <strong><?= htmlspecialchars((string)($rev['reservation_code'] ?? '')) ?></strong>
                        <?php if (!empty($rev['customer_name'])): ?>
                            (<?= htmlspecialchars((string)$rev['customer_name']) ?>)
                        <?php endif; ?>
                        — <strong><?= (int)($rev['rating_stars'] ?? 5) ?>/5 Stars</strong>
                        <?php if (!empty($rev['comment_text'])): ?>
                            : &ldquo;<?= htmlspecialchars((string)$rev['comment_text']) ?>&rdquo;
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="muted-note" style="margin:8px 0 0;">No guest ratings submitted yet.</p>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="filter-row">
            <div class="status-pills">
                <a href="reservations.php?status=All<?= $searchQuery !== '' ? '&q=' . urlencode($searchQuery) : '' ?>"
                   class="status-pill-link <?= $statusFilter === 'All' ? 'active' : '' ?>">All</a>
                <?php foreach ($allowedStatuses as $st): ?>
                    <a href="reservations.php?status=<?= urlencode($st) ?><?= $searchQuery !== '' ? '&q=' . urlencode($searchQuery) : '' ?>"
                       class="status-pill-link <?= $statusFilter === $st ? 'active' : '' ?>">
                        <?= htmlspecialchars($st) ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <form method="GET" action="reservations.php" class="search-form">
                <?php if ($statusFilter !== 'All'): ?>
                    <input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter) ?>">
                <?php endif; ?>
                <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search code, guest, or table...">
                <button type="submit" class="btn-sm">Filter</button>
            </form>
        </div>
    </div>

    <div class="card">
        <h2 style="margin-top:0;font-size:1.12rem;">Reservations (<?= count($reservations) ?>)</h2>
        <div style="overflow-x:auto;">
            <table class="res-table">
                <thead>
                    <tr>
                        <th>Code &amp; Schedule</th>
                        <th>Guest</th>
                        <th>Table &amp; Guests</th>
                        <th>Pre-Ordered Food, Modifiers &amp; Split</th>
                        <th>Downpayment &amp; Deposit</th>
                        <th>Status</th>
                        <th>Update Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($reservations)): ?>
                        <?php foreach ($reservations as $row): ?>
                            <?php
                                $rid = (int)($row['reservation_id'] ?? 0);
                                $currentStatus = (string)($row['status'] ?? 'Pending');
                                $preorders = $itemsByReservation[$rid] ?? [];
                                $preSubtotal = 0.0;
                                foreach ($preorders as $p) {
                                    $preSubtotal += (float)($p['line_total'] ?? ((int)($p['quantity'] ?? 0) * (float)($p['unit_price'] ?? 0)));
                                }
                                $notesVal = (string)($row['special_requests'] ?? $row['notes'] ?? $row['cancellation_note'] ?? '');
                                $splitRow = $splitsByReservation[$rid] ?? null;
                                $hoursUntil = bv_admin_res_hours_until_slot(
                                    (string)($row['reservation_date'] ?? ''),
                                    (string)($row['slot_start'] ?? '')
                                );
                                $payInfo = bv_admin_parse_payment_info($row);
                            ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars((string)($row['reservation_code'] ?? '')) ?></strong>
                                    <div class="muted-note"><?= htmlspecialchars((string)($row['reservation_date'] ?? '')) ?></div>
                                    <div class="muted-note"><?= formatSlotRange((string)($row['slot_start'] ?? ''), (string)($row['slot_end'] ?? '')) ?></div>
                                    <?php if ($hoursUntil !== null): ?>
                                        <?php if ($hoursUntil >= 24.0): ?>
                                            <span class="window-tag-ok">&ge; 24h before slot</span>
                                        <?php elseif ($hoursUntil > 0.0): ?>
                                            <span class="window-tag-warn">&lt; 24h until slot</span>
                                        <?php else: ?>
                                            <span class="window-tag-warn">Past / started slot</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars((string)($row['customer_name'] ?? '')) ?></strong>
                                    <div class="muted-note"><?= htmlspecialchars((string)($row['customer_phone'] ?? '')) ?></div>
                                    <div class="muted-note"><?= htmlspecialchars((string)($row['customer_email'] ?? '')) ?></div>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars((string)($row['table_code'] ?? 'TBA')) ?></strong>
                                    <?php if (!empty($row['table_category'])): ?>
                                        <span class="muted-note">(<?= htmlspecialchars((string)$row['table_category']) ?>)</span>
                                    <?php endif; ?>
                                    <div class="muted-note"><?= (int)($row['guest_count'] ?? 0) ?> guests</div>
                                </td>
                                <td style="min-width:240px;">
                                    <?php if (!empty($preorders)): ?>
                                        <div class="preorder-box">
                                            <ul>
                                                <?php foreach ($preorders as $p): ?>
                                                    <li>
                                                        <?= htmlspecialchars((string)($p['item_name'] ?? 'Item')) ?>
                                                        &times; <?= (int)($p['quantity'] ?? 1) ?>
                                                        (&#8369;<?= number_format((float)($p['line_total'] ?? 0), 2) ?>)
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                            <div class="preorder-subtotal">Subtotal: &#8369;<?= number_format($preSubtotal, 2) ?></div>
                                            <?php if ($splitRow !== null): ?>
                                                <div class="extra-meta">
                                                    <strong>Bill Split:</strong> <?= strtoupper(htmlspecialchars((string)($splitRow['split_mode'] ?? $splitRow['mode'] ?? 'even'))) ?>
                                                    (<?= (int)($splitRow['guest_count'] ?? 2) ?> diners, &#8369;<?= number_format((float)($splitRow['total_amount'] ?? $preSubtotal), 2) ?>)
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($notesVal !== ''): ?>
                                                <div class="extra-meta"><?= htmlspecialchars($notesVal) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="muted-note">No pre-order items</span>
                                        <?php if ($notesVal !== ''): ?>
                                            <div class="extra-meta"><?= htmlspecialchars($notesVal) ?></div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td style="min-width:195px;" class="pay-summary">
                                    <?php if ($payInfo['is_paid']): ?>
                                        <span class="badge-paid">Paid</span>
                                    <?php else: ?>
                                        <span class="badge-unpaid">Pending DP</span>
                                    <?php endif; ?>

                                    <?php if ($payInfo['dp_amount'] !== null): ?>
                                        <div style="margin-top:4px;"><strong>DP:</strong> &#8369;<?= number_format($payInfo['dp_amount'], 2) ?></div>
                                    <?php endif; ?>
                                    <?php if ($payInfo['res_fee'] !== null): ?>
                                        <div class="muted-note">Res Fee: &#8369;<?= number_format($payInfo['res_fee'], 2) ?></div>
                                    <?php endif; ?>
                                    <?php if ($payInfo['sec_deposit'] !== null && $payInfo['sec_deposit'] > 0): ?>
                                        <div class="muted-note">
                                            Sec Dep: &#8369;<?= number_format($payInfo['sec_deposit'], 2) ?>
                                            (<strong><?= htmlspecialchars($payInfo['deposit_status']) ?></strong>)
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($payInfo['qr_ref'] !== ''): ?>
                                        <div class="muted-note">QR Ref: <strong><?= htmlspecialchars($payInfo['qr_ref']) ?></strong></div>
                                    <?php endif; ?>

                                    <?php if (!$payInfo['is_paid']): ?>
                                        <form method="POST" action="reservations.php" style="margin-top:6px;">
                                            <input type="hidden" name="action" value="mark_dp_paid">
                                            <input type="hidden" name="reservation_id" value="<?= $rid ?>">
                                            <input type="hidden" name="return_status" value="<?= htmlspecialchars($statusFilter) ?>">
                                            <input type="hidden" name="return_q" value="<?= htmlspecialchars($searchQuery) ?>">
                                            <button type="submit" class="btn-paid">Mark DP Paid</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($payInfo['sec_deposit'] !== null && $payInfo['sec_deposit'] > 0): ?>
                                        <form method="POST" action="reservations.php" style="margin-top:6px;display:flex;gap:4px;flex-wrap:wrap;">
                                            <input type="hidden" name="action" value="update_deposit_status">
                                            <input type="hidden" name="reservation_id" value="<?= $rid ?>">
                                            <input type="hidden" name="return_status" value="<?= htmlspecialchars($statusFilter) ?>">
                                            <input type="hidden" name="return_q" value="<?= htmlspecialchars($searchQuery) ?>">
                                            <button type="submit" name="deposit_action" value="Refunded" class="btn-dep-soft">Refund Dep</button>
                                            <button type="submit" name="deposit_action" value="Forfeited" class="btn-dep-soft">Forfeit Dep</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?= htmlspecialchars($currentStatus) ?></strong></td>
                                <td>
                                    <form method="POST" action="reservations.php" class="inline-status-form">
                                        <input type="hidden" name="action" value="update_status">
                                        <input type="hidden" name="reservation_id" value="<?= $rid ?>">
                                        <input type="hidden" name="return_status" value="<?= htmlspecialchars($statusFilter) ?>">
                                        <input type="hidden" name="return_q" value="<?= htmlspecialchars($searchQuery) ?>">
                                        <select name="status">
                                            <?php foreach ($allowedStatuses as $st): ?>
                                                <option value="<?= htmlspecialchars($st) ?>" <?= $currentStatus === $st ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($st) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn-sm">Save</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" style="text-align:center;padding:24px;color:#5F6B7C;">No reservations found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
