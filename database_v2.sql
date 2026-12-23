-- ============================================================
-- Gemtrove Platform v2 — Production Database Schema & Setup
-- Consolidated multi-store eCommerce, Creator Portfolio & Freelance Platform
-- Run: mysql -u user -p gemtrove < database_v2.sql
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

-- ── 1. Users & Auth ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `users` (
  `user_id`       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `email`         VARCHAR(255) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `name`          VARCHAR(255) NOT NULL,
  `role`          ENUM('merchant','admin') DEFAULT 'merchant',
  `is_verified`   TINYINT(1) DEFAULT 0,
  `created_at`    DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auth_tokens` (
  `token_id`   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id`    INT UNSIGNED NOT NULL,
  `token`      VARCHAR(128) NOT NULL UNIQUE,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_resets` (
  `reset_id`   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `email`      VARCHAR(255) NOT NULL,
  `token`      VARCHAR(128) NOT NULL UNIQUE,
  `expires_at` DATETIME NOT NULL,
  `used`       TINYINT(1) DEFAULT 0,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `platform_admins` (
  `admin_id`         INT AUTO_INCREMENT PRIMARY KEY,
  `username`         VARCHAR(50) NOT NULL UNIQUE,
  `password_hash`    VARCHAR(255) NOT NULL,
  `email`            VARCHAR(255) NULL,
  `session_token`    VARCHAR(128) NULL,
  `token_expires_at` DATETIME NULL,
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `platform_admins` (`admin_id`, `username`, `password_hash`, `email`)
VALUES (1, 'admin', '$2y$12$cW5TkI6n9F8H1YqpJdV7ZuPbKxoLmNkI7Gsp3RqTwXhA8Ds4Jb9.e', 'admin@gemtrove.com');

-- ── 2. Buyer Users & Buyer Auth ──────────────────────────────
CREATE TABLE IF NOT EXISTS `buyer_users` (
  `buyer_id`      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `email`         VARCHAR(255) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `name`          VARCHAR(255) NOT NULL,
  `created_at`    DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `buyer_auth_tokens` (
  `token_id`   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `buyer_id`   INT UNSIGNED NOT NULL,
  `token`      VARCHAR(128) NOT NULL UNIQUE,
  `expires_at` DATETIME NOT NULL,
  FOREIGN KEY (`buyer_id`) REFERENCES `buyer_users`(`buyer_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `buyer_otps` (
  `otp_id`     INT AUTO_INCREMENT PRIMARY KEY,
  `email`      VARCHAR(255) NOT NULL,
  `otp_code`   VARCHAR(6) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `is_used`    TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 3. Shops & Subscriptions ─────────────────────────────────
CREATE TABLE IF NOT EXISTS `shops` (
  `shop_id`                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id`                 INT UNSIGNED NOT NULL,
  `name`                    VARCHAR(255) NOT NULL,
  `slug`                    VARCHAR(100) NULL,
  `description`             TEXT NULL,
  `logo_url`                TEXT NULL,
  `banner_url`              TEXT NULL,
  `mode`                    ENUM('storefront','portfolio') DEFAULT 'storefront',
  `bio`                     TEXT NULL,
  `showcase_images_json`    LONGTEXT NULL,
  `social_links_json`       LONGTEXT NULL,
  `whatsapp_phone`          VARCHAR(50) NULL,
  `currency_code`           VARCHAR(10) DEFAULT 'USD',
  `tax_rate`                DECIMAL(5,2) DEFAULT 0.00,
  `shipping_fee`            DECIMAL(10,2) DEFAULT 0.00,
  `google_analytics_id`     VARCHAR(50) NULL,
  `fb_pixel_id`             VARCHAR(50) NULL,
  `tiktok_pixel_id`         VARCHAR(50) NULL,
  `gtm_id`                  VARCHAR(50) NULL,
  `custom_domain`           VARCHAR(255) NULL,
  `simple_portfolio`        TINYINT(1) DEFAULT 0,
  `support_enabled`         TINYINT(1) DEFAULT 1,
  `available_balance`       DECIMAL(12,2) DEFAULT 0.00,
  `escrow_balance`          DECIMAL(12,2) DEFAULT 0.00,
  `is_active`               TINYINT(1) DEFAULT 1,
  `theme`                   VARCHAR(32) NOT NULL DEFAULT 'cream',
  `currency`                VARCHAR(8) NOT NULL DEFAULT 'USD',
  `primary_color`           VARCHAR(16) NOT NULL DEFAULT '#7C3AED',
  `font_family`             VARCHAR(64) NOT NULL DEFAULT 'Inter',
  `tagline`                 VARCHAR(255) NULL,
  `seo_title`               VARCHAR(255) NULL,
  `seo_description`         VARCHAR(500) NULL,
  `whatsapp_number`         VARCHAR(20) NULL,
  `featured_product_ids`    LONGTEXT NULL,
  `avg_response_time_hours` INT NULL,
  `completion_rate`         DECIMAL(5,2) NULL,
  `avg_rating`              DECIMAL(3,2) NULL,
  `subscription_status`     ENUM('active','past_due','canceled','none') NOT NULL DEFAULT 'none',
  `subscription_expires_at` DATETIME NULL,
  `user_country`            VARCHAR(2) NULL,
  `billing_currency`        VARCHAR(3) NULL,
  `created_at`              DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at`              DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `plans` (
  `plan_id`               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name`                  VARCHAR(100) NOT NULL,
  `slug`                  VARCHAR(50) NOT NULL UNIQUE,
  `price_monthly`         DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `product_limit`         INT NOT NULL DEFAULT 10,
  `custom_domain_allowed` TINYINT(1) DEFAULT 0,
  `analytics_allowed`     TINYINT(1) DEFAULT 1,
  `staff_limit`           INT DEFAULT 1,
  `commission_rate`       DECIMAL(5,2) DEFAULT 5.00,
  `features_json`         LONGTEXT NULL,
  `is_active`             TINYINT(1) DEFAULT 1,
  `created_at`            DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `plans` (`plan_id`, `name`, `slug`, `price_monthly`, `product_limit`, `custom_domain_allowed`, `analytics_allowed`, `staff_limit`, `commission_rate`, `features_json`) VALUES
(1, 'Starter Free', 'free', 0.00, 10, 0, 1, 1, 5.00, '{"whatsapp_checkout":true,"digital_products":true,"portfolio_mode":true,"service_tiers":true,"coupons":true}'),
(2, 'Pro Creator', 'pro', 19.99, 100, 1, 1, 3, 2.00, '{"whatsapp_checkout":true,"digital_products":true,"portfolio_mode":true,"service_tiers":true,"coupons":true,"pixel_tracking":true,"abandoned_cart":true,"custom_domain":true}'),
(3, 'Enterprise', 'enterprise', 49.99, 0, 1, 1, 10, 0.00, '{"whatsapp_checkout":true,"digital_products":true,"portfolio_mode":true,"service_tiers":true,"coupons":true,"pixel_tracking":true,"abandoned_cart":true,"custom_domain":true,"zero_fee":true}');

CREATE TABLE IF NOT EXISTS `shop_subscriptions` (
  `subscription_id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`         INT UNSIGNED NOT NULL,
  `plan_id`         INT UNSIGNED NOT NULL,
  `status`          ENUM('active','canceled','expired') DEFAULT 'active',
  `starts_at`       DATETIME DEFAULT CURRENT_TIMESTAMP,
  `expires_at`      DATETIME NULL,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE,
  FOREIGN KEY (`plan_id`) REFERENCES `plans`(`plan_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `installment_payments` (
  `installment_id` INT AUTO_INCREMENT PRIMARY KEY,
  `shop_id`        INT UNSIGNED NOT NULL,
  `amount_paid`    DECIMAL(10,2) NOT NULL,
  `payment_date`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `gateway_ref`    VARCHAR(255) NULL,
  `month_year`     VARCHAR(7) NOT NULL COMMENT 'Format YYYY-MM',
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_accounts` (
  `staff_id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`          INT UNSIGNED NOT NULL,
  `user_id`          INT UNSIGNED NOT NULL,
  `role`             ENUM('manager','fulfillment','support') DEFAULT 'manager',
  `permissions_json` LONGTEXT NULL,
  `status`           ENUM('active','inactive') DEFAULT 'active',
  `created_at`       DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `custom_themes` (
  `theme_id`   INT AUTO_INCREMENT PRIMARY KEY,
  `shop_id`    INT UNSIGNED NOT NULL,
  `name`       VARCHAR(100) NOT NULL,
  `file_path`  VARCHAR(255) NOT NULL,
  `is_active`  TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 4. Categories & Products ─────────────────────────────────
CREATE TABLE IF NOT EXISTS `categories` (
  `category_id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`     INT UNSIGNED NOT NULL,
  `name`        VARCHAR(100) NOT NULL,
  `parent_id`   INT UNSIGNED DEFAULT NULL,
  `icon`        VARCHAR(100) DEFAULT NULL,
  `sort_order`  INT NOT NULL DEFAULT 0,
  `slug`        VARCHAR(100) DEFAULT NULL,
  `created_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `product_id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`              INT UNSIGNED NOT NULL,
  `category_id`          INT UNSIGNED DEFAULT NULL,
  `title`                VARCHAR(255) NOT NULL,
  `description`          TEXT DEFAULT NULL,
  `price`                DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `compare_price`        DECIMAL(12,2) DEFAULT NULL,
  `stock`                INT NOT NULL DEFAULT 0,
  `sku`                  VARCHAR(100) DEFAULT NULL,
  `product_type`         ENUM('physical','digital','service') DEFAULT 'physical',
  `digital_file_url`     TEXT DEFAULT NULL,
  `digital_license_keys` LONGTEXT DEFAULT NULL,
  `service_tiers_json`   LONGTEXT DEFAULT NULL,
  `is_active`            TINYINT(1) DEFAULT 1,
  `stock_quantity`       INT DEFAULT NULL COMMENT 'NULL = unlimited',
  `low_stock_alert`      INT NOT NULL DEFAULT 5,
  `variants_json`        LONGTEXT DEFAULT NULL,
  `is_featured`          TINYINT(1) NOT NULL DEFAULT 0,
  `is_digital`           TINYINT(1) NOT NULL DEFAULT 0,
  `tags`                 VARCHAR(500) DEFAULT NULL,
  `weight_grams`         INT DEFAULT NULL,
  `view_count`           INT NOT NULL DEFAULT 0,
  `created_at`           DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at`           DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_media` (
  `media_id`   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `product_id` INT UNSIGNED NOT NULL,
  `media_type` ENUM('image','video') DEFAULT 'image',
  `media_url`  TEXT NOT NULL,
  `sort_order` INT DEFAULT 0,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `service_tiers` (
  `tier_id`       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `product_id`    INT UNSIGNED NOT NULL,
  `tier_name`     ENUM('basic','standard','premium') NOT NULL,
  `title`         VARCHAR(255) NOT NULL,
  `description`   TEXT DEFAULT NULL,
  `price`         DECIMAL(10,2) NOT NULL,
  `delivery_days` INT NOT NULL,
  `revisions`     INT NOT NULL,
  `features_json` LONGTEXT DEFAULT NULL,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `service_extras` (
  `extra_id`        INT AUTO_INCREMENT PRIMARY KEY,
  `product_id`      INT UNSIGNED NOT NULL,
  `title`           VARCHAR(255) NOT NULL,
  `description`     TEXT DEFAULT NULL,
  `price`           DECIMAL(10,2) NOT NULL,
  `additional_days` INT NOT NULL DEFAULT 0,
  `is_active`       TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `service_requirements` (
  `req_id`       INT AUTO_INCREMENT PRIMARY KEY,
  `product_id`   INT UNSIGNED NOT NULL,
  `question`     TEXT NOT NULL,
  `is_required`  TINYINT(1) NOT NULL DEFAULT 1,
  `type`         ENUM('text','file','multiple_choice') NOT NULL DEFAULT 'text',
  `options_json` LONGTEXT DEFAULT NULL,
  `sort_order`   INT NOT NULL DEFAULT 0,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bundles` (
  `bundle_id`      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`        INT UNSIGNED NOT NULL,
  `name`           VARCHAR(255) NOT NULL,
  `description`    TEXT DEFAULT NULL,
  `price`          DECIMAL(10,2) NOT NULL,
  `original_price` DECIMAL(10,2) DEFAULT NULL,
  `discount_pct`   INT DEFAULT NULL,
  `image_url`      VARCHAR(500) DEFAULT NULL,
  `share_token`    VARCHAR(64) DEFAULT NULL,
  `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
  `view_count`     INT NOT NULL DEFAULT 0,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bundle_products` (
  `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `bundle_id`  INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `quantity`   INT NOT NULL DEFAULT 1,
  FOREIGN KEY (`bundle_id`) REFERENCES `bundles`(`bundle_id`) ON DELETE CASCADE,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `coupons` (
  `coupon_id`        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`          INT UNSIGNED NOT NULL,
  `code`             VARCHAR(50) NOT NULL,
  `discount_type`    ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
  `discount_value`   DECIMAL(10,2) NOT NULL,
  `min_order_amount` DECIMAL(10,2) DEFAULT NULL,
  `usage_limit`      INT DEFAULT NULL COMMENT 'NULL = unlimited',
  `used_count`       INT NOT NULL DEFAULT 0,
  `expires_at`       DATETIME DEFAULT NULL,
  `is_active`        TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 5. Carts & Checkout ──────────────────────────────────────
CREATE TABLE IF NOT EXISTS `carts` (
  `cart_id`     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `cart_token`  VARCHAR(64) NOT NULL UNIQUE,
  `shop_id`     INT UNSIGNED NOT NULL,
  `session_key` VARCHAR(128) DEFAULT NULL,
  `is_shared`   TINYINT(1) NOT NULL DEFAULT 0,
  `share_token` VARCHAR(64) DEFAULT NULL,
  `expires_at`  DATETIME DEFAULT NULL,
  `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cart_items` (
  `item_id`      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `cart_id`      INT UNSIGNED NOT NULL,
  `product_id`   INT UNSIGNED NOT NULL,
  `quantity`     INT NOT NULL DEFAULT 1,
  `variant_json` LONGTEXT DEFAULT NULL,
  `service_tier` VARCHAR(32) DEFAULT NULL,
  `added_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`cart_id`) REFERENCES `carts`(`cart_id`) ON DELETE CASCADE,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `abandoned_carts` (
  `cart_id`        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`        INT UNSIGNED NOT NULL,
  `customer_email` VARCHAR(255) NOT NULL,
  `customer_phone` VARCHAR(50) DEFAULT NULL,
  `items_json`     LONGTEXT NOT NULL,
  `recovery_token` VARCHAR(100) NOT NULL,
  `status`         ENUM('abandoned','recovered') DEFAULT 'abandoned',
  `created_at`     DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 6. Orders & Services ─────────────────────────────────────
CREATE TABLE IF NOT EXISTS `orders` (
  `order_id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`            INT UNSIGNED NOT NULL,
  `buyer_id`           INT UNSIGNED DEFAULT NULL,
  `customer_name`      VARCHAR(255) NOT NULL,
  `customer_email`     VARCHAR(255) NOT NULL,
  `customer_phone`     VARCHAR(50) DEFAULT NULL,
  `shipping_address`   TEXT DEFAULT NULL,
  `total_amount`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `discount_amount`    DECIMAL(12,2) DEFAULT 0.00,
  `currency_code`      VARCHAR(10) DEFAULT 'USD',
  `order_status`       ENUM('pending','processing','completed','cancelled','refunded') DEFAULT 'pending',
  `fulfillment_status` ENUM('unfulfilled','fulfilled','partial') DEFAULT 'unfulfilled',
  `notes`              TEXT DEFAULT NULL,
  `bundle_id`          INT UNSIGNED DEFAULT NULL,
  `cart_id`            INT UNSIGNED DEFAULT NULL,
  `payment_gateway`    VARCHAR(20) DEFAULT NULL,
  `payment_ref`        VARCHAR(255) DEFAULT NULL,
  `payment_status`     ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid',
  `variant_json`       LONGTEXT DEFAULT NULL,
  `coupon_code`        VARCHAR(50) DEFAULT NULL,
  `service_tier`       VARCHAR(32) DEFAULT NULL,
  `review_token`       VARCHAR(64) DEFAULT NULL,
  `created_at`         DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_items` (
  `item_id`    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `order_id`   INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `title`      VARCHAR(255) NOT NULL,
  `quantity`   INT NOT NULL DEFAULT 1,
  `price`      DECIMAL(12,2) NOT NULL,
  FOREIGN KEY (`order_id`) REFERENCES `orders`(`order_id`) ON DELETE CASCADE,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `freelancer_orders` (
  `service_order_id`   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `order_id`           INT UNSIGNED NOT NULL,
  `shop_id`            INT UNSIGNED NOT NULL,
  `buyer_id`           INT UNSIGNED DEFAULT NULL,
  `service_tier`       VARCHAR(50) DEFAULT 'basic',
  `requirements_text`  TEXT DEFAULT NULL,
  `deliverables_url`   TEXT DEFAULT NULL,
  `delivery_notes`     TEXT DEFAULT NULL,
  `revision_count`     INT DEFAULT 0,
  `max_revisions`      INT DEFAULT 2,
  `status`             ENUM('pending_requirements','in_progress','delivered','revision_requested','approved','escalated','refunded') DEFAULT 'pending_requirements',
  `escrow_amount`      DECIMAL(12,2) DEFAULT 0.00,
  `created_at`         DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`order_id`) REFERENCES `orders`(`order_id`) ON DELETE CASCADE,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_milestones` (
  `milestone_id`     INT AUTO_INCREMENT PRIMARY KEY,
  `order_id`         INT UNSIGNED NOT NULL,
  `title`            VARCHAR(255) NOT NULL,
  `description`      TEXT DEFAULT NULL,
  `amount`           DECIMAL(10,2) NOT NULL,
  `status`           ENUM('pending','active','delivered','approved','paid') NOT NULL DEFAULT 'pending',
  `due_date`         DATETIME DEFAULT NULL,
  `deliverables_url` VARCHAR(500) DEFAULT NULL,
  `sort_order`       INT NOT NULL DEFAULT 0,
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`order_id`) REFERENCES `orders`(`order_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `service_requirement_answers` (
  `answer_id`   INT AUTO_INCREMENT PRIMARY KEY,
  `order_id`    INT UNSIGNED NOT NULL,
  `req_id`      INT NOT NULL,
  `answer_text` TEXT DEFAULT NULL,
  `file_url`    VARCHAR(500) DEFAULT NULL,
  FOREIGN KEY (`order_id`) REFERENCES `orders`(`order_id`) ON DELETE CASCADE,
  FOREIGN KEY (`req_id`) REFERENCES `service_requirements`(`req_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_disputes` (
  `dispute_id`       INT AUTO_INCREMENT PRIMARY KEY,
  `order_id`         INT UNSIGNED NOT NULL,
  `service_order_id` INT UNSIGNED DEFAULT NULL,
  `shop_id`          INT UNSIGNED NOT NULL,
  `buyer_email`      VARCHAR(255) NOT NULL,
  `reason`           TEXT NOT NULL,
  `status`           ENUM('open','resolved_buyer','resolved_seller') NOT NULL DEFAULT 'open',
  `admin_notes`      TEXT NULL,
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`order_id`) REFERENCES `orders`(`order_id`) ON DELETE CASCADE,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `freelancer_disputes` (
  `dispute_id`       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `service_order_id` INT UNSIGNED NOT NULL,
  `shop_id`          INT UNSIGNED NOT NULL,
  `buyer_id`         INT UNSIGNED DEFAULT NULL,
  `reason`           TEXT NOT NULL,
  `admin_resolution` TEXT DEFAULT NULL,
  `status`           ENUM('open','resolved_seller','resolved_buyer') DEFAULT 'open',
  `created_at`       DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`service_order_id`) REFERENCES `freelancer_orders`(`service_order_id`) ON DELETE CASCADE,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 7. Payments & Financials ─────────────────────────────────
CREATE TABLE IF NOT EXISTS `payment_gateways` (
  `gateway_id`     INT AUTO_INCREMENT PRIMARY KEY,
  `gateway_name`   ENUM('paystack','stripe') NOT NULL UNIQUE,
  `public_key`     TEXT DEFAULT NULL,
  `secret_key`     TEXT DEFAULT NULL,
  `webhook_secret` TEXT DEFAULT NULL,
  `is_active`      TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `payment_gateways` (`gateway_id`, `gateway_name`, `is_active`) VALUES (1, 'paystack', 0), (2, 'stripe', 0);

CREATE TABLE IF NOT EXISTS `payment_sessions` (
  `session_id`    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `order_id`      INT UNSIGNED DEFAULT NULL,
  `gateway`       ENUM('paystack','stripe') NOT NULL,
  `gateway_ref`   VARCHAR(255) NOT NULL UNIQUE,
  `amount`        DECIMAL(10,2) NOT NULL,
  `currency`      VARCHAR(8) NOT NULL,
  `status`        ENUM('pending','success','failed','refunded') NOT NULL DEFAULT 'pending',
  `metadata_json` LONGTEXT DEFAULT NULL,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completed_at`  DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_reminders` (
  `reminder_id`   INT AUTO_INCREMENT PRIMARY KEY,
  `shop_id`       INT UNSIGNED NOT NULL,
  `reminder_type` VARCHAR(50) NOT NULL,
  `sent_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `withdrawals` (
  `withdrawal_id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`       INT UNSIGNED NOT NULL,
  `amount`        DECIMAL(12,2) NOT NULL,
  `currency`      VARCHAR(10) DEFAULT 'USD',
  `payout_method` VARCHAR(50) DEFAULT 'bank_transfer',
  `payout_details` TEXT NULL,
  `status`        ENUM('pending','approved','completed','rejected') DEFAULT 'pending',
  `created_at`    DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 8. Marketing, Hire Inquiries & Communication ─────────────
CREATE TABLE IF NOT EXISTS `hire_inquiries` (
  `inquiry_id`       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`          INT UNSIGNED NOT NULL,
  `client_name`      VARCHAR(255) NOT NULL,
  `client_email`     VARCHAR(255) NOT NULL,
  `client_phone`     VARCHAR(20) DEFAULT NULL,
  `project_type`     VARCHAR(100) DEFAULT NULL,
  `description`      TEXT NOT NULL,
  `budget_min`       DECIMAL(10,2) DEFAULT NULL,
  `budget_max`       DECIMAL(10,2) DEFAULT NULL,
  `deadline`         DATE DEFAULT NULL,
  `attachments_json` LONGTEXT DEFAULT NULL,
  `status`           ENUM('new','viewed','quoted','accepted','declined','converted') NOT NULL DEFAULT 'new',
  `quoted_price`     DECIMAL(10,2) DEFAULT NULL,
  `seller_note`      TEXT DEFAULT NULL,
  `order_id`         INT UNSIGNED DEFAULT NULL,
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_threads` (
  `thread_id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`           INT UNSIGNED NOT NULL,
  `order_id`          INT UNSIGNED DEFAULT NULL,
  `inquiry_id`        INT UNSIGNED DEFAULT NULL,
  `participant_email` VARCHAR(255) NOT NULL,
  `participant_name`  VARCHAR(255) NOT NULL,
  `last_message_at`   DATETIME DEFAULT NULL,
  `seller_unread`     INT NOT NULL DEFAULT 0,
  `buyer_unread`      INT NOT NULL DEFAULT 0,
  `thread_token`      VARCHAR(64) NOT NULL UNIQUE,
  `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messages` (
  `message_id`      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `thread_id`       INT UNSIGNED NOT NULL,
  `sender_role`     ENUM('seller','buyer') NOT NULL,
  `sender_name`     VARCHAR(255) NOT NULL,
  `body`            TEXT DEFAULT NULL,
  `attachment_url`  VARCHAR(500) DEFAULT NULL,
  `attachment_name` VARCHAR(255) DEFAULT NULL,
  `attachment_type` VARCHAR(50) DEFAULT NULL,
  `is_delivery`     TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`thread_id`) REFERENCES `message_threads`(`thread_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `quick_responses` (
  `response_id` INT AUTO_INCREMENT PRIMARY KEY,
  `shop_id`     INT UNSIGNED NOT NULL,
  `title`       VARCHAR(100) NOT NULL,
  `message`     TEXT NOT NULL,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `buyer_support_tickets` (
  `ticket_id`  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`    INT UNSIGNED NOT NULL,
  `buyer_id`   INT UNSIGNED NOT NULL,
  `order_id`   INT UNSIGNED DEFAULT NULL,
  `subject`    VARCHAR(255) NOT NULL,
  `status`     ENUM('open','answered','closed') DEFAULT 'open',
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE,
  FOREIGN KEY (`buyer_id`) REFERENCES `buyer_users`(`buyer_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `support_ticket_messages` (
  `message_id`  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `ticket_id`   INT UNSIGNED NOT NULL,
  `sender_type` ENUM('buyer','seller','admin') DEFAULT 'buyer',
  `message`     TEXT NOT NULL,
  `created_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`ticket_id`) REFERENCES `buyer_support_tickets`(`ticket_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `promotion_banners` (
  `banner_id`  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`    INT UNSIGNED NOT NULL,
  `title`      VARCHAR(255) DEFAULT NULL,
  `subtitle`   VARCHAR(500) DEFAULT NULL,
  `image_url`  VARCHAR(500) DEFAULT NULL,
  `bg_color`   VARCHAR(32) NOT NULL DEFAULT '#0D0D0D',
  `text_color` VARCHAR(16) NOT NULL DEFAULT '#ffffff',
  `cta_text`   VARCHAR(100) DEFAULT NULL,
  `cta_url`    VARCHAR(500) DEFAULT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `is_active`  TINYINT(1) NOT NULL DEFAULT 1,
  `starts_at`  DATETIME DEFAULT NULL,
  `ends_at`    DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `testimonials` (
  `testimonial_id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`        INT UNSIGNED NOT NULL,
  `client_name`    VARCHAR(255) NOT NULL,
  `client_title`   VARCHAR(100) DEFAULT NULL,
  `client_photo`   VARCHAR(500) DEFAULT NULL,
  `content`        TEXT NOT NULL,
  `rating`         TINYINT(1) DEFAULT 5,
  `is_active`      TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order`     INT NOT NULL DEFAULT 0,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `portfolio_items` (
  `item_id`      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`      INT UNSIGNED NOT NULL,
  `title`        VARCHAR(255) NOT NULL,
  `description`  TEXT DEFAULT NULL,
  `category`     VARCHAR(100) DEFAULT NULL,
  `media_url`    VARCHAR(500) NOT NULL,
  `media_type`   ENUM('image','video') NOT NULL DEFAULT 'image',
  `external_url` VARCHAR(500) DEFAULT NULL,
  `tags`         VARCHAR(500) DEFAULT NULL,
  `sort_order`   INT NOT NULL DEFAULT 0,
  `is_active`    TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_reviews` (
  `review_id`      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `product_id`     INT UNSIGNED NOT NULL,
  `order_id`       INT UNSIGNED NOT NULL,
  `customer_name`  VARCHAR(255) NOT NULL,
  `customer_email` VARCHAR(255) NOT NULL,
  `rating`         TINYINT(1) NOT NULL,
  `review_text`    TEXT DEFAULT NULL,
  `seller_reply`   TEXT DEFAULT NULL,
  `is_verified`    TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `buyer_favorites` (
  `favorite_id` INT AUTO_INCREMENT PRIMARY KEY,
  `buyer_email` VARCHAR(255) NOT NULL,
  `product_id`  INT UNSIGNED NOT NULL,
  `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wishlists` (
  `wishlist_id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `buyer_id`    INT UNSIGNED NOT NULL,
  `product_id`  INT UNSIGNED NOT NULL,
  `created_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`buyer_id`) REFERENCES `buyer_users`(`buyer_id`) ON DELETE CASCADE,
  FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `analytics_events` (
  `event_id`    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`     INT UNSIGNED NOT NULL,
  `event_type`  VARCHAR(50) NOT NULL,
  `product_id`  INT UNSIGNED DEFAULT NULL,
  `session_key` VARCHAR(128) DEFAULT NULL,
  `referrer`    VARCHAR(500) DEFAULT NULL,
  `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_analytics_shop` (`shop_id`),
  INDEX `idx_analytics_date` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
  `notif_id`   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `shop_id`    INT UNSIGNED NOT NULL,
  `type`       VARCHAR(50) NOT NULL,
  `title`      VARCHAR(255) NOT NULL,
  `body`       TEXT DEFAULT NULL,
  `link`       VARCHAR(500) DEFAULT NULL,
  `is_read`    TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
