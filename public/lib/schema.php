
<?php
if (!defined('ARA_SCHEMA_VERSION')) {
    define('ARA_SCHEMA_VERSION', 16);
}

if (!function_exists('ensureTenantSchemaMigrated')) {
    function ensureTenantSchemaMigrated($pdo, $schemaLockPath = null)
    {
        $lock = $schemaLockPath ?: (defined('TENANT_SCHEMA_LOCK') ? TENANT_SCHEMA_LOCK : dirname(__DIR__) . '/.schema_version');
        if (!file_exists($lock) || intval(@file_get_contents($lock)) < ARA_SCHEMA_VERSION) {
            $lockDir = dirname($lock);
            if (!is_dir($lockDir)) {
                @mkdir($lockDir, 0755, true);
            }
            checkAndMigrateDB($pdo);
            @file_put_contents($lock, strval(ARA_SCHEMA_VERSION));
            return true;
        }
        return false;
    }
}

function checkAndMigrateDB($pdo) {
    try {
        $tables = [
            "products" => "CREATE TABLE IF NOT EXISTS `products` (
                `id` VARCHAR(255) PRIMARY KEY,
                `code` VARCHAR(255),
                `title` VARCHAR(255),
                `description` TEXT,
                `cost` DECIMAL(12,2) DEFAULT 0,
                `price` DECIMAL(12,2) DEFAULT 0,
                `sale_price` DECIMAL(12,2) DEFAULT 0,
                `images` LONGTEXT,
                `category` VARCHAR(255),
                `extra_categories` TEXT DEFAULT NULL,
                `is_visible` TINYINT(1) DEFAULT 1,
                `is_featured` TINYINT(1) DEFAULT 0,
                `variant_options` LONGTEXT,
                `variants` LONGTEXT,
                `created_at` BIGINT,
                `track_stock` TINYINT(1) DEFAULT 1,
                `min_stock` INT DEFAULT 5,
                `barcode_ean` VARCHAR(255),
                `pricing_type` VARCHAR(20) DEFAULT 'fixed',
                `metal_type` VARCHAR(50) DEFAULT NULL,
                `weight_gram` DECIMAL(10,3) DEFAULT 0,
                `making_cost` DECIMAL(12,2) DEFAULT 0,
                `making_cost_type` VARCHAR(20) DEFAULT 'fixed'
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
            
            "orders" => "CREATE TABLE IF NOT EXISTS `orders` (
                `id` VARCHAR(255) PRIMARY KEY,
                `branch_id` INT DEFAULT 1,
                `customer_name` VARCHAR(255),
                `customer_phone` VARCHAR(255),
                `customer_address` TEXT,
                `items` LONGTEXT,
                `subtotal` DECIMAL(12,2) DEFAULT 0,
                `discount` DECIMAL(12,2) DEFAULT 0,
                `total` DECIMAL(12,2) DEFAULT 0,
                `status` VARCHAR(50) DEFAULT 'pending',
                `date` BIGINT,
                `payment_method` TEXT,
                `seller_id` VARCHAR(255),
                `seller_name` VARCHAR(255),
                `seller_commission` DECIMAL(12,2) DEFAULT 0,
                `commission_rate` DECIMAL(8,2) DEFAULT 0,
                `advisor_id` VARCHAR(255) DEFAULT NULL,
                `advisor_name` VARCHAR(255) DEFAULT NULL,
                `advisor_commission` DECIMAL(12,2) DEFAULT 0,
                `advisor_rate` DECIMAL(8,2) DEFAULT 0,
                `delivery_method` VARCHAR(50) DEFAULT 'pos',
                `pickup_branch_id` INT DEFAULT 0,
                `stock_deducted` TINYINT(1) DEFAULT 0,
                `coupon_code` VARCHAR(50) DEFAULT NULL,
                `client_date` BIGINT DEFAULT NULL
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "customers" => "CREATE TABLE IF NOT EXISTS `customers` (
                `phone` VARCHAR(50) PRIMARY KEY,
                `name` VARCHAR(255),
                `cedula` VARCHAR(30) DEFAULT '',
                `email` VARCHAR(120) DEFAULT '',
                `notes` TEXT,
                `category` VARCHAR(20) DEFAULT 'regular',
                `address` TEXT,
                `total_spent` DECIMAL(12,2) DEFAULT 0,
                `order_count` INT DEFAULT 0,
                `last_order_date` BIGINT,
                `order_ids` LONGTEXT,
                `created_at` BIGINT DEFAULT NULL
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "settings" => "CREATE TABLE IF NOT EXISTS `settings` (
                `setting_key` VARCHAR(255) PRIMARY KEY,
                `setting_value` LONGTEXT
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "branches" => "CREATE TABLE IF NOT EXISTS `branches` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `name` VARCHAR(255) NOT NULL,
                `address` TEXT,
                `is_active` TINYINT(1) DEFAULT 1
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "inventory" => "CREATE TABLE IF NOT EXISTS `inventory` (
                `product_id` VARCHAR(255) NOT NULL,
                `branch_id` INT NOT NULL,
                `stock` INT DEFAULT 0,
                `updated_at` BIGINT,
                PRIMARY KEY (`product_id`, `branch_id`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "product_movements" => "CREATE TABLE IF NOT EXISTS `product_movements` (
                `id` VARCHAR(255) PRIMARY KEY,
                `product_id` VARCHAR(255),
                `branch_id` INT DEFAULT 1,
                `user_id` VARCHAR(255),
                `user_name` VARCHAR(255),
                `type` VARCHAR(50),
                `amount` INT,
                `stock_after` INT,
                `reference` TEXT,
                `date` BIGINT
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "categories" => "CREATE TABLE IF NOT EXISTS `categories` (
                `id` VARCHAR(255) PRIMARY KEY,
                `name` VARCHAR(255),
                `image` TEXT
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "coupons" => "CREATE TABLE IF NOT EXISTS `coupons` (
                `code` VARCHAR(50) PRIMARY KEY,
                `discount_type` VARCHAR(50),
                `value` DECIMAL(12,2) DEFAULT 0,
                `active` TINYINT(1) DEFAULT 1
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "push_subscriptions" => "CREATE TABLE IF NOT EXISTS `push_subscriptions` (
                `endpoint` VARCHAR(500) PRIMARY KEY,
                `p256dh` VARCHAR(255),
                `auth` VARCHAR(255),
                `branch_id` INT DEFAULT 1,
                `user_name` VARCHAR(100) DEFAULT NULL,
                `cart_items` TEXT DEFAULT NULL,
                `cart_updated_at` DATETIME NULL DEFAULT NULL,
                `cart_notified` TINYINT(1) DEFAULT 0,
                `last_active` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `last_notified_at` DATETIME NULL DEFAULT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "activity_logs" => "CREATE TABLE IF NOT EXISTS `activity_logs` (
                `id` VARCHAR(255) PRIMARY KEY,
                `user_id` VARCHAR(255),
                `user_name` VARCHAR(255),
                `user_role` VARCHAR(50),
                `action` VARCHAR(255),
                `details` TEXT,
                `ip_address` VARCHAR(50),
                `timestamp` BIGINT,
                INDEX (`timestamp`),
                INDEX (`user_id`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            // --- MÓDULO CRM WHATSAPP + AGENTE IA (ESQUEMA v15) ---
            "crm_settings" => "CREATE TABLE IF NOT EXISTS `crm_settings` (
                `id`                       INT PRIMARY KEY DEFAULT 1,
                `crm_tier`                 ENUM('off','whatsapp','ai') DEFAULT 'off',
                `mode`                     ENUM('off','notify','copilot','auto') DEFAULT 'notify',
                `wa_engine`                ENUM('baileys','cloud_api') DEFAULT 'baileys',
                `evolution_instance`       VARCHAR(100) DEFAULT NULL,
                `evolution_token`          VARCHAR(255) DEFAULT NULL,
                `evolution_status`         VARCHAR(30) DEFAULT 'disconnected',
                `proxy_label`              VARCHAR(100) DEFAULT NULL,
                `webhook_secret`           VARCHAR(64) DEFAULT NULL,
                `openrouter_key_id`        VARCHAR(100) DEFAULT NULL,
                `openrouter_key_enc`       TEXT DEFAULT NULL,
                `ai_model`                 VARCHAR(100) DEFAULT 'qwen/qwen2.5-72b-instruct',
                `ai_fallback_model`        VARCHAR(100) DEFAULT 'qwen/qwen-turbo',
                `ai_vision_model`          VARCHAR(100) DEFAULT 'qwen/qwen-vl-plus',
                `ai_custom_instructions`   TEXT DEFAULT NULL,
                `ai_monthly_msg_limit`     INT DEFAULT 1500,
                `ai_monthly_msg_used`      INT DEFAULT 0,
                `ai_trial_msgs_left`       INT DEFAULT 50,
                `ai_monthly_limit_usd`     DECIMAL(6,2) DEFAULT 3.00,
                `ai_current_spend_usd`     DECIMAL(6,2) DEFAULT 0.00,
                `ai_cycle_reset_at`        BIGINT DEFAULT 0,
                `human_takeover_minutes`   INT DEFAULT 30,
                `hybrid_schedule_json`     TEXT DEFAULT NULL,
                `owner_whatsapp`           VARCHAR(50) DEFAULT NULL,
                `notify_order_pending`     TINYINT(1) DEFAULT 1,
                `notify_order_completed`   TINYINT(1) DEFAULT 1,
                `notify_order_cancelled`   TINYINT(1) DEFAULT 1,
                `notify_pos_receipt`       TINYINT(1) DEFAULT 0,
                `notify_stock_arrival`     TINYINT(1) DEFAULT 1,
                `notify_owner_daily`       TINYINT(1) DEFAULT 0,
                `campaigns_enabled`        TINYINT(1) DEFAULT 0,
                `campaign_daily_limit`     INT DEFAULT 100
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "crm_conversations" => "CREATE TABLE IF NOT EXISTS `crm_conversations` (
                `id`                     VARCHAR(100) PRIMARY KEY,
                `remote_jid`             VARCHAR(100) NOT NULL,
                `customer_phone`         VARCHAR(50) NOT NULL,
                `customer_name`          VARCHAR(255) DEFAULT NULL,
                `unread_count`           INT DEFAULT 0,
                `status`                 ENUM('bot','human','waiting_payment','closed') DEFAULT 'bot',
                `silenced_until`         BIGINT DEFAULT 0,
                `lock_until`             BIGINT DEFAULT 0,
                `assigned_user_id`       VARCHAR(255) DEFAULT NULL,
                `last_message`           TEXT DEFAULT NULL,
                `last_message_at`        BIGINT DEFAULT 0,
                `last_customer_msg_at`   BIGINT DEFAULT 0,
                `ai_summary`             TEXT DEFAULT NULL,
                `bot_draft`              TEXT DEFAULT NULL,
                `crm_profile_json`       TEXT DEFAULT NULL,
                `wa_optout`              TINYINT(1) DEFAULT 0,
                INDEX (`remote_jid`),
                INDEX (`customer_phone`),
                INDEX (`status`),
                INDEX (`last_message_at`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "crm_messages" => "CREATE TABLE IF NOT EXISTS `crm_messages` (
                `id`               VARCHAR(100) PRIMARY KEY,
                `conversation_id`  VARCHAR(100) NOT NULL,
                `sender`           ENUM('customer','bot','agent') NOT NULL,
                `sender_user_id`   VARCHAR(255) DEFAULT NULL,
                `type`             ENUM('text','image','audio','document','sticker','location') DEFAULT 'text',
                `content`          TEXT DEFAULT NULL,
                `media_url`        TEXT DEFAULT NULL,
                `related_order_id` VARCHAR(255) DEFAULT NULL,
                `wa_message_id`    VARCHAR(150) UNIQUE,
                `status`           ENUM('pending','sent','delivered','read','failed') DEFAULT 'sent',
                `tokens_in`        INT DEFAULT 0,
                `tokens_out`       INT DEFAULT 0,
                `credits_used`     INT DEFAULT 0,
                `cost_usd`         DECIMAL(8,6) DEFAULT 0,
                `created_at`       BIGINT NOT NULL,
                INDEX (`conversation_id`),
                INDEX (`created_at`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "crm_jobs" => "CREATE TABLE IF NOT EXISTS `crm_jobs` (
                `id`               VARCHAR(100) PRIMARY KEY,
                `job_type`         ENUM('ai_reply','order_notify','waitlist_notify','campaign_msg','owner_report','credit_dunning') NOT NULL DEFAULT 'ai_reply',
                `conversation_id`  VARCHAR(100) DEFAULT NULL,
                `dedup_key`        VARCHAR(150) UNIQUE DEFAULT NULL,
                `payload_json`     TEXT DEFAULT NULL,
                `run_after`        BIGINT NOT NULL,
                `locked`           TINYINT(1) DEFAULT 0,
                `lock_until`       BIGINT DEFAULT 0,
                `attempts`         INT DEFAULT 0,
                `last_error`       TEXT DEFAULT NULL,
                `created_at`       BIGINT NOT NULL,
                INDEX (`run_after`, `locked`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "crm_order_captures" => "CREATE TABLE IF NOT EXISTS `crm_order_captures` (
                `id`                  VARCHAR(100) PRIMARY KEY,
                `conversation_id`     VARCHAR(100) NOT NULL,
                `order_id`            VARCHAR(255) DEFAULT NULL,
                `credit_id`           VARCHAR(100) DEFAULT NULL,
                `image_path`          TEXT NOT NULL,
                `customer_note`       TEXT DEFAULT NULL,
                `extracted_meta_json` TEXT DEFAULT NULL,
                `review_status`       ENUM('pending_review','approved_by_human','rejected_by_human') DEFAULT 'pending_review',
                `reviewed_by`         VARCHAR(255) DEFAULT NULL,
                `created_at`          BIGINT NOT NULL,
                INDEX (`order_id`),
                INDEX (`credit_id`),
                INDEX (`review_status`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "crm_waitlist" => "CREATE TABLE IF NOT EXISTS `crm_waitlist` (
                `id`              VARCHAR(100) PRIMARY KEY,
                `product_id`      VARCHAR(255) NOT NULL,
                `variant_id`      VARCHAR(255) DEFAULT NULL,
                `customer_phone`  VARCHAR(50) NOT NULL,
                `notified`        TINYINT(1) DEFAULT 0,
                `notified_at`     BIGINT DEFAULT NULL,
                `created_at`      BIGINT NOT NULL,
                INDEX (`product_id`, `notified`),
                INDEX (`customer_phone`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "crm_missed_searches" => "CREATE TABLE IF NOT EXISTS `crm_missed_searches` (
                `id`              VARCHAR(100) PRIMARY KEY,
                `query_text`      VARCHAR(255) NOT NULL,
                `customer_phone`  VARCHAR(50) DEFAULT NULL,
                `reason`          ENUM('not_found','out_of_stock') NOT NULL,
                `created_at`      BIGINT NOT NULL,
                INDEX (`created_at`),
                INDEX (`reason`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "crm_campaigns" => "CREATE TABLE IF NOT EXISTS `crm_campaigns` (
                `id`               VARCHAR(100) PRIMARY KEY,
                `name`             VARCHAR(255) NOT NULL,
                `segment_type`     VARCHAR(50) NOT NULL,
                `segment_filter`   TEXT DEFAULT NULL,
                `message_template` TEXT NOT NULL,
                `media_url`        TEXT DEFAULT NULL,
                `coupon_code`      VARCHAR(50) DEFAULT NULL,
                `status`           ENUM('draft','running','paused','completed','cancelled') DEFAULT 'draft',
                `total_targets`    INT DEFAULT 0,
                `sent_count`       INT DEFAULT 0,
                `failed_count`     INT DEFAULT 0,
                `replied_count`    INT DEFAULT 0,
                `created_by`       VARCHAR(255) DEFAULT NULL,
                `created_at`       BIGINT NOT NULL,
                INDEX (`status`),
                INDEX (`created_at`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "crm_campaign_recipients" => "CREATE TABLE IF NOT EXISTS `crm_campaign_recipients` (
                `id`              VARCHAR(100) PRIMARY KEY,
                `campaign_id`     VARCHAR(100) NOT NULL,
                `customer_phone`  VARCHAR(50) NOT NULL,
                `status`          ENUM('queued','sent','failed','skipped_optout','replied') DEFAULT 'queued',
                `sent_at`         BIGINT DEFAULT NULL,
                `replied_at`      BIGINT DEFAULT NULL,
                `error_msg`       TEXT DEFAULT NULL,
                INDEX (`campaign_id`, `status`),
                INDEX (`customer_phone`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            // --- MÓDULO PLUGIN CUENTAS POR COBRAR / FIADOS VE (ESQUEMA v16) ---
            "credit_accounts" => "CREATE TABLE IF NOT EXISTS `credit_accounts` (
                `id`                   VARCHAR(100) PRIMARY KEY,
                `code`                 VARCHAR(32) UNIQUE NOT NULL,
                `order_id`             VARCHAR(255) DEFAULT NULL,
                `branch_id`            INT DEFAULT 1,
                `customer_phone`       VARCHAR(50) NOT NULL,
                `phone_canon10`        VARCHAR(20) NOT NULL,
                `customer_name`        VARCHAR(255) NOT NULL,
                `credit_type`          ENUM('open_account','installments','layaway') DEFAULT 'open_account',
                `currency_anchor`      ENUM('usd','eur','ves_fixed') DEFAULT 'usd',
                `rate_policy`          ENUM('bcv','euro_bcv','paralelo') DEFAULT 'bcv',
                `origination_rate`     DECIMAL(12,4) DEFAULT 0,
                `principal_usd`        DECIMAL(12,2) NOT NULL DEFAULT 0,
                `down_payment_usd`     DECIMAL(12,2) NOT NULL DEFAULT 0,
                `financed_amount_usd`  DECIMAL(12,2) NOT NULL DEFAULT 0,
                `balance_usd`          DECIMAL(12,2) NOT NULL DEFAULT 0,
                `total_paid_usd`       DECIMAL(12,2) NOT NULL DEFAULT 0,
                `discount_usd`         DECIMAL(12,2) NOT NULL DEFAULT 0,
                `status`               ENUM('active','partial','overdue','paid','cancelled') DEFAULT 'active',
                `auto_remind`          TINYINT(1) DEFAULT 0,
                `issued_at`            BIGINT NOT NULL,
                `due_at`               BIGINT DEFAULT NULL,
                `paid_at`              BIGINT DEFAULT NULL,
                `last_payment_at`      BIGINT DEFAULT NULL,
                `seller_id`            VARCHAR(255) DEFAULT NULL,
                `seller_name`          VARCHAR(255) DEFAULT NULL,
                `notes`                TEXT DEFAULT NULL,
                INDEX `idx_credit_phone_status` (`phone_canon10`, `status`),
                INDEX `idx_credit_cust_phone` (`customer_phone`),
                INDEX `idx_credit_order_id` (`order_id`),
                INDEX `idx_credit_branch_status` (`branch_id`, `status`),
                INDEX `idx_credit_status_due` (`status`, `due_at`),
                INDEX `idx_credit_issued_at` (`issued_at`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "credit_installments" => "CREATE TABLE IF NOT EXISTS `credit_installments` (
                `id`              VARCHAR(100) PRIMARY KEY,
                `credit_id`       VARCHAR(100) NOT NULL,
                `installment_no`  INT NOT NULL,
                `due_date`        BIGINT NOT NULL,
                `amount_due_usd`  DECIMAL(12,2) NOT NULL DEFAULT 0,
                `paid_usd`        DECIMAL(12,2) NOT NULL DEFAULT 0,
                `status`          ENUM('pending','partial','paid','overdue') DEFAULT 'pending',
                `paid_at`         BIGINT DEFAULT NULL,
                INDEX `idx_inst_credit_no` (`credit_id`, `installment_no`),
                INDEX `idx_inst_status_due` (`status`, `due_date`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "credit_ledger" => "CREATE TABLE IF NOT EXISTS `credit_ledger` (
                `id`                 VARCHAR(100) PRIMARY KEY,
                `receipt_code`       VARCHAR(32) DEFAULT NULL,
                `credit_id`          VARCHAR(100) DEFAULT NULL,
                `customer_phone`     VARCHAR(50) NOT NULL,
                `phone_canon10`      VARCHAR(20) NOT NULL,
                `branch_id`          INT DEFAULT 1,
                `entry_type`         ENUM('origination','down_payment','payment','early_discount','order_adjustment','overpayment_credit','wallet_redemption','opening_balance','reversal','credit_note') NOT NULL,
                `direction`          ENUM('debit','credit','wallet_in','wallet_out') NOT NULL,
                `amount_usd`         DECIMAL(12,2) NOT NULL DEFAULT 0,
                `balance_after_usd`  DECIMAL(12,2) NOT NULL DEFAULT 0,
                `wallet_after_usd`   DECIMAL(12,2) NOT NULL DEFAULT 0,
                `payment_method`     VARCHAR(120) DEFAULT NULL,
                `bank_name`          VARCHAR(80) DEFAULT NULL,
                `currency_paid`      VARCHAR(10) DEFAULT 'USD',
                `amount_native`      DECIMAL(14,2) DEFAULT 0,
                `exchange_rate_used` DECIMAL(12,4) DEFAULT 0,
                `rate_mode`          VARCHAR(20) DEFAULT 'bcv',
                `reference_code`     VARCHAR(100) DEFAULT NULL,
                `receipt_image_url`  TEXT DEFAULT NULL,
                `idempotency_key`    VARCHAR(100) UNIQUE DEFAULT NULL,
                `reversed_entry_id`  VARCHAR(100) DEFAULT NULL,
                `batch_group_id`     VARCHAR(100) DEFAULT NULL,
                `created_by_id`      VARCHAR(255) DEFAULT NULL,
                `created_by_name`    VARCHAR(255) DEFAULT NULL,
                `notes`              TEXT DEFAULT NULL,
                `created_at`         BIGINT NOT NULL,
                INDEX `idx_ledger_credit_dt` (`credit_id`, `created_at`),
                INDEX `idx_ledger_phone_dt` (`phone_canon10`, `created_at`),
                INDEX `idx_ledger_branch_type_dt` (`branch_id`, `entry_type`, `created_at`),
                INDEX `idx_ledger_ref` (`reference_code`),
                INDEX `idx_ledger_batch` (`batch_group_id`),
                INDEX `idx_ledger_receipt` (`receipt_code`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",

            "credit_dunning_log" => "CREATE TABLE IF NOT EXISTS `credit_dunning_log` (
                `id`         VARCHAR(100) PRIMARY KEY,
                `credit_id`  VARCHAR(100) NOT NULL,
                `stage`      VARCHAR(30) NOT NULL,
                `channel`    VARCHAR(20) NOT NULL DEFAULT 'whatsapp',
                `sent_at`    BIGINT NOT NULL,
                `dedup_key`  VARCHAR(160) UNIQUE NOT NULL,
                INDEX `idx_dunning_credit_dt` (`credit_id`, `sent_at`)
            ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        ];

        foreach ($tables as $sql) $pdo->exec($sql);

        // --- MIGRACIONES CRÍTICAS PARA ARREGLAR ERROR "OUT OF RANGE" Y PRECISIÓN DECIMAL ---
        // Forzamos el cambio de tipos de columna si fueron creados incorrectamente como INT o FLOAT
        $fixes = [
            "ALTER TABLE `orders` MODIFY `id` VARCHAR(255)",
            "ALTER TABLE `orders` MODIFY `date` BIGINT",
            "ALTER TABLE `orders` MODIFY `subtotal` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `orders` MODIFY `discount` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `orders` MODIFY `total` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `orders` MODIFY `seller_commission` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `orders` MODIFY `commission_rate` DECIMAL(8,2) DEFAULT 0",
            "ALTER TABLE `products` MODIFY `id` VARCHAR(255)",
            "ALTER TABLE `products` MODIFY `cost` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `products` MODIFY `price` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `products` MODIFY `sale_price` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `product_movements` MODIFY `id` VARCHAR(255)",
            "ALTER TABLE `product_movements` MODIFY `date` BIGINT",
            "ALTER TABLE `customers` MODIFY `last_order_date` BIGINT",
            "ALTER TABLE `customers` MODIFY `total_spent` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `coupons` MODIFY `value` DECIMAL(12,2) DEFAULT 0",
            "ALTER TABLE `crm_jobs` MODIFY COLUMN `job_type` ENUM('ai_reply','order_notify','waitlist_notify','campaign_msg','owner_report','credit_dunning') NOT NULL DEFAULT 'ai_reply'"
        ];

        foreach ($fixes as $sql) {
            try {
                $pdo->exec($sql);
            } catch (Exception $e) {
                // Ignorar error si la columna ya es correcta o tabla no existe aún
            }
        }

        // Blindaje de almacenamiento: garantizar motor transaccional InnoDB SOLO en tablas que no lo sean aún
        try {
            $stmtEngine = $pdo->prepare("
                SELECT TABLE_NAME 
                FROM information_schema.TABLES 
                WHERE TABLE_SCHEMA = DATABASE() 
                  AND ENGINE != 'InnoDB' 
                  AND TABLE_NAME IN ('products', 'orders', 'customers', 'settings', 'branches', 'inventory', 'product_movements', 'categories', 'coupons', 'push_subscriptions', 'activity_logs', 'crm_settings', 'crm_conversations', 'crm_messages', 'crm_jobs', 'crm_order_captures', 'crm_waitlist', 'crm_missed_searches', 'crm_campaigns', 'crm_campaign_recipients', 'credit_accounts', 'credit_installments', 'credit_ledger', 'credit_dunning_log')
            ");
            $stmtEngine->execute();
            $nonInnodbTables = $stmtEngine->fetchAll(PDO::FETCH_COLUMN);
            foreach ($nonInnodbTables as $t) {
                try {
                    $pdo->exec("ALTER TABLE `$t` ENGINE=InnoDB");
                } catch (\Throwable $e) {
                    error_log("Error al convertir tabla $t a InnoDB: " . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            // Ignorar si no hay permisos sobre information_schema
        }

        // Migración de Columnas Faltantes
        $columns_to_check = [
            'products' => [
                'track_stock'      => "TINYINT(1) DEFAULT 1",
                'min_stock'        => "INT DEFAULT 5",
                'barcode_ean'      => "VARCHAR(255)",
                'extra_categories' => "TEXT DEFAULT NULL",  // Multi-categoría
                'pricing_type'     => "VARCHAR(20) DEFAULT 'fixed'",
                'metal_type'       => "VARCHAR(50) DEFAULT NULL",
                'weight_gram'      => "DECIMAL(10,3) DEFAULT 0",
                'making_cost'      => "DECIMAL(12,2) DEFAULT 0",
                'making_cost_type' => "VARCHAR(20) DEFAULT 'fixed'",
            ],
            'orders' => [
                'branch_id' => "INT DEFAULT 1", 
                'seller_id' => "VARCHAR(255)", 
                'seller_name' => "VARCHAR(255)",
                'seller_commission' => "DECIMAL(12,2) DEFAULT 0",
                'commission_rate' => "DECIMAL(8,2) DEFAULT 0",
                'advisor_id' => "VARCHAR(255) DEFAULT NULL",
                'advisor_name' => "VARCHAR(255) DEFAULT NULL",
                'advisor_commission' => "DECIMAL(12,2) DEFAULT 0",
                'advisor_rate' => "DECIMAL(8,2) DEFAULT 0",
                'subtotal' => "DECIMAL(12,2) DEFAULT 0",
                'discount' => "DECIMAL(12,2) DEFAULT 0",
                'delivery_method' => "VARCHAR(50) DEFAULT 'pos'",
                'pickup_branch_id' => "INT DEFAULT 0",
                'stock_deducted' => "TINYINT(1) DEFAULT 0",
                'coupon_code' => "VARCHAR(50) DEFAULT NULL",
                'client_date' => "BIGINT DEFAULT NULL",
                'payment_status' => "VARCHAR(24) DEFAULT 'paid'",
                'credit_account_id' => "VARCHAR(100) DEFAULT NULL",
                'cash_paid_usd' => "DECIMAL(12,2) DEFAULT NULL",
                'credit_amount_usd' => "DECIMAL(12,2) DEFAULT 0"
            ],
            'customers' => [
                'cedula' => "VARCHAR(30) DEFAULT ''",
                'email' => "VARCHAR(120) DEFAULT ''",
                'notes' => "TEXT DEFAULT NULL",
                'category' => "VARCHAR(20) DEFAULT 'regular'",
                'created_at' => "BIGINT DEFAULT NULL",
                'credit_limit' => "DECIMAL(12,2) DEFAULT NULL",
                'credit_blocked' => "TINYINT(1) DEFAULT 0",
                'wallet_balance_usd' => "DECIMAL(12,2) DEFAULT 0",
                'credit_auto_remind' => "TINYINT(1) DEFAULT 0",
                'credit_notes' => "TEXT DEFAULT NULL"
            ],
            'crm_order_captures' => [
                'credit_id' => "VARCHAR(100) DEFAULT NULL",
                'extracted_meta_json' => "TEXT DEFAULT NULL"
            ],
            'push_subscriptions' => [
                'branch_id'        => "INT DEFAULT 1",
                'user_name'        => "VARCHAR(100) DEFAULT NULL",
                'cart_items'       => "TEXT DEFAULT NULL",
                'cart_updated_at'  => "DATETIME NULL DEFAULT NULL",
                'cart_notified'    => "TINYINT(1) DEFAULT 0",
                'last_active'      => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
                'last_notified_at' => "DATETIME NULL DEFAULT NULL"
            ]
        ];
        
        foreach($columns_to_check as $table => $cols) {
            foreach($cols as $col => $definition) {
                try {
                    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $definition");
                } catch (Exception $e) { /* Ignorar si ya existe */ }
            }
        }

        // Índices para evitar Full Table Scans y acelerar consultas
        $indexes = [
            "CREATE INDEX idx_orders_branch_date ON `orders` (`branch_id`, `date`)",
            "CREATE INDEX idx_orders_status ON `orders` (`status`)",
            "CREATE INDEX idx_orders_status_deducted ON `orders` (`status`, `stock_deducted`)",
            "CREATE INDEX idx_orders_date ON `orders` (`date`)",
            "CREATE INDEX idx_orders_customer_phone ON `orders` (`customer_phone`)",
            "CREATE INDEX idx_orders_advisor_id ON `orders` (`advisor_id`)",
            "CREATE INDEX idx_product_movements_prod_branch ON `product_movements` (`product_id`, `branch_id`)",
            "CREATE INDEX idx_product_movements_date ON `product_movements` (`date`)",
            "CREATE INDEX idx_products_category ON `products` (`category`)",
            "CREATE INDEX idx_products_barcode ON `products` (`barcode_ean`)",
            "CREATE INDEX idx_products_created_at ON `products` (`created_at`)",
            "CREATE INDEX idx_push_cart_abandoned ON `push_subscriptions` (`cart_updated_at`, `cart_notified`)",
            "CREATE INDEX idx_push_last_active ON `push_subscriptions` (`last_active`, `last_notified_at`)",
            "CREATE INDEX idx_orders_credit_account ON `orders` (`credit_account_id`)",
            "CREATE INDEX idx_orders_payment_status ON `orders` (`payment_status`)",
            "CREATE INDEX idx_captures_credit_id ON `crm_order_captures` (`credit_id`)"
        ];
        foreach ($indexes as $idxSql) {
            try {
                $pdo->exec($idxSql);
            } catch (Exception $e) { /* Ignorar si el índice ya existe */ }
        }

        // Sede Principal Default
        $stmt = $pdo->query("SELECT COUNT(*) FROM `branches`");
        if ($stmt && $stmt->fetchColumn() == 0) { 
            $pdo->exec("INSERT INTO `branches` (`id`, `name`, `address`, `is_active`) VALUES (1, 'Sede Principal', 'Matriz', 1)"); 
        }

        // Fila base de configuración CRM por tienda (inactiva por defecto hasta aprovisionar desde Super-Admin)
        try {
            $pdo->exec("INSERT IGNORE INTO `crm_settings` (`id`, `ai_cycle_reset_at`) VALUES (1, " . (time() + 2592000) . ")");
        } catch (\Throwable $e) { /* Ignorar */ }
    } catch (Exception $e) {
        error_log("Migración Error: " . $e->getMessage());
    }
}
?>
