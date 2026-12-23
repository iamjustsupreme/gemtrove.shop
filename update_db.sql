-- Subscription tables for enforced billing
CREATE TABLE IF NOT EXISTS `shop_subscriptions` (
    `subscription_id` INT AUTO_INCREMENT PRIMARY KEY,
    `shop_id` INT NOT NULL,
    `plan_id` INT NOT NULL,
    `status` ENUM('active', 'past_due', 'canceled') NOT NULL DEFAULT 'active',
    `gateway` ENUM('paystack', 'stripe') NULL,
    `gateway_subscription_id` VARCHAR(255) NULL,
    `current_period_start` DATETIME NULL,
    `current_period_end` DATETIME NULL,
    `cancel_at_period_end` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `installment_payments` (
    `installment_id` INT AUTO_INCREMENT PRIMARY KEY,
    `shop_id` INT NOT NULL,
    `amount_paid` DECIMAL(10,2) NOT NULL,
    `payment_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `gateway_ref` VARCHAR(255) NULL,
    `month_year` VARCHAR(7) NOT NULL COMMENT 'Format YYYY-MM',
    FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- OTP for buyer auth
CREATE TABLE IF NOT EXISTS `buyer_otps` (
    `otp_id` INT AUTO_INCREMENT PRIMARY KEY,
    `email` VARCHAR(255) NOT NULL,
    `otp_code` VARCHAR(6) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `is_used` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom themes
CREATE TABLE IF NOT EXISTS `custom_themes` (
    `theme_id` INT AUTO_INCREMENT PRIMARY KEY,
    `shop_id` INT NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `file_path` VARCHAR(255) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Disputes
CREATE TABLE IF NOT EXISTS `order_disputes` (
    `dispute_id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_id` INT NOT NULL,
    `service_order_id` INT NULL,
    `shop_id` INT NOT NULL,
    `buyer_email` VARCHAR(255) NOT NULL,
    `reason` TEXT NOT NULL,
    `status` ENUM('open', 'resolved_buyer', 'resolved_seller') NOT NULL DEFAULT 'open',
    `admin_notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Service requirements
CREATE TABLE IF NOT EXISTS `service_requirements` (
    `req_id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `question` TEXT NOT NULL,
    `is_required` TINYINT(1) NOT NULL DEFAULT 1,
    `type` ENUM('text', 'file', 'multiple_choice') NOT NULL DEFAULT 'text',
    `options_json` JSON NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `service_requirement_answers` (
    `answer_id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_id` INT NOT NULL,
    `req_id` INT NOT NULL,
    `answer_text` TEXT NULL,
    `file_url` VARCHAR(500) NULL,
    FOREIGN KEY (`req_id`) REFERENCES `service_requirements`(`req_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Order milestones
CREATE TABLE IF NOT EXISTS `order_milestones` (
    `milestone_id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `amount` DECIMAL(10,2) NOT NULL,
    `status` ENUM('pending', 'active', 'delivered', 'approved', 'paid') NOT NULL DEFAULT 'pending',
    `due_date` DATETIME NULL,
    `deliverables_url` VARCHAR(500) NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Gig extras
CREATE TABLE IF NOT EXISTS `service_extras` (
    `extra_id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `price` DECIMAL(10,2) NOT NULL,
    `additional_days` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seller stats tracking
ALTER TABLE `shops` ADD COLUMN IF NOT EXISTS `avg_response_time_hours` INT NULL;
ALTER TABLE `shops` ADD COLUMN IF NOT EXISTS `completion_rate` DECIMAL(5,2) NULL;
ALTER TABLE `shops` ADD COLUMN IF NOT EXISTS `avg_rating` DECIMAL(3,2) NULL;

-- Subscription-related columns
ALTER TABLE `shops` ADD COLUMN IF NOT EXISTS `subscription_status` ENUM('active', 'past_due', 'canceled', 'none') NOT NULL DEFAULT 'none';
ALTER TABLE `shops` ADD COLUMN IF NOT EXISTS `subscription_expires_at` DATETIME NULL;
ALTER TABLE `shops` ADD COLUMN IF NOT EXISTS `user_country` VARCHAR(2) NULL;
ALTER TABLE `shops` ADD COLUMN IF NOT EXISTS `billing_currency` VARCHAR(3) NULL;

-- Quick response templates
CREATE TABLE IF NOT EXISTS `quick_responses` (
    `response_id` INT AUTO_INCREMENT PRIMARY KEY,
    `shop_id` INT NOT NULL,
    `title` VARCHAR(100) NOT NULL,
    `message` TEXT NOT NULL,
    FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Buyer favorites across stores  
CREATE TABLE IF NOT EXISTS `buyer_favorites` (
    `favorite_id` INT AUTO_INCREMENT PRIMARY KEY,
    `buyer_email` VARCHAR(255) NOT NULL,
    `product_id` INT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payment reminders log
CREATE TABLE IF NOT EXISTS `payment_reminders` (
    `reminder_id` INT AUTO_INCREMENT PRIMARY KEY,
    `shop_id` INT NOT NULL,
    `reminder_type` VARCHAR(50) NOT NULL,
    `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`shop_id`) REFERENCES `shops`(`shop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- New service tiers
CREATE TABLE IF NOT EXISTS `service_tiers` (
    `tier_id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `tier_name` ENUM('basic', 'standard', 'premium') NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `price` DECIMAL(10,2) NOT NULL,
    `delivery_days` INT NOT NULL,
    `revisions` INT NOT NULL,
    `features_json` JSON NULL,
    FOREIGN KEY (`product_id`) REFERENCES `products`(`product_id`) ON DELETE CASCADE,
    UNIQUE KEY `unique_product_tier` (`product_id`, `tier_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE cart_items ADD COLUMN service_extras_json LONGTEXT DEFAULT NULL;
