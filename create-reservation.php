<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once '../config/db.php';

function showMessage($title, $message, $extraHtml = '') {
    echo '<!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>' . htmlspecialchars($title) . ' | Bella Vista</title>
        <link rel="stylesheet" href="../assets/css/style.css">
    </head>
    <body>
        <section class="section">
            <div class="container">
                <div class="info-card">
                    <h2>' . htmlspecialchars($title) . '</h2>
                    <p>' . htmlspecialchars($message) . '</p>
                    ' . $extraHtml . '
                    <br>
                    <a href="../reserve.php" class="btn btn-primary">
                        Back to Reservation
                    </a>
                </div>
            </div>
        </section>
    </body>
    </html>';
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: ../reserve.php");
    exit;
}

// Get customer information
$name = trim($_POST["customer_name"] ?? "");
$email = trim($_POST["email"] ?? "");
$phone = trim($_POST["phone"] ?? "");
$date = $_POST["reservation_date"] ?? "";
$time = $_POST["time_slot"] ?? "";
$guests = filter_var($_POST["guests"] ?? "", FILTER_VALIDATE_INT);

// Collect pre-ordered items from session first, fallback to preorder_json
$preorderItems = [];
if (!empty($_SESSION['bv_preorder']) && is_array($_SESSION['bv_preorder'])) {
    foreach ($_SESSION['bv_preorder'] as $pItem) {
        $pName = trim((string)($pItem['name'] ?? ''));
        $pQty = max(0, (int)($pItem['qty'] ?? 0));
        $pPrice = max(0.0, (float)($pItem['price'] ?? 0));
        if ($pName !== '' && $pQty > 0) {
            $preorderItems[] = [
                'name'  => $pName,
                'qty'   => $pQty,
                'price' => $pPrice,
            ];
        }
    }
} elseif (!empty($_POST['preorder_json'])) {
    $decoded = json_decode((string)$_POST['preorder_json'], true);
    if (is_array($decoded)) {
        foreach ($decoded as $pItem) {
            $pName = trim((string)($pItem['name'] ?? ''));
            $pQty = max(0, (int)($pItem['qty'] ?? 0));
            $pPrice = max(0.0, (float)($pItem['price'] ?? 0));
            if ($pName !== '' && $pQty > 0) {
                $preorderItems[] = [
                    'name'  => $pName,
                    'qty'   => $pQty,
                    'price' => $pPrice,
                ];
            }
        }
    }
}

$preorderSubtotal = 0.0;
foreach ($preorderItems as $pItem) {
    $preorderSubtotal += ((int)$pItem['qty'] * (float)$pItem['price']);
}

// Validate required information
if ($name === "" || !filter_var($email, FILTER_VALIDATE_EMAIL)
    || $phone === "" || !$guests || $guests < 2 || $guests > 20) {
    showMessage("Invalid Information", "Please check your customer details and guest count.");
}

// Validate Terms & Conditions
if (($_POST["terms_accepted"] ?? "") !== "1") {
    showMessage(
        "Terms & Conditions Required",
        "Please agree to the Terms & Conditions before submitting your reservation."
    );
}

// Validate date
$dateObject = DateTime::createFromFormat('!Y-m-d', $date);

if (!$dateObject || $dateObject->format('Y-m-d') !== $date
    || $date < date('Y-m-d')) {
    showMessage("Invalid Date", "Please select a valid reservation date.");
}

// Monday is closed
if ($dateObject->format('N') == 1) {
    showMessage("Restaurant Closed", "Bella Vista is closed every Monday.");
}

// Allowed time slots
$timeSlots = [
    "10:00" => "12:00",
    "12:00" => "14:00",
    "14:00" => "16:00",
    "16:00" => "18:00",
    "18:00" => "20:00",
    "20:00" => "22:00"
];

if (!isset($timeSlots[$time])) {
    showMessage(
        "Invalid Time",
        "Please select one of the available reservation time slots."
    );
}

// Check if the selected time slot has already started
if ($date === date('Y-m-d')) {
    $currentTime = date('H:i');

    if ($time <= $currentTime) {
        showMessage(
            "Invalid Time",
            "Please select a reservation time slot that has not started yet."
        );
    }
}

$slotStart = $time . ":00";
$slotEnd = $timeSlots[$time] . ":00";

// Determine table category and fees
if ($guests <= 4) {
    $category = "Standard";
    $baseFee = 0;
    $extraFee = 0;
} elseif ($guests <= 8) {
    $category = "Family";
    $baseFee = 500;
    $extraFee = 0;
} else {
    $category = "VIP";
    $baseFee = 2500;
    $extraFee = max(0, $guests - 15) * 300;
}

$consumableCredit = $baseFee + $extraFee;

try {
    $pdo->beginTransaction();

    // Lock eligible tables while checking availability
    $tableQuery = $pdo->prepare("
        SELECT table_id, table_code
        FROM tables
        WHERE category = :category
          AND min_capacity <= :guests
          AND max_capacity >= :guests
          AND is_active = 1
        ORDER BY table_code
        FOR UPDATE
    ");

    $tableQuery->execute([
        ":category" => $category,
        ":guests" => $guests
    ]);

    $availableTable = null;

    foreach ($tableQuery->fetchAll(PDO::FETCH_ASSOC) as $table) {
        $conflictQuery = $pdo->prepare("
            SELECT COUNT(*)
            FROM reservations
            WHERE table_id = :table_id
              AND reservation_date = :reservation_date
              AND slot_start < :slot_end
              AND slot_end > :slot_start
              AND status NOT IN ('Cancelled', 'No-show')
        ");

        $conflictQuery->execute([
            ":table_id" => $table["table_id"],
            ":reservation_date" => $date,
            ":slot_start" => $slotStart,
            ":slot_end" => $slotEnd
        ]);

        if ($conflictQuery->fetchColumn() == 0) {
            $availableTable = $table;
            break;
        }
    }

    if (!$availableTable) {
        $pdo->rollBack();
        showMessage("No Available Table", "Sorry, no table is available for your selected date and time. Please choose another slot.");
    }

    // Generate reservation code
    $reservationCode = "BV-" . date("Ymd") . "-" . strtoupper(bin2hex(random_bytes(3)));

    // Save reservation
    $insertQuery = $pdo->prepare("
    INSERT INTO reservations (
        reservation_code,
        customer_name,
        customer_email,
        customer_phone,
        guest_count,
        table_id,
        reservation_date,
        slot_start,
        slot_end,
        reservation_fee,
        extra_guest_fee,
        consumable_credit,
        terms_accepted_at,
        status
    ) VALUES (
        :code,
        :name,
        :email,
        :phone,
        :guests,
        :table_id,
        :reservation_date,
        :slot_start,
        :slot_end,
        :reservation_fee,
        :extra_fee,
        :credit,
        NOW(),
        'Pending'
    )
");

    $insertQuery->execute([
        ":code" => $reservationCode,
        ":name" => $name,
        ":email" => $email,
        ":phone" => $phone,
        ":guests" => $guests,
        ":table_id" => $availableTable["table_id"],
        ":reservation_date" => $date,
        ":slot_start" => $slotStart,
        ":slot_end" => $slotEnd,
        ":reservation_fee" => $baseFee,
        ":extra_fee" => $extraFee,
        ":credit" => $consumableCredit
    ]);

    $reservationId = (int)$pdo->lastInsertId();

    // Optional: save pre-order items if reservation_items table exists
    if (!empty($preorderItems) && $reservationId > 0) {
        $checkItemsTable = $pdo->query("SHOW TABLES LIKE 'reservation_items'");
        if ($checkItemsTable && $checkItemsTable->rowCount() > 0) {
            $itemStmt = $pdo->prepare("
                INSERT INTO reservation_items (
                    reservation_id,
                    item_name,
                    quantity,
                    unit_price,
                    line_total
                ) VALUES (
                    :reservation_id,
                    :item_name,
                    :quantity,
                    :unit_price,
                    :line_total
                )
            ");
            foreach ($preorderItems as $pItem) {
                $qty = (int)$pItem['qty'];
                $price = (float)$pItem['price'];
                $itemStmt->execute([
                    ':reservation_id' => $reservationId,
                    ':item_name'      => $pItem['name'],
                    ':quantity'       => $qty,
                    ':unit_price'     => $price,
                    ':line_total'     => $qty * $price,
                ]);
            }
        }
    }

    $pdo->commit();

    // Clear pre-order session after successful submission
    unset($_SESSION['bv_preorder']);

    $preorderHtml = '';
    if (!empty($preorderItems)) {
        $preorderHtml .= '<div style="margin-top:16px;padding:14px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;">';
        $preorderHtml .= '<strong>Pre-Ordered Dishes:</strong><ul style="margin:8px 0 10px;padding-left:20px;">';
        foreach ($preorderItems as $pItem) {
            $qty = (int)$pItem['qty'];
            $price = (float)$pItem['price'];
            $preorderHtml .= '<li>' . htmlspecialchars($pItem['name']) . ' &times; ' . $qty . ' — ₱' . number_format($qty * $price, 2) . '</li>';
        }
        $preorderHtml .= '</ul>';
        $preorderHtml .= '<strong>Estimated Food Subtotal: ₱' . number_format($preorderSubtotal, 2) . '</strong>';
        $preorderHtml .= '</div>';
    }

    showMessage(
        "Reservation Submitted!",
        "Your reservation code is " . $reservationCode .
        ". Assigned table: " . $availableTable["table_code"] .
        ". Your reservation is currently Pending.",
        $preorderHtml
    );

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    showMessage("Reservation Error", "Something went wrong while saving your reservation. Please try again.");
}
?>