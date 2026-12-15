<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
$requestedPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
if (basename($requestedPath) === 'admin.php') {
    $queryString = (string) ($_SERVER['QUERY_STRING'] ?? '');
    redirect('manage' . ($queryString !== '' ? '?' . $queryString : ''));
}
$staff = require_staff();
ensure_user_activity_tracking();
ensure_school_year_tracking();
ensure_admin_reservation_reads();
ensure_student_order_notifications();
$schoolYearDisplay = static fn (string $label): string => 'School Year ' . str_replace('-', "\u{2013}", $label);
$view = (string) ($_GET['view'] ?? 'dashboard');
$view = in_array($view, ['dashboard','reservations','inventory','products','users','reports'], true) ? $view : 'dashboard';
$selectedOrderId = max(0, (int) ($_GET['order'] ?? 0));
$requestedOrderCode = trim((string) ($_GET['code'] ?? ''));
if ($view === 'reservations' && $selectedOrderId < 1 && $requestedOrderCode !== '') {
    $orderIdQuery = db()->prepare('SELECT id FROM reservations WHERE reservation_code = :code LIMIT 1');
    $orderIdQuery->execute(['code' => $requestedOrderCode]);
    $selectedOrderId = (int) $orderIdQuery->fetchColumn();
}
if (in_array($view, ['products', 'reservations'], true)) ensure_product_media_table();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) { set_flash('error', 'Form session expired.'); redirect('manage?view=' . urlencode($view)); }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'logout') { logout_user(); redirect('staff-login'); }
    try {
        if (!in_array($action, ['user_status','stock','reservation_status','category','product'], true)) {
            throw new RuntimeException('The requested action is not supported.');
        }
        if (in_array($action, ['user_status','category','product'], true) && !is_admin()) {
            throw new RuntimeException('Only an administrator can make this change.');
        }
        if ($action === 'user_status' && is_admin()) {
            $requestedStatus = (string) ($_POST['status'] ?? '');
            if (!in_array($requestedStatus, ['active','suspended'], true)) {
                throw new RuntimeException('Select a valid account status.');
            }
            $update = db()->prepare("UPDATE users SET status = :status WHERE id = :id AND role = 'student'");
            $update->execute(['status' => $requestedStatus, 'id' => (int) $_POST['id']]);
            if ($update->rowCount() < 1) throw new RuntimeException('Student account not found or already unchanged.');
        } elseif ($action === 'stock') {
            $requestedStock = filter_var($_POST['stock'] ?? null, FILTER_VALIDATE_INT);
            if ($requestedStock === false || $requestedStock < 0 || $requestedStock > 200) {
                throw new RuntimeException('Stock quantity must be between 0 and 200 per size.');
            }
            $reservedQuery = db()->prepare('SELECT reserved_quantity FROM inventory WHERE variant_id = :id');
            $reservedQuery->execute(['id' => (int) ($_POST['id'] ?? 0)]);
            $reservedQuantity = $reservedQuery->fetchColumn();
            if ($reservedQuantity === false) throw new RuntimeException('Inventory item not found.');
            if ((int) $reservedQuantity > 200) {
                throw new RuntimeException('This item has more than 200 units reserved, so its stock cannot be reduced to the 200-unit limit yet.');
            }
            $update = db()->prepare('UPDATE inventory SET stock_quantity = GREATEST(reserved_quantity, :stock) WHERE variant_id = :id');
            $update->execute(['stock' => $requestedStock, 'id' => (int) $_POST['id']]);
            if ($update->rowCount() < 1) {
                $exists = db()->prepare('SELECT 1 FROM inventory WHERE variant_id = :id');
                $exists->execute(['id' => (int) $_POST['id']]);
                if (!$exists->fetchColumn()) throw new RuntimeException('Inventory item not found.');
            }
        } elseif ($action === 'reservation_status') {
            $status = (string) ($_POST['status'] ?? 'pending');
            if (!in_array($status, ['pending','processing','ready','claimed','cancelled'], true)) {
                throw new RuntimeException('Select a valid reservation status.');
            }
            $cancellationReason = '';
            $pdo = db();
                $pdo->beginTransaction();
                $reservationId = (int) ($_POST['id'] ?? 0);
                $reservationQuery = $pdo->prepare('SELECT id, user_id, reservation_code, status FROM reservations WHERE id = :id FOR UPDATE');
                $reservationQuery->execute(['id' => $reservationId]);
                $reservation = $reservationQuery->fetch();
                if (!$reservation) {
                    throw new RuntimeException('Reservation not found.');
                }

                $currentStatus = (string) $reservation['status'];
                if ($status === 'claimed' && !hash_equals(strtoupper((string) $reservation['reservation_code']), strtoupper(trim((string) ($_POST['claim_confirmation_code'] ?? ''))))) {
                    throw new RuntimeException('Search the complete voucher code and confirm the merchandise before marking this order claimed.');
                }
                $allowedTransitions = [
                    'pending' => ['pending', 'processing', 'ready', 'claimed', 'cancelled'],
                    'processing' => ['processing', 'ready', 'claimed', 'cancelled'],
                    'ready' => ['ready', 'claimed'],
                    'claimed' => ['claimed'],
                    'cancelled' => ['cancelled'],
                ];
                if (!in_array($status, $allowedTransitions[$currentStatus] ?? [], true)) {
                    throw new RuntimeException('That reservation status change is not allowed. Ready orders cannot be cancelled or moved back to an earlier status.');
                }
                if ($currentStatus !== $status) {
                    $reservedStatuses = ['pending', 'processing', 'ready'];
                    $wasReserved = in_array($currentStatus, $reservedStatuses, true);
                    $willBeReserved = in_array($status, $reservedStatuses, true);

                    if ($wasReserved !== $willBeReserved || $currentStatus === 'claimed' || $status === 'claimed') {
                        $itemQuery = $pdo->prepare(
                            'SELECT ri.variant_id, ri.quantity, i.stock_quantity, i.reserved_quantity
                             FROM reservation_items ri
                             JOIN inventory i ON i.variant_id = ri.variant_id
                             WHERE ri.reservation_id = :reservation_id AND ri.variant_id IS NOT NULL
                             FOR UPDATE'
                        );
                        $itemQuery->execute(['reservation_id' => $reservationId]);
                        $inventoryUpdate = $pdo->prepare(
                            'UPDATE inventory
                             SET stock_quantity = :stock, reserved_quantity = :reserved
                             WHERE variant_id = :variant_id'
                        );
                        $movementInsert = $pdo->prepare(
                            'INSERT INTO inventory_movements
                                (variant_id, reservation_id, performed_by, movement_type, quantity_change, quantity_after, notes)
                             VALUES
                                (:variant_id, :reservation_id, :performed_by, :movement_type, :quantity_change, :quantity_after, :notes)'
                        );

                        foreach ($itemQuery->fetchAll() as $item) {
                            $quantity = (int) $item['quantity'];
                            $stock = (int) $item['stock_quantity'];
                            $reserved = (int) $item['reserved_quantity'];
                            $newStock = $stock;
                            $newReserved = $reserved;

                            // Return the order to an unreserved, unclaimed baseline first.
                            if ($wasReserved) {
                                if ($newReserved < $quantity) {
                                    throw new RuntimeException('Reserved inventory is out of sync for this order.');
                                }
                                $newReserved -= $quantity;
                            } elseif ($currentStatus === 'claimed') {
                                $newStock += $quantity;
                            }

                            // Apply the inventory effect of the new status.
                            if ($willBeReserved) {
                                if (($newStock - $newReserved) < $quantity) {
                                    throw new RuntimeException('There is not enough available stock to reopen this reservation.');
                                }
                                $newReserved += $quantity;
                            } elseif ($status === 'claimed') {
                                if ($newStock < $quantity) {
                                    throw new RuntimeException('There is not enough stock to claim this reservation.');
                                }
                                $newStock -= $quantity;
                            }

                            $inventoryUpdate->execute([
                                'stock' => $newStock,
                                'reserved' => $newReserved,
                                'variant_id' => (int) $item['variant_id'],
                            ]);

                            $movementType = $status === 'claimed'
                                ? 'claim'
                                : ($willBeReserved ? 'reserve' : ($currentStatus === 'claimed' ? 'adjustment' : 'release'));
                            $movementInsert->execute([
                                'variant_id' => (int) $item['variant_id'],
                                'reservation_id' => $reservationId,
                                'performed_by' => (int) $staff['id'],
                                'movement_type' => $movementType,
                                'quantity_change' => $newStock - $stock,
                                'quantity_after' => $newStock,
                                'notes' => "Reservation status changed from {$currentStatus} to {$status}",
                            ]);
                        }
                    }

                    $update = $pdo->prepare(
                        "UPDATE reservations
                         SET status = :status,
                             claimed_at = CASE WHEN :claimed_status = 'claimed' THEN COALESCE(claimed_at, NOW()) ELSE NULL END,
                             cancellation_reason = CASE WHEN :cancel_status = 'cancelled' THEN :reason ELSE cancellation_reason END,
                             cancelled_by = CASE WHEN :cancel_status_by = 'cancelled' THEN :staff_id ELSE cancelled_by END,
                             cancelled_at = CASE WHEN :cancel_status_at = 'cancelled' THEN COALESCE(cancelled_at, NOW()) ELSE cancelled_at END
                         WHERE id = :id"
                    );
                    $update->execute([
                        'status' => $status,
                        'claimed_status' => $status,
                        'cancel_status' => $status,
                        'reason' => $status === 'cancelled' ? $cancellationReason : null,
                        'cancel_status_by' => $status,
                        'staff_id' => (int) $staff['id'],
                        'cancel_status_at' => $status,
                        'id' => $reservationId,
                    ]);
                    if (in_array($status, ['processing', 'ready', 'claimed'], true)) {
                        $notificationInsert = $pdo->prepare('INSERT INTO student_order_notifications (student_id, reservation_id, status) VALUES (:student_id, :reservation_id, :status)');
                        $notificationInsert->execute([
                            'student_id' => (int) $reservation['user_id'],
                            'reservation_id' => $reservationId,
                            'status' => $status,
                        ]);
                    }
                }
                $pdo->commit();
        } elseif ($action === 'category' && is_admin()) {
            $name = trim((string) $_POST['name']); $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
            if ($name === '' || trim($slug, '-') === '') throw new RuntimeException('Enter a valid category name.');
            $insert = db()->prepare('INSERT INTO categories (name,slug) VALUES (:name,:slug) ON DUPLICATE KEY UPDATE name=VALUES(name), is_active=1');
            $insert->execute(['name' => $name, 'slug' => trim($slug, '-')]);
        } elseif ($action === 'product' && is_admin()) {
            $pdo = db(); $pdo->beginTransaction();
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            $categoryQuery = $pdo->prepare('SELECT name FROM categories WHERE id = :id AND is_active = 1');
            $categoryQuery->execute(['id' => $categoryId]);
            $categoryName = (string) ($categoryQuery->fetchColumn() ?: '');
            if ($categoryName === '') throw new RuntimeException('Select a valid product category.');
            $level = in_array($_POST['academic_level'] ?? '', ['all','elementary','jhs','shs','college'], true) ? (string) $_POST['academic_level'] : 'all';
            $gender = in_array($_POST['gender'] ?? '', ['all','girls','boys'], true) ? (string) $_POST['gender'] : 'all';
            $levelNames = ['all'=>'','elementary'=>'Elementary','jhs'=>'JHS','shs'=>'SHS','college'=>'College'];
            $productName = trim($levelNames[$level].' '.rtrim($categoryName, 's').($gender !== 'all' ? ' - '.ucfirst($gender) : ''));
            $skuBase = strtoupper(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $productName), '-'));
            $skuBase = $skuBase !== '' ? substr($skuBase, 0, 30) : 'PRODUCT';
            $sku = $skuBase . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
            $price = filter_var($_POST['price'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($price === false || $price < 0) throw new RuntimeException('Enter a valid product price.');
            $insert = $pdo->prepare('INSERT INTO products (category_id,sku,name,description,academic_level,base_price) VALUES (:category,:sku,:name,:description,:level,:price)');
            $insert->execute(['category'=>$categoryId,'sku'=>$sku,'name'=>$productName,'description'=>trim((string)$_POST['description']),'level'=>$level,'price'=>$price]);
            $productId=(int)$pdo->lastInsertId();
            $uploadedImage = $_FILES['product_image'] ?? null;
            if (is_array($uploadedImage) && (int) ($uploadedImage['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ((int) $uploadedImage['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $uploadedImage['tmp_name'])) {
                    throw new RuntimeException('The product picture could not be uploaded.');
                }
                if ((int) $uploadedImage['size'] > 5 * 1024 * 1024) {
                    throw new RuntimeException('The product picture must be 5 MB or smaller.');
                }
                $imageType = (new finfo(FILEINFO_MIME_TYPE))->file((string) $uploadedImage['tmp_name']);
                if (!in_array($imageType, ['image/jpeg','image/png','image/webp'], true)) {
                    throw new RuntimeException('Use a JPG, PNG, or WebP product picture.');
                }
                $imageData = file_get_contents((string) $uploadedImage['tmp_name']);
                if ($imageData === false) throw new RuntimeException('The product picture could not be read.');
                $mediaInsert = $pdo->prepare('INSERT INTO product_media (product_id,mime_type,image_data) VALUES (:product,:mime,:data) ON DUPLICATE KEY UPDATE mime_type=VALUES(mime_type),image_data=VALUES(image_data)');
                $mediaInsert->bindValue(':product', $productId, PDO::PARAM_INT);
                $mediaInsert->bindValue(':mime', $imageType);
                $mediaInsert->bindValue(':data', $imageData, PDO::PARAM_LOB);
                $mediaInsert->execute();
            }
            $variant=$pdo->prepare('INSERT INTO product_variants (product_id,variant_sku,size) VALUES (:product,:sku,:size)');
            $variantSize = trim((string) ($_POST['size'] ?? ''));
            $variantCode = strtoupper(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $variantSize !== '' ? $variantSize : 'STD'), '-'));
            $variant->execute(['product'=>$productId,'sku'=>substr($sku.'-'.$variantCode,0,60),'size'=>$variantSize !== '' ? $variantSize : null]);
            $inventory=$pdo->prepare('INSERT INTO inventory (variant_id,stock_quantity,reorder_level) VALUES (:variant,:stock,5)');
            $inventory->execute(['variant'=>(int)$pdo->lastInsertId(),'stock'=>max(0,(int)$_POST['stock'])]); $pdo->commit();
        }
        set_flash('success', 'Changes saved successfully.');
    } catch (Throwable $exception) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        set_flash('error', $exception instanceof RuntimeException ? $exception->getMessage() : 'The change could not be saved. Check the submitted values.');
    }
    redirect('manage?view=' . urlencode($view));
}
$flash=get_flash();
$metrics = ['pending' => 0, 'low' => 0, 'students' => 0, 'products' => 0];
$reservations = $reservationItemsById = $inventory = $inventoryGroups = $users = $categories = $products = [];
$dailyRevenue = $claimedReservations = $dashboardRecent = $dashboardLowStock = $monthlyRevenue = [];
$report = ['total_reservations' => 0, 'claimed_count' => 0, 'open_count' => 0, 'claimed_revenue' => 0, 'open_value' => 0];
$todayReservations = $readyReservations = 0;
$monthlyMaximum = 1.0;
if ($view === 'dashboard') {
$metrics=[
 'pending'=>(int)db()->query("SELECT COUNT(*) FROM reservations WHERE status IN ('pending','processing')")->fetchColumn(),
 'low'=>(int)db()->query("SELECT COUNT(*) FROM inventory i
                         JOIN product_variants pv ON pv.id=i.variant_id
                         JOIN products p ON p.id=pv.product_id
                         WHERE p.is_active=1 AND pv.is_active=1
                           AND p.sku <> 'PE-ELEM-SET'
                           AND i.stock_quantity-i.reserved_quantity <= i.reorder_level")->fetchColumn(),
 'students'=>(int)db()->query("SELECT COUNT(*) FROM users WHERE role='student'")->fetchColumn(),
 'products'=>(int)db()->query('SELECT COUNT(*) FROM products WHERE is_active=1')->fetchColumn(),
];
}
if (in_array($view, ['dashboard', 'reservations'], true)) {
$reservations=db()->query("SELECT r.*, sy.label school_year, CONCAT(u.first_name,' ',u.last_name) student_name,u.student_id FROM reservations r JOIN users u ON u.id=r.user_id LEFT JOIN school_years sy ON sy.id=r.school_year_id ORDER BY r.created_at DESC" . ($view === 'dashboard' ? ' LIMIT 100' : ''))->fetchAll();
foreach ($reservations as &$reservationLabelRow) {
    if (!empty($reservationLabelRow['school_year'])) $reservationLabelRow['school_year'] = $schoolYearDisplay((string) $reservationLabelRow['school_year']);
}
unset($reservationLabelRow);
if ($view === 'reservations' && $reservations) {
    $reservationIds = array_map(static fn(array $row): int => (int) $row['id'], $reservations);
    $idSlots = implode(',', array_fill(0, count($reservationIds), '?'));
    $itemQuery = db()->prepare("SELECT ri.reservation_id,ri.product_name,ri.variant_name,ri.quantity,ri.unit_price,ri.subtotal,
            COALESCE(CASE WHEN pm.product_id IS NOT NULL THEN CONCAT('product-image.php?id=',p.id) END,
                (SELECT pi.image_path FROM product_images pi WHERE pi.product_id=p.id AND pi.is_active=1 ORDER BY pi.sort_order,pi.id LIMIT 1),
                p.image_path) AS image_path
        FROM reservation_items ri
        LEFT JOIN product_variants pv ON pv.id=ri.variant_id
        LEFT JOIN products p ON p.id=pv.product_id
        LEFT JOIN product_media pm ON pm.product_id=p.id
        WHERE ri.reservation_id IN ({$idSlots}) ORDER BY ri.reservation_id,ri.id");
    $itemQuery->execute($reservationIds);
    foreach ($itemQuery->fetchAll() as $item) $reservationItemsById[(int)$item['reservation_id']][] = $item;
}
}
$selectedOrder = null;
if ($view === 'reservations' && $selectedOrderId > 0) {
    foreach ($reservations as $reservationRow) {
        if ((int) $reservationRow['id'] === $selectedOrderId) { $selectedOrder = $reservationRow; break; }
    }
    if ($selectedOrder) {
        $markOrderRead = db()->prepare('INSERT IGNORE INTO admin_reservation_reads (admin_user_id, reservation_id) VALUES (:admin_id, :reservation_id)');
        $markOrderRead->execute(['admin_id' => (int) $staff['id'], 'reservation_id' => $selectedOrderId]);
    }
}
$unreadOrderQuery = db()->prepare(
    'SELECT COUNT(*) FROM reservations r
     WHERE NOT EXISTS (SELECT 1 FROM admin_reservation_reads ar WHERE ar.admin_user_id = :admin_id AND ar.reservation_id = r.id)'
);
$unreadOrderQuery->execute(['admin_id' => (int) $staff['id']]);
$unreadOrderCount = (int) $unreadOrderQuery->fetchColumn();
if (in_array($view, ['dashboard', 'inventory'], true)) {
$inventory=db()->query("SELECT pv.id variant_id,p.name,p.sku,pv.size,p.base_price,i.stock_quantity,i.reserved_quantity,i.reorder_level,c.name category
                        FROM inventory i
                        JOIN product_variants pv ON pv.id=i.variant_id
                        JOIN products p ON p.id=pv.product_id
                        JOIN categories c ON c.id=p.category_id
                        WHERE p.is_active=1 AND pv.is_active=1
                          AND p.sku <> 'PE-ELEM-SET'
                        ORDER BY p.name,pv.size")->fetchAll();
$inventoryGroups = [];
foreach ($inventory as $inventoryRow) {
    $groupKey = (string) $inventoryRow['sku'];
    if (!isset($inventoryGroups[$groupKey])) {
        $inventoryGroups[$groupKey] = [
            'name' => $inventoryRow['name'],
            'sku' => $inventoryRow['sku'],
            'category' => $inventoryRow['category'],
            'reserved' => 0,
            'available' => 0,
            'stock' => 0,
            'variants' => [],
        ];
    }
    $inventoryGroups[$groupKey]['reserved'] += (int) $inventoryRow['reserved_quantity'];
    $inventoryGroups[$groupKey]['stock'] += (int) $inventoryRow['stock_quantity'];
    $inventoryGroups[$groupKey]['available'] += max(0, (int) $inventoryRow['stock_quantity'] - (int) $inventoryRow['reserved_quantity']);
    $inventoryGroups[$groupKey]['variants'][] = $inventoryRow;
}
}
if (is_admin()) {
    db()->exec("DELETE u FROM users u
                LEFT JOIN reservations r ON r.user_id = u.id
                WHERE u.role = 'student'
                  AND COALESCE(u.last_login_at, u.created_at) < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 6 MONTH)
                  AND r.id IS NULL");
}
if ($view === 'users') {
    $users=db()->query("SELECT u.*,(SELECT COUNT(*) FROM reservations r WHERE r.user_id=u.id) orders FROM users u WHERE u.role='student' ORDER BY u.created_at DESC")->fetchAll();
}
if ($view === 'products') {
    db()->exec("INSERT INTO categories (name,slug,description,is_active)
                VALUES ('P.E. Uniforms','pe-uniforms','Official physical education uniforms',1)
                ON DUPLICATE KEY UPDATE name=VALUES(name),description=VALUES(description),is_active=1");
}
if ($view === 'products') {
    $categories=db()->query('SELECT * FROM categories WHERE is_active=1 ORDER BY name')->fetchAll();
    $products=db()->query('SELECT p.id,p.category_id,p.sku,p.name,p.academic_level,p.base_price,p.created_at,p.is_active,c.name category FROM products p JOIN categories c ON c.id=p.category_id ORDER BY c.name,p.created_at DESC,p.name')->fetchAll();
}
$activeSchoolYear = $view === 'dashboard' || $view === 'reservations'
    ? $schoolYearDisplay((string) (db()->query('SELECT label FROM school_years WHERE is_active=1 ORDER BY start_date DESC LIMIT 1')->fetchColumn() ?: 'Not set'))
    : 'School Year not set';
$reportFrom = (string) ($_GET['from'] ?? date('Y-m-01'));
$reportTo = (string) ($_GET['to'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $reportFrom) || !strtotime($reportFrom)) $reportFrom = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $reportTo) || !strtotime($reportTo)) $reportTo = date('Y-m-d');
if ($reportFrom > $reportTo) [$reportFrom, $reportTo] = [$reportTo, $reportFrom];
if (in_array($view, ['dashboard', 'reports'], true)) {
$reportQuery = db()->prepare(
    "SELECT COUNT(*) total_reservations,
            COALESCE(SUM(status = 'claimed'), 0) claimed_count,
            COALESCE(SUM(status IN ('pending','processing','ready')), 0) open_count,
            COALESCE(SUM(CASE WHEN status = 'claimed' THEN total_amount ELSE 0 END), 0) claimed_revenue,
            COALESCE(SUM(CASE WHEN status IN ('pending','processing','ready') THEN total_amount ELSE 0 END), 0) open_value
     FROM reservations WHERE DATE(COALESCE(claimed_at, created_at)) BETWEEN :date_from AND :date_to"
);
$reportQuery->execute(['date_from' => $reportFrom, 'date_to' => $reportTo]);
$report = $reportQuery->fetch();
}
if ($view === 'reports') {
$dailyQuery = db()->prepare(
    "SELECT DATE(COALESCE(claimed_at, created_at)) report_date, COUNT(*) claimed_orders, SUM(total_amount) revenue
     FROM reservations WHERE status = 'claimed' AND DATE(COALESCE(claimed_at, created_at)) BETWEEN :date_from AND :date_to
     GROUP BY DATE(COALESCE(claimed_at, created_at)) ORDER BY report_date DESC"
);
$dailyQuery->execute(['date_from' => $reportFrom, 'date_to' => $reportTo]);
$dailyRevenue = $dailyQuery->fetchAll();
$claimedQuery = db()->prepare(
    "SELECT r.reservation_code, r.total_amount, COALESCE(r.claimed_at, r.created_at) claimed_date,
            CONCAT(u.first_name, ' ', u.last_name) student_name
     FROM reservations r JOIN users u ON u.id = r.user_id
     WHERE r.status = 'claimed' AND DATE(COALESCE(r.claimed_at, r.created_at)) BETWEEN :date_from AND :date_to
     ORDER BY claimed_date DESC LIMIT 20"
);
$claimedQuery->execute(['date_from' => $reportFrom, 'date_to' => $reportTo]);
$claimedReservations = $claimedQuery->fetchAll();
}
if ($view === 'dashboard') {
$todayReservations = (int) db()->query("SELECT COUNT(*) FROM reservations WHERE DATE(created_at) = CURDATE()")->fetchColumn();
$readyReservations = (int) db()->query("SELECT COUNT(*) FROM reservations WHERE status = 'ready'")->fetchColumn();
$dashboardRecent = array_slice($reservations, 0, 6);
$dashboardLowStock = array_values(array_filter($inventory, static function (array $item): bool {
    return ((int) $item['stock_quantity'] - (int) $item['reserved_quantity']) <= (int) $item['reorder_level'];
}));
$dashboardLowStock = array_slice($dashboardLowStock, 0, 5);
$monthlyQuery = db()->query(
    "SELECT DATE_FORMAT(COALESCE(claimed_at, created_at), '%Y-%m') month_key, SUM(total_amount) revenue
     FROM reservations WHERE status = 'claimed' AND COALESCE(claimed_at, created_at) >= DATE_SUB(CURDATE(), INTERVAL 5 MONTH)
     GROUP BY DATE_FORMAT(COALESCE(claimed_at, created_at), '%Y-%m')"
);
$monthlyMap = [];
foreach ($monthlyQuery->fetchAll() as $monthRow) $monthlyMap[$monthRow['month_key']] = (float) $monthRow['revenue'];
$monthlyRevenue = [];
$monthStart = new DateTimeImmutable('first day of this month');
for ($offset = 5; $offset >= 0; $offset--) {
    $month = $monthStart->modify("-{$offset} months");
    $monthlyRevenue[] = ['label' => $month->format('M'), 'amount' => $monthlyMap[$month->format('Y-m')] ?? 0.0];
}
$monthlyMaximum = max(1.0, ...array_column($monthlyRevenue, 'amount'));
}
$viewDescriptions = [
    'dashboard' => 'A clear overview of today\'s store activity.',
    'reservations' => 'Review, prepare, and complete student orders.',
    'inventory' => 'Monitor reserved items and update available stock.',
    'products' => 'Manage the catalog, pricing, and product categories.',
    'users' => 'Review student accounts and control store access.',
    'reports' => 'Track claimed orders and store revenue.',
];
$viewTitle = $view === 'reservations' ? 'Products' : ucwords(str_replace('_', ' ', $view));
$staffInitials = strtoupper(substr((string) $staff['first_name'], 0, 1) . substr((string) $staff['last_name'], 0, 1));
$productDirectoryHtml = '';
$unreadOrderBadgeHtml = $unreadOrderCount > 0
    ? '<span class="admin-unread-badge" aria-label="' . $unreadOrderCount . ' unread orders">' . $unreadOrderCount . '</span>'
    : '';
if ($view === 'products') {
    ob_start();
    ?>
    <section class="admin-panel product-directory"><div class="data-view-heading"><div><span class="eyebrow">CATALOG DIRECTORY</span><h2>Products by category</h2><p>Product creation dates help you track when merchandise was added.</p></div><span class="data-count"><?=count($products)?> products</span></div><nav class="product-category-tabs" data-product-category-tabs aria-label="Filter products by category"><button type="button" class="active" data-product-category="all">All products</button><?php foreach($categories as $cat):?><button type="button" data-product-category="<?= (int)$cat['id'] ?>"><?=h($cat['name'])?></button><?php endforeach;?></nav><div class="table-wrap"><table class="admin-data-table product-directory-table"><thead><tr><th>Product</th><th>Category</th><th>School level</th><th>Price</th><th>Created</th><th>Status</th></tr></thead><tbody><?php foreach($products as $product):?><tr data-admin-product-row data-product-category="<?= (int)$product['category_id'] ?>"><td data-label="Product"><strong><?=h($product['name'])?></strong><small><?=h($product['sku'])?></small></td><td data-label="Category"><?=h($product['category'])?></td><td data-label="School level"><?=h(ucwords((string)$product['academic_level']))?></td><td data-label="Price">&#8369;<?=number_format((float)$product['base_price'],2)?></td><td data-label="Created"><time class="product-created-date" datetime="<?=h(date(DATE_ATOM,strtotime($product['created_at'])))?>"><?=h(date('M d, Y g:i A',strtotime($product['created_at'])))?></time></td><td data-label="Status"><span class="badge <?=$product['is_active']?'active':'suspended'?>"><?=$product['is_active']?'Active':'Inactive'?></span></td></tr><?php endforeach;?></tbody></table></div></section>
    <?php
    $productDirectoryHtml = (string) ob_get_clean();
}
$cleanAdminLinks = static function (string $html) use ($view, $productDirectoryHtml, $unreadOrderBadgeHtml): string {
    $html = str_replace(['href="admin.php', 'href="index.php"'], ['href="manage', 'href="./"'], $html);
    $html = str_replace('<b>Reservations</b>', '<b>Orders</b>' . $unreadOrderBadgeHtml, $html);
    $html = str_replace('<strong>Reservations</strong>', '<strong>Orders</strong>' . $unreadOrderBadgeHtml, $html);
    if ($view === 'products') $html = str_replace('<footer class="admin-footer">', $productDirectoryHtml . '<footer class="admin-footer">', $html);
    return $html;
};
ob_start($cleanAdminLinks);
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#064c39"><title><?= h($viewTitle) ?> | CSCQC E-Store</title><link rel="icon" type="image/png" href="assets/images/cscqc-estore-logo.png"><link rel="apple-touch-icon" href="assets/images/cscqc-estore-logo.png"><link rel="stylesheet" href="assets/admin.css?v=<?= (int) filemtime(__DIR__ . '/assets/admin.css') ?>"></head><body data-protected-page><button class="admin-menu" data-menu aria-label="Open admin navigation"><i class="bx bx-menu"></i></button><div class="admin-shell"><aside class="admin-sidebar" data-sidebar><a class="admin-brand" href="index.php" aria-label="Return to the CSCQC E-Store homepage"><span class="admin-mark"><img class="site-logo" src="assets/images/cscqc-estore-logo.png" alt=""></span><span>CSCQC ADMIN<small>E-STORE MANAGEMENT</small></span></a><nav class="admin-nav" aria-label="Administration"><a class="<?= $view === 'dashboard' ? 'active' : '' ?>" href="admin.php"><span><i class="bx bx-home-alt"></i></span><b>Dashboard</b></a><a class="<?= $view === 'reservations' ? 'active' : '' ?>" href="admin.php?view=reservations"><span><i class="bx bx-receipt"></i></span><b>Reservations</b></a><a class="<?= $view === 'inventory' ? 'active' : '' ?>" href="admin.php?view=inventory"><span><i class="bx bx-package"></i></span><b>Inventory</b></a><a class="<?= $view === 'products' ? 'active' : '' ?>" href="admin.php?view=products"><span><i class="bx bx-store-alt"></i></span><b>Products &amp; Categories</b></a><a class="<?= $view === 'users' ? 'active' : '' ?>" href="admin.php?view=users"><span><i class="bx bx-user"></i></span><b>User Management</b></a><a class="<?= $view === 'reports' ? 'active' : '' ?>" href="admin.php?view=reports"><span><i class="bx bx-line-chart"></i></span><b>Reports</b></a></nav><div class="admin-sidebar-note"><i class="bx bx-shield-quarter"></i><span><strong>Secure portal</strong><small>Authorized staff access</small></span></div></aside><main class="admin-main"><header class="admin-topbar"><div class="admin-page-title"><span class="admin-mobile-kicker">CSCQC E-STORE</span><h1><?= h($viewTitle) ?></h1><p><?= h($viewDescriptions[$view] ?? 'Manage the CSCQC E-Store.') ?></p></div><div class="admin-account-actions"><div class="admin-identity"><span><?= h($staffInitials) ?></span><div><strong><?= h($staff['first_name'].' '.$staff['last_name']) ?></strong><small>Store administrator</small></div></div><form method="post" class="admin-topbar-logout" data-admin-logout-form><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit"><i class="bx bx-log-out"></i><span>Log out</span></button></form></div></header><?php if($flash):?><div class="admin-alert <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif;?><div class="admin-logout-modal" data-admin-logout-modal role="dialog" aria-modal="true" aria-labelledby="adminLogoutTitle" hidden><section class="admin-logout-card"><span class="admin-logout-icon"><i class="bx bx-log-out"></i></span><h2 id="adminLogoutTitle">Log out of the admin portal?</h2><p>You will need to enter your staff email and password to access management again.</p><div class="admin-logout-actions"><button type="button" class="admin-stay-button" data-admin-logout-cancel>Stay logged in</button><button type="button" class="admin-confirm-logout" data-admin-logout-confirm><i class="bx bx-log-out"></i> Log out</button></div></section></div>
<?php if($view==='dashboard'):?>
<section class="dashboard-welcome"><div><span class="system-pill"><i class="bx bx-check-circle"></i> System operational</span><h2>Good day, <?=h($staff['first_name'])?>.</h2><p>Here is the latest activity across the CSCQC E-Store for <?=h(date('l, F j, Y'))?>.</p></div><div class="dashboard-welcome-actions"><a class="welcome-secondary" href="admin.php?view=reports"><i class="bx bx-line-chart"></i> View reports</a><a class="welcome-primary" href="admin.php?view=reservations"><i class="bx bx-receipt"></i> Process reservations</a></div></section>
<section class="dashboard-metrics"><article class="dashboard-metric revenue"><div class="dashboard-metric-top"><span><i class="bx bx-wallet"></i></span><small>Revenue this month</small></div><strong>&#8369;<?=number_format((float)$report['claimed_revenue'],2)?></strong><p>From claimed reservations</p></article><article class="dashboard-metric"><div class="dashboard-metric-top"><span><i class="bx bx-time-five"></i></span><small>Open reservations</small></div><strong><?=(int)$report['open_count']?></strong><p><?=$todayReservations?> received today</p></article><article class="dashboard-metric"><div class="dashboard-metric-top"><span><i class="bx bx-package"></i></span><small>Ready to claim</small></div><strong><?=$readyReservations?></strong><p>Awaiting student pickup</p></article><article class="dashboard-metric alert"><div class="dashboard-metric-top"><span><i class="bx bx-error-circle"></i></span><small>Low stock variants</small></div><strong><?=$metrics['low']?></strong><p>Require inventory attention</p></article></section>
<section class="dashboard-quick"><a href="admin.php?view=reservations"><span><i class="bx bx-receipt"></i></span><div><strong>Reservations</strong><small>Review and update orders</small></div><i class="bx bx-chevron-right"></i></a><a href="admin.php?view=inventory"><span><i class="bx bx-package"></i></span><div><strong>Inventory</strong><small>Manage current stock</small></div><i class="bx bx-chevron-right"></i></a><a href="admin.php?view=users"><span><i class="bx bx-user"></i></span><div><strong>User accounts</strong><small>Manage student access</small></div><i class="bx bx-chevron-right"></i></a></section>
<div class="dashboard-content"><section class="admin-panel dashboard-recent"><div class="dashboard-section-head"><div><span class="eyebrow">RECENT ACTIVITY</span><h2>Latest reservations</h2></div><a href="admin.php?view=reservations">View all</a></div><div class="table-wrap"><table><thead><tr><th>Voucher</th><th>Student</th><th>Total</th><th>Status</th><th>Logged</th></tr></thead><tbody><?php if(!$dashboardRecent):?><tr><td colspan="5" class="dashboard-empty">No reservations have been submitted yet.</td></tr><?php endif;?><?php foreach($dashboardRecent as $recent):?><tr><td><strong><?=h($recent['reservation_code'])?></strong></td><td><strong><?=h($recent['student_name'])?></strong><small><?=h($recent['student_id'])?></small></td><td>&#8369;<?=number_format((float)$recent['total_amount'],2)?></td><td><span class="badge <?=h($recent['status'])?>"><?=h(ucwords($recent['status']))?></span></td><td><?=h(date('M d, g:i A',strtotime($recent['created_at'])))?></td></tr><?php endforeach;?></tbody></table></div></section><aside class="dashboard-side"><section class="admin-panel revenue-panel"><div class="dashboard-section-head"><div><span class="eyebrow">PERFORMANCE</span><h2>Six-month revenue</h2></div><a href="admin.php?view=reports">Details</a></div><div class="revenue-chart"><?php foreach($monthlyRevenue as $month):?><div class="revenue-bar"><span class="bar-value">&#8369;<?=number_format($month['amount'],0)?></span><div><i style="height:<?=max(5,($month['amount']/$monthlyMaximum)*100)?>%"></i></div><small><?=h($month['label'])?></small></div><?php endforeach;?></div></section><section class="admin-panel stock-panel"><div class="dashboard-section-head"><div><span class="eyebrow">INVENTORY ALERTS</span><h2>Low stock</h2></div><a href="admin.php?view=inventory">Manage</a></div><div class="dashboard-stock-list"><?php if(!$dashboardLowStock):?><p class="dashboard-empty">All inventory levels are healthy.</p><?php endif;?><?php foreach($dashboardLowStock as $stock): $available=(int)$stock['stock_quantity']-(int)$stock['reserved_quantity'];?><article><span><i class="bx bx-package"></i></span><div><strong><?=h($stock['name'])?></strong><small><?=h($stock['size']?:'Standard')?> · <?=max(0,$available)?> available</small></div><b><?=max(0,$available)?></b></article><?php endforeach;?></div></section></aside></div>
<?php elseif($view==='reports'):?>
<section class="admin-panel report-controls no-print"><div><span class="eyebrow">SALES MONITORING</span><h2>Revenue report</h2><p>Revenue includes only reservations marked as claimed. It is not profit because product costs are not recorded.</p></div><form method="get" class="report-filter"><input type="hidden" name="view" value="reports"><label>From<input type="date" name="from" value="<?=h($reportFrom)?>" required></label><label>To<input type="date" name="to" value="<?=h($reportTo)?>" required></label><button>Generate report</button><button type="button" class="print-button" onclick="window.print()">Print</button></form></section>
<section class="metric-grid report-metrics"><article><small>Claimed revenue</small><strong>&#8369;<?=number_format((float)$report['claimed_revenue'],2)?></strong><p>Completed reservations</p></article><article><small>Claimed orders</small><strong><?=(int)$report['claimed_count']?></strong><p>Successfully completed</p></article><article><small>Open reservations</small><strong><?=(int)$report['open_count']?></strong><p>Pending, processing or ready</p></article><article><small>Open order value</small><strong>&#8369;<?=number_format((float)$report['open_value'],2)?></strong><p>Not counted as revenue</p></article></section>
<div class="report-columns"><section class="admin-panel"><h2>Revenue by day</h2><div class="table-wrap"><table><thead><tr><th>Date</th><th>Claimed orders</th><th>Revenue</th></tr></thead><tbody><?php if(!$dailyRevenue):?><tr><td colspan="3" class="empty-report">No claimed orders in this period.</td></tr><?php endif;?><?php foreach($dailyRevenue as $day):?><tr><td><?=h(date('M d, Y',strtotime($day['report_date'])))?></td><td><?=(int)$day['claimed_orders']?></td><td><strong>&#8369;<?=number_format((float)$day['revenue'],2)?></strong></td></tr><?php endforeach;?></tbody></table></div></section><section class="admin-panel"><h2>Recent claimed transactions</h2><div class="table-wrap"><table><thead><tr><th>Voucher</th><th>Student</th><th>Claimed</th><th>Amount</th></tr></thead><tbody><?php if(!$claimedReservations):?><tr><td colspan="4" class="empty-report">No transactions found.</td></tr><?php endif;?><?php foreach($claimedReservations as $claimed):?><tr><td><strong><?=h($claimed['reservation_code'])?></strong></td><td><?=h($claimed['student_name'])?></td><td><?=h(date('M d, Y',strtotime($claimed['claimed_date'])))?></td><td>&#8369;<?=number_format((float)$claimed['total_amount'],2)?></td></tr><?php endforeach;?></tbody></table></div></section></div>
<?php elseif($view==='reservations'):?><section class="admin-panel data-view-panel reservations-panel"><div class="data-view-heading"><div><span class="eyebrow">ORDER WORKFLOW</span><h2>Student products</h2><p>Review the products in each student order and update its status.</p></div><span class="data-count"><?= count($reservations) ?> orders · <?= h($activeSchoolYear) ?></span></div><div class="table-wrap"><table class="admin-data-table reservations-table"><thead><tr><th>Voucher</th><th>Student</th><th>School year</th><th>Created</th><th>Total</th><th>Status</th><th>Action</th></tr></thead><tbody><?php foreach($reservations as $row): $itemPayload=json_encode($reservationItemsById[(int)$row['id']]??[],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);?><tr data-items="<?=h($itemPayload?:'[]')?>" data-school-year="<?=h((string)($row['school_year']??''))?>" data-created="<?=h(date('M d, Y g:i A',strtotime($row['created_at'])))?>" data-cancel-reason="<?=h((string)($row['cancellation_reason']??''))?>"><td data-label="Voucher"><strong><?=h($row['reservation_code'])?></strong></td><td data-label="Student"><strong><?=h($row['student_name'])?></strong><small><?=h($row['student_id'])?></small></td><td data-label="School year"><?=h((string)($row['school_year']??'—'))?></td><td data-label="Created"><?=h(date('M d, Y g:i A',strtotime($row['created_at'])))?></td><td data-label="Total" class="money-cell">&#8369;<?=number_format((float)$row['total_amount'],2)?></td><td data-label="Status"><span class="badge <?=h($row['status'])?>"><?=h(ucwords($row['status']))?></span></td><td data-label="Action"><form method="post" class="inline-form reservation-action"><?=csrf_field()?><input type="hidden" name="action" value="reservation_status"><input type="hidden" name="id" value="<?=$row['id']?>"><select name="status" aria-label="Status for <?=h($row['reservation_code'])?>"><?php foreach(['pending','processing','ready','claimed','cancelled'] as $status):?><option <?=$row['status']===$status?'selected':''?>><?=$status?></option><?php endforeach;?></select><div class="reservation-cancel-fields" data-cancel-fields hidden><label>Reason for cancellation<textarea name="cancellation_reason" rows="2" maxlength="500" placeholder="Explain why this order is cancelled"><?=h((string)($row['cancellation_reason']??''))?></textarea></label><label>Confirm with staff password<input type="password" name="confirm_password" autocomplete="current-password" placeholder="Current password"></label></div><button><i class="bx bx-check"></i> Save</button></form></td></tr><?php endforeach;?></tbody></table></div></section>
<?php elseif($view==='inventory'):?><section class="admin-panel data-view-panel inventory-panel"><div class="data-view-heading"><div><span class="eyebrow">STOCK CONTROL</span><h2>Inventory levels</h2><p>Select a product to view and update its sizes. Reserved quantities remain protected.</p></div><span class="data-count"><?= count($inventoryGroups) ?> products &middot; <?= count($inventory) ?> variants</span></div><div class="inventory-tools"><label class="inventory-search"><i class="bx bx-search"></i><input type="search" placeholder="Search product, SKU, category, or size" aria-label="Search inventory" autocomplete="off" data-inventory-search><button type="button" aria-label="Clear inventory search" data-inventory-search-clear hidden><i class="bx bx-x"></i></button></label><span data-inventory-search-count><?= count($inventoryGroups) ?> products</span></div><div class="inventory-accordion"><?php foreach($inventoryGroups as $group): $groupSearch=strtolower($group['name'].' '.$group['sku'].' '.$group['category'].' '.implode(' ',array_map(static fn(array $variant): string => (string)($variant['size']?:'standard'),$group['variants'])));?><details class="inventory-group" data-inventory-group data-search="<?=h($groupSearch)?>"><summary><span class="inventory-group-icon"><i class="bx bx-package"></i></span><span class="inventory-group-name"><strong><?=h($group['name'])?></strong><small><span class="sku-code"><?=h($group['sku'])?></span> <?=count($group['variants'])?> <?=count($group['variants'])===1?'option':'sizes'?></small></span><span class="inventory-group-stat"><small>Available</small><b><?=$group['available']?></b></span><span class="inventory-group-stat reserved"><small>Reserved</small><b><?=$group['reserved']?></b></span><span class="inventory-expand"><small>View sizes</small><i class="bx bx-chevron-down"></i></span></summary><div class="inventory-group-content"><div class="table-wrap"><table class="admin-data-table inventory-table grouped-inventory-table"><thead><tr><th>Size</th><th>Reserved</th><th>Available</th><th>Total stock</th><th>Save</th></tr></thead><tbody><?php foreach($group['variants'] as $row): $stockFormId='stock-form-'.(int)$row['variant_id'];?><tr><td data-label="Size"><strong><?=h($row['size']?:'Standard')?></strong></td><td data-label="Reserved"><?=$row['reserved_quantity']?></td><td data-label="Available"><span class="available-count"><?=max(0,(int)$row['stock_quantity']-(int)$row['reserved_quantity'])?></span></td><td data-label="Total stock"><form id="<?=h($stockFormId)?>" method="post" class="stock-form"><?=csrf_field()?><input type="hidden" name="action" value="stock"><input type="hidden" name="id" value="<?=$row['variant_id']?>"><input type="number" name="stock" min="<?=$row['reserved_quantity']?>" value="<?=$row['stock_quantity']?>" aria-label="Total stock for <?=h($row['name'].' '.($row['size']?:'Standard'))?>"></form></td><td data-label="Save"><button type="submit" form="<?=h($stockFormId)?>" class="stock-update"><i class="bx bx-save"></i> Update</button></td></tr><?php endforeach;?></tbody></table></div></div></details><?php endforeach;?><div class="inventory-search-empty" data-inventory-search-empty hidden><i class="bx bx-search"></i><strong>No products found</strong><p>Try a different product name, SKU, category, or size.</p></div></div></section>
<?php elseif($view==='users'):?><section class="admin-panel user-directory"><div class="user-directory-head"><div><span class="eyebrow">ACCOUNT DIRECTORY</span><p>Manage student access and review registered customer accounts.</p></div><label class="user-search"><i class="bx bx-search"></i><input type="search" placeholder="Search users" data-user-search></label></div><div class="table-wrap"><table class="user-table"><thead><tr><th>Full name</th><th>Status</th><th>Email</th><th>Academic level</th><th>Reservations</th><th>Access</th></tr></thead><tbody><?php foreach($users as $row): $fullName=$row['first_name'].' '.$row['last_name']; $active=$row['status']==='active';?><tr data-user-row data-search="<?=h(strtolower($fullName.' '.$row['email'].' '.$row['student_id']))?>"><td><div class="directory-user"><span class="directory-avatar"><?=h(strtoupper(substr($row['first_name'],0,1).substr($row['last_name'],0,1)))?></span><div><strong><?=h($fullName)?></strong><small><?=h($row['student_id'])?></small></div></div></td><td><span class="account-status <?=$active?'active':'inactive'?>"><?=$active?'Active':'Not active'?></span></td><td><?=h($row['email'])?></td><td><?=h(strtoupper($row['academic_level']))?></td><td><?=(int)$row['orders']?></td><td><?php if(is_admin()):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="user_status"><input type="hidden" name="id" value="<?=$row['id']?>"><input type="hidden" name="status" value="<?=$active?'suspended':'active'?>"><button class="account-action <?=$active?'deactivate':'activate'?>"><?=$active?'Deactivate':'Activate'?></button></form><?php endif;?></td></tr><?php endforeach;?></tbody></table><p class="empty-report" data-user-empty hidden>No users match your search.</p></div></section>
<?php else:?><div class="admin-columns"><section class="admin-panel"><h2>Add category</h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="category"><label>Category name</label><input name="name" required><button class="primary-button">Save category</button></form></section><section class="admin-panel"><h2>Add product and first variant</h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="product"><label>Category</label><select name="category_id"><?php foreach($categories as $cat):?><option value="<?=$cat['id']?>"><?=h($cat['name'])?></option><?php endforeach;?></select><label>SKU</label><input name="sku" required><label>Name</label><input name="name" required><label>Description</label><textarea name="description"></textarea><label>Academic level</label><select name="academic_level"><option value="all">All</option><option value="elementary">Elementary</option><option value="jhs">JHS</option><option value="shs">SHS</option><option value="college">College</option></select><label>Price</label><input name="price" type="number" min="0" step="0.01" required><label>Size/variant</label><input name="size" placeholder="Standard, Small, 32"><label>Initial stock</label><input name="stock" type="number" min="0" value="0"><button class="primary-button">Add product</button></form></section></div><?php endif;?><footer class="admin-footer">CSCQC E-Store · Administration &copy; <?=date('Y')?></footer></main></div><script src="assets/admin.js?v=<?= (int) filemtime(__DIR__ . '/assets/admin.js') ?>"></script></body></html>
