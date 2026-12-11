<?php
require_once '../config/db.php';

$successMessage = '';
$errorMessage = '';

$validTableStatuses = ['Available', 'Reserved', 'Occupied', 'Maintenance'];

// Handle table status or active toggle updates
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $tableId = filter_input(INPUT_POST, 'table_id', FILTER_VALIDATE_INT);

    if (!$tableId || $tableId <= 0) {
        $errorMessage = 'Invalid table selected.';
    } else {
        try {
            $findStmt = $pdo->prepare("
                SELECT table_id, table_code, table_name, status, is_active
                FROM tables
                WHERE table_id = :table_id
                LIMIT 1
            ");
            $findStmt->execute([':table_id' => $tableId]);
            $tableRow = $findStmt->fetch(PDO::FETCH_ASSOC);

            if (!$tableRow) {
                $errorMessage = 'Table record not found.';
            } elseif ($_POST['action'] === 'update_table_status') {
                $newStatus = trim((string)($_POST['new_status'] ?? ''));

                if (!in_array($newStatus, $validTableStatuses, true)) {
                    $errorMessage = 'Invalid table status selected.';
                } else {
                    $updateStmt = $pdo->prepare("
                        UPDATE tables
                        SET status = :status
                        WHERE table_id = :table_id
                    ");
                    $updateStmt->execute([
                        ':status'   => $newStatus,
                        ':table_id' => $tableId,
                    ]);

                    $successMessage = "Table {$tableRow['table_code']} status updated to {$newStatus}.";
                }
            } elseif ($_POST['action'] === 'toggle_active') {
                $newActive = ((int)$tableRow['is_active'] === 1) ? 0 : 1;

                $toggleStmt = $pdo->prepare("
                    UPDATE tables
                    SET is_active = :is_active
                    WHERE table_id = :table_id
                ");
                $toggleStmt->execute([
                    ':is_active' => $newActive,
                    ':table_id'  => $tableId,
                ]);

                $stateLabel = $newActive === 1 ? 'Active' : 'Inactive';
                $successMessage = "Table {$tableRow['table_code']} is now {$stateLabel}.";
            }
        } catch (PDOException $e) {
            $errorMessage = 'Database error while updating table. Please try again.';
        }
    }
}

// Fetch all tables + count of today's active reservations per table
$tablesStmt = $pdo->query("
    SELECT
        t.table_id,
        t.table_code,
        t.table_name,
        t.category,
        t.min_capacity,
        t.base_capacity,
        t.max_capacity,
        t.reservation_fee,
        t.status,
        t.is_active,
        (
            SELECT COUNT(*)
            FROM reservations r
            WHERE r.table_id = t.table_id
              AND r.reservation_date = CURDATE()
              AND r.status IN ('Pending', 'Confirmed', 'Seated')
        ) AS today_bookings
    FROM tables t
    ORDER BY
        FIELD(t.category, 'Standard', 'Family', 'VIP'),
        t.table_code ASC
");
$tables = $tablesStmt->fetchAll(PDO::FETCH_ASSOC);

// Summary counters
$totalTables = count($tables);
$activeTables = 0;
$availableTables = 0;
$occupiedOrReserved = 0;

foreach ($tables as $t) {
    if ((int)$t['is_active'] === 1) {
        $activeTables++;
    }
    if (strcasecmp((string)$t['status'], 'Available') === 0 && (int)$t['is_active'] === 1) {
        $availableTables++;
    }
    if (in_array(strtolower(trim((string)$t['status'])), ['reserved', 'occupied'], true)) {
        $occupiedOrReserved++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Table Management | Bella Vista Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Playfair+Display:wght@400;500;600;700&display=swap" rel="stylesheet">

    <style>
        :root {
            --bv-bg: #eef2f6;
            --bv-card: #ffffff;
            --bv-text: #1f2937;
            --bv-muted: #6b7280;
            --bv-border: #e5e7eb;
            --bv-accent: #c59b5f;
            --bv-row-hover: #f8fafc;
        }

        *, *::before, *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background-color: #E6EDF5;
            color: var(--bv-text);
            font-family: "Poppins", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            line-height: 1.5;
        }

        .navbar {
            background-color: #ffffff;
            border-bottom: 1px solid var(--bv-border);
        }

        .navbar-content {
            max-width: 1220px;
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

        .admin-tables {
            padding: 36px 16px 64px;
            min-height: 100vh;
        }

        .container {
            max-width: 1220px;
            margin: 0 auto;
        }

        .admin-header {
            text-align: center;
            margin-bottom: 32px;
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

        .alert {
            padding: 14px 18px;
            border-radius: 10px;
            margin-bottom: 20px;
            font-size: 0.92rem;
            font-weight: 500;
            border: 1px solid transparent;
        }

        .alert-success {
            background-color: #ecfdf5;
            color: #065f46;
            border-color: #a7f3d0;
        }

        .alert-error {
            background-color: #fef2f2;
            color: #991b1b;
            border-color: #fecaca;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }

        .summary-card {
            background-color: var(--bv-card);
            border: 1px solid var(--bv-border);
            border-radius: 14px;
            padding: 20px 24px;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.05);
        }

        .summary-card h3 {
            margin: 0 0 8px;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--bv-muted);
        }

        .summary-card p {
            margin: 0;
            font-family: Georgia, "Times New Roman", Times, serif;
            font-size: 1.85rem;
            font-weight: 700;
            color: #111827;
        }

        .table-card {
            background-color: var(--bv-card);
            border: 1px solid var(--bv-border);
            border-radius: 14px;
            padding: 32px 36px;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.05);
        }

        .table-card h2 {
            margin: 0 0 22px;
            padding-bottom: 14px;
            border-bottom: 1px solid var(--bv-border);
            font-family: Georgia, "Times New Roman", Times, serif;
            font-size: 1.4rem;
            font-weight: 700;
            color: #111827;
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.92rem;
            text-align: left;
        }

        .data-table thead th {
            padding: 12px 14px;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--bv-muted);
            background-color: #f9fafb;
            border-bottom: 2px solid var(--bv-border);
            white-space: nowrap;
        }

        .data-table tbody td {
            padding: 14px 14px;
            border-bottom: 1px solid var(--bv-border);
            color: var(--bv-text);
            vertical-align: middle;
            white-space: nowrap;
        }

        .data-table tbody tr:last-child td {
            border-bottom: none;
        }

        .data-table tbody tr:hover {
            background-color: var(--bv-row-hover);
        }

        .row-inactive {
            opacity: 0.65;
            background-color: #f9fafb;
        }

        .code-text {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.88rem;
            font-weight: 700;
            color: #111827;
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 600;
            border: 1px solid transparent;
        }

        .status-available {
            background-color: #ecfdf5;
            color: #065f46;
            border-color: #a7f3d0;
        }

        .status-reserved {
            background-color: #fef9ec;
            color: #92400e;
            border-color: #fde68a;
        }

        .status-occupied {
            background-color: #fef2f2;
            color: #991b1b;
            border-color: #fecaca;
        }

        .status-maintenance {
            background-color: #f3f4f6;
            color: #374151;
            border-color: #d1d5db;
        }

        .active-yes {
            background-color: #eff6ff;
            color: #1e40af;
            border-color: #bfdbfe;
        }

        .active-no {
            background-color: #f3f4f6;
            color: #6b7280;
            border-color: #e5e7eb;
        }

        .actions-wrap {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .inline-form {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin: 0;
        }

        .status-select {
            padding: 6px 8px;
            border: 1px solid #d1d5db;
            border-radius: 7px;
            background-color: #ffffff;
            font-size: 0.82rem;
        }

        .btn-save {
            padding: 6px 11px;
            border: none;
            border-radius: 7px;
            background-color: var(--bv-accent);
            color: #ffffff;
            font-size: 0.82rem;
            font-weight: 600;
            cursor: pointer;
        }

        .btn-toggle {
            padding: 6px 10px;
            border: 1px solid #d1d5db;
            border-radius: 7px;
            background-color: #ffffff;
            color: var(--bv-text);
            font-size: 0.82rem;
            font-weight: 600;
            cursor: pointer;
        }

        .btn-toggle:hover {
            background-color: #f3f4f6;
        }

        @media (max-width: 768px) {
            .admin-tables {
                padding: 24px 12px 48px;
            }

            .table-card {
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
            <a href="dashboard.php">Dashboard</a>
            <a href="reservations.php">Reservations</a>
            <a href="menu.php">Menu</a>
            <a href="tables.php" class="active">Tables</a>
            <a href="../logout.php" class="bv-logout-btn">Logout</a>
        </nav>
    </div>
</header>

<section class="admin-tables">
    <div class="container">

        <div class="admin-header">
            <h1>Table Management</h1>
            <p>Monitor capacities, real-time statuses, and active availability of Bella Vista tables.</p>
        </div>

        <?php if ($successMessage !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($successMessage) ?></div>
        <?php endif; ?>

        <?php if ($errorMessage !== ''): ?>
            <div class="alert alert-error"><?= htmlspecialchars($errorMessage) ?></div>
        <?php endif; ?>

        <div class="summary-grid">
            <div class="summary-card">
                <h3>Total Tables</h3>
                <p><?= number_format($totalTables) ?></p>
            </div>
            <div class="summary-card">
                <h3>Active Tables</h3>
                <p><?= number_format($activeTables) ?></p>
            </div>
            <div class="summary-card">
                <h3>Available Now</h3>
                <p><?= number_format($availableTables) ?></p>
            </div>
            <div class="summary-card">
                <h3>Reserved / Occupied</h3>
                <p><?= number_format($occupiedOrReserved) ?></p>
            </div>
        </div>

        <div class="table-card">
            <h2>Restaurant Tables</h2>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Table Name</th>
                            <th>Category</th>
                            <th>Capacity</th>
                            <th>Base Fee</th>
                            <th>Today's Bookings</th>
                            <th>Status</th>
                            <th>Visibility</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tables as $table): ?>
                            <?php
                                $isActive = ((int)$table['is_active'] === 1);
                                $statusRaw = trim((string)($table['status'] ?? 'Available'));
                                if (strcasecmp($statusRaw, 'Clean-up') === 0 || strcasecmp($statusRaw, 'Cleanup') === 0) {
                                    $statusRaw = 'Maintenance';
                                }
                                $statusClass = match (strtolower($statusRaw)) {
                                    'available'   => 'status-available',
                                    'reserved'    => 'status-reserved',
                                    'occupied'    => 'status-occupied',
                                    'maintenance' => 'status-maintenance',
                                    default       => 'status-available',
                                };
                            ?>
                            <tr class="<?= $isActive ? '' : 'row-inactive' ?>">
                                <td class="code-text"><?= htmlspecialchars($table['table_code']) ?></td>
                                <td><?= htmlspecialchars($table['table_name']) ?></td>
                                <td><?= htmlspecialchars($table['category']) ?></td>
                                <td>
                                    <?= (int)$table['min_capacity'] ?>–<?= (int)$table['max_capacity'] ?> guests
                                    <?php if ((int)$table['base_capacity'] < (int)$table['max_capacity']): ?>
                                        <small style="color:#6b7280;">(base <?= (int)$table['base_capacity'] ?>)</small>
                                    <?php endif; ?>
                                </td>
                                <td>₱<?= number_format((float)$table['reservation_fee'], 2) ?></td>
                                <td><?= (int)$table['today_bookings'] ?></td>
                                <td>
                                    <span class="badge <?= $statusClass ?>">
                                        <?= htmlspecialchars($statusRaw) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="badge <?= $isActive ? 'active-yes' : 'active-no' ?>">
                                        <?= $isActive ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="actions-wrap">
                                        <form method="POST" action="" class="inline-form">
                                            <input type="hidden" name="action" value="update_table_status">
                                            <input type="hidden" name="table_id" value="<?= (int)$table['table_id'] ?>">
                                            <select name="new_status" class="status-select">
                                                <?php foreach ($validTableStatuses as $st): ?>
                                                    <option value="<?= htmlspecialchars($st) ?>" <?= strcasecmp($statusRaw, $st) === 0 ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($st) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn-save">Save</button>
                                        </form>

                                        <form method="POST" action="" class="inline-form">
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="table_id" value="<?= (int)$table['table_id'] ?>">
                                            <button type="submit" class="btn-toggle">
                                                <?= $isActive ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</section>

</body>
</html>