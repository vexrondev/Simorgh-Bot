<?php
/**
 * ساخت جدول‌ها و داده‌های پیش‌فرض؛ اجرای دوباره‌ی آن بی‌خطر است.
 */
declare(strict_types=1);

/** نسخه‌ی فعلی اسکیما؛ با هر تغییر ساختاری بالا می‌رود تا مهاجرت روی نصب‌های قبلی دوباره اجرا شود. */
const SB_SCHEMA_VERSION = '26';

function install_schema(PDO $pdo): void
{
    // اجرای قبلی اسکیما یعنی داده‌ی پیش‌فرض یک بار کاشته شده؛ حذف کامل آن توسط مدیر نباید با ارتقا برگردد.
    $schemaRanBefore = false;
    try {
        $st = $pdo->query("SELECT v FROM settings WHERE k = 'schema_version'");
        $schemaRanBefore = $st !== false && (string) $st->fetchColumn() !== '';
    } catch (Throwable $e) {
        $schemaRanBefore = false; // جدول settings هنوز نیست؛ نصب تازه است.
    }
    $tables = [
        'users' => 'CREATE TABLE IF NOT EXISTS users (
            user_id BIGINT PRIMARY KEY,
            username VARCHAR(64) NOT NULL DEFAULT \'\',
            first_name VARCHAR(255) NOT NULL DEFAULT \'\',
            balance BIGINT NOT NULL DEFAULT 0,
            test_count INT NOT NULL DEFAULT 0,
            blocked TINYINT NOT NULL DEFAULT 0,
            phone VARCHAR(20) NULL,
            joined_at DATETIME NULL,
            INDEX idx_users_blocked (blocked, user_id)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'products' => 'CREATE TABLE IF NOT EXISTS products (
            id INT AUTO_INCREMENT PRIMARY KEY,
            plan TINYINT NOT NULL,
            name VARCHAR(255) NOT NULL,
            price BIGINT NOT NULL DEFAULT 0,
            panel_limit INT NOT NULL DEFAULT 1,
            pg_enabled TINYINT NOT NULL DEFAULT 0,
            pg_data_gb INT NOT NULL DEFAULT 0,
            pg_days INT NOT NULL DEFAULT 0,
            pg_max_users INT NOT NULL DEFAULT 0,
            nx_enabled TINYINT NOT NULL DEFAULT 0,
            nx_data_gb INT NOT NULL DEFAULT 0,
            nx_days INT NOT NULL DEFAULT 0,
            nx_max_users INT NOT NULL DEFAULT 0,
            nx_panel_id INT NULL,
            pg_panel_id INT NULL,
            username_mode VARCHAR(12) NOT NULL DEFAULT \'random\',
            username_template VARCHAR(80) NULL,
            manual_approve TINYINT NOT NULL DEFAULT 0,
            description VARCHAR(500) NULL,
            created_at DATETIME NULL
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'orders' => 'CREATE TABLE IF NOT EXISTS orders (
            id VARCHAR(40) PRIMARY KEY,
            user_id BIGINT NOT NULL,
            product_id INT NULL,
            amount BIGINT NOT NULL DEFAULT 0,
            payment_method VARCHAR(20) NOT NULL DEFAULT \'\',
            status VARCHAR(40) NOT NULL DEFAULT \'\',
            panel_details TEXT NULL,
            receipt_file_id TEXT NULL,
            receipt_unique_id VARCHAR(191) NULL UNIQUE,
            discount_code VARCHAR(32) NULL,
            discount_amount BIGINT NOT NULL DEFAULT 0,
            snap_kind VARCHAR(12) NULL,
            snap_panel_id INT NULL,
            snap_data_gb INT NULL,
            snap_days INT NULL,
            snap_max_users INT NULL,
            snap_username_mode VARCHAR(12) NULL,
            snap_username_template VARCHAR(80) NULL,
            chosen_username VARCHAR(64) NULL,
            renew_kind VARCHAR(12) NULL,
            renew_reseller_id BIGINT NULL,
            created_at DATETIME NULL,
            INDEX idx_orders_user (user_id),
            INDEX idx_orders_status_created (status, created_at)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'wallet_charges' => 'CREATE TABLE IF NOT EXISTS wallet_charges (
            id VARCHAR(40) PRIMARY KEY,
            user_id BIGINT NOT NULL,
            amount BIGINT NOT NULL DEFAULT 0,
            receipt_file_id TEXT NULL,
            status VARCHAR(40) NOT NULL DEFAULT \'waiting\',
            created_at DATETIME NULL,
            INDEX idx_charges_user (user_id)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'panels' => 'CREATE TABLE IF NOT EXISTS panels (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT NOT NULL,
            title VARCHAR(255) NOT NULL DEFAULT \'\',
            details TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT \'active\',
            order_id VARCHAR(40) NULL UNIQUE,
            created_at DATETIME NULL,
            INDEX idx_panels_user (user_id)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'tickets' => 'CREATE TABLE IF NOT EXISTS tickets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT NOT NULL,
            message TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT \'open\',
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            INDEX idx_tickets_user (user_id)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'test_requests' => 'CREATE TABLE IF NOT EXISTS test_requests (
            id VARCHAR(40) PRIMARY KEY,
            user_id BIGINT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT \'waiting\',
            created_at DATETIME NULL,
            INDEX idx_tests_user (user_id)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'faqs' => 'CREATE TABLE IF NOT EXISTS faqs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            question TEXT NOT NULL,
            answer TEXT NOT NULL,
            active TINYINT NOT NULL DEFAULT 1,
            created_at DATETIME NULL
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'referrals' => 'CREATE TABLE IF NOT EXISTS referrals (
            id INT AUTO_INCREMENT PRIMARY KEY,
            referrer_id BIGINT NOT NULL,
            referred_user_id BIGINT NOT NULL UNIQUE,
            reward BIGINT NOT NULL DEFAULT 0,
            credited TINYINT NOT NULL DEFAULT 0,
            credited_at DATETIME NULL,
            created_at DATETIME NULL,
            INDEX idx_ref_referrer (referrer_id)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'admins' => 'CREATE TABLE IF NOT EXISTS admins (
            user_id BIGINT PRIMARY KEY,
            role VARCHAR(20) NOT NULL DEFAULT \'full\',
            added_at DATETIME NULL
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'force_join' => 'CREATE TABLE IF NOT EXISTS force_join (
            id INT AUTO_INCREMENT PRIMARY KEY,
            channel VARCHAR(191) NOT NULL UNIQUE,
            title VARCHAR(64) NOT NULL DEFAULT \'\'
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'gateway_payments' => 'CREATE TABLE IF NOT EXISTS gateway_payments (
            authority VARCHAR(80) PRIMARY KEY,
            user_id BIGINT NOT NULL,
            charge_id VARCHAR(40) NOT NULL,
            amount BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT \'pending\',
            ref_id VARCHAR(60) NULL UNIQUE,
            created_at DATETIME NULL,
            INDEX idx_gw_charge (charge_id),
            INDEX idx_gw_status_created (status, created_at)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'discount_codes' => 'CREATE TABLE IF NOT EXISTS discount_codes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(32) NOT NULL UNIQUE,
            percent INT NOT NULL,
            active TINYINT NOT NULL DEFAULT 1,
            used_count INT NOT NULL DEFAULT 0,
            expires_at DATETIME NULL,
            scope VARCHAR(20) NOT NULL DEFAULT \'all_once\',
            max_uses INT NULL,
            created_at DATETIME NULL
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'discount_uses' => 'CREATE TABLE IF NOT EXISTS discount_uses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code_id INT NOT NULL,
            user_id BIGINT NOT NULL,
            order_id VARCHAR(40) NOT NULL UNIQUE,
            created_at DATETIME NULL,
            INDEX idx_uses_code_user (code_id, user_id)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'panel_stock' => 'CREATE TABLE IF NOT EXISTS panel_stock (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            kind VARCHAR(20) NOT NULL DEFAULT \'manual\',
            name VARCHAR(120) NOT NULL,
            address VARCHAR(255) NOT NULL,
            password VARCHAR(255) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT \'available\',
            user_id BIGINT NULL,
            order_id VARCHAR(40) NULL UNIQUE,
            created_at DATETIME NULL,
            sold_at DATETIME NULL,
            INDEX idx_stock_product (product_id, status)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'broadcast_jobs' => 'CREATE TABLE IF NOT EXISTS broadcast_jobs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admin_id BIGINT NOT NULL,
            from_chat BIGINT NOT NULL,
            msg_id INT NOT NULL,
            markup_type VARCHAR(20) NOT NULL DEFAULT \'none\',
            status VARCHAR(20) NOT NULL DEFAULT \'running\',
            last_user BIGINT NOT NULL DEFAULT 0,
            total INT NOT NULL DEFAULT 0,
            ok_count INT NOT NULL DEFAULT 0,
            fail_count INT NOT NULL DEFAULT 0,
            progress_msg INT NOT NULL DEFAULT 0,
            created_at DATETIME NULL,
            INDEX idx_bc_status (status)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'plan_durations' => 'CREATE TABLE IF NOT EXISTS plan_durations (
            months INT NOT NULL PRIMARY KEY,
            label VARCHAR(60) NOT NULL DEFAULT \'\',
            active TINYINT NOT NULL DEFAULT 1,
            created_at DATETIME NULL
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'processed_updates' => 'CREATE TABLE IF NOT EXISTS processed_updates (
            update_id BIGINT PRIMARY KEY,
            created_at DATETIME NULL,
            INDEX idx_processed_created (created_at)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'audit_log' => 'CREATE TABLE IF NOT EXISTS audit_log (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            admin_id BIGINT NOT NULL DEFAULT 0,
            action VARCHAR(80) NOT NULL DEFAULT \'\',
            target VARCHAR(120) NOT NULL DEFAULT \'\',
            details TEXT NULL,
            created_at DATETIME NULL,
            INDEX idx_audit_admin (admin_id, created_at),
            INDEX idx_audit_action (action, created_at)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
        'settings' => 'CREATE TABLE IF NOT EXISTS settings (
            k VARCHAR(191) PRIMARY KEY,
            v TEXT NULL
        ) ENGINE=InnoDB CHARACTER SET utf8mb4',
    ];
    foreach ($tables as $sql) {
        $pdo->exec($sql);
    }

    // ---- مهاجرت‌های پایگاه‌داده بدون حذف داده انجام می‌شوند و اجرای دوباره‌ی آن‌ها بی‌خطر است.
    // توجه: پیش از ساخته شدن جدول نباید ستون‌ها یا ایندکس‌های آن بررسی شوند؛ این کار نصب تازه را متوقف می‌کند.
    $hasColumn = static function (string $table, string $col) use ($pdo): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $st->execute([$table, $col]);
        return (int) $st->fetchColumn() > 0;
    };
    $hasIndex = static function (string $table, string $index) use ($pdo): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $st->execute([$table, $index]);
        return (int) $st->fetchColumn() > 0;
    };
    $addColumn = static function (string $table, string $col, string $definition) use ($pdo, $hasColumn): bool {
        if ($hasColumn($table, $col)) {
            return false;
        }
        $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $col . '` ' . $definition);
        return true;
    };
    // افزودن ایندکس و قید یکتا؛ داده‌های تکراری قدیمی نباید نصب یا ارتقا را متوقف کنند،
    // اما قید ناموفق ثبت می‌شود تا در settings و صفحه‌ی بررسی سلامت دیده شود و با نسخه‌ی بعدی اسکیما دوباره تلاش شود.
    $skippedConstraints = [];
    $addIndex = static function (string $table, string $index, string $definition) use ($pdo, $hasIndex, &$skippedConstraints): void {
        if ($hasIndex($table, $index)) {
            return;
        }
        try {
            $pdo->exec('ALTER TABLE `' . $table . '` ADD ' . $definition);
        } catch (PDOException $e) {
            $skippedConstraints[] = $table . '.' . $index;
            error_log('[SimorghBot schema] index ' . $table . '.' . $index . ' skipped: ' . $e->getMessage());
        }
    };

    // جدول‌های نمایندگی NX و PasarGuard ابتدا ساخته می‌شوند و سپس ستون‌های مهاجرت بررسی خواهند شد.
    $pdo->exec("CREATE TABLE IF NOT EXISTS nx_panels (
        id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL, url VARCHAR(255) NOT NULL,
        token_enc TEXT NOT NULL, enabled TINYINT NOT NULL DEFAULT 1, last_status VARCHAR(255) NULL, created_at DATETIME NULL
    ) ENGINE=InnoDB CHARACTER SET utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS nx_resellers (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id VARCHAR(40) NOT NULL UNIQUE, user_id BIGINT NOT NULL,
        username VARCHAR(64) NOT NULL UNIQUE, password_enc TEXT NOT NULL, panel_admin_id BIGINT NULL,
        panel_id INT NULL, used_traffic BIGINT NOT NULL DEFAULT 0, synced_at DATETIME NULL,
        suspended TINYINT NOT NULL DEFAULT 0, prev_expiry_at DATETIME NULL,
        remind_3d_at DATETIME NULL, remind_end_at DATETIME NULL,
        data_limit BIGINT NOT NULL DEFAULT 0, max_users INT NOT NULL DEFAULT 0, days INT NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'creating', expires_at DATETIME NULL, delivered_at DATETIME NULL,
        last_error TEXT NULL, created_at DATETIME NULL, INDEX idx_nx_expiry(status,expires_at)
    ) ENGINE=InnoDB CHARACTER SET utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pg_panels (
        id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL, url VARCHAR(255) NOT NULL,
        username TEXT NOT NULL, pass_enc TEXT NOT NULL,
        enabled TINYINT NOT NULL DEFAULT 1, last_status VARCHAR(255) NULL, created_at DATETIME NULL
    ) ENGINE=InnoDB CHARACTER SET utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pg_resellers (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id VARCHAR(40) NOT NULL UNIQUE, user_id BIGINT NOT NULL,
        username VARCHAR(64) NOT NULL UNIQUE, password_enc TEXT NOT NULL, role_id INT NULL,
        panel_id INT NULL, panel_admin_id BIGINT NULL,
        used_traffic BIGINT NOT NULL DEFAULT 0, synced_at DATETIME NULL, suspended TINYINT NOT NULL DEFAULT 0,
        remind_3d_at DATETIME NULL, remind_end_at DATETIME NULL,
        data_limit BIGINT NOT NULL DEFAULT 0, max_users INT NOT NULL DEFAULT 0, days INT NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'creating', expires_at DATETIME NULL, delivered_at DATETIME NULL,
        last_error TEXT NULL, created_at DATETIME NULL, INDEX idx_pg_expiry(status,expires_at)
    ) ENGINE=InnoDB CHARACTER SET utf8mb4");

    // همه‌ی ستون‌های CREATE TABLE برای ارتقا از نسخه‌های خیلی قدیمی هم مهاجرت دارند؛
    // ستونی که در جدول قدیمی نیست با مقدار پیش‌فرض امن افزوده می‌شود و داده‌ی موجود دست نمی‌خورد.
    // (کلید اصلی/یکتا اینجا افزوده نمی‌شود؛ ایندکس‌ها پایین‌تر جداگانه و با ثبت نتیجه ساخته می‌شوند.)
    $columnMap = [
        'users' => [['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['username', 'VARCHAR(64) NOT NULL DEFAULT \'\''], ['first_name', 'VARCHAR(255) NOT NULL DEFAULT \'\''], ['balance', 'BIGINT NOT NULL DEFAULT 0'], ['test_count', 'INT NOT NULL DEFAULT 0'], ['blocked', 'TINYINT NOT NULL DEFAULT 0'], ['phone', 'VARCHAR(20) NULL'], ['joined_at', 'DATETIME NULL']],
        'products' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['plan', 'TINYINT NOT NULL DEFAULT 0'], ['name', 'VARCHAR(255) NOT NULL DEFAULT \'\''], ['price', 'BIGINT NOT NULL DEFAULT 0'], ['panel_limit', 'INT NOT NULL DEFAULT 1'], ['pg_enabled', 'TINYINT NOT NULL DEFAULT 0'], ['pg_data_gb', 'INT NOT NULL DEFAULT 0'], ['pg_days', 'INT NOT NULL DEFAULT 0'], ['pg_max_users', 'INT NOT NULL DEFAULT 0'], ['nx_enabled', 'TINYINT NOT NULL DEFAULT 0'], ['nx_data_gb', 'INT NOT NULL DEFAULT 0'], ['nx_days', 'INT NOT NULL DEFAULT 0'], ['nx_max_users', 'INT NOT NULL DEFAULT 0'], ['nx_panel_id', 'INT NULL'], ['pg_panel_id', 'INT NULL'], ['username_mode', 'VARCHAR(12) NOT NULL DEFAULT \'random\''], ['username_template', 'VARCHAR(80) NULL'], ['manual_approve', 'TINYINT NOT NULL DEFAULT 0'], ['description', 'VARCHAR(500) NULL'], ['created_at', 'DATETIME NULL']],
        'orders' => [['id', 'VARCHAR(40) NOT NULL DEFAULT \'\''], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['product_id', 'INT NULL'], ['amount', 'BIGINT NOT NULL DEFAULT 0'], ['payment_method', 'VARCHAR(20) NOT NULL DEFAULT \'\''], ['status', 'VARCHAR(40) NOT NULL DEFAULT \'\''], ['panel_details', 'TEXT NULL'], ['receipt_file_id', 'TEXT NULL'], ['receipt_unique_id', 'VARCHAR(191) NULL'], ['discount_code', 'VARCHAR(32) NULL'], ['discount_amount', 'BIGINT NOT NULL DEFAULT 0'], ['snap_kind', 'VARCHAR(12) NULL'], ['snap_panel_id', 'INT NULL'], ['snap_data_gb', 'INT NULL'], ['snap_days', 'INT NULL'], ['snap_max_users', 'INT NULL'], ['snap_username_mode', 'VARCHAR(12) NULL'], ['snap_username_template', 'VARCHAR(80) NULL'], ['chosen_username', 'VARCHAR(64) NULL'], ['renew_kind', 'VARCHAR(12) NULL'], ['renew_reseller_id', 'BIGINT NULL'], ['created_at', 'DATETIME NULL']],
        'wallet_charges' => [['id', 'VARCHAR(40) NOT NULL DEFAULT \'\''], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['amount', 'BIGINT NOT NULL DEFAULT 0'], ['receipt_file_id', 'TEXT NULL'], ['status', 'VARCHAR(40) NOT NULL DEFAULT \'waiting\''], ['created_at', 'DATETIME NULL'], ['receipt_at', 'DATETIME NULL'], ['receipt_unique_id', 'VARCHAR(191) NULL']],
        'panels' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['title', 'VARCHAR(255) NOT NULL DEFAULT \'\''], ['details', 'TEXT NULL'], ['status', 'VARCHAR(20) NOT NULL DEFAULT \'active\''], ['order_id', 'VARCHAR(40) NULL'], ['created_at', 'DATETIME NULL']],
        'tickets' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['message', 'TEXT NULL'], ['status', 'VARCHAR(20) NOT NULL DEFAULT \'open\''], ['created_at', 'DATETIME NULL'], ['updated_at', 'DATETIME NULL']],
        'test_requests' => [['id', 'VARCHAR(40) NOT NULL DEFAULT \'\''], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['status', 'VARCHAR(20) NOT NULL DEFAULT \'waiting\''], ['created_at', 'DATETIME NULL']],
        'faqs' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['question', 'TEXT NULL'], ['answer', 'TEXT NULL'], ['active', 'TINYINT NOT NULL DEFAULT 1'], ['created_at', 'DATETIME NULL']],
        'referrals' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['referrer_id', 'BIGINT NOT NULL DEFAULT 0'], ['referred_user_id', 'BIGINT NOT NULL DEFAULT 0'], ['reward', 'BIGINT NOT NULL DEFAULT 0'], ['credited_at', 'DATETIME NULL'], ['created_at', 'DATETIME NULL']],
        'admins' => [['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['role', 'VARCHAR(20) NOT NULL DEFAULT \'full\''], ['added_at', 'DATETIME NULL']],
        'force_join' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['channel', 'VARCHAR(191) NOT NULL DEFAULT \'\''], ['title', 'VARCHAR(64) NOT NULL DEFAULT \'\'']],
        'gateway_payments' => [['authority', 'VARCHAR(80) NOT NULL DEFAULT \'\''], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['charge_id', 'VARCHAR(40) NOT NULL DEFAULT \'\''], ['amount', 'BIGINT NOT NULL DEFAULT 0'], ['status', 'VARCHAR(20) NOT NULL DEFAULT \'pending\''], ['ref_id', 'VARCHAR(60) NULL'], ['created_at', 'DATETIME NULL']],
        'discount_codes' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['code', 'VARCHAR(32) NOT NULL DEFAULT \'\''], ['percent', 'INT NOT NULL DEFAULT 0'], ['active', 'TINYINT NOT NULL DEFAULT 1'], ['used_count', 'INT NOT NULL DEFAULT 0'], ['expires_at', 'DATETIME NULL'], ['scope', 'VARCHAR(20) NOT NULL DEFAULT \'all_once\''], ['max_uses', 'INT NULL'], ['created_at', 'DATETIME NULL']],
        'discount_uses' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['code_id', 'INT NOT NULL DEFAULT 0'], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['order_id', 'VARCHAR(40) NOT NULL DEFAULT \'\''], ['created_at', 'DATETIME NULL']],
        'panel_stock' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['product_id', 'INT NOT NULL DEFAULT 0'], ['kind', 'VARCHAR(20) NOT NULL DEFAULT \'manual\''], ['name', 'VARCHAR(120) NOT NULL DEFAULT \'\''], ['address', 'VARCHAR(255) NOT NULL DEFAULT \'\''], ['password', 'VARCHAR(255) NOT NULL DEFAULT \'\''], ['status', 'VARCHAR(20) NOT NULL DEFAULT \'available\''], ['user_id', 'BIGINT NULL'], ['order_id', 'VARCHAR(40) NULL'], ['created_at', 'DATETIME NULL'], ['sold_at', 'DATETIME NULL'], ['title', 'VARCHAR(80) NULL']],
        'broadcast_jobs' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['admin_id', 'BIGINT NOT NULL DEFAULT 0'], ['from_chat', 'BIGINT NOT NULL DEFAULT 0'], ['msg_id', 'INT NOT NULL DEFAULT 0'], ['markup_type', 'VARCHAR(20) NOT NULL DEFAULT \'none\''], ['status', 'VARCHAR(20) NOT NULL DEFAULT \'running\''], ['last_user', 'BIGINT NOT NULL DEFAULT 0'], ['total', 'INT NOT NULL DEFAULT 0'], ['ok_count', 'INT NOT NULL DEFAULT 0'], ['fail_count', 'INT NOT NULL DEFAULT 0'], ['progress_msg', 'INT NOT NULL DEFAULT 0'], ['created_at', 'DATETIME NULL']],
        'plan_durations' => [['months', 'INT NOT NULL DEFAULT 0'], ['label', 'VARCHAR(60) NOT NULL DEFAULT \'\''], ['active', 'TINYINT NOT NULL DEFAULT 1'], ['created_at', 'DATETIME NULL']],
        'processed_updates' => [['update_id', 'BIGINT NOT NULL DEFAULT 0'], ['created_at', 'DATETIME NULL']],
        'settings' => [['k', 'VARCHAR(191) NOT NULL DEFAULT \'\''], ['v', 'TEXT NULL']],
        'nx_panels' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['name', 'VARCHAR(80) NOT NULL DEFAULT \'\''], ['url', 'VARCHAR(255) NOT NULL DEFAULT \'\''], ['token_enc', 'TEXT NULL'], ['enabled', 'TINYINT NOT NULL DEFAULT 1'], ['last_status', 'VARCHAR(255) NULL'], ['created_at', 'DATETIME NULL']],
        'nx_resellers' => [['id', 'BIGINT NOT NULL AUTO_INCREMENT UNIQUE'], ['order_id', 'VARCHAR(40) NOT NULL DEFAULT \'\''], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['username', 'VARCHAR(64) NOT NULL DEFAULT \'\''], ['password_enc', 'TEXT NULL'], ['panel_admin_id', 'BIGINT NULL'], ['panel_id', 'INT NULL'], ['used_traffic', 'BIGINT NOT NULL DEFAULT 0'], ['synced_at', 'DATETIME NULL'], ['suspended', 'TINYINT NOT NULL DEFAULT 0'], ['prev_expiry_at', 'DATETIME NULL'], ['remind_3d_at', 'DATETIME NULL'], ['remind_end_at', 'DATETIME NULL'], ['data_limit', 'BIGINT NOT NULL DEFAULT 0'], ['max_users', 'INT NOT NULL DEFAULT 0'], ['days', 'INT NOT NULL DEFAULT 0'], ['status', 'VARCHAR(20) NOT NULL DEFAULT \'creating\''], ['expires_at', 'DATETIME NULL'], ['delivered_at', 'DATETIME NULL'], ['last_error', 'TEXT NULL'], ['created_at', 'DATETIME NULL']],
        'pg_panels' => [['id', 'INT NOT NULL AUTO_INCREMENT UNIQUE'], ['name', 'VARCHAR(80) NOT NULL DEFAULT \'\''], ['url', 'VARCHAR(255) NOT NULL DEFAULT \'\''], ['username', 'TEXT NULL'], ['pass_enc', 'TEXT NULL'], ['enabled', 'TINYINT NOT NULL DEFAULT 1'], ['last_status', 'VARCHAR(255) NULL'], ['created_at', 'DATETIME NULL']],
        'audit_log' => [['id', 'BIGINT NOT NULL AUTO_INCREMENT UNIQUE'], ['admin_id', 'BIGINT NOT NULL DEFAULT 0'], ['action', 'VARCHAR(80) NOT NULL DEFAULT \'\''], ['target', 'VARCHAR(120) NOT NULL DEFAULT \'\''], ['details', 'TEXT NULL'], ['created_at', 'DATETIME NULL']],
        'pg_resellers' => [['id', 'BIGINT NOT NULL AUTO_INCREMENT UNIQUE'], ['order_id', 'VARCHAR(40) NOT NULL DEFAULT \'\''], ['user_id', 'BIGINT NOT NULL DEFAULT 0'], ['username', 'VARCHAR(64) NOT NULL DEFAULT \'\''], ['password_enc', 'TEXT NULL'], ['role_id', 'INT NULL'], ['panel_id', 'INT NULL'], ['panel_admin_id', 'BIGINT NULL'], ['used_traffic', 'BIGINT NOT NULL DEFAULT 0'], ['synced_at', 'DATETIME NULL'], ['suspended', 'TINYINT NOT NULL DEFAULT 0'], ['remind_3d_at', 'DATETIME NULL'], ['remind_end_at', 'DATETIME NULL'], ['data_limit', 'BIGINT NOT NULL DEFAULT 0'], ['max_users', 'INT NOT NULL DEFAULT 0'], ['days', 'INT NOT NULL DEFAULT 0'], ['status', 'VARCHAR(20) NOT NULL DEFAULT \'creating\''], ['expires_at', 'DATETIME NULL'], ['delivered_at', 'DATETIME NULL'], ['last_error', 'TEXT NULL'], ['created_at', 'DATETIME NULL']],
    ];
    foreach ($columnMap as $table => $columns) {
        foreach ($columns as [$col, $definition]) {
            $addColumn($table, $col, $definition);
        }
    }
    // پاداش دعوت‌های قدیمی قبلاً هنگام ثبت‌نام پرداخت شده است و نباید دوباره واریز شود.
    if ($addColumn('referrals', 'credited', 'TINYINT NOT NULL DEFAULT 0')) {
        $pdo->exec('UPDATE referrals SET credited = 1');
    }
    $addColumn('referrals', 'credited_at', 'DATETIME NULL');

    $pdo->exec("INSERT IGNORE INTO settings (k, v) VALUES ('referral_reward', '10000')");

    // ایندکس‌ها و قیدهای یکتا پس از بررسی وجود آن‌ها افزوده می‌شوند؛ داده‌ی تکراری قدیمی ارتقا را متوقف نمی‌کند.
    $addIndex('users', 'idx_users_blocked', 'INDEX idx_users_blocked (blocked, user_id)');
    $addIndex('orders', 'idx_orders_status_created', 'INDEX idx_orders_status_created (status, created_at)');
    $addIndex('orders', 'receipt_unique_id', 'UNIQUE INDEX receipt_unique_id (receipt_unique_id)');
    $addIndex('wallet_charges', 'idx_charges_status_receipt', 'INDEX idx_charges_status_receipt (status, receipt_at)');
    $addIndex('wallet_charges', 'receipt_unique_id', 'UNIQUE INDEX receipt_unique_id (receipt_unique_id)');
    $addIndex('test_requests', 'idx_tests_user_status', 'INDEX idx_tests_user_status (user_id, status)');
    $addIndex('gateway_payments', 'ref_id', 'UNIQUE INDEX ref_id (ref_id)');
    $addIndex('gateway_payments', 'idx_gw_status_created', 'INDEX idx_gw_status_created (status, created_at)');
    $addIndex('panels', 'order_id', 'UNIQUE INDEX order_id (order_id)');
    $addIndex('discount_uses', 'order_id', 'UNIQUE INDEX order_id (order_id)');
    $addIndex('panel_stock', 'order_id', 'UNIQUE INDEX order_id (order_id)');
    $addIndex('nx_panels', 'uniq_nx_panel_name', 'UNIQUE INDEX uniq_nx_panel_name (name)');
    $addIndex('pg_panels', 'uniq_pg_panel_name', 'UNIQUE INDEX uniq_pg_panel_name (name)');
    $addIndex('audit_log', 'idx_audit_admin', 'INDEX idx_audit_admin (admin_id, created_at)');
    $addIndex('audit_log', 'idx_audit_action', 'INDEX idx_audit_action (action, created_at)');
    // ایندکس یکتای قدیمی (code_id, user_id) با کدهای همگانی سازگار نبود؛ فقط در صورت وجود حذف و جایگزین می‌شود.
    if ($hasIndex('discount_uses', 'uniq_code_user')) {
        $pdo->exec('ALTER TABLE discount_uses DROP INDEX uniq_code_user');
    }
    $addIndex('discount_uses', 'idx_uses_code_user', 'INDEX idx_uses_code_user (code_id, user_id)');
    // ایندکس‌های پایه برای جدول‌های نسخه‌های خیلی قدیمی که بدون آن‌ها ساخته شده‌اند.
    $addIndex('orders', 'idx_orders_user', 'INDEX idx_orders_user (user_id)');
    $addIndex('wallet_charges', 'idx_charges_user', 'INDEX idx_charges_user (user_id)');
    $addIndex('panels', 'idx_panels_user', 'INDEX idx_panels_user (user_id)');
    $addIndex('tickets', 'idx_tickets_user', 'INDEX idx_tickets_user (user_id)');
    $addIndex('test_requests', 'idx_tests_user', 'INDEX idx_tests_user (user_id)');
    $addIndex('referrals', 'idx_ref_referrer', 'INDEX idx_ref_referrer (referrer_id)');
    $addIndex('referrals', 'referred_user_id', 'UNIQUE INDEX referred_user_id (referred_user_id)');
    $addIndex('force_join', 'channel', 'UNIQUE INDEX channel (channel)');
    $addIndex('gateway_payments', 'idx_gw_charge', 'INDEX idx_gw_charge (charge_id)');
    $addIndex('discount_codes', 'code', 'UNIQUE INDEX code (code)');
    $addIndex('panel_stock', 'idx_stock_product', 'INDEX idx_stock_product (product_id, status)');
    $addIndex('broadcast_jobs', 'idx_bc_status', 'INDEX idx_bc_status (status)');
    $addIndex('processed_updates', 'idx_processed_created', 'INDEX idx_processed_created (created_at)');
    $addIndex('nx_resellers', 'order_id', 'UNIQUE INDEX order_id (order_id)');
    $addIndex('nx_resellers', 'username', 'UNIQUE INDEX username (username)');
    $addIndex('nx_resellers', 'idx_nx_expiry', 'INDEX idx_nx_expiry (status, expires_at)');
    $addIndex('pg_resellers', 'order_id', 'UNIQUE INDEX order_id (order_id)');
    $addIndex('pg_resellers', 'username', 'UNIQUE INDEX username (username)');
    $addIndex('pg_resellers', 'idx_pg_expiry', 'INDEX idx_pg_expiry (status, expires_at)');

    // جدول‌های قدیمی MyISAM تراکنش و قفل ردیف را بی‌اثر می‌کنند؛ به InnoDB تبدیل می‌شوند.
    $knownTables = array_merge(array_keys($tables), ['nx_panels', 'nx_resellers', 'pg_panels', 'pg_resellers']);
    $in = implode(',', array_fill(0, count($knownTables), '?'));
    $engineStmt = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.TABLES
                             WHERE TABLE_SCHEMA = DATABASE() AND ENGINE IS NOT NULL AND ENGINE <> 'InnoDB'
                             AND TABLE_NAME IN ($in)");
    $engineStmt->execute($knownTables);
    $engines = $engineStmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($engines as $table) {
        try {
            $pdo->exec('ALTER TABLE `' . str_replace('`', '', (string) $table) . '` ENGINE=InnoDB');
        } catch (PDOException $e) {
            error_log('[SimorghBot schema] engine convert ' . $table . ' skipped: ' . $e->getMessage());
        }
    }

    // قیدهای CHECK برای مبلغ‌ها و درصد تخفیف؛ MySQL قدیمی یا داده‌ی نامعتبر قبلی نباید نصب را متوقف کند.
    foreach ([
        ['users', 'chk_users_balance', 'balance >= 0'],
        ['products', 'chk_products_price', 'price >= 0'],
        ['orders', 'chk_orders_amount', 'amount >= 0'],
        ['wallet_charges', 'chk_charges_amount', 'amount >= 0'],
        ['discount_codes', 'chk_discount_percent', 'percent BETWEEN 0 AND 100'],
    ] as [$table, $name, $expr]) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
        $st->execute([$table, $name]);
        if ((int) $st->fetchColumn() === 0) {
            try {
                $pdo->exec('ALTER TABLE `' . $table . '` ADD CONSTRAINT `' . $name . '` CHECK (' . $expr . ')');
            } catch (PDOException $e) {
                $skippedConstraints[] = $table . '.' . $name;
                error_log('[SimorghBot schema] check ' . $name . ' skipped: ' . $e->getMessage());
            }
        }
    }

    // ---- مهاجرت پاسارگارد تک‌پنلی (تنظیمات pg_*) به جدول pg_panels؛ بدون حذف داده و idempotent.
    // نام کاربری و رمز در تنظیمات قدیمی هر دو رمزنگاری‌شده‌اند و همان‌طور به ستون‌های پنل منتقل می‌شوند.
    try {
        $getSetting = static function (string $key) use ($pdo): string {
            $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return is_string($v) ? $v : '';
        };
        $legacyPgUrl = rtrim(trim($getSetting('pg_url')), '/');
        $migratedPgId = 0;
        if ($legacyPgUrl !== '' && $getSetting('pg_username') !== '' && $getSetting('pg_password') !== '') {
            $st = $pdo->prepare('SELECT id FROM pg_panels WHERE url = ? ORDER BY id ASC LIMIT 1');
            $st->execute([$legacyPgUrl]);
            $migratedPgId = (int) $st->fetchColumn();
            if ($migratedPgId <= 0 && (int) $pdo->query('SELECT COUNT(*) FROM pg_panels')->fetchColumn() === 0) {
                $name = 'پاسارگارد';
                $st = $pdo->prepare('SELECT COUNT(*) FROM pg_panels WHERE name = ?');
                $st->execute([$name]);
                if ((int) $st->fetchColumn() > 0) {
                    $name = 'پاسارگارد ۱';
                }
                $ins = $pdo->prepare('INSERT INTO pg_panels (name, url, username, pass_enc, enabled, last_status, created_at)
                                      VALUES (?, ?, ?, ?, 1, ?, ?)');
                $ins->execute([$name, $legacyPgUrl, $getSetting('pg_username'), $getSetting('pg_password'),
                    $getSetting('pg_status') !== '' ? $getSetting('pg_status') : null, now()]);
                $migratedPgId = (int) $pdo->lastInsertId();
            }
        }
        if ($migratedPgId > 0) {
            $pdo->prepare('UPDATE products SET pg_panel_id = ? WHERE pg_enabled = 1 AND (pg_panel_id IS NULL OR pg_panel_id = 0)')
                ->execute([$migratedPgId]);
            $pdo->prepare('UPDATE pg_resellers SET panel_id = ? WHERE panel_id IS NULL OR panel_id = 0')
                ->execute([$migratedPgId]);
        }
        // محصول دوتحویله بی‌صدا انتخاب نمی‌شود: پاسارگارد خاموش، تأیید دستی روشن و گزارش برای مدیر ثبت می‌شود.
        $conflicts = $pdo->query('SELECT id FROM products WHERE nx_enabled = 1 AND pg_enabled = 1')
            ->fetchAll(PDO::FETCH_COLUMN);
        if ($conflicts !== []) {
            $pdo->exec('UPDATE products SET pg_enabled = 0, manual_approve = 1 WHERE nx_enabled = 1 AND pg_enabled = 1');
            $existing = array_filter(array_map('intval', explode(',', $getSetting('panel_migration_conflicts'))));
            $merged = array_values(array_unique(array_merge($existing, array_map('intval', $conflicts))));
            $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
                ->execute(['panel_migration_conflicts', implode(',', $merged)]);
        }
    } catch (Throwable $e) {
        error_log('[SimorghBot schema] pg panels migration: ' . $e->getMessage());
    }

    // داده‌ی پیش‌فرض فقط یک بار کاشته می‌شود؛ اگر مدیر همه‌ی پرسش‌ها/دسته‌بندی‌ها را حذف کند،
    // اجرای دوباره‌ی اسکیما آن‌ها را برنمی‌گرداند.
    $seedFlag = static function (string $key) use ($pdo): bool {
        $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
        $st->execute([$key]);
        return (string) $st->fetchColumn() === '1';
    };
    if (!$schemaRanBefore && !$seedFlag('faq_seeded') && (int) $pdo->query('SELECT COUNT(*) FROM faqs')->fetchColumn() === 0) {
        $faqs = [
            ['چطور می‌توانم پنل بخرم؟', 'از بخش «خرید پنل»، دسته‌بندی و پلن موردنظرتان را انتخاب کنید و مراحل سفارش را تا پایان ادامه دهید.'],
            ['پس از پرداخت کارت‌به‌کارت چه کار کنم؟', 'تصویر واضح رسید پرداخت را در همان گفت‌وگو ارسال کنید تا مدیر آن را بررسی و سفارش را تأیید کند.'],
            ['چطور موجودی کیف پول را افزایش بدهم؟', 'از بخش «کیف پول» مبلغ را وارد کنید. اگر آنلاین پرداخت می‌کنید، پس از بازگشت از درگاه موجودی به‌صورت خودکار اضافه می‌شود؛ در پرداخت کارت‌به‌کارت، تصویر رسید را ارسال کنید.'],
            ['چطور تست رایگان بگیرم؟', 'از بخش «تست رایگان» درخواست ثبت کنید. اگر سهمیه داشته باشید و ظرفیت موجود باشد، مشخصات تست برایتان ارسال می‌شود.'],
            ['اگر در اتصال به سرویس مشکل داشتم چه کار کنم؟', 'از بخش «پشتیبانی» یک تیکت ثبت کنید و مشکل، زمان رخ دادن آن و متن خطای احتمالی را بنویسید.'],
        ];
        $stmt = $pdo->prepare('INSERT INTO faqs (question, answer, active, created_at) VALUES (?, ?, 1, ?)');
        foreach ($faqs as [$question, $answer]) {
            $stmt->execute([$question, $answer, now()]);
        }
    }
    if (!$schemaRanBefore && !$seedFlag('plan_durations_seeded')
        && (int) $pdo->query('SELECT COUNT(*) FROM plan_durations')->fetchColumn() === 0) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO plan_durations (months, label, active, created_at) VALUES (?, ?, 1, ?)');
        foreach ([1 => 'یک ماهه', 2 => 'دو ماهه', 3 => 'سه ماهه'] as $months => $label) {
            $stmt->execute([$months, $label, now()]);
        }
    }
    // نتیجه‌ی مهاجرت ثبت می‌شود: نسخه‌ی اسکیما و فهرست قیدهایی که به‌علت داده‌ی قدیمی ساخته نشدند
    // (خالی یعنی همه‌ی قیدها سالم‌اند؛ با نسخه‌ی بعدی اسکیما دوباره تلاش می‌شوند).
    $record = $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    $record->execute(['faq_seeded', '1']);
    $record->execute(['plan_durations_seeded', '1']);
    $record->execute(['schema_version', SB_SCHEMA_VERSION]);
    $record->execute(['schema_constraints', implode(',', $skippedConstraints)]);
    $record->execute(['schema_checked_at', now()]);
}
