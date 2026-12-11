<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/db.php';
if (file_exists(__DIR__ . '/config/unique_features.php')) {
    require_once __DIR__ . '/config/unique_features.php';
}

if (!isset($_SESSION['bv_preorder_bag']) || !is_array($_SESSION['bv_preorder_bag'])) {
    $_SESSION['bv_preorder_bag'] = [];
}
if (!isset($_SESSION['bv_bill_split']) || !is_array($_SESSION['bv_bill_split'])) {
    $_SESSION['bv_bill_split'] = [
        'mode'             => 'even',
        'guests'           => 2,
        'payer_diner'      => 1,
        'selected_indices' => [],
        'custom_shares'    => [0.0, 0.0],
    ];
}
if (!isset($_SESSION['bv_reservation_records']) || !is_array($_SESSION['bv_reservation_records'])) {
    $_SESSION['bv_reservation_records'] = [];
}

function bv_reserve_columns(PDO $pdo, string $table): array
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
        // Table may not exist yet
    }
    return $cols;
}

function bv_reserve_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table));
        return ($stmt && $stmt->rowCount() > 0);
    } catch (Throwable $e) {
        return false;
    }
}

function bv_reserve_sync_stock(PDO $pdo): void
{
    if (function_exists('bv_sync_menu_stock_availability')) {
        try {
            bv_sync_menu_stock_availability($pdo);
            return;
        } catch (Throwable $e) {
            // Fallback below
        }
    }

    if (!bv_reserve_table_exists($pdo, 'menu_items') || !bv_reserve_table_exists($pdo, 'menu_item_ingredients') || !bv_reserve_table_exists($pdo, 'ingredients')) {
        return;
    }

    try {
        $menuCols = bv_reserve_columns($pdo, 'menu_items');
        if (!in_array('is_sold_out', $menuCols, true)) {
            return;
        }
        $idCol = in_array('item_id', $menuCols, true) ? 'item_id' : (in_array('id', $menuCols, true) ? 'id' : $menuCols[0]);
        $ingCols = bv_reserve_columns($pdo, 'ingredients');
        $ingIdCol = in_array('ingredient_id', $ingCols, true) ? 'ingredient_id' : 'id';
        $stockCol = in_array('stock_qty', $ingCols, true) ? 'stock_qty' : 'stock_quantity';

        $pdo->exec("
            UPDATE menu_items m
            SET m.is_sold_out = CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM menu_item_ingredients mii
                    INNER JOIN ingredients i ON mii.ingredient_id = i.`{$ingIdCol}`
                    WHERE mii.item_id = m.`{$idCol}`
                      AND COALESCE(i.`{$stockCol}`, 0) < COALESCE(mii.qty_required, 1)
                ) THEN 1
                ELSE 0
            END
            WHERE EXISTS (
                SELECT 1
                FROM menu_item_ingredients mii2
                WHERE mii2.item_id = m.`{$idCol}`
            )
        ");
    } catch (Throwable $e) {
        // Non-fatal
    }
}

function bv_normalize_time_to_db(string $rawTime): ?string
{
    $rawTime = trim($rawTime);
    if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $rawTime, $m)) {
        $sec = isset($m[3]) ? $m[3] : '00';
        return sprintf('%02d:%02d:%02d', (int)$m[1], (int)$m[2], (int)$sec);
    }
    return null;
}

function bv_time_db_to_seconds(string $timeDb): int
{
    $parts = explode(':', $timeDb);
    return ((int)($parts[0] ?? 0) * 3600) + ((int)($parts[1] ?? 0) * 60) + (int)($parts[2] ?? 0);
}

function bv_compute_auto_end_time_hhmm(string $startDb, string $operatingEndDb = '22:00:00', int $durationSeconds = 7200): string
{
    $startSec = bv_time_db_to_seconds($startDb);
    $closeSec = bv_time_db_to_seconds($operatingEndDb);
    $endSec = min($closeSec, $startSec + $durationSeconds);
    if ($endSec <= $startSec) {
        $endSec = min($closeSec, $startSec + 3600);
    }
    $h = (int)floor($endSec / 3600);
    $m = (int)floor(($endSec % 3600) / 60);
    return sprintf('%02d:%02d', $h, $m);
}

function bv_table_has_conflict(PDO $pdo, int $tableId, string $resDate, string $startDb, string $endDb): bool
{
    if ($tableId <= 0 || !bv_reserve_table_exists($pdo, 'reservations')) {
        return false;
    }

    $rCols = bv_reserve_columns($pdo, 'reservations');
    if (!in_array('table_id', $rCols, true) || !in_array('reservation_date', $rCols, true)) {
        return false;
    }

    $whereParts = [
        '`table_id` = :table_id',
        '`reservation_date` = :res_date',
    ];
    $params = [
        ':table_id' => $tableId,
        ':res_date' => $resDate,
    ];

    if (in_array('status', $rCols, true)) {
        $whereParts[] = "COALESCE(`status`, 'Pending') NOT IN ('Cancelled', 'Rejected', 'No-show', 'Completed')";
    }

    if (in_array('slot_start', $rCols, true) && in_array('slot_end', $rCols, true)) {
        $whereParts[] = '(`slot_start` < :req_end AND `slot_end` > :req_start)';
        $params[':req_start'] = $startDb;
        $params[':req_end'] = $endDb;
    } elseif (in_array('slot_start', $rCols, true)) {
        $whereParts[] = '`slot_start` = :req_start';
        $params[':req_start'] = $startDb;
    }

    $sql = 'SELECT COUNT(*) FROM `reservations` WHERE ' . implode(' AND ', $whereParts);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ((int)$stmt->fetchColumn() > 0);
}

/**
 * Rates:
 * - Standard: ₱0
 * - Family: ₱500
 * - VIP: ₱2,500 base + ₱300 per head for additional guests beyond included VIP capacity
 */
function bv_calculate_reservation_fees(?array $tableRow, int $guestCount, float $preorderSubtotal): array
{
    $cat = strtolower(trim((string)($tableRow['category'] ?? 'standard')));
    $dbBaseFee = isset($tableRow['base_fee']) ? (float)$tableRow['base_fee'] : 0.0;
    $includedCap = isset($tableRow['max_capacity']) && (int)$tableRow['max_capacity'] > 0
        ? (int)$tableRow['max_capacity']
        : 10;

    $extraGuests = 0;
    $extraGuestFee = 0.0;

    if (strpos($cat, 'vip') !== false) {
        $baseReservationFee = $dbBaseFee > 0 ? $dbBaseFee : 2500.0;
        if ($guestCount > $includedCap) {
            $extraGuests = $guestCount - $includedCap;
            $extraGuestFee = $extraGuests * 300.0;
        }
        $securityDeposit = 1000.0;
    } elseif (strpos($cat, 'family') !== false || strpos($cat, 'function') !== false) {
        $baseReservationFee = $dbBaseFee > 0 ? $dbBaseFee : 500.0;
        $securityDeposit = 500.0;
    } else {
        $baseReservationFee = $dbBaseFee > 0 ? $dbBaseFee : 0.0;
        $securityDeposit = $guestCount >= 6 ? 500.0 : 0.0;
    }

    $baseReservationFee = round($baseReservationFee, 2);
    $extraGuestFee = round($extraGuestFee, 2);
    $reservationFee = round($baseReservationFee + $extraGuestFee, 2);
    $securityDeposit = round($securityDeposit, 2);
    $preorderDeposit = round(max(0.0, $preorderSubtotal) * 0.50, 2);
    $totalDownpayment = round($reservationFee + $securityDeposit + $preorderDeposit, 2);

    return [
        'category_label'       => $tableRow ? (string)($tableRow['category'] ?? 'Standard') : 'Auto-Assign / Standard',
        'included_capacity'    => $includedCap,
        'base_reservation_fee' => $baseReservationFee,
        'extra_guests'         => $extraGuests,
        'extra_guest_fee'      => $extraGuestFee,
        'reservation_fee'      => $reservationFee,
        'security_deposit'     => $securityDeposit,
        'preorder_deposit'     => $preorderDeposit,
        'total_downpayment'    => $totalDownpayment,
    ];
}

$qrChannels = [
    'GCash QR' => [
        'label'    => 'GCash QR',
        'channel'  => 'GCash',
        'merchant' => 'Bella Vista Dining (GCash)',
        'image'    => file_exists(__DIR__ . '/assets/images/qr-maya.jpg') ? 'assets/images/qr-maya.jpg' : '',
    ],
    'Maya QR' => [
        'label'    => 'Maya QR',
        'channel'  => 'Maya',
        'merchant' => 'Bella Vista Dining (Maya)',
        'image'    => file_exists(__DIR__ . '/assets/images/qr-gcash.jpg') ? 'assets/images/qr-gcash.jpg' : '',
    ],
];

$sessCust = (!empty($_SESSION['bv_customer']) && is_array($_SESSION['bv_customer'])) ? $_SESSION['bv_customer'] : [];
$sessUserId = (int)($sessCust['id'] ?? ($_SESSION['user_id'] ?? 0));
$sessEmail = trim((string)($sessCust['email'] ?? ($_SESSION['user_email'] ?? '')));
$sessName = trim((string)($sessCust['name'] ?? ($_SESSION['user_name'] ?? '')));

$bagItems = $_SESSION['bv_preorder_bag'];
$preorderSubtotal = 0.0;
foreach ($bagItems as $b) {
    $preorderSubtotal += (float)($b['line_total'] ?? ((float)($b['unit_price'] ?? 0) * (int)($b['qty'] ?? 1)));
}
$preorderSubtotal = round($preorderSubtotal, 2);

$splitCfg = $_SESSION['bv_bill_split'];
$splitMode = (string)($splitCfg['mode'] ?? 'even');
if (!in_array($splitMode, ['even', 'full_table', 'by_item', 'custom'], true)) {
    $splitMode = 'even';
}
$splitGuests = max(1, min(20, (int)($splitCfg['guests'] ?? 2)));
$payerDiner = ($splitMode === 'full_table') ? 1 : max(1, min($splitGuests, (int)($splitCfg['payer_diner'] ?? 1)));
$selectedIndices = array_values(array_filter((array)($splitCfg['selected_indices'] ?? []), static function ($i) use ($bagItems) {
    return isset($bagItems[(int)$i]);
}));
$customShares = [];
for ($g = 0; $g < $splitGuests; $g++) {
    $customShares[] = isset($splitCfg['custom_shares'][$g]) ? max(0.0, round((float)$splitCfg['custom_shares'][$g], 2)) : 0.0;
}

$selectedItemsTotal = 0.0;
foreach ($selectedIndices as $idx) {
    $selectedItemsTotal += (float)($bagItems[$idx]['line_total'] ?? 0);
}
$selectedItemsTotal = round($selectedItemsTotal, 2);
$evenSharePerGuest = $splitGuests > 0 ? round($preorderSubtotal / $splitGuests, 2) : 0.0;
$customAssignedTotal = round(array_sum($customShares), 2);
$customRemainingDiff = round($preorderSubtotal - $customAssignedTotal, 2);

$ambienceZones = [];
$tablesList = [];
$tablesById = [];
try {
    if (function_exists('bv_ensure_unique_feature_tables')) {
        bv_ensure_unique_feature_tables($pdo);
    }
    if (bv_reserve_table_exists($pdo, 'ambience_settings')) {
        $ambienceZones = $pdo->query("SELECT * FROM ambience_settings ORDER BY setting_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }
    if (bv_reserve_table_exists($pdo, 'tables')) {
        $tCols = bv_reserve_columns($pdo, 'tables');
        $whereActive = in_array('is_active', $tCols, true) ? 'WHERE COALESCE(is_active, 1) = 1' : '';
        $tablesList = $pdo->query("SELECT * FROM tables {$whereActive} ORDER BY table_id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tablesList as $tb) {
            $tIdKey = (int)($tb['table_id'] ?? 0);
            if ($tIdKey > 0) {
                $tablesById[$tIdKey] = $tb;
            }
        }
    }
} catch (Throwable $e) {
    // Non-fatal
}

$defaultDateObj = new DateTime('today');
if ($defaultDateObj->format('N') === '1') {
    $defaultDateObj->modify('+1 day');
}
$defaultDateStr = $defaultDateObj->format('Y-m-d');

$operatingStartDb = '10:00:00';
$operatingEndDb = '22:00:00';
$maxDurationSeconds = 2 * 3600;

$notice = '';
$error = '';
$createdRecord = null;

$formCustomerName = $sessName;
$formCustomerPhone = '';
$formCustomerEmail = $sessEmail;
$formResDate = $defaultDateStr;
$formSlotStart = '18:00';
$formSlotEnd = bv_compute_auto_end_time_hhmm('18:00:00', $operatingEndDb, $maxDurationSeconds);
$formGuestCount = $splitGuests;
$formTableId = 0;
$formZoneName = (string)($ambienceZones[0]['zone_name'] ?? 'Main Dining Hall');
$formPaymentMethod = 'GCash QR';
$formPaymentRef = '';
$formSpecialRequests = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_reservation') {
    $customerName = trim((string)($_POST['customer_name'] ?? ''));
    $customerPhone = trim((string)($_POST['customer_phone'] ?? ''));
    $customerEmail = trim((string)($_POST['customer_email'] ?? ''));
    if ($customerEmail === '' && $sessEmail !== '') {
        $customerEmail = $sessEmail;
    }
    $resDate = trim((string)($_POST['reservation_date'] ?? ''));
    $slotStart = trim((string)($_POST['slot_start'] ?? '18:00'));
    $slotStartDb = bv_normalize_time_to_db($slotStart);
    $slotEnd = $slotStartDb !== null
        ? bv_compute_auto_end_time_hhmm($slotStartDb, $operatingEndDb, $maxDurationSeconds)
        : '20:00';
    $slotEndDb = bv_normalize_time_to_db($slotEnd);
    $guestCount = max(1, min(30, (int)($_POST['guest_count'] ?? $splitGuests)));
    $tableId = (int)($_POST['table_id'] ?? 0);
    $zoneName = trim((string)($_POST['zone_name'] ?? ($ambienceZones[0]['zone_name'] ?? 'Main Dining Hall')));
    $reqMethod = trim((string)($_POST['payment_method'] ?? 'GCash QR'));
    $paymentMethod = isset($qrChannels[$reqMethod]) ? $reqMethod : 'GCash QR';
    $paymentRef = trim((string)($_POST['payment_ref'] ?? ''));
    $specialRequests = trim((string)($_POST['special_requests'] ?? ''));

    $formCustomerName = $customerName;
    $formCustomerPhone = $customerPhone;
    $formCustomerEmail = $customerEmail;
    $formResDate = $resDate !== '' ? $resDate : $defaultDateStr;
    $formSlotStart = $slotStart;
    $formSlotEnd = $slotEnd;
    $formGuestCount = $guestCount;
    $formTableId = $tableId;
    $formZoneName = $zoneName;
    $formPaymentMethod = $paymentMethod;
    $formPaymentRef = $paymentRef;
    $formSpecialRequests = $specialRequests;

    $parsedDate = DateTime::createFromFormat('Y-m-d', $resDate);
    $isDateValid = $parsedDate && $parsedDate->format('Y-m-d') === $resDate;
    $todayMidnight = new DateTime('today');

    $previewFees = bv_calculate_reservation_fees($tablesById[$tableId] ?? null, $guestCount, $preorderSubtotal);

    if ($customerName === '' || $customerPhone === '' || $resDate === '') {
        $error = 'Please fill in your name, phone number, and reservation date.';
    } elseif (!$isDateValid) {
        $error = 'Please select a valid reservation date.';
    } elseif ($parsedDate < $todayMidnight) {
        $error = 'Reservation date cannot be in the past. Please choose today or an upcoming date.';
    } elseif ($parsedDate->format('N') === '1') {
        $error = 'Sorry, Bella Vista Dining is closed every Monday. Please select a date from Tuesday to Sunday.';
    } elseif ($slotStartDb === null || $slotEndDb === null) {
        $error = 'Please enter a valid start time.';
    } elseif ($slotStartDb < $operatingStartDb || $slotStartDb > $operatingEndDb || $slotEndDb < $operatingStartDb || $slotEndDb > $operatingEndDb) {
        $error = 'Reservations are only allowed within operating hours (10:00 AM – 10:00 PM).';
    } elseif ($slotStartDb >= $slotEndDb) {
        $error = 'Please select an earlier start time so a 2-hour slot fits before 10:00 PM.';
    } elseif ((bv_time_db_to_seconds($slotEndDb) - bv_time_db_to_seconds($slotStartDb)) > $maxDurationSeconds) {
        $error = 'Reservation duration cannot exceed 2 hours.';
    } elseif ($previewFees['total_downpayment'] > 0 && (strlen($paymentRef) < 5 || !preg_match('/[A-Za-z0-9]/', $paymentRef))) {
        $error = 'Please scan the ' . $paymentMethod . ' code and enter a valid payment reference number (at least 5 characters) for the required downpayment (₱' . number_format($previewFees['total_downpayment'], 2) . ').';
    } else {
        $resolvedTableId = 0;

        if ($tableId > 0) {
            if (bv_table_has_conflict($pdo, $tableId, $resDate, $slotStartDb, $slotEndDb)) {
                $tableLabel = 'Selected table';
                foreach ($tablesList as $tb) {
                    if ((int)($tb['table_id'] ?? 0) === $tableId) {
                        $tableLabel = (string)($tb['table_code'] ?? $tb['table_name'] ?? ('Table #' . $tableId));
                        break;
                    }
                }
                $error = "{$tableLabel} is already reserved on {$resDate} during {$slotStart}–{$slotEnd}. Please select another table or time slot.";
            } else {
                $resolvedTableId = $tableId;
            }
        } else {
            $allCandidates = $tablesList;
            if (empty($allCandidates) && bv_reserve_table_exists($pdo, 'tables')) {
                try {
                    $allCandidates = $pdo->query("SELECT * FROM tables ORDER BY table_id ASC")->fetchAll(PDO::FETCH_ASSOC);
                } catch (Throwable $e) {
                    $allCandidates = [];
                }
            }

            if (!empty($allCandidates)) {
                $preferredPool = [];
                $fallbackPool = [];

                foreach ($allCandidates as $cand) {
                    $cId = (int)($cand['table_id'] ?? 0);
                    if ($cId <= 0) {
                        continue;
                    }
                    $maxCap = isset($cand['max_capacity']) ? (int)$cand['max_capacity'] : 0;
                    if ($maxCap > 0 && $maxCap >= $guestCount) {
                        $preferredPool[] = $cId;
                    } else {
                        $fallbackPool[] = $cId;
                    }
                }

                $orderedPool = array_values(array_unique(array_merge($preferredPool, $fallbackPool)));
                foreach ($orderedPool as $candId) {
                    if (!bv_table_has_conflict($pdo, $candId, $resDate, $slotStartDb, $slotEndDb)) {
                        $resolvedTableId = $candId;
                        break;
                    }
                }

                if ($resolvedTableId <= 0) {
                    $error = "All tables are fully booked on {$resDate} during {$slotStart}–{$slotEnd}. Please choose a different time slot or date.";
                }
            }
        }
    }

    if ($error === '') {
        $finalFees = bv_calculate_reservation_fees($tablesById[$resolvedTableId] ?? null, $guestCount, $preorderSubtotal);
        $resCode = 'BV-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));

        $modifierSummaryParts = [];
        foreach ($bagItems as $b) {
            $mLabel = (string)($b['modifier_label'] ?? 'Standard Preparation');
            $mDelta = (float)($b['modifier_delta'] ?? 0);
            $modifierSummaryParts[] = ((int)($b['qty'] ?? 1)) . 'x ' . (string)($b['dish_name'] ?? 'Dish') . ' [' . $mLabel . ($mDelta > 0 ? ' +₱' . number_format($mDelta, 2) : '') . ']';
        }

        if ($splitMode === 'full_table') {
            $splitSummaryText = "Full Table (Diner {$payerDiner} pays all): ₱" . number_format($preorderSubtotal, 2);
        } elseif ($splitMode === 'even') {
            $splitSummaryText = "Even Split ({$splitGuests} diners): ₱" . number_format($evenSharePerGuest, 2) . " each";
        } elseif ($splitMode === 'by_item') {
            $remShare = max(0.0, round($preorderSubtotal - $selectedItemsTotal, 2));
            $splitSummaryText = "By Selected Items: Diner 1 ₱" . number_format($selectedItemsTotal, 2) . " | Others ₱" . number_format($remShare, 2);
        } else {
            $splitSummaryText = "Custom Amount (" . count($customShares) . " diners): Assigned ₱" . number_format($customAssignedTotal, 2) . " (Diff: ₱" . number_format($customRemainingDiff, 2) . ")";
        }

        $feeSummaryText = 'Res Fee: ₱' . number_format($finalFees['reservation_fee'], 2)
            . ($finalFees['extra_guests'] > 0 ? " (incl. +{$finalFees['extra_guests']} VIP extra guest @ ₱300 = ₱" . number_format($finalFees['extra_guest_fee'], 2) . ')' : '')
            . ' | Sec Deposit: ₱' . number_format($finalFees['security_deposit'], 2)
            . ($finalFees['preorder_deposit'] > 0 ? ' | Pre-Order 50% DP: ₱' . number_format($finalFees['preorder_deposit'], 2) : '')
            . ' | Total Downpayment: ₱' . number_format($finalFees['total_downpayment'], 2)
            . ' via ' . $paymentMethod
            . ($paymentRef !== '' ? ' (Ref: ' . $paymentRef . ')' : '');

        $combinedNotes = $specialRequests;
        if (!empty($modifierSummaryParts)) {
            $combinedNotes .= ($combinedNotes !== '' ? ' | ' : '') . 'Modifiers: ' . implode('; ', $modifierSummaryParts);
        }
        $combinedNotes .= ($combinedNotes !== '' ? ' | ' : '') . 'Zone: ' . $zoneName . ' | Split: ' . $splitSummaryText . ' | ' . $feeSummaryText;

        $candidateMap = [
            'reservation_code'  => $resCode,
            'user_id'           => $sessUserId > 0 ? $sessUserId : null,
            'customer_name'     => $customerName,
            'customer_phone'    => $customerPhone,
            'customer_email'    => $customerEmail,
            'reservation_date'  => $resDate,
            'slot_start'        => $slotStartDb,
            'slot_end'          => $slotEndDb,
            'guest_count'       => $guestCount,
            'table_id'          => $resolvedTableId > 0 ? $resolvedTableId : null,
            'status'            => 'Pending',
            'special_requests'  => $combinedNotes,
            'notes'             => $combinedNotes,
            'preorder_total'    => $preorderSubtotal,
            'consumable_credit' => $finalFees['reservation_fee'],
            'reservation_fee'   => $finalFees['reservation_fee'],
            'security_deposit'  => $finalFees['security_deposit'],
            'downpayment_amount'=> $finalFees['total_downpayment'],
            'payment_method'    => $paymentMethod,
            'payment_reference' => $paymentRef,
        ];

        $insertedResId = 0;
        $startedTx = false;

        try {
            if (function_exists('bv_ensure_unique_feature_tables')) {
                bv_ensure_unique_feature_tables($pdo);
            }

            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }

            if ($resolvedTableId > 0 && bv_table_has_conflict($pdo, $resolvedTableId, $resDate, $slotStartDb, $slotEndDb)) {
                throw new RuntimeException("This table was just reserved for {$resDate} ({$slotStart}–{$slotEnd}). Please pick another table or time slot.");
            }

            if (bv_reserve_table_exists($pdo, 'reservations')) {
                $rCols = bv_reserve_columns($pdo, 'reservations');
                $insertCols = [];
                $insertParams = [];
                $execVals = [];

                foreach ($candidateMap as $col => $val) {
                    if (in_array($col, $rCols, true)) {
                        $insertCols[] = "`{$col}`";
                        $ph = ':' . $col;
                        $insertParams[] = $ph;
                        $execVals[$ph] = $val;
                    }
                }

                if (!empty($insertCols)) {
                    $sqlRes = "INSERT INTO reservations (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $insertParams) . ")";
                    $stmtRes = $pdo->prepare($sqlRes);
                    $stmtRes->execute($execVals);
                    $insertedResId = (int)$pdo->lastInsertId();
                }
            }

            if ($insertedResId > 0 && !empty($bagItems) && bv_reserve_table_exists($pdo, 'reservation_items')) {
                $riCols = bv_reserve_columns($pdo, 'reservation_items');
                $insRi = $pdo->prepare("
                    INSERT INTO reservation_items (reservation_id, item_name, quantity, unit_price, line_total)
                    VALUES (:reservation_id, :item_name, :quantity, :unit_price, :line_total)
                ");
                foreach ($bagItems as $b) {
                    $q = max(1, (int)($b['qty'] ?? 1));
                    $uPrice = (float)($b['unit_price'] ?? 0);
                    $lTotal = (float)($b['line_total'] ?? ($q * $uPrice));
                    $dNameWithMod = (string)($b['dish_name'] ?? 'Dish');
                    if (!empty($b['modifier_label'])) {
                        $dNameWithMod .= ' (' . (string)$b['modifier_label'] . ')';
                    }
                    if (in_array('reservation_id', $riCols, true) && in_array('item_name', $riCols, true)) {
                        $insRi->execute([
                            ':reservation_id' => $insertedResId,
                            ':item_name'      => $dNameWithMod,
                            ':quantity'       => $q,
                            ':unit_price'     => $uPrice,
                            ':line_total'     => $lTotal,
                        ]);
                    }
                }
            }

            if (!empty($bagItems) && bv_reserve_table_exists($pdo, 'orders')) {
                $oCols = bv_reserve_columns($pdo, 'orders');
                $oInsertCols = [];
                $oPlaceholders = [];
                $oExec = [];
                $orderCode = 'ORD-' . $resCode . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                $orderCandidate = [
                    'order_code'     => $orderCode,
                    'reservation_id' => $insertedResId > 0 ? $insertedResId : null,
                    'table_id'       => $resolvedTableId > 0 ? $resolvedTableId : null,
                    'customer_name'  => $customerName,
                    'subtotal'       => $preorderSubtotal,
                    'total_amount'   => $preorderSubtotal,
                    'status'         => 'Pending',
                ];
                foreach ($orderCandidate as $c => $v) {
                    if (in_array($c, $oCols, true)) {
                        $oInsertCols[] = "`{$c}`";
                        $ph = ':' . $c;
                        $oPlaceholders[] = $ph;
                        $oExec[$ph] = $v;
                    }
                }
                if (!empty($oInsertCols)) {
                    $stmtOrd = $pdo->prepare("INSERT INTO orders (" . implode(', ', $oInsertCols) . ") VALUES (" . implode(', ', $oPlaceholders) . ")");
                    $stmtOrd->execute($oExec);
                    $orderId = (int)$pdo->lastInsertId();

                    if ($orderId > 0 && bv_reserve_table_exists($pdo, 'order_items')) {
                        $oiCols = bv_reserve_columns($pdo, 'order_items');
                        $oiIdCol = in_array('order_item_id', $oiCols, true) ? 'order_item_id' : (in_array('id', $oiCols, true) ? 'id' : null);

                        foreach ($bagItems as $b) {
                            $itemIdVal = (int)($b['item_id'] ?? 0);
                            $qtyVal = max(1, (int)($b['qty'] ?? 1));
                            $unitVal = (float)($b['unit_price'] ?? 0);
                            $lineVal = (float)($b['line_total'] ?? ($qtyVal * $unitVal));
                            $modLabelVal = (string)($b['modifier_label'] ?? 'Standard Preparation');
                            $modDeltaVal = (float)($b['modifier_delta'] ?? 0);
                            $dishNameVal = (string)($b['dish_name'] ?? 'Dish');

                            $rowMap = [
                                'order_id'           => $orderId,
                                'item_id'            => $itemIdVal > 0 ? $itemIdVal : null,
                                'menu_item_id'       => $itemIdVal > 0 ? $itemIdVal : null,
                                'item_name'          => $dishNameVal,
                                'item_name_snapshot' => $dishNameVal,
                                'quantity'           => $qtyVal,
                                'qty'                => $qtyVal,
                                'unit_price'         => $unitVal,
                                'line_total'         => $lineVal,
                                'modifier_label'     => $modLabelVal,
                                'price_delta'        => $modDeltaVal,
                            ];

                            $fCols = [];
                            $fPhs = [];
                            $fVals = [];
                            foreach ($rowMap as $colName => $colVal) {
                                if (in_array($colName, $oiCols, true)) {
                                    $fCols[] = "`{$colName}`";
                                    $ph = ':' . $colName;
                                    $fPhs[] = $ph;
                                    $fVals[$ph] = $colVal;
                                }
                            }
                            if (!empty($fCols)) {
                                $stmtOi = $pdo->prepare("INSERT INTO order_items (" . implode(', ', $fCols) . ") VALUES (" . implode(', ', $fPhs) . ")");
                                $stmtOi->execute($fVals);
                                $orderItemId = (int)$pdo->lastInsertId();

                                if ($orderItemId > 0 && $oiIdCol !== null && bv_reserve_table_exists($pdo, 'order_item_modifiers')) {
                                    $oimCols = bv_reserve_columns($pdo, 'order_item_modifiers');
                                    $mMap = [
                                        $oiIdCol         => $orderItemId,
                                        'order_item_id'  => $orderItemId,
                                        'modifier_name'  => $modLabelVal,
                                        'modifier_label' => $modLabelVal,
                                        'price_delta'    => $modDeltaVal,
                                        'extra_price'    => $modDeltaVal,
                                    ];
                                    $mCols = [];
                                    $mPhs = [];
                                    $mVals = [];
                                    foreach ($mMap as $mc => $mv) {
                                        if (in_array($mc, $oimCols, true) && !in_array("`{$mc}`", $mCols, true)) {
                                            $mCols[] = "`{$mc}`";
                                            $ph = ':' . $mc;
                                            $mPhs[] = $ph;
                                            $mVals[$ph] = $mv;
                                        }
                                    }
                                    if (!empty($mCols)) {
                                        $stmtOim = $pdo->prepare("INSERT INTO order_item_modifiers (" . implode(', ', $mCols) . ") VALUES (" . implode(', ', $mPhs) . ")");
                                        $stmtOim->execute($mVals);
                                    }
                                }
                            }
                        }
                    }

                    if ($orderId > 0 && bv_reserve_table_exists($pdo, 'bill_splits')) {
                        $bsCols = bv_reserve_columns($pdo, 'bill_splits');
                        $bsMap = [
                            'order_id'       => $orderId,
                            'reservation_id' => $insertedResId > 0 ? $insertedResId : null,
                            'split_mode'     => $splitMode,
                            'mode'           => $splitMode,
                            'guest_count'    => $splitGuests,
                            'total_amount'   => $preorderSubtotal,
                            'split_details'  => json_encode([
                                'mode'             => $splitMode,
                                'guests'           => $splitGuests,
                                'payer_diner'      => $payerDiner,
                                'even_share'       => $evenSharePerGuest,
                                'selected_indices' => $selectedIndices,
                                'selected_total'   => $selectedItemsTotal,
                                'custom_shares'    => $customShares,
                            ]),
                        ];
                        $bCols = [];
                        $bPhs = [];
                        $bVals = [];
                        foreach ($bsMap as $bc => $bv) {
                            if (in_array($bc, $bsCols, true)) {
                                $bCols[] = "`{$bc}`";
                                $ph = ':' . $bc;
                                $bPhs[] = $ph;
                                $bVals[$ph] = $bv;
                            }
                        }
                        if (!empty($bCols)) {
                            $stmtBs = $pdo->prepare("INSERT INTO bill_splits (" . implode(', ', $bCols) . ") VALUES (" . implode(', ', $bPhs) . ")");
                            $stmtBs->execute($bVals);
                        }
                    }
                }
            }

            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }

            bv_reserve_sync_stock($pdo);

            $record = [
                'reservation_id' => $insertedResId,
                'reservation_code' => $resCode,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'customer_email' => $customerEmail,
                'reservation_date' => $resDate,
                'slot_start' => $slotStartDb,
                'slot_end' => $slotEndDb,
                'guest_count' => $guestCount,
                'table_id' => $resolvedTableId,
                'zone_name' => $zoneName,
                'status' => 'Pending',
                'preorder_items' => $bagItems,
                'preorder_subtotal' => $preorderSubtotal,
                'fees' => $finalFees,
                'payment_method' => $paymentMethod,
                'payment_ref' => $paymentRef,
                'bill_split' => [
                    'mode'             => $splitMode,
                    'guests'           => $splitGuests,
                    'payer_diner'      => $payerDiner,
                    'even_share'       => $evenSharePerGuest,
                    'selected_indices' => $selectedIndices,
                    'selected_total'   => $selectedItemsTotal,
                    'custom_shares'    => $customShares,
                    'summary_text'     => $splitSummaryText,
                ],
                'notes' => $combinedNotes,
            ];

            $_SESSION['bv_last_reservation'] = $record;
            $_SESSION['bv_reservation_records'][$resCode] = $record;
            $_SESSION['bv_preorder_bag'] = [];
            $_SESSION['bv_bill_split']['selected_indices'] = [];

            $bagItems = [];
            $preorderSubtotal = 0.0;
            $createdRecord = $record;
            $notice = "Reservation {$resCode} submitted! Downpayment breakdown, pre-order modifiers, and bill split details were recorded (payment reference pending staff verification).";

            $formCustomerName = $sessName;
            $formCustomerPhone = '';
            $formCustomerEmail = $sessEmail;
            $formResDate = $defaultDateStr;
            $formSlotStart = '18:00';
            $formSlotEnd = bv_compute_auto_end_time_hhmm('18:00:00', $operatingEndDb, $maxDurationSeconds);
            $formGuestCount = $splitGuests;
            $formTableId = 0;
            $formPaymentRef = '';
            $formSpecialRequests = '';
        } catch (Throwable $e) {
            try {
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable $rbErr) {
                // Ignore
            }
            $error = 'Unable to complete reservation: ' . $e->getMessage();
        }
    }
}

$initialFees = bv_calculate_reservation_fees($tablesById[$formTableId] ?? null, $formGuestCount, $preorderSubtotal);
$activeQrCfg = $qrChannels[$formPaymentMethod] ?? $qrChannels['GCash QR'];
$initialQrSrc = $activeQrCfg['image'] !== ''
    ? $activeQrCfg['image']
    : ('https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=' . urlencode(strtoupper($activeQrCfg['channel']) . '-BELLAVISTA-DP|' . number_format($initialFees['total_downpayment'], 2, '.', '')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reserve a Table &amp; Pre-Order | Bella Vista</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Playfair+Display:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            margin: 0;
            background-color: #E6EDF5;
            color: #2F353F;
            font-family: "Poppins", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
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
        .wrap {
            max-width: 1180px;
            margin: 0 auto;
            padding: 32px 16px 64px;
        }
        .page-heading {
            margin-bottom: 22px;
        }
        .grid-2 {
            display: grid;
            grid-template-columns: 1.35fr 1fr;
            gap: 22px;
            align-items: start;
        }
        @media (max-width: 920px) {
            .grid-2 {
                grid-template-columns: 1fr;
            }
        }
        .card {
            background: #ffffff;
            border: 1px solid #B7C7DA;
            border-radius: 14px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 8px 20px rgba(47, 53, 63, 0.05);
        }
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 12px;
            margin-bottom: 12px;
        }
        .field {
            margin-bottom: 12px;
        }
        .field label {
            display: block;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 4px;
        }
        .field input, .field select, .field textarea {
            width: 100%;
            padding: 9px 11px;
            border: 1px solid #B7C7DA;
            border-radius: 8px;
            font-size: 0.86rem;
            box-sizing: border-box;
            background: #ffffff;
        }
        .field input[readonly] {
            background: #f1f5f9;
            color: #334155;
            cursor: default;
        }
        .date-hint {
            display: block;
            margin-top: 4px;
            font-size: 0.74rem;
            color: #5F6B7C;
        }
        .fee-box {
            background: #fffbeb;
            border: 1px solid #fde68a;
            border-radius: 10px;
            padding: 14px;
            margin-bottom: 14px;
        }
        .fee-box h3 {
            margin: 0 0 8px;
            font-size: 0.94rem;
            color: #78350f;
        }
        .fee-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            font-size: 0.84rem;
            padding: 4px 0;
        }
        .fee-total-row {
            border-top: 1px solid #f59e0b;
            margin-top: 6px;
            padding-top: 8px;
            font-weight: 700;
            font-size: 0.95rem;
            color: #1f2937;
        }
        .qr-pay-box {
            display: flex;
            align-items: center;
            gap: 16px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 12px;
            padding: 14px;
            margin-bottom: 14px;
            flex-wrap: wrap;
        }
        .qr-code-frame {
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .qr-code-frame img {
            display: block;
            width: 128px;
            height: 128px;
            object-fit: contain;
        }
        .qr-meta {
            flex: 1;
            min-width: 210px;
            font-size: 0.82rem;
            color: #334155;
        }
        .qr-meta strong {
            color: #0f172a;
        }
        .btn-submit {
            background: #E3A857;
            color: #1f2937;
            border: none;
            padding: 11px 18px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.9rem;
            cursor: pointer;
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
        .summary-line {
            border-bottom: 1px solid #e2e8f0;
            padding: 8px 0;
            display: flex;
            justify-content: space-between;
            gap: 10px;
            font-size: 0.84rem;
        }
        .box-muted {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 12px;
            margin-top: 12px;
            font-size: 0.83rem;
        }
    </style>
</head>
<body>

<header class="navbar">
    <div class="container navbar-content">
        <a href="index.php" class="logo">
            BELLA <span>VISTA</span>
        </a>
        <nav class="nav-links">
            <a href="index.php">Home</a>
            <a href="menu.php">Menu</a>
            <a href="reserve.php" class="active">Reserve</a>
            <a href="track.php">Track</a>
            <a href="logout.php" class="bv-logout-btn">Logout</a>
        </nav>
    </div>
</header>

<div class="wrap">
    <div class="page-heading">
        <h1 style="margin:0;">Table Reservation &amp; Pre-Order Checkout</h1>
        <p style="margin:4px 0 0;color:#5F6B7C;font-size:0.9rem;">
            Complete your booking with your pre-ordered dishes, ingredient modifiers, and bill split breakdown.
        </p>
    </div>

    <?php if ($notice !== ''): ?>
        <div class="notice-ok">
            <?= htmlspecialchars($notice) ?>
            <?php if ($createdRecord !== null): ?>
                <div style="margin-top:6px;">
                    Tracking Code: <strong><?= htmlspecialchars($createdRecord['reservation_code']) ?></strong>
                    &mdash; <a href="track.php?code=<?= urlencode($createdRecord['reservation_code']) ?>" style="color:#065f46;font-weight:700;">View in Track Page</a>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="notice-err"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="grid-2">
        <div class="card">
            <h2 style="margin-top:0;font-size:1.12rem;">Guest &amp; Schedule Details</h2>
            <form method="POST" action="" id="bvReserveForm">
                <input type="hidden" name="action" value="submit_reservation">

                <div class="form-grid">
                    <div class="field">
                        <label for="customer_name">Full Name</label>
                        <input type="text" id="customer_name" name="customer_name" required placeholder="e.g. Juan Dela Cruz" value="<?= htmlspecialchars($formCustomerName) ?>">
                    </div>
                    <div class="field">
                        <label for="customer_phone">Phone Number</label>
                        <input type="text" id="customer_phone" name="customer_phone" required placeholder="09XX XXX XXXX" value="<?= htmlspecialchars($formCustomerPhone) ?>">
                    </div>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="customer_email">Email (optional)</label>
                        <input type="email" id="customer_email" name="customer_email" placeholder="guest@example.com" value="<?= htmlspecialchars($formCustomerEmail) ?>">
                    </div>
                    <div class="field">
                        <label for="guest_count">Number of Guests</label>
                        <input type="number" id="guest_count" name="guest_count" min="1" max="30" value="<?= (int)$formGuestCount ?>">
                    </div>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="reservation_date">Reservation Date</label>
                        <input type="date" id="reservation_date" name="reservation_date" required min="<?= htmlspecialchars(date('Y-m-d')) ?>" value="<?= htmlspecialchars($formResDate) ?>">
                        <small class="date-hint">Open Tue–Sun (Closed on Mondays)</small>
                    </div>
                    <div class="field">
                        <label for="slot_start">Start Time</label>
                        <input type="time" id="slot_start" name="slot_start" min="10:00" max="22:00" value="<?= htmlspecialchars($formSlotStart) ?>">
                        <small class="date-hint">Operating hours: 10:00 AM – 10:00 PM</small>
                    </div>
                    <div class="field">
                        <label for="slot_end">End Time (Auto +2 Hours)</label>
                        <input type="time" id="slot_end" name="slot_end" min="10:00" max="22:00" value="<?= htmlspecialchars($formSlotEnd) ?>" readonly tabindex="-1">
                        <small class="date-hint">Automatic 2 hours from start time (up to 10:00 PM)</small>
                    </div>
                </div>

                <div class="form-grid">
                    <?php if (!empty($ambienceZones)): ?>
                        <div class="field">
                            <label for="zone_name">Dining Zone &amp; Ambience Sync</label>
                            <select id="zone_name" name="zone_name">
                                <?php foreach ($ambienceZones as $az): ?>
                                    <?php $zVal = (string)$az['zone_name']; ?>
                                    <option value="<?= htmlspecialchars($zVal) ?>" <?= $formZoneName === $zVal ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($zVal) ?> (<?= htmlspecialchars((string)$az['profile_name']) ?>, <?= number_format((float)$az['temperature_c'], 1) ?>&deg;C)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($tablesList)): ?>
                        <div class="field">
                            <label for="table_id">Preferred Table (optional)</label>
                            <select id="table_id" name="table_id">
                                <option
                                    value="0"
                                    data-category="standard"
                                    data-base-fee="0"
                                    data-max-cap="4"
                                    <?= $formTableId === 0 ? 'selected' : '' ?>
                                >Auto-assign / TBA (Standard - ₱0)</option>
                                <?php foreach ($tablesList as $tb): ?>
                                    <?php
                                        $tId = (int)($tb['table_id'] ?? 0);
                                        $tCat = (string)($tb['category'] ?? 'Standard');
                                        $tFee = (float)($tb['base_fee'] ?? 0);
                                        $tCap = isset($tb['max_capacity']) && (int)$tb['max_capacity'] > 0 ? (int)$tb['max_capacity'] : 10;
                                    ?>
                                    <option
                                        value="<?= $tId ?>"
                                        data-category="<?= htmlspecialchars(strtolower($tCat)) ?>"
                                        data-base-fee="<?= htmlspecialchars((string)$tFee) ?>"
                                        data-max-cap="<?= $tCap ?>"
                                        <?= $formTableId === $tId ? 'selected' : '' ?>
                                    >
                                        <?= htmlspecialchars((string)($tb['table_code'] ?? ('Table #' . $tId))) ?>
                                        (<?= htmlspecialchars($tCat) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="date-hint">Standard: ₱0 &bull; Family: ₱500 &bull; VIP: ₱2,500 (+₱300/extra guest)</small>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="fee-box" id="bvFeePreview">
                    <h3>Reservation Fee, Security Deposit &amp; Downpayment</h3>
                    <div class="fee-row">
                        <span id="bvBaseFeeLabel">Base Reservation Fee (Consumable Credit)</span>
                        <strong id="bvBaseFeeVal">&#8369;<?= number_format($initialFees['base_reservation_fee'], 2) ?></strong>
                    </div>
                    <div class="fee-row" id="bvVipExtraRow" style="<?= $initialFees['extra_guests'] > 0 ? '' : 'display:none;' ?>">
                        <span id="bvVipExtraLabel">VIP Additional Guests (+<?= (int)$initialFees['extra_guests'] ?> &times; &#8369;300.00)</span>
                        <strong id="bvVipExtraVal">&#8369;<?= number_format($initialFees['extra_guest_fee'], 2) ?></strong>
                    </div>
                    <div class="fee-row">
                        <span>Total Reservation Fee (Consumable Credit)</span>
                        <strong id="bvResFeeVal">&#8369;<?= number_format($initialFees['reservation_fee'], 2) ?></strong>
                    </div>
                    <div class="fee-row">
                        <span>Security Deposit (Refundable after dining)</span>
                        <strong id="bvSecDepVal">&#8369;<?= number_format($initialFees['security_deposit'], 2) ?></strong>
                    </div>
                    <?php if ($preorderSubtotal > 0): ?>
                        <div class="fee-row">
                            <span>Pre-Order Downpayment (50% of &#8369;<?= number_format($preorderSubtotal, 2) ?>)</span>
                            <strong id="bvPreDepVal">&#8369;<?= number_format($initialFees['preorder_deposit'], 2) ?></strong>
                        </div>
                    <?php endif; ?>
                    <div class="fee-row fee-total-row">
                        <span>Total Downpayment Required</span>
                        <span id="bvTotalDpVal">&#8369;<?= number_format($initialFees['total_downpayment'], 2) ?></span>
                    </div>
                    <small class="date-hint" style="margin-top:6px;">
                        Standard: &#8369;0 | Family: &#8369;500 | VIP: &#8369;2,500 (plus &#8369;300/head beyond included VIP capacity). Security deposit is refundable post-dining.
                    </small>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="payment_method">Downpayment QR Method</label>
                        <select id="payment_method" name="payment_method">
                            <?php foreach ($qrChannels as $qKey => $qCfg): ?>
                                <option value="<?= htmlspecialchars($qKey) ?>" <?= $formPaymentMethod === $qKey ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($qCfg['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="payment_ref">Payment Reference / Receipt No.</label>
                        <input
                            type="text"
                            id="payment_ref"
                            name="payment_ref"
                            placeholder="e.g. GCASH-9843120 or MAYA-441209"
                            value="<?= htmlspecialchars($formPaymentRef) ?>"
                        >
                        <small class="date-hint">Enter reference no. after scanning the selected QR code (required when downpayment &gt; &#8369;0.00)</small>
                    </div>
                </div>

                <div class="qr-pay-box" id="bvQrPaymentBox">
                    <div class="qr-code-frame">
                        <img
                            id="bvQrImage"
                            src="<?= htmlspecialchars($initialQrSrc) ?>"
                            alt="<?= htmlspecialchars($activeQrCfg['merchant']) ?> QR Code"
                        >
                    </div>
                    <div class="qr-meta">
                        <div><strong id="bvQrHeading">Scan <?= htmlspecialchars($activeQrCfg['channel']) ?> QR Code to Pay Downpayment</strong></div>
                        <div style="margin-top:4px;">Account: <strong id="bvQrMerchantText"><?= htmlspecialchars($activeQrCfg['merchant']) ?></strong></div>
                        <div>Amount to Pay: <strong id="bvQrAmountText">&#8369;<?= number_format($initialFees['total_downpayment'], 2) ?></strong></div>
                        <small class="date-hint" style="margin-top:6px;">
                            Scan using <span id="bvQrAppHint"><?= htmlspecialchars($activeQrCfg['channel']) ?></span> or any QR-enabled banking or e-wallet app, then paste your transaction/reference number above.
                        </small>
                    </div>
                </div>

                <div class="field">
                    <label for="special_requests">Special Requests / Notes</label>
                    <textarea id="special_requests" name="special_requests" rows="2" placeholder="Any seating, allergy, or celebration notes..."><?= htmlspecialchars($formSpecialRequests) ?></textarea>
                </div>

                <button type="submit" class="btn-submit">Confirm Reservation &amp; Attach Pre-Order</button>
            </form>
        </div>

        <div>
            <div class="card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <h2 style="margin:0;font-size:1.08rem;">Pre-Order Bag &amp; Modifiers</h2>
                    <a href="menu.php" style="font-size:0.8rem;font-weight:600;color:#5F6B7C;">Edit in Menu</a>
                </div>

                <?php if (empty($bagItems)): ?>
                    <p style="color:#5F6B7C;font-size:0.84rem;margin:6px 0;">
                        No pre-ordered dishes in your bag yet. You can still book a table or <a href="menu.php">add dishes with modifiers</a> first.
                    </p>
                <?php else: ?>
                    <?php foreach ($bagItems as $b): ?>
                        <div class="summary-line">
                            <div>
                                <div><strong><?= (int)($b['qty'] ?? 1) ?>x <?= htmlspecialchars((string)($b['dish_name'] ?? 'Dish')) ?></strong></div>
                                <div style="font-size:0.78rem;color:#5F6B7C;">
                                    Modifier: <?= htmlspecialchars((string)($b['modifier_label'] ?? 'Standard Preparation')) ?>
                                    <?php if ((float)($b['modifier_delta'] ?? 0) > 0): ?>
                                        (+&#8369;<?= number_format((float)$b['modifier_delta'], 2) ?>/ea)
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div style="font-weight:700;">&#8369;<?= number_format((float)($b['line_total'] ?? 0), 2) ?></div>
                        </div>
                    <?php endforeach; ?>
                    <div style="display:flex;justify-content:space-between;padding-top:10px;font-size:0.98rem;">
                        <strong>Pre-Order Subtotal</strong>
                        <strong>&#8369;<?= number_format($preorderSubtotal, 2) ?></strong>
                    </div>
                <?php endif; ?>

                <div class="box-muted">
                    <div><strong>Digital Bill Splitter:</strong> <?= strtoupper(htmlspecialchars($splitMode)) ?></div>
                    <?php if ($splitMode === 'full_table'): ?>
                        <div style="margin-top:4px;">
                            Diner <?= $payerDiner ?> pays all &bull; <?= $splitGuests ?> <?= $splitGuests === 1 ? 'diner' : 'diners' ?> &bull; &#8369;<?= number_format($preorderSubtotal, 2) ?>
                        </div>
                    <?php elseif ($splitMode === 'even'): ?>
                        <div style="margin-top:4px;">
                            <?= $splitGuests ?> <?= $splitGuests === 1 ? 'diner' : 'diners' ?> &times; &#8369;<?= number_format($evenSharePerGuest, 2) ?> each
                        </div>
                    <?php elseif ($splitMode === 'by_item'): ?>
                        <div style="margin-top:4px;">
                            Selected items share: &#8369;<?= number_format($selectedItemsTotal, 2) ?> |
                            Remaining: &#8369;<?= number_format(max(0.0, round($preorderSubtotal - $selectedItemsTotal, 2)), 2) ?>
                        </div>
                    <?php else: ?>
                        <div style="margin-top:4px;">
                            Assigned total: &#8369;<?= number_format($customAssignedTotal, 2) ?>
                            (Diff: &#8369;<?= number_format($customRemainingDiff, 2) ?>)
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$bvShowNotifNav = false;
include __DIR__ . '/customer_notif.php';
?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const dateInput = document.getElementById('reservation_date');
    const startInput = document.getElementById('slot_start');
    const endInput = document.getElementById('slot_end');
    const tableSelect = document.getElementById('table_id');
    const guestInput = document.getElementById('guest_count');
    const paymentSelect = document.getElementById('payment_method');
    const preorderSubtotal = <?= json_encode($preorderSubtotal) ?>;
    const qrChannels = <?= json_encode($qrChannels) ?>;

    const baseFeeEl = document.getElementById('bvBaseFeeVal');
    const vipExtraRow = document.getElementById('bvVipExtraRow');
    const vipExtraLabel = document.getElementById('bvVipExtraLabel');
    const vipExtraEl = document.getElementById('bvVipExtraVal');
    const resFeeEl = document.getElementById('bvResFeeVal');
    const secDepEl = document.getElementById('bvSecDepVal');
    const preDepEl = document.getElementById('bvPreDepVal');
    const totalDpEl = document.getElementById('bvTotalDpVal');
    const qrAmountEl = document.getElementById('bvQrAmountText');
    const qrImgEl = document.getElementById('bvQrImage');
    const qrHeadingEl = document.getElementById('bvQrHeading');
    const qrMerchantEl = document.getElementById('bvQrMerchantText');
    const qrAppHintEl = document.getElementById('bvQrAppHint');

    function formatPeso(num) {
        return '₱' + Number(num || 0).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function updateFeePreview() {
        const guests = Math.max(1, parseInt(guestInput ? guestInput.value : '2', 10) || 2);
        let cat = 'standard';
        let dbFee = 0;
        let includedCap = 10;

        if (tableSelect && tableSelect.selectedOptions.length > 0) {
            const opt = tableSelect.selectedOptions[0];
            cat = String(opt.getAttribute('data-category') || 'standard').toLowerCase();
            dbFee = parseFloat(opt.getAttribute('data-base-fee') || '0') || 0;
            includedCap = parseInt(opt.getAttribute('data-max-cap') || '10', 10) || 10;
        }

        let baseFee = 0;
        let extraGuests = 0;
        let extraFee = 0;
        let secDep = 0;

        if (cat.includes('vip')) {
            baseFee = dbFee > 0 ? dbFee : 2500;
            if (guests > includedCap) {
                extraGuests = guests - includedCap;
                extraFee = extraGuests * 300;
            }
            secDep = 1000;
        } else if (cat.includes('family') || cat.includes('function')) {
            baseFee = dbFee > 0 ? dbFee : 500;
            secDep = 500;
        } else {
            baseFee = dbFee > 0 ? dbFee : 0;
            secDep = guests >= 6 ? 500 : 0;
        }

        const resFee = Math.round((baseFee + extraFee) * 100) / 100;
        const preDep = Math.round((Number(preorderSubtotal || 0) * 0.5) * 100) / 100;
        const totalDp = Math.round((resFee + secDep + preDep) * 100) / 100;

        if (baseFeeEl) baseFeeEl.textContent = formatPeso(baseFee);
        if (vipExtraRow) {
            vipExtraRow.style.display = extraGuests > 0 ? 'flex' : 'none';
        }
        if (vipExtraLabel && extraGuests > 0) {
            vipExtraLabel.textContent = `VIP Additional Guests (+${extraGuests} × ₱300.00 beyond ${includedCap} cap)`;
        }
        if (vipExtraEl) vipExtraEl.textContent = formatPeso(extraFee);
        if (resFeeEl) resFeeEl.textContent = formatPeso(resFee);
        if (secDepEl) secDepEl.textContent = formatPeso(secDep);
        if (preDepEl) preDepEl.textContent = formatPeso(preDep);
        if (totalDpEl) totalDpEl.textContent = formatPeso(totalDp);
        if (qrAmountEl) qrAmountEl.textContent = formatPeso(totalDp);

        const selectedKey = paymentSelect ? paymentSelect.value : 'GCash QR';
        const qCfg = qrChannels[selectedKey] || qrChannels['GCash QR'];

        if (qrHeadingEl) {
            qrHeadingEl.textContent = `Scan ${qCfg.channel} QR Code to Pay Downpayment`;
        }
        if (qrMerchantEl) {
            qrMerchantEl.textContent = qCfg.merchant;
        }
        if (qrAppHintEl) {
            qrAppHintEl.textContent = qCfg.channel;
        }
        if (qrImgEl) {
            qrImgEl.alt = `${qCfg.merchant} QR Code`;
            if (qCfg.image) {
                qrImgEl.src = qCfg.image;
            } else {
                const payload = encodeURIComponent(`${qCfg.channel.toUpperCase()}-BELLAVISTA-DP|${totalDp.toFixed(2)}`);
                qrImgEl.src = `https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=${payload}`;
            }
        }
    }

    function toMinutes(hhmm) {
        if (!hhmm || !hhmm.includes(':')) return null;
        const [h, m] = hhmm.split(':').map(Number);
        return (Number.isNaN(h) || Number.isNaN(m)) ? null : (h * 60 + m);
    }

    function fromMinutes(totalMins) {
        const clamped = Math.max(0, Math.min(23 * 60 + 59, totalMins));
        return `${String(Math.floor(clamped / 60)).padStart(2, '0')}:${String(clamped % 60).padStart(2, '0')}`;
    }

    function validateBusinessDay() {
        if (!dateInput) return;
        const val = dateInput.value;
        if (!val) {
            dateInput.setCustomValidity('');
            return;
        }
        const parts = val.split('-');
        if (parts.length !== 3) return;

        const chosen = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        if (chosen.getDay() === 1) {
            dateInput.setCustomValidity('Bella Vista Dining is closed on Mondays. Please choose Tuesday to Sunday.');
        } else {
            dateInput.setCustomValidity('');
        }
    }

    function syncAutoEndTimeAndValidate() {
        if (!startInput) return;
        const openMins = 10 * 60;
        const closeMins = 22 * 60;
        const fixedDurMins = 120;

        const sMins = toMinutes(startInput.value);
        startInput.setCustomValidity('');

        if (endInput) {
            endInput.readOnly = true;
            endInput.setCustomValidity('');
            if (sMins !== null) {
                const autoEndMins = Math.min(closeMins, sMins + fixedDurMins);
                endInput.value = fromMinutes(autoEndMins);
            }
        }

        if (sMins !== null && (sMins < openMins || sMins > closeMins)) {
            startInput.setCustomValidity('Start time must be within operating hours (10:00 AM – 10:00 PM).');
        } else if (sMins !== null && (sMins + fixedDurMins) > closeMins) {
            startInput.setCustomValidity('Please choose a start time up to 08:00 PM so the 2-hour reservation finishes by 10:00 PM.');
        }
    }

    updateFeePreview();
    validateBusinessDay();
    syncAutoEndTimeAndValidate();

    if (tableSelect) tableSelect.addEventListener('change', updateFeePreview);
    if (guestInput) guestInput.addEventListener('change', updateFeePreview);
    if (guestInput) guestInput.addEventListener('input', updateFeePreview);
    if (paymentSelect) paymentSelect.addEventListener('change', updateFeePreview);

    if (dateInput) {
        dateInput.addEventListener('change', function () {
            validateBusinessDay();
            dateInput.reportValidity();
        });
    }
    if (startInput) {
        startInput.addEventListener('change', function () {
            syncAutoEndTimeAndValidate();
            startInput.reportValidity();
        });
        startInput.addEventListener('input', syncAutoEndTimeAndValidate);
    }
});
</script>
</body>
</html>