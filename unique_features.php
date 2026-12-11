<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Available custom ingredient modifiers for Bella Vista dishes.
 */
function bv_get_ingredient_modifiers(): array
{
    return [
        'none' => [
            'label' => 'Standard Recipe',
            'price_delta' => 0.00,
            'kitchen_note' => 'Standard preparation',
        ],
        'no_onions' => [
            'label' => 'No Onions',
            'price_delta' => 0.00,
            'kitchen_note' => 'Hold onions',
        ],
        'extra_sauce' => [
            'label' => 'Extra Sauce',
            'price_delta' => 25.00,
            'kitchen_note' => 'Add extra sauce (+₱25)',
        ],
        'less_spicy' => [
            'label' => 'Less Spicy',
            'price_delta' => 0.00,
            'kitchen_note' => 'Mild / less chili',
        ],
        'extra_peanuts' => [
            'label' => 'Extra Roasted Peanuts / Dip',
            'price_delta' => 30.00,
            'kitchen_note' => 'Extra dip / peanuts (+₱30)',
        ],
    ];
}

function bv_resolve_modifier(?string $modKey): array
{
    $all = bv_get_ingredient_modifiers();
    $key = trim((string)$modKey);
    if ($key !== '' && isset($all[$key])) {
        return ['key' => $key] + $all[$key];
    }
    return ['key' => 'none'] + $all['none'];
}

/**
 * Ensures ingredients, menu_item_ingredients, ambience_settings, and reservation_ratings
 * tables exist and seeds realistic default records if empty.
 */
function bv_ensure_unique_feature_tables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ingredients (
            ingredient_id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL UNIQUE,
            unit VARCHAR(30) NOT NULL DEFAULT 'servings',
            stock_qty DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            reorder_level DECIMAL(10,2) NOT NULL DEFAULT 5.00,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS menu_item_ingredients (
            id INT AUTO_INCREMENT PRIMARY KEY,
            item_id INT NOT NULL,
            ingredient_id INT NOT NULL,
            qty_required DECIMAL(10,2) NOT NULL DEFAULT 1.00,
            UNIQUE KEY uniq_item_ing (item_id, ingredient_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ambience_settings (
            setting_id INT AUTO_INCREMENT PRIMARY KEY,
            zone_name VARCHAR(80) NOT NULL UNIQUE,
            profile_name VARCHAR(80) NOT NULL,
            lighting_mode VARCHAR(80) NOT NULL,
            music_playlist VARCHAR(120) NOT NULL,
            temperature_c DECIMAL(4,1) NOT NULL DEFAULT 22.0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS reservation_ratings (
            rating_id INT AUTO_INCREMENT PRIMARY KEY,
            reservation_id INT NOT NULL UNIQUE,
            reservation_code VARCHAR(50) NOT NULL,
            rating_stars TINYINT NOT NULL DEFAULT 5,
            comment_text TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $ingCount = (int)$pdo->query("SELECT COUNT(*) FROM ingredients")->fetchColumn();
    if ($ingCount === 0) {
        $seedIng = [
            ['Pork Knuckle Cut', 'servings', 12.00, 3.00],
            ['Beef & Peanut Base', 'servings', 15.00, 4.00],
            ['Salmon Fillet', 'servings', 4.00, 2.00],
            ['Fresh Greens & Herbs', 'servings', 25.00, 5.00],
            ['Shrimp & Tamarind Stock', 'servings', 18.00, 4.00],
            ['Cream & Mushroom Base', 'servings', 20.00, 5.00],
            ['Dessert & Shake Mixes', 'servings', 30.00, 6.00],
        ];
        $insIng = $pdo->prepare("
            INSERT INTO ingredients (name, unit, stock_qty, reorder_level)
            VALUES (:name, :unit, :stock_qty, :reorder_level)
        ");
        foreach ($seedIng as $s) {
            $insIng->execute([
                ':name'          => $s[0],
                ':unit'          => $s[1],
                ':stock_qty'     => $s[2],
                ':reorder_level' => $s[3],
            ]);
        }
    }

    $ambCount = (int)$pdo->query("SELECT COUNT(*) FROM ambience_settings")->fetchColumn();
    if ($ambCount === 0) {
        $seedAmb = [
            ['Main Dining Hall', 'Candlelight Amber Evening', 'Warm Amber Dim (35%)', 'Acoustic Soul & Lounge', 21.5],
            ['VIP Function Room 1', 'Private Executive Dining', 'Soft Warm Spot + Cove (50%)', 'Instrumental Jazz Classics', 20.5],
            ['VIP Function Room 2', 'Celebration & Banquet Mode', 'Warm Festive Glow (70%)', 'Upbeat Acoustic & OPM', 21.0],
        ];
        $insAmb = $pdo->prepare("
            INSERT INTO ambience_settings (zone_name, profile_name, lighting_mode, music_playlist, temperature_c)
            VALUES (:zone_name, :profile_name, :lighting_mode, :music_playlist, :temperature_c)
        ");
        foreach ($seedAmb as $a) {
            $insAmb->execute([
                ':zone_name'      => $a[0],
                ':profile_name'   => $a[1],
                ':lighting_mode'  => $a[2],
                ':music_playlist' => $a[3],
                ':temperature_c'  => $a[4],
            ]);
        }
    }
}

/**
 * Syncs menu_items.is_sold_out based on linked ingredient stocks.
 * Any menu item linked to an ingredient whose stock_qty < qty_required (or <= 0)
 * is automatically marked is_sold_out = 1.
 */
function bv_sync_menu_stock_availability(PDO $pdo): void
{
    $chkMenu = $pdo->query("SHOW TABLES LIKE 'menu_items'");
    if (!$chkMenu || $chkMenu->rowCount() === 0) {
        return;
    }

    $chkMii = $pdo->query("SHOW TABLES LIKE 'menu_item_ingredients'");
    $chkIng = $pdo->query("SHOW TABLES LIKE 'ingredients'");
    if (!$chkMii || $chkMii->rowCount() === 0 || !$chkIng || $chkIng->rowCount() === 0) {
        return;
    }

    $cols = [];
    foreach ($pdo->query("SHOW COLUMNS FROM menu_items")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (!empty($c['Field'])) {
            $cols[] = (string)$c['Field'];
        }
    }

    if (!in_array('is_sold_out', $cols, true)) {
        return;
    }

    $idCol = in_array('item_id', $cols, true) ? 'item_id' : (in_array('id', $cols, true) ? 'id' : ($cols[0] ?? 'item_id'));

    $links = $pdo->query("
        SELECT
            mii.item_id,
            mii.qty_required,
            ing.stock_qty
        FROM menu_item_ingredients mii
        INNER JOIN ingredients ing ON mii.ingredient_id = ing.ingredient_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (empty($links)) {
        return;
    }

    $depletedItems = [];
    $allLinkedItems = [];

    foreach ($links as $lnk) {
        $itemId = (int)($lnk['item_id'] ?? 0);
        if ($itemId <= 0) {
            continue;
        }
        $allLinkedItems[$itemId] = true;
        $req = (float)($lnk['qty_required'] ?? 1);
        $avail = (float)($lnk['stock_qty'] ?? 0);
        if ($avail < $req || $avail <= 0) {
            $depletedItems[$itemId] = true;
        }
    }

    if (!empty($depletedItems)) {
        $ids = array_keys($depletedItems);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmtDepleted = $pdo->prepare("UPDATE menu_items SET is_sold_out = 1 WHERE `{$idCol}` IN ({$ph})");
        $stmtDepleted->execute($ids);
    }

    foreach (array_keys($allLinkedItems) as $linkedItemId) {
        if (!isset($depletedItems[$linkedItemId])) {
            $stmtRestored = $pdo->prepare("UPDATE menu_items SET is_sold_out = 0 WHERE `{$idCol}` = :id");
            $stmtRestored->execute([':id' => $linkedItemId]);
        }
    }
}

/**
 * Computes bill split breakdowns for Digital Bill Splitter & Itemizer.
 */
function bv_compute_bill_splits(float $netTotal, array $lineItems, int $splitWays = 2): array
{
    $ways = max(2, min(20, $splitWays));
    $safeTotal = max(0.0, $netTotal);
    $evenShare = $ways > 0 ? round($safeTotal / $ways, 2) : $safeTotal;

    $itemized = [];
    foreach ($lineItems as $idx => $item) {
        $qty = max(1, (int)($item['quantity'] ?? 1));
        $unit = max(0.0, (float)($item['unit_price'] ?? 0));
        $lineAmt = round($qty * $unit, 2);
        $itemized[] = [
            'index'      => $idx + 1,
            'name'       => (string)($item['name'] ?? 'Dish'),
            'modifier'   => (string)($item['modifier_label'] ?? ''),
            'quantity'   => $qty,
            'line_total' => $lineAmt,
            'per_person' => round($lineAmt / $ways, 2),
        ];
    }

    return [
        'net_total'  => round($safeTotal, 2),
        'split_ways' => $ways,
        'even_share' => $evenShare,
        'itemized'   => $itemized,
    ];
}

/**
 * Saves or updates a guest rating (1-5 stars) and optional comment for a reservation.
 */
function bv_save_reservation_rating(PDO $pdo, int $reservationId, string $reservationCode, int $stars, string $comment): bool
{
    if ($reservationId <= 0) {
        return false;
    }
    $cleanStars = max(1, min(5, $stars));
    $cleanComment = trim($comment);

    bv_ensure_unique_feature_tables($pdo);

    $stmt = $pdo->prepare("
        INSERT INTO reservation_ratings (reservation_id, reservation_code, rating_stars, comment_text)
        VALUES (:rid, :rcode, :stars, :comment)
        ON DUPLICATE KEY UPDATE
            reservation_code = VALUES(reservation_code),
            rating_stars = VALUES(rating_stars),
            comment_text = VALUES(comment_text),
            updated_at = CURRENT_TIMESTAMP
    ");

    return $stmt->execute([
        ':rid'     => $reservationId,
        ':rcode'   => $reservationCode,
        ':stars'   => $cleanStars,
        ':comment' => $cleanComment !== '' ? $cleanComment : null,
    ]);
}

/**
 * Fetches saved rating record for a reservation if available.
 */
function bv_get_reservation_rating(PDO $pdo, int $reservationId): ?array
{
    if ($reservationId <= 0) {
        return null;
    }
    try {
        bv_ensure_unique_feature_tables($pdo);
        $stmt = $pdo->prepare("
            SELECT rating_id, reservation_id, reservation_code, rating_stars, comment_text, created_at, updated_at
            FROM reservation_ratings
            WHERE reservation_id = :rid
            LIMIT 1
        ");
        $stmt->execute([':rid' => $reservationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Returns average rating, total review count, and recent ratings for admin summary.
 */
function bv_get_ratings_summary(PDO $pdo, int $limit = 5): array
{
    $empty = [
        'avg_stars' => 0.0,
        'total_ratings' => 0,
        'recent' => [],
    ];

    try {
        bv_ensure_unique_feature_tables($pdo);

        $statsStmt = $pdo->query("
            SELECT
                COUNT(*) AS total_ratings,
                COALESCE(AVG(rating_stars), 0) AS avg_stars
            FROM reservation_ratings
        ");
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $safeLimit = max(1, min(25, $limit));
        $recStmt = $pdo->prepare("
            SELECT
                rr.rating_id,
                rr.reservation_id,
                rr.reservation_code,
                rr.rating_stars,
                rr.comment_text,
                rr.created_at,
                r.customer_name
            FROM reservation_ratings rr
            LEFT JOIN reservations r ON rr.reservation_id = r.reservation_id
            ORDER BY rr.updated_at DESC, rr.rating_id DESC
            LIMIT {$safeLimit}
        ");
        $recStmt->execute();
        $recent = $recStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'avg_stars' => round((float)($stats['avg_stars'] ?? 0), 1),
            'total_ratings' => (int)($stats['total_ratings'] ?? 0),
            'recent' => is_array($recent) ? $recent : [],
        ];
    } catch (Throwable $e) {
        return $empty;
    }
}

/**
 * Builds normalized receipt summary values from reservation, pre-order items, and bill split info.
 */
function bv_build_receipt_data(array $reservation, array $preorderRows, ?array $billSplitInfo): array
{
    $preorderTotal = 0.0;
    $normalizedItems = [];
    foreach ($preorderRows as $pRow) {
        $qty = max(1, (int)($pRow['quantity'] ?? 1));
        $unitPrice = (float)($pRow['unit_price'] ?? 0);
        $lineTotal = isset($pRow['line_total']) && (float)$pRow['line_total'] > 0
            ? (float)$pRow['line_total']
            : round($qty * $unitPrice, 2);
        $preorderTotal += $lineTotal;
        $normalizedItems[] = [
            'item_name'  => (string)($pRow['item_name'] ?? 'Dish'),
            'quantity'   => $qty,
            'unit_price' => $unitPrice > 0 ? $unitPrice : round($lineTotal / $qty, 2),
            'line_total' => round($lineTotal, 2),
        ];
    }
    $preorderTotal = round($preorderTotal, 2);

    $credit = max(0.0, round((float)($reservation['consumable_credit'] ?? 0), 2));
    $billTotal = $billSplitInfo !== null && (float)($billSplitInfo['total_amount'] ?? 0) > 0
        ? round((float)$billSplitInfo['total_amount'], 2)
        : $preorderTotal;
    $netBalance = max(0.0, round($billTotal - $credit, 2));

    return [
        'receipt_no'      => 'RCPT-' . (string)($reservation['reservation_code'] ?? 'BV'),
        'items'           => $normalizedItems,
        'preorder_total'  => $preorderTotal,
        'credit'          => $credit,
        'bill_total'      => $billTotal,
        'net_balance'     => $netBalance,
        'bill_split_info' => $billSplitInfo,
    ];
}