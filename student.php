<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';

$requestedPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
if (basename($requestedPath) === 'student.php') {
    $queryString = (string) ($_SERVER['QUERY_STRING'] ?? '');
    redirect('student' . ($queryString !== '' ? '?' . $queryString : ''));
}

$user = require_student();
ensure_school_year_tracking();
ensure_student_order_notifications();
$activeSchoolYear = db()->query('SELECT id,label FROM school_years WHERE is_active=1 ORDER BY start_date DESC LIMIT 1')->fetch() ?: null;
$schoolYearDisplay = static fn (string $label): string => 'School Year ' . str_replace('-', "\u{2013}", $label);
$view = (string) ($_GET['view'] ?? 'home');
$view = in_array($view, ['home', 'shop', 'cart', 'checkout', 'history', 'voucher'], true) ? $view : 'home';
$errors = [];
$_SESSION['cart'] = is_array($_SESSION['cart'] ?? null) ? $_SESSION['cart'] : [];
foreach ($_SESSION['cart'] as $cartVariantId => $cartQuantity) {
    $_SESSION['cart'][(int) $cartVariantId] = max(1, min(5, (int) $cartQuantity));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!verify_csrf()) {
        $errors[] = 'Your form session expired. Please try again.';
    } elseif ($action === 'logout') {
        logout_user();
        redirect('./');
    } elseif ($action === 'read_order_notifications') {
        $readNotifications = db()->prepare('UPDATE student_order_notifications SET read_at = NOW() WHERE student_id = :student_id AND read_at IS NULL');
        $readNotifications->execute(['student_id' => (int) $user['id']]);
        set_flash('success', 'Order notifications marked as read.');
        redirect('student?view=' . urlencode($view));
    } elseif ($action === 'cancel_reservation') {
        $reservationId = filter_input(INPUT_POST, 'reservation_id', FILTER_VALIDATE_INT);
        $reason = trim((string) ($_POST['cancellation_reason'] ?? ''));
        $reasonLength = preg_match_all('/./us', $reason, $reasonCharacters);
        if (!$reservationId) {
            $errors[] = 'Select a valid reservation.';
        } elseif ($reasonLength === false || $reasonLength < 3 || $reasonLength > 500) {
            $errors[] = 'Enter a cancellation reason (3 to 500 characters).';
        } else {
            $passwordQuery = db()->prepare("SELECT password FROM users WHERE id = :id AND role = 'student' AND status = 'active'");
            $passwordQuery->execute(['id' => (int) $user['id']]);
            $storedPassword = (string) ($passwordQuery->fetchColumn() ?: '');
            if ($storedPassword === '' || !password_verify((string) ($_POST['confirm_password'] ?? ''), $storedPassword)) {
                $errors[] = 'Enter your current student password to confirm cancellation.';
            } else {
                $pdo = db();
                try {
                    $pdo->beginTransaction();
                    $reservationQuery = $pdo->prepare('SELECT id, status FROM reservations WHERE id = :id AND user_id = :user_id FOR UPDATE');
                    $reservationQuery->execute(['id' => $reservationId, 'user_id' => (int) $user['id']]);
                    $reservation = $reservationQuery->fetch();
                    if (!$reservation) throw new RuntimeException('Reservation not found.');
                    if ($reservation['status'] !== 'pending') throw new RuntimeException('Only pending reservations can be cancelled by students. Please contact the store for help with an order already being processed.');

                    $itemsQuery = $pdo->prepare('SELECT ri.variant_id, ri.quantity, i.stock_quantity, i.reserved_quantity FROM reservation_items ri JOIN inventory i ON i.variant_id = ri.variant_id WHERE ri.reservation_id = :id AND ri.variant_id IS NOT NULL FOR UPDATE');
                    $itemsQuery->execute(['id' => $reservationId]);
                    $inventoryUpdate = $pdo->prepare('UPDATE inventory SET reserved_quantity = reserved_quantity - :quantity WHERE variant_id = :variant_id AND reserved_quantity >= :quantity_check');
                    $movement = $pdo->prepare("INSERT INTO inventory_movements (variant_id, reservation_id, performed_by, movement_type, quantity_change, quantity_after, notes) VALUES (:variant_id, :reservation_id, :performed_by, 'release', 0, :quantity_after, 'Student cancelled pending reservation')");
                    foreach ($itemsQuery->fetchAll() as $item) {
                        $quantity = (int) $item['quantity'];
                        if ((int) $item['reserved_quantity'] < $quantity) throw new RuntimeException('Reserved inventory is out of sync for this order. Contact the store administrator.');
                        $inventoryUpdate->execute(['quantity' => $quantity, 'quantity_check' => $quantity, 'variant_id' => (int) $item['variant_id']]);
                        $movement->execute(['variant_id' => (int) $item['variant_id'], 'reservation_id' => $reservationId, 'performed_by' => (int) $user['id'], 'quantity_after' => (int) $item['stock_quantity']]);
                    }
                    $update = $pdo->prepare("UPDATE reservations SET status = 'cancelled', cancellation_reason = :reason, cancelled_by = :user_id, cancelled_at = NOW() WHERE id = :id AND user_id = :user_id AND status = 'pending'");
                    $update->execute(['reason' => $reason, 'user_id' => (int) $user['id'], 'id' => $reservationId]);
                    if ($update->rowCount() !== 1) throw new RuntimeException('This reservation could not be cancelled. Refresh and try again.');
                    $pdo->commit();
                    set_flash('success', 'Your reservation was cancelled.');
                    redirect('student?view=history');
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $errors[] = $exception instanceof RuntimeException ? $exception->getMessage() : 'The reservation could not be cancelled.';
                }
            }
        }
    } elseif ($action === 'add_cart') {
        $variantId = filter_input(INPUT_POST, 'variant_id', FILTER_VALIDATE_INT);
        $selectedLevel = (string) ($_POST['academic_level'] ?? '');
        $quantity = max(1, min(5, (int) ($_POST['quantity'] ?? 1)));
        $check = db()->prepare(
            'SELECT pv.id, p.academic_level, (i.stock_quantity - i.reserved_quantity) AS available
             FROM product_variants pv JOIN products p ON p.id = pv.product_id
             JOIN inventory i ON i.variant_id = pv.id
             WHERE pv.id = :id AND pv.is_active = 1 AND p.is_active = 1
               AND p.sku <> \'PE-ELEM-SET\''
        );
        $check->execute(['id' => $variantId]);
        $variant = $check->fetch();
        $existingCartQuantity = (int) ($_SESSION['cart'][(int) $variantId] ?? 0);
        $requestedCartQuantity = min(5, $existingCartQuantity + $quantity);
        if (!in_array($selectedLevel, ['elementary', 'jhs', 'shs', 'college'], true)) {
            $errors[] = 'Please select an academic level.';
        } elseif (!$variant || !in_array($variant['academic_level'], ['all', $selectedLevel], true) || (int) $variant['available'] < $requestedCartQuantity) {
            $errors[] = 'That item is unavailable or does not have enough stock.';
        } else {
            $_SESSION['cart'][(int) $variantId] = $requestedCartQuantity;
            set_flash('success', 'Item added to your reservation cart.');
            redirect('student?view=shop');
        }
    } elseif ($action === 'remove_cart') {
        $variantId = (int) ($_POST['variant_id'] ?? 0);
        unset($_SESSION['cart'][$variantId]);
        redirect('student?view=cart');
    } elseif ($action === 'update_cart') {
        $removeVariantId = filter_input(INPUT_POST, 'remove_variant_id', FILTER_VALIDATE_INT);
        $decreaseVariantId = filter_input(INPUT_POST, 'decrease_variant_id', FILTER_VALIDATE_INT);
        $increaseVariantId = filter_input(INPUT_POST, 'increase_variant_id', FILTER_VALIDATE_INT);
        if ($removeVariantId) {
            unset($_SESSION['cart'][(int) $removeVariantId]);
            set_flash('success', 'Item removed from your cart.');
        } elseif ($decreaseVariantId && isset($_SESSION['cart'][(int) $decreaseVariantId])) {
            $_SESSION['cart'][(int) $decreaseVariantId] = max(1, (int) $_SESSION['cart'][(int) $decreaseVariantId] - 1);
            set_flash('success', 'Cart quantity updated.');
        } elseif ($increaseVariantId && isset($_SESSION['cart'][(int) $increaseVariantId])) {
            $_SESSION['cart'][(int) $increaseVariantId] = min(5, (int) $_SESSION['cart'][(int) $increaseVariantId] + 1);
            set_flash('success', 'Cart quantity updated.');
        } else {
            foreach ((array) ($_POST['quantity'] ?? []) as $variantId => $quantity) {
                $quantity = max(1, min(5, (int) $quantity));
                $_SESSION['cart'][(int) $variantId] = $quantity;
            }
            set_flash('success', 'Cart quantities updated.');
        }
        redirect('student?view=cart');
    } elseif ($action === 'reserve') {
        $view = 'checkout';
        $claimDate = (string) ($_POST['preferred_claim_date'] ?? '');
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $paymentMethod = (string) ($_POST['payment_method'] ?? '');
        $validDate = DateTime::createFromFormat('Y-m-d', $claimDate);
        if (!$_SESSION['cart']) {
            $errors[] = 'Your cart is empty.';
        }
        if (!$validDate || $validDate->format('Y-m-d') !== $claimDate || $claimDate < date('Y-m-d')) {
            $errors[] = 'Select a valid claiming date that is not in the past.';
        }
        if (strlen($notes) > 500) {
            $errors[] = 'Order notes may contain up to 500 characters.';
        }
        if (!in_array($paymentMethod, ['cash', 'online', 'e-wallet'], true)) {
            $errors[] = 'Choose a valid preferred payment method.';
        }
        if (($_POST['terms_accepted'] ?? '') !== '1') {
            $errors[] = 'Please accept the reservation terms and conditions.';
        }

        if (!$errors) {
            $pdo = db();
            try {
                $pdo->beginTransaction();
                $items = [];
                $total = 0.0;
                $itemQuery = $pdo->prepare(
                    'SELECT pv.id, pv.size, pv.color, p.name, p.base_price, pv.price_override,
                            i.stock_quantity, i.reserved_quantity
                     FROM product_variants pv JOIN products p ON p.id = pv.product_id
                     JOIN inventory i ON i.variant_id = pv.id
                     WHERE pv.id = :id AND pv.is_active = 1 AND p.is_active = 1 FOR UPDATE'
                );
                foreach ($_SESSION['cart'] as $variantId => $quantity) {
                    $itemQuery->execute(['id' => $variantId]);
                    $item = $itemQuery->fetch();
                    if (!$item || ((int) $item['stock_quantity'] - (int) $item['reserved_quantity']) < $quantity) {
                        throw new RuntimeException('An item in your cart no longer has enough stock.');
                    }
                    $price = $item['price_override'] !== null ? (float) $item['price_override'] : (float) $item['base_price'];
                    $item['quantity'] = (int) $quantity;
                    $item['price'] = $price;
                    $items[] = $item;
                    $total += $price * $quantity;
                }

                $code = 'CSC-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
                $activeSchoolYearId = (int) $pdo->query('SELECT id FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1')->fetchColumn();
                if ($activeSchoolYearId < 1) throw new RuntimeException('The active school year is not configured. Please contact the store administrator.');
                $insertReservation = $pdo->prepare(
                    "INSERT INTO reservations (reservation_code, user_id, school_year_id, status, total_amount, preferred_claim_date, notes, payment_method, terms_accepted_at)
                     VALUES (:code, :user_id, :school_year_id, 'pending', :total, :claim_date, :notes, :payment_method, NOW())"
                );
                $insertReservation->execute(['code' => $code, 'user_id' => $user['id'], 'school_year_id' => $activeSchoolYearId, 'total' => $total, 'claim_date' => $claimDate, 'notes' => $notes ?: null, 'payment_method' => $paymentMethod]);
                $reservationId = (int) $pdo->lastInsertId();
                $insertItem = $pdo->prepare(
                    'INSERT INTO reservation_items (reservation_id, variant_id, product_name, variant_name, unit_price, quantity, subtotal)
                     VALUES (:reservation_id, :variant_id, :product_name, :variant_name, :unit_price, :quantity, :subtotal)'
                );
                $reserveStock = $pdo->prepare('UPDATE inventory SET reserved_quantity = reserved_quantity + :quantity WHERE variant_id = :variant_id');
                $movement = $pdo->prepare(
                    "INSERT INTO inventory_movements (variant_id, reservation_id, movement_type, quantity_change, quantity_after, notes)
                     VALUES (:variant_id, :reservation_id, 'reserve', 0, :quantity_after, :notes)"
                );
                foreach ($items as $item) {
                    $variantName = trim(implode(' / ', array_filter([$item['size'], $item['color']])));
                    $subtotal = $item['price'] * $item['quantity'];
                    $insertItem->execute(['reservation_id' => $reservationId, 'variant_id' => $item['id'], 'product_name' => $item['name'], 'variant_name' => $variantName ?: null, 'unit_price' => $item['price'], 'quantity' => $item['quantity'], 'subtotal' => $subtotal]);
                    $reserveStock->execute(['quantity' => $item['quantity'], 'variant_id' => $item['id']]);
                    $movement->execute(['variant_id' => $item['id'], 'reservation_id' => $reservationId, 'quantity_after' => $item['stock_quantity'], 'notes' => 'Reserved ' . $item['quantity'] . ' unit(s)']);
                }
                $pdo->commit();
                $_SESSION['cart'] = [];
                redirect('student?view=voucher&code=' . urlencode($code));
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = $exception instanceof RuntimeException ? $exception->getMessage() : 'The reservation could not be completed.';
            }
        }
    }
}

$flash = get_flash();
$levelLabels = ['elementary' => 'Elementary', 'jhs' => 'Junior High School', 'shs' => 'Senior High School', 'college' => 'College'];
$fullName = format_person_name($user['first_name'] . ' ' . $user['last_name']);
$studentInitials = strtoupper(substr((string) $user['first_name'], 0, 1) . substr((string) $user['last_name'], 0, 1));
$studentLevel = $levelLabels[$user['academic_level']] ?? 'Student';

$cartRows = [];
if ($_SESSION['cart'] && in_array($view, ['cart', 'checkout'], true)) {
    $ids = array_map('intval', array_keys($_SESSION['cart']));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $cartQuery = db()->prepare(
        "SELECT pv.id, pv.size, pv.color, p.name, p.base_price, pv.price_override,
                (i.stock_quantity - i.reserved_quantity) AS available
         FROM product_variants pv JOIN products p ON p.id = pv.product_id
         JOIN inventory i ON i.variant_id = pv.id WHERE pv.id IN ($placeholders)"
    );
    $cartQuery->execute($ids);
    foreach ($cartQuery->fetchAll() as $row) {
        $row['quantity'] = (int) $_SESSION['cart'][(int) $row['id']];
        $row['price'] = $row['price_override'] !== null ? (float) $row['price_override'] : (float) $row['base_price'];
        $cartRows[] = $row;
    }
}
$cartCount = array_sum(array_map('intval', $_SESSION['cart']));
$cartTotal = array_sum(array_map(static function (array $row): float {
    return $row['price'] * $row['quantity'];
}, $cartRows));

$catalogGroups = [];
if ($view === 'shop') {
ensure_student_catalog_choices();
ensure_product_media_table();
$uploadedProductImages = array_fill_keys(
    array_map('intval', db()->query('SELECT product_id FROM product_media')->fetchAll(PDO::FETCH_COLUMN)),
    true
);
$productRows = db()->query(
    "SELECT p.id AS product_id, p.sku, pv.id AS variant_id, pv.size, pv.color, p.name, p.description,
            p.academic_level, p.base_price, pv.price_override, p.image_path, c.name AS category, c.slug AS category_slug,
            GREATEST(i.stock_quantity - i.reserved_quantity, 0) AS available
     FROM products p JOIN categories c ON c.id = p.category_id
     JOIN product_variants pv ON pv.product_id = p.id
     JOIN inventory i ON i.variant_id = pv.id
     WHERE p.is_active = 1 AND pv.is_active = 1
       AND p.sku <> 'PE-ELEM-SET'
     ORDER BY FIELD(c.slug, 'uniforms', 'books'), FIELD(p.academic_level, 'elementary', 'jhs', 'shs', 'college'),
              CASE WHEN c.slug = 'books' THEN FIELD(p.sku, 'BK-K1-SET', 'BK-K2-SET', 'BK-G01-SET', 'BK-G02-SET', 'BK-G03-SET', 'BK-G04-SET', 'BK-G05-SET', 'BK-G06-SET', 'BK-G07-SET', 'BK-G08-SET', 'BK-G09-SET', 'BK-G10-SET', 'BK-G11-SET', 'BK-G12-SET') ELSE 0 END,
              p.name,
              FIELD(pv.size, 'Small', 'Medium', 'Large', 'XL', 'Standard'), pv.size"
)->fetchAll();

$productImagesByProduct = [];
$productImageRows = db()->query(
    "SELECT pi.product_id, pi.image_path, pi.alt_text
     FROM product_images pi
     JOIN products p ON p.id = pi.product_id
     JOIN categories c ON c.id = p.category_id
     WHERE pi.is_active = 1 AND p.is_active = 1 AND c.slug = 'books'
     ORDER BY pi.product_id, pi.sort_order, pi.id"
)->fetchAll();
foreach ($productImageRows as $productImageRow) {
    $productImagesByProduct[(int) $productImageRow['product_id']][] = [
        'path' => $productImageRow['image_path'],
        'alt' => $productImageRow['alt_text'],
    ];
}

$catalogGroups = [
    'uniform' => [
        'name' => 'School Uniform',
        'category' => 'Uniforms',
        'description' => 'Choose your academic level, then select the boys\' or girls\' uniform.',
        'icon' => 'bx-t-shirt',
        'item_label' => 'Uniform size',
        'options' => [],
        'image_path' => null,
    ],
    'college_uniform' => [
        'name' => 'College School Uniform',
        'category' => 'Uniforms',
        'description' => 'Choose the official uniform for your College department.',
        'icon' => 'bx-t-shirt',
        'item_label' => 'Uniform size',
        'options' => [],
        'image_path' => null,
    ],
    'pe' => [
        'name' => 'P.E. Uniform',
        'category' => 'Physical Education',
        'description' => 'Choose the official P.E. uniform for Kinder, Junior High, Senior High, or College.',
        'icon' => 'bx-run',
        'item_label' => 'P.E. size',
        'options' => [],
        'image_path' => null,
    ],
    'typeb' => [
        'name' => 'Type B Uniform',
        'category' => 'College Uniform',
        'description' => 'Official Type B uniform exclusively for College students.',
        'icon' => 'bx-t-shirt',
        'item_label' => 'Type B size',
        'options' => [],
        'image_path' => null,
    ],
    'books' => [
        'name' => 'School Books',
        'category' => 'Learning Materials',
        'description' => 'Choose your academic level, then select a grade-level book set.',
        'icon' => 'bx-book-open',
        'item_label' => 'Book set',
        'options' => [],
        'image_path' => null,
    ],
];
$catalogImageFiles = [
    'UNI-ELEM-REG' => 'uniform-elementary',
    'UNI-ELEM-GIRLS' => 'uniform-elementary',
    'UNI-ELEM-BOYS' => 'uniform-elementary',
    'UNI-JHS-REG' => 'uniform-jhs-clean',
    'UNI-JHS-GIRLS' => 'uniform-jhs-clean',
    'UNI-JHS-BOYS' => 'uniform-jhs-clean',
    'UNI-SHS-REG' => 'uniform-shs-clean',
    'UNI-SHS-GIRLS' => 'uniform-shs-clean',
    'UNI-SHS-BOYS' => 'uniform-shs-clean',
    'UNI-COL-REG' => 'uniform-college-department-01',
    'UNI-COL-02' => 'uniform-college-department-02-clean',
    'UNI-COL-03' => 'uniform-college-department-03-clean',
    'UNI-COL-05' => 'uniform-college-department-05',
    'TYPEB-COL-02' => 'typeb-department-02-clean',
    'TYPEB-COL-03' => 'typeb-department-03-clean',
    'TYPEB-COL-06' => 'typeb-department-06-clean',
    'TYPEB-COL-08' => 'typeb-department-08-clean',
    'TYPEB-COL-09' => 'typeb-department-09-clean',
    'PE-COL-SET' => 'pe-college-all-departments',
    'PE-KINDER-SET' => 'pe-college-all-departments',
    'PE-JHS-SET' => 'pe-college-all-departments',
    'PE-SHS-SET' => 'pe-college-all-departments',
];

foreach ($productRows as $row) {
    if ($row['category_slug'] === 'books') {
        $groupKey = 'books';
    } elseif ($row['category_slug'] === 'pe-uniforms') {
        $groupKey = 'pe';
    } elseif ($row['category_slug'] === 'uniforms') {
        if (str_starts_with($row['sku'], 'TYPEB-')) {
            $groupKey = 'typeb';
        } else {
            if (str_starts_with($row['sku'], 'PE-') || stripos($row['name'], 'P.E.') !== false) {
                $groupKey = 'pe';
            } elseif ($row['academic_level'] === 'college') {
                $groupKey = 'college_uniform';
            } else {
                $groupKey = 'uniform';
            }
        }
    } else {
        continue;
    }
    $productImages = $productImagesByProduct[(int) $row['product_id']] ?? [];
    $imagePath = isset($uploadedProductImages[(int) $row['product_id']])
        ? 'product-image.php?id=' . (int) $row['product_id']
        : ($productImages[0]['path'] ?? $row['image_path']);
    $automaticImageBase = $catalogImageFiles[$row['sku']] ?? null;
    if (!$imagePath && $automaticImageBase) {
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $extension) {
            $automaticImage = $automaticImageBase . '.' . $extension;
            if (is_file(__DIR__ . '/assets/images/products/' . $automaticImage)) {
                $imagePath = 'assets/images/products/' . $automaticImage;
                break;
            }
        }
    }
    if (!$catalogGroups[$groupKey]['image_path'] && $imagePath) {
        $catalogGroups[$groupKey]['image_path'] = $imagePath;
    }
    $catalogGroups[$groupKey]['options'][] = [
        'id' => (int) $row['variant_id'],
        'product_name' => $row['name'],
        'academic_level' => $row['academic_level'],
        'size' => $row['size'] ?: 'Standard',
        'color' => $row['color'],
        'price' => $row['price_override'] !== null ? (float) $row['price_override'] : (float) $row['base_price'],
        'available' => (int) $row['available'],
        'image_path' => $imagePath,
        'images' => $productImages,
    ];
}
$catalogGroups = array_filter($catalogGroups, static fn (array $group): bool => (bool) $group['options']);
}

$reservations = [];
$openCount = 0;
{
    $reservationQuery = db()->prepare(
        "SELECT r.*, sy.label school_year, GROUP_CONCAT(CONCAT(ri.product_name, ' x ', ri.quantity) ORDER BY ri.id SEPARATOR ', ') AS items
         FROM reservations r LEFT JOIN school_years sy ON sy.id = r.school_year_id
         LEFT JOIN reservation_items ri ON ri.reservation_id = r.id
         WHERE r.user_id = :user_id GROUP BY r.id ORDER BY r.created_at DESC"
    );
    $reservationQuery->execute(['user_id' => $user['id']]);
    $reservations = $reservationQuery->fetchAll();
    $openCount = count(array_filter($reservations, static function (array $reservation): bool {
        return in_array($reservation['status'], ['pending', 'processing', 'ready'], true);
    }));
}
$readyReservations = array_values(array_filter($reservations, static fn (array $reservation): bool => $reservation['status'] === 'ready'));
$studentOrderNotificationsQuery = db()->prepare(
    "SELECT n.id, n.status, n.created_at, r.reservation_code,
            GROUP_CONCAT(CONCAT(ri.product_name, ' x ', ri.quantity) ORDER BY ri.id SEPARATOR ', ') AS items
     FROM student_order_notifications n
     JOIN reservations r ON r.id = n.reservation_id
     LEFT JOIN reservation_items ri ON ri.reservation_id = r.id
     WHERE n.student_id = :student_id AND n.read_at IS NULL
     GROUP BY n.id ORDER BY n.created_at DESC LIMIT 20"
);
$studentOrderNotificationsQuery->execute(['student_id' => (int) $user['id']]);
$studentOrderNotifications = $studentOrderNotificationsQuery->fetchAll();
$orderStatusLabels = ['processing' => 'Processing', 'ready' => 'Ready to claim', 'claimed' => 'Claimed'];

$announcements = [];
$newProducts = [];
if ($view === 'home') {
    $announcementsQuery = db()->prepare(
        "SELECT title, content, announcement_type, published_at FROM announcements
         WHERE is_active = 1 AND (academic_level = 'all' OR academic_level = :level)
           AND published_at <= NOW() AND (expires_at IS NULL OR expires_at >= NOW())
         ORDER BY published_at DESC LIMIT 4"
    );
    $announcementsQuery->execute(['level' => $user['academic_level']]);
    $announcements = $announcementsQuery->fetchAll();
    $newProductsQuery = db()->prepare(
        "SELECT p.name, p.academic_level, p.created_at, c.name category
         FROM products p JOIN categories c ON c.id = p.category_id
         WHERE p.is_active = 1 AND (p.academic_level = 'all' OR p.academic_level = :level)
         ORDER BY p.created_at DESC, p.id DESC LIMIT 4"
    );
    $newProductsQuery->execute(['level' => $user['academic_level']]);
    $newProducts = $newProductsQuery->fetchAll();
}

$voucher = null;
if ($view === 'voucher' && isset($_GET['code'])) {
    $voucherQuery = db()->prepare(
        "SELECT r.*, sy.label school_year, GROUP_CONCAT(CONCAT(ri.product_name, IF(ri.variant_name IS NULL, '', CONCAT(' - ', ri.variant_name)), ' x ', ri.quantity, ' - PHP ', FORMAT(ri.subtotal, 2)) ORDER BY ri.id SEPARATOR '||') AS items
         FROM reservations r LEFT JOIN school_years sy ON sy.id = r.school_year_id
         LEFT JOIN reservation_items ri ON ri.reservation_id = r.id
         WHERE r.user_id = :user_id AND r.reservation_code = :code GROUP BY r.id"
    );
    $voucherQuery->execute(['user_id' => $user['id'], 'code' => (string) $_GET['code']]);
    $voucher = $voucherQuery->fetch();
    if ($voucher && !empty($voucher['school_year'])) $voucher['school_year'] = $schoolYearDisplay((string) $voucher['school_year']);
}
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#064c39"><title>Student | CSCQC E-Store</title><link rel="icon" type="image/png" href="assets/images/cscqc-estore-logo.png"><link rel="apple-touch-icon" href="assets/images/cscqc-estore-logo.png"><link rel="stylesheet" href="assets/front.css?v=<?= (int) filemtime(__DIR__ . '/assets/front.css') ?>"></head>
<body class="portal-page" data-protected-page>
<button class="menu-toggle" type="button" data-menu><i class="bx bx-menu"></i></button>
<div class="app-shell">
<aside class="sidebar" data-sidebar><a class="side-brand" href="student"><span class="mini-seal"><img class="site-logo" src="assets/images/cscqc-estore-logo.png" alt=""></span><span>CSCQC<small>E-STORE</small></span></a>
    <nav class="side-nav"><a class="<?= $view === 'home' ? 'active' : '' ?>" href="student"><span><i class="bx bx-home-alt"></i></span> Home</a><p>STORE</p><a class="<?= $view === 'shop' ? 'active' : '' ?>" href="student?view=shop"><span><i class="bx bx-store"></i></span> Products</a><a class="<?= in_array($view, ['cart','checkout'], true) ? 'active' : '' ?>" href="student?view=cart"><span><i class="bx bx-cart"></i></span> Cart <b class="cart-badge"><?= $cartCount ?></b></a><p>ACCOUNT</p><a class="<?= $view === 'history' ? 'active' : '' ?>" href="student?view=history"><span><i class="bx bx-receipt"></i></span> My Products<?php if ($studentOrderNotifications): ?><b class="ready-count-badge"><?= count($studentOrderNotifications) ?></b><?php endif; ?></a></nav>
  </aside>
  <main class="app-main">
    <header class="topbar"><div class="student-page-title"><span class="breadcrumb">STUDENT / <?= h(strtoupper($view)) ?></span><?php if ($view === 'home'): ?><h1>Hi, <?= h($fullName) ?></h1><?php endif; ?></div><div class="student-account-actions"><div class="student-identity"><span><?= h($studentInitials) ?></span><div><strong><?= h($fullName) ?></strong><small><?= h($studentLevel) ?> student</small></div></div><form method="post" class="topbar-logout no-print" data-logout-form><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit"><i class="bx bx-log-out"></i><span>Log out</span></button></form></div></header>
    <?php if ($flash): ?><div class="portal-alert success"><?= h($flash['message']) ?></div><?php endif; ?><?php if ($errors): ?><div class="portal-alert error"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div><?php endif; ?>
    <?php if ($studentOrderNotifications): ?><section class="order-status-notifications" aria-live="polite"><header><div><span class="overline">ORDER UPDATES</span><h2>Notifications</h2></div><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="read_order_notifications"><button type="submit" class="notification-read-button">Mark all read</button></form></header><?php foreach ($studentOrderNotifications as $notification): ?><article><span class="order-notification-icon"><i class="bx <?= $notification['status'] === 'claimed' ? 'bx-check-circle' : 'bx-package' ?>"></i></span><div><strong>Your order is <?= h(strtolower($orderStatusLabels[$notification['status']] ?? $notification['status'])) ?>.</strong><p><b><?= h($notification['reservation_code']) ?></b> — <?= h($notification['items'] ?: 'Order updated') ?></p><a href="student?view=voucher&amp;code=<?= urlencode($notification['reservation_code']) ?>">View order</a></div><time><?= h(date('M d, Y g:i A', strtotime($notification['created_at']))) ?></time></article><?php endforeach; ?></section><?php endif; ?>
    <?php if ($readyReservations): ?><section class="ready-order-notice" aria-live="polite"><span class="ready-order-notice-icon"><i class="bx bx-bell"></i></span><div><strong>Your order is ready to claim!</strong><?php foreach ($readyReservations as $readyOrder): ?><article class="ready-order-item"><p><b><?= h($readyOrder['reservation_code']) ?></b> — <?= h($readyOrder['items'] ?: 'Your reserved items') ?></p><details><summary>View details</summary><div><span>School year: <?= h($schoolYearDisplay((string)($readyOrder['school_year'] ?? 'Not set'))) ?></span><span>Claiming date: <?= h(date('M d, Y', strtotime($readyOrder['preferred_claim_date']))) ?></span><span>Total: &#8369;<?= number_format((float)$readyOrder['total_amount'], 2) ?></span><a href="student?view=voucher&amp;code=<?= urlencode($readyOrder['reservation_code']) ?>">Open full voucher</a></div></details></article><?php endforeach; ?></div></section><?php endif; ?>

    <?php if ($view === 'home'): ?>
      <section class="student-welcome">
        <div><span class="overline">Welcome back</span><h2>Everything you need for School, All in one place.</h2><p>Reserve official CSCQC uniforms and learning materials, then claim them conveniently on campus.</p><div class="welcome-actions"><a class="welcome-primary" href="student?view=shop"><i class="bx bx-store"></i> Browse products</a><a class="welcome-secondary" href="student?view=history">View my products <i class="bx bx-right-arrow-alt"></i></a></div></div>
        <div class="welcome-showcase" aria-hidden="true">
          <span class="showcase-label"><i class="bx bx-check-shield"></i> Official essentials</span>
          <figure class="showcase-uniform"><img src="assets/images/products/uniform-shs-clean.png" alt=""></figure>
          <figure class="showcase-book"><img src="assets/images/products/books/grade-05-real-life-mathematics.jpg" alt=""></figure>
          <span class="showcase-spark spark-one">✦</span><span class="showcase-spark spark-two">✦</span>
        </div>
      </section>
      <section class="stats-grid"><article><span class="dashboard-stat-icon"><i class="bx bx-receipt"></i></span><div><small>Total reservations</small><strong><?= count($reservations) ?></strong><p>Your complete order record</p></div></article><article><span class="dashboard-stat-icon gold"><span aria-hidden="true">⏱</span></span><div><small>Open reservations</small><strong><?= $openCount ?></strong><p>Pending or ready to claim</p></div></article><article><span class="dashboard-stat-icon blue"><i class="bx bx-cart"></i></span><div><small>Cart items</small><strong><?= $cartCount ?></strong><p>Items waiting for checkout</p></div></article></section>
      <section class="panel section-card"><div class="panel-heading"><div><span class="overline">PRODUCT UPDATES</span><h2>What’s new</h2></div><a class="secondary-button" href="student?view=shop">Browse all products</a></div><?php if (!$newProducts): ?><p class="empty-state">No products are available yet.</p><?php else: ?><div class="announcement-list"><?php foreach ($newProducts as $newProduct): $isRecentlyAdded = strtotime($newProduct['created_at']) >= strtotime('-30 days'); ?><article><i class="bx bx-package"></i><div><strong><?= h($newProduct['name']) ?></strong><p><?= h($newProduct['category']) ?> · <?= h($levelLabels[$newProduct['academic_level']] ?? 'All students') ?> · Added <?= h(date('M d, Y', strtotime($newProduct['created_at']))) ?></p></div><?php if ($isRecentlyAdded): ?><span class="new-product-badge">NEW</span><?php endif; ?></article><?php endforeach; ?></div><?php endif; ?></section>
      <section class="panel section-card"><div class="panel-heading"><div><span class="overline">ANNOUNCEMENTS</span><h2>Important store updates</h2></div></div><?php if (!$announcements): ?><p class="empty-state">No active announcements for your academic level.</p><?php else: ?><div class="announcement-list"><?php foreach ($announcements as $notice): ?><article><i class="bx bx-bell"></i><div><strong><?= h($notice['title']) ?></strong><p><?= h($notice['content']) ?></p></div></article><?php endforeach; ?></div><?php endif; ?></section>
    <?php elseif ($view === 'shop'): ?>
      <section class="catalog-heading"><div><span class="overline">OFFICIAL CAMPUS COLLECTION</span><h2>Find your school essentials</h2><p>Select your academic level first, then choose the correct department, size, or grade.</p></div><div class="catalog-assurances"><span><i class="bx bx-check-shield"></i> Official products</span><span><i class="bx bx-store"></i> Campus pickup</span></div></section>
      <?php $catalogCategories = array_values(array_unique(array_column($catalogGroups, 'category'))); ?>
      <?php if (count($catalogCategories) > 1): ?><nav class="shop-category-tabs" aria-label="Product categories" data-shop-tabs><button type="button" class="active" data-shop-category="all">All items</button><?php foreach ($catalogCategories as $catalogCategory): ?><button type="button" data-shop-category="<?= h($catalogCategory) ?>"><?= h($catalogCategory) ?></button><?php endforeach; ?></nav><?php endif; ?>
      <?php if (!$catalogGroups): ?><div class="panel empty-state">No products have been added by the administrator yet.</div><?php endif; ?>
      <?php $catalogRowLevels = ['elementary' => 'Elementary', 'jhs' => 'Junior High School', 'shs' => 'Senior High School', 'college' => 'College']; ?>
      <?php foreach ($catalogRowLevels as $rowLevel => $rowLabel):
          $levelGroups = [];
          foreach ($catalogGroups as $groupKey => $baseGroup) {
              $levelOptions = array_values(array_filter($baseGroup['options'], static fn (array $option): bool => $option['academic_level'] === $rowLevel || $option['academic_level'] === 'all'));
              if ($levelOptions) {
                  $levelGroups[$groupKey] = $baseGroup;
                  $levelGroups[$groupKey]['options'] = $levelOptions;
              }
          }
          if (!$levelGroups) continue;
      ?>
      <section class="catalog-level-section" data-catalog-level-section="<?= h($rowLevel) ?>"><h3><?= h($rowLabel) ?> items</h3><section class="product-grid catalog-groups">
        <?php foreach ($levelGroups as $groupKey => $group):
            $cardId = $groupKey . '-' . $rowLevel;
            $availableOptions = array_filter($group['options'], static fn (array $option): bool => $option['available'] > 0);
            $startingPrice = min(array_column($group['options'], 'price'));
            $selectableLevels = ['elementary' => 'Elementary', 'jhs' => 'Junior High School', 'shs' => 'Senior High School', 'college' => 'College'];
            $optionLevels = array_unique(array_column($group['options'], 'academic_level'));
            if (in_array('all', $optionLevels, true)) {
                $selectableLevels = [$rowLevel => $rowLabel];
            } else {
                $selectableLevels = array_intersect_key($selectableLevels, array_flip($optionLevels));
            }
            if ($groupKey === 'pe' && isset($selectableLevels['elementary'])) {
                $selectableLevels['elementary'] = 'Kinder';
            }
            $singleLevel = count($selectableLevels) === 1 ? array_key_first($selectableLevels) : null;
            $departmentChoices = [];
            if (in_array($groupKey, ['typeb', 'college_uniform'], true)) {
                foreach ($group['options'] as $option) {
                    $choiceKey = $option['academic_level'] . '|' . $option['product_name'];
                    $departmentChoices[$choiceKey] = [
                        'value' => $option['product_name'],
                        'label' => preg_replace('/^College (?:Type B|School Uniform)\s*-\s*/i', '', $option['product_name']),
                        'level' => $option['academic_level'],
                    ];
                }
            } elseif ($groupKey === 'uniform') {
                foreach ($group['options'] as $option) {
                    $choiceKey = $option['academic_level'] . '|' . $option['product_name'];
                    $choiceLabel = preg_replace('/^(?:Elementary|Junior High|Senior High|JHS|SHS|College) School Uniform\s*-\s*/i', '', $option['product_name']);
                    if (strcasecmp($choiceLabel, 'Girls') === 0) $choiceLabel = 'Girl';
                    if (strcasecmp($choiceLabel, 'Boys') === 0) $choiceLabel = 'Boy';
                    $departmentChoices[$choiceKey] = [
                        'value' => $option['product_name'],
                        'label' => $choiceLabel,
                        'level' => $option['academic_level'],
                    ];
                }
            }
            // Keep every catalog card neutral until the student makes the
            // relevant level, department, gender, or item choice.
            $initialImagePath = null;
            $levelBadge = implode(' · ', array_map(static fn (string $level): string => strtoupper(str_replace(['Junior High School', 'Senior High School'], ['JHS', 'SHS'], $level)), $selectableLevels));
        ?>
          <article class="product-card catalog-group-card" data-catalog-group="<?= h($groupKey) ?>" data-catalog-category="<?= h($group['category']) ?>">
            <div class="product-image <?= $groupKey === 'books' ? 'book-green' : '' ?>" data-catalog-image>
              <img data-product-photo src="<?= h($initialImagePath) ?>" alt="<?= h($group['name']) ?>" <?= $initialImagePath ? '' : 'hidden' ?>>
              <i data-product-icon class="bx <?= h($group['icon']) ?>" <?= $initialImagePath ? 'hidden' : '' ?>></i>
              <small><?= h($levelBadge) ?></small>
              <button type="button" class="product-zoom-trigger" data-product-zoom aria-label="Zoom <?= h($group['name']) ?> image" <?= $initialImagePath ? '' : 'disabled' ?>><i class="bx bx-zoom-in"></i><span>Zoom</span></button>
            </div>
            <div class="product-info">
              <span class="category"><?= h(strtoupper($group['category'])) ?></span>
              <h3><?= h($group['name']) ?></h3>
              <p><?= h($group['description']) ?></p>
              <?php if ($groupKey === 'books'): ?>
                <section class="book-cover-gallery" data-book-gallery hidden aria-live="polite">
                  <header><strong data-book-gallery-title>Book covers</strong><span data-book-gallery-count></span></header>
                  <div class="book-cover-thumbnails" data-book-gallery-grid></div>
                  <p class="book-cover-empty" data-book-gallery-empty hidden>No student-edition cover photos are available for this grade yet.</p>
                </section>
              <?php endif; ?>
              <form method="post" class="product-form" data-catalog-form autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_cart">
                <?php if ($singleLevel): ?>
                  <input type="hidden" name="academic_level" value="<?= h($singleLevel) ?>" data-level-select>
                  <label>Academic level</label>
                  <div class="fixed-catalog-choice"><i class="bx bx-graduation"></i> <?= h($selectableLevels[$singleLevel]) ?> only</div>
                <?php else: ?>
                  <label for="level-<?= h($cardId) ?>">Academic level</label>
                  <select id="level-<?= h($cardId) ?>" name="academic_level" data-level-select required>
                    <option value="">Choose academic level</option>
                    <?php foreach ($selectableLevels as $levelValue => $levelName): ?><option value="<?= h($levelValue) ?>"><?= h($levelName) ?></option><?php endforeach; ?>
                  </select>
                <?php endif; ?>
                <?php if ($departmentChoices): ?>
                  <div class="catalog-field" data-department-field hidden>
                    <label for="department-<?= h($cardId) ?>"><?= $groupKey === 'uniform' ? 'Uniform choice' : 'Department' ?></label>
                    <select id="department-<?= h($cardId) ?>" data-department-select disabled required>
                      <?php if ($groupKey !== 'uniform'): ?><option value="">Choose department</option><?php endif; ?>
                      <?php foreach ($departmentChoices as $departmentChoice): ?><option value="<?= h($departmentChoice['value']) ?>" data-level="<?= h($departmentChoice['level']) ?>"><?= h($departmentChoice['label']) ?></option><?php endforeach; ?>
                    </select>
                  </div>
                <?php endif; ?>
                <label for="variant-<?= h($cardId) ?>"><?= h($group['item_label']) ?></label>
                <select id="variant-<?= h($cardId) ?>" name="variant_id" data-item-select required>
                  <option value="">Choose a size or item</option>
                  <?php foreach ($group['options'] as $option):
                      $optionLabel = $groupKey === 'books' ? $option['product_name'] : $option['size'];
                      $fallbackLevel = $groupKey === 'pe' && $option['academic_level'] === 'elementary'
                          ? 'Kinder'
                          : ($option['academic_level'] === 'all' ? 'All levels' : ($levelLabels[$option['academic_level']] ?? ucfirst($option['academic_level'])));
                  ?>
                    <option value="<?= $option['id'] ?>" data-level="<?= h($option['academic_level']) ?>" data-department="<?= h($option['product_name']) ?>" data-price="<?= number_format($option['price'], 2, '.', '') ?>" data-available="<?= $option['available'] ?>" data-image="<?= h($option['image_path']) ?>" data-images="<?= h(json_encode($option['images'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>" <?= $option['available'] < 1 ? 'disabled' : '' ?>>
                      <?= h($fallbackLevel) ?> — <?= h($optionLabel) ?><?= $option['color'] ? ' / ' . h($option['color']) : '' ?> — <?= $option['available'] ?> available
                    </option>
                  <?php endforeach; ?>
                </select>
                <div class="product-bottom">
                  <strong data-product-price>From &#8369;<?= number_format($startingPrice, 2) ?></strong>
                  <button class="add-cart" disabled><?= $availableOptions ? 'Select options' : 'Out of stock' ?></button>
                </div>
              </form>
            </div>
          </article>
        <?php endforeach; ?>
      </section></section>
      <?php endforeach; ?>
    <?php elseif ($view === 'cart'): ?>
      <section class="page-heading"><span class="overline">RESERVATION CART</span><h2>Review your selected items</h2></section><section class="panel section-card"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="update_cart"><div class="cart-list"><?php if (!$cartRows): ?><p class="empty-state">Your cart is empty. <a href="student?view=shop">Browse products</a>.</p><?php endif; ?><?php foreach ($cartRows as $row): ?><article><div><strong><?= h($row['name']) ?></strong><small><?= h($row['size'] ?: 'Standard') ?></small></div><div class="cart-quantity-control"><button type="submit" name="decrease_variant_id" value="<?= (int) $row['id'] ?>" class="quantity-decrease<?= (int) $row['quantity'] <= 1 ? ' is-hidden' : '' ?>" aria-label="Decrease <?= h($row['name']) ?> quantity" title="Decrease quantity" <?= (int) $row['quantity'] <= 1 ? 'disabled aria-hidden="true" tabindex="-1"' : '' ?>><i class="bx bx-minus"></i></button><span aria-label="Quantity: <?= (int) $row['quantity'] ?>"><?= (int) $row['quantity'] ?></span><button type="submit" name="increase_variant_id" value="<?= (int) $row['id'] ?>" aria-label="Add one more <?= h($row['name']) ?>" title="Increase quantity" <?= (int) $row['quantity'] >= 5 ? 'disabled' : '' ?>><i class="bx bx-plus"></i></button></div><b>&#8369;<?= number_format($row['price'] * $row['quantity'], 2) ?></b><button type="submit" name="remove_variant_id" value="<?= (int) $row['id'] ?>" class="remove-cart-button" formnovalidate data-remove-item data-item-name="<?= h($row['name'] . ' — ' . ($row['size'] ?: 'Standard')) ?>"><i class="bx bx-trash"></i> Remove</button></article><?php endforeach; ?></div><?php if ($cartRows): ?><div class="cart-total"><strong>Total: &#8369;<?= number_format($cartTotal, 2) ?></strong><div><a class="primary-button" href="student?view=checkout">Proceed to checkout</a></div></div><?php endif; ?></form></section>
      <div class="cart-confirm-modal" data-remove-modal hidden>
        <section class="cart-confirm-card" role="alertdialog" aria-modal="true" aria-labelledby="removeTitle" aria-describedby="removeMessage">
          <div class="cart-confirm-icon"><i class="bx bx-trash"></i></div>
          <span class="overline">REMOVE CART ITEM</span>
          <h2 id="removeTitle">Remove this item?</h2>
          <p id="removeMessage">This item will be removed from your reservation cart.</p>
          <strong data-remove-name></strong>
          <div class="cart-confirm-actions"><button type="button" class="secondary-button" data-remove-cancel>Keep item</button><button type="button" class="confirm-remove-button" data-remove-confirm><i class="bx bx-trash"></i> Remove item</button></div>
        </section>
      </div>
    <?php elseif ($view === 'checkout'): ?>
      <section class="page-heading"><span class="overline">CHECKOUT</span><h2>Complete your reservation</h2><p>Choose a preferred payment method. Payment is handled when your order is claimed; no online payment is processed here.</p></section><div class="checkout-layout"><form method="post" class="panel checkout-form"><?= csrf_field() ?><input type="hidden" name="action" value="reserve"><label>Student name</label><input value="<?= h($fullName) ?>" readonly><label>Student ID</label><input value="<?= h($user['student_id']) ?>" readonly><label>School year</label><input value="<?= h($schoolYearDisplay((string)($activeSchoolYear['label'] ?? 'Not set'))) ?>" readonly><label for="claimDate">Preferred claiming date</label><input id="claimDate" type="date" name="preferred_claim_date" min="<?= date('Y-m-d') ?>" value="<?= h((string)($_POST['preferred_claim_date'] ?? '')) ?>" required><label for="paymentMethod">Preferred payment method</label><select id="paymentMethod" name="payment_method" required><option value="">Choose a method</option><option value="cash">Cash</option><option value="online">Online payment</option><option value="e-wallet">E-wallet</option></select><p class="checkout-payment-note">This records your preference only. The store does not process online or e-wallet payments through this page.</p><label for="notes">Notes</label><textarea id="notes" name="notes" maxlength="500" placeholder="Optional order notes"><?= h((string)($_POST['notes'] ?? '')) ?></textarea><label class="terms-accept"><input type="checkbox" name="terms_accepted" value="1" required><span>I agree to the <strong>Terms and Conditions</strong>: this is a reservation, payment is due at claiming, and I will present my student ID and voucher when picking up the order.</span></label><button class="checkout-button" <?= !$cartRows ? 'disabled' : '' ?>>Place reservation</button></form><aside class="panel summary-card"><h2>Order summary</h2><?php foreach ($cartRows as $row): ?><p><?= h($row['name']) ?> x <?= (int) $row['quantity'] ?> <b>&#8369;<?= number_format($row['price'] * $row['quantity'], 2) ?></b></p><?php endforeach; ?><hr><strong>Total: &#8369;<?= number_format($cartTotal, 2) ?></strong></aside></div>
    <?php elseif ($view === 'history'): ?>
      <section class="page-heading"><span class="overline">PRODUCT RECORDS</span><h2>My Products</h2></section><section class="panel section-card"><div class="table-wrap"><table><thead><tr><th>Voucher</th><th>School year</th><th>Date</th><th>Items</th><th>Total</th><th>Status</th><th>Action</th></tr></thead><tbody><?php if (!$reservations): ?><tr><td colspan="7" class="empty-state">No products yet.</td></tr><?php endif; ?><?php foreach ($reservations as $reservation): ?><tr><td><a href="student?view=voucher&amp;code=<?= urlencode($reservation['reservation_code']) ?>"><strong><?= h($reservation['reservation_code']) ?></strong></a></td><td><?= h($schoolYearDisplay((string)($reservation['school_year'] ?? 'Not set'))) ?></td><td><?= h(date('M d, Y', strtotime($reservation['created_at']))) ?></td><td><?= h($reservation['items'] ?: 'No item details') ?></td><td>&#8369;<?= number_format((float) $reservation['total_amount'], 2) ?></td><td><span class="status <?= h($reservation['status']) ?>"><?= h(ucwords($reservation['status'])) ?></span></td><td><?php if ($reservation['status'] === 'pending'): ?><button type="button" class="student-cancel-open" data-cancel-open data-reservation-id="<?= (int) $reservation['id'] ?>" data-reservation-code="<?= h($reservation['reservation_code']) ?>"><i class="bx bx-x-circle"></i> Cancel</button><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
      <div class="cart-confirm-modal student-cancel-modal" data-student-cancel-modal hidden><section class="cart-confirm-card student-cancel-card" role="dialog" aria-modal="true" aria-labelledby="studentCancelTitle"><div class="cart-confirm-icon"><i class="bx bx-x-circle"></i></div><span class="overline">CANCEL RESERVATION</span><h2 id="studentCancelTitle">Cancel this order?</h2><p data-cancel-code></p><form method="post" data-student-cancel-form><?= csrf_field() ?><input type="hidden" name="action" value="cancel_reservation"><input type="hidden" name="reservation_id" value=""><label>Reason for cancellation<textarea name="cancellation_reason" rows="3" minlength="3" maxlength="500" required placeholder="Why are you cancelling?"></textarea></label><label>Confirm with your student password<input type="password" name="confirm_password" autocomplete="current-password" required placeholder="Your password"></label><div class="cart-confirm-actions"><button type="button" class="secondary-button" data-cancel-close>Keep reservation</button><button type="submit" class="confirm-remove-button"><i class="bx bx-x-circle"></i> Cancel order</button></div></form></section></div>
    <?php else: ?>
        <?php if (!$voucher): ?><section class="panel section-card empty-state">Voucher not found.</section><?php else: ?><section class="voucher panel"><div class="voucher-head"><span class="mini-seal"><img class="site-logo" src="assets/images/cscqc-estore-logo.png" alt="CSCQC E-Store"></span><div><span class="overline">DIGITAL ORDER RESERVATION VOUCHER</span><h2>CSCQC E-Store</h2></div><button type="button" class="secondary-button no-print" onclick="window.print()">Print voucher</button></div><div class="voucher-code"><?= h($voucher['reservation_code']) ?></div><dl><div><dt>Pre-order ID</dt><dd><?= h($voucher['reservation_code']) ?></dd></div><div><dt>Student</dt><dd><?= h($fullName) ?></dd></div><div><dt>Student ID</dt><dd><?= h($user['student_id']) ?></dd></div><div><dt>School year</dt><dd><?= h((string)($voucher['school_year'] ?? '—')) ?></dd></div><div><dt>Created</dt><dd><?= h(date('M d, Y g:i A', strtotime($voucher['created_at']))) ?></dd></div><div><dt>Claiming date</dt><dd><?= h(date('M d, Y', strtotime($voucher['preferred_claim_date']))) ?></dd></div><div><dt>Preferred payment</dt><dd><?= h(ucwords(str_replace('-', ' ', (string)($voucher['payment_method'] ?? 'cash')))) ?></dd></div><div><dt>Status</dt><dd><?= h(ucwords($voucher['status'])) ?></dd></div></dl><h3>Reserved items</h3><ul><?php foreach (explode('||', (string) $voucher['items']) as $item): ?><li><?= h($item) ?></li><?php endforeach; ?></ul><?php if (!empty($voucher['notes'])): ?><p><strong>Order notes:</strong> <?= h($voucher['notes']) ?></p><?php endif; ?><?php if (!empty($voucher['cancellation_reason'])): ?><p><strong>Cancellation reason:</strong> <?= h($voucher['cancellation_reason']) ?></p><?php endif; ?><div class="voucher-total">Total payable on campus: <strong>&#8369;<?= number_format((float) $voucher['total_amount'], 2) ?></strong></div><p>Present this voucher and your CSCQC student ID when claiming your order.</p></section><?php endif; ?>
    <?php endif; ?>

    <div class="product-zoom-modal" data-product-zoom-modal hidden>
      <section class="product-zoom-card" role="dialog" aria-modal="true" aria-labelledby="productZoomTitle">
        <header><div><span class="overline">PRODUCT PREVIEW</span><h2 id="productZoomTitle" data-product-zoom-title>Product image</h2></div><button type="button" class="product-zoom-close" data-product-zoom-close aria-label="Close product preview"><i class="bx bx-x"></i></button></header>
        <div class="product-zoom-stage"><img data-product-zoom-image alt=""></div>
        <div class="product-zoom-controls" aria-label="Image zoom controls"><button type="button" data-zoom-out aria-label="Zoom out"><i class="bx bx-minus"></i></button><button type="button" data-zoom-reset>100%</button><button type="button" data-zoom-in aria-label="Zoom in"><i class="bx bx-plus"></i></button></div>
      </section>
    </div>

    <div class="cart-confirm-modal logout-confirm-modal" data-logout-modal hidden>
      <section class="cart-confirm-card" role="alertdialog" aria-modal="true" aria-labelledby="logoutTitle" aria-describedby="logoutMessage">
        <div class="cart-confirm-icon logout-confirm-icon"><i class="bx bx-log-out"></i></div>
        <span class="overline">SECURE SIGN OUT</span>
        <h2 id="logoutTitle">Log out of your account?</h2>
        <p id="logoutMessage">You will need to enter your student ID and password to access the e-Store again.</p>
        <div class="cart-confirm-actions"><button type="button" class="secondary-button" data-logout-cancel>Stay logged in</button><button type="button" class="confirm-logout-button" data-logout-confirm><i class="bx bx-log-out"></i> Log out</button></div>
      </section>
    </div>

  </main>
</div><script src="assets/front.js?v=<?= (int) filemtime(__DIR__ . '/assets/front.js') ?>"></script></body></html>
