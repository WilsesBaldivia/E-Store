-- CSCQC E-Store database schema
-- Compatible with MariaDB 10.4+ / MySQL 8 where noted.
-- This script creates the application tables and seeds the product catalog.
-- It does not insert student accounts or a default administrator password.
-- Import it while the target database is selected. On Railway, select the
-- database named by MYSQLDATABASE (normally `railway`) before importing.

SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET time_zone = '+00:00';
SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- Users and authentication
-- -----------------------------------------------------------------------------

-- Correct structure for a new installation.
CREATE TABLE IF NOT EXISTS `users` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `student_id` varchar(30) DEFAULT NULL,
  `first_name` varchar(50) NOT NULL,
  `last_name` varchar(50) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password` varchar(255) NOT NULL COMMENT 'Store only password_hash() output',
  `academic_level` enum('elementary','college','shs','jhs') DEFAULT NULL,
  `role` enum('student','staff','admin') NOT NULL DEFAULT 'student',
  `status` enum('active','suspended') NOT NULL DEFAULT 'active',
  `last_login_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_student_id` (`student_id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_level` (`academic_level`),
  KEY `idx_users_role_status` (`role`,`status`),
  KEY `idx_users_last_login` (`role`,`last_login_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Product catalog and inventory
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `categories` (
  `id` smallint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL,
  `slug` varchar(60) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_name` (`name`),
  UNIQUE KEY `uq_categories_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `category_id` smallint unsigned NOT NULL,
  `sku` varchar(50) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` text DEFAULT NULL,
  `academic_level` enum('all','elementary','college','shs','jhs') NOT NULL DEFAULT 'all',
  `base_price` decimal(10,2) unsigned NOT NULL DEFAULT 0.00,
  `image_path` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_sku` (`sku`),
  KEY `idx_products_category` (`category_id`),
  KEY `idx_products_level_active` (`academic_level`,`is_active`),
  CONSTRAINT `fk_products_category`
    FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `products`
  MODIFY COLUMN `academic_level` enum('all','elementary','college','shs','jhs') NOT NULL DEFAULT 'all';

-- Uploaded product pictures are stored in MySQL so they remain available
-- across Railway deployments.
CREATE TABLE IF NOT EXISTS `product_media` (
  `product_id` int unsigned NOT NULL,
  `mime_type` varchar(50) NOT NULL,
  `image_data` longblob NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`product_id`),
  CONSTRAINT `fk_product_media_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_images` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int unsigned NOT NULL,
  `image_path` varchar(255) NOT NULL,
  `alt_text` varchar(180) NOT NULL,
  `sort_order` smallint unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_product_images_path` (`product_id`,`image_path`),
  KEY `idx_product_images_product_active` (`product_id`,`is_active`,`sort_order`),
  CONSTRAINT `fk_product_images_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_variants` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int unsigned NOT NULL,
  `variant_sku` varchar(60) NOT NULL,
  `size` varchar(30) DEFAULT NULL,
  `color` varchar(40) DEFAULT NULL,
  `price_override` decimal(10,2) unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_product_variants_sku` (`variant_sku`),
  KEY `idx_product_variants_product` (`product_id`),
  CONSTRAINT `fk_product_variants_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `inventory` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `variant_id` int unsigned NOT NULL,
  `stock_quantity` int unsigned NOT NULL DEFAULT 0,
  `reserved_quantity` int unsigned NOT NULL DEFAULT 0,
  `reorder_level` int unsigned NOT NULL DEFAULT 5,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inventory_variant` (`variant_id`),
  KEY `idx_inventory_stock` (`stock_quantity`,`reorder_level`),
  CONSTRAINT `fk_inventory_variant`
    FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Reservations and order history
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `school_years` (
  `id` smallint unsigned NOT NULL AUTO_INCREMENT,
  `label` varchar(9) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_school_year_label` (`label`),
  KEY `idx_school_year_active` (`is_active`,`start_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE `school_years` SET `is_active` = 0 WHERE `is_active` = 1;

INSERT INTO `school_years` (`label`,`start_date`,`end_date`,`is_active`)
SELECT CONCAT(`start_year`, '-', `start_year` + 1),
       STR_TO_DATE(CONCAT(`start_year`, '-06-01'), '%Y-%m-%d'),
       STR_TO_DATE(CONCAT(`start_year` + 1, '-05-31'), '%Y-%m-%d'),
       1
FROM (SELECT YEAR(CURDATE()) - IF(MONTH(CURDATE()) < 6, 1, 0) AS `start_year`) AS `active_school_year`
ON DUPLICATE KEY UPDATE `is_active` = 1;

CREATE TABLE IF NOT EXISTS `reservations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `reservation_code` varchar(30) NOT NULL,
  `user_id` int unsigned NOT NULL,
  `school_year_id` smallint unsigned DEFAULT NULL,
  `status` enum('pending','processing','ready','claimed','cancelled') NOT NULL DEFAULT 'pending',
  `total_amount` decimal(10,2) unsigned NOT NULL DEFAULT 0.00,
  `preferred_claim_date` date DEFAULT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `payment_method` varchar(20) NOT NULL DEFAULT 'cash',
  `terms_accepted_at` datetime DEFAULT NULL,
  `cancellation_reason` varchar(500) DEFAULT NULL,
  `cancelled_by` int unsigned DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `claimed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reservations_code` (`reservation_code`),
  KEY `idx_reservations_user` (`user_id`),
  KEY `idx_reservations_school_year` (`school_year_id`),
  KEY `idx_reservations_status_created` (`status`,`created_at`),
  CONSTRAINT `fk_reservations_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_reservations_school_year`
    FOREIGN KEY (`school_year_id`) REFERENCES `school_years` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_reservations_cancelled_by`
    FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_reservation_reads` (
  `admin_user_id` int unsigned NOT NULL,
  `reservation_id` bigint unsigned NOT NULL,
  `read_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`admin_user_id`,`reservation_id`),
  KEY `idx_admin_reservation_reads_reservation` (`reservation_id`),
  CONSTRAINT `fk_admin_reads_user`
    FOREIGN KEY (`admin_user_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_admin_reads_reservation`
    FOREIGN KEY (`reservation_id`) REFERENCES `reservations` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reservation_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `reservation_id` bigint unsigned NOT NULL,
  `variant_id` int unsigned DEFAULT NULL,
  `product_name` varchar(120) NOT NULL COMMENT 'Snapshot retained for order history',
  `variant_name` varchar(80) DEFAULT NULL COMMENT 'Size/color snapshot',
  `unit_price` decimal(10,2) unsigned NOT NULL,
  `quantity` int unsigned NOT NULL DEFAULT 1,
  `subtotal` decimal(10,2) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_reservation_items_reservation` (`reservation_id`),
  KEY `idx_reservation_items_variant` (`variant_id`),
  CONSTRAINT `fk_reservation_items_reservation`
    FOREIGN KEY (`reservation_id`) REFERENCES `reservations` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_reservation_items_variant`
    FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `student_order_notifications` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `student_id` int unsigned NOT NULL,
  `reservation_id` bigint unsigned NOT NULL,
  `status` enum('processing','ready','claimed') NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `read_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_student_order_notifications_unread` (`student_id`,`read_at`,`created_at`),
  KEY `idx_student_order_notifications_reservation` (`reservation_id`),
  CONSTRAINT `fk_student_order_notifications_user` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_student_order_notifications_reservation` FOREIGN KEY (`reservation_id`) REFERENCES `reservations` (`id`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Academic announcements
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `announcements` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(160) NOT NULL,
  `content` text NOT NULL,
  `academic_level` enum('all','elementary','college','shs','jhs') NOT NULL DEFAULT 'all',
  `announcement_type` enum('general','stock','schedule','urgent') NOT NULL DEFAULT 'general',
  `created_by` int unsigned DEFAULT NULL,
  `published_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_announcements_level_active` (`academic_level`,`is_active`,`published_at`),
  KEY `idx_announcements_created_by` (`created_by`),
  CONSTRAINT `fk_announcements_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `announcements`
  MODIFY COLUMN `academic_level` enum('all','elementary','college','shs','jhs') NOT NULL DEFAULT 'all';

-- -----------------------------------------------------------------------------
-- Inventory audit trail
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `inventory_movements` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `variant_id` int unsigned NOT NULL,
  `reservation_id` bigint unsigned DEFAULT NULL,
  `performed_by` int unsigned DEFAULT NULL,
  `movement_type` enum('stock_in','reserve','release','claim','adjustment') NOT NULL,
  `quantity_change` int NOT NULL COMMENT 'Positive adds stock; negative removes stock',
  `quantity_after` int unsigned NOT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_inventory_movements_variant_date` (`variant_id`,`created_at`),
  KEY `idx_inventory_movements_reservation` (`reservation_id`),
  KEY `idx_inventory_movements_staff` (`performed_by`),
  CONSTRAINT `fk_inventory_movements_variant`
    FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_inventory_movements_reservation`
    FOREIGN KEY (`reservation_id`) REFERENCES `reservations` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT `fk_inventory_movements_staff`
    FOREIGN KEY (`performed_by`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed only non-sensitive lookup data.
INSERT INTO `categories` (`name`, `slug`, `description`) VALUES
  ('Uniforms', 'uniforms', 'Official CSCQC uniforms for College, SHS, and JHS'),
  ('P.E. Uniforms', 'pe-uniforms', 'Official physical education uniforms'),
  ('Books', 'books', 'Books, modules, and other learning materials')
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `description` = VALUES(`description`);

-- Starter catalog. Replace temporary department names once the official names
-- are confirmed. See the department guides in assets/images/products/.
INSERT INTO `products`
  (`category_id`, `sku`, `name`, `description`, `academic_level`, `base_price`, `image_path`, `is_active`)
VALUES
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-ELEM-REG', 'Elementary School Uniform', 'Official Elementary daily uniform set.', 'elementary', 620.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-JHS-REG', 'JHS School Uniform', 'Official Junior High School daily uniform set.', 'jhs', 650.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-SHS-REG', 'SHS School Uniform', 'Official Senior High School daily uniform set.', 'shs', 1200.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-ELEM-GIRLS', 'Elementary School Uniform - Girls', 'Official Elementary school uniform for girls.', 'elementary', 620.00, 'assets/images/products/uniform-elementary.jpg', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-ELEM-BOYS', 'Elementary School Uniform - Boys', 'Official Elementary school uniform for boys.', 'elementary', 620.00, 'assets/images/products/uniform-elementary.jpg', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-JHS-GIRLS', 'Junior High School Uniform - Girls', 'Official Junior High School uniform for girls.', 'jhs', 650.00, 'assets/images/products/uniform-jhs-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-JHS-BOYS', 'Junior High School Uniform - Boys', 'Official Junior High School uniform for boys.', 'jhs', 650.00, 'assets/images/products/uniform-jhs-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-SHS-GIRLS', 'Senior High School Uniform - Girls', 'Official Senior High School uniform for girls.', 'shs', 1200.00, 'assets/images/products/uniform-shs-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-SHS-BOYS', 'Senior High School Uniform - Boys', 'Official Senior High School uniform for boys.', 'shs', 1200.00, 'assets/images/products/uniform-shs-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-COL-REG', 'College School Uniform - IT, BA, EDUC', 'Official College department daily uniform set. Replace this temporary department name.', 'college', 1100.00, 'assets/images/products/uniform-college-department-01.jpg', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-COL-02', 'College School Uniform - Criminology', 'Official College department daily uniform set. Replace this temporary department name.', 'college', 2930.00, 'assets/images/products/uniform-college-department-02-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-COL-03', 'College School Uniform - Tourism (Girls)', 'Official College department daily uniform set. Replace this temporary department name.', 'college', 1100.00, 'assets/images/products/uniform-college-department-03-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'UNI-COL-05', 'College School Uniform - Tourism (Boys)', 'Official College department daily uniform set. Replace this temporary department name.', 'college', 1100.00, 'assets/images/products/uniform-college-department-05.jpg', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'TYPEB-COL-02', 'College Type B - Tourism Management', 'College Type B polo for Tourism Management.', 'college', 500.00, 'assets/images/products/typeb-department-02-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'TYPEB-COL-03', 'College Type B - Information Technology', 'College Type B polo for Information Technology.', 'college', 500.00, 'assets/images/products/typeb-department-03-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'TYPEB-COL-06', 'College Type B - Education', 'College Type B polo for Education.', 'college', 500.00, 'assets/images/products/typeb-department-06-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'TYPEB-COL-08', 'College Type B - Criminology', 'College Type B polo for Criminology.', 'college', 500.00, 'assets/images/products/typeb-department-08-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'TYPEB-COL-09', 'College Type B - Business Administration', 'College Type B polo for Business Administration.', 'college', 500.00, 'assets/images/products/typeb-department-09-clean.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'uniforms' LIMIT 1), 'PE-COL-SET', 'College P.E. Uniform', 'Official College physical education uniform set for all College departments.', 'college', 620.00, 'assets/images/products/pe-college-all-departments.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'pe-uniforms' LIMIT 1), 'PE-KINDER-SET', 'Kinder P.E. Uniform', 'Official Kinder physical education uniform set.', 'elementary', 620.00, 'assets/images/products/pe-college-all-departments.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'pe-uniforms' LIMIT 1), 'PE-JHS-SET', 'Junior High School P.E. Uniform', 'Official Junior High School physical education uniform set.', 'jhs', 620.00, 'assets/images/products/pe-college-all-departments.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'pe-uniforms' LIMIT 1), 'PE-SHS-SET', 'Senior High School P.E. Uniform', 'Official Senior High School physical education uniform set.', 'shs', 620.00, 'assets/images/products/pe-college-all-departments.png', 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-K1-SET', 'Kinder 1 Book Set', 'Official Kinder 1 book set.', 'elementary', 2189.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-K2-SET', 'Kinder 2 Book Set', 'Official Kinder 2 book set.', 'elementary', 2189.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G01-SET', 'Grade 1 Book Set', 'Official Grade 1 book set.', 'elementary', 3765.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G02-SET', 'Grade 2 Book Set', 'Official Grade 2 book set.', 'elementary', 4015.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G03-SET', 'Grade 3 Book Set', 'Official Grade 3 book set.', 'elementary', 4765.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G04-SET', 'Grade 4 Book Set', 'Official Grade 4 book set.', 'elementary', 5265.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G05-SET', 'Grade 5 Book Set', 'Official Grade 5 book set.', 'elementary', 5292.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G06-SET', 'Grade 6 Book Set', 'Official Grade 6 book set.', 'elementary', 5292.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G07-SET', 'Grade 7 Book Set', 'Official Grade 7 book set.', 'jhs', 5691.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G08-SET', 'Grade 8 Book Set', 'Official Grade 8 book set.', 'jhs', 5691.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G09-SET', 'Grade 9 Book Set', 'Official Grade 9 book set.', 'jhs', 5768.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G10-SET', 'Grade 10 Book Set', 'Official Grade 10 book set.', 'jhs', 5768.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G11-SET', 'Grade 11 Book Set', 'Estimated price per set, per term.', 'shs', 2000.00, NULL, 1),
  ((SELECT `id` FROM `categories` WHERE `slug` = 'books' LIMIT 1), 'BK-G12-SET', 'Grade 12 Book Set', 'Estimated price per set, per term.', 'shs', 2000.00, NULL, 1)
ON DUPLICATE KEY UPDATE
  `category_id` = VALUES(`category_id`),
  `name` = VALUES(`name`),
  `description` = VALUES(`description`),
  `academic_level` = VALUES(`academic_level`),
  `base_price` = VALUES(`base_price`),
  `image_path` = COALESCE(VALUES(`image_path`), `image_path`),
  `is_active` = 1;

-- Student-edition book covers only. Exact duplicates, teacher guides,
-- instructional-resource copies, and evaluation/not-for-sale copies are omitted.
INSERT INTO `product_images` (`product_id`, `image_path`, `alt_text`, `sort_order`, `is_active`) VALUES
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-K1-SET' LIMIT 1), 'assets/images/products/books/k1-mathematics.jpg', 'Kinder 1 Mathematics book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-K1-SET' LIMIT 1), 'assets/images/products/books/k1-as-jesus-did.jpg', 'Kinder 1 As Jesus Did book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-K1-SET' LIMIT 1), 'assets/images/products/books/k1-creative-expressions-arts.jpg', 'Kinder 1 Creative Expressions Arts book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-K2-SET' LIMIT 1), 'assets/images/products/books/k2-early-beginnings-science.jpg', 'Kinder 2 Early Beginnings Science book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-K2-SET' LIMIT 1), 'assets/images/products/books/k2-start-smart-mapeh.jpg', 'Kinder 2 Start Smart with MAPEH book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-K2-SET' LIMIT 1), 'assets/images/products/books/k2-start-smart-writing.jpg', 'Kinder 2 Start Smart with Writing book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-K2-SET' LIMIT 1), 'assets/images/products/books/k2-creative-expressions-arts.jpg', 'Kinder 2 Creative Expressions Arts book cover', 4, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G01-SET' LIMIT 1), 'assets/images/products/books/grade-01-real-life-mathematics.jpg', 'Grade 1 Real-Life Mathematics book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G02-SET' LIMIT 1), 'assets/images/products/books/grade-02-lahing-dakila.jpg', 'Grade 2 Lahing Dakila book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G02-SET' LIMIT 1), 'assets/images/products/books/grade-02-real-life-mathematics.jpg', 'Grade 2 Real-Life Mathematics book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G02-SET' LIMIT 1), 'assets/images/products/books/grade-02-dawani.jpg', 'Grade 2 Dawani book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G03-SET' LIMIT 1), 'assets/images/products/books/grade-03-lahing-dakila.jpg', 'Grade 3 Lahing Dakila book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G03-SET' LIMIT 1), 'assets/images/products/books/grade-03-real-life-mathematics.jpg', 'Grade 3 Real-Life Mathematics book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G03-SET' LIMIT 1), 'assets/images/products/books/grade-03-mapeh.jpg', 'Grade 3 MAPEH book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G04-SET' LIMIT 1), 'assets/images/products/books/grade-04-lahing-dakila.jpg', 'Grade 4 Lahing Dakila book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G04-SET' LIMIT 1), 'assets/images/products/books/grade-04-real-life-mathematics.jpg', 'Grade 4 Real-Life Mathematics book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G04-SET' LIMIT 1), 'assets/images/products/books/grade-04-hele.jpg', 'Grade 4 HELE book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G05-SET' LIMIT 1), 'assets/images/products/books/grade-05-lahing-dakila.jpg', 'Grade 5 Lahing Dakila book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G05-SET' LIMIT 1), 'assets/images/products/books/grade-05-real-life-mathematics.jpg', 'Grade 5 Real-Life Mathematics book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G05-SET' LIMIT 1), 'assets/images/products/books/grade-05-hele.jpg', 'Grade 5 HELE book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G05-SET' LIMIT 1), 'assets/images/products/books/grade-05-dawani.jpg', 'Grade 5 Dawani book cover', 4, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G06-SET' LIMIT 1), 'assets/images/products/books/grade-06-paano-magpakabuti.jpg', 'Grade 6 Paano Magpakabuti book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G06-SET' LIMIT 1), 'assets/images/products/books/grade-06-hele.jpg', 'Grade 6 HELE book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G06-SET' LIMIT 1), 'assets/images/products/books/grade-06-dawani.jpg', 'Grade 6 Dawani book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G07-SET' LIMIT 1), 'assets/images/products/books/grade-07-paano-magpakabuti.jpg', 'Grade 7 Paano Magpakabuti book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G07-SET' LIMIT 1), 'assets/images/products/books/grade-07-siglo.jpg', 'Grade 7 Siglo book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G07-SET' LIMIT 1), 'assets/images/products/books/grade-07-emath.jpg', 'Grade 7 E-Math book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G08-SET' LIMIT 1), 'assets/images/products/books/grade-08-mapeh-expedition.jpg', 'Grade 8 MAPEH Expedition book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G08-SET' LIMIT 1), 'assets/images/products/books/grade-08-siglo.jpg', 'Grade 8 Siglo book cover', 2, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G08-SET' LIMIT 1), 'assets/images/products/books/grade-08-conversations.jpg', 'Grade 8 Conversations book cover', 3, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G08-SET' LIMIT 1), 'assets/images/products/books/grade-08-talaghay.jpg', 'Grade 8 Talaghay book cover', 4, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G08-SET' LIMIT 1), 'assets/images/products/books/grade-08-emath.jpg', 'Grade 8 E-Math book cover', 5, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G09-SET' LIMIT 1), 'assets/images/products/books/grade-09-emath.jpg', 'Grade 9 E-Math book cover', 1, 1),
  ((SELECT `id` FROM `products` WHERE `sku` = 'BK-G10-SET' LIMIT 1), 'assets/images/products/books/grade-10-emath.jpg', 'Grade 10 E-Math book cover', 1, 1)
ON DUPLICATE KEY UPDATE
  `alt_text` = VALUES(`alt_text`),
  `sort_order` = VALUES(`sort_order`),
  `is_active` = 1;

-- Use the first approved student cover as each grade set's catalog image.
UPDATE `products` `p`
SET `p`.`image_path` = (
  SELECT `pi`.`image_path`
  FROM `product_images` `pi`
  WHERE `pi`.`product_id` = `p`.`id` AND `pi`.`is_active` = 1
  ORDER BY `pi`.`sort_order`, `pi`.`id`
  LIMIT 1
)
WHERE `p`.`sku` IN ('BK-K1-SET','BK-K2-SET','BK-G01-SET','BK-G02-SET','BK-G03-SET','BK-G04-SET','BK-G05-SET','BK-G06-SET','BK-G07-SET','BK-G08-SET','BK-G09-SET','BK-G10-SET');

-- These Type B photos were removed from the visible College catalog.
-- Existing rows are kept inactive so old reservation records remain valid.
UPDATE `products`
SET `is_active` = 0
WHERE `sku` IN ('TYPEB-COL', 'TYPEB-COL-04', 'TYPEB-COL-05', 'TYPEB-COL-07', 'TYPEB-COL-10');

-- The duplicate College Department 04 uniform was removed from the catalog.
UPDATE `products`
SET `is_active` = 0
WHERE `sku` = 'UNI-COL-04';

-- Replaced the old combined elementary rows with selectable Kinder P.E. and
-- separate girls/boys school-uniform products.
UPDATE `products`
SET `is_active` = 0
WHERE `sku` IN ('PE-ELEM-SET', 'UNI-ELEM-REG', 'UNI-JHS-REG', 'UNI-SHS-REG');

-- Replaced temporary subject-book placeholders with official grade-level sets.
-- Rows remain inactive so existing reservation history stays intact.
UPDATE `products`
SET `is_active` = 0
WHERE `sku` IN ('BK-GENMATH', 'BK-EARTHSCI', 'BK-LIT21', 'BK-UCSP', 'BK-PHILO');

-- Small to XL variants for regular and P.E. uniforms.
INSERT INTO `product_variants`
  (`product_id`, `variant_sku`, `size`, `color`, `price_override`, `is_active`)
SELECT `id`, CONCAT(`sku`, '-S'), 'Small', NULL, NULL, 1 FROM `products`
 WHERE `sku` IN ('UNI-ELEM-GIRLS','UNI-ELEM-BOYS','UNI-JHS-GIRLS','UNI-JHS-BOYS','UNI-SHS-GIRLS','UNI-SHS-BOYS','UNI-COL-REG','UNI-COL-02','UNI-COL-03','UNI-COL-05','TYPEB-COL-02','TYPEB-COL-03','TYPEB-COL-06','TYPEB-COL-08','TYPEB-COL-09','PE-KINDER-SET','PE-JHS-SET','PE-SHS-SET','PE-COL-SET')
UNION ALL
SELECT `id`, CONCAT(`sku`, '-M'), 'Medium', NULL, NULL, 1 FROM `products`
 WHERE `sku` IN ('UNI-ELEM-GIRLS','UNI-ELEM-BOYS','UNI-JHS-GIRLS','UNI-JHS-BOYS','UNI-SHS-GIRLS','UNI-SHS-BOYS','UNI-COL-REG','UNI-COL-02','UNI-COL-03','UNI-COL-05','TYPEB-COL-02','TYPEB-COL-03','TYPEB-COL-06','TYPEB-COL-08','TYPEB-COL-09','PE-KINDER-SET','PE-JHS-SET','PE-SHS-SET','PE-COL-SET')
UNION ALL
SELECT `id`, CONCAT(`sku`, '-L'), 'Large', NULL, NULL, 1 FROM `products`
 WHERE `sku` IN ('UNI-ELEM-GIRLS','UNI-ELEM-BOYS','UNI-JHS-GIRLS','UNI-JHS-BOYS','UNI-SHS-GIRLS','UNI-SHS-BOYS','UNI-COL-REG','UNI-COL-02','UNI-COL-03','UNI-COL-05','TYPEB-COL-02','TYPEB-COL-03','TYPEB-COL-06','TYPEB-COL-08','TYPEB-COL-09','PE-KINDER-SET','PE-JHS-SET','PE-SHS-SET','PE-COL-SET')
UNION ALL
SELECT `id`, CONCAT(`sku`, '-XL'), 'XL', NULL, NULL, 1 FROM `products`
 WHERE `sku` IN ('UNI-ELEM-GIRLS','UNI-ELEM-BOYS','UNI-JHS-GIRLS','UNI-JHS-BOYS','UNI-SHS-GIRLS','UNI-SHS-BOYS','UNI-COL-REG','UNI-COL-02','UNI-COL-03','UNI-COL-05','TYPEB-COL-02','TYPEB-COL-03','TYPEB-COL-06','TYPEB-COL-08','TYPEB-COL-09','PE-KINDER-SET','PE-JHS-SET','PE-SHS-SET','PE-COL-SET')
ON DUPLICATE KEY UPDATE
  `product_id` = VALUES(`product_id`),
  `size` = VALUES(`size`),
  `is_active` = 1;

-- Approved uniform pricing. College regular uniforms use an XL surcharge,
-- while Criminology, SHS, and Type B use one price for every size.
UPDATE `products`
SET `base_price` = CASE
  WHEN `sku` LIKE 'TYPEB-COL%' THEN 500.00
  WHEN `sku` = 'UNI-COL-02' THEN 2930.00
  WHEN `sku` = 'UNI-SHS-REG' THEN 1200.00
  ELSE 1100.00
END
WHERE `sku` LIKE 'TYPEB-COL%'
   OR `sku` LIKE 'UNI-COL-%'
   OR `sku` = 'UNI-SHS-REG';

UPDATE `product_variants` `pv`
JOIN `products` `p` ON `p`.`id` = `pv`.`product_id`
SET `pv`.`price_override` = CASE WHEN `pv`.`size` = 'XL' THEN 1200.00 ELSE NULL END
WHERE `p`.`sku` LIKE 'UNI-COL-%' AND `p`.`sku` <> 'UNI-COL-02';

UPDATE `product_variants` `pv`
JOIN `products` `p` ON `p`.`id` = `pv`.`product_id`
SET `pv`.`price_override` = NULL
WHERE `p`.`sku` = 'UNI-COL-02'
   OR `p`.`sku` = 'UNI-SHS-REG'
   OR `p`.`sku` LIKE 'TYPEB-COL%';

-- Books use a single standard variant until edition-specific variants are needed.
INSERT INTO `product_variants`
  (`product_id`, `variant_sku`, `size`, `color`, `price_override`, `is_active`)
SELECT `id`, CONCAT(`sku`, '-STD'), 'Standard', NULL, NULL, 1 FROM `products`
 WHERE `sku` IN ('BK-K1-SET','BK-K2-SET','BK-G01-SET','BK-G02-SET','BK-G03-SET','BK-G04-SET','BK-G05-SET','BK-G06-SET','BK-G07-SET','BK-G08-SET','BK-G09-SET','BK-G10-SET','BK-G11-SET','BK-G12-SET')
ON DUPLICATE KEY UPDATE
  `product_id` = VALUES(`product_id`),
  `size` = VALUES(`size`),
  `is_active` = 1;

-- Initial stock is created once. Re-imports keep administrator stock changes.
INSERT INTO `inventory` (`variant_id`, `stock_quantity`, `reserved_quantity`, `reorder_level`)
SELECT `pv`.`id`, 20, 0, 5
FROM `product_variants` `pv`
JOIN `products` `p` ON `p`.`id` = `pv`.`product_id`
WHERE `p`.`sku` IN (
  'UNI-ELEM-GIRLS','UNI-ELEM-BOYS','UNI-JHS-GIRLS','UNI-JHS-BOYS','UNI-SHS-GIRLS','UNI-SHS-BOYS','UNI-COL-REG','UNI-COL-02','UNI-COL-03','UNI-COL-05',
  'TYPEB-COL-02','TYPEB-COL-03','TYPEB-COL-06','TYPEB-COL-08','TYPEB-COL-09',
  'PE-KINDER-SET','PE-JHS-SET','PE-SHS-SET','PE-COL-SET',
  'BK-K1-SET','BK-K2-SET','BK-G01-SET','BK-G02-SET','BK-G03-SET','BK-G04-SET','BK-G05-SET','BK-G06-SET',
  'BK-G07-SET','BK-G08-SET','BK-G09-SET','BK-G10-SET','BK-G11-SET','BK-G12-SET'
)
ON DUPLICATE KEY UPDATE
  `reorder_level` = VALUES(`reorder_level`);

COMMIT;
