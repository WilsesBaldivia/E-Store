<?php
declare(strict_types=1);

function db(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    // Prefer the application variables used in Railway. The MYSQL* fallbacks
    // also let the app connect when Railway's MySQL variables are attached
    // directly to this service.
    $host = getenv('DB_HOST') ?: (getenv('MYSQLHOST') ?: '127.0.0.1');
    $port = getenv('DB_PORT') ?: (getenv('MYSQLPORT') ?: '3306');
    $name = getenv('DB_NAME') ?: (getenv('MYSQLDATABASE') ?: 'e_storedb');
    $user = getenv('DB_USER') ?: (getenv('MYSQLUSER') ?: 'root');
    $password = getenv('DB_PASSWORD');
    if ($password === false) {
        $password = getenv('MYSQLPASSWORD');
    }
    $password = $password === false ? '' : $password;

    try {
        $connection = new PDO(
            "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 10,
            ]
        );
    } catch (PDOException $exception) {
        error_log('CSCQC database connection failed: ' . $exception->getMessage());
        throw new RuntimeException('The database is temporarily unavailable.');
    }

    return $connection;
}

function ensure_product_media_table(): void
{
    static $ready = false;
    if ($ready) return;

    db()->exec(
        "CREATE TABLE IF NOT EXISTS product_media (
            product_id int unsigned NOT NULL,
            mime_type varchar(50) NOT NULL,
            image_data longblob NOT NULL,
            created_at timestamp NOT NULL DEFAULT current_timestamp(),
            updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            PRIMARY KEY (product_id),
            CONSTRAINT fk_product_media_product
              FOREIGN KEY (product_id) REFERENCES products (id)
              ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

function ensure_user_activity_tracking(): void
{
    static $ready = false;
    if ($ready) return;

    $pdo = db();
    $column = $pdo->query("SHOW COLUMNS FROM users LIKE 'last_login_at'")->fetch();
    $addedColumn = false;
    if (!$column) {
        try {
            $pdo->exec('ALTER TABLE users ADD COLUMN last_login_at timestamp NULL DEFAULT NULL AFTER status');
            $addedColumn = true;
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1060) throw $exception;
        }
    }
    $index = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_last_login'")->fetch();
    if (!$index) {
        try {
            $pdo->exec('ALTER TABLE users ADD KEY idx_users_last_login (role, last_login_at)');
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1061) throw $exception;
        }
    }
    if ($addedColumn) {
        // Existing accounts get a fresh six-month window when tracking is introduced.
        $pdo->exec("UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE role = 'student'");
    }
    $ready = true;
}

function ensure_school_year_tracking(): void
{
    static $ready = false;
    if ($ready) return;

    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS school_years (
            id smallint unsigned NOT NULL AUTO_INCREMENT,
            label varchar(9) NOT NULL,
            start_date date NOT NULL,
            end_date date NOT NULL,
            is_active tinyint(1) NOT NULL DEFAULT 0,
            created_at timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (id),
            UNIQUE KEY uq_school_year_label (label),
            KEY idx_school_year_active (is_active, start_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $reservationColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM reservations')->fetchAll() as $column) {
        $reservationColumns[$column['Field']] = true;
    }
    $columnsToAdd = [
        'school_year_id' => 'ALTER TABLE reservations ADD COLUMN school_year_id smallint unsigned NULL AFTER user_id',
        'payment_method' => "ALTER TABLE reservations ADD COLUMN payment_method varchar(20) NOT NULL DEFAULT 'cash' AFTER notes",
        'terms_accepted_at' => 'ALTER TABLE reservations ADD COLUMN terms_accepted_at datetime NULL AFTER payment_method',
        'cancellation_reason' => 'ALTER TABLE reservations ADD COLUMN cancellation_reason varchar(500) NULL AFTER notes',
        'cancelled_by' => 'ALTER TABLE reservations ADD COLUMN cancelled_by int unsigned NULL AFTER cancellation_reason',
        'cancelled_at' => 'ALTER TABLE reservations ADD COLUMN cancelled_at datetime NULL AFTER cancelled_by',
    ];
    foreach ($columnsToAdd as $columnName => $sql) {
        if (isset($reservationColumns[$columnName])) continue;
        try {
            $pdo->exec($sql);
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1060) throw $exception;
        }
    }

    $dateRange = $pdo->query('SELECT MIN(DATE(created_at)) first_date, MAX(DATE(created_at)) last_date FROM reservations')->fetch();
    $dateNow = new DateTimeImmutable('today');
    $currentStartYear = (int) $dateNow->format('Y') - ((int) $dateNow->format('n') < 6 ? 1 : 0);
    $firstYear = $dateRange['first_date'] ? (int) substr((string) $dateRange['first_date'], 0, 4) - 1 : $currentStartYear;
    $lastYear = $dateRange['last_date'] ? (int) substr((string) $dateRange['last_date'], 0, 4) : $currentStartYear;
    $firstYear = max($currentStartYear - 50, min($firstYear, $currentStartYear));
    $lastYear = min($currentStartYear + 1, max($lastYear, $currentStartYear));
    $pdo->exec('UPDATE school_years SET is_active = 0 WHERE is_active = 1');
    $insertYear = $pdo->prepare(
        'INSERT INTO school_years (label,start_date,end_date,is_active)
         VALUES (:label,:start_date,:end_date,:active)
         ON DUPLICATE KEY UPDATE start_date=VALUES(start_date),end_date=VALUES(end_date),is_active=VALUES(is_active)'
    );
    for ($year = $firstYear; $year <= $lastYear; $year++) {
        $insertYear->execute([
            'label' => $year . '-' . ($year + 1),
            'start_date' => sprintf('%04d-06-01', $year),
            'end_date' => sprintf('%04d-05-31', $year + 1),
            'active' => $year === $currentStartYear ? 1 : 0,
        ]);
    }
    $pdo->prepare(
        "UPDATE reservations r JOIN school_years sy
           ON sy.label = CONCAT(
               CASE WHEN MONTH(r.created_at) >= 6 THEN YEAR(r.created_at) ELSE YEAR(r.created_at)-1 END,
               '-',
               CASE WHEN MONTH(r.created_at) >= 6 THEN YEAR(r.created_at)+1 ELSE YEAR(r.created_at) END
           )
         SET r.school_year_id = sy.id WHERE r.school_year_id IS NULL"
    )->execute();

    $schoolYearIndex = $pdo->query("SHOW INDEX FROM reservations WHERE Key_name = 'idx_reservations_school_year'")->fetch();
    if (!$schoolYearIndex) {
        try {
            $pdo->exec('ALTER TABLE reservations ADD KEY idx_reservations_school_year (school_year_id)');
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1061) throw $exception;
        }
    }
    $schoolYearConstraint = $pdo->query("SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'reservations' AND CONSTRAINT_NAME = 'fk_reservations_school_year'")->fetchColumn();
    if (!$schoolYearConstraint) {
        $pdo->exec('ALTER TABLE reservations ADD CONSTRAINT fk_reservations_school_year FOREIGN KEY (school_year_id) REFERENCES school_years(id) ON UPDATE CASCADE ON DELETE RESTRICT');
    }
    $cancelledByConstraint = $pdo->query("SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'reservations' AND CONSTRAINT_NAME = 'fk_reservations_cancelled_by'")->fetchColumn();
    if (!$cancelledByConstraint) {
        $pdo->exec('ALTER TABLE reservations ADD CONSTRAINT fk_reservations_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL');
    }
    $ready = true;
}

function ensure_admin_reservation_reads(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    $tableExists = $pdo->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_reservation_reads'");
    $tableExists->execute();
    $isNewTable = !$tableExists->fetchColumn();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS admin_reservation_reads (
            admin_user_id int unsigned NOT NULL,
            reservation_id bigint unsigned NOT NULL,
            read_at timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (admin_user_id, reservation_id),
            KEY idx_admin_reservation_reads_reservation (reservation_id),
            CONSTRAINT fk_admin_reads_user FOREIGN KEY (admin_user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE,
            CONSTRAINT fk_admin_reads_reservation FOREIGN KEY (reservation_id) REFERENCES reservations(id) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    if ($isNewTable) {
        $pdo->exec(
            "INSERT IGNORE INTO admin_reservation_reads (admin_user_id, reservation_id)
             SELECT u.id, r.id FROM users u CROSS JOIN reservations r WHERE u.role IN ('admin','staff')"
        );
    }
    $ready = true;
}

function ensure_student_order_notifications(): void
{
    static $ready = false;
    if ($ready) return;
    db()->exec(
        "CREATE TABLE IF NOT EXISTS student_order_notifications (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            student_id int unsigned NOT NULL,
            reservation_id bigint unsigned NOT NULL,
            status enum('processing','ready','claimed') NOT NULL,
            created_at timestamp NOT NULL DEFAULT current_timestamp(),
            read_at timestamp NULL DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_student_order_notifications_unread (student_id, read_at, created_at),
            KEY idx_student_order_notifications_reservation (reservation_id),
            CONSTRAINT fk_student_order_notifications_user FOREIGN KEY (student_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE,
            CONSTRAINT fk_student_order_notifications_reservation FOREIGN KEY (reservation_id) REFERENCES reservations(id) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

function ensure_student_catalog_choices(): void
{
    static $ready = false;
    if ($ready) return;

    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS app_migrations (
            migration_key varchar(100) NOT NULL,
            applied_at timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (migration_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $migrationKey = 'student_catalog_gender_and_pe_levels_v1';
    $check = $pdo->prepare('SELECT 1 FROM app_migrations WHERE migration_key = :migration_key');
    $check->execute(['migration_key' => $migrationKey]);
    if ($check->fetchColumn()) {
        $ready = true;
        return;
    }

    $products = [
        ['pe-uniforms', 'PE-KINDER-SET', 'Kinder P.E. Uniform', 'Official Kinder physical education uniform set.', 'elementary', 620.00, 'assets/images/products/pe-college-all-departments.png'],
        ['pe-uniforms', 'PE-JHS-SET', 'Junior High School P.E. Uniform', 'Official Junior High School physical education uniform set.', 'jhs', 620.00, 'assets/images/products/pe-college-all-departments.png'],
        ['pe-uniforms', 'PE-SHS-SET', 'Senior High School P.E. Uniform', 'Official Senior High School physical education uniform set.', 'shs', 620.00, 'assets/images/products/pe-college-all-departments.png'],
        ['uniforms', 'UNI-ELEM-GIRLS', 'Elementary School Uniform - Girls', 'Official Elementary school uniform for girls.', 'elementary', 620.00, 'assets/images/products/uniform-elementary.jpg'],
        ['uniforms', 'UNI-ELEM-BOYS', 'Elementary School Uniform - Boys', 'Official Elementary school uniform for boys.', 'elementary', 620.00, 'assets/images/products/uniform-elementary.jpg'],
        ['uniforms', 'UNI-JHS-GIRLS', 'Junior High School Uniform - Girls', 'Official Junior High School uniform for girls.', 'jhs', 650.00, 'assets/images/products/uniform-jhs-clean.png'],
        ['uniforms', 'UNI-JHS-BOYS', 'Junior High School Uniform - Boys', 'Official Junior High School uniform for boys.', 'jhs', 650.00, 'assets/images/products/uniform-jhs-clean.png'],
        ['uniforms', 'UNI-SHS-GIRLS', 'Senior High School Uniform - Girls', 'Official Senior High School uniform for girls.', 'shs', 1200.00, 'assets/images/products/uniform-shs-clean.png'],
        ['uniforms', 'UNI-SHS-BOYS', 'Senior High School Uniform - Boys', 'Official Senior High School uniform for boys.', 'shs', 1200.00, 'assets/images/products/uniform-shs-clean.png'],
    ];

    try {
        $pdo->beginTransaction();
        $pdo->exec(
            "INSERT INTO categories (name, slug, description, is_active) VALUES
                ('Uniforms', 'uniforms', 'Official CSCQC school uniforms', 1),
                ('P.E. Uniforms', 'pe-uniforms', 'Official physical education uniforms', 1)
             ON DUPLICATE KEY UPDATE is_active = 1"
        );
        $insertProduct = $pdo->prepare(
            "INSERT INTO products (category_id, sku, name, description, academic_level, base_price, image_path, is_active)
             VALUES ((SELECT id FROM categories WHERE slug = :category_slug LIMIT 1), :sku, :name, :description, :academic_level, :base_price, :image_path, 1)
             ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), academic_level = VALUES(academic_level),
                 base_price = VALUES(base_price), image_path = COALESCE(image_path, VALUES(image_path)), is_active = 1"
        );
        foreach ($products as [$categorySlug, $sku, $name, $description, $level, $price, $imagePath]) {
            $insertProduct->execute([
                'category_slug' => $categorySlug,
                'sku' => $sku,
                'name' => $name,
                'description' => $description,
                'academic_level' => $level,
                'base_price' => $price,
                'image_path' => $imagePath,
            ]);
        }

        $pdo->exec("UPDATE products SET is_active = 0 WHERE sku IN ('UNI-ELEM-REG', 'UNI-JHS-REG', 'UNI-SHS-REG', 'PE-ELEM-SET')");

        $insertVariant = $pdo->prepare(
            "INSERT INTO product_variants (product_id, variant_sku, size, color, price_override, is_active)
             SELECT id, :variant_sku, :size, NULL, NULL, 1 FROM products WHERE sku = :product_sku
             ON DUPLICATE KEY UPDATE size = VALUES(size), is_active = 1"
        );
        $insertInventory = $pdo->prepare(
            "INSERT INTO inventory (variant_id, stock_quantity, reserved_quantity, reorder_level)
             SELECT id, 20, 0, 5 FROM product_variants WHERE variant_sku = :variant_sku
             ON DUPLICATE KEY UPDATE reorder_level = VALUES(reorder_level)"
        );
        foreach ($products as [, $sku]) {
            foreach (['S' => 'Small', 'M' => 'Medium', 'L' => 'Large', 'XL' => 'XL'] as $sizeCode => $size) {
                $variantSku = $sku . '-' . $sizeCode;
                $insertVariant->execute(['variant_sku' => $variantSku, 'size' => $size, 'product_sku' => $sku]);
                $insertInventory->execute(['variant_sku' => $variantSku]);
            }
        }

        $record = $pdo->prepare('INSERT INTO app_migrations (migration_key) VALUES (:migration_key)');
        $record->execute(['migration_key' => $migrationKey]);
        $pdo->commit();
        $ready = true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('CSCQC catalog choice migration failed: ' . $exception->getMessage());
    }
}
