<?php
/**
 * لایه‌ی یکپارچه‌ی مدیریت نماینده‌های پاسارگارد و نکسورا / NX.
 *
 * هر دو نوع نماینده با یک قرارداد واحد خوانده و ویرایش می‌شوند تا پنل مدیریت، ربات و
 * تمدید سفارش لازم نباشد تفاوت جدول‌ها و API دو پنل را بدانند. عملیات مدیر در audit log
 * ثبت می‌شود و رمز عبور یا توکن هرگز در آن نوشته نمی‌شود.
 */
declare(strict_types=1);

/* ------------------------------------------------------------ برچسب‌ها */

function reseller_kind_label(string $kind): string
{
    return match ($kind) {
        'pg' => 'پاسارگارد',
        'nx' => 'نکسورا / NX',
        default => '',
    };
}

/** برچسب فارسی وضعیت نماینده از روی ردیف فهرست یا جزئیات. */
function reseller_status_label(array $row): string
{
    $status = (string) ($row['status'] ?? '');
    if ($status === 'deleted') {
        return 'حذف‌شده';
    }
    if ($status === 'error') {
        return 'خطادار';
    }
    if ($status === 'creating') {
        return 'در حال ساخت';
    }
    if ($status === 'expired') {
        return 'منقضی';
    }
    if ($status === 'suspended' || (int) ($row['suspended'] ?? 0) === 1) {
        return 'تعلیق‌شده';
    }
    $expires = strtotime((string) ($row['expires_at'] ?? '')) ?: 0;
    if ($status === 'delivered' && $expires > 0 && $expires <= time()) {
        return 'منقضی';
    }
    return 'فعال';
}

/* ------------------------------------------------------------ ابزار داخلی */

function sb_reseller_table(string $kind): ?string
{
    return match ($kind) {
        'nx' => 'nx_resellers',
        'pg' => 'pg_resellers',
        default => null,
    };
}

function sb_reseller_panel_table(string $kind): ?string
{
    return match ($kind) {
        'nx' => 'nx_panels',
        'pg' => 'pg_panels',
        default => null,
    };
}

/** رکورد خام نماینده از جدول خودش؛ برای عملیات داخلی که به ستون‌های بیشتری نیاز دارد. */
function sb_reseller_raw(string $kind, int $id): ?array
{
    $table = sb_reseller_table($kind);
    return $table === null ? null : one('SELECT * FROM ' . $table . ' WHERE id = ?', [$id]);
}

/** ثبت عملیات مدیر؛ هدف و جزئیات بدون رمز و توکن نوشته می‌شود. */
function sb_reseller_audit(int $adminId, string $action, string $kind, array $row, string $details = ''): void
{
    audit_log_write($adminId, $action,
        $kind . ':' . (int) ($row['id'] ?? 0) . ' ' . (string) ($row['username'] ?? ''), $details);
}

function sb_reseller_error(string $error): array
{
    return ['ok' => false, 'error' => $error];
}

/**
 * بررسی مشترک پیش از عملیات: نوع و نماینده باید وجود داشته باشند و نماینده‌ی حذف‌شده
 * یا در حال ساخت ویرایش نمی‌شود. خروجی: ['row' => ?array, 'error' => string]
 */
function sb_reseller_guard(string $kind, int $id, bool $allowDeleted = false, bool $allowCreating = false): array
{
    if (sb_reseller_table($kind) === null) {
        return ['row' => null, 'error' => 'نوع نمایندگی معتبر نیست.'];
    }
    $row = sb_reseller_raw($kind, $id);
    if ($row === null) {
        return ['row' => null, 'error' => 'نماینده پیدا نشد.'];
    }
    if ((string) $row['status'] === 'deleted' && !$allowDeleted) {
        return ['row' => null, 'error' => 'این نماینده حذف شده است و امکان انجام این عملیات وجود ندارد.'];
    }
    if ((string) $row['status'] === 'creating' && !$allowCreating) {
        return ['row' => null, 'error' => 'ساخت این نمایندگی هنوز کامل نشده است؛ پس از کامل شدن ساخت دوباره تلاش کنید.'];
    }
    return ['row' => $row, 'error' => ''];
}

/** حجم بایتی را برای نمایش فارسی قالب‌بندی می‌کند؛ صفر یعنی ثبت نشده است. */
function sb_reseller_format_bytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '—';
    }
    $gb = $bytes / 1073741824;
    if ($gb >= 1) {
        return rtrim(rtrim(number_format($gb, 2, '.', ','), '0'), '.') . ' گیگابایت';
    }
    $mb = $bytes / 1048576;
    return rtrim(rtrim(number_format($mb, 1, '.', ','), '0'), '.') . ' مگابایت';
}

function sb_reseller_format_date(?string $datetime): string
{
    $ts = strtotime((string) $datetime) ?: 0;
    return $ts > 0 ? date('Y/m/d H:i', $ts) : 'ثبت نشده است';
}

/** آدرس ورود نماینده به پنل؛ پاسارگارد روی مسیر داشبورد باز می‌شود. */
function sb_reseller_panel_url(string $kind, string $url): string
{
    $url = rtrim(trim($url), '/');
    if ($url === '') {
        return '';
    }
    return $kind === 'pg' ? $url . '/dashboard/' : $url . '/';
}

/** نوع ستون‌های ردیف فهرست و جزئیات را برای مصرف‌کننده یکدست می‌کند. */
function sb_reseller_normalize_row(array $row, bool $extra = false): array
{
    $out = [
        'kind' => (string) ($row['kind'] ?? ''),
        'id' => (int) ($row['id'] ?? 0),
        'username' => (string) ($row['username'] ?? ''),
        'user_id' => (int) ($row['user_id'] ?? 0),
        'order_id' => (string) ($row['order_id'] ?? ''),
        'panel_id' => (int) ($row['panel_id'] ?? 0),
        'panel_name' => (string) ($row['panel_name'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'suspended' => (int) ($row['suspended'] ?? 0),
        'data_limit' => (int) ($row['data_limit'] ?? 0),
        'used_traffic' => (int) ($row['used_traffic'] ?? 0),
        'max_users' => (int) ($row['max_users'] ?? 0),
        'expires_at' => $row['expires_at'] ?? null,
        'created_at' => $row['created_at'] ?? null,
        'delivered_at' => $row['delivered_at'] ?? null,
        'synced_at' => $row['synced_at'] ?? null,
        'product_name' => (string) ($row['product_name'] ?? ''),
        'customer_name' => (string) ($row['customer_name'] ?? ''),
        'customer_username' => (string) ($row['customer_username'] ?? ''),
    ];
    if ($extra) {
        $out['panel_url'] = sb_reseller_panel_url($out['kind'], (string) ($row['panel_url'] ?? ''));
        $out['days'] = (int) ($row['days'] ?? 0);
        $out['last_error'] = (string) ($row['last_error'] ?? '');
    }
    return $out;
}

/** پرس‌وجوی یک نوع نماینده با نام پنل، محصول و مشتری؛ ستون‌های دو نوع برای UNION یکی است. */
function sb_reseller_select_sql(string $kind, bool $extra = false): string
{
    $table = sb_reseller_table($kind);
    $panelTable = sb_reseller_panel_table($kind);
    // هنگام تعلیق دستی نکسورا / NX تاریخ روی پنل گذشته است؛ تاریخ پایان واقعی همان تاریخ ذخیره‌شده است.
    $expires = $kind === 'nx'
        ? 'CASE WHEN r.suspended = 1 AND r.prev_expiry_at IS NOT NULL THEN r.prev_expiry_at ELSE r.expires_at END'
        : 'r.expires_at';
    $sql = "SELECT '" . $kind . "' AS kind, r.id, r.username, r.user_id, r.order_id, r.panel_id,
            pn.name AS panel_name, r.status, r.suspended, r.data_limit, r.used_traffic, r.max_users,
            " . $expires . " AS expires_at, r.created_at, r.delivered_at, r.synced_at,
            p.name AS product_name, u.first_name AS customer_name, u.username AS customer_username";
    if ($extra) {
        $sql .= ', pn.url AS panel_url, r.days, r.last_error';
    }
    return $sql . ' FROM ' . $table . ' r
        LEFT JOIN ' . $panelTable . ' pn ON pn.id = r.panel_id
        LEFT JOIN orders o ON o.id = r.order_id
        LEFT JOIN products p ON p.id = o.product_id
        LEFT JOIN users u ON u.user_id = r.user_id';
}

/** شرط‌های فیلتر فهرست برای یک نوع نماینده؛ خروجی: [شرط SQL, پارامترها] */
function sb_reseller_where(array $f): array
{
    $where = [];
    $params = [];
    $panelId = (int) ($f['panel_id'] ?? 0);
    if ($panelId > 0) {
        $where[] = 'r.panel_id = ?';
        $params[] = $panelId;
    }
    $status = (string) ($f['status'] ?? '');
    if ($status === 'active') {
        $where[] = "(r.status = 'delivered' AND r.suspended = 0 AND (r.expires_at IS NULL OR r.expires_at > NOW()))";
    } elseif ($status === 'expired') {
        $where[] = "(r.status = 'expired' OR (r.status = 'delivered' AND r.suspended = 0
                     AND r.expires_at IS NOT NULL AND r.expires_at <= NOW()))";
    } elseif ($status === 'suspended') {
        $where[] = "((r.suspended = 1 AND r.status NOT IN ('deleted', 'error', 'creating')) OR r.status = 'suspended')";
    } elseif ($status === 'error') {
        $where[] = "r.status = 'error'";
    }
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], ltrim($q, '@')) . '%';
        $where[] = '(r.username LIKE ? OR u.username LIKE ? OR u.first_name LIKE ?
                     OR CAST(r.user_id AS CHAR) LIKE ? OR r.order_id LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like);
    }
    return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $params];
}

/* ------------------------------------------------------------ فهرست و جزئیات */

/**
 * فهرست یکپارچه‌ی نماینده‌های هر دو نوع، تازه‌ترین اول.
 * فیلترها: q (نام کاربری نماینده یا مشتری، نام مشتری، شناسه‌ی کاربر یا شماره سفارش)،
 * kind (''|nx|pg)، panel_id (۰ یعنی همه؛ شناسه‌ی پنل دو جدول جدا است و با kind معنا دارد)،
 * status (''|active|expired|suspended|error). شماره‌ی صفحه از صفر شروع می‌شود.
 */
function reseller_list(array $f, int $page = 0, int $per = 10): array
{
    $kind = (string) ($f['kind'] ?? '');
    $kinds = in_array($kind, ['nx', 'pg'], true) ? [$kind] : ['nx', 'pg'];
    [$where, $params] = sb_reseller_where($f);
    $parts = [];
    $allParams = [];
    foreach ($kinds as $k) {
        $parts[] = sb_reseller_select_sql($k) . $where;
        $allParams = array_merge($allParams, $params);
    }
    $union = implode(' UNION ALL ', $parts);
    $total = (int) scalar('SELECT COUNT(*) FROM (' . $union . ') t', $allParams);
    $per = max(1, min(100, $per));
    $pages = max(1, (int) ceil($total / $per));
    $page = max(0, min($page, $pages - 1));
    $rows = rows('SELECT * FROM (' . $union . ') t
                  ORDER BY created_at IS NULL, created_at DESC, id DESC
                  LIMIT ' . $per . ' OFFSET ' . ($page * $per), $allParams);
    return [
        'rows' => array_map(static fn(array $r): array => sb_reseller_normalize_row($r), $rows),
        'total' => $total,
        'pages' => $pages,
        'page' => $page,
    ];
}

/** جزئیات یک نماینده؛ همان فیلدهای فهرست به‌همراه آدرس پنل، مدت پلن و آخرین خطا. */
function reseller_get(string $kind, int $id): ?array
{
    if (sb_reseller_table($kind) === null) {
        return null;
    }
    $row = one(sb_reseller_select_sql($kind, true) . ' WHERE r.id = ?', [$id]);
    return $row === null ? null : sb_reseller_normalize_row($row, true);
}

/* ------------------------------------------------------------ عملیات مدیر */

/** همگام‌سازی مصرف و وضعیت نماینده از پنل خودش. */
function reseller_sync(string $kind, int $id, int $adminId): array
{
    $guard = sb_reseller_guard($kind, $id, false, true);
    if ($guard['row'] === null) {
        return sb_reseller_error($guard['error']);
    }
    $result = $kind === 'nx' ? nx_sync_reseller($id) : pg_sync_reseller($id);
    sb_reseller_audit($adminId, 'reseller_sync', $kind, $guard['row'],
        !empty($result['ok']) ? 'همگام‌سازی موفق' : 'همگام‌سازی ناموفق: ' . (string) ($result['error'] ?? ''));
    if (empty($result['ok'])) {
        return sb_reseller_error((string) ($result['error'] ?? 'همگام‌سازی نماینده انجام نشد.'))
            + ['missing' => !empty($result['missing'])];
    }
    return ['ok' => true, 'error' => '', 'message' => 'اطلاعات نماینده از پنل به‌روز شد.',
        'row' => reseller_get($kind, $id)];
}

/** افزایش سهمیه‌ی نماینده به اندازه‌ی گیگابایت داده‌شده؛ سهمیه‌ی تازه جایگزین سهمیه‌ی قبلی نمی‌شود. */
function reseller_add_volume(string $kind, int $id, int|float $gb, int $adminId): array
{
    $guard = sb_reseller_guard($kind, $id);
    if ($guard['row'] === null) {
        return sb_reseller_error($guard['error']);
    }
    if ($gb <= 0 || $gb > 100000) {
        return sb_reseller_error('حجم افزایش سهمیه باید بیشتر از صفر و حداکثر ۱۰۰٬۰۰۰ گیگابایت باشد.');
    }
    // سهمیه‌ی فعلی از خود پنل خوانده می‌شود تا افزایش روی مقدار واقعی اعمال شود، نه مقدار کهنه‌ی ربات.
    $sync = $kind === 'nx' ? nx_sync_reseller($id) : pg_sync_reseller($id);
    if (empty($sync['ok'])) {
        sb_reseller_audit($adminId, 'reseller_add_volume', $kind, $guard['row'],
            'افزایش سهمیه ناموفق: ' . (string) ($sync['error'] ?? ''));
        return sb_reseller_error((string) ($sync['error'] ?? 'سهمیه‌ی فعلی نماینده از پنل خوانده نشد.'));
    }
    $row = sb_reseller_raw($kind, $id) ?? $guard['row'];
    $newLimit = (int) $row['data_limit'] + (int) round($gb * 1073741824);
    $result = $kind === 'nx'
        ? nx_update_reseller($id, ['data_limit_bytes' => $newLimit])
        : pg_update_reseller($id, ['data_limit_bytes' => $newLimit]);
    sb_reseller_audit($adminId, 'reseller_add_volume', $kind, $row,
        !empty($result['ok'])
            ? 'افزایش سهمیه: +' . $gb . ' گیگابایت؛ سهمیه‌ی تازه: ' . sb_reseller_format_bytes($newLimit)
            : 'افزایش سهمیه ناموفق: ' . (string) ($result['error'] ?? ''));
    if (empty($result['ok'])) {
        return sb_reseller_error((string) ($result['error'] ?? 'افزایش سهمیه‌ی نماینده انجام نشد.'));
    }
    return ['ok' => true, 'error' => '', 'data_limit' => $newLimit,
        'message' => 'سهمیه‌ی نماینده ' . $gb . ' گیگابایت افزایش یافت و به '
            . sb_reseller_format_bytes($newLimit) . ' رسید.'];
}

/** تعلیق دستی است یا نماینده به دلیل پایان اعتبار غیرفعال شده است؟ */
function sb_reseller_manual_suspended(string $kind, array $row): bool
{
    if ((int) ($row['suspended'] ?? 0) !== 1 && (string) ($row['status'] ?? '') !== 'suspended') {
        return false;
    }
    if ($kind === 'nx') {
        // در نکسورا / NX تعلیق دستی تاریخ قبلی دارد؛ انقضای طبیعی چنین تاریخی ندارد.
        return !empty($row['prev_expiry_at']);
    }
    return (string) ($row['status'] ?? '') !== 'expired';
}

/** تاریخ پایان اعتبار واقعی نماینده؛ هنگام تعلیق دستی نکسورا / NX همان تاریخ ذخیره‌شده است. */
function sb_reseller_effective_expiry(string $kind, array $row): int
{
    if ($kind === 'nx' && sb_reseller_manual_suspended($kind, $row)) {
        return strtotime((string) $row['prev_expiry_at']) ?: 0;
    }
    return strtotime((string) ($row['expires_at'] ?? '')) ?: 0;
}

/**
 * تمدید اعتبار نماینده به اندازه‌ی روز داده‌شده، از دیرترِ «اکنون» و «تاریخ پایان فعلی».
 * نماینده‌ی منقضی یا تعلیق‌شده به دلیل انقضا دوباره فعال می‌شود؛ تعلیق دستی مدیر سر جای خودش می‌ماند.
 */
function reseller_extend_days(string $kind, int $id, int $days, int $adminId): array
{
    $guard = sb_reseller_guard($kind, $id);
    if ($guard['row'] === null) {
        return sb_reseller_error($guard['error']);
    }
    if ($days < 1 || $days > 3650) {
        return sb_reseller_error('مدت تمدید باید بین ۱ تا ۳٬۶۵۰ روز باشد.');
    }
    $row = $guard['row'];
    if ($kind === 'nx') {
        // تاریخ پایان اعتبار نکسورا / NX روی خود پنل است و پیش از تمدید از پنل خوانده می‌شود.
        $sync = nx_sync_reseller($id);
        if (empty($sync['ok'])) {
            sb_reseller_audit($adminId, 'reseller_extend_days', $kind, $row,
                'تمدید ناموفق: ' . (string) ($sync['error'] ?? ''));
            return sb_reseller_error((string) ($sync['error'] ?? 'تاریخ پایان اعتبار نماینده از پنل خوانده نشد.'));
        }
        $row = sb_reseller_raw($kind, $id) ?? $row;
    }
    $manualSuspended = sb_reseller_manual_suspended($kind, $row);
    $newExpiry = max(time(), sb_reseller_effective_expiry($kind, $row)) + $days * 86400;
    $newExpiresAt = date('Y-m-d H:i:s', $newExpiry);

    if ($kind === 'nx' && $manualSuspended) {
        // نماینده تعلیق دستی است: تاریخ ذخیره‌شده جلو می‌رود و تعلیق روی پنل باقی می‌ماند.
        q('UPDATE nx_resellers SET prev_expiry_at = ?, days = days + ?, remind_3d_at = NULL, remind_end_at = NULL WHERE id = ?',
            [$newExpiresAt, $days, $id]);
    } elseif ($kind === 'nx') {
        $result = nx_update_reseller($id, ['expiry_unix' => $newExpiry]);
        if (empty($result['ok'])) {
            sb_reseller_audit($adminId, 'reseller_extend_days', $kind, $row,
                'تمدید ناموفق: ' . (string) ($result['error'] ?? ''));
            return sb_reseller_error((string) ($result['error'] ?? 'تمدید اعتبار نماینده انجام نشد.'));
        }
        q('UPDATE nx_resellers SET days = days + ?, remind_3d_at = NULL, remind_end_at = NULL WHERE id = ?',
            [$days, $id]);
    } else {
        $activate = !$manualSuspended
            && ((string) $row['status'] === 'expired' || (int) ($row['suspended'] ?? 0) === 1
                || sb_reseller_effective_expiry($kind, $row) <= time());
        if ($activate && (int) ($row['suspended'] ?? 0) === 1) {
            $result = pg_update_reseller($id, ['suspend' => false]);
            if (empty($result['ok'])) {
                sb_reseller_audit($adminId, 'reseller_extend_days', $kind, $row,
                    'تمدید ناموفق: ' . (string) ($result['error'] ?? ''));
                return sb_reseller_error((string) ($result['error'] ?? 'فعال‌سازی دوباره‌ی نماینده انجام نشد.'));
            }
        }
        q('UPDATE pg_resellers SET expires_at = ?, days = days + ?, remind_3d_at = NULL, remind_end_at = NULL'
            . ($activate ? ", status = 'delivered', suspended = 0" : '') . ' WHERE id = ?',
            [$newExpiresAt, $days, $id]);
        if ($activate) {
            q("UPDATE panels SET status = 'active' WHERE order_id = ? AND status = 'expired'",
                [(string) $row['order_id']]);
        }
    }
    sb_reseller_audit($adminId, 'reseller_extend_days', $kind, $row,
        'تمدید اعتبار: +' . $days . ' روز؛ تاریخ پایان تازه: ' . $newExpiresAt
        . ($manualSuspended ? '؛ تعلیق دستی باقی ماند' : ''));
    return ['ok' => true, 'error' => '', 'new_expires_at' => $newExpiresAt,
        'suspended' => $manualSuspended,
        'message' => 'اعتبار نماینده ' . $days . ' روز تمدید شد و تاریخ پایان آن به '
            . sb_reseller_format_date($newExpiresAt) . ' رسید.'
            . ($manualSuspended ? ' نماینده همچنان تعلیق‌شده است.' : '')];
}

/** تغییر سقف کاربر نماینده. */
function reseller_set_max_users(string $kind, int $id, int $n, int $adminId): array
{
    $guard = sb_reseller_guard($kind, $id);
    if ($guard['row'] === null) {
        return sb_reseller_error($guard['error']);
    }
    if ($n < 1 || $n > 100000) {
        return sb_reseller_error('سقف کاربر باید بین ۱ تا ۱۰۰٬۰۰۰ نفر باشد.');
    }
    $result = $kind === 'nx'
        ? nx_update_reseller($id, ['max_users' => $n])
        : pg_update_reseller($id, ['max_users' => $n]);
    sb_reseller_audit($adminId, 'reseller_set_max_users', $kind, $guard['row'],
        !empty($result['ok']) ? 'سقف کاربر تازه: ' . $n . ' نفر'
            : 'تغییر سقف کاربر ناموفق: ' . (string) ($result['error'] ?? ''));
    if (empty($result['ok'])) {
        return sb_reseller_error((string) ($result['error'] ?? 'تغییر سقف کاربر نماینده انجام نشد.'));
    }
    return ['ok' => true, 'error' => '', 'max_users' => $n,
        'message' => 'سقف کاربر نماینده به ' . number_format($n) . ' نفر تغییر کرد.'];
}

/** رمز فعلی نماینده از رکورد رمزنگاری‌شده؛ خالی یعنی قابل بازیابی نیست. */
function sb_reseller_password(string $kind, array $row): string
{
    return $kind === 'nx'
        ? nx_decrypt_value((string) ($row['password_enc'] ?? ''), 'nx-reseller-v1')
        : pg_decrypt_value((string) ($row['password_enc'] ?? ''));
}

/** ارسال مشخصات نماینده برای مشتری، با یک تلاش دوباره در صورت نرسیدن پیام. */
function sb_reseller_send_credentials(array $row, string $password): bool
{
    $text = reseller_credentials_text($row, $password);
    $sent = send_text((int) $row['user_id'], $text);
    if (empty($sent['ok'])) {
        $sent = send_text((int) $row['user_id'], $text);
    }
    return !empty($sent['ok']);
}

/** ساخت رمز تازه برای نماینده و ارسال مشخصات تازه برای مشتری. */
function reseller_reset_password(string $kind, int $id, int $adminId): array
{
    $guard = sb_reseller_guard($kind, $id);
    if ($guard['row'] === null) {
        return sb_reseller_error($guard['error']);
    }
    $result = $kind === 'nx'
        ? nx_update_reseller($id, ['password' => ''])
        : pg_update_reseller($id, ['password' => '']);
    if (empty($result['ok']) || (string) ($result['password'] ?? '') === '') {
        $error = (string) ($result['error'] ?? 'رمز تازه‌ی نماینده ساخته نشد.');
        sb_reseller_audit($adminId, 'reseller_reset_password', $kind, $guard['row'],
            'ریست رمز ناموفق: ' . $error);
        return sb_reseller_error($error);
    }
    $fresh = reseller_get($kind, $id) ?? sb_reseller_normalize_row($guard['row'] + ['kind' => $kind], true);
    $sent = sb_reseller_send_credentials($fresh, (string) $result['password']);
    sb_reseller_audit($adminId, 'reseller_reset_password', $kind, $guard['row'],
        'رمز تازه ساخته شد؛ ارسال مشخصات به مشتری: ' . ($sent ? 'موفق' : 'ناموفق'));
    return ['ok' => true, 'error' => '', 'sent' => $sent, 'delivery_failed' => !$sent,
        'message' => $sent
            ? 'رمز تازه ساخته و مشخصات تازه برای مشتری ارسال شد.'
            : 'رمز تازه ساخته شد، اما ارسال مشخصات به مشتری انجام نشد؛ از «ارسال دوباره‌ی مشخصات» استفاده کنید.'];
}

/** ارسال دوباره‌ی مشخصات فعلی نماینده برای مشتری. */
function reseller_resend_credentials(string $kind, int $id, int $adminId): array
{
    $guard = sb_reseller_guard($kind, $id);
    if ($guard['row'] === null) {
        return sb_reseller_error($guard['error']);
    }
    if ((string) $guard['row']['status'] === 'error') {
        return sb_reseller_error('ساخت این نمایندگی کامل نشده است؛ مشخصاتی برای ارسال وجود ندارد.');
    }
    $password = sb_reseller_password($kind, $guard['row']);
    if ($password === '') {
        return sb_reseller_error('رمز این نمایندگی قابل بازیابی نیست؛ از «ریست رمز» استفاده کنید.');
    }
    $fresh = reseller_get($kind, $id) ?? sb_reseller_normalize_row($guard['row'] + ['kind' => $kind], true);
    $sent = sb_reseller_send_credentials($fresh, $password);
    sb_reseller_audit($adminId, 'reseller_resend_credentials', $kind, $guard['row'],
        'ارسال دوباره‌ی مشخصات به مشتری: ' . ($sent ? 'موفق' : 'ناموفق'));
    if (!$sent) {
        return sb_reseller_error('ارسال مشخصات به مشتری انجام نشد؛ شاید مشتری ربات را مسدود کرده باشد.');
    }
    return ['ok' => true, 'error' => '', 'sent' => true,
        'message' => 'مشخصات نماینده برای مشتری ارسال شد.'];
}

/** تعلیق یا فعال‌سازی نماینده روی پنل خودش. */
function reseller_set_suspended(string $kind, int $id, bool $suspended, int $adminId): array
{
    $guard = sb_reseller_guard($kind, $id);
    if ($guard['row'] === null) {
        return sb_reseller_error($guard['error']);
    }
    $row = $guard['row'];
    $isSuspended = (int) ($row['suspended'] ?? 0) === 1 || (string) $row['status'] === 'suspended';
    if ($suspended === $isSuspended && ($suspended || (string) $row['status'] !== 'expired')) {
        return ['ok' => true, 'error' => '', 'already' => true, 'suspended' => $suspended,
            'message' => $suspended ? 'این نماینده از قبل تعلیق‌شده است.' : 'این نماینده فعال است و تعلیق نشده است.'];
    }
    if ($kind === 'pg' && !$suspended && sb_reseller_effective_expiry($kind, $row) <= time()
        && sb_reseller_effective_expiry($kind, $row) > 0) {
        return sb_reseller_error('اعتبار این نماینده به پایان رسیده است؛ برای فعال‌سازی، ابتدا آن را تمدید کنید.');
    }
    $result = $kind === 'nx'
        ? nx_update_reseller($id, ['suspend' => $suspended])
        : pg_update_reseller($id, ['suspend' => $suspended]);
    if (empty($result['ok'])) {
        sb_reseller_audit($adminId, 'reseller_set_suspended', $kind, $row,
            ($suspended ? 'تعلیق' : 'فعال‌سازی') . ' ناموفق: ' . (string) ($result['error'] ?? ''));
        return sb_reseller_error((string) ($result['error'] ?? 'تغییر وضعیت نماینده انجام نشد.'));
    }
    if ($kind === 'pg') {
        if ($suspended) {
            q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'",
                [(string) $row['order_id']]);
        } else {
            q("UPDATE pg_resellers SET status = 'delivered' WHERE id = ? AND status IN ('expired', 'suspended')", [$id]);
            q("UPDATE panels SET status = 'active' WHERE order_id = ? AND status = 'expired'",
                [(string) $row['order_id']]);
        }
    }
    $expiredRestore = !$suspended && !empty($result['expired']);
    sb_reseller_audit($adminId, 'reseller_set_suspended', $kind, $row,
        $suspended ? 'نماینده تعلیق شد' : 'نماینده فعال شد'
        . ($expiredRestore ? '؛ تاریخ پایان اعتبار آن گذشته است' : ''));
    return ['ok' => true, 'error' => '', 'suspended' => $suspended, 'expired' => $expiredRestore,
        'message' => $suspended
            ? 'نماینده تعلیق شد.'
            : ($expiredRestore
                ? 'تعلیق نماینده برداشته شد، اما تاریخ پایان اعتبار آن گذشته است؛ برای ادامه‌ی کار آن را تمدید کنید.'
                : 'نماینده فعال شد.')];
}

/** حذف نماینده از پنل خودش؛ رکورد آن در ربات با وضعیت حذف‌شده نگه داشته می‌شود. */
function reseller_delete(string $kind, int $id, int $adminId): array
{
    $guard = sb_reseller_guard($kind, $id, true, true);
    if ($guard['row'] === null) {
        return sb_reseller_error($guard['error']);
    }
    $row = $guard['row'];
    if ((string) $row['status'] === 'deleted') {
        return ['ok' => true, 'error' => '', 'already' => true, 'message' => 'این نماینده از قبل حذف شده است.'];
    }
    $result = $kind === 'nx'
        ? nx_update_reseller($id, ['delete' => true])
        : pg_update_reseller($id, ['delete' => true]);
    if (empty($result['ok']) && !empty($result['missing'])) {
        // نماینده روی پنل نیست؛ رکورد ربات هم حذف‌شده ثبت می‌شود تا در فهرست فعال نماند.
        q('UPDATE ' . sb_reseller_table($kind)
            . " SET status = 'deleted', suspended = 1, synced_at = ? WHERE id = ?", [now(), $id]);
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'",
            [(string) $row['order_id']]);
        $result = ['ok' => true, 'error' => '', 'missing' => true];
    }
    sb_reseller_audit($adminId, 'reseller_delete', $kind, $row,
        !empty($result['ok']) ? 'نماینده حذف شد' : 'حذف ناموفق: ' . (string) ($result['error'] ?? ''));
    if (empty($result['ok'])) {
        return sb_reseller_error((string) ($result['error'] ?? 'حذف نماینده انجام نشد.'));
    }
    return ['ok' => true, 'error' => '',
        'message' => !empty($result['missing'])
            ? 'نماینده روی پنل پیدا نشد و رکورد آن در ربات حذف‌شده ثبت شد.'
            : 'نماینده از پنل حذف شد.'];
}

/* ------------------------------------------------------------ متن مشخصات */

/**
 * متن مشخصات نمایندگی برای مشتری: آدرس پنل، نام کاربری، رمز، سهمیه و مصرف، سقف کاربر و پایان اعتبار.
 * بدون رمز، رمز پوشیده نشان داده می‌شود تا متن برای نمایش به مدیر هم امن باشد.
 */
function reseller_credentials_text(array $row, ?string $password = null): string
{
    $kind = (string) ($row['kind'] ?? '');
    $panelUrl = (string) ($row['panel_url'] ?? '');
    if ($panelUrl === '' && (int) ($row['panel_id'] ?? 0) > 0 && sb_reseller_panel_table($kind) !== null) {
        $panel = one('SELECT url FROM ' . sb_reseller_panel_table($kind) . ' WHERE id = ?',
            [(int) $row['panel_id']]);
        $panelUrl = sb_reseller_panel_url($kind, (string) ($panel['url'] ?? ''));
    }
    $lines = ['🔐 <b>مشخصات نمایندگی ' . h(reseller_kind_label($kind)) . '</b>', ''];
    if (trim((string) ($row['product_name'] ?? '')) !== '') {
        $lines[] = '📦 محصول: <b>' . h((string) $row['product_name']) . '</b>';
    }
    if (trim((string) ($row['panel_name'] ?? '')) !== '') {
        $lines[] = '🖥 پنل: <b>' . h((string) $row['panel_name']) . '</b>';
    }
    $lines[] = '🌐 آدرس ورود پنل: <code>' . h($panelUrl !== '' ? $panelUrl : 'ثبت نشده است') . '</code>';
    $lines[] = '👤 نام کاربری: <code>' . h((string) ($row['username'] ?? '')) . '</code>';
    $lines[] = '🔑 رمز عبور: <code>' . h($password !== null && $password !== '' ? $password : '••••••••') . '</code>';
    $lines[] = '💾 سهمیه: <b>' . sb_reseller_format_bytes((int) ($row['data_limit'] ?? 0)) . '</b>'
        . ' — مصرف‌شده: <b>' . ((int) ($row['used_traffic'] ?? 0) > 0
            ? sb_reseller_format_bytes((int) $row['used_traffic']) : '۰ گیگابایت') . '</b>';
    $lines[] = '👥 سقف کاربر: <b>' . number_format((int) ($row['max_users'] ?? 0)) . ' نفر</b>';
    $lines[] = '🗓 تاریخ پایان اعتبار: <b>' . sb_reseller_format_date($row['expires_at'] ?? null) . '</b>';
    $lines[] = '📌 وضعیت: <b>' . reseller_status_label($row) . '</b>';
    $lines[] = '';
    $lines[] = 'اطلاعات ورود را در اختیار دیگران نگذارید.';
    return implode("\n", $lines);
}

/* ------------------------------------------------------------ تمدید */

/**
 * محصولات فعال هم‌نوع و متصل به همان پنل، برای تمدید نماینده.
 * فقط محصولی برمی‌گردد که دسته‌بندی (plan) آن فعال باشد؛ حجم، مدت و سقف کاربر
 * همان نوع هم با کلیدهای data_gb، days و max_users کنار ستون‌های محصول می‌آید.
 */
function reseller_renew_products(string $kind, int $panelId): array
{
    if (sb_reseller_table($kind) === null || $panelId <= 0) {
        return [];
    }
    if (function_exists('plan_seed')) {
        plan_seed();
    }
    $enabled = $kind === 'nx' ? 'nx_enabled' : 'pg_enabled';
    $panelColumn = $kind === 'nx' ? 'nx_panel_id' : 'pg_panel_id';
    // محصول پاسارگارد قدیمی با pg_panel_id خالی به پنل پیش‌فرض وصل است و برای تمدید همان پنل هم معتبر است.
    $panelCond = 'p.' . $panelColumn . ' = ?';
    $params = [$panelId];
    if ($kind === 'pg' && function_exists('pg_default_panel')) {
        $default = pg_default_panel();
        if ($default !== null && (int) $default['id'] === $panelId) {
            $panelCond = '(p.pg_panel_id = ? OR p.pg_panel_id IS NULL OR p.pg_panel_id = 0)';
        }
    }
    $products = rows('SELECT p.* FROM products p
                      JOIN plan_durations d ON d.months = p.plan AND d.active = 1
                      WHERE p.' . $enabled . ' = 1 AND ' . $panelCond . '
                      ORDER BY p.plan ASC, p.price ASC, p.id ASC', $params);
    foreach ($products as &$product) {
        foreach (['id', 'plan', 'price', 'panel_limit', 'pg_enabled', 'pg_data_gb', 'pg_days', 'pg_max_users',
                     'nx_enabled', 'nx_data_gb', 'nx_days', 'nx_max_users', 'manual_approve'] as $key) {
            $product[$key] = (int) ($product[$key] ?? 0);
        }
        $product['nx_panel_id'] = (int) ($product['nx_panel_id'] ?? 0);
        $product['pg_panel_id'] = (int) ($product['pg_panel_id'] ?? 0);
        $product['kind'] = $kind;
        $product['panel_id'] = $panelId;
        $product['data_gb'] = (int) $product[$kind . '_data_gb'];
        $product['days'] = (int) $product[$kind . '_days'];
        $product['max_users'] = (int) $product[$kind . '_max_users'];
    }
    unset($product);
    return $products;
}

/** رکورد سرویس مشتری را فعال نگه می‌دارد و اگر رکوردی نباشد، آن را بدون رمز می‌سازد. */
function sb_reseller_ensure_active_panel(array $row, string $kind): void
{
    $existing = one('SELECT id FROM panels WHERE order_id = ?', [(string) $row['order_id']]);
    if ($existing !== null) {
        q("UPDATE panels SET status = 'active' WHERE id = ?", [(int) $existing['id']]);
        return;
    }
    $fresh = reseller_get($kind, (int) $row['id']);
    $title = trim((string) ($fresh['product_name'] ?? '')) !== ''
        ? (string) $fresh['product_name'] : 'نمایندگی ' . reseller_kind_label($kind);
    q('INSERT INTO panels (user_id, title, details, status, order_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [(int) $row['user_id'], $title,
            $fresh !== null ? reseller_credentials_text($fresh) : '', 'active', (string) $row['order_id'], now()]);
}

/**
 * اعمال تمدید سفارش روی همان نماینده: حجم سفارش به سهمیه اضافه و مدت آن از دیرترِ
 * «اکنون» و «تاریخ پایان فعلی» تمدید می‌شود، نماینده و رکورد سرویس مشتری فعال و
 * سفارش تکمیل می‌شود. اجرای دوباره روی سفارش تکمیل‌شده چیزی را دوباره اعمال نمی‌کند.
 */
function reseller_apply_renewal(array $order): array
{
    $orderId = trim((string) ($order['id'] ?? ''));
    if ($orderId === '') {
        return sb_reseller_error('شماره سفارش تمدید مشخص نیست.');
    }
    $lockName = 'simorgh_renew_' . substr(preg_replace('/[^A-Za-z0-9_-]/', '_', $orderId), 0, 48);
    if (!db_lock_acquire($lockName, 10)) {
        return sb_reseller_error('اعمال تمدید این سفارش هم‌اکنون در حال انجام است؛ چند لحظه دیگر دوباره تلاش کنید.');
    }
    try {
        return sb_reseller_apply_renewal_locked($orderId);
    } finally {
        db_lock_release($lockName);
    }
}

function sb_reseller_apply_renewal_locked(string $orderId): array
{
    $order = one('SELECT * FROM orders WHERE id = ?', [$orderId]);
    if ($order === null) {
        return sb_reseller_error('این سفارش پیدا نشد.');
    }
    if ((string) $order['status'] === 'completed') {
        return ['ok' => true, 'error' => '', 'already' => true,
            'message' => 'تمدید این سفارش قبلاً اعمال شده است.'];
    }
    if (in_array((string) $order['status'], ['rejected', 'cancelled', 'waiting_receipt'], true)) {
        return sb_reseller_error('پرداخت این سفارش تمدید تأیید نشده است و تمدید اعمال نشد.');
    }
    $kind = (string) ($order['renew_kind'] ?? '');
    $resellerId = (int) ($order['renew_reseller_id'] ?? 0);
    if (sb_reseller_table($kind) === null || $resellerId <= 0) {
        return sb_reseller_error('این سفارش به نماینده‌ای برای تمدید متصل نیست.');
    }
    $addGb = max(0, (int) ($order['snap_data_gb'] ?? 0));
    $addDays = max(0, (int) ($order['snap_days'] ?? 0));
    if ($addGb === 0 && $addDays === 0) {
        return sb_reseller_error('حجم و مدت تمدید این سفارش مشخص نیست.');
    }
    $row = sb_reseller_raw($kind, $resellerId);
    if ($row === null) {
        return sb_reseller_error('نماینده‌ی این سفارش تمدید پیدا نشد.');
    }
    if ((string) $row['status'] === 'deleted') {
        return sb_reseller_error('این نماینده حذف شده است و امکان تمدید آن وجود ندارد.');
    }
    if ((string) $row['status'] === 'creating') {
        return sb_reseller_error('ساخت این نمایندگی هنوز کامل نشده است؛ پس از کامل شدن ساخت، تمدید اعمال می‌شود.');
    }
    if ((int) $row['user_id'] !== (int) $order['user_id']) {
        return sb_reseller_error('این سفارش تمدید به نماینده‌ی مشتری دیگری متصل است و اعمال نشد.');
    }
    // سهمیه و تاریخ پایان فعلی از پنل خوانده می‌شود تا تمدید روی مقدار واقعی اعمال شود.
    $sync = $kind === 'nx' ? nx_sync_reseller($resellerId) : pg_sync_reseller($resellerId);
    if (empty($sync['ok'])) {
        return sb_reseller_error((string) ($sync['error'] ?? 'وضعیت نماینده از پنل خوانده نشد.'));
    }
    $row = sb_reseller_raw($kind, $resellerId) ?? $row;
    $newLimit = (int) $row['data_limit'] + $addGb * 1073741824;
    $baseExpiry = sb_reseller_effective_expiry($kind, $row);
    $newExpiry = $addDays > 0 ? max(time(), $baseExpiry) + $addDays * 86400 : $baseExpiry;
    $activate = $newExpiry > time();
    $newExpiresAt = $newExpiry > 0 ? date('Y-m-d H:i:s', $newExpiry) : null;

    if ($kind === 'nx') {
        $changes = [];
        if ($addGb > 0) {
            $changes['data_limit_bytes'] = $newLimit;
        }
        if ($activate && ($addDays > 0 || sb_reseller_manual_suspended($kind, $row)
                || (int) ($row['suspended'] ?? 0) === 1 || (string) $row['status'] === 'expired')) {
            $changes['expiry_unix'] = $newExpiry;
        }
        if ($changes !== []) {
            $result = nx_update_reseller($resellerId, $changes);
            if (empty($result['ok'])) {
                return sb_reseller_error((string) ($result['error'] ?? 'اعمال تمدید روی پنل انجام نشد.'));
            }
        }
    } else {
        $changes = [];
        if ($addGb > 0) {
            $changes['data_limit_bytes'] = $newLimit;
        }
        if ($activate && (int) ($row['suspended'] ?? 0) === 1) {
            $changes['suspend'] = false;
        }
        if ($changes !== []) {
            $result = pg_update_reseller($resellerId, $changes);
            if (empty($result['ok'])) {
                return sb_reseller_error((string) ($result['error'] ?? 'اعمال تمدید روی پنل انجام نشد.'));
            }
        }
    }

    $summary = ['✅ <b>تمدید نمایندگی ' . h(reseller_kind_label($kind)) . ' انجام شد</b>', '',
        '👤 نام کاربری: <code>' . h((string) $row['username']) . '</code>'];
    if ($addGb > 0) {
        $summary[] = '💾 افزایش حجم: <b>+' . number_format($addGb) . ' گیگابایت</b>';
        $summary[] = 'سهمیه‌ی تازه: <b>' . sb_reseller_format_bytes($newLimit) . '</b>'
            . ' — مصرف‌شده: <b>' . ((int) $row['used_traffic'] > 0
                ? sb_reseller_format_bytes((int) $row['used_traffic']) : '۰ گیگابایت') . '</b>';
    }
    if ($addDays > 0) {
        $summary[] = '🗓 تمدید اعتبار: <b>+' . number_format($addDays) . ' روز</b>';
        $summary[] = 'تاریخ پایان اعتبار تازه: <b>' . sb_reseller_format_date($newExpiresAt) . '</b>';
    }
    $summary[] = '📌 وضعیت: <b>' . ($activate ? 'فعال' : 'منقضی') . '</b>';
    $summaryText = implode("\n", $summary);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('UPDATE ' . sb_reseller_table($kind) . ' SET data_limit = ?, expires_at = ?, days = days + ?,'
            . ' remind_3d_at = NULL, remind_end_at = NULL, synced_at = ?'
            . ($activate ? ", status = 'delivered', suspended = 0" : '')
            . ($kind === 'nx' && $activate ? ', prev_expiry_at = NULL' : '')
            . ' WHERE id = ?',
            [$newLimit, $newExpiresAt, $addDays, now(), $resellerId]);
        if ($activate) {
            sb_reseller_ensure_active_panel($row, $kind);
        }
        $done = q("UPDATE orders SET status = 'completed', panel_details = ? WHERE id = ? AND status <> 'completed'",
            [$summaryText, $orderId]);
        if ($done->rowCount() !== 1) {
            throw new RuntimeException('وضعیت سفارش هنگام ثبت تمدید تغییر کرده بود.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot reseller_renewal] ' . $e->getMessage());
        return sb_reseller_error('تمدید روی پنل اعمال شد، اما ثبت نهایی آن در ربات انجام نشد؛ پیش از تلاش دوباره، وضعیت نماینده را بررسی کنید.');
    }

    $sent = send_text((int) $order['user_id'], $summaryText);
    if (empty($sent['ok'])) {
        $sent = send_text((int) $order['user_id'], $summaryText);
    }
    if (empty($sent['ok'])) {
        panel_notify_full_admins('⚠️ تمدید نمایندگی ' . reseller_kind_label($kind)
            . ' اعمال شد، اما پیام آن به مشتری نرسید.' . "\n"
            . 'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n"
            . 'نام کاربری: <code>' . h((string) $row['username']) . '</code>');
    }
    audit_log_write(0, 'reseller_renewal', $kind . ':' . $resellerId . ' ' . (string) $row['username'],
        'سفارش ' . $orderId . '؛ افزایش حجم: +' . $addGb . ' گیگابایت؛ تمدید اعتبار: +' . $addDays
        . ' روز؛ تاریخ پایان تازه: ' . (string) $newExpiresAt);
    return ['ok' => true, 'error' => '', 'sent' => !empty($sent['ok']),
        'added_gb' => $addGb, 'added_days' => $addDays,
        'data_limit' => $newLimit, 'new_expires_at' => $newExpiresAt,
        'message' => 'تمدید نماینده اعمال شد.'];
}

/* ------------------------------------------------------------ یادآوری پایان اعتبار */

/** شناسه‌ی مدیر اصلی و مدیران با دسترسی کامل؛ گیرندگان یادآوری پایان اعتبار. */
function sb_reseller_full_admin_ids(): array
{
    $ids = [(int) cfg('admin_id')];
    try {
        foreach (rows("SELECT user_id FROM admins WHERE role = 'full'") as $r) {
            $ids[] = (int) $r['user_id'];
        }
    } catch (Throwable $e) {
        error_log('[SimorghBot reseller reminders] ' . $e->getMessage());
    }
    return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
}

/**
 * یادآوری پایان اعتبار نماینده‌های تحویل‌شده: سه روز مانده به پایان و هنگام پایان اعتبار.
 * هر یادآوری با ثبت زمان ارسال فقط یک بار فرستاده می‌شود و تمدید نماینده آن را از نو فعال می‌کند.
 * خروجی: تعداد نماینده‌هایی که در این اجرا یادآوری گرفتند.
 */
function reseller_expiry_reminders(): int
{
    $adminIds = sb_reseller_full_admin_ids();
    $count = 0;
    foreach (['nx', 'pg'] as $kind) {
        $table = sb_reseller_table($kind);
        $panelTable = sb_reseller_panel_table($kind);
        $select = 'SELECT r.*, pn.name AS panel_name, p.name AS product_name,
                   u.first_name AS customer_name, u.username AS customer_username
                   FROM ' . $table . ' r
                   LEFT JOIN ' . $panelTable . ' pn ON pn.id = r.panel_id
                   LEFT JOIN orders o ON o.id = r.order_id
                   LEFT JOIN products p ON p.id = o.product_id
                   LEFT JOIN users u ON u.user_id = r.user_id ';
        $jobs = [
            ['column' => 'remind_3d_at',
             'where' => "r.status = 'delivered' AND r.suspended = 0 AND r.remind_3d_at IS NULL
                         AND r.expires_at > NOW() AND r.expires_at <= DATE_ADD(NOW(), INTERVAL 3 DAY)"],
            ['column' => 'remind_end_at',
             'where' => "r.status = 'delivered' AND r.suspended = 0 AND r.remind_end_at IS NULL
                         AND r.expires_at <= NOW() AND r.expires_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)"],
        ];
        foreach ($jobs as $job) {
            $list = rows($select . 'WHERE ' . $job['where'] . ' ORDER BY r.expires_at ASC LIMIT 100');
            foreach ($list as $row) {
                // ثبت زمان ارسال پیش از فرستادن پیام انجام می‌شود تا اجرای هم‌زمان یادآوری تکراری نسازد.
                $claimed = q('UPDATE ' . $table . ' SET ' . $job['column'] . ' = ? WHERE id = ? AND '
                    . $job['column'] . ' IS NULL', [now(), (int) $row['id']]);
                if ($claimed->rowCount() !== 1) {
                    continue;
                }
                $count++;
                $ended = $job['column'] === 'remind_end_at';
                $expiresTs = strtotime((string) $row['expires_at']) ?: time();
                $remainingDays = max(1, (int) ceil(($expiresTs - time()) / 86400));
                $customerText = ($ended
                        ? '⏰ <b>اعتبار نمایندگی ' . h(reseller_kind_label($kind)) . ' شما به پایان رسید</b>'
                        : '⏰ <b>یادآوری پایان اعتبار نمایندگی ' . h(reseller_kind_label($kind)) . '</b>')
                    . "\n\n"
                    . '👤 نام کاربری: <code>' . h((string) $row['username']) . '</code>' . "\n"
                    . ($row['panel_name'] ? '🖥 پنل: <b>' . h((string) $row['panel_name']) . '</b>' . "\n" : '')
                    . '🗓 تاریخ پایان اعتبار: <b>' . sb_reseller_format_date((string) $row['expires_at']) . '</b>' . "\n"
                    . ($ended
                        ? 'برای ادامه‌ی کار نمایندگی، آن را از داخل ربات تمدید کنید.'
                        : 'فقط <b>' . $remainingDays . ' روز</b> تا پایان اعتبار مانده است؛ برای جلوگیری از قطع شدن نمایندگی، آن را از داخل ربات تمدید کنید.');
                send_text((int) $row['user_id'], $customerText);
                $customer = trim((string) ($row['customer_name'] ?? ''));
                if (!empty($row['customer_username'])) {
                    $customer .= ($customer !== '' ? ' ' : '') . '@' . (string) $row['customer_username'];
                }
                $adminText = ($ended ? '⏰ اعتبار نمایندگی به پایان رسید' : '⏰ یادآوری پایان اعتبار نمایندگی')
                    . "\n" . 'نوع: <b>' . h(reseller_kind_label($kind)) . '</b>'
                    . "\n" . 'نام کاربری: <code>' . h((string) $row['username']) . '</code>'
                    . ($row['panel_name'] ? "\n" . 'پنل: <b>' . h((string) $row['panel_name']) . '</b>' : '')
                    . "\n" . 'مشتری: <b>' . h($customer !== '' ? $customer : '—') . '</b>'
                    . ' (<code>' . (int) $row['user_id'] . '</code>)'
                    . "\n" . 'شماره سفارش: <code>' . h((string) $row['order_id']) . '</code>'
                    . "\n" . 'تاریخ پایان اعتبار: <b>' . sb_reseller_format_date((string) $row['expires_at']) . '</b>';
                foreach ($adminIds as $adminId) {
                    send_text($adminId, $adminText);
                }
            }
        }
    }
    return $count;
}
