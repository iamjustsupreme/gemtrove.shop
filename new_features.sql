-- Phase 1: Marketing & Sales Enhancements
CREATE TABLE IF NOT EXISTS affiliates (
    affiliate_id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    affiliate_code VARCHAR(50) NOT NULL UNIQUE,
    commission_rate DECIMAL(5,2) DEFAULT 10.00,
    email VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS referrals (
    referral_id INT AUTO_INCREMENT PRIMARY KEY,
    affiliate_id INT NOT NULL,
    order_id INT NOT NULL,
    commission_amount DECIMAL(10,2) NOT NULL,
    status ENUM('pending', 'paid') DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS email_broadcasts (
    broadcast_id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    sent_count INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE products ADD COLUMN flash_sale_end DATETIME NULL;

CREATE TABLE IF NOT EXISTS product_upsells (
    upsell_id INT AUTO_INCREMENT PRIMARY KEY,
    parent_product_id INT NOT NULL,
    upsell_product_id INT NOT NULL,
    discount_percentage DECIMAL(5,2) DEFAULT 0.00
);

ALTER TABLE products ADD COLUMN seo_title VARCHAR(255) NULL;
ALTER TABLE products ADD COLUMN seo_description TEXT NULL;
ALTER TABLE products ADD COLUMN seo_image VARCHAR(255) NULL;

-- Phase 2: Memberships, Licensing & Digital Delivery
CREATE TABLE IF NOT EXISTS creator_tiers (
    tier_id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    benefits TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS creator_subscribers (
    subscriber_id INT AUTO_INCREMENT PRIMARY KEY,
    tier_id INT NOT NULL,
    buyer_email VARCHAR(255) NOT NULL,
    status ENUM('active', 'canceled') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS license_keys (
    key_id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    order_id INT NULL,
    license_key VARCHAR(100) NOT NULL UNIQUE,
    status ENUM('available', 'issued') DEFAULT 'available'
);

CREATE TABLE IF NOT EXISTS courses (
    course_id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS lessons (
    lesson_id INT AUTO_INCREMENT PRIMARY KEY,
    course_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    video_url VARCHAR(255) NULL,
    sort_order INT DEFAULT 0
);

CREATE TABLE IF NOT EXISTS course_progress (
    progress_id INT AUTO_INCREMENT PRIMARY KEY,
    course_id INT NOT NULL,
    lesson_id INT NOT NULL,
    buyer_email VARCHAR(255) NOT NULL,
    completed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS waitlists (
    waitlist_id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    email VARCHAR(255) NOT NULL,
    notified TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE orders ADD COLUMN tip_amount DECIMAL(10,2) DEFAULT 0.00;
ALTER TABLE reviews ADD COLUMN media_url VARCHAR(255) NULL;

-- Phase 3: Freelance Workflow & Analytics
CREATE TABLE IF NOT EXISTS kanban_columns (
    column_id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    title VARCHAR(100) NOT NULL,
    sort_order INT DEFAULT 0
);

CREATE TABLE IF NOT EXISTS kanban_cards (
    card_id INT AUTO_INCREMENT PRIMARY KEY,
    column_id INT NOT NULL,
    order_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    sort_order INT DEFAULT 0
);

ALTER TABLE freelancer_orders ADD COLUMN revisions_allowed INT DEFAULT 1;
ALTER TABLE freelancer_orders ADD COLUMN revisions_used INT DEFAULT 0;

CREATE TABLE IF NOT EXISTS analytics_events (
    event_id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    event_type VARCHAR(50) NOT NULL,
    page_url VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE product_reviews ADD COLUMN media_url VARCHAR(255) NULL;
