<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

require_once __DIR__ . '/../config/db.php';

function bv_cnotif_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table));
        return ($stmt && $stmt->rowCount() > 0);
    } catch (Throwable $e) {
        return false;
    }
}

function bv_cnotif_columns(PDO $pdo, string $table): array
{
    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['Field'])) {
                $cols[] = (string)$row['Field'];
            }
        }
    } catch (Throwable $e) {
        // Ignore
    }
    return $cols;
}

function bv_cnotif_resolve_customer(PDO $pdo): array
{
    $email = '';
    $userId = 0;
    $name = '';

    if (!empty($_SESSION['bv_customer']) && is_array($_SESSION['bv_customer'])) {
        $c = $_SESSION['bv_customer'];
        if (!empty($c['email']) && is_string($c['email'])) {
            $email = trim($c['email']);
        }
        if (!empty($c['id']) && is_numeric($c['id']) && (int)$c['id'] > 0) {
            $userId = (int)$c['id'];
        }
        if (!empty($c['name']) && is_string($c['name'])) {
            $name = trim($c['name']);
        }
    }

    if ($email === '') {
        foreach (['user_email', 'customer_email', 'email', 'bv_last_customer_email'] as $k) {
            if (!empty($_SESSION[$k]) && is_string($_SESSION[$k]) && filter_var(trim($_SESSION[$k]), FILTER_VALIDATE_EMAIL)) {
                $email = trim($_SESSION[$k]);
                break;
            }
        }
    }

    if ($userId === 0) {
        foreach (['user_id', 'customer_id', 'uid', 'id'] as $k) {
            if (!empty($_SESSION[$k]) && is_numeric($_SESSION[$k]) && (int)$_SESSION[$k] > 0) {
                $userId = (int)$_SESSION[$k];
                break;
            }
        }
    }

    if ($name === '') {
        foreach (['user_name', 'customer_name', 'username', 'name'] as $k) {
            if (!empty($_SESSION[$k]) && is_string($_SESSION[$k])) {
                $name = trim($_SESSION[$k]);
                break;
            }
        }
    }

    if ($email === '' && $userId > 0 && bv_cnotif_table_exists($pdo, 'users')) {
        $uCols = bv_cnotif_columns($pdo, 'users');
        $emailCol = in_array('email', $uCols, true) ? 'email' : (in_array('user_email', $uCols, true) ? 'user_email' : '');
        $idCol = in_array('id', $uCols, true) ? 'id' : (in_array('user_id', $uCols, true) ? 'user_id' : '');
        if ($emailCol !== '' && $idCol !== '') {
            try {
                $stmt = $pdo->prepare("SELECT `{$emailCol}` FROM `users` WHERE `{$idCol}` = :uid LIMIT 1");
                $stmt->execute([':uid' => $userId]);
                $found = $stmt->fetchColumn();
                if (is_string($found) && trim($found) !== '') {
                    $email = trim($found);
                }
            } catch (Throwable $e) {
                // Ignore
            }
        }
    }

    $loggedIn = ($email !== '' || $userId > 0 || $name !== '' || !empty($_SESSION['bv_customer']));

    return [
        'logged_in' => $loggedIn,
        'email'     => $email,
        'user_id'   => $userId,
        'name'      => $name,
    ];
}

function bv_cnotif_status_meta(string $status): array
{
    $norm = strtolower(trim($status));
    switch ($norm) {
        case 'confirmed':
            return [
                'label'   => 'Confirmed',
                'variant' => 'alert-success',
                'message' => 'Your reservation has been confirmed by Bella Vista Dining.',
            ];
        case 'seated':
            return [
                'label'   => 'Seated',
                'variant' => 'alert-info',
                'message' => 'You are now marked as seated at your table. Enjoy your meal!',
            ];
        case 'completed':
            return [
                'label'   => 'Completed',
                'variant' => 'alert-success',
                'message' => 'Your dining visit is completed. Feel free to leave a rating on your receipt.',
            ];
        case 'cancelled':
            return [
                'label'   => 'Cancelled',
                'variant' => 'alert-danger',
                'message' => 'This reservation status is now Cancelled.',
            ];
        case 'no-show':
        case 'no_show':
            return [
                'label'   => 'No-Show',
                'variant' => 'alert-danger',
                'message' => 'This reservation was marked as No-Show.',
            ];
        case 'pending':
        default:
            return [
                'label'   => 'Pending',
                'variant' => '',
                'message' => 'Your reservation is currently pending confirmation.',
            ];
    }
}

try {
    $cust = bv_cnotif_resolve_customer($pdo);
    if (!$cust['logged_in']) {
        echo json_encode([
            'ok'           => true,
            'logged_in'    => false,
            'reservations' => [],
            'feed'         => [],
        ]);
        exit;
    }

    $rows = [];
    if (bv_cnotif_table_exists($pdo, 'reservations')) {
        $rCols = bv_cnotif_columns($pdo, 'reservations');
        $idCol = in_array('reservation_id', $rCols, true) ? 'reservation_id' : (in_array('id', $rCols, true) ? 'id' : '');
        $codeCol = in_array('reservation_code', $rCols, true) ? 'reservation_code' : '';
        $dateCol = in_array('reservation_date', $rCols, true) ? 'reservation_date' : '';
        $startCol = in_array('slot_start', $rCols, true) ? 'slot_start' : '';
        $statusCol = in_array('status', $rCols, true) ? 'status' : '';
        $emailCol = in_array('customer_email', $rCols, true) ? 'customer_email' : '';
        $uidCol = in_array('user_id', $rCols, true) ? 'user_id' : '';
        $nameCol = in_array('customer_name', $rCols, true) ? 'customer_name' : '';

        $whereParts = [];
        $params = [];

        if ($cust['email'] !== '' && $emailCol !== '') {
            $whereParts[] = "LOWER(TRIM(`{$emailCol}`)) = LOWER(:email)";
            $params[':email'] = $cust['email'];
        }
        if ($cust['user_id'] > 0 && $uidCol !== '') {
            $whereParts[] = "`{$uidCol}` = :uid";
            $params[':uid'] = $cust['user_id'];
        }

        // Fallback to session-saved reservation codes if DB row has no email/user_id yet
        $sessionCodes = [];
        if (!empty($_SESSION['bv_reservation_records']) && is_array($_SESSION['bv_reservation_records'])) {
            foreach ($_SESSION['bv_reservation_records'] as $rec) {
                if (is_array($rec) && !empty($rec['reservation_code'])) {
                    $cUp = strtoupper(trim((string)$rec['reservation_code']));
                    if ($cUp !== '') {
                        $sessionCodes[$cUp] = true;
                    }
                }
            }
        }
        if (!empty($_SESSION['bv_last_reservation']['reservation_code'])) {
            $lastC = strtoupper(trim((string)$_SESSION['bv_last_reservation']['reservation_code']));
            if ($lastC !== '') {
                $sessionCodes[$lastC] = true;
            }
        }

        if (empty($whereParts) && $cust['name'] !== '' && $nameCol !== '') {
            $whereParts[] = "LOWER(TRIM(`{$nameCol}`)) = LOWER(:cname)";
            $params[':cname'] = $cust['name'];
        }

        if (!empty($sessionCodes) && $codeCol !== '') {
            $placeholders = [];
            $idx = 0;
            foreach (array_keys($sessionCodes) as $sc) {
                $ph = ':scode_' . ($idx++);
                $placeholders[] = $ph;
                $params[$ph] = $sc;
            }
            $whereParts[] = "UPPER(TRIM(`{$codeCol}`)) IN (" . implode(',', $placeholders) . ")";
        }

        if (!empty($whereParts)) {
            $orderBy = $idCol !== '' ? " ORDER BY `{$idCol}` DESC " : "";
            $sql = "SELECT * FROM `reservations` WHERE (" . implode(' OR ', $whereParts) . ")" . $orderBy . " LIMIT 30";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $dbRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($dbRows as $rIdx => $r) {
                $rid = $idCol !== '' && isset($r[$idCol]) ? (int)$r[$idCol] : ($rIdx + 1);
                $rcode = $codeCol !== '' ? strtoupper(trim((string)($r[$codeCol] ?? ''))) : ('RES-' . $rid);
                $rdate = $dateCol !== '' ? (string)($r[$dateCol] ?? '') : '';
                $rstart = $startCol !== '' ? (string)($r[$startCol] ?? '') : '';
                $rstatus = $statusCol !== '' ? trim((string)($r[$statusCol] ?? 'Pending')) : 'Pending';
                $meta = bv_cnotif_status_meta($rstatus);
                $href = 'track.php?code=' . urlencode($rcode) . '&receipt=1';

                $rows[] = [
                    'res_id'           => $rid,
                    'reservation_code' => $rcode,
                    'reservation_date' => $rdate,
                    'slot_start'       => $rstart,
                    'status'           => $meta['label'],
                    'message'          => $meta['message'],
                    'variant'          => $meta['variant'],
                    'href'             => $href,
                ];
            }
        }
    }

    $feed = [];
    $nowTs = time();

    foreach ($rows as $r) {
        $rid = (int)$r['res_id'];
        $rcode = (string)$r['reservation_code'];
        $rdate = (string)$r['reservation_date'];
        $rstart = (string)$r['slot_start'];
        $stLabel = (string)$r['status'];
        $stSlug = strtolower((string)preg_replace('/[^a-z0-9_-]/i', '_', $stLabel));
        $href = (string)$r['href'];

        $feed[] = [
            'notif_id' => 'res_' . $rid . '_st_' . $stSlug,
            'tag'      => 'Booking ' . $stLabel,
            'title'    => "{$rcode} — {$stLabel}",
            'body'     => $r['message'] . ($rdate !== '' ? " ({$rdate}" . ($rstart !== '' ? " • {$rstart}" : "") . ")" : ''),
            'href'     => $href,
            'linkText' => 'View Receipt',
            'variant'  => $r['variant'],
        ];

        // Upcoming booking reminder within next 48 hours if Pending/Confirmed/Seated
        if ($rdate !== '' && in_array($stLabel, ['Pending', 'Confirmed', 'Seated'], true)) {
            $slotTime = $rstart !== '' ? $rstart : '10:00:00';
            $dt = DateTime::createFromFormat('Y-m-d H:i:s', $rdate . ' ' . (strlen($slotTime) === 5 ? $slotTime . ':00' : $slotTime));
            if ($dt instanceof DateTime) {
                $diffSec = $dt->getTimestamp() - $nowTs;
                if ($diffSec > 0 && $diffSec <= (48 * 3600)) {
                    $hrs = max(1, (int)floor($diffSec / 3600));
                    $feed[] = [
                        'notif_id' => 'res_' . $rid . '_rem_' . $rdate,
                        'tag'      => 'Reminder',
                        'title'    => "Upcoming Booking: {$rcode}",
                        'body'     => "Scheduled in ~{$hrs} hr(s) on {$rdate}" . ($rstart !== '' ? " at {$rstart}" : '') . ".",
                        'href'     => $href,
                        'linkText' => 'Open Booking',
                        'variant'  => 'alert-info',
                    ];
                }
            }
        }

        // Rating prompt when Completed
        if ($stLabel === 'Completed') {
            $feed[] = [
                'notif_id' => 'res_' . $rid . '_rate',
                'tag'      => 'Feedback',
                'title'    => "Rate Your Visit ({$rcode})",
                'body'     => 'How was your food, table service, and ambience? Share a rating on your receipt.',
                'href'     => $href,
                'linkText' => 'Rate Now',
                'variant'  => '',
            ];
        }
    }

    echo json_encode([
        'ok'           => true,
        'logged_in'    => true,
        'reservations' => $rows,
        'feed'         => $feed,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => 'Unable to load customer notifications.',
    ]);
}