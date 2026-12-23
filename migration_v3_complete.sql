-- =====================================================================
-- Gemtrove v3 Complete Schema Migration (Idempotent / Safe to Re-run)
-- Covers:
--   • Missing tables from codebase audit
--   • SocialGem unified auth columns
--   • FeclesPay crypto gateway (NG sellers & freelancers only)
--   • Full Affiliate Network ($50 min payout, Net 30)
--   • Porkbun Domain Reseller & Custom Domains
--   • Notes CMS Blog + First Announcement Post
-- =====================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- 1. Platform Settings (central config controlled from Network Admin Panel)
CREATE TABLE IF NOT EXISTS `platform_settings` (
  `setting_key` VARCHAR(100) NOT NULL PRIMARY KEY,
  `setting_value` TEXT NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Missing Tables Referenced by Existing APIs
CREATE TABLE IF NOT EXISTS `order_deliverables` (
  `deliverable_id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT(10) UNSIGNED NOT NULL,
  `file_url` TEXT DEFAULT NULL,
  `license_key` VARCHAR(255) DEFAULT NULL,
  `download_count` INT(11) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`deliverable_id`),
  KEY `idx_deliv_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `appointments` (
  `appointment_id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `shop_id` INT(10) UNSIGNED NOT NULL,
  `service_id` INT(10) UNSIGNED NOT NULL,
  `order_id` INT(10) UNSIGNED DEFAULT NULL,
  `customer_name` VARCHAR(255) DEFAULT NULL,
  `customer_email` VARCHAR(255) DEFAULT NULL,
  `appointment_date` DATE NOT NULL,
  `appointment_time` VARCHAR(20) NOT NULL,
  `status` ENUM('scheduled','completed','cancelled') NOT NULL DEFAULT 'scheduled',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`appointment_id`),
  KEY `idx_appt_shop_date` (`shop_id`, `appointment_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `event_tickets` (
  `ticket_id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT(10) UNSIGNED DEFAULT NULL,
  `shop_id` INT(10) UNSIGNED NOT NULL,
  `product_id` INT(10) UNSIGNED NOT NULL,
  `buyer_email` VARCHAR(255) NOT NULL,
  `ticket_hash` VARCHAR(128) NOT NULL,
  `is_scanned` TINYINT(1) NOT NULL DEFAULT 0,
  `scanned_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`ticket_id`),
  UNIQUE KEY `uq_ticket_hash` (`ticket_hash`),
  KEY `idx_ticket_shop` (`shop_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Expand Payment Gateways to include FeclesPay
ALTER TABLE `payment_gateways`
  MODIFY COLUMN `gateway_name` ENUM('paystack','stripe','feclespay') NOT NULL;

INSERT IGNORE INTO `payment_gateways` (`gateway_name`, `public_key`, `secret_key`, `webhook_secret`, `is_active`)
VALUES
  ('paystack', '', '', '', 0),
  ('stripe', '', '', '', 0),
  ('feclespay', 'live', '', '', 0);

-- 4. SocialGem Auth Columns on users
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `socialgem_user_id` VARCHAR(64) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `username` VARCHAR(100) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `avatar_url` VARCHAR(500) DEFAULT NULL;

-- 5. Shop Enhancements (FeclesPay opt-in for NG, Portfolio Builder, Custom Domains)
ALTER TABLE `shops`
  ADD COLUMN IF NOT EXISTS `feclespay_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `crypto_payout_coin` VARCHAR(16) DEFAULT 'USDT',
  ADD COLUMN IF NOT EXISTS `crypto_payout_network` VARCHAR(32) DEFAULT 'TRON',
  ADD COLUMN IF NOT EXISTS `crypto_payout_address` VARCHAR(255) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `portfolio_theme` VARCHAR(32) NOT NULL DEFAULT 'obsidian',
  ADD COLUMN IF NOT EXISTS `portfolio_layout_json` LONGTEXT DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `custom_domain_status` ENUM('none','pending','active','failed') NOT NULL DEFAULT 'none',
  ADD COLUMN IF NOT EXISTS `custom_domain_verified_at` DATETIME DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `is_featured` TINYINT(1) NOT NULL DEFAULT 0;

-- 6. Orders Enhancements (FeclesPay underpaid tracking & affiliate code)
ALTER TABLE `orders`
  ADD COLUMN IF NOT EXISTS `affiliate_code` VARCHAR(64) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `feclespay_payment_id` VARCHAR(128) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(12,2) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `underpaid` TINYINT(1) NOT NULL DEFAULT 0;

-- 7. Full Affiliate Network Tables & Columns
ALTER TABLE `affiliates`
  ADD COLUMN IF NOT EXISTS `user_id` INT(10) UNSIGNED DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `name` VARCHAR(255) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `status` ENUM('active','paused','banned') NOT NULL DEFAULT 'active',
  ADD COLUMN IF NOT EXISTS `payout_method` ENUM('bank','paystack','crypto_usdt','paypal') NOT NULL DEFAULT 'bank',
  ADD COLUMN IF NOT EXISTS `payout_details` TEXT DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `total_clicks` INT(11) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `total_conversions` INT(11) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `total_earned` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `total_paid` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `bio` TEXT DEFAULT NULL,
  MODIFY COLUMN `shop_id` INT(11) NOT NULL DEFAULT 0;

ALTER TABLE `referrals`
  ADD COLUMN IF NOT EXISTS `product_id` INT(10) UNSIGNED DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `order_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `available_at` DATETIME DEFAULT NULL COMMENT 'Net 30 maturity date',
  ADD COLUMN IF NOT EXISTS `payout_id` INT(10) UNSIGNED DEFAULT NULL,
  MODIFY COLUMN `status` ENUM('pending','matured','paid','reversed') DEFAULT 'pending';

CREATE TABLE IF NOT EXISTS `affiliate_clicks` (
  `click_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `affiliate_id` INT(11) NOT NULL,
  `shop_id` INT(10) UNSIGNED DEFAULT NULL,
  `product_id` INT(10) UNSIGNED DEFAULT NULL,
  `referrer` VARCHAR(500) DEFAULT NULL,
  `ip_hash` VARCHAR(64) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`click_id`),
  KEY `idx_aff_clicks` (`affiliate_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `affiliate_payouts` (
  `payout_id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `affiliate_id` INT(11) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
  `payout_method` VARCHAR(50) NOT NULL,
  `payout_details` TEXT NOT NULL,
  `status` ENUM('pending','approved','paid','rejected') NOT NULL DEFAULT 'pending',
  `net_due_date` DATE NOT NULL,
  `payment_ref` VARCHAR(255) DEFAULT NULL,
  `admin_note` TEXT DEFAULT NULL,
  `requested_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `processed_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`payout_id`),
  KEY `idx_aff_payouts` (`affiliate_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Custom Domain Reseller Orders (Porkbun API v3)
CREATE TABLE IF NOT EXISTS `domain_orders` (
  `domain_order_id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `shop_id` INT(10) UNSIGNED NOT NULL,
  `user_id` INT(10) UNSIGNED DEFAULT NULL,
  `domain_name` VARCHAR(255) NOT NULL,
  `action_type` ENUM('register','connect','renew') NOT NULL DEFAULT 'register',
  `provider` VARCHAR(50) NOT NULL DEFAULT 'porkbun',
  `wholesale_price` DECIMAL(10,2) DEFAULT 0.00,
  `retail_price` DECIMAL(10,2) DEFAULT 0.00,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
  `payment_gateway` VARCHAR(32) DEFAULT NULL,
  `payment_ref` VARCHAR(255) DEFAULT NULL,
  `payment_status` ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid',
  `registration_status` ENUM('pending','active','dns_pending','failed','expired') NOT NULL DEFAULT 'pending',
  `provider_response` LONGTEXT DEFAULT NULL,
  `expires_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`domain_order_id`),
  UNIQUE KEY `uq_domain_name` (`domain_name`),
  KEY `idx_domain_shop` (`shop_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Notes Blog CMS
CREATE TABLE IF NOT EXISTS `notes_posts` (
  `post_id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(180) NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `excerpt` VARCHAR(500) DEFAULT NULL,
  `body_html` LONGTEXT NOT NULL,
  `cover_image` VARCHAR(500) DEFAULT NULL,
  `category` VARCHAR(80) NOT NULL DEFAULT 'Updates',
  `author_name` VARCHAR(120) NOT NULL DEFAULT 'Gemtrove Editorial',
  `status` ENUM('draft','published') NOT NULL DEFAULT 'draft',
  `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
  `read_time_mins` INT(11) NOT NULL DEFAULT 3,
  `view_count` INT(11) NOT NULL DEFAULT 0,
  `published_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`post_id`),
  UNIQUE KEY `uq_note_slug` (`slug`),
  KEY `idx_note_status` (`status`, `published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. FeclesPay Webhook Audit Log
CREATE TABLE IF NOT EXISTS `feclespay_events` (
  `event_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `feclespay_id` VARCHAR(128) DEFAULT NULL,
  `event_type` VARCHAR(80) NOT NULL,
  `order_id` VARCHAR(64) DEFAULT NULL,
  `is_test` TINYINT(1) NOT NULL DEFAULT 0,
  `payload_json` LONGTEXT NOT NULL,
  `processed` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`event_id`),
  KEY `idx_fp_evt` (`feclespay_id`, `event_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Default Platform Settings
INSERT IGNORE INTO `platform_settings` (`setting_key`, `setting_value`) VALUES
  ('platform_name', 'Gemtrove'),
  ('platform_url', 'https://gemtrove.shop'),
  ('platform_commission_pct', '5'),
  ('affiliate_default_commission', '10'),
  ('affiliate_min_payout_usd', '50'),
  ('affiliate_net_days', '30'),
  ('affiliate_cookie_days', '30'),
  ('feclespay_base_url', 'https://pay.fecleshost.com.ng/api/v1'),
  ('feclespay_mode', 'live'),
  ('feclespay_api_key', ''),
  ('feclespay_test_key', ''),
  ('feclespay_withdrawal_key', ''),
  ('feclespay_ng_only', '1'),
  ('porkbun_api_key', ''),
  ('porkbun_secret_key', ''),
  ('porkbun_sandbox', '1'),
  ('domain_markup_pct', '20'),
  ('domain_target_ip', '76.76.21.21'),
  ('domain_cname_target', 'cname.gemtrove.shop'),
  ('announcement_banner', ''),
  ('support_email', 'support@gemtrove.shop');

-- 12. Seed First Published Note: SocialGem x FeclesPay
INSERT IGNORE INTO `notes_posts`
  (`slug`, `title`, `excerpt`, `body_html`, `category`, `author_name`, `status`, `is_featured`, `read_time_mins`, `published_at`)
VALUES (
  'socialgem-x-feclespay-crypto-payments',
  'SocialGem x FeclesPay: Borderless Crypto Payments Come to Nigerian Creators & Freelancers',
  'Nigerian sellers and freelancers on Gemtrove can now opt in to accept 86+ cryptocurrencies at checkout with automated webhook settlement, powered by FeclesPay.',
  '<p class="lead">Today we are thrilled to announce a landmark integration between <strong>SocialGem</strong> and <strong>FeclesPay</strong> — bringing fast, borderless cryptocurrency payments directly to Nigerian creators, merchants, and freelancers on Gemtrove.</p>

<h2>Why This Matters for Nigerian Builders</h2>
<p>Getting paid globally has always been one of the hardest parts of building from Nigeria. International card declines, high conversion spreads, and multi-day clearing delays hold back incredible talent. With FeclesPay plugged directly into Gemtrove''s checkout engine, Nigerian sellers and freelancers can now receive payments in <strong>86+ cryptocurrencies</strong> — including USDT (TRON, ERC-20, BEP-20), BTC, ETH, SOL, and more — while pricing transparently in fiat.</p>

<h2>How It Works (Your Choice, Full Control)</h2>
<ul>
  <li><strong>Opt-in by default:</strong> Crypto checkout is never forced. Eligible Nigerian (<code>NG</code>) shops and freelancer portfolios can toggle FeclesPay on or off inside their dashboard settings in one click.</li>
  <li><strong>Automated, signed webhooks:</strong> Every order is confirmed server-side via HMAC-SHA256 signed webhooks from FeclesPay. No screenshots, no manual checks, no chasing receipts.</li>
  <li><strong>Built-in underpayment protection:</strong> If a buyer sends slightly less than the invoice total, Gemtrove automatically flags the order as underpaid and credits only the verified amount arrived — protecting both buyer and creator.</li>
  <li><strong>Same unified SocialGem identity:</strong> Sign in once with your SocialGem account across your storefront (<code>gemtrove.shop/@yourname</code>), your freelancer portfolio, and the Gemtrove Affiliate Network.</li>
</ul>

<h2>Getting Started</h2>
<ol>
  <li>Sign in to Gemtrove using your <strong>SocialGem</strong> account.</li>
  <li>Open your <strong>Seller Dashboard</strong> or <strong>Freelancer Studio</strong> and navigate to <em>Settings → Payments</em>.</li>
  <li>Toggle on <strong>Accept Crypto (FeclesPay)</strong> — available immediately for verified Nigerian accounts.</li>
</ol>

<p>Once enabled, customers visiting your <code>/@shopname</code> storefront or portfolio checkout will automatically see Crypto (FeclesPay) alongside Paystack and card options, complete with live QR codes, multi-network selection, and instant confirmation.</p>

<blockquote>"Global talent deserves global rails. Partnering with FeclesPay removes payment borders for Nigerian creators and freelancers so they can focus on shipping great work." — The SocialGem &amp; Gemtrove Team</blockquote>

<h2>What''s Next</h2>
<p>This release lands alongside our unified <strong>SocialGem SSO</strong>, our rebuilt <strong>Freelancer Studio &amp; Portfolio Builder</strong>, direct <strong>custom domain registration</strong>, and the brand-new <strong>Gemtrove Affiliate Network</strong> (earning recurring commissions paid Net 30 with a $50 minimum payout).</p>
<p>Ready to turn on crypto checkout? <a href="/signup.html">Create or connect your Gemtrove account today</a>.</p>',
  'Partnerships',
  'SocialGem Editorial',
  'published',
  1,
  4,
  NOW()
);

SET FOREIGN_KEY_CHECKS = 1;
