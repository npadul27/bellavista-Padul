<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$dbPath = file_exists(__DIR__ . '/config/db.php')
    ? __DIR__ . '/config/db.php'
    : dirname(__DIR__) . '/config/db.php';
require_once $dbPath;

$projectRoot = file_exists(__DIR__ . '/config/db.php') ? __DIR__ : dirname(__DIR__);
$syncFilePath = $projectRoot . '/config/menu_sync.json';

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

function bv_admin_read_sync_store(string $filePath): array
{
    if (!file_exists($filePath)) {
        return [];
    }
    $raw = @file_get_contents($filePath);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function bv_admin_write_sync_store(string $filePath, array $data): bool
{
    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    return @file_put_contents($filePath, $json, LOCK_EX) !== false;
}

function bv_admin_save_override(string $filePath, int $itemId, string $dishName, array $fields): void
{
    $store = bv_admin_read_sync_store($filePath);
    $keyById = 'id_' . $itemId;
    $keyByName = 'name_' . strtolower(trim($dishName));

    $existing = is_array($store[$keyById] ?? null)
        ? $store[$keyById]
        : (is_array($store[$keyByName] ?? null) ? $store[$keyByName] : []);

    $merged = array_merge($existing, $fields, [
        'item_id'    => $itemId,
        'name'       => $dishName,
        'updated_at' => date('Y-m-d H:i:s'),
    ]);

    if ($itemId > 0) {
        $store[$keyById] = $merged;
    }
    if (trim($dishName) !== '') {
        $store[$keyByName] = $merged;
    }

    bv_admin_write_sync_store($filePath, $store);
    $_SESSION['bv_menu_overrides'][$itemId] = $merged;
}

$categoryOptions = [
    'Main Courses / Specialties',
    'Appetizers & Soups',
    'Desserts & Drinks',
];

$modifierOptions = [
    'standard' => [
        'label'       => 'Standard Preparation',
        'price_delta' => 0.00,
    ],
    'no_peanuts' => [
        'label'       => 'No Peanuts (Allergy Safe)',
        'price_delta' => 0.00,
    ],
    'no_seafood' => [
        'label'       => 'No Shrimp / Seafood (Allergy Safe)',
        'price_delta' => 0.00,
    ],
    'no_dairy' => [
        'label'       => 'No Dairy / Butter',
        'price_delta' => 0.00,
    ],
    'no_pork' => [
        'label'       => 'No Pork',
        'price_delta' => 0.00,
    ],
    'no_onions' => [
        'label'       => 'No Onions',
        'price_delta' => 0.00,
    ],
    'less_spicy' => [
        'label'       => 'Less Spicy',
        'price_delta' => 0.00,
    ],
    'extra_spicy' => [
        'label'       => 'Extra Chili / Spicy',
        'price_delta' => 20.00,
    ],
    'extra_sauce' => [
        'label'       => 'Extra House Sauce / Dip',
        'price_delta' => 35.00,
    ],
    'extra_peanuts_sides' => [
        'label'       => 'Extra Roasted Peanuts / Garnish',
        'price_delta' => 45.00,
    ],
];

$defaultMenuItems = [
    ['Crispy Pata', 'Main Courses / Specialties', 780.00, 'Pork knuckle, garlic, bay leaves, peppercorns, salt, cooking oil, soy-vinegar dip.', 'assets/images/crispy-pata.jpg', 0, 1],
    ['Beef Kare-Kare', 'Main Courses / Specialties', 620.00, 'Beef oxtail/tripe, roasted peanuts, annatto oil, eggplant, sitaw, pechay, bagoong.', 'assets/images/beef-kare-kare.jpg', 0, 1],
    ['Grilled Salmon', 'Main Courses / Specialties', 690.00, 'Salmon fillet, lemon, unsalted butter, garlic, herbs, mixed garden greens.', 'assets/images/grilled-salmon.jpg', 1, 1],
    ['Caesar Salad', 'Appetizers & Soups', 280.00, 'Romaine lettuce, parmesan cheese, croutons, egg yolk, garlic, olive oil, Caesar dressing.', 'assets/images/caesar-salad.jpg', 0, 1],
    ['Sinigang na Hipon', 'Appetizers & Soups', 420.00, 'Fresh shrimp, tamarind broth, tomatoes, onions, radish, kangkong, green chili.', 'assets/images/sinigang-hipon.jpg', 0, 1],
    ['Mushroom Soup', 'Appetizers & Soups', 240.00, 'Button/shiitake mushrooms, cream, butter, flour, garlic, onions, toasted herb bread.', 'assets/images/mushroom-soup.jpg', 0, 1],
    ['Halo-Halo Cheesecake', 'Desserts & Drinks', 260.00, 'Cream cheese, sweetened milk, ube halaya, leche flan, kaong, nata de coco, graham crust.', 'assets/images/halo-halo-cheesecake.jpg', 0, 1],
    ['Fresh Fruit Shakes', 'Desserts & Drinks', 180.00, 'Seasonal fresh fruits, milk, ice, simple syrup.', 'assets/images/fresh-fruit-shakes.jpg', 0, 1],
    ['Iced Teas', 'Desserts & Drinks', 140.00, 'Black tea leaves, calamansi/lemon citrus, sugar syrup, ice.', 'assets/images/iced-teas.jpg', 0, 1],
];

function bv_customer_redirect(?string $notice, ?string $error): void
{
    if ($notice !== null && $notice !== '') {
        $_SESSION['bv_customer_menu_notice'] = $notice;
    }
    if ($error !== null && $error !== '') {
        $_SESSION['bv_customer_menu_error'] = $error;
    }
    header('Location: menu.php');
    exit;
}

function bv_customer_get_columns(PDO $pdo, string $table): array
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
        // Ignore if table does not exist yet
    }
    return $cols;
}

function bv_resolve_image_src(string $rawPath, string $projectRoot): string
{
    $clean = trim(str_replace('\\', '/', $rawPath));
    if ($clean === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $clean)) {
        return $clean;
    }
    $trimmed = ltrim($clean, '/');
    if (strpos($trimmed, '../') === 0) {
        $trimmed = substr($trimmed, 3);
    }
    if (file_exists(__DIR__ . '/' . $trimmed)) {
        return $trimmed;
    }
    if (file_exists($projectRoot . '/' . $trimmed)) {
        return '../' . $trimmed;
    }
    return '../' . $trimmed;
}

function bv_handle_food_image_upload(string $fileField, string $dishName, int $itemId, string $projectRoot, string $fallbackPath): string
{
    if (!isset($_FILES[$fileField]) || !is_array($_FILES[$fileField])) {
        return $fallbackPath;
    }
    $errCode = (int)($_FILES[$fileField]['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode === UPLOAD_ERR_NO_FILE) {
        return $fallbackPath;
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        bv_customer_redirect(null, 'Image upload failed (error code ' . $errCode . ').');
    }

    $tmpName = (string)($_FILES[$fileField]['tmp_name'] ?? '');
    $origName = (string)($_FILES[$fileField]['name'] ?? 'dish.jpg');
    $fileSize = (int)($_FILES[$fileField]['size'] ?? 0);

    if ($fileSize > 5 * 1024 * 1024) {
        bv_customer_redirect(null, 'Image file must be 5 MB or smaller.');
    }

    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    if (!in_array($ext, $allowedExts, true)) {
        bv_customer_redirect(null, 'Allowed image formats: JPG, JPEG, PNG, WEBP, GIF.');
    }

    if (@getimagesize($tmpName) === false) {
        bv_customer_redirect(null, 'Uploaded file is not a valid image.');
    }

    $uploadDir = $projectRoot . '/assets/images/uploads';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0775, true);
    }

    $slug = strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/', '-', $dishName), '-'));
    if ($slug === '') {
        $slug = 'dish';
    }
    $newFileName = $slug . '-' . max(1, $itemId) . '-' . time() . '.' . $ext;
    $destAbs = $uploadDir . '/' . $newFileName;

    if (!move_uploaded_file($tmpName, $destAbs)) {
        bv_customer_redirect(null, 'Could not save uploaded image to assets/images/uploads.');
    }

    return 'assets/images/uploads/' . $newFileName;
}

$notice = (string)($_SESSION['bv_customer_menu_notice'] ?? '');
$error = (string)($_SESSION['bv_customer_menu_error'] ?? '');
unset($_SESSION['bv_customer_menu_notice'], $_SESSION['bv_customer_menu_error']);

$hasMenuTable = false;
$menuCols = [];
$idCol = 'item_id';
$nameCol = 'name';
$imgCol = 'image_url';
$descCol = 'description';
$menuItems = [];
$ambienceZones = [];

try {
    if (function_exists('bv_ensure_unique_feature_tables')) {
        bv_ensure_unique_feature_tables($pdo);
    }

    $chk = $pdo->query("SHOW TABLES LIKE 'menu_items'");
    $hasMenuTable = ($chk && $chk->rowCount() > 0);
    if ($hasMenuTable) {
        $menuCols = bv_customer_get_columns($pdo, 'menu_items');
        foreach (['item_id', 'menu_item_id', 'id'] as $cand) {
            if (in_array($cand, $menuCols, true)) {
                $idCol = $cand;
                break;
            }
        }
        foreach (['name', 'item_name', 'dish_name', 'title'] as $cand) {
            if (in_array($cand, $menuCols, true)) {
                $nameCol = $cand;
                break;
            }
        }
        foreach (['image_url', 'image', 'img_path', 'photo'] as $cand) {
            if (in_array($cand, $menuCols, true)) {
                $imgCol = $cand;
                break;
            }
        }
        foreach (['description', 'ingredients', 'main_ingredients', 'details'] as $cand) {
            if (in_array($cand, $menuCols, true)) {
                $descCol = $cand;
                break;
            }
        }

        $whereActive = in_array('is_active', $menuCols, true) ? " WHERE COALESCE(is_active, 1) = 1 " : " ";
        $orderSql = in_array('category', $menuCols, true)
            ? " ORDER BY `category` ASC, `{$nameCol}` ASC"
            : " ORDER BY `{$nameCol}` ASC";
        $menuItems = $pdo->query("SELECT * FROM menu_items" . $whereActive . $orderSql)->fetchAll(PDO::FETCH_ASSOC);
    }

    $chkAmb = $pdo->query("SHOW TABLES LIKE 'ambience_settings'");
    if ($chkAmb && $chkAmb->rowCount() > 0) {
        $ambienceZones = $pdo->query("SELECT * FROM ambience_settings ORDER BY setting_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    $error = ($error !== '' ? $error . ' | ' : '') . 'Database load error: ' . $e->getMessage();
}

$syncStore = bv_admin_read_sync_store($syncFilePath);

$knownNameKeys = [];
foreach ($menuItems as $existingRow) {
    $exName = strtolower(trim((string)($existingRow[$nameCol] ?? $existingRow['name'] ?? '')));
    if ($exName !== '') {
        $knownNameKeys[$exName] = true;
    }
}

if (empty($menuItems) && !$hasMenuTable) {
    foreach ($defaultMenuItems as $idx => $d) {
        $dNameLower = strtolower(trim($d[0]));
        $knownNameKeys[$dNameLower] = true;
        $menuItems[] = [
            $idCol        => $idx + 1,
            $nameCol      => $d[0],
            'category'    => $d[1],
            'price'       => $d[2],
            $descCol      => $d[3],
            'image_url'   => $d[4],
            'is_sold_out' => $d[5],
            'is_active'   => $d[6],
        ];
    }
}

$maxExistingId = 0;
foreach ($menuItems as $mExisting) {
    $maxExistingId = max($maxExistingId, (int)($mExisting[$idCol] ?? 0));
}
foreach ($syncStore as $sKey => $sVal) {
    if (!is_array($sVal)) {
        continue;
    }
    $sId = (int)($sVal['item_id'] ?? 0);
    $maxExistingId = max($maxExistingId, $sId);
    $sName = trim((string)($sVal['name'] ?? ''));
    $sNameKey = strtolower($sName);
    $isCreated = !empty($sVal['is_custom_created']);

    if ($sName !== '' && !isset($knownNameKeys[$sNameKey]) && (!$hasMenuTable || $isCreated)) {
        $newId = $sId > 0 ? $sId : (++$maxExistingId);
        $knownNameKeys[$sNameKey] = true;
        $menuItems[] = [
            $idCol        => $newId,
            $nameCol      => $sName,
            'category'    => (string)($sVal['category'] ?? 'Main Courses / Specialties'),
            'price'       => (float)($sVal['price'] ?? 0),
            $descCol      => (string)($sVal['description'] ?? ''),
            $imgCol       => (string)($sVal['image'] ?? ''),
            'image_url'   => (string)($sVal['image'] ?? ''),
            'is_sold_out' => (int)($sVal['is_sold_out'] ?? 0),
            'is_active'   => 1,
        ];
    }
}

foreach ($menuItems as &$mItemRef) {
    $mIdTmp = (int)($mItemRef[$idCol] ?? 0);
    $mNameTmp = strtolower(trim((string)($mItemRef[$nameCol] ?? $mItemRef['name'] ?? '')));
    $ov = $syncStore['id_' . $mIdTmp]
        ?? $syncStore['name_' . $mNameTmp]
        ?? ($_SESSION['bv_menu_overrides'][$mIdTmp] ?? null);

    if (is_array($ov)) {
        if (!empty($ov['category'])) {
            $mItemRef['category'] = (string)$ov['category'];
        }
        if (isset($ov['price']) && is_numeric($ov['price'])) {
            $mItemRef['price'] = (float)$ov['price'];
        }
        if (isset($ov['description'])) {
            $mItemRef[$descCol] = (string)$ov['description'];
            $mItemRef['description'] = (string)$ov['description'];
        }
        if (isset($ov['is_sold_out'])) {
            $mItemRef['is_sold_out'] = (int)$ov['is_sold_out'];
        }
        if (isset($ov['image']) && (string)$ov['image'] !== '') {
            $mItemRef[$imgCol] = (string)$ov['image'];
            $mItemRef['image_url'] = (string)$ov['image'];
        }
    }
}
unset($mItemRef);

$menuById = [];
foreach ($menuItems as $mRow) {
    $mId = (int)($mRow[$idCol] ?? 0);
    if ($mId > 0) {
        $menuById[$mId] = $mRow;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = (string)($_POST['action'] ?? '');

    if ($postAction === 'create_food_item') {
        $newDishName = trim((string)($_POST['new_name'] ?? ''));
        $newCategory = trim((string)($_POST['new_category'] ?? 'Main Courses / Specialties'));
        if (!in_array($newCategory, $categoryOptions, true)) {
            $newCategory = 'Main Courses / Specialties';
        }
        $newPrice = isset($_POST['new_price']) ? (float)$_POST['new_price'] : -1.0;
        $newDesc = trim((string)($_POST['new_ingredients'] ?? ''));
        $newAvail = trim((string)($_POST['new_availability'] ?? 'available'));
        $newSoldOut = ($newAvail === 'sold_out') ? 1 : 0;
        $typedImg = trim((string)($_POST['new_image_path'] ?? ''));

        if ($newDishName === '') {
            bv_customer_redirect(null, 'Please enter a food item name.');
        }
        if ($newPrice < 0) {
            bv_customer_redirect(null, 'Please enter a valid price (₱0.00 or higher).');
        }
        $newPrice = round($newPrice, 2);

        $nextId = $maxExistingId + 1;
        $uploadedOrTypedImg = bv_handle_food_image_upload('new_image_file', $newDishName, $nextId, $projectRoot, $typedImg);

        $insertedDbId = 0;
        if ($hasMenuTable && !empty($menuCols)) {
            $insertCols = [];
            $insertVals = [];
            $insertParams = [];

            if (in_array($nameCol, $menuCols, true)) {
                $insertCols[] = "`{$nameCol}`";
                $insertVals[] = ":name";
                $insertParams[':name'] = $newDishName;
            }
            if (in_array('category', $menuCols, true)) {
                $insertCols[] = "`category`";
                $insertVals[] = ":category";
                $insertParams[':category'] = $newCategory;
            }
            if (in_array('price', $menuCols, true)) {
                $insertCols[] = "`price`";
                $insertVals[] = ":price";
                $insertParams[':price'] = $newPrice;
            }
            if (in_array($descCol, $menuCols, true)) {
                $insertCols[] = "`{$descCol}`";
                $insertVals[] = ":description";
                $insertParams[':description'] = $newDesc;
            } elseif (in_array('description', $menuCols, true)) {
                $insertCols[] = "`description`";
                $insertVals[] = ":description";
                $insertParams[':description'] = $newDesc;
            }
            if ($uploadedOrTypedImg !== '') {
                if (in_array($imgCol, $menuCols, true)) {
                    $insertCols[] = "`{$imgCol}`";
                    $insertVals[] = ":image_path";
                    $insertParams[':image_path'] = $uploadedOrTypedImg;
                } elseif (in_array('image_url', $menuCols, true)) {
                    $insertCols[] = "`image_url`";
                    $insertVals[] = ":image_path";
                    $insertParams[':image_path'] = $uploadedOrTypedImg;
                } elseif (in_array('image', $menuCols, true)) {
                    $insertCols[] = "`image`";
                    $insertVals[] = ":image_path";
                    $insertParams[':image_path'] = $uploadedOrTypedImg;
                }
            }
            if (in_array('is_sold_out', $menuCols, true)) {
                $insertCols[] = "`is_sold_out`";
                $insertVals[] = ":is_sold_out";
                $insertParams[':is_sold_out'] = $newSoldOut;
            }
            if (in_array('is_active', $menuCols, true)) {
                $insertCols[] = "`is_active`";
                $insertVals[] = ":is_active";
                $insertParams[':is_active'] = 1;
            }

            if (!empty($insertCols)) {
                try {
                    $insSql = "INSERT INTO `menu_items` (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $insertVals) . ")";
                    $insStmt = $pdo->prepare($insSql);
                    $insStmt->execute($insertParams);
                    $insertedDbId = (int)$pdo->lastInsertId();
                } catch (PDOException $e) {
                    // Fallback to sync store below
                }
            }
        }

        $finalItemId = $insertedDbId > 0 ? $insertedDbId : $nextId;
        bv_admin_save_override($syncFilePath, $finalItemId, $newDishName, [
            'category'          => $newCategory,
            'price'             => $newPrice,
            'description'       => $newDesc,
            'is_sold_out'       => $newSoldOut,
            'image'             => $uploadedOrTypedImg,
            'is_custom_created' => true,
        ]);

        bv_customer_redirect("Created new food item \"{$newDishName}\" in {$newCategory} (synced to customer menu).", null);
    } elseif ($postAction === 'toggle_availability') {
        $dishId = (int)($_POST['item_id'] ?? 0);
        if (!isset($menuById[$dishId])) {
            bv_customer_redirect(null, 'Selected dish was not found.');
        }

        $dishRow = $menuById[$dishId];
        $dishName = (string)($dishRow[$nameCol] ?? $dishRow['name'] ?? 'Dish');
        $currentlySoldOut = (int)($dishRow['is_sold_out'] ?? 0) === 1;
        $newSoldOut = $currentlySoldOut ? 0 : 1;

        if ($hasMenuTable && in_array('is_sold_out', $menuCols, true)) {
            try {
                $updStmt = $pdo->prepare("UPDATE `menu_items` SET `is_sold_out` = :so WHERE `{$idCol}` = :id");
                $updStmt->execute([
                    ':so' => $newSoldOut,
                    ':id' => $dishId,
                ]);
            } catch (PDOException $e) {
                // Fallback to shared store below
            }
        }

        bv_admin_save_override($syncFilePath, $dishId, $dishName, [
            'category'    => (string)($dishRow['category'] ?? 'Main Courses / Specialties'),
            'price'       => (float)($dishRow['price'] ?? 0),
            'description' => (string)($dishRow[$descCol] ?? $dishRow['description'] ?? ''),
            'is_sold_out' => $newSoldOut,
            'image'       => (string)($dishRow[$imgCol] ?? $dishRow['image_url'] ?? $dishRow['image'] ?? ''),
        ]);

        $statusLabel = $newSoldOut === 1 ? 'SOLD OUT' : 'AVAILABLE';
        bv_customer_redirect("{$dishName} is now marked as {$statusLabel} (synced to customer menu).", null);
    } elseif ($postAction === 'update_menu_item') {
        $dishId = (int)($_POST['item_id'] ?? 0);
        $newPrice = isset($_POST['price']) ? (float)$_POST['price'] : -1.0;
        $newIngredients = trim((string)($_POST['ingredients_text'] ?? ''));
        $availabilityChoice = trim((string)($_POST['availability_status'] ?? 'available'));
        $newSoldOut = ($availabilityChoice === 'sold_out') ? 1 : 0;
        $typedImagePath = trim((string)($_POST['image_path_input'] ?? ''));

        if (!isset($menuById[$dishId])) {
            bv_customer_redirect(null, 'Selected dish was not found.');
        }
        if ($newPrice < 0) {
            bv_customer_redirect(null, 'Please enter a valid price (₱0.00 or higher).');
        }

        $newPrice = round($newPrice, 2);
        $dishRow = $menuById[$dishId];
        $dishName = (string)($dishRow[$nameCol] ?? $dishRow['name'] ?? 'Dish');
        $currentImg = (string)($dishRow[$imgCol] ?? $dishRow['image_url'] ?? $dishRow['image'] ?? '');
        $finalImgPath = bv_handle_food_image_upload('dish_image_file', $dishName, $dishId, $projectRoot, $typedImagePath !== '' ? $typedImagePath : $currentImg);

        if ($hasMenuTable && !empty($menuCols)) {
            $sets = [];
            $params = [':id' => $dishId];

            if (in_array('price', $menuCols, true)) {
                $sets[] = "`price` = :price";
                $params[':price'] = $newPrice;
            }
            if (in_array('is_sold_out', $menuCols, true)) {
                $sets[] = "`is_sold_out` = :is_sold_out";
                $params[':is_sold_out'] = $newSoldOut;
            }
            if ($newIngredients !== '') {
                if (in_array('description', $menuCols, true)) {
                    $sets[] = "`description` = :desc_val";
                    $params[':desc_val'] = $newIngredients;
                } elseif (in_array('ingredients', $menuCols, true)) {
                    $sets[] = "`ingredients` = :desc_val";
                    $params[':desc_val'] = $newIngredients;
                } elseif (in_array('main_ingredients', $menuCols, true)) {
                    $sets[] = "`main_ingredients` = :desc_val";
                    $params[':desc_val'] = $newIngredients;
                }
            }
            if ($finalImgPath !== '') {
                if (in_array('image_url', $menuCols, true)) {
                    $sets[] = "`image_url` = :img_val";
                    $params[':img_val'] = $finalImgPath;
                } elseif (in_array('image', $menuCols, true)) {
                    $sets[] = "`image` = :img_val";
                    $params[':img_val'] = $finalImgPath;
                } elseif (in_array('img_path', $menuCols, true)) {
                    $sets[] = "`img_path` = :img_val";
                    $params[':img_val'] = $finalImgPath;
                }
            }

            if (!empty($sets)) {
                try {
                    $updSql = "UPDATE `menu_items` SET " . implode(', ', $sets) . " WHERE `{$idCol}` = :id";
                    $updStmt = $pdo->prepare($updSql);
                    $updStmt->execute($params);
                } catch (PDOException $e) {
                    // Fallback to shared store below
                }
            }
        }

        $finalDesc = $newIngredients !== '' ? $newIngredients : (string)($dishRow[$descCol] ?? $dishRow['description'] ?? '');
        bv_admin_save_override($syncFilePath, $dishId, $dishName, [
            'category'    => (string)($dishRow['category'] ?? 'Main Courses / Specialties'),
            'price'       => $newPrice,
            'description' => $finalDesc,
            'is_sold_out' => $newSoldOut,
            'image'       => $finalImgPath,
        ]);

        $statusLabel = $newSoldOut === 1 ? 'Sold Out' : 'Available';
        bv_customer_redirect("Updated {$dishName} (Price: ₱" . number_format($newPrice, 2) . ", Status: {$statusLabel}, synced to customer menu).", null);
    } elseif ($postAction === 'add_to_bag') {
        $dishId = (int)($_POST['item_id'] ?? 0);
        $qty = max(1, min(50, (int)($_POST['qty'] ?? 1)));
        $selectedModKey = (string)($_POST['modifier_key'] ?? 'standard');
        $customNote = trim((string)($_POST['custom_note'] ?? ''));

        if (!isset($menuById[$dishId])) {
            bv_customer_redirect(null, 'Selected dish was not found.');
        }

        $dishRow = $menuById[$dishId];
        $isSoldOut = (int)($dishRow['is_sold_out'] ?? 0) === 1;
        if ($isSoldOut) {
            bv_customer_redirect(null, 'Sorry, "' . (string)($dishRow[$nameCol] ?? 'Dish') . '" is currently Sold Out.');
        }

        if (!isset($modifierOptions[$selectedModKey])) {
            $selectedModKey = 'standard';
        }

        $modInfo = $modifierOptions[$selectedModKey];
        $basePrice = (float)($dishRow['price'] ?? 0);
        $modDelta = (float)$modInfo['price_delta'];
        $unitFinalPrice = max(0.0, $basePrice + $modDelta);
        $dishName = (string)($dishRow[$nameCol] ?? $dishRow['name'] ?? 'Dish');

        $modDisplay = $modInfo['label'];
        if ($customNote !== '') {
            $modDisplay .= ' (' . $customNote . ')';
        }

        $_SESSION['bv_preorder_bag'][] = [
            'item_id'        => $dishId,
            'dish_name'      => $dishName,
            'qty'            => $qty,
            'base_price'     => $basePrice,
            'modifier_key'   => $selectedModKey,
            'modifier_label' => $modDisplay,
            'modifier_delta' => $modDelta,
            'unit_price'     => $unitFinalPrice,
            'line_total'     => round($unitFinalPrice * $qty, 2),
        ];

        $guestCount = max(1, (int)($_SESSION['bv_bill_split']['guests'] ?? 2));
        if (count($_SESSION['bv_bill_split']['custom_shares']) !== $guestCount) {
            $_SESSION['bv_bill_split']['custom_shares'] = array_fill(0, $guestCount, 0.0);
        }

        bv_customer_redirect("Added {$qty}x {$dishName} ({$modDisplay}) to your Pre-Order Bag.", null);
    } elseif ($postAction === 'remove_bag_item') {
        $idx = (int)($_POST['index'] ?? -1);
        if (isset($_SESSION['bv_preorder_bag'][$idx])) {
            array_splice($_SESSION['bv_preorder_bag'], $idx, 1);
            $_SESSION['bv_preorder_bag'] = array_values($_SESSION['bv_preorder_bag']);
            bv_customer_redirect('Removed item from Pre-Order Bag.', null);
        }
        bv_customer_redirect(null, 'Item not found in bag.');
    } elseif ($postAction === 'clear_bag') {
        $_SESSION['bv_preorder_bag'] = [];
        $_SESSION['bv_bill_split']['selected_indices'] = [];
        bv_customer_redirect('Cleared Pre-Order Bag.', null);
    } elseif ($postAction === 'update_bill_split') {
        $mode = (string)($_POST['split_mode'] ?? 'even');
        if (!in_array($mode, ['even', 'full_table', 'by_item', 'custom'], true)) {
            $mode = 'even';
        }
        $guests = max(1, min(20, (int)($_POST['guests'] ?? 2)));
        $payerDiner = max(1, min($guests, (int)($_POST['payer_diner'] ?? 1)));

        $selectedIndices = [];
        if (isset($_POST['item_indices']) && is_array($_POST['item_indices'])) {
            foreach ($_POST['item_indices'] as $val) {
                $i = (int)$val;
                if (isset($_SESSION['bv_preorder_bag'][$i])) {
                    $selectedIndices[] = $i;
                }
            }
            $selectedIndices = array_values(array_unique($selectedIndices));
        }

        $rawCustom = $_POST['custom_shares'] ?? [];
        $cleanCustom = [];
        for ($g = 0; $g < $guests; $g++) {
            $cleanCustom[] = isset($rawCustom[$g]) ? max(0.0, round((float)$rawCustom[$g], 2)) : 0.0;
        }

        $_SESSION['bv_bill_split'] = [
            'mode'             => $mode,
            'guests'           => $guests,
            'payer_diner'      => $payerDiner,
            'selected_indices' => $selectedIndices,
            'custom_shares'    => $cleanCustom,
        ];

        bv_customer_redirect('Updated Digital Bill Splitter settings.', null);
    }
}

$bagItems = $_SESSION['bv_preorder_bag'];
$grandSubtotal = 0.0;
foreach ($bagItems as $bItem) {
    $grandSubtotal += (float)($bItem['line_total'] ?? 0);
}
$grandSubtotal = round($grandSubtotal, 2);

$splitCfg = $_SESSION['bv_bill_split'];
$splitMode = (string)($splitCfg['mode'] ?? 'even');
$splitGuests = max(1, min(20, (int)($splitCfg['guests'] ?? 2)));
$payerDiner = max(1, min($splitGuests, (int)($splitCfg['payer_diner'] ?? 1)));
$selectedIndices = array_values(array_filter((array)($splitCfg['selected_indices'] ?? []), static function ($i) use ($bagItems) {
    return isset($bagItems[(int)$i]);
}));
$customShares = [];
for ($g = 0; $g < $splitGuests; $g++) {
    $customShares[] = isset($splitCfg['custom_shares'][$g]) ? max(0.0, round((float)$splitCfg['custom_shares'][$g], 2)) : 0.0;
}

$selectedItemsTotal = 0.0;
foreach ($selectedIndices as $sIdx) {
    $selectedItemsTotal += (float)($bagItems[$sIdx]['line_total'] ?? 0);
}
$selectedItemsTotal = round($selectedItemsTotal, 2);

$evenSharePerGuest = $splitGuests > 0 ? round($grandSubtotal / $splitGuests, 2) : 0.0;
$customAssignedTotal = round(array_sum($customShares), 2);
$customRemainingDiff = round($grandSubtotal - $customAssignedTotal, 2);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Food Menu, Modifiers &amp; Bill Splitter | Bella Vista</title>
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
        .page-shell {
            max-width: 1220px;
            margin: 0 auto;
            padding: 32px 16px 64px;
        }
        .page-heading {
            margin-bottom: 22px;
        }
        .alert-ok {
            background: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-size: 0.88rem;
            font-weight: 500;
        }
        .alert-err {
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-size: 0.88rem;
            font-weight: 500;
        }
        .ambience-strip {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 14px;
            margin-bottom: 24px;
        }
        .ambience-card {
            background: #ffffff;
            border: 1px solid #B7C7DA;
            border-radius: 12px;
            padding: 14px 16px;
        }
        .create-food-card {
            background: #ffffff;
            border: 1px solid #B7C7DA;
            border-radius: 14px;
            padding: 18px;
            margin-bottom: 22px;
            box-shadow: 0 8px 20px rgba(47, 53, 63, 0.05);
        }
        .create-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 12px;
        }
        .main-layout {
            display: grid;
            grid-template-columns: 1.55fr 1fr;
            gap: 22px;
            align-items: start;
        }
        @media (max-width: 960px) {
            .main-layout {
                grid-template-columns: 1fr;
            }
        }
        .menu-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(270px, 1fr));
            gap: 16px;
        }
        .dish-card {
            background: #ffffff;
            border: 1px solid #B7C7DA;
            border-radius: 14px;
            padding: 16px;
            box-shadow: 0 8px 20px rgba(47, 53, 63, 0.05);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 12px;
        }
        .dish-card.sold-out {
            opacity: 0.78;
            background: #f8fafc;
        }
        .dish-head {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 10px;
        }
        .badge {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 700;
        }
        .badge-ok { background: #ecfdf5; color: #065f46; }
        .badge-out { background: #fef2f2; color: #991b1b; }
        .badge-amber { background: #fef3c7; color: #92400e; }
        .field {
            margin-bottom: 9px;
        }
        .field label {
            display: block;
            font-size: 0.78rem;
            font-weight: 600;
            margin-bottom: 4px;
        }
        .field select, .field input[type="text"], .field input[type="number"], .field input[type="file"], .field textarea {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid #B7C7DA;
            border-radius: 8px;
            font-size: 0.84rem;
            font-family: inherit;
            box-sizing: border-box;
            background: #ffffff;
        }
        .btn-add {
            width: 100%;
            background: #5F6B7C;
            color: #ffffff;
            border: none;
            padding: 9px 12px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.85rem;
            cursor: pointer;
        }
        .btn-add:disabled {
            background: #94a3b8;
            cursor: not-allowed;
        }
        .edit-toggle-btn {
            background: none;
            border: 1px solid #cbd5e1;
            color: #334155;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 0.72rem;
            font-weight: 600;
            cursor: pointer;
        }
        .edit-toggle-btn:hover {
            background: #f1f5f9;
        }
        .dish-edit-box {
            display: none;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 10px;
            margin-bottom: 10px;
        }
        .dish-edit-box.open {
            display: block;
        }
        .side-card {
            background: #ffffff;
            border: 1px solid #B7C7DA;
            border-radius: 14px;
            padding: 18px;
            margin-bottom: 20px;
            box-shadow: 0 8px 20px rgba(47, 53, 63, 0.05);
        }
        .bag-row {
            border-bottom: 1px solid #e2e8f0;
            padding: 10px 0;
            display: flex;
            justify-content: space-between;
            gap: 10px;
            align-items: flex-start;
        }
        .btn-amber {
            background: #E3A857;
            color: #1f2937;
            border: none;
            padding: 9px 14px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.84rem;
            cursor: pointer;
        }
        .btn-light {
            background: #f1f5f9;
            color: #334155;
            border: 1px solid #cbd5e1;
            padding: 6px 10px;
            border-radius: 7px;
            font-size: 0.78rem;
            font-weight: 600;
            cursor: pointer;
        }
        .split-result {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 12px;
            margin-top: 12px;
            font-size: 0.84rem;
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
            <a href="menu.php" class="active">Menu</a>
            <a href="tables.php">Tables</a>
            <a href="../logout.php" class="bv-logout-btn">Logout</a>
        </nav>
    </div>
</header>

<div class="page-shell">
    <div class="page-heading">
        <h1 style="margin:0;">Pre-Order &amp; Menu Controls</h1>
        <p style="margin:4px 0 0;color:#5F6B7C;font-size:0.9rem;">
            Create new food items, edit dish prices, ingredients, images, and availability (Available / Sold Out), customize allergy modifiers, and split or cover the full table bill.
        </p>
    </div>

    <?php if ($notice !== ''): ?>
        <div class="alert-ok"><?= htmlspecialchars($notice) ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert-err"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="create-food-card">
        <h2 style="margin:0 0 6px;font-size:1.08rem;">+ Create New Food Item</h2>
        <p style="margin:0 0 12px;font-size:0.8rem;color:#5F6B7C;">
            Add a new dish to the menu. It will appear immediately here and in the customer portal (`menu.php`).
        </p>
        <form method="POST" action="" enctype="multipart/form-data">
            <input type="hidden" name="action" value="create_food_item">
            <div class="create-grid">
                <div class="field">
                    <label for="new_name">Dish Name *</label>
                    <input type="text" id="new_name" name="new_name" placeholder="e.g. Garlic Butter Prawns" required>
                </div>
                <div class="field">
                    <label for="new_category">Category *</label>
                    <select id="new_category" name="new_category" required>
                        <?php foreach ($categoryOptions as $cOpt): ?>
                            <option value="<?= htmlspecialchars($cOpt) ?>"><?= htmlspecialchars($cOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="new_price">Price (&#8369;) *</label>
                    <input type="number" id="new_price" name="new_price" step="0.01" min="0" placeholder="350.00" required>
                </div>
                <div class="field">
                    <label for="new_availability">Availability</label>
                    <select id="new_availability" name="new_availability">
                        <option value="available">Available</option>
                        <option value="sold_out">Sold Out</option>
                    </select>
                </div>
            </div>
            <div class="create-grid">
                <div class="field">
                    <label for="new_ingredients">Ingredients / Description</label>
                    <input type="text" id="new_ingredients" name="new_ingredients" placeholder="e.g. Tiger prawns, garlic, butter, lemon, herbs">
                </div>
                <div class="field">
                    <label for="new_image_file">Upload Image (JPG, PNG, WEBP, max 5MB)</label>
                    <input type="file" id="new_image_file" name="new_image_file" accept=".jpg,.jpeg,.png,.webp,.gif,image/*">
                </div>
                <div class="field">
                    <label for="new_image_path">Or Image Path / URL</label>
                    <input type="text" id="new_image_path" name="new_image_path" placeholder="e.g. assets/images/prawns.jpg">
                </div>
            </div>
            <button type="submit" class="btn-amber">+ Add Food Item</button>
        </form>
    </div>

    <?php if (!empty($ambienceZones)): ?>
        <div class="ambience-strip">
            <?php foreach ($ambienceZones as $z): ?>
                <div class="ambience-card">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
                        <strong style="font-size:0.9rem;"><?= htmlspecialchars((string)$z['zone_name']) ?></strong>
                        <span class="badge badge-amber"><?= number_format((float)$z['temperature_c'], 1) ?> &deg;C</span>
                    </div>
                    <div style="font-size:0.8rem;color:#5F6B7C;">
                        Preset: <strong><?= htmlspecialchars((string)$z['profile_name']) ?></strong>
                    </div>
                    <div style="font-size:0.78rem;color:#475569;margin-top:2px;">
                        <?= htmlspecialchars((string)$z['lighting_mode']) ?> &bull; <?= htmlspecialchars((string)$z['music_playlist']) ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="main-layout">
        <div>
            <h2 style="margin:0 0 14px;font-size:1.15rem;">Dishes, Editable Prices, Images, Availability &amp; Modifiers</h2>
            <div class="menu-grid">
                <?php foreach ($menuItems as $item): ?>
                    <?php
                        $itemId = (int)($item[$idCol] ?? 0);
                        $dishTitle = (string)($item[$nameCol] ?? $item['name'] ?? 'Dish');
                        $categoryLabel = (string)($item['category'] ?? 'Specialties');
                        $basePrice = (float)($item['price'] ?? 0);
                        $descText = (string)($item[$descCol] ?? $item['description'] ?? '');
                        $soldOut = (int)($item['is_sold_out'] ?? 0) === 1;
                        $rawImgPath = (string)($item[$imgCol] ?? $item['image_url'] ?? $item['image'] ?? '');
                        $resolvedImgSrc = bv_resolve_image_src($rawImgPath, $projectRoot);
                    ?>
                    <div class="dish-card <?= $soldOut ? 'sold-out' : '' ?>">
                        <div>
                            <div class="dish-head">
                                <div>
                                    <div style="font-size:0.74rem;color:#5F6B7C;font-weight:600;"><?= htmlspecialchars($categoryLabel) ?></div>
                                    <h3 style="margin:2px 0 4px;font-size:1.02rem;"><?= htmlspecialchars($dishTitle) ?></h3>
                                </div>
                                <span class="badge <?= $soldOut ? 'badge-out' : 'badge-ok' ?>">
                                    <?= $soldOut ? 'Sold Out' : 'Available' ?>
                                </span>
                            </div>

                            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-bottom:8px;">
                                <button type="button" class="edit-toggle-btn" onclick="toggleDishEdit(<?= $itemId ?>)">Edit Dish</button>
                                <form method="POST" action="" style="margin:0;display:inline;">
                                    <input type="hidden" name="action" value="toggle_availability">
                                    <input type="hidden" name="item_id" value="<?= $itemId ?>">
                                    <button type="submit" class="edit-toggle-btn">
                                        <?= $soldOut ? 'Mark Available' : 'Mark Sold Out' ?>
                                    </button>
                                </form>
                            </div>

                            <div style="font-size:0.98rem;font-weight:700;color:#2F353F;margin-bottom:6px;">
                                &#8369;<?= number_format($basePrice, 2) ?>
                            </div>

                            <?php if ($descText !== ''): ?>
                                <p style="margin:0 0 10px;font-size:0.8rem;color:#5F6B7C;line-height:1.4;">
                                    <strong>Ingredients:</strong> <?= htmlspecialchars($descText) ?>
                                </p>
                            <?php endif; ?>

                            <div class="dish-edit-box" id="dishEditBox_<?= $itemId ?>">
                                <form method="POST" action="" enctype="multipart/form-data" style="margin:0;">
                                    <input type="hidden" name="action" value="update_menu_item">
                                    <input type="hidden" name="item_id" value="<?= $itemId ?>">
                                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;" class="field">
                                        <div>
                                            <label>Price (&#8369;)</label>
                                            <input type="number" step="0.01" min="0" name="price" value="<?= htmlspecialchars(number_format($basePrice, 2, '.', '')) ?>" required>
                                        </div>
                                        <div>
                                            <label>Availability</label>
                                            <select name="availability_status">
                                                <option value="available" <?= !$soldOut ? 'selected' : '' ?>>Available</option>
                                                <option value="sold_out" <?= $soldOut ? 'selected' : '' ?>>Sold Out</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="field">
                                        <label>Ingredients / Main Ingredients</label>
                                        <textarea name="ingredients_text" rows="2" placeholder="List ingredients..."><?= htmlspecialchars($descText) ?></textarea>
                                    </div>
                                    <div class="field">
                                        <label>Upload New Food Image (JPG, PNG, WEBP, max 5MB)</label>
                                        <input type="file" name="dish_image_file" accept=".jpg,.jpeg,.png,.webp,.gif,image/*">
                                    </div>
                                    <div class="field">
                                        <label>Or Image Path / URL</label>
                                        <input type="text" name="image_path_input" value="<?= htmlspecialchars($rawImgPath) ?>" placeholder="e.g. assets/images/crispy-pata.jpg">
                                    </div>
                                    <button type="submit" class="btn-amber" style="padding:6px 12px;font-size:0.78rem;">Save Changes</button>
                                </form>
                            </div>

                            <?php if ($resolvedImgSrc !== ''): ?>
                                <img src="<?= htmlspecialchars($resolvedImgSrc) ?>" alt="<?= htmlspecialchars($dishTitle) ?>" style="width:100%;height:125px;object-fit:cover;border-radius:8px;margin-bottom:10px;" onerror="this.style.display='none';">
                            <?php endif; ?>
                        </div>

                        <form method="POST" action="" style="margin:0;">
                            <input type="hidden" name="action" value="add_to_bag">
                            <input type="hidden" name="item_id" value="<?= $itemId ?>">

                            <div class="field">
                                <label>Ingredient / Allergy Modifier</label>
                                <select name="modifier_key" <?= $soldOut ? 'disabled' : '' ?>>
                                    <?php foreach ($modifierOptions as $mKey => $mOpt): ?>
                                        <?php
                                            $delta = (float)$mOpt['price_delta'];
                                            $deltaLabel = $delta > 0 ? ' (+&#8369;' . number_format($delta, 2) . ')' : ' (Included)';
                                        ?>
                                        <option value="<?= htmlspecialchars($mKey) ?>">
                                            <?= htmlspecialchars($mOpt['label']) ?><?= $deltaLabel ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div style="display:grid;grid-template-columns:76px 1fr;gap:8px;" class="field">
                                <div>
                                    <label>Qty</label>
                                    <input type="number" name="qty" min="1" max="20" value="1" <?= $soldOut ? 'disabled' : '' ?>>
                                </div>
                                <div>
                                    <label>Allergy / Remove Ingredient Note</label>
                                    <input type="text" name="custom_note" placeholder="e.g. No peanuts (allergic), no garlic" <?= $soldOut ? 'disabled' : '' ?>>
                                </div>
                            </div>

                            <button type="submit" class="btn-add" <?= $soldOut ? 'disabled' : '' ?>>
                                <?= $soldOut ? 'Currently Sold Out' : '+ Add to Pre-Order Bag' ?>
                            </button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div>
            <div class="side-card">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
                    <h2 style="margin:0;font-size:1.1rem;">Pre-Order Bag (<?= count($bagItems) ?>)</h2>
                    <?php if (!empty($bagItems)): ?>
                        <form method="POST" action="" style="margin:0;">
                            <input type="hidden" name="action" value="clear_bag">
                            <button type="submit" class="btn-light">Clear Bag</button>
                        </form>
                    <?php endif; ?>
                </div>

                <?php if (empty($bagItems)): ?>
                    <p style="color:#5F6B7C;font-size:0.84rem;margin:8px 0;">
                        Your bag is empty. Select a dish and ingredient modifier on the left to start your order.
                    </p>
                <?php else: ?>
                    <?php foreach ($bagItems as $idx => $b): ?>
                        <?php
                            $bQty = (int)($b['qty'] ?? 1);
                            $bName = (string)($b['dish_name'] ?? 'Dish');
                            $bMod = (string)($b['modifier_label'] ?? 'Standard Preparation');
                            $bDelta = (float)($b['modifier_delta'] ?? 0);
                            $bTotal = (float)($b['line_total'] ?? 0);
                        ?>
                        <div class="bag-row">
                            <div>
                                <div><strong><?= $bQty ?>x <?= htmlspecialchars($bName) ?></strong></div>
                                <div style="font-size:0.78rem;color:#5F6B7C;">
                                    Modifier: <?= htmlspecialchars($bMod) ?>
                                    <?php if ($bDelta > 0): ?>
                                        <span style="color:#92400e;font-weight:600;">(+&#8369;<?= number_format($bDelta, 2) ?>/ea)</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-weight:700;">&#8369;<?= number_format($bTotal, 2) ?></div>
                                <form method="POST" action="" style="margin-top:4px;">
                                    <input type="hidden" name="action" value="remove_bag_item">
                                    <input type="hidden" name="index" value="<?= $idx ?>">
                                    <button type="submit" class="btn-light">Remove</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <div style="display:flex;justify-content:space-between;align-items:center;padding-top:12px;font-size:1rem;">
                        <strong>Total Order Bill</strong>
                        <strong style="font-size:1.12rem;">&#8369;<?= number_format($grandSubtotal, 2) ?></strong>
                    </div>
                <?php endif; ?>
            </div>

            <div class="side-card">
                <h2 style="margin:0 0 6px;font-size:1.1rem;">Digital Bill Splitter &amp; Itemizer</h2>
                <p style="margin:0 0 12px;font-size:0.8rem;color:#5F6B7C;">
                    Have one guest cover the full table bill, split evenly, itemize selected dishes, or assign custom amounts per diner.
                </p>

                <form method="POST" action="">
                    <input type="hidden" name="action" value="update_bill_split">

                    <div class="form-grid" style="grid-template-columns:1fr 110px;gap:10px;margin-bottom:10px;">
                        <div class="field" style="margin:0;">
                            <label for="split_mode">Split Mode</label>
                            <select id="split_mode" name="split_mode">
                                <option value="even" <?= $splitMode === 'even' ? 'selected' : '' ?>>Even Split</option>
                                <option value="full_table" <?= $splitMode === 'full_table' ? 'selected' : '' ?>>Full Table (Single Payer)</option>
                                <option value="by_item" <?= $splitMode === 'by_item' ? 'selected' : '' ?>>By Selected Items</option>
                                <option value="custom" <?= $splitMode === 'custom' ? 'selected' : '' ?>>Custom Amount</option>
                            </select>
                        </div>
                        <div class="field" style="margin:0;">
                            <label for="split_guests">Diners</label>
                            <input type="number" id="split_guests" name="guests" min="1" max="20" value="<?= $splitGuests ?>">
                        </div>
                    </div>

                    <?php if ($splitMode === 'full_table'): ?>
                        <div class="field">
                            <label for="payer_diner">Diner Paying Full Table Bill</label>
                            <select id="payer_diner" name="payer_diner">
                                <?php for ($d = 1; $d <= $splitGuests; $d++): ?>
                                    <option value="<?= $d ?>" <?= $payerDiner === $d ? 'selected' : '' ?>>Diner <?= $d ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if ($splitMode === 'by_item' && !empty($bagItems)): ?>
                        <div class="field">
                            <label>Select Items Included in Diner 1's Itemized Share</label>
                            <?php foreach ($bagItems as $idx => $b): ?>
                                <label style="display:flex;align-items:center;gap:6px;font-weight:400;font-size:0.8rem;margin-bottom:4px;">
                                    <input type="checkbox" name="item_indices[]" value="<?= $idx ?>" <?= in_array($idx, $selectedIndices, true) ? 'checked' : '' ?>>
                                    <?= (int)$b['qty'] ?>x <?= htmlspecialchars((string)$b['dish_name']) ?> (&#8369;<?= number_format((float)$b['line_total'], 2) ?>)
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($splitMode === 'custom'): ?>
                        <div class="field">
                            <label>Custom Share per Diner (&#8369;)</label>
                            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(115px,1fr));gap:8px;">
                                <?php for ($g = 0; $g < $splitGuests; $g++): ?>
                                    <div>
                                        <span style="font-size:0.74rem;color:#5F6B7C;">Diner <?= $g + 1 ?></span>
                                        <input type="number" step="0.01" min="0" name="custom_shares[<?= $g ?>]" value="<?= htmlspecialchars((string)$customShares[$g]) ?>">
                                    </div>
                                <?php endfor; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <button type="submit" class="btn-amber">Calculate Split</button>
                </form>

                <div class="split-result">
                    <div><strong>Total Bill:</strong> &#8369;<?= number_format($grandSubtotal, 2) ?></div>
                    <?php if ($splitMode === 'full_table'): ?>
                        <div style="margin-top:4px;">
                            <strong>Full Table Bill (Diner <?= $payerDiner ?> pays all):</strong>
                            &#8369;<?= number_format($grandSubtotal, 2) ?>
                        </div>
                        <div style="font-size:0.78rem;color:#5F6B7C;margin-top:2px;">
                            Other diners (<?= max(0, $splitGuests - 1) ?>): &#8369;0.00 each
                        </div>
                    <?php elseif ($splitMode === 'even'): ?>
                        <div style="margin-top:4px;">
                            <strong>Even Split (<?= $splitGuests ?> diners):</strong>
                            &#8369;<?= number_format($evenSharePerGuest, 2) ?> each
                        </div>
                    <?php elseif ($splitMode === 'by_item'): ?>
                        <?php $remainingAfterSelected = max(0.0, round($grandSubtotal - $selectedItemsTotal, 2)); ?>
                        <div style="margin-top:4px;"><strong>Selected Items Total:</strong> &#8369;<?= number_format($selectedItemsTotal, 2) ?></div>
                        <div><strong>Remaining Bill for Others:</strong> &#8369;<?= number_format($remainingAfterSelected, 2) ?></div>
                    <?php else: ?>
                        <div style="margin-top:4px;"><strong>Assigned Custom Total:</strong> &#8369;<?= number_format($customAssignedTotal, 2) ?></div>
                        <div>
                            <strong>Difference vs. Total Bill:</strong>
                            &#8369;<?= number_format($customRemainingDiff, 2) ?>
                            <?php if (abs($customRemainingDiff) < 0.01): ?>
                                <span class="badge badge-ok">Balanced</span>
                            <?php else: ?>
                                <span class="badge badge-amber">Unbalanced</span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
function toggleDishEdit(itemId) {
    const box = document.getElementById('dishEditBox_' + itemId);
    if (!box) return;
    box.classList.toggle('open');
}
</script>
</body>
</html>
