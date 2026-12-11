<?php
require_once '../config/db.php';

header('Content-Type: application/json');

$date = $_GET['date'] ?? '';
$guests = filter_var($_GET['guests'] ?? '', FILTER_VALIDATE_INT);

if (!$date || !$guests || $guests < 2 || $guests > 20) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid date or guest count."
    ]);
    exit;
}

$dateObject = DateTime::createFromFormat('!Y-m-d', $date);

if (!$dateObject || $dateObject->format('Y-m-d') !== $date
    || $date < date('Y-m-d')) {
    echo json_encode([
        "success" => false,
        "message" => "Please select a valid future date."
    ]);
    exit;
}

if ($dateObject->format('N') == 1) {
    echo json_encode([
        "success" => false,
        "message" => "Bella Vista is closed every Monday."
    ]);
    exit;
}

if ($guests <= 4) {
    $category = "Standard";
} elseif ($guests <= 8) {
    $category = "Family";
} else {
    $category = "VIP";
}

$timeSlots = [
    "10:00:00" => "12:00:00",
    "12:00:00" => "14:00:00",
    "14:00:00" => "16:00:00",
    "16:00:00" => "18:00:00",
    "18:00:00" => "20:00:00",
    "20:00:00" => "22:00:00"
];

$availableSlots = [];

try {
    foreach ($timeSlots as $start => $end) {
        $query = $pdo->prepare("
            SELECT COUNT(*)
            FROM tables t
            WHERE t.category = :category
              AND t.min_capacity <= :guests
              AND t.max_capacity >= :guests
              AND t.is_active = 1
              AND NOT EXISTS (
                  SELECT 1
                  FROM reservations r
                  WHERE r.table_id = t.table_id
                    AND r.reservation_date = :reservation_date
                    AND r.slot_start < :slot_end
                    AND r.slot_end > :slot_start
                    AND r.status NOT IN ('Cancelled', 'No-show')
              )
        ");

        $query->execute([
            ":category" => $category,
            ":guests" => $guests,
            ":reservation_date" => $date,
            ":slot_start" => $start,
            ":slot_end" => $end
        ]);

        $availableSlots[] = [
            "start" => substr($start, 0, 5),
            "end" => substr($end, 0, 5),
            "available" => ((int) $query->fetchColumn()) > 0
        ];
    }

    echo json_encode([
        "success" => true,
        "slots" => $availableSlots
    ]);

} catch (PDOException $e) {
    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Unable to check available slots."
    ]);
}
?>