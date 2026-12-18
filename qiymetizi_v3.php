<?php
/**
 * Qiymətİzi — Tək fayllı PHP 8 + MySQL (XAMPP) Qiymət Müqayisəsi Platforması
 * Mağazalar: Kontakt Home, İrşad, Bytelecom, Soliton və Baku Electronics
 *
 * QURAŞDIRMA:
 * 1. Bu faylı C:\xampp\htdocs\qiymetizi.php (və ya C:\xampp\htdocs\qiymetizi\index.php) kimi yerləşdir.
 * 2. XAMPP Control Panel-də Apache və MySQL yanında Start bas.
 * 3. Brauzerdə aç: http://localhost/qiymetizi.php  (və ya http://localhost/qiymetizi/)
 * Baza (`qiymetizi`) və cədvəllər ilk açılışda avtomatik yaradılır; məhsullar yalnız real mənbələrdən idxal edilir.
 * Admin giriş: istifadəçi = admin | şifrə = admin123
 */

declare(strict_types=1);
ob_start();
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
mb_internal_encoding('UTF-8');
date_default_timezone_set('Asia/Baku');

// ======================== KONFİQURASİYA ========================
const DB_HOST = '127.0.0.1';
const DB_PORT = 3306;
const DB_NAME = 'qiymetizi';
const DB_USER = 'root';
const DB_PASS = '';

const ADMIN_USER = 'admin';
const ADMIN_PASS = 'admin123'; // İstəsən buradan dəyişə bilərsən
const APP_NAME   = 'Qiymətİzi';

// Avtomatik sinxron yalnız diaqnostikadan keçmiş mağazalar üçün açıqdır.
// (Kontakt: sitemap 403; İrşad: sitemap boş; Bytelecom/Soliton: JSON-LD qiymət tapılmadı.)
const SYNC_ENABLED_STORES   = ['bakuelectronics'];
const CATALOG_DELAY_MS      = 1000; // sorğular arası fasilə (mağaza serverinə yük salmamaq üçün)
const CATALOG_REFRESH_HOURS = 20;   // növbədə bitmiş məhsul bu qədər saatdan sonra yenidən yoxlanılır

// ======================== KÖMƏKÇİ FUNKSİYALAR ========================
function e(mixed $val): string
{
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money(float|int|string|null $val): string
{
    if ($val === null || $val === '') {
        return '—';
    }
    return number_format((float)$val, 2, '.', ' ') . ' ₼';
}

function slugify(string $text): string
{
    $map = [
        'ə' => 'e', 'Ə' => 'e', 'ğ' => 'g', 'Ğ' => 'g',
        'ı' => 'i', 'İ' => 'i', 'I' => 'i', 'ö' => 'o', 'Ö' => 'o',
        'ş' => 's', 'Ş' => 's', 'ü' => 'u', 'Ü' => 'u',
        'ç' => 'c', 'Ç' => 'c',
    ];
    $text = strtr($text, $map);
    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[^a-z0-9]+/u', '-', $text) ?? $text;
    $text = trim($text, '-');
    return $text !== '' ? substr($text, 0, 175) : ('item-' . substr(md5((string)microtime(true)), 0, 8));
}

function normalize_title(string $title): string
{
    $t = strtr($title, [
        'ə' => 'e', 'Ə' => 'e', 'ğ' => 'g', 'Ğ' => 'g',
        'ı' => 'i', 'İ' => 'i', 'I' => 'i', 'ö' => 'o', 'Ö' => 'o',
        'ş' => 's', 'Ş' => 's', 'ü' => 'u', 'Ü' => 'u',
        'ç' => 'c', 'Ç' => 'c',
    ]);
    $t = mb_strtolower($t, 'UTF-8');
    $noise = [
        'smartfon', 'mobil telefon', 'telefon', 'simsiz qulaqliq',
        'qulaqliq', 'noutbuk', 'planset', 'smart saat',
        'agilli saat', 'powerbank', 'portativ enerji yigan',
        'kontakt home', 'baku electronics', 'irsad', 'irshad',
        'qara', 'ag', 'goy', 'boz', 'mavi', 'yasil',
        'black', 'white', 'silver', 'gold', 'titanium', 'natural', 'blue', 'gray', 'grey', 'desert',
        'zemanetli', 'resmi', 'dual sim', 'esim', '5g', 'lte'
    ];
    foreach ($noise as $word) {
        $t = preg_replace('/\b' . preg_quote($word, '/') . '\b/u', ' ', $t) ?? $t;
    }
    $t = preg_replace('/[^a-z0-9]+/u', ' ', $t) ?? $t;
    return trim(preg_replace('/\s+/', ' ', $t) ?? '');
}

function normalize_store_slug(string $raw): string
{
    $s = strtr(trim($raw), [
        'ş' => 's', 'Ş' => 's', 'ə' => 'e', 'Ə' => 'e',
        'ı' => 'i', 'İ' => 'i', 'I' => 'i', 'ö' => 'o', 'Ö' => 'o',
        'ü' => 'u', 'Ü' => 'u', 'ğ' => 'g', 'Ğ' => 'g', 'ç' => 'c', 'Ç' => 'c',
    ]);
    $s = mb_strtolower($s, 'UTF-8');
    if (str_contains($s, 'kontakt')) {
        return 'kontakt';
    }
    if (str_contains($s, 'irshad') || str_contains($s, 'irsad')) {
        return 'irshad';
    }
    if (str_contains($s, 'bytelecom')) {
        return 'bytelecom';
    }
    if (str_contains($s, 'soliton')) {
        return 'soliton';
    }
    if (str_contains($s, 'baku')) {
        return 'bakuelectronics';
    }
    return preg_replace('/[^a-z0-9_-]/', '', $s) ?? '';
}

function safe_url(?string $url): string
{
    $u = trim((string)($url ?? ''));
    if ($u === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $u)) {
        return $u;
    }
    return '';
}

function parse_price(string $raw): ?float
{
    $s = trim($raw);
    if ($s === '' || preg_match('/^[-−]/u', $s)) {
        return null;
    }
    // Remove currency words and NBSP
    $s = str_replace(["\xC2\xA0", 'AZN', 'azn', '₼', 'manat', ' '], '', $s);
    if ($s === '' || preg_match('/^[-−]/u', $s)) {
        return null;
    }
    $s = preg_replace('/[^0-9,\.]/', '', $s) ?? '';
    if ($s === '') {
        return null;
    }
    $hasComma = str_contains($s, ',');
    $hasDot   = str_contains($s, '.');
    if ($hasComma && $hasDot) {
        if (strrpos($s, ',') > strrpos($s, '.')) {
            // 2.499,90
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } else {
            // 2,499.90
            $s = str_replace(',', '', $s);
        }
    } elseif ($hasComma) {
        $parts = explode(',', $s);
        $last = end($parts);
        if (count($parts) === 2 && strlen((string)$last) <= 2) {
            $s = str_replace(',', '.', $s);
        } else {
            $s = str_replace(',', '', $s);
        }
    } elseif ($hasDot) {
        $parts = explode('.', $s);
        $last = end($parts);
        if (count($parts) > 2 || (count($parts) === 2 && strlen((string)$last) === 3 && (int)$parts[0] > 0 && strlen($parts[0]) <= 2)) {
            $s = str_replace('.', '', $s);
        }
    }
    if (!is_numeric($s)) {
        return null;
    }
    $val = round((float)$s, 2);
    return ($val > 0 && $val < 1000000) ? $val : null;
}

function detect_brand_name(string $title): string
{
    $map = [
        'iphone' => 'Apple', 'airpods' => 'Apple', 'macbook' => 'Apple', 'ipad' => 'Apple', 'apple' => 'Apple',
        'galaxy' => 'Samsung', 'samsung' => 'Samsung',
        'anker' => 'Anker',
        'xiaomi' => 'Xiaomi', 'redmi' => 'Xiaomi', 'poco' => 'Xiaomi',
        'sony' => 'Sony',
        'baseus' => 'Baseus',
        'lenovo' => 'Lenovo', 'ideapad' => 'Lenovo', 'thinkpad' => 'Lenovo',
        'hp' => 'HP', 'pavilion' => 'HP', 'victus' => 'HP',
        'asus' => 'Asus', 'rog' => 'Asus', 'zenbook' => 'Asus',
        'huawei' => 'Huawei', 'honor' => 'Honor',
        'jbl' => 'JBL', 'dyson' => 'Dyson', 'logitech' => 'Logitech',
        'pixel' => 'Google', 'nothing' => 'Nothing', 'oneplus' => 'OnePlus',
    ];
    $low = mb_strtolower($title, 'UTF-8');
    foreach ($map as $kw => $brand) {
        if (preg_match('/\b' . preg_quote($kw, '/') . '\b/u', $low)) {
            return $brand;
        }
    }
    $words = preg_split('/\s+/', trim($title)) ?: [];
    $first = $words[0] ?? 'Digər';
    return mb_convert_case(mb_substr($first, 0, 24), MB_CASE_TITLE, 'UTF-8');
}

function detect_category_slug(string $title): array
{
    $low = mb_strtolower($title, 'UTF-8');
    if (preg_match('/(airpods|buds|qulaql|headphone|wh-1000|wf-1000|freebuds|earbuds)/u', $low)) {
        return ['qulaqliqlar', 'Qulaqlıqlar', 'headphones'];
    }
    if (preg_match('/(powerbank|power bank|powercore|bipow|charger|adapter|kabel|magsafe)/u', $low)) {
        return ['powerbank-aksesuar', 'Powerbank & Aksesuar', 'battery'];
    }
    if (preg_match('/(macbook|noutbuk|laptop|ideapad|thinkpad|pavilion|victus|zenbook|vivobook|legion|rog)/u', $low)) {
        return ['noutbuklar', 'Noutbuklar', 'laptop'];
    }
    if (preg_match('/(ipad|tab |planşet|planset|watch|saat|band )/u', $low)) {
        return ['planset-saat', 'Planşet & Saat', 'watch'];
    }
    if (preg_match('/(iphone|galaxy s|galaxy a|galaxy z|redmi|poco|xiaomi|pixel|honor|oneplus|nothing|smartfon|telefon)/u', $low)) {
        return ['smartfonlar', 'Smartfonlar', 'phone'];
    }
    return ['diger', 'Digər', 'box'];
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
    }
    return (string)$_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $token = (string)($_POST['csrf_token'] ?? '');
    if ($token === '' || !hash_equals(csrf_token(), $token)) {
        flash('error', 'Təhlükəsizlik tokeni (CSRF) etibarsızdır. Səhifəni yeniləyib təkrar yoxla.');
        $ref = str_replace(["\r", "\n"], '', trim((string)($_SERVER['HTTP_REFERER'] ?? '')));
        $target = '?page=home';
        if ($ref !== '' && !str_starts_with($ref, '//')) {
            $rp = parse_url($ref);
            $refScheme = strtolower((string)($rp['scheme'] ?? ''));
            $refHost   = strtolower((string)($rp['host'] ?? ''));
            $srvHost   = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
            if (($refScheme === '' && $refHost === '') || (in_array($refScheme, ['http', 'https'], true) && $srvHost !== '' && $refHost === $srvHost)) {
                $target = $ref;
            }
        }
        redirect_to($target);
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function pop_flashes(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($items) ? $items : [];
}

function is_admin(): bool
{
    return !empty($_SESSION['is_admin']);
}
function current_user_id(): int { return max(0, (int)($_SESSION['user_id'] ?? 0)); }
function current_user(PDO $pdo): ?array {
    $id=current_user_id(); if($id<=0) return null;
    $st=$pdo->prepare('SELECT id,display_name,email,created_at FROM users WHERE id=? LIMIT 1');
    $st->execute([$id]); $u=$st->fetch(); return $u ?: null;
}

function redirect_to(string $url): void
{
    // Strip CRLF
    $url = str_replace(["\r", "\n"], '', $url);
    header('Location: ' . $url);
    exit;
}

function get_setting(PDO $pdo, string $key, string $default = ''): string
{
    $st = $pdo->prepare('SELECT `val` FROM settings WHERE `k` = ? LIMIT 1');
    $st->execute([$key]);
    $row = $st->fetchColumn();
    return $row !== false ? (string)$row : $default;
}

function set_setting(PDO $pdo, string $key, string $val): void
{
    $st = $pdo->prepare('INSERT INTO settings (`k`, `val`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `val` = VALUES(`val`)');
    $st->execute([$key, $val]);
}

function icon_svg(string $name, int $size = 18): string
{
    $s = 'width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"';
    return match ($name) {
        'phone'      => "<svg $s><rect x='6' y='2' width='12' height='20' rx='2.5'/><line x1='12' y1='18' x2='12.01' y2='18'/></svg>",
        'headphones' => "<svg $s><path d='M3 18v-6a9 9 0 0 1 18 0v6'/><path d='M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z'/></svg>",
        'battery'    => "<svg $s><rect x='2' y='7' width='18' height='10' rx='2'/><line x1='22' y1='11' x2='22' y2='13'/><path d='M10 9l-2 3h4l-2 3'/></svg>",
        'laptop'     => "<svg $s><rect x='3' y='4' width='18' height='12' rx='2'/><line x1='2' y1='20' x2='22' y2='20'/></svg>",
        'watch'      => "<svg $s><rect x='6' y='6' width='12' height='12' rx='3'/><path d='M9 6V2h6v4M9 18v4h6v-4'/></svg>",
        'search'     => "<svg $s><circle cx='11' cy='11' r='7'/><line x1='21' y1='21' x2='16.65' y2='16.65'/></svg>",
        'shield'     => "<svg $s><path d='M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z'/><path d='M9 12l2 2 4-4'/></svg>",
        'alert'      => "<svg $s><path d='M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z'/><line x1='12' y1='9' x2='12' y2='13'/><line x1='12' y1='17' x2='12.01' y2='17'/></svg>",
        'trend-down' => "<svg $s><polyline points='23 18 13.5 8.5 8.5 13.5 1 6'/><polyline points='17 18 23 18 23 12'/></svg>",
        'trend-up'   => "<svg $s><polyline points='23 6 13.5 15.5 8.5 10.5 1 18'/><polyline points='17 6 23 6 23 12'/></svg>",
        'upload'     => "<svg $s><path d='M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4'/><polyline points='17 8 12 3 7 8'/><line x1='12' y1='3' x2='12' y2='15'/></svg>",
        'download'   => "<svg $s><path d='M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4'/><polyline points='7 10 12 15 17 10'/><line x1='12' y1='15' x2='12' y2='3'/></svg>",
        'bell'       => "<svg $s><path d='M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9'/><path d='M13.73 21a2 2 0 0 1-3.46 0'/></svg>",
        'bolt'       => "<svg $s><polygon points='13 2 3 14 12 14 11 22 21 10 12 10 13 2'/></svg>",
        default      => "<svg $s><rect x='4' y='4' width='16' height='16' rx='3'/><circle cx='12' cy='12' r='3'/></svg>",
    };
}

function placeholder_data_uri(string $categoryIcon, string $title): string
{
    $short = e(mb_substr($title, 0, 18, 'UTF-8'));
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="240" viewBox="0 0 320 240">'
         . '<rect width="320" height="240" fill="#f3f6fa"/>'
         . '<circle cx="160" cy="108" r="46" fill="#ffffff" stroke="#dce3ec" stroke-width="1.5"/>';
    $glyph = match ($categoryIcon) {
        'phone'      => '<rect x="145" y="83" width="30" height="50" rx="5" fill="none" stroke="#087f5b" stroke-width="2.5"/><line x1="158" y1="125" x2="162" y2="125" stroke="#087f5b" stroke-width="2.5" stroke-linecap="round"/>',
        'headphones' => '<path d="M138 118v-12a22 22 0 0 1 44 0v12" fill="none" stroke="#0284c7" stroke-width="2.8"/><rect x="134" y="114" width="10" height="18" rx="4" fill="#0284c7"/><rect x="176" y="114" width="10" height="18" rx="4" fill="#0284c7"/>',
        'battery'    => '<rect x="134" y="94" width="48" height="28" rx="5" fill="none" stroke="#d97706" stroke-width="2.5"/><rect x="184" y="103" width="5" height="10" rx="2" fill="#d97706"/><path d="M160 99l-7 10h8l-5 9" fill="none" stroke="#d97706" stroke-width="2.2" stroke-linejoin="round"/>',
        'laptop'     => '<rect x="134" y="89" width="52" height="33" rx="3" fill="none" stroke="#7c3aed" stroke-width="2.5"/><line x1="125" y1="127" x2="195" y2="127" stroke="#7c3aed" stroke-width="3" stroke-linecap="round"/>',
        'watch'      => '<rect x="144" y="90" width="32" height="36" rx="8" fill="none" stroke="#087f5b" stroke-width="2.5"/><path d="M150 90l2-12h16l2 12M150 126l2 12h16l2-12" fill="none" stroke="#087f5b" stroke-width="2"/>',
        default      => '<rect x="140" y="88" width="40" height="40" rx="8" fill="none" stroke="#68758b" stroke-width="2.5"/>',
    };
    $svg .= $glyph
          . '<text x="160" y="190" fill="#68758b" font-family="Segoe UI, Arial, sans-serif" font-size="13" text-anchor="middle">' . $short . '</text>'
          . '</svg>';
    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

// ======================== BAZA BAĞLANTISI VƏ AVTO-QURAŞDIRMA ========================
function init_db(): PDO
{
    try {
        $dsnServer = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4';
        $pdo = new PDO($dsnServer, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo->exec('USE `' . DB_NAME . '`');
    } catch (PDOException $ex) {
        render_db_error($ex->getMessage());
        exit;
    }

    $schema = [
        "CREATE TABLE IF NOT EXISTS settings (
            `k` VARCHAR(100) PRIMARY KEY,
            `val` TEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS stores (
            id INT AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(64) NOT NULL UNIQUE,
            name VARCHAR(120) NOT NULL,
            base_url VARCHAR(255) NOT NULL DEFAULT '',
            color VARCHAR(16) NOT NULL DEFAULT '#2EB37F',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS brands (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL UNIQUE,
            slug VARCHAR(120) NOT NULL UNIQUE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS categories (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL UNIQUE,
            slug VARCHAR(120) NOT NULL UNIQUE,
            icon VARCHAR(40) NOT NULL DEFAULT 'box'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS products (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            slug VARCHAR(190) NOT NULL UNIQUE,
            brand_id INT NULL,
            category_id INT NULL,
            image_url TEXT NULL,
            specs_json TEXT NULL,
            description TEXT NULL,
            is_demo TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_prod_brand FOREIGN KEY (brand_id) REFERENCES brands(id) ON DELETE SET NULL,
            CONSTRAINT fk_prod_cat FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS store_offers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            store_id INT NOT NULL,
            sku VARCHAR(120) NOT NULL,
            title VARCHAR(255) NOT NULL,
            price DECIMAL(10,2) NOT NULL,
            old_price DECIMAL(10,2) NULL,
            url TEXT NULL,
            image_url TEXT NULL,
            in_stock TINYINT(1) NOT NULL DEFAULT 1,
            last_checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_store_sku (store_id, sku),
            CONSTRAINT fk_offer_prod FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
            CONSTRAINT fk_offer_store FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS price_history (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            offer_id INT NOT NULL,
            price DECIMAL(10,2) NOT NULL,
            old_price DECIMAL(10,2) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_hist_offer_date (offer_id, recorded_at),
            CONSTRAINT fk_hist_offer FOREIGN KEY (offer_id) REFERENCES store_offers(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS price_alerts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            email VARCHAR(190) NOT NULL,
            target_price DECIMAL(10,2) NOT NULL,
            is_triggered TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_alert_prod FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS scraper_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            store_slug VARCHAR(64) NOT NULL DEFAULT '',
            url TEXT NOT NULL,
            status VARCHAR(32) NOT NULL,
            detected_price DECIMAL(10,2) NULL,
            method VARCHAR(64) NOT NULL DEFAULT '',
            message TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS catalog_queue (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            store_slug VARCHAR(64) NOT NULL,
            url TEXT NOT NULL,
            url_hash CHAR(40) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_error TEXT NULL,
            added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            checked_at DATETIME NULL,
            UNIQUE KEY uniq_catalog_url (store_slug, url_hash),
            INDEX idx_catalog_pending (store_slug, status, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS store_integrations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            store_slug VARCHAR(64) NOT NULL UNIQUE,
            endpoint TEXT NOT NULL,
            feed_format VARCHAR(10) NOT NULL DEFAULT 'json',
            items_path VARCHAR(255) NOT NULL DEFAULT '',
            auth_header VARCHAR(100) NOT NULL DEFAULT '',
            auth_prefix VARCHAR(100) NOT NULL DEFAULT '',
            field_map_json TEXT NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY, display_name VARCHAR(100) NOT NULL,
            email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS favorites (
            user_id INT NOT NULL, product_id INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, product_id),
            CONSTRAINT fk_fav_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_fav_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS site_events (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            event_type VARCHAR(40) NOT NULL,
            product_id INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_site_event_type_date (event_type, created_at),
            INDEX idx_site_event_product (product_id),
            CONSTRAINT fk_site_event_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($schema as $sql) {
        $pdo->exec($sql);
    }

    // Ensure 5 default stores always exist
    $stores = [
        ['kontakt', 'Kontakt Home', 'https://kontakt.az', '#F97316'],
        ['irshad', 'İrşad', 'https://irshad.az', '#2EB37F'],
        ['bytelecom', 'Bytelecom', 'https://bytelecom.az', '#8B5CF6'],
        ['soliton', 'Soliton', 'https://soliton.az', '#0EA5E9'],
        ['bakuelectronics', 'Baku Electronics', 'https://www.bakuelectronics.az', '#38BDF8'],
    ];
    $stStore = $pdo->prepare('INSERT IGNORE INTO stores (slug, name, base_url, color) VALUES (?, ?, ?, ?)');
    foreach ($stores as $row) {
        $stStore->execute($row);
    }

    // Demo catalogue records are intentionally preserved between requests.
    // The admin-only demo reset action explicitly replaces the catalogue when requested.
    set_setting($pdo, 'seeded', '1');

    return $pdo;
}

function get_or_create_brand(PDO $pdo, string $name): int
{
    $name = trim($name) !== '' ? trim($name) : 'Digər';
    $slug = slugify($name);
    $st = $pdo->prepare('SELECT id FROM brands WHERE slug = ? LIMIT 1');
    $st->execute([$slug]);
    $id = $st->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }
    $ins = $pdo->prepare('INSERT INTO brands (name, slug) VALUES (?, ?)');
    $ins->execute([$name, $slug]);
    return (int)$pdo->lastInsertId();
}

function get_or_create_category(PDO $pdo, string $slug, string $name, string $icon = 'box'): int
{
    $st = $pdo->prepare('SELECT id FROM categories WHERE slug = ? LIMIT 1');
    $st->execute([$slug]);
    $id = $st->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }
    $ins = $pdo->prepare('INSERT INTO categories (name, slug, icon) VALUES (?, ?, ?)');
    $ins->execute([$name, $slug, $icon]);
    return (int)$pdo->lastInsertId();
}


function seed_demo_catalog(PDO $pdo): int
{
    $categories = [
        'phones' => [
            'slug' => 'smartfonlar', 'name' => 'Smartfonlar', 'icon' => 'phone',
            'models' => [
                ['Samsung', 'Galaxy S25 Ultra'], ['Samsung', 'Galaxy S25+'], ['Samsung', 'Galaxy A56'],
                ['Apple', 'iPhone 16 Pro Max'], ['Apple', 'iPhone 16 Pro'], ['Apple', 'iPhone 16'],
                ['Xiaomi', '15 Ultra'], ['Xiaomi', '15'], ['Xiaomi', 'Redmi Note 14 Pro+'],
                ['POCO', 'X7 Pro'], ['HONOR', 'Magic7 Pro'], ['HONOR', '200 Pro'],
                ['Google', 'Pixel 9 Pro'], ['OnePlus', '13'], ['Motorola', 'Edge 50 Pro']
            ],
            'variants' => ['128 GB', '256 GB', '512 GB', '1 TB'],
            'base' => 699,
        ],
        'laptops' => [
            'slug' => 'noutbuklar', 'name' => 'Noutbuklar', 'icon' => 'laptop',
            'models' => [
                ['Apple', 'MacBook Air 13'], ['Apple', 'MacBook Pro 14'], ['ASUS', 'Zenbook 14 OLED'],
                ['ASUS', 'Vivobook 15'], ['ASUS', 'ROG Zephyrus G14'], ['Lenovo', 'IdeaPad Slim 5'],
                ['Lenovo', 'ThinkPad E14'], ['Lenovo', 'Legion 5'], ['HP', 'Pavilion 15'],
                ['HP', 'Victus 16'], ['Acer', 'Swift Go 14'], ['Acer', 'Nitro V 15'],
                ['Dell', 'Inspiron 15'], ['MSI', 'Thin 15'], ['Huawei', 'MateBook D 16']
            ],
            'variants' => ['16 GB RAM / 512 GB SSD', '16 GB RAM / 1 TB SSD', '32 GB RAM / 1 TB SSD', '32 GB RAM / 2 TB SSD'],
            'base' => 1199,
        ],
        'tvs' => [
            'slug' => 'televizorlar', 'name' => 'Televizorlar', 'icon' => 'tv',
            'models' => [
                ['Samsung', 'Crystal UHD'], ['Samsung', 'Neo QLED'], ['Samsung', 'OLED S90'],
                ['LG', 'UHD AI'], ['LG', 'QNED'], ['LG', 'OLED C4'],
                ['Sony', 'Bravia 3'], ['Sony', 'Bravia XR'], ['TCL', 'C655 QLED'],
                ['TCL', 'C755 Mini LED'], ['Hisense', 'A6N UHD'], ['Hisense', 'U7N Mini LED'],
                ['Philips', 'The One'], ['Xiaomi', 'TV A Pro'], ['Panasonic', '4K Smart TV']
            ],
            'variants' => ['43 düym', '50 düym', '55 düym', '65 düym'],
            'base' => 649,
        ],
        'washers' => [
            'slug' => 'paltaryuyan-masinlar', 'name' => 'Paltaryuyan maşınlar', 'icon' => 'washing-machine',
            'models' => [
                ['Samsung', 'EcoBubble'], ['Samsung', 'AI Control'], ['LG', 'Steam'],
                ['LG', 'Direct Drive'], ['Bosch', 'Serie 4'], ['Bosch', 'Serie 6'],
                ['Beko', 'SteamCure'], ['Beko', 'ProSmart Inverter'], ['Electrolux', 'PerfectCare'],
                ['Whirlpool', 'FreshCare'], ['Haier', 'I-Pro Series 5'], ['Indesit', 'Innex'],
                ['Candy', 'Smart Pro'], ['Hisense', 'PureJet'], ['Midea', 'HealthGuard']
            ],
            'variants' => ['7 kq', '8 kq', '9 kq', '10 kq'],
            'base' => 599,
        ],
    ];

    $pdo->beginTransaction();
    try {
        // Demo yenilənməsi yalnız əvvəlki demo məhsullarını əvəz edir.
        // Real/idxal edilmiş məhsullar, onların təklifləri və tarixçəsi toxunulmaz qalır.
        $pdo->exec('DELETE FROM products WHERE is_demo = 1');

        $demoStores = [
            ['demo-kataloq-a', 'Demo mağaza A · real deyil', '#7657D6'],
            ['demo-kataloq-b', 'Demo mağaza B · real deyil', '#0E9F86'],
            ['demo-kataloq-c', 'Demo mağaza C · real deyil', '#D97736'],
        ];
        $storeIds = [];
        $storeUpsert = $pdo->prepare("INSERT INTO stores (slug, name, base_url, color) VALUES (?, ?, 'http://localhost', ?)
            ON DUPLICATE KEY UPDATE name = VALUES(name), color = VALUES(color)");
        foreach ($demoStores as $demoStore) {
            $storeUpsert->execute($demoStore);
            $findStore = $pdo->prepare('SELECT id FROM stores WHERE slug = ? LIMIT 1');
            $findStore->execute([$demoStore[0]]);
            $storeIds[] = (int)$findStore->fetchColumn();
        }

        $insertProduct = $pdo->prepare('INSERT INTO products
            (title, slug, brand_id, category_id, image_url, specs_json, description, is_demo)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1)');
        $insertOffer = $pdo->prepare('INSERT INTO store_offers
            (product_id, store_id, sku, title, price, old_price, url, image_url, in_stock)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)');
        $insertHistory = $pdo->prepare('INSERT INTO price_history (offer_id, price, old_price, recorded_at) VALUES (?, ?, ?, ?)');

        $created = 0;
        foreach ($categories as $type => $cfg) {
            $categoryId = get_or_create_category($pdo, $cfg['slug'], $cfg['name'], $cfg['icon']);
            foreach ($cfg['models'] as $modelIndex => $model) {
                for ($variantIndex = 0; $variantIndex < 4; $variantIndex++) {
                    $n = ($modelIndex * 4) + $variantIndex + 1;
                    $brand = $model[0];
                    $variant = $cfg['variants'][$variantIndex];
                    $title = $brand . ' ' . $model[1] . ' · ' . $variant;
                    $brandId = get_or_create_brand($pdo, $brand);
                    $factor = 1 + (($modelIndex % 7) * 0.055) + ($variantIndex * 0.075);
                    $price = round($cfg['base'] * $factor, 2);

                    if ($type === 'phones') {
                        $ram = [8, 12, 12, 16][$variantIndex];
                        $specs = [
                            'Ekran' => ($modelIndex % 3 === 0 ? '6.8 düym AMOLED' : '6.7 düym OLED'),
                            'Prosessor' => ['Snapdragon 8 Elite', 'Dimensity 9400', 'A18 Pro', 'Tensor G4'][$modelIndex % 4],
                            'RAM' => $ram . ' GB', 'Daxili yaddaş' => $variant,
                            'Əsas kamera' => [50, 108, 200, 48][$modelIndex % 4] . ' MP',
                            'Batareya' => [4500, 5000, 5200, 5500][$modelIndex % 4] . ' mAh',
                            'Şarj' => [45, 67, 80, 100][$variantIndex] . ' W',
                            'Əməliyyat sistemi' => 'Android / iOS · demo konfiqurasiya',
                            'Şəbəkə' => '5G, Wi‑Fi 6E, Bluetooth 5.x',
                            'Zəmanət' => '12 ay (demo məlumatı)',
                        ];
                    } elseif ($type === 'laptops') {
                        $specs = [
                            'Ekran' => [14, 14, 15.6, 16][$modelIndex % 4] . ' düym IPS / OLED',
                            'Prosessor' => ['Intel Core Ultra 7', 'AMD Ryzen 7', 'Apple M3', 'Intel Core i7'][$modelIndex % 4],
                            'RAM' => $variant,
                            'Qrafika' => ($modelIndex % 3 === 0 ? 'NVIDIA GeForce RTX 4060' : 'İnteqrasiya olunmuş qrafika'),
                            'Yaddaş' => 'NVMe SSD',
                            'Batareya' => [50, 60, 70, 80][$variantIndex] . ' Wh',
                            'Əməliyyat sistemi' => 'Windows 11 / macOS · demo',
                            'Çəki' => [1.25, 1.45, 1.75, 2.1][$modelIndex % 4] . ' kq',
                            'Zəmanət' => '12 ay (demo məlumatı)',
                        ];
                    } elseif ($type === 'tvs') {
                        $specs = [
                            'Ekran ölçüsü' => $variant,
                            'Panel' => ['QLED', 'OLED', 'Mini LED', 'LED'][$modelIndex % 4],
                            'İcazə' => '4K UHD (3840 × 2160)',
                            'Yenilənmə tezliyi' => [60, 60, 120, 144][$variantIndex] . ' Hz',
                            'HDR' => 'HDR10+, Dolby Vision (modeldən asılıdır)',
                            'Smart TV' => ['Tizen', 'webOS', 'Google TV', 'VIDAA'][$modelIndex % 4],
                            'HDMI' => '3 × HDMI, eARC',
                            'Səs' => [20, 30, 40, 50][$variantIndex] . ' W',
                            'Zəmanət' => '12 ay (demo məlumatı)',
                        ];
                    } else {
                        $specs = [
                            'Tutum' => $variant,
                            'Maksimum sıxma' => [1000, 1200, 1400, 1600][$variantIndex] . ' dövr/dəq',
                            'Enerji sinfi' => ['A', 'A', 'A++', 'A+++'][$variantIndex],
                            'Mühərrik' => ($modelIndex % 2 === 0 ? 'Inverter Direct Drive' : 'Inverter'),
                            'Proqram sayı' => [12, 14, 15, 16][$variantIndex],
                            'Buxar funksiyası' => ($variantIndex >= 2 ? 'Var' : 'Modeldən asılıdır'),
                            'Səs səviyyəsi' => [76, 74, 72, 70][$variantIndex] . ' dB',
                            'Ölçülər' => '85 × 60 × 55 sm (təxmini)',
                            'Zəmanət' => '12 ay (demo məlumatı)',
                        ];
                    }

                    // Ten deliberately varied scenarios. All values are simulated demo data.
                    // Different discount depths prevent the catalogue from repeating a fixed 10% pattern.
                    $scenario = ($n + ($modelIndex * 3) + ($variantIndex * 5)) % 10;
                    $oldPrice = null;
                    $discountDepth = 0.06 + ((($n * 17 + $modelIndex * 11 + $variantIndex * 7) % 19) / 100);
                    if (in_array($scenario, [0, 1, 5, 7, 9], true)) {
                        $oldPrice = round($price * (1.08 + ((($n * 13) % 28) / 100)), 2);
                    }
                    if ($scenario === 1 || $scenario === 5 || $scenario === 7) {
                        $price = round($price * (1 - $discountDepth), 2);
                    }

                    $baseSlug = slugify($title);
                    $slug = $baseSlug . '-demo-' . strtolower($type) . '-' . $n;
                    $description = 'Qiymətİzi təqdimat kataloqu üçün yaradılmış nümunə məhsuldur. Ad, texniki göstəricilər, qiymət və tarixçə simulyasiyadır; real mağaza təklifi deyil.';
                    $insertProduct->execute([$title, $slug, $brandId, $categoryId, '', json_encode($specs, JSON_UNESCAPED_UNICODE), $description]);
                    $productId = (int)$pdo->lastInsertId();

                    $storePriceFactors = [0.98, 1.00, 1.035];
                    foreach ($storeIds as $storeIndex => $demoStoreId) {
                        $offerPrice = round($price * $storePriceFactors[$storeIndex], 2);
                        // Preserve the independently generated reference price and discount depth per product.
                        $offerOldPrice = $oldPrice !== null
                            ? round($oldPrice * $storePriceFactors[$storeIndex], 2)
                            : null;
                        $storeLetter = chr(65 + $storeIndex);
                        $sku = 'DEMO-' . strtoupper(substr($type, 0, 3)) . '-' . str_pad((string)$n, 3, '0', STR_PAD_LEFT) . '-' . $storeLetter;
                        $insertOffer->execute([$productId, $demoStoreId, $sku, $title, $offerPrice, $offerOldPrice, '', '']);
                        $offerId = (int)$pdo->lastInsertId();

                        // 35-day synthetic history with product/store-specific noise and distinct curve families.
                        // A deterministic pseudo-random wave keeps each regenerated catalogue reproducible,
                        // while different phases/amplitudes prevent identical-looking charts.
                        $seed = ($n * 7919) + (($modelIndex + 1) * 104729) + (($variantIndex + 3) * 1543) + (($storeIndex + 1) * 31337);
                        $phaseA = (($seed % 997) / 997) * 6.28318;
                        $phaseB = ((($seed * 7) % 991) / 991) * 6.28318;
                        $amp = 0.004 + ((($seed * 13) % 23) / 1000);
                        $startFactor = 1.0;
                        $endFactor = 1.0;
                        if ($scenario === 0) { $startFactor = 1.015; $endFactor = 1.012; }             // inflated old price
                        elseif ($scenario === 1) { $startFactor = 1 + $discountDepth; $endFactor = 1.0; } // genuine drop
                        elseif ($scenario === 2) { $startFactor = 1.16; $endFactor = 1.0; }              // gradual decline
                        elseif ($scenario === 3) { $startFactor = 0.88; $endFactor = 1.0; }              // steady rise
                        elseif ($scenario === 4) { $startFactor = 1.0; $endFactor = 1.0; }               // stable
                        elseif ($scenario === 5) { $startFactor = 1.20; $endFactor = 1.0; }              // sharp sale
                        elseif ($scenario === 6) { $startFactor = 0.94; $endFactor = 1.08; }             // rise then settle high
                        elseif ($scenario === 7) { $startFactor = 1.0 + $discountDepth; $endFactor = 1.0; } // partial discount
                        elseif ($scenario === 8) { $startFactor = 1.10; $endFactor = 0.96; }             // late drop
                        else { $startFactor = 0.96; $endFactor = 1.04; }                                 // rebound
                        for ($day = 34; $day >= 0; $day--) {
                            $progress = (34 - $day) / 34;
                            $linear = $startFactor + (($endFactor - $startFactor) * $progress);
                            $wave = sin(($progress * 6.28318 * (1.15 + (($seed % 5) * 0.19))) + $phaseA) * $amp;
                            $secondary = cos(($progress * 6.28318 * (2.1 + (($seed % 7) * 0.13))) + $phaseB) * ($amp * 0.42);
                            $event = 0.0;
                            if ($scenario === 5 && $progress > 0.58 && $progress < 0.82) $event = -0.045;
                            if ($scenario === 6 && $progress > 0.30 && $progress < 0.68) $event = 0.035;
                            if ($scenario === 8 && $progress > 0.72) $event = -0.055;
                            if ($scenario === 9 && $progress > 0.48) $event = 0.035;
                            $historyPrice = $offerPrice * ($linear + $wave + $secondary + $event);
                            if ($day === 0) $historyPrice = $offerPrice;
                            $historyPrice = round(max(1, $historyPrice), 2);
                            $recordedAt = date('Y-m-d H:i:s', time() - ($day * 86400));
                            $insertHistory->execute([$offerId, $historyPrice, $offerOldPrice, $recordedAt]);
                        }
                    }
                    $created++;
                }
            }
        }

        set_setting($pdo, 'demo_catalog_seeded_at', date('Y-m-d H:i:s'));
        $pdo->commit();
        invalidate_deal_cache($pdo);
        return $created;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}


function get_store_map(PDO $pdo): array
{
    $rows = $pdo->query('SELECT * FROM stores ORDER BY id ASC')->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $map[$r['slug']] = $r;
    }
    return $map;
}

// ======================== TARİXÇƏ ƏSASLI ENDİRİM YOXLAMASI ========================
function analyze_discount(array $offer, array $history): array
{
    $price = (float)$offer['price'];
    $oldPrice = ($offer['old_price'] !== null && (float)$offer['old_price'] > 0)
        ? (float)$offer['old_price'] : null;

    $allPrices = [];
    $previousPrices = [];
    $n = count($history);
    foreach ($history as $i => $entry) {
        $observed = (float)$entry['price'];
        if ($observed <= 0) continue;
        $allPrices[] = $observed;
        if ($i < $n - 1) $previousPrices[] = $observed;
    }
    if (!$allPrices) $allPrices[] = $price;
    if (!$previousPrices) $previousPrices = $allPrices;

    $avg35 = array_sum($allPrices) / count($allPrices);
    $min35 = min($allPrices);
    $max35 = max($allPrices);
    $prevAvg = array_sum($previousPrices) / count($previousPrices);
    $prevMax = max($previousPrices);
    $prevMin = min($previousPrices);

    $claimedPct = ($oldPrice !== null && $oldPrice > $price)
        ? round((($oldPrice - $price) / $oldPrice) * 100, 1) : 0.0;
    $realPct = ($prevAvg > 0) ? round((($prevAvg - $price) / $prevAvg) * 100, 1) : 0.0;

    $verdict = 'stable';
    $label = 'Stabil';
    $color = 'muted';
    $reason = 'Qiymətdə təsdiqlənmiş ciddi dəyişiklik yoxdur.';

    // A store's crossed-out/old price is only a claim, never proof of a discount.
    // Wait for at least 7 historical observations before judging a price movement.
    if ($n < 7) {
        $label = 'Yeni izləmə';
        $reason = 'Endirimi yoxlamaq üçün ən azı 7 qiymət müşahidəsi lazımdır. Mağazanın köhnə qiyməti təkbaşına sübut sayılmır.';
    } elseif ($oldPrice !== null && $oldPrice > $price
        && $n >= 14 && $claimedPct >= 7
        && $oldPrice > $prevMax * 1.045 && $realPct < 3.0) {
        $verdict = 'fake';
        $label = 'Saxta endirim ehtimalı';
        $color = 'red';
        $reason = sprintf(
            'Mağazanın göstərdiyi köhnə qiymət (%s) ən azı 14 müşahidəlik tarixçədə görünməyib. Tarixçəyə görə real azalma %.1f%%-dir.',
            money($oldPrice),
            $realPct
        );
    } elseif ($realPct >= 5.0 && $price <= $prevMin * 1.02) {
        $verdict = 'real';
        $label = 'Tarixçə ilə təsdiqlənən endirim';
        $color = 'green';
        $reason = sprintf(
            'Cari qiymət əvvəlki müşahidələrin ortalamasından %.1f%% aşağıdır və əvvəlki minimuma yaxındır.',
            $realPct
        );
    } elseif ($oldPrice !== null && $oldPrice > $price && $realPct >= 3.0) {
        $verdict = 'partial';
        $label = 'Qismən endirim';
        $color = 'amber';
        $reason = sprintf('Mağazanın elan etdiyi %.1f%% endirimin yalnız bir hissəsi qiymət tarixçəsində təsdiqlənir (faktiki fərq %.1f%%).', $claimedPct, $realPct);
    } elseif ($oldPrice !== null && $oldPrice > $price && $n >= 14 && $claimedPct >= 7) {
        $verdict = 'suspicious';
        $label = 'Endirim təsdiqlənməyib';
        $color = 'red';
        $reason = sprintf('Mağazanın elan etdiyi %.1f%% endirim 14 günlük müşahidə ilə təsdiqlənmir.', $claimedPct);
    } elseif ($prevAvg > 0 && $price <= $prevAvg * 0.95) {
        $verdict = 'real';
        $label = 'Əlverişli qiymət';
        $color = 'green';
        $reason = sprintf('Cari qiymət əvvəlki müşahidələrin ortalamasından %.1f%% aşağıdır.', $realPct);
    } elseif ($prevAvg > 0 && $price > $prevAvg * 1.04) {
        $verdict = 'high';
        $label = 'Bahalaşıb';
        $color = 'red';
        $reason = sprintf('Cari qiymət əvvəlki müşahidələrin ortalamasından %.1f%% bahadır.', abs($realPct));
    }

    // Additional analysis metrics make the result explainable, not just a red/green label.
    $variance = 0.0;
    foreach ($allPrices as $sample) {
        $variance += ($sample - $avg35) ** 2;
    }
    $volatilityPct = $avg35 > 0 ? (sqrt($variance / count($allPrices)) / $avg35) * 100 : 0.0;
    $rangePct = $avg35 > 0 ? (($max35 - $min35) / $avg35) * 100 : 0.0;
    $firstHalf = array_slice($allPrices, 0, max(1, (int)floor(count($allPrices) / 2)));
    $lastHalf = array_slice($allPrices, max(0, (int)floor(count($allPrices) / 2)));
    $firstAvg = $firstHalf ? array_sum($firstHalf) / count($firstHalf) : $avg35;
    $lastAvg = $lastHalf ? array_sum($lastHalf) / count($lastHalf) : $avg35;
    $trendPct = $firstAvg > 0 ? (($lastAvg - $firstAvg) / $firstAvg) * 100 : 0.0;
    $confidence = $n >= 28 ? 'Yüksək' : ($n >= 14 ? 'Orta' : ($n >= 7 ? 'Aşağı' : 'Yetərsiz'));

    if ($n >= 7) {
        $reason .= sprintf(
            ' Nəticə %d müşahidəyə əsaslanır; 35 günlük diapazon %s–%s, dəyişkənlik %.1f%%, etibarlılıq: %s.',
            $n,
            money($min35),
            money($max35),
            $volatilityPct,
            $confidence
        );
    }

    return [
        'verdict' => $verdict,
        'label' => $label,
        'color' => $color,
        'reason' => $reason,
        'claimed_pct' => $claimedPct,
        'real_pct' => $realPct,
        'avg_35' => round($avg35, 2),
        'prev_avg' => round($prevAvg, 2),
        'min_35' => round($min35, 2),
        'max_35' => round($max35, 2),
        'days_count' => $n,
        'volatility_pct' => round($volatilityPct, 2),
        'range_pct' => round($rangePct, 2),
        'trend_pct' => round($trendPct, 2),
        'confidence' => $confidence,
    ];
}

// ======================== MƏLUMAT YÜKLƏMƏ (BULK) ========================
function load_catalog_data(PDO $pdo, ?array $ids = null): array
{
    if ($ids !== null) {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return ['products' => [], 'offers' => [], 'histByOffer' => []];
        }
    }
    $idList = $ids === null ? '' : implode(',', $ids);
    $pWhere = $ids === null ? '' : " WHERE p.id IN ($idList)";
    $oWhere = $ids === null ? '' : " WHERE o.product_id IN ($idList)";
    $hExtra = $ids === null ? '' : " AND offer_id IN (SELECT id FROM store_offers WHERE product_id IN ($idList))";

    $products = $pdo->query(
        'SELECT p.*, b.name AS brand_name, b.slug AS brand_slug,
                c.name AS cat_name, c.slug AS cat_slug, c.icon AS cat_icon
         FROM products p
         LEFT JOIN brands b ON b.id = p.brand_id
         LEFT JOIN categories c ON c.id = p.category_id' . $pWhere . '
         ORDER BY p.id DESC'
    )->fetchAll();

    $offersRaw = $pdo->query(
        'SELECT o.*, s.slug AS store_slug, s.name AS store_name, s.color AS store_color
         FROM store_offers o
         JOIN stores s ON s.id = o.store_id' . $oWhere . '
         ORDER BY o.price ASC'
    )->fetchAll();

    $histRows = $pdo->query(
        'SELECT offer_id, price, old_price, recorded_at
         FROM price_history
         WHERE recorded_at >= DATE_SUB(CURDATE(), INTERVAL 34 DAY)' . $hExtra . '
         ORDER BY recorded_at ASC, id ASC'
    )->fetchAll();

    $histByOffer = [];
    foreach ($histRows as $h) {
        $histByOffer[(int)$h['offer_id']][] = $h;
    }

    $offersByProd = [];
    foreach ($offersRaw as $of) {
        $oid = (int)$of['id'];
        $of['history']  = $histByOffer[$oid] ?? [];
        $of['analysis'] = analyze_discount($of, $of['history']);
        $offersByProd[(int)$of['product_id']][] = $of;
    }

    $enriched = [];
    foreach ($products as $p) {
        $pid = (int)$p['id'];
        $ofs = $offersByProd[$pid] ?? [];
        $p['offers'] = $ofs;
        $p['specs'] = json_decode((string)($p['specs_json'] ?? '{}'), true);
        if (!is_array($p['specs'])) {
            $p['specs'] = [];
        }
        if (!empty($ofs)) {
            $p['min_price']   = (float)$ofs[0]['price'];
            $p['max_price']   = (float)$ofs[count($ofs) - 1]['price'];
            $p['best_offer']  = $ofs[0];
            $p['store_count'] = count($ofs);
            $p['spread']      = round($p['max_price'] - $p['min_price'], 2);
            // Determine dominant badges
            $p['has_fake'] = false;
            $p['has_real'] = false;
            $p['best_real_pct'] = -999.0;
            $p['worst_fake_gap'] = 0.0;
            foreach ($ofs as $o) {
                $v = $o['analysis']['verdict'];
                if ($v === 'fake' || $v === 'suspicious') {
                    $p['has_fake'] = true;
                    $gap = max(0, $o['analysis']['claimed_pct'] - max(0, $o['analysis']['real_pct']));
                    if ($gap > $p['worst_fake_gap']) {
                        $p['worst_fake_gap'] = $gap;
                    }
                }
                if ($v === 'real') {
                    $p['has_real'] = true;
                }
                if ($o['analysis']['real_pct'] > $p['best_real_pct']) {
                    $p['best_real_pct'] = $o['analysis']['real_pct'];
                }
            }
            if ($p['image_url'] === '' || $p['image_url'] === null) {
                foreach ($ofs as $o) {
                    if (!empty($o['image_url'])) {
                        $p['image_url'] = $o['image_url'];
                        break;
                    }
                }
            }
        } else {
            $p['min_price'] = null;
            $p['max_price'] = null;
            $p['best_offer'] = null;
            $p['store_count'] = 0;
            $p['spread'] = 0;
            $p['has_fake'] = false;
            $p['has_real'] = false;
            $p['best_real_pct'] = -999.0;
            $p['worst_fake_gap'] = 0.0;
        }
        $enriched[] = $p;
    }

    if ($ids !== null) {
        // SQL-dən gələn səhifə sırasını saxla
        $pos = array_flip($ids);
        usort($enriched, fn(array $a, array $b): int => ($pos[(int)$a['id']] ?? 0) <=> ($pos[(int)$b['id']] ?? 0));
    }

    return ['products' => $enriched, 'offers' => $offersRaw, 'histByOffer' => $histByOffer];
}

// ======================== ENDİRİM KEŞİ VƏ ANA SƏHİFƏ SORĞUSU ========================
// Endirim analizi bütün məhsullar üzərində deyil, son yenilənən endirimli 400 məhsul üzərində aparılır
// və nəticə 10 dəqiqəlik settings cədvəlində keşlənir (minlərlə məhsulda saytı yavaşlatmamaq üçün).
function invalidate_deal_cache(PDO $pdo): void
{
    $pdo->prepare("DELETE FROM settings WHERE `k` = 'deal_cache'")->execute();
}

function get_deal_cache(PDO $pdo, bool $force = false): array
{
    if (!$force) {
        $raw = get_setting($pdo, 'deal_cache', '');
        $c = $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($c) && (time() - (int)($c['ts'] ?? 0)) < 600) {
            return $c;
        }
    }
    $ids = $pdo->query(
        'SELECT product_id FROM (
            SELECT o.product_id, MAX(o.last_checked_at) AS lc
            FROM store_offers o
            WHERE o.old_price IS NOT NULL AND o.old_price > o.price
            GROUP BY o.product_id
            UNION
            SELECT o.product_id, MAX(o.last_checked_at) AS lc
            FROM store_offers o
            JOIN price_history ph ON ph.offer_id = o.id
                AND ph.recorded_at >= DATE_SUB(CURDATE(), INTERVAL 34 DAY)
            GROUP BY o.product_id, o.id, o.price
            HAVING COUNT(ph.id) >= 3 AND o.price <= MAX(ph.price) * 0.95
         ) t
         GROUP BY product_id
         ORDER BY MAX(lc) DESC
         LIMIT 400'
    )->fetchAll(PDO::FETCH_COLUMN);
    $ids = array_map('intval', $ids);
    $data = load_catalog_data($pdo, $ids);
    $cache = ['ts' => time(), 'ids' => $ids, 'real' => [], 'fake' => [], 'real_offers' => 0, 'fake_offers' => 0];
    foreach ($data['products'] as $p) {
        $pid = (int)$p['id'];
        foreach ($p['offers'] as $o) {
            $an = $o['analysis'];
            if ($an['verdict'] === 'real') {
                $cache['real_offers']++;
                $cache['real'][$pid] = max($cache['real'][$pid] ?? -999.0, (float)$an['real_pct']);
            } elseif (in_array($an['verdict'], ['fake', 'suspicious'], true)) {
                $cache['fake_offers']++;
                $gap = max(0.0, (float)$an['claimed_pct'] - max(0.0, (float)$an['real_pct']));
                $cache['fake'][$pid] = max($cache['fake'][$pid] ?? 0.0, $gap);
            }
        }
    }
    arsort($cache['real']);
    arsort($cache['fake']);
    set_setting($pdo, 'deal_cache', json_encode($cache));
    return $cache;
}

/** Ana səhifə üçün süzgəc + sıralama + səhifələmə (SQL səviyyəsində). Qaytarır: [id-lər, cəmi, istifadə olunan səhifə] */
function home_product_ids(PDO $pdo, array $f, int $page, int $perPage): array
{
    $where = [];
    $params = [];
    if (($f['q'] ?? '') !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string)$f['q']) . '%';
        $where[] = '(p.title LIKE ? OR b.name LIKE ?)';
        $params[] = $like;
        $params[] = $like;
    }
    if (($f['cat'] ?? '') !== '') {
        $where[] = 'c.slug = ?';
        $params[] = (string)$f['cat'];
    }
    if (($f['brand'] ?? '') !== '') {
        $where[] = 'b.slug = ?';
        $params[] = (string)$f['brand'];
    }
    if (($f['store'] ?? '') !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM store_offers o2 JOIN stores s2 ON s2.id = o2.store_id WHERE o2.product_id = p.id AND s2.slug = ?)';
        $params[] = (string)$f['store'];
    }

    $sort = (string)($f['sort'] ?? 'cheapest');
    $deal = (string)($f['deal'] ?? '');
    $wantReal = ($sort === 'real_deal') || ($sort !== 'fake_risk' && $deal === 'real');
    $wantFake = ($sort === 'fake_risk') || ($sort !== 'real_deal' && $deal === 'fake');
    $dealSet = null;
    if ($wantReal || $wantFake) {
        $cache = get_deal_cache($pdo);
        $dealSet = array_map('intval', array_keys($wantReal ? $cache['real'] : $cache['fake']));
        if (!$dealSet) {
            return [[], 0, 1];
        }
        $where[] = 'p.id IN (' . implode(',', $dealSet) . ')';
    }

    if ($dealSet !== null && ($sort === 'real_deal' || $sort === 'fake_risk')) {
        $orderBy = 'FIELD(p.id, ' . implode(',', $dealSet) . ')';
    } else {
        $orderBy = match ($sort) {
            'price_desc' => '(minp IS NULL) ASC, minp DESC',
            'spread'     => '(spread IS NULL) ASC, spread DESC',
            'newest'     => 'p.id DESC',
            default      => '(minp IS NULL) ASC, minp ASC',
        };
    }

    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $from = ' FROM products p LEFT JOIN brands b ON b.id = p.brand_id LEFT JOIN categories c ON c.id = p.category_id';

    $cnt = $pdo->prepare('SELECT COUNT(*)' . $from . $whereSql);
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();

    $perPage = max(1, $perPage);
    $page = max(1, min($page, max(1, (int)ceil($total / $perPage))));
    $offset = ($page - 1) * $perPage;

    $st = $pdo->prepare(
        'SELECT p.id,
                (SELECT MIN(o.price) FROM store_offers o WHERE o.product_id = p.id) AS minp,
                (SELECT MAX(o.price) - MIN(o.price) FROM store_offers o WHERE o.product_id = p.id) AS spread'
        . $from . $whereSql . ' ORDER BY ' . $orderBy . ', p.id DESC LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset
    );
    $st->execute($params);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    return [$ids, $total, $page];
}

// ======================== CSV İDXAL MÜHƏRRİKİ ========================
function import_csv_content(PDO $pdo, string $rawCsv, bool $autoLink = true): array
{
    $report = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
    // Strip UTF-8 BOM
    if (str_starts_with($rawCsv, "\xEF\xBB\xBF")) {
        $rawCsv = substr($rawCsv, 3);
    }
    $rawCsv = str_replace(["\r\n", "\r"], "\n", trim($rawCsv));
    if ($rawCsv === '') {
        $report['errors'][] = 'CSV məzmunu boşdur.';
        return $report;
    }

    $lines = explode("\n", $rawCsv);
    $firstLine = $lines[0] ?? '';
    // Auto-detect delimiter
    $counts = [
        ','  => substr_count($firstLine, ','),
        ';'  => substr_count($firstLine, ';'),
        "\t" => substr_count($firstLine, "\t"),
    ];
    arsort($counts);
    $delimiter = (string)array_key_first($counts);
    if ($counts[$delimiter] === 0) {
        $delimiter = ',';
    }

    $fp = fopen('php://temp', 'r+');
    if ($fp === false) {
        $report['errors'][] = 'Müvəqqəti yaddaş açıla bilmədi.';
        return $report;
    }
    fwrite($fp, $rawCsv);
    rewind($fp);

    $headersRaw = fgetcsv($fp, 0, $delimiter, '"', '\\');
    if (!is_array($headersRaw) || empty($headersRaw)) {
        fclose($fp);
        $report['errors'][] = 'CSV başlıq sətri oxuna bilmədi.';
        return $report;
    }

    $headers = [];
    foreach ($headersRaw as $idx => $h) {
        $headers[$idx] = mb_strtolower(trim((string)$h), 'UTF-8');
    }

    $required = ['store_slug', 'sku', 'title', 'price'];
    foreach ($required as $req) {
        if (!in_array($req, $headers, true)) {
            fclose($fp);
            $report['errors'][] = "Məcburi sütun çatışmır: '{$req}'. Gözlənilən sütunlar: store_slug,sku,title,price,old_price,url,image_url";
            return $report;
        }
    }

    $storeMap = get_store_map($pdo);

    // Preload normalized products for auto-linking
    $prodNormMap = [];
    if ($autoLink) {
        $allProds = $pdo->query('SELECT id, title FROM products WHERE is_demo = 0')->fetchAll();
        foreach ($allProds as $ap) {
            $norm = normalize_title((string)$ap['title']);
            if ($norm !== '') {
                $prodNormMap[$norm] = (int)$ap['id'];
            }
        }
    }

    $rowNum = 1;
    $findOffer = $pdo->prepare('SELECT id, product_id, price FROM store_offers WHERE store_id = ? AND sku = ? LIMIT 1');
    $updOffer  = $pdo->prepare(
        "UPDATE store_offers
         SET title = ?, price = ?, old_price = ?,
             url = COALESCE(NULLIF(?, ''), url),
             image_url = COALESCE(NULLIF(?, ''), image_url),
             in_stock = 1, last_checked_at = NOW()
         WHERE id = ?"
    );
    $lastHist  = $pdo->prepare(
        'SELECT price, (DATE(recorded_at) = CURDATE()) AS is_today FROM price_history WHERE offer_id = ? ORDER BY id DESC LIMIT 1'
    );
    $insOffer  = $pdo->prepare(
        'INSERT INTO store_offers (product_id, store_id, sku, title, price, old_price, url, image_url, in_stock, last_checked_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())'
    );
    $insHist   = $pdo->prepare(
        'INSERT INTO price_history (offer_id, price, old_price, recorded_at) VALUES (?, ?, ?, NOW())'
    );
    $insProd   = $pdo->prepare(
        'INSERT INTO products (title, slug, brand_id, category_id, image_url, specs_json, description, is_demo)
         VALUES (?, ?, ?, ?, ?, ?, ?, 0)'
    );

    while (($row = fgetcsv($fp, 0, $delimiter, '"', '\\')) !== false) {
        $rowNum++;
        // Skip empty lines
        if (count($row) === 1 && trim((string)$row[0]) === '') {
            continue;
        }
        $data = [];
        foreach ($headers as $i => $hName) {
            $data[$hName] = trim((string)($row[$i] ?? ''));
        }

        $storeSlug = normalize_store_slug($data['store_slug'] ?? '');
        $sku       = trim((string)($data['sku'] ?? ''));
        $title     = trim((string)($data['title'] ?? ''));
        $price     = parse_price((string)($data['price'] ?? ''));
        $oldPrice  = parse_price((string)($data['old_price'] ?? ''));
        $url       = safe_url($data['url'] ?? '');
        $imageUrl  = safe_url($data['image_url'] ?? '');

        if (!isset($storeMap[$storeSlug])) {
            $report['skipped']++;
            $report['errors'][] = "Sətir {$rowNum}: Naməlum store_slug ('" . ($data['store_slug'] ?? '') . "'). Yalnız: kontakt, irshad, bytelecom, soliton, bakuelectronics";
            continue;
        }
        if ($sku === '' || $title === '') {
            $report['skipped']++;
            $report['errors'][] = "Sətir {$rowNum}: 'sku' və ya 'title' boşdur.";
            continue;
        }
        if ($price === null) {
            $report['skipped']++;
            $report['errors'][] = "Sətir {$rowNum}: Qiymət oxuna bilmədi ('" . ($data['price'] ?? '') . "').";
            continue;
        }
        if ($oldPrice !== null && $oldPrice <= 0) {
            $oldPrice = null;
        }

        $storeId = (int)$storeMap[$storeSlug]['id'];
        $findOffer->execute([$storeId, $sku]);
        $existing = $findOffer->fetch();

        if ($existing) {
            $oid = (int)$existing['id'];
            $updOffer->execute([$title, $price, $oldPrice, $url, $imageUrl, $oid]);
            $lastHist->execute([$oid]);
            $lh = $lastHist->fetch();
            if (!$lh || (int)$lh['is_today'] !== 1 || (float)$lh['price'] !== (float)$price) {
                $insHist->execute([$oid, $price, $oldPrice]);
            }
            $report['updated']++;
        } else {
            // Find or create canonical product
            $norm = normalize_title($title);
            $prodId = null;
            if ($autoLink && $norm !== '' && isset($prodNormMap[$norm])) {
                $prodId = $prodNormMap[$norm];
            } else {
                $brandName = !empty($data['brand']) ? $data['brand'] : detect_brand_name($title);
                $catInfo   = detect_category_slug($title);
                if (!empty($data['category'])) {
                    $catInfo = [slugify($data['category']), $data['category'], $catInfo[2]];
                }
                $brandId = get_or_create_brand($pdo, $brandName);
                $catId   = get_or_create_category($pdo, $catInfo[0], $catInfo[1], $catInfo[2]);

                $baseSlug = slugify($title);
                $prodSlug = $baseSlug;
                $sCheck = $pdo->prepare('SELECT id FROM products WHERE slug = ? LIMIT 1');
                $suffix = 2;
                while (true) {
                    $sCheck->execute([$prodSlug]);
                    if ($sCheck->fetchColumn() === false) {
                        break;
                    }
                    $prodSlug = substr($baseSlug, 0, 165) . '-' . $suffix++;
                }

                $insProd->execute([
                    $title,
                    $prodSlug,
                    $brandId,
                    $catId,
                    $imageUrl,
                    json_encode([], JSON_UNESCAPED_UNICODE),
                    'CSV idxalı ilə əlavə olunub.',
                ]);
                $prodId = (int)$pdo->lastInsertId();
                if ($norm !== '') {
                    $prodNormMap[$norm] = $prodId;
                }
            }

            $insOffer->execute([$prodId, $storeId, $sku, $title, $price, $oldPrice, $url, $imageUrl]);
            $oid = (int)$pdo->lastInsertId();
            $insHist->execute([$oid, $price, $oldPrice]);
            $report['inserted']++;
        }
    }

    fclose($fp);
    return $report;
}

// ======================== AVTOMATIK KATALOQ İDXALI ========================
// Yalnız açıq məhsul səhifələrindəki schema.org Product/Offer məlumatlarını oxuyur.
// CAPTCHA, login, anti-bot və ya robots.txt məhdudiyyətlərini keçməyə çalışmır.
function catalog_store_config(string $slug): ?array
{
    $map = [
        'kontakt' => ['name' => 'Kontakt Home', 'host' => 'kontakt.az', 'base' => 'https://kontakt.az', 'product_re' => '',
            'why' => 'Sitemap HTTP 403 qaytarır (bot qorunması). Rəsmi feed və ya CSV istifadə et.'],
        'irshad' => ['name' => 'İrşad', 'host' => 'irshad.az', 'base' => 'https://irshad.az', 'product_re' => '',
            'why' => 'Diaqnostikada sitemap-dən məhsul URL-i oxunmadı.'],
        'bytelecom' => ['name' => 'Bytelecom', 'host' => 'bytelecom.az', 'base' => 'https://bytelecom.az', 'product_re' => '#/az/product/#i',
            'why' => 'Məhsul səhifələrində qiymət JSON-LD-də tapılmadı.'],
        'soliton' => ['name' => 'Soliton', 'host' => 'soliton.az', 'base' => 'https://soliton.az', 'product_re' => '#\.html$#i',
            'why' => 'Diaqnostika qəti nəticə vermədi: yoxlanılan məhsul səhifəsində JSON-LD qiymət yox idi.'],
        'bakuelectronics' => ['name' => 'Baku Electronics', 'host' => 'bakuelectronics.az', 'base' => 'https://www.bakuelectronics.az', 'product_re' => '#/mehsul/#i', 'product_like' => '%/mehsul/%',
            // Açıq kateqoriya səhifələri: hər sinxron dövründə növbəti 5 səhifə yoxlanılır.
            'category_pages' => [
                ['url' => 'https://www.bakuelectronics.az/catalog/smartfonlar-mobil-telefonlar?page={page}', 'pages' => 20],
                ['url' => 'https://www.bakuelectronics.az/catalog/noutbuklar?page={page}', 'pages' => 12],
                ['url' => 'https://www.bakuelectronics.az/catalog/televizorlar?page={page}', 'pages' => 6],
                ['url' => 'https://www.bakuelectronics.az/catalog/boyuk-meiset-texnikasi/paltaryuyan-masinlar?page={page}', 'pages' => 4],
            ],
            'why' => ''];
    ];
    return $map[$slug] ?? null;
}

function catalog_allowed_url(string $url, string $host): bool
{
    $p = parse_url($url);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host'])) return false;
    $actual = strtolower((string)$p['host']);
    $host = strtolower($host);
    return $actual === $host || $actual === 'www.' . $host || $actual === preg_replace('/^www\\./', '', $host);
}

function catalog_robots(string $baseUrl, string $host): array
{
    $r = http_fetch_url(rtrim($baseUrl, '/') . '/robots.txt', 10);
    if (!$r['ok']) {
        return [false, [], 'robots.txt oxunmadı; təhlükəsizlik üçün avtomatik idxal dayandırıldı.'];
    }
    $groups = []; $agents = []; $rules = []; $delay = 0.0; $sawRule = false; $sitemaps = [];
    $flush = function () use (&$groups, &$agents, &$rules, &$delay, &$sawRule): void {
        if ($agents) {
            $groups[] = ['agents' => $agents, 'rules' => $rules, 'delay' => $delay];
        }
        $agents = []; $rules = []; $delay = 0.0; $sawRule = false;
    };
    foreach (preg_split('/\r?\n/', $r['body']) ?: [] as $line) {
        $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
        if ($line === '' || !str_contains($line, ':')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode(':', $line, 2));
        $lk = strtolower($key);
        if ($lk === 'sitemap') {
            if (preg_match('#^https://#i', $value)) {
                $sitemaps[] = $value;
            }
            continue;
        }
        if ($lk === 'user-agent') {
            if ($sawRule) {
                $flush();
            }
            $agents[] = strtolower($value);
        } elseif ($lk === 'allow' || $lk === 'disallow') {
            $rules[] = [$lk, $value];
            $sawRule = true;
        } elseif ($lk === 'crawl-delay') {
            $delay = (float)$value;
            $sawRule = true;
        }
    }
    $flush();
    $allRules = []; $maxDelay = 0.0;
    foreach ($groups as $g) {
        if (in_array('*', $g['agents'], true) || in_array('qiymetizibot', $g['agents'], true)) {
            $allRules = array_merge($allRules, $g['rules']);
            $maxDelay = max($maxDelay, (float)$g['delay']);
        }
    }
    return [true, ['rules' => $allRules, 'sitemaps' => array_values(array_unique($sitemaps)), 'delay' => $maxDelay], 'robots.txt oxundu.'];
}

function catalog_path_allowed(string $url, array $robots): bool
{
    $path = (string)(parse_url($url, PHP_URL_PATH) ?: '/');
    $query = (string)(parse_url($url, PHP_URL_QUERY) ?: '');
    $target = $path . ($query !== '' ? '?' . $query : '');
    $best = -1; $allowed = true;
    foreach (($robots['rules'] ?? []) as [$type, $rule]) {
        if ($rule === '') continue;
        $pattern = '#^' . str_replace(['\\*', '\\$'], ['.*', '$'], preg_quote($rule, '#')) . '#u';
        if (@preg_match($pattern, $target) && preg_match($pattern, $target)) {
            $len = strlen(str_replace('*', '', $rule));
            if ($len >= $best) { $best = $len; $allowed = ($type === 'allow'); }
        }
    }
    return $allowed;
}

function catalog_sitemap_urls(string $sitemapUrl, string $host, int $depth = 0): array
{
    if ($depth > 3 || !catalog_allowed_url($sitemapUrl, $host)) return [];
    $res = http_fetch_url($sitemapUrl, 15);
    if (!$res['ok']) return [];
    $locs = [];
    if (preg_match_all('#<loc>\\s*(.*?)\\s*</loc>#is', $res['body'], $m)) {
        foreach ($m[1] as $loc) {
            $loc = html_entity_decode(trim(strip_tags($loc)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!catalog_allowed_url($loc, $host)) continue;
            if (preg_match('/\\.xml(?:\\?|$)/i', $loc) && $depth < 3) {
                $locs = array_merge($locs, catalog_sitemap_urls($loc, $host, $depth + 1));
            } else {
                $locs[] = $loc;
            }
        }
    }
    return array_values(array_unique($locs));
}

/**
 * Kateqoriya səhifələrindən yalnız eyni mağazanın məhsul URL-lərini tapır.
 * HTML/JSON-LD-dən qiymət uydurmur; qiymət ayrıca məhsul səhifəsindən oxunur.
 */
function catalog_category_product_urls(string $categoryUrl, string $productRegex, string $host, array $robots): array
{
    if (!catalog_allowed_url($categoryUrl, $host) || !catalog_path_allowed($categoryUrl, $robots)) {
        return [];
    }
    $res = http_fetch_url($categoryUrl, 14);
    if (!$res['ok']) {
        return [];
    }

    $hrefs = [];
    if (class_exists('DOMDocument') && class_exists('DOMXPath')) {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $res['body']);
        $xp = new DOMXPath($dom);
        $nodes = @$xp->query('//a[@href]');
        if ($nodes) {
            foreach ($nodes as $node) {
                $hrefs[] = (string)$node->getAttribute('href');
            }
        }
        libxml_clear_errors();
    } elseif (preg_match_all('~<a\\b[^>]*href\\s*=\\s*([^ >]+)~i', $res['body'], $matches)) {
        $hrefs = array_map(static fn(string $href): string => trim($href, chr(34) . chr(39)), $matches[1]);
    }

    $found = [];
    foreach ($hrefs as $href) {
        $href = html_entity_decode(trim((string)$href), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($href === '' || str_starts_with($href, '#') || preg_match('#^(?:javascript:|mailto:|tel:)#i', $href)) {
            continue;
        }
        $url = resolve_redirect_url($categoryUrl, $href);
        if ($url === '' || !catalog_allowed_url($url, $host)) {
            continue;
        }
        $url = preg_replace('/#.*$/', '', $url) ?? $url;
        if (preg_match($productRegex, $url) !== 1 || !catalog_path_allowed($url, $robots)) {
            continue;
        }
        $found[$url] = true;
    }
    return array_keys($found);
}

function catalog_product_from_html(string $html, string $pageUrl): ?array
{
    $nodes = [];
    if (preg_match_all("~<script[^>]+type=[\"\']application/ld\\+json[\"\'][^>]*>(.*?)</script>~is", $html, $matches)) {
        foreach ($matches[1] as $json) {
            $data = json_decode(html_entity_decode(trim($json), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
            if (!is_array($data)) continue;
            $walk = function ($v) use (&$walk, &$nodes) {
                if (!is_array($v)) return;
                $type = $v['@type'] ?? '';
                if (is_array($type)) $type = implode(' ', $type);
                if (stripos((string)$type, 'Product') !== false) $nodes[] = $v;
                foreach ($v as $child) if (is_array($child)) $walk($child);
            };
            $walk($data);
        }
    }
    foreach ($nodes as $node) {
        $name = trim((string)($node['name'] ?? ''));
        $offers = $node['offers'] ?? [];
        if (isset($offers['price']) || isset($offers['lowPrice'])) $offers = [$offers];
        if (!is_array($offers)) continue;
        foreach ($offers as $offer) {
            if (!is_array($offer)) continue;
            $price = parse_price((string)($offer['price'] ?? $offer['lowPrice'] ?? ''));
            $currency = strtoupper((string)($offer['priceCurrency'] ?? 'AZN'));
            if ($name === '' || $price === null || $price <= 0 || !in_array($currency, ['AZN', 'MAN'], true)) continue;
            $image = $node['image'] ?? '';
            if (is_array($image)) $image = (string)($image['url'] ?? $image[0] ?? '');
            $brand = $node['brand']['name'] ?? $node['brand'] ?? '';
            if (is_array($brand)) $brand = '';
            $sku = trim((string)($node['sku'] ?? $node['mpn'] ?? $node['productID'] ?? ''));
            if ($sku === '') $sku = 'URL-' . substr(sha1($pageUrl), 0, 24);
            $availability = strtolower((string)($offer['availability'] ?? ''));
            $inStock = ($availability === '' || str_contains($availability, 'instock')) ? 1 : 0;
            // highPrice AggregateOffer-də köhnə qiymət deyil (ən baha variant/satıcıdır), ona görə yalnız List/Strikethrough priceSpecification oxunur
            $oldPrice = null;
            $priceSpecs = $offer['priceSpecification'] ?? null;
            if (is_array($priceSpecs)) {
                $specList = isset($priceSpecs['price']) ? [$priceSpecs] : $priceSpecs;
                foreach ($specList as $ps) {
                    if (!is_array($ps) || !isset($ps['price'])) continue;
                    $pType = strtolower((string)($ps['priceType'] ?? ''));
                    if ($pType !== '' && (str_contains($pType, 'strikethrough') || str_contains($pType, 'listprice'))) {
                        $candOld = parse_price((string)$ps['price']);
                        if ($candOld !== null && $candOld > $price) {
                            $oldPrice = $candOld;
                            break;
                        }
                    }
                }
            }
            return ['title' => mb_substr($name, 0, 255), 'price' => $price, 'old_price' => $oldPrice, 'sku' => mb_substr($sku, 0, 120), 'brand' => trim((string)$brand), 'image' => is_string($image) ? safe_url($image) : '', 'url' => $pageUrl, 'in_stock' => $inStock];
        }
    }
    return null;
}

function catalog_save_offer(PDO $pdo, string $slug, array $item): string
{
    static $storeMap = null, $normMap = null;
    if ($storeMap === null) {
        $storeMap = get_store_map($pdo);
    }
    if (!isset($storeMap[$slug])) {
        return 'Mağaza bazada tapılmadı.';
    }
    $storeId = (int)$storeMap[$slug]['id'];

    // Qiymət tarixçəsi: gündə ən çox bir sətir (qiymət dəyişməyibsə təkrar yazmır)
    $addHistory = function (int $offerId) use ($pdo, $item): void {
        $st = $pdo->prepare('SELECT price, (DATE(recorded_at) = CURDATE()) AS is_today FROM price_history WHERE offer_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$offerId]);
        $last = $st->fetch();
        if ($last && (int)$last['is_today'] === 1 && (float)$last['price'] === (float)$item['price']) {
            return;
        }
        $pdo->prepare('INSERT INTO price_history (offer_id, price, old_price, recorded_at) VALUES (?, ?, ?, NOW())')
            ->execute([$offerId, $item['price'], $item['old_price']]);
    };

    $find = $pdo->prepare('SELECT id, product_id, price FROM store_offers WHERE store_id = ? AND sku = ? LIMIT 1');
    $find->execute([$storeId, $item['sku']]);
    $old = $find->fetch();
    if ($old) {
        $offerId = (int)$old['id'];
        $pdo->prepare('UPDATE store_offers SET title=?, price=?, old_price=?, url=?, image_url=?, in_stock=?, last_checked_at=NOW() WHERE id=?')
            ->execute([$item['title'], $item['price'], $item['old_price'], $item['url'], $item['image'], $item['in_stock'], $offerId]);
        $addHistory($offerId);
        return 'updated';
    }

    // Eyni adlı məhsulu tapmaq üçün normalizə olunmuş ad xəritəsi (bir dəfə qurulur)
    if ($normMap === null) {
        $normMap = [];
        foreach ($pdo->query('SELECT id, title FROM products WHERE is_demo = 0') as $row) {
            $n = normalize_title((string)$row['title']);
            if ($n !== '' && !isset($normMap[$n])) {
                $normMap[$n] = (int)$row['id'];
            }
        }
    }
    $norm = normalize_title($item['title']);
    $productId = ($norm !== '' && isset($normMap[$norm])) ? $normMap[$norm] : 0;
    if (!$productId) {
        $brand = get_or_create_brand($pdo, $item['brand'] !== '' ? $item['brand'] : detect_brand_name($item['title']));
        $cat = detect_category_slug($item['title']);
        $catId = get_or_create_category($pdo, $cat[0], $cat[1], $cat[2]);
        $base = slugify($item['title']);
        $slugProduct = $base;
        $n = 2;
        $check = $pdo->prepare('SELECT id FROM products WHERE slug = ? LIMIT 1');
        while (true) {
            $check->execute([$slugProduct]);
            if (!$check->fetchColumn()) {
                break;
            }
            $slugProduct = substr($base, 0, 165) . '-' . $n++;
        }
        $pdo->prepare('INSERT INTO products (title,slug,brand_id,category_id,image_url,specs_json,description,is_demo) VALUES (?,?,?,?,?,?,?,0)')
            ->execute([$item['title'], $slugProduct, $brand, $catId, $item['image'], json_encode([], JSON_UNESCAPED_UNICODE), 'Açıq məhsul kataloqundan strukturlaşdırılmış məlumat.']);
        $productId = (int)$pdo->lastInsertId();
        if ($norm !== '') {
            $normMap[$norm] = $productId;
        }
    }
    $pdo->prepare('INSERT INTO store_offers (product_id,store_id,sku,title,price,old_price,url,image_url,in_stock,last_checked_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())')
        ->execute([$productId, $storeId, $item['sku'], $item['title'], $item['price'], $item['old_price'], $item['url'], $item['image'], $item['in_stock']]);
    $addHistory((int)$pdo->lastInsertId());
    return 'inserted';
}

// ======================== MAĞAZA API / FEED İNTEQRASİYASI ========================
function integration_path_value(mixed $data, string $path): mixed
{
    $path=trim($path); if($path===''||$path==='$')return $data;
    $path=preg_replace('/^\$\.?/','',$path)??$path;
    foreach(preg_split('/[.\/]+/',$path,-1,PREG_SPLIT_NO_EMPTY)?:[] as $part){
        if(is_array($data)&&array_key_exists($part,$data))$data=$data[$part];
        elseif(is_array($data)&&ctype_digit($part)&&array_key_exists((int)$part,$data))$data=$data[(int)$part];
        else return null;
    } return $data;
}
function integration_fetch_feed(string $url,array $headers): array
{
    if(!is_public_http_url($url))return ['ok'=>false,'error'=>'API ünvanı ictimai HTTP/HTTPS olmalıdır; lokal/özəl ünvan bloklanır.'];
    if(!function_exists('curl_init'))return ['ok'=>false,'error'=>'PHP cURL aktiv deyil. php.ini-də extension=curl sətrini aktivləşdir və Apache-ni yenidən başlat.'];
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>35,CURLOPT_MAXFILESIZE=>8388608,CURLOPT_HTTPHEADER=>$headers,CURLOPT_USERAGENT=>'QiymetIzi-FeedClient/1.0',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_ENCODING=>'']);
    $body=curl_exec($ch);$error=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($body===false)return ['ok'=>false,'error'=>'Sorğu xətası: '.$error];
    if(strlen((string)$body)>8388608)return ['ok'=>false,'error'=>'Feed 8 MB limitini keçir.'];
    if($code<200||$code>=300)return ['ok'=>false,'error'=>'API HTTP '.$code.' cavabı qaytardı.'];
    return ['ok'=>true,'body'=>(string)$body];
}
function integration_sync_feed(PDO $pdo,array $cfg,string $token): array
{
    $r=['inserted'=>0,'updated'=>0,'skipped'=>0,'errors'=>[]];$headers=['Accept: application/json, application/xml, text/xml;q=0.9, */*;q=0.8'];
    $ah=trim((string)($cfg['auth_header']??''));$ap=(string)($cfg['auth_prefix']??'');
    if($ah!==''&&$token!==''){if(preg_match('/^[A-Za-z0-9-]{1,80}$/',$ah)!==1||preg_match('/[\r\n]/',$token.$ap))return ['inserted'=>0,'updated'=>0,'skipped'=>0,'errors'=>['Autentifikasiya başlığı düzgün deyil.']];$headers[]=$ah.': '.$ap.$token;}
    $fetch=integration_fetch_feed((string)$cfg['endpoint'],$headers);if(!$fetch['ok'])return ['inserted'=>0,'updated'=>0,'skipped'=>0,'errors'=>[$fetch['error']]];
    $fmt=strtolower((string)$cfg['feed_format']);
    if($fmt==='xml'){
        if(!function_exists('simplexml_load_string'))return ['inserted'=>0,'updated'=>0,'skipped'=>0,'errors'=>['PHP SimpleXML aktiv deyil. php.ini-də extension=simplexml sətrini yoxla.']];
        libxml_use_internal_errors(true);$xml=simplexml_load_string($fetch['body'],SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOCDATA);
        if($xml===false){$errs=array_slice(libxml_get_errors(),0,3);libxml_clear_errors();return ['inserted'=>0,'updated'=>0,'skipped'=>0,'errors'=>['XML oxunmadı: '.implode('; ',array_map(static fn($e)=>trim($e->message),$errs))]];}
        $j=json_encode($xml,JSON_INVALID_UTF8_SUBSTITUTE);$data=$j!==false?json_decode($j,true):null;
    }else $data=json_decode($fetch['body'],true);
    if(!is_array($data))return ['inserted'=>0,'updated'=>0,'skipped'=>0,'errors'=>['Feed JSON/XML kimi oxunmadı.']];
    $items=integration_path_value($data,(string)$cfg['items_path']);if(!is_array($items))return ['inserted'=>0,'updated'=>0,'skipped'=>0,'errors'=>['Məhsul siyahısı tapılmadı. “Məhsulların yolu”nu yoxla (məs: data.products).']];
    $map=json_decode((string)$cfg['field_map_json'],true);if(!is_array($map))$map=[];
    $probeTitle=integration_path_value($items,trim((string)($map['title']??'title')));
    $probePrice=integration_path_value($items,trim((string)($map['price']??'price')));
    if($probeTitle!==null&&!is_array($probeTitle)&&$probePrice!==null&&!is_array($probePrice))$items=[$items];
    $processed=0;
    foreach($items as $raw){
        if(!is_array($raw)){$r['skipped']++;continue;}
        $get=static function(string $key)use($raw,$map):string{$v=integration_path_value($raw,trim((string)($map[$key]??'')));return is_array($v)||is_object($v)?'':trim((string)($v??''));};
        $title=$get('title');$price=parse_price($get('price'));if($title===''||$price===null||$price<=0){$r['skipped']++;continue;}
        $sku=$get('sku');if($sku==='')$sku='FEED-'.substr(sha1($title.'|'.$get('url')),0,24);
        $old=parse_price($get('old_price'));if($old!==null&&$old<=$price)$old=null;$stock=mb_strtolower($get('stock'),'UTF-8');
        $item=['title'=>mb_substr($title,0,255),'price'=>$price,'old_price'=>$old,'sku'=>mb_substr($sku,0,120),'brand'=>mb_substr($get('brand'),0,100),'image'=>safe_url($get('image')),'url'=>safe_url($get('url')),'in_stock'=>($stock!==''&&preg_match('/^(0|false|no|out|outofstock|sold|stokda yoxdur|bitib)$/u',$stock))?0:1];
        try{$saved=catalog_save_offer($pdo,(string)$cfg['store_slug'],$item);if($saved==='inserted')$r['inserted']++;else$r['updated']++;}
        catch(Throwable $e){$r['skipped']++;if(count($r['errors'])<8)$r['errors'][]=mb_substr($title.': '.$e->getMessage(),0,350);}
        if(++$processed>=5000)break;
    }
    if($r['inserted']>0||$r['updated']>0)invalidate_deal_cache($pdo);
    if($processed===0&&$r['skipped']===0)$r['errors'][]='Feed-də məhsul qeydi tapılmadı.';
    return $r;
}

function auto_sync_catalog(PDO $pdo, string $slug, int $limit = 30, int $maxSeconds = 0): array
{
    $report = ['found' => 0, 'inserted' => 0, 'updated' => 0, 'skipped' => 0, 'processed' => 0, 'remaining' => 0, 'errors' => []];
    $addErr = function (string $msg) use (&$report): void {
        if (count($report['errors']) < 30) {
            $report['errors'][] = $msg;
        }
    };

    $cfg = catalog_store_config($slug);
    if (!$cfg) {
        $addErr('Mağaza konfiqurasiyası tapılmadı.');
        return $report;
    }
    if (!in_array($slug, SYNC_ENABLED_STORES, true)) {
        $addErr($cfg['name'] . ': avtomatik sinxron söndürülüb. ' . $cfg['why']);
        return $report;
    }
    [$robotsOk, $robots, $robotsMsg] = catalog_robots($cfg['base'], $cfg['host']);
    if (!$robotsOk) {
        $addErr($robotsMsg);
        return $report;
    }

    if (!empty($cfg['product_like'])) {
        // Köhnə (süzgəcsiz) növbədən qalmış məhsul olmayan URL-ləri kənarla (kateqoriya, xəbər və s.)
        $pdo->prepare("UPDATE catalog_queue SET status = 'not_product', last_error = 'məhsul URL-i deyil', checked_at = NOW() WHERE store_slug = ? AND status = 'pending' AND url NOT LIKE ?")
            ->execute([$slug, $cfg['product_like']]);
    }

    $pendingCount = $pdo->prepare("SELECT COUNT(*) FROM catalog_queue WHERE store_slug = ? AND status = 'pending'");
    $pendingCount->execute([$slug]);
    if ((int)$pendingCount->fetchColumn() === 0) {
        // Növbə boşdur: sitemap-dən yeni məhsul URL-lərini yaz, köhnəlmişləri yenidən növbəyə qoy
        $sitemaps = $robots['sitemaps'] ?: [$cfg['base'] . '/sitemap.xml', $cfg['base'] . '/sitemap_index.xml'];
        $urls = [];
        foreach (array_slice($sitemaps, 0, 20) as $sm) {
            $urls = array_merge($urls, catalog_sitemap_urls($sm, $cfg['host']));
        }

        // Sitemap məhsul URL-lərini vermirsə və ya natamamdırsa, açıq kateqoriya səhifələrindən növbəli kəşf et.
        if (!empty($cfg['category_pages'])) {
            $pageQueue = [];
            foreach ($cfg['category_pages'] as $category) {
                $pageCount = max(1, min(100, (int)($category['pages'] ?? 1)));
                for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                    $pageQueue[] = str_replace('{page}', (string)$pageNo, (string)$category['url']);
                }
            }
            $cursorKey = 'catalog_category_cursor_' . $slug;
            $cursor = (int)get_setting($pdo, $cursorKey, '0');
            if ($cursor < 0 || $cursor >= count($pageQueue)) $cursor = 0;
            $batchSize = min(5, count($pageQueue));
            for ($i = 0; $i < $batchSize; $i++) {
                $categoryUrl = $pageQueue[($cursor + $i) % count($pageQueue)];
                $urls = array_merge($urls, catalog_category_product_urls($categoryUrl, $cfg['product_re'], $cfg['host'], $robots));
                usleep(max(CATALOG_DELAY_MS, (int)($robots['delay'] * 1000)) * 1000);
            }
            $nextCursor = ($cursor + $batchSize) % count($pageQueue);
            set_setting($pdo, $cursorKey, (string)$nextCursor);
        }
        $urls = array_values(array_unique($urls));
        if ($cfg['product_re'] !== '') {
            $urls = array_values(array_filter($urls, fn(string $u): bool => preg_match($cfg['product_re'], $u) === 1));
        }
        $report['found'] = count($urls);
        if (!$urls) {
            $addErr('Sitemap və açıq kateqoriya səhifələrindən məhsul URL-i tapılmadı; robots.txt və mağazanın cavabını yoxla.');
            return $report;
        }
        $insQ = $pdo->prepare("INSERT IGNORE INTO catalog_queue (store_slug, url, url_hash, status) VALUES (?, ?, ?, 'pending')");
        $pdo->beginTransaction();
        try {
            foreach ($urls as $u) {
                $insQ->execute([$slug, $u, sha1($u)]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $pdo->prepare(
            "UPDATE catalog_queue SET status = 'pending'
             WHERE store_slug = ?
               AND (status = 'done' OR (status = 'error' AND attempts < 3))
               AND (checked_at IS NULL OR checked_at < DATE_SUB(NOW(), INTERVAL " . (int)CATALOG_REFRESH_HOURS . " HOUR))"
        )->execute([$slug]);
    }

    $delayMs  = (int)max(CATALOG_DELAY_MS, min(10000, (float)($robots['delay'] ?? 0) * 1000));
    $deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : 0.0;
    $limit    = max(1, $limit);
    $mark     = $pdo->prepare('UPDATE catalog_queue SET status = ?, attempts = attempts + 1, last_error = ?, checked_at = NOW() WHERE id = ?');
    $next     = $pdo->prepare("SELECT id, url FROM catalog_queue WHERE store_slug = ? AND status = 'pending' ORDER BY id ASC LIMIT 25");
    $consecutiveErrors = 0;

    while ($report['processed'] < $limit) {
        $next->execute([$slug]);
        $batch = $next->fetchAll();
        if (!$batch) {
            break;
        }
        foreach ($batch as $q) {
            if ($report['processed'] >= $limit || ($deadline > 0 && microtime(true) >= $deadline)) {
                break 2;
            }
            $report['processed']++;
            $url = (string)$q['url'];
            if (!catalog_allowed_url($url, $cfg['host']) || !catalog_path_allowed($url, $robots)) {
                $mark->execute(['blocked', 'robots.txt və ya host məhdudiyyəti', (int)$q['id']]);
                $report['skipped']++;
                continue;
            }
            $res = http_fetch_url($url, 14);
            if (!$res['ok']) {
                $mark->execute(['error', mb_substr((string)$res['error'], 0, 500), (int)$q['id']]);
                $addErr($url . ': ' . $res['error']);
                if (in_array((int)$res['code'], [403, 429, 503], true)) {
                    $addErr('Mağaza sorğuları məhdudlaşdırır (HTTP ' . $res['code'] . '). Təhlükəsizlik üçün dayandırıldı; bir müddət sonra yenidən yoxla.');
                    break 2;
                }
                if (++$consecutiveErrors >= 10) {
                    $addErr('Ardıcıl 10 xəta: sinxron dayandırıldı.');
                    break 2;
                }
                usleep($delayMs * 1000);
                continue;
            }
            $consecutiveErrors = 0;
            $item = catalog_product_from_html($res['body'], $url);
            if (!$item) {
                $mark->execute(['not_product', 'Product/Offer JSON-LD tapılmadı', (int)$q['id']]);
                $report['skipped']++;
            } else {
                try {
                    $saved = catalog_save_offer($pdo, $slug, $item);
                    $mark->execute(['done', null, (int)$q['id']]);
                    if ($saved === 'inserted') {
                        $report['inserted']++;
                    } else {
                        $report['updated']++;
                    }
                } catch (Throwable $e) {
                    $mark->execute(['error', mb_substr($e->getMessage(), 0, 500), (int)$q['id']]);
                    $addErr($item['title'] . ': ' . $e->getMessage());
                }
            }
            usleep($delayMs * 1000);
        }
    }

    if ($report['inserted'] > 0 || $report['updated'] > 0) {
        invalidate_deal_cache($pdo);
    }
    $pendingCount->execute([$slug]);
    $report['remaining'] = (int)$pendingCount->fetchColumn();
    return $report;
}

// ======================== SKREYPER / URL TEST ========================
function is_public_http_url(string $url): bool
{
    $p = parse_url($url);
    if (!$p) {
        return false;
    }
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    $host   = strtolower(trim((string)($p['host'] ?? ''), '[]'));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        return false;
    }
    if (in_array($host, ['localhost', 'localhost.localdomain'], true)
        || str_ends_with($host, '.local')
        || str_ends_with($host, '.internal')) {
        return false;
    }
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return filter_var($host, FILTER_VALIDATE_IP, $flags) !== false;
    }
    $ips = [];
    $v4 = @gethostbynamel($host);
    if (is_array($v4)) {
        $ips = array_merge($ips, $v4);
    }
    if (function_exists('dns_get_record')) {
        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $rec) {
                if (!empty($rec['ipv6'])) {
                    $ips[] = (string)$rec['ipv6'];
                }
            }
        }
    }
    if (empty($ips)) {
        return false;
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return false;
        }
    }
    return true;
}

function resolve_redirect_url(string $baseUrl, string $location): string
{
    $loc = trim($location);
    if ($loc === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $loc)) {
        return $loc;
    }
    $bp = parse_url($baseUrl);
    if (!$bp || empty($bp['scheme']) || empty($bp['host'])) {
        return '';
    }
    $scheme = $bp['scheme'];
    $host   = $bp['host'] . (isset($bp['port']) ? ':' . $bp['port'] : '');
    if (str_starts_with($loc, '//')) {
        return $scheme . ':' . $loc;
    }
    if (str_starts_with($loc, '/')) {
        return $scheme . '://' . $host . $loc;
    }
    $dir = preg_replace('#/[^/]*$#', '/', (string)($bp['path'] ?? '/')) ?? '/';
    return $scheme . '://' . $host . $dir . $loc;
}

function http_fetch_url(string $url, int $timeout = 12, bool $checkPublic = true): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'code' => 0, 'body' => '', 'error' => 'XAMPP PHP-də cURL aktiv deyil (php.ini → extension=curl).'];
    }
    $curlCa    = (string)ini_get('curl.cainfo');
    $opensslCa = (string)ini_get('openssl.cafile');
    $verifySsl = (PHP_OS_FAMILY !== 'Windows')
        || ($curlCa !== '' && is_file($curlCa))
        || ($opensslCa !== '' && is_file($opensslCa));

    $currentUrl = $url;
    for ($hop = 0; $hop <= 4; $hop++) {
        if ($checkPublic && !is_public_http_url($currentUrl)) {
            return ['ok' => false, 'code' => 0, 'body' => '', 'error' => 'Təhlükəsizlik: lokal və ya özəl şəbəkə ünvanına sorğu bloklandı.'];
        }
        $location = '';
        $ch = curl_init($currentUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT      => 'QiymetIziBot/1.0 (+local price checker)',
            CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml', 'Accept-Language: az,en;q=0.8'],
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_HEADERFUNCTION => function ($ch, string $header) use (&$location): int {
                if (stripos($header, 'Location:') === 0) {
                    $location = trim(substr($header, 9));
                }
                return strlen($header);
            },
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = (string)curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'code' => $code, 'body' => '', 'error' => $err !== '' ? $err : 'Bağlantı xətası'];
        }
        if (in_array($code, [301, 302, 303, 307, 308], true) && $location !== '') {
            if ($hop === 4) {
                return ['ok' => false, 'code' => $code, 'body' => '', 'error' => 'Çox sayda yönləndirmə (redirect).'];
            }
            $nextUrl = resolve_redirect_url($currentUrl, $location);
            if ($nextUrl === '') {
                return ['ok' => false, 'code' => $code, 'body' => '', 'error' => 'Yönləndirmə ünvanı etibarsızdır.'];
            }
            $currentUrl = $nextUrl;
            continue;
        }
        if ($code >= 400) {
            return ['ok' => false, 'code' => $code, 'body' => '', 'error' => $err !== '' ? $err : "HTTP {$code}"];
        }
        return ['ok' => true, 'code' => $code, 'body' => (string)$body, 'error' => ''];
    }
    return ['ok' => false, 'code' => 0, 'body' => '', 'error' => 'Sorğu uğursuz oldu.'];
}

function robots_allows(string $url): array
{
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return [false, 'URL strukturu yanlışdır.'];
    }
    $robotsUrl = $parts['scheme'] . '://' . $parts['host'] . '/robots.txt';
    $path = $parts['path'] ?? '/';
    $res = http_fetch_url($robotsUrl, 6);
    if (!$res['ok']) {
        return [true, 'robots.txt oxunmadı (HTTP ' . $res['code'] . '), məhdudiyyət tapılmadı.'];
    }
    $applies = false;
    foreach (preg_split('/\r?\n/', $res['body']) ?: [] as $line) {
        $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
        if ($line === '') {
            continue;
        }
        if (stripos($line, 'User-agent:') === 0) {
            $agent = trim(substr($line, 11));
            $applies = ($agent === '*' || stripos($agent, 'QiymetIzi') !== false);
        } elseif ($applies && stripos($line, 'Disallow:') === 0) {
            $rule = trim(substr($line, 9));
            if ($rule !== '' && str_starts_with($path, $rule)) {
                return [false, "robots.txt qaydası bu yolu bloklayır: Disallow: {$rule}"];
            }
        }
    }
    return [true, 'robots.txt yoxlamasından keçdi.'];
}

function extract_price_from_html(string $html): array
{
    // 1. JSON-LD schema.org/Product
    if (preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $matches)) {
        foreach ($matches[1] as $jsonText) {
            $decoded = json_decode(trim($jsonText), true);
            if (!is_array($decoded)) {
                continue;
            }
            $candidates = isset($decoded['@graph']) && is_array($decoded['@graph']) ? $decoded['@graph'] : [$decoded];
            foreach ($candidates as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $offers = $node['offers'] ?? null;
                if (is_array($offers)) {
                    $list = isset($offers['price']) ? [$offers] : ((function_exists('array_is_list') ? array_is_list($offers) : (array_keys($offers) === range(0, count($offers) - 1))) ? $offers : [$offers]);
                    foreach ($list as $of) {
                        if (is_array($of) && isset($of['price'])) {
                            $p = parse_price((string)$of['price']);
                            if ($p !== null) {
                                return ['price' => $p, 'title' => (string)($node['name'] ?? ''), 'method' => 'JSON-LD'];
                            }
                        }
                    }
                }
            }
        }
    }

    // 2. OpenGraph / meta tags
    if (preg_match('#<meta[^>]+(?:property|name)=["\'](?:product:price:amount|og:price:amount|price)["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $p = parse_price($m[1]);
        if ($p !== null) {
            return ['price' => $p, 'title' => '', 'method' => 'OpenGraph Meta'];
        }
    }

    // 3. DOMXPath fallback
    if (class_exists('DOMDocument') && class_exists('DOMXPath')) {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        $xp = new DOMXPath($dom);
        $queries = [
            '//*[@itemprop="price"]/@content',
            '//*[@itemprop="price"]',
            '//*[contains(@class,"prodCart__prices")]//*[contains(@class,"prodCart__prices--new")]',
            '//*[contains(@class,"product-price")]',
            '//*[contains(@class,"price-new")]',
            '//*[contains(@class,"price__value")]',
            '//*[contains(@class,"price")]',
        ];
        foreach ($queries as $q) {
            $nodes = @$xp->query($q);
            if ($nodes && $nodes->length > 0) {
                foreach ($nodes as $node) {
                    $txt = trim($node->nodeValue ?? '');
                    if ($txt !== '' && mb_strlen($txt) <= 40) {
                        $p = parse_price($txt);
                        if ($p !== null && $p >= 5) {
                            libxml_clear_errors();
                            return ['price' => $p, 'title' => '', 'method' => 'XPath'];
                        }
                    }
                }
            }
        }
        libxml_clear_errors();
    }

    return ['price' => null, 'title' => '', 'method' => 'Tapılmadı'];
}

function render_db_error(string $message): void
{
    http_response_code(500);
    ?><!DOCTYPE html>
    <html lang="az">
    <head>
        <meta charset="UTF-8">
        <title>Qiymətİzi — MySQL Bağlantı Xətası</title>
        <style>
            body{background:#f5f7fb;color:#172033;font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;}
            .box{max-width:580px;background:#ffffff;border:1px solid #e4e9f0;border-radius:18px;padding:32px;box-shadow:0 8px 26px rgba(28,43,67,.06);}
            h1{margin:0 0 12px;font-size:22px;color:#c93850;}
            p,li{line-height:1.6;color:#475569;font-size:14px;}
            code{background:#eaf7f1;padding:2px 6px;border-radius:6px;color:#087f5b;}
            .err{background:#fff1f2;border:1px solid #f7d3d9;padding:12px;border-radius:10px;font-family:monospace;font-size:12px;color:#c93850;margin-top:16px;word-break:break-word;}
        
        /* FINAL PRO THEME OVERRIDES */
        :root{--green:#087f68;--text:#142b3a;--muted:#71818d;--border:#e2e9ed;--surface-2:#f4f7f8}
        body{background:#eef3f4;color:#142b3a;font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
        .topbar{background:rgba(250,252,252,.94);border-bottom:1px solid #dfe8ea;box-shadow:0 8px 30px rgba(14,40,52,.05);backdrop-filter:blur(18px)}
        .brand{font-weight:900;letter-spacing:-.065em}.brand-mark{background:linear-gradient(145deg,#0e9a79,#075d58);box-shadow:0 8px 20px rgba(8,127,104,.23);border-radius:12px}
        nav.main-nav a{border-radius:10px;font-weight:700;transition:all .18s ease}nav.main-nav a:hover{background:#e7f1ef;color:#087f68;transform:translateY(-1px)}nav.main-nav a.active{background:#e2f0ec;color:#087f68}
        main.container{max-width:1360px;padding-top:42px;padding-bottom:64px}
        h1.page-title{font-size:clamp(28px,3vw,40px);line-height:1.08;letter-spacing:-.065em;color:#102d3a;font-weight:880}
        p.page-sub{font-size:14px;line-height:1.75;color:#71818d}
        .card,.stat-box,.filter-bar{background:#fff;border:1px solid #e1e9ec;border-radius:18px;box-shadow:0 8px 28px rgba(16,43,57,.05)}
        .card{padding:25px}.stat-box{padding:19px}.stat-box .v{font-size:29px;letter-spacing:-.06em;font-weight:880;color:#143444}
        .filter-bar{padding:16px;gap:11px}input,select,textarea{border:1px solid #dce5e8;border-radius:11px;background:#fbfdfd}
        input:focus,select:focus,textarea:focus{border-color:#62aa98;box-shadow:0 0 0 3px rgba(8,127,104,.1);outline:0}
        .btn{border-radius:11px;font-weight:750;transition:all .18s ease}.btn:hover{transform:translateY(-1px);box-shadow:0 7px 16px rgba(18,45,58,.1)}
        .btn-primary{background:linear-gradient(135deg,#0b8c70,#086557);box-shadow:0 6px 16px rgba(8,127,104,.18)}
        .prod-card{border:1px solid #e2e9ec;border-radius:18px;overflow:hidden;box-shadow:0 5px 20px rgba(17,45,59,.04);transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease}
        .prod-card:hover{transform:translateY(-4px);border-color:#a9d5c9;box-shadow:0 18px 36px rgba(17,45,59,.11)}
        .prod-thumb{background:linear-gradient(145deg,#f8fbfb,#edf3f4)}.prod-title{color:#183646;font-weight:780;letter-spacing:-.025em}.price-big{color:#087f68;letter-spacing:-.05em}
        .table-wrap{border:1px solid #e3eaed;border-radius:14px}table.data-table th{background:#f1f6f6;color:#70818a}table.data-table td{padding-top:15px;padding-bottom:15px}
        .tabs{gap:6px;border-bottom-color:#e2e9ec}.tabs a{border-radius:10px 10px 0 0}
        .hero-panel{border-radius:22px;background:radial-gradient(circle at 86% 12%,rgba(96,216,174,.25),transparent 21rem),linear-gradient(120deg,#102d3b,#15534e 65%,#08765e);box-shadow:0 20px 48px rgba(16,45,59,.17)}
        .analysis-mini-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin-top:9px}
        .analysis-mini-grid span{display:flex;flex-direction:column;gap:2px;background:#f2f7f6;border:1px solid #e3ece9;border-radius:9px;padding:7px;min-width:0}
        .analysis-mini-grid b{font-size:11px;color:#193b49}.analysis-mini-grid small{font-size:9px;color:#84939a;line-height:1.2}
        .demo-notice{border:1px solid #e4dcfa;background:#f7f4ff;border-radius:13px}
        @media(max-width:680px){main.container{padding-top:25px}.card{padding:17px}.analysis-mini-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}

</style>
    </head>
    <body>
        <div class="box">
            <h1>MySQL bağlantısı qurula bilmədi</h1>
            <p>XAMPP-da verilənlər bazası hələ işləmir. Bunları yoxla:</p>
            <ol>
                <li><strong>XAMPP Control Panel</strong>-i aç.</li>
                <li><strong>Apache</strong> və <strong>MySQL</strong> yanında <strong>Start</strong> düyməsini bas (yaşıl olmalıdır).</li>
                <li>MySQL portun fərqlidirsə (məs. 3307), bu faylın yuxarısındakı <code>DB_PORT</code> və ya <code>DB_PASS</code> dəyərini düzəlt.</li>
                <li>Səhifəni yenilə (F5) — <code>qiymetizi</code> bazası avtomatik yaradılacaq.</li>
            </ol>
            <div class="err"><?= e($message) ?></div>
        </div>
    </body>
    </html><?php
}

// ======================== ƏSAS İŞƏ SALMA ========================
$pdo = init_db();

// ======================== EXPORT / SAMPLE CSV ENDPOINT ========================
$action = (string)($_GET['action'] ?? '');
if (PHP_SAPI === 'cli' && in_array('--sync-all', $argv ?? [], true)) {
    if (!in_array('--permission-confirmed', $argv ?? [], true)) {
        fwrite(STDERR, "Dayanıldı: mağazaların istifadə şərtlərini yoxlayıb məlumatların təkrar istifadəsinə icazə aldığını təsdiqləmək üçün --permission-confirmed parametrini əlavə et.\n");
        exit(2);
    }
    set_time_limit(0);
    $maxPages = 100000;
    foreach (($argv ?? []) as $arg) {
        if (preg_match('/^--limit=(\d+)$/', (string)$arg, $lm)) {
            $maxPages = max(1, (int)$lm[1]);
        }
    }
    foreach (SYNC_ENABLED_STORES as $syncSlug) {
        echo '== ' . $syncSlug . PHP_EOL;
        $doneCount = 0;
        $tot = ['inserted' => 0, 'updated' => 0, 'skipped' => 0];
        while ($doneCount < $maxPages) {
            $r = auto_sync_catalog($pdo, $syncSlug, min(200, $maxPages - $doneCount), 0);
            $tot['inserted'] += $r['inserted'];
            $tot['updated']  += $r['updated'];
            $tot['skipped']  += $r['skipped'];
            $doneCount       += $r['processed'];
            echo date('H:i:s') . ' işlənən: ' . $doneCount . ', yeni: ' . $tot['inserted'] . ', yenilənən: ' . $tot['updated']
                . ', buraxılan: ' . $tot['skipped'] . ', növbədə qalan: ' . $r['remaining'] . PHP_EOL;
            foreach (array_slice($r['errors'], 0, 3) as $syncError) {
                echo '  Xəta: ' . $syncError . PHP_EOL;
            }
            if ($r['processed'] === 0 || $r['remaining'] === 0) {
                break;
            }
        }
    }
    exit(0);
}

if ($action === 'download_sample_csv') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="qiymetizi_numune.csv"');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        // UTF-8 BOM so Microsoft Excel displays Azerbaijani characters correctly
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['store_slug', 'sku', 'title', 'price', 'old_price', 'url', 'image_url'], ',', '"', '\\');
        // Header-only template: never ship fabricated product names or prices.
        fclose($out);
    }
    exit;
}

if ($action === 'export_csv' && is_admin()) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="qiymetizi_export_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['store_slug', 'sku', 'title', 'price', 'old_price', 'url', 'image_url'], ',', '"', '\\');
        $rows = $pdo->query(
            'SELECT s.slug AS store_slug, o.sku, o.title, o.price, o.old_price, o.url, o.image_url
             FROM store_offers o JOIN stores s ON s.id = o.store_id ORDER BY s.slug, o.sku'
        )->fetchAll();
        $csvSafe = static function (mixed $v): string {
            $s = (string)($v ?? '');
            return ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) ? "'" . $s : $s;
        };
        foreach ($rows as $r) {
            fputcsv($out, [
                $csvSafe($r['store_slug']), $csvSafe($r['sku']), $csvSafe($r['title']),
                $r['price'], $r['old_price'] ?? '', $csvSafe($r['url'] ?? ''), $csvSafe($r['image_url'] ?? '')
            ], ',', '"', '\\');
        }
        fclose($out);
    }
    exit;
}

if ($action === 'logout') {
    unset($_SESSION['is_admin']);
    flash('success', 'Admin sessiyasından çıxış edildi.');
    redirect_to('?page=home');
}

// ======================== POST ƏMƏLİYYATLARI ========================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = (string)($_POST['form_action'] ?? '');
    verify_csrf();

    if ($postAction === 'user_register') {
        $name=trim((string)($_POST['display_name']??'')); $email=mb_strtolower(trim((string)($_POST['email']??'')),'UTF-8'); $pass=(string)($_POST['password']??'');
        if($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($pass)<8){flash('error','Ad, düzgün e-poçt və ən azı 8 simvolluq şifrə daxil et.');redirect_to('?page=account');}
        try{$st=$pdo->prepare('INSERT INTO users(display_name,email,password_hash) VALUES(?,?,?)');$st->execute([$name,$email,password_hash($pass,PASSWORD_DEFAULT)]);session_regenerate_id(true);$_SESSION['user_id']=(int)$pdo->lastInsertId();flash('success','Hesab yaradıldı.');}
        catch(PDOException $ex){flash('error','Bu e-poçt artıq qeydiyyatdan keçib.');} redirect_to('?page=account');
    }
    if ($postAction === 'user_login') {
        $email=mb_strtolower(trim((string)($_POST['email']??'')),'UTF-8');$pass=(string)($_POST['password']??'');$st=$pdo->prepare('SELECT id,password_hash FROM users WHERE email=? LIMIT 1');$st->execute([$email]);$u=$st->fetch();
        if($u && password_verify($pass,(string)$u['password_hash'])){session_regenerate_id(true);$_SESSION['user_id']=(int)$u['id'];flash('success','Şəxsi kabinetə daxil oldun.');}else{flash('error','E-poçt və ya şifrə yanlışdır.');}redirect_to('?page=account');
    }
    if ($postAction === 'user_logout') {unset($_SESSION['user_id']);session_regenerate_id(true);redirect_to('?page=home');}
    if ($postAction === 'favorite_toggle') {
        $uid=current_user_id();$pid=(int)($_POST['product_id']??0);if($uid<=0){flash('error','Seçilmişlər üçün əvvəlcə daxil ol.');redirect_to('?page=account');}
        $del=$pdo->prepare('DELETE FROM favorites WHERE user_id=? AND product_id=?');$del->execute([$uid,$pid]);
        if(!$del->rowCount())$pdo->prepare('INSERT IGNORE INTO favorites(user_id,product_id) VALUES(?,?)')->execute([$uid,$pid]);
        redirect_to('?page=product&id='.$pid);
    }
    if ($postAction === 'cart_add') {$pid=(int)($_POST['product_id']??0);$q=max(1,min(20,(int)($_POST['quantity']??1)));$st=$pdo->prepare('SELECT id FROM products WHERE id=?');$st->execute([$pid]);if($st->fetchColumn()!==false){$_SESSION['shopping_cart']=is_array($_SESSION['shopping_cart']??null)?$_SESSION['shopping_cart']:[];$_SESSION['shopping_cart'][$pid]=min(20,(int)($_SESSION['shopping_cart'][$pid]??0)+$q);flash('success','Səbətə əlavə edildi.');}redirect_to('?page=product&id='.$pid);}
    if ($postAction === 'cart_remove') {unset($_SESSION['shopping_cart'][(int)($_POST['product_id']??0)]);redirect_to('?page=basket');}
    if ($postAction === 'compare_set') {$ids=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['product_ids']??[])),fn($v)=>$v>0)));$_SESSION['compare_ids']=array_slice($ids,0,4);redirect_to('?page=compare');}

    if ($postAction === 'admin_login') {
        $lockUntil = (int)($_SESSION['login_lock_until'] ?? 0);
        if ($lockUntil > time()) {
            $wait = $lockUntil - time();
            flash('error', "Çox sayda uğursuz cəhd. {$wait} saniyə sonra yenidən yoxla.");
            redirect_to('?page=admin');
        }
        $u = trim((string)($_POST['username'] ?? ''));
        $p = (string)($_POST['password'] ?? '');
        if ($u === ADMIN_USER && hash_equals(ADMIN_PASS, $p)) {
            unset($_SESSION['login_attempts'], $_SESSION['login_lock_until']);
            session_regenerate_id(true);
            $_SESSION['is_admin'] = true;
            flash('success', 'Admin panelinə xoş gəldin!');
            redirect_to('?page=admin&tab=csv');
        }
        $attempts = (int)($_SESSION['login_attempts'] ?? 0) + 1;
        $_SESSION['login_attempts'] = $attempts;
        if ($attempts >= 5) {
            $_SESSION['login_lock_until'] = time() + 60;
            $_SESSION['login_attempts'] = 0;
            flash('error', 'Ardıcıl 5 səhv cəhd — giriş 60 saniyəlik bloklandı.');
        } else {
            flash('error', 'İstifadəçi adı və ya şifrə səhvdir (standart: admin / admin123).');
        }
        redirect_to('?page=admin');
    }

    if ($postAction === 'add_alert') {
        $pid    = (int)($_POST['product_id'] ?? 0);
        $email  = trim((string)($_POST['email'] ?? ''));
        $target = parse_price((string)($_POST['target_price'] ?? ''));
        if ($pid <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL) || $target === null) {
            flash('error', 'Düzgün e-poçt və hədəf qiymət daxil et.');
        } else {
            $chk = $pdo->prepare('SELECT p.id, (SELECT MIN(o.price) FROM store_offers o WHERE o.product_id = p.id) AS minp FROM products p WHERE p.id = ? LIMIT 1');
            $chk->execute([$pid]);
            $prodRow = $chk->fetch();
            if (!$prodRow) {
                flash('error', 'Məhsul tapılmadı.');
                redirect_to('?page=home');
            }
            $minP = $prodRow['minp'];
            $triggered = ($minP !== null && (float)$minP <= $target) ? 1 : 0;
            $ins = $pdo->prepare('INSERT INTO price_alerts (product_id, email, target_price, is_triggered) VALUES (?, ?, ?, ?)');
            $ins->execute([$pid, $email, $target, $triggered]);
            if ($triggered) {
                flash('success', 'Alarm yaradıldı — və hazırkı qiymət artıq hədəf qiymətində (və ya daha ucuz)dır!');
            } else {
                flash('success', 'Qiymət alarmı yadda saxlanıldı: ' . money($target));
            }
        }
        redirect_to('?page=product&id=' . $pid);
    }

    // Admin-only actions below
    if (!is_admin()) {
        flash('error', 'Bu əməliyyat üçün admin girişi tələb olunur.');
        redirect_to('?page=admin');
    }

    if ($postAction === 'delete_all_products') {
        if (($_POST['confirm_delete_all_products'] ?? '') !== 'DELETE_ALL') {
            flash('error', 'Bütün məhsulları silmək üçün təsdiq mətnini düzgün daxil et.');
        } else {
            try {
                $pdo->beginTransaction();
                $productCount = (int)$pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
                $offerCount = (int)$pdo->query('SELECT COUNT(*) FROM store_offers')->fetchColumn();
                // Remove product-linked view events; product relations cascade automatically.
                $pdo->exec('DELETE FROM site_events WHERE product_id IS NOT NULL');
                $pdo->exec('DELETE FROM products');
                $pdo->commit();
                invalidate_deal_cache($pdo);
                flash('success', $productCount . ' məhsul və ' . $offerCount . ' mağaza təklifi silindi. Demo və real kataloq boşaldıldı; istifadəçilər, mağazalar və API konfiqurasiyaları saxlanıldı.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                flash('error', 'Məhsullar silinə bilmədi: ' . $e->getMessage());
            }
        }
        redirect_to('?page=admin&tab=overview');
    }
    if ($postAction === 'seed_demo_catalog') {
        if (empty($_POST['confirm_replace_catalog'])) {
            flash('error', 'Demo kataloqu yeniləmək üçün təsdiq qutusunu işarələ.');
        } else {
            try {
                $demoCount = seed_demo_catalog($pdo);
                flash('success', $demoCount . ' demo məhsul yeniləndi (4 kateqoriya × 60). Real məhsullar və onların qiymət tarixçəsi saxlanıldı.');
            } catch (Throwable $e) {
                flash('error', 'Demo kataloq yaradıla bilmədi: ' . $e->getMessage());
            }
        }
        redirect_to('?page=admin&tab=demo');
    }

    if ($postAction === 'save_integration') {
        $slug=normalize_store_slug((string)($_POST['integration_store']??''));$allowed=['kontakt','irshad','bytelecom','soliton','bakuelectronics'];
        $endpoint=trim((string)($_POST['integration_endpoint']??''));$format=strtolower((string)($_POST['integration_format']??'json'));
        $itemsPath=trim((string)($_POST['integration_items_path']??''));$authHeader=trim((string)($_POST['integration_auth_header']??''));$authPrefix=(string)($_POST['integration_auth_prefix']??'');$mapping=[];
        foreach(['sku','title','price','old_price','url','image','brand','stock'] as $field)$mapping[$field]=trim((string)($_POST['map_'.$field]??''));
        if(!in_array($slug,$allowed,true)||!is_public_http_url($endpoint)||!in_array($format,['json','xml'],true))flash('error','Mağaza, ictimai API ünvanı və JSON/XML formatını düzgün seç.');
        elseif($authHeader!==''&&preg_match('/^[A-Za-z0-9-]{1,80}$/',$authHeader)!==1)flash('error','Auth header adı yalnız hərf, rəqəm və defisdən ibarət olmalıdır.');
        else{$json=json_encode($mapping,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);$st=$pdo->prepare('INSERT INTO store_integrations (store_slug,endpoint,feed_format,items_path,auth_header,auth_prefix,field_map_json) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE endpoint=VALUES(endpoint),feed_format=VALUES(feed_format),items_path=VALUES(items_path),auth_header=VALUES(auth_header),auth_prefix=VALUES(auth_prefix),field_map_json=VALUES(field_map_json)');$st->execute([$slug,$endpoint,$format,mb_substr($itemsPath,0,255),$authHeader,mb_substr($authPrefix,0,100),$json]);flash('success','API konfiqurasiyası yadda saxlanıldı. Token bazada saxlanmır.');}
        redirect_to('?page=admin&tab=integrations&store='.urlencode($slug));
    }
    if ($postAction === 'sync_integration') {
        $slug=normalize_store_slug((string)($_POST['integration_store']??''));$st=$pdo->prepare('SELECT * FROM store_integrations WHERE store_slug=? LIMIT 1');$st->execute([$slug]);$cfg=$st->fetch();
        if(!$cfg)flash('error','Əvvəlcə mağazanın API konfiqurasiyasını yadda saxla.');
        else{$token=trim((string)($_POST['integration_token']??''));if(strlen($token)>4000||preg_match('/[\r\n]/',$token))flash('error','API token formatı düzgün deyil.');
            else{set_time_limit(60);$report=integration_sync_feed($pdo,$cfg,$token);$msg='API idxalı: '.$report['inserted'].' yeni, '.$report['updated'].' yenilənən, '.$report['skipped'].' buraxılan.';if(!empty($report['errors']))$msg.=' '.implode(' | ',array_slice($report['errors'],0,3));flash(empty($report['errors'])?'success':'error',$msg);}}
        redirect_to('?page=admin&tab=integrations&store='.urlencode($slug));
    }

    if ($postAction === 'sync_catalog') {
        $storeSlug = normalize_store_slug((string)($_POST['sync_store'] ?? ''));
        // This opt-in confirms the site owner has checked the store's terms and has permission to reuse catalogue data.
        if (empty($_POST['catalog_permission'])) {
            flash('error', 'Əvvəlcə mağazanın istifadə şərtlərini yoxladığını və kataloq məlumatlarını yenidən istifadə etməyə icazən olduğunu təsdiqlə.');
        } else {
            set_time_limit(90);
            $rep = auto_sync_catalog($pdo, $storeSlug, 300, 40);
            $_SESSION['last_catalog_report'] = $rep;
            flash(empty($rep['errors']) ? 'success' : 'error', 'Kataloq sinxronizasiyası: ' . $rep['inserted'] . ' yeni, ' . $rep['updated'] . ' yenilənən, ' . $rep['skipped'] . ' buraxılan. Növbədə qalan: ' . $rep['remaining'] . '.');
        }
        redirect_to('?page=admin&tab=scraper');
    }

    if ($postAction === 'import_csv') {
        $autoLink = !empty($_POST['auto_link']);
        $rawCsv = '';
        if (!empty($_FILES['csv_file']['tmp_name']) && (int)($_FILES['csv_file']['error'] ?? 1) === UPLOAD_ERR_OK) {
            $content = file_get_contents((string)$_FILES['csv_file']['tmp_name']);
            if ($content !== false) {
                $rawCsv = $content;
            }
        } elseif (trim((string)($_POST['csv_text'] ?? '')) !== '') {
            $rawCsv = (string)$_POST['csv_text'];
        }

        if ($rawCsv === '') {
            flash('error', 'Zəhmət olmasa .csv faylı seç və ya CSV mətni yapışdır.');
        } else {
            $rep = import_csv_content($pdo, $rawCsv, $autoLink);
            $_SESSION['last_csv_report'] = $rep;
            if ($rep['inserted'] > 0 || $rep['updated'] > 0) {
                invalidate_deal_cache($pdo);
                flash('success', "CSV idxalı tamamlandı: {$rep['inserted']} yeni təklif əlavə olundu, {$rep['updated']} təklif yeniləndi, {$rep['skipped']} sətir buraxıldı.");
            } else {
                flash('error', 'Heç bir sətir idxal olunmadı. Aşağıdakı xəta hesabatını yoxla.');
            }
        }
        redirect_to('?page=admin&tab=csv');
    }

    if ($postAction === 'test_scraper') {
        $url = safe_url((string)($_POST['scrape_url'] ?? ''));
        $respectRobots = !empty($_POST['respect_robots']);
        $saveOfferId   = (int)($_POST['save_offer_id'] ?? 0);

        if ($url === '') {
            flash('error', 'Düzgün http:// və ya https:// URL daxil et.');
            redirect_to('?page=admin&tab=scraper');
        }
        if (!is_public_http_url($url)) {
            $pdo->prepare('INSERT INTO scraper_logs (store_slug, url, status, detected_price, method, message) VALUES (?, ?, ?, NULL, ?, ?)')
                ->execute(['blocked', $url, 'blocked', 'ssrf', 'Lokal/özəl şəbəkə ünvanına sorğu bloklandı.']);
            flash('error', 'Təhlükəsizlik: lokal və ya özəl şəbəkə ünvanlarını yoxlamaq olmaz.');
            redirect_to('?page=admin&tab=scraper');
        }
        $hostSlug = normalize_store_slug((string)(parse_url($url, PHP_URL_HOST) ?? ''));
        if (!in_array($hostSlug, ['kontakt', 'irshad', 'bytelecom', 'soliton', 'bakuelectronics'], true)) {
            $hostSlug = (string)(parse_url($url, PHP_URL_HOST) ?? 'other');
        }

        $allowed = true;
        $robotsNote = 'robots.txt yoxlaması ötürüldü.';
        if ($respectRobots) {
            [$allowed, $robotsNote] = robots_allows($url);
        }

        if (!$allowed) {
            $pdo->prepare('INSERT INTO scraper_logs (store_slug, url, status, detected_price, method, message) VALUES (?, ?, ?, NULL, ?, ?)')
                ->execute([$hostSlug, $url, 'blocked', 'robots.txt', $robotsNote]);
            flash('error', $robotsNote);
        } else {
            $res = http_fetch_url($url, 12);
            if (!$res['ok']) {
                $pdo->prepare('INSERT INTO scraper_logs (store_slug, url, status, detected_price, method, message) VALUES (?, ?, ?, NULL, ?, ?)')
                    ->execute([$hostSlug, $url, 'error', 'HTTP', $res['error']]);
                flash('error', 'Səhifə çəkilə bilmədi: ' . $res['error']);
            } else {
                $ext = extract_price_from_html($res['body']);
                if ($ext['price'] !== null) {
                    $msg = $robotsNote . ($ext['title'] !== '' ? ' | Başlıq: ' . mb_substr($ext['title'], 0, 80) : '');
                    $pdo->prepare('INSERT INTO scraper_logs (store_slug, url, status, detected_price, method, message) VALUES (?, ?, ?, ?, ?, ?)')
                        ->execute([$hostSlug, $url, 'ok', $ext['price'], $ext['method'], $msg]);
                    if ($saveOfferId > 0) {
                        $chkOf = $pdo->prepare('SELECT id, old_price FROM store_offers WHERE id = ? LIMIT 1');
                        $chkOf->execute([$saveOfferId]);
                        $ofRow = $chkOf->fetch();
                        if (!$ofRow) {
                            flash('error', "Qiymət tapıldı ({$ext['method']}): " . money($ext['price']) . ', lakin seçilmiş təklif bazada tapılmadı.');
                        } else {
                            $pdo->prepare('UPDATE store_offers SET price = ?, url = ?, last_checked_at = NOW() WHERE id = ?')
                                ->execute([$ext['price'], $url, $saveOfferId]);
                            $pdo->prepare('INSERT INTO price_history (offer_id, price, old_price, recorded_at) VALUES (?, ?, ?, NOW())')
                                ->execute([$saveOfferId, $ext['price'], $ofRow['old_price']]);
                            invalidate_deal_cache($pdo);
                            flash('success', "Qiymət tapıldı ({$ext['method']}): " . money($ext['price']) . " və təklif yeniləndi!");
                        }
                    } else {
                        flash('success', "Qiymət tapıldı ({$ext['method']}): " . money($ext['price']));
                    }
                } else {
                    $pdo->prepare('INSERT INTO scraper_logs (store_slug, url, status, detected_price, method, message) VALUES (?, ?, ?, NULL, ?, ?)')
                        ->execute([$hostSlug, $url, 'not_found', 'none', 'Qiymət HTML-də tapılmadı (sayt JavaScript ilə yükləyir və ya bot qorunması var). CSV idxalından istifadə et.']);
                    flash('error', 'Qiymət HTML-də tapılmadı — sayt JavaScript/Cloudflare istifadə edir ola bilər. Belə hallarda CSV idxalı ən etibarlı üsuldur.');
                }
            }
        }
        redirect_to('?page=admin&tab=scraper');
    }

    if ($postAction === 'add_product') {
        $title = trim((string)($_POST['title'] ?? ''));
        $brand = trim((string)($_POST['brand'] ?? ''));
        $catSlug = trim((string)($_POST['category_slug'] ?? ''));
        $img   = safe_url((string)($_POST['image_url'] ?? ''));
        $storeSlug = normalize_store_slug((string)($_POST['store_slug'] ?? ''));
        $sku   = trim((string)($_POST['sku'] ?? ''));
        $price = parse_price((string)($_POST['price'] ?? ''));
        $oldP  = parse_price((string)($_POST['old_price'] ?? ''));
        $url   = safe_url((string)($_POST['url'] ?? ''));

        if ($title === '') {
            flash('error', 'Məhsul adı boş ola bilməz.');
            redirect_to('?page=admin&tab=products');
        }
        $catInfo = detect_category_slug($title);
        $catMap = [
            'smartfonlar' => ['smartfonlar', 'Smartfonlar', 'phone'],
            'qulaqliqlar' => ['qulaqliqlar', 'Qulaqlıqlar', 'headphones'],
            'powerbank-aksesuar' => ['powerbank-aksesuar', 'Powerbank & Aksesuar', 'battery'],
            'noutbuklar' => ['noutbuklar', 'Noutbuklar', 'laptop'],
            'planset-saat' => ['planset-saat', 'Planşet & Saat', 'watch'],
            'diger' => ['diger', 'Digər', 'box'],
        ];
        if (isset($catMap[$catSlug])) {
            $catInfo = $catMap[$catSlug];
        }
        $storeMap = get_store_map($pdo);
        $hasOffer = (isset($storeMap[$storeSlug]) && $price !== null);
        if ($hasOffer && $sku !== '') {
            $dupSku = $pdo->prepare('SELECT id FROM store_offers WHERE store_id = ? AND sku = ? LIMIT 1');
            $dupSku->execute([(int)$storeMap[$storeSlug]['id'], $sku]);
            if ($dupSku->fetchColumn() !== false) {
                flash('error', "Bu mağazada ('{$storeSlug}') eyni SKU ('{$sku}') artıq mövcuddur.");
                redirect_to('?page=admin&tab=products');
            }
        }
        $brandId = get_or_create_brand($pdo, $brand !== '' ? $brand : detect_brand_name($title));
        $catId   = get_or_create_category($pdo, $catInfo[0], $catInfo[1], $catInfo[2]);
        $baseSlug = slugify($title);
        $prodSlug = $baseSlug;
        $chk = $pdo->prepare('SELECT id FROM products WHERE slug = ? LIMIT 1');
        $i = 2;
        while (true) {
            $chk->execute([$prodSlug]);
            if ($chk->fetchColumn() === false) {
                break;
            }
            $prodSlug = substr($baseSlug, 0, 165) . '-' . $i++;
        }
        $pdo->prepare('INSERT INTO products (title, slug, brand_id, category_id, image_url, specs_json, description, is_demo) VALUES (?, ?, ?, ?, ?, ?, ?, 0)')
            ->execute([$title, $prodSlug, $brandId, $catId, $img, '{}', 'Admin paneldən əlavə olunub.']);
        $pid = (int)$pdo->lastInsertId();

        if ($hasOffer) {
            if ($sku === '') {
                $sku = strtoupper(substr($storeSlug, 0, 2)) . '-' . $pid . '-' . substr(md5($title), 0, 4);
            }
            $pdo->prepare('INSERT INTO store_offers (product_id, store_id, sku, title, price, old_price, url, image_url, in_stock) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)')
                ->execute([$pid, (int)$storeMap[$storeSlug]['id'], $sku, $title, $price, $oldP, $url, $img]);
            $oid = (int)$pdo->lastInsertId();
            if ($oid > 0) {
                $pdo->prepare('INSERT INTO price_history (offer_id, price, old_price) VALUES (?, ?, ?)')->execute([$oid, $price, $oldP]);
            }
        }
        invalidate_deal_cache($pdo);
        flash('success', 'Məhsul əlavə edildi.');
        redirect_to('?page=admin&tab=products');
    }

    if ($postAction === 'link_offer') {
        $offerId  = (int)($_POST['offer_id'] ?? 0);
        $targetId = (int)($_POST['target_product_id'] ?? 0);
        if ($offerId <= 0 || $targetId <= 0) {
            flash('error', 'Düzgün təklif və hədəf məhsul seç.');
        } else {
            $chkO = $pdo->prepare('SELECT id FROM store_offers WHERE id = ? LIMIT 1');
            $chkO->execute([$offerId]);
            $chkP = $pdo->prepare('SELECT id FROM products WHERE id = ? LIMIT 1');
            $chkP->execute([$targetId]);
            if ($chkO->fetchColumn() === false || $chkP->fetchColumn() === false) {
                flash('error', 'Seçilmiş təklif və ya məhsul bazada tapılmadı.');
            } else {
                $pdo->prepare('UPDATE store_offers SET product_id = ? WHERE id = ?')->execute([$targetId, $offerId]);
                invalidate_deal_cache($pdo);
                flash('success', 'Təklif seçilmiş məhsula uğurla bağlandı.');
            }
        }
        redirect_to('?page=admin&tab=products');
    }

    if ($postAction === 'delete_product') {
        $pid = (int)($_POST['product_id'] ?? 0);
        if ($pid > 0) {
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$pid]);
            invalidate_deal_cache($pdo);
            flash('success', 'Məhsul və ona bağlı təkliflər silindi.');
        }
        redirect_to('?page=admin&tab=products');
    }

    if ($postAction === 'delete_offer') {
        $oid = (int)($_POST['offer_id'] ?? 0);
        if ($oid > 0) {
            $pdo->prepare('DELETE FROM store_offers WHERE id = ?')->execute([$oid]);
            invalidate_deal_cache($pdo);
            flash('success', 'Təklif silindi.');
        }
        redirect_to('?page=admin&tab=products');
    }

}

// ======================== MƏLUMATLAR VƏ ROUTING ========================
$page = (string)($_GET['page'] ?? 'home');
$validPages = ['home', 'product', 'deals', 'setup', 'duel', 'admin', 'account', 'compare', 'basket', 'analytics', 'opportunities'];
if (!in_array($page, $validPages, true)) {
    $page = 'home';
}

$categories  = $pdo->query('SELECT * FROM categories ORDER BY name ASC')->fetchAll();
$brands      = $pdo->query('SELECT b.* FROM brands b JOIN products p ON p.brand_id = b.id GROUP BY b.id, b.name, b.slug HAVING COUNT(*) >= 2 ORDER BY b.name ASC LIMIT 300')->fetchAll();
$stores      = $pdo->query('SELECT * FROM stores ORDER BY id ASC')->fetchAll();

// Dashboard stats (cəmi saylar SQL ilə; endirim sayları 10 dəqiqəlik keşdən)
$statTotalProducts = (int)$pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
$statTotalOffers   = (int)$pdo->query('SELECT COUNT(*) FROM store_offers')->fetchColumn();
$statRealProducts  = (int)$pdo->query('SELECT COUNT(*) FROM products WHERE is_demo = 0')->fetchColumn();
$statDemoProducts  = (int)$pdo->query('SELECT COUNT(*) FROM products WHERE is_demo = 1')->fetchColumn();
$statFakeCount     = 0;
$statRealCount     = 0;

// Hər səhifə yalnız özünə lazım olan məhsulları yükləyir (minlərlə məhsulda yaddaş/sürət üçün)
$perPage     = 24;
$pageNo      = max(1, (int)($_GET['p'] ?? 1));
$homeTotal   = 0;
$allProducts  = [];
$allOffers    = [];
$linkProducts = [];
$user=current_user($pdo);
$compareIds=array_slice(array_values(array_unique(array_filter(array_map('intval',(array)($_SESSION['compare_ids']??[]))))),0,4);
$cartItems=is_array($_SESSION['shopping_cart']??null)?$_SESSION['shopping_cart']:[];

if ($page === 'home') {
    $dealCache     = get_deal_cache($pdo);
    $statFakeCount = (int)$dealCache['fake_offers'];
    $statRealCount = (int)$dealCache['real_offers'];
    [$homeIds, $homeTotal, $pageNo] = home_product_ids($pdo, [
        'q'     => trim((string)($_GET['q'] ?? '')),
        'cat'   => (string)($_GET['cat'] ?? ''),
        'store' => (string)($_GET['store'] ?? ''),
        'brand' => (string)($_GET['brand'] ?? ''),
        'deal'  => (string)($_GET['deal'] ?? ''),
        'sort'  => (string)($_GET['sort'] ?? 'cheapest'),
    ], $pageNo, $perPage);
    $allProducts = load_catalog_data($pdo, $homeIds)['products'];
} elseif ($page === 'product') {
    $viewedId=(int)($_GET['id']??0);
    if($viewedId>0){$pdo->prepare("INSERT INTO site_events(event_type,product_id) VALUES('product_view',?)")->execute([$viewedId]);}
    $allProducts = load_catalog_data($pdo, [$viewedId])['products'];
} elseif ($page === 'deals') {
    $dealCache   = get_deal_cache($pdo);
    $allProducts = load_catalog_data($pdo, $dealCache['ids'])['products'];
} elseif ($page === 'setup') {
    $setupIds = [];
    $setupLow  = $pdo->prepare('SELECT p.id FROM products p JOIN store_offers o ON o.product_id = p.id WHERE p.category_id = ? GROUP BY p.id ORDER BY MIN(o.price) ASC LIMIT 60');
    $setupHigh = $pdo->prepare('SELECT p.id FROM products p JOIN store_offers o ON o.product_id = p.id WHERE p.category_id = ? GROUP BY p.id ORDER BY MIN(o.price) DESC LIMIT 60');
    foreach ($categories as $setupCat) {
        $setupLow->execute([(int)$setupCat['id']]);
        $setupHigh->execute([(int)$setupCat['id']]);
        $setupIds = array_merge($setupIds, $setupLow->fetchAll(PDO::FETCH_COLUMN), $setupHigh->fetchAll(PDO::FETCH_COLUMN));
    }
    $allProducts = load_catalog_data($pdo, $setupIds)['products'];
} elseif ($page === 'opportunities') {
    $dealCache=get_deal_cache($pdo);
    $allProducts=load_catalog_data($pdo,$dealCache['ids'])['products'];
} elseif ($page === 'compare') {
    $allProducts=load_catalog_data($pdo,$compareIds)['products'];
} elseif ($page === 'basket') {
    $allProducts=load_catalog_data($pdo,array_keys($cartItems))['products'];
} elseif ($page === 'account' && $user) {
    $fav=$pdo->prepare('SELECT product_id FROM favorites WHERE user_id=? ORDER BY created_at DESC LIMIT 100');$fav->execute([(int)$user['id']]);
    $allProducts=load_catalog_data($pdo,array_map('intval',$fav->fetchAll(PDO::FETCH_COLUMN)))['products'];
} elseif ($page === 'admin' && is_admin()) {
    $adminIds     = $pdo->query('SELECT id FROM products ORDER BY id DESC LIMIT 200')->fetchAll(PDO::FETCH_COLUMN);
    $adminData    = load_catalog_data($pdo, $adminIds);
    $allProducts  = $adminData['products'];
    $allOffers    = $adminData['offers'];
    $linkProducts = $pdo->query('SELECT id, title FROM products ORDER BY id DESC LIMIT 1000')->fetchAll();
}

$flashes = pop_flashes();
?>
<!DOCTYPE html>
<html lang="az">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(APP_NAME) ?> — Qiymət Müqayisəsi & Saxta Endirim Detektoru</title>
    <style>
        :root {
            --bg: #f5f7fb;
            --surface: #ffffff;
            --surface-2: #f1f4f8;
            --surface-3: #e8edf4;
            --border: #e4e9f0;
            --text: #172033;
            --muted: #758197;
            --green: #087f5b;
            --green-bg: #e7f6ef;
            --red: #d9485f;
            --red-bg: #fff0f1;
            --amber: #b7791f;
            --amber-bg: #fff6df;
            --radius: 18px;
            --radius-sm: 12px;
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            margin: 0;
            background:
                radial-gradient(ellipse at 12% 0%, rgba(13,148,136,.07), transparent 34rem),
                var(--bg);
            color: var(--text);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            line-height: 1.5;
            letter-spacing: -.01em;
            -webkit-font-smoothing: antialiased;
        }
        a { color: inherit; text-decoration: none; transition: color .15s ease; }
        ::selection { background: rgba(8,127,91,.18); }
        .container { max-width: 1320px; margin: 0 auto; padding: 0 28px; }
        .num { font-variant-numeric: tabular-nums; }

        /* Header */
        header.topbar {
            position: sticky; top: 0; z-index: 40;
            background: rgba(255,255,255,.88);
            backdrop-filter: blur(18px);
            border-bottom: 1px solid rgba(222,229,238,.9);
            box-shadow: 0 5px 24px rgba(23,32,51,.035);
        }
        .topbar-inner {
            display: flex; align-items: center; justify-content: space-between;
            gap: 24px; min-height: 76px; flex-wrap: wrap; padding: 12px 0;
        }
        .brand {
            display: flex; align-items: center; gap: 11px;
            font-size: 21px; font-weight: 800; letter-spacing: -.055em;
        }
        .brand-mark {
            width: 42px; height: 42px; border-radius: 14px;
            display: grid; place-items: center; color: #fff;
            background: linear-gradient(145deg,#0f9f78,#08634f);
            box-shadow: 0 7px 16px rgba(8,127,91,.2);
        }
        .brand span em { font-style: normal; color: #0b8b68; }
        nav.main-nav { display: flex; align-items: center; gap: 5px; flex-wrap: wrap; }
        nav.main-nav a {
            color: #68758b; padding: 10px 14px; border-radius: 11px;
            font-size: 13px; font-weight: 650; border: 1px solid transparent;
            transition: all .15s ease;
        }
        nav.main-nav a:hover { background: #f1f5f9; color: #172033; }
        nav.main-nav a.active {
            color: #087f5b; background: #eaf7f1; border-color: #d7eee3;
        }
        nav.main-nav a.nav-cta {
            color: #fff; background: #172b3a; border-color: #172b3a;
        }
        nav.main-nav a.nav-cta:hover { background: #234456; }

        main { padding: 38px 0 76px; }

        /* Flashes */
        .flash {
            padding: 13px 16px; border-radius: 12px; margin-bottom: 18px;
            font-size: 14px; border: 1px solid var(--border);
            display: flex; align-items: center; gap: 10px;
        }
        .flash.success { color: #087f5b; background: #eaf8f1; border-color: #ccebdc; }
        .flash.error   { color: #c93850; background: #fff1f2; border-color: #f7d3d9; }

        /* Surfaces & Typography */
        h1.page-title {
            font-size: clamp(29px, 3vw, 42px); line-height: 1.12;
            letter-spacing: -.055em; font-weight: 800; color: #152238;
            margin: 0 0 10px;
        }
        p.page-sub { margin: 0 0 28px; color: #748197; font-size: 15px; line-height: 1.7; max-width: 760px; }
        .card, .stat-box, .filter-bar {
            background: #fff; border: 1px solid #e6ebf2;
            border-radius: 18px; box-shadow: 0 8px 26px rgba(28,43,67,.045);
        }
        .card { padding: 24px; }
        .stats-row {
            display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin-bottom: 28px;
        }
        .stats-row-3 { grid-template-columns: repeat(3, 1fr); }
        .stat-box { padding: 20px 22px; position: relative; overflow: hidden; }
        .stat-box:after {
            content: ""; position: absolute; width: 78px; height: 78px; border-radius: 50%;
            right: -25px; top: -30px; background: rgba(8,127,91,.055);
        }
        .stat-box .k { color: #7c899d; font-size: 12px; font-weight: 650; letter-spacing: .035em; text-transform: uppercase; margin-bottom: 6px; }
        .stat-box .v { color: #172033; font-size: 31px; font-weight: 800; letter-spacing: -.05em; }
        .stat-box.green .v { color: #07815c; }
        .stat-box.red .v { color: #d9485f; }

        /* Filters & Forms */
        .filter-bar {
            padding: 15px; margin-bottom: 26px;
            display: grid; grid-template-columns: minmax(220px,1.8fr) repeat(4,minmax(130px,1fr)) auto;
            gap: 11px; align-items: center;
        }
        .setup-form {
            margin-bottom: 20px; display: grid;
            grid-template-columns: 1fr 1fr auto auto; gap: 12px; align-items: end;
        }
        .duel-form {
            margin-bottom: 20px; display: grid;
            grid-template-columns: 1fr 1fr auto; gap: 12px; align-items: end;
        }
        input[type=text], input[type=search], input[type=email], input[type=number],
        input[type=url], input[type=password], select, textarea {
            width: 100%; color: #243248; background: #f8fafc; border: 1px solid #e1e7ef;
            border-radius: 11px; padding: 12px 13px; min-height: 44px;
            font-size: 13px; font-family: inherit; outline: none;
            transition: border-color .18s, box-shadow .18s, background .18s;
        }
        input::placeholder, textarea::placeholder { color: #9aa5b5; }
        input:focus, select:focus, textarea:focus {
            background: #fff; border-color: #0b9870;
            box-shadow: 0 0 0 3px rgba(8,127,91,.10);
        }
        textarea {
            min-height: 110px; resize: vertical;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12.5px;
        }
        label.lbl { display: block; font-size: 12px; color: var(--muted); margin-bottom: 5px; font-weight: 500; }

        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 7px;
            border: 1px solid #dfe6ee; background: #fff; color: #344258;
            border-radius: 11px; padding: 11px 16px; font-size: 14px; font-weight: 700;
            cursor: pointer; white-space: nowrap;
            box-shadow: 0 2px 5px rgba(28,43,67,.035);
            transition: transform .18s, box-shadow .18s, background .18s;
        }
        .btn:hover { background: #f6f9fc; transform: translateY(-1px); box-shadow: 0 6px 14px rgba(28,43,67,.08); }
        .btn-primary {
            background: linear-gradient(135deg,#0b936c,#087454);
            color: #fff; border-color: #087f5b;
            box-shadow: 0 6px 14px rgba(8,127,91,.17);
        }
        .btn-primary:hover { background: linear-gradient(135deg,#0a845f,#06664d); filter: none; }
        .btn-danger { background: #fff1f2; color: #c93850; border-color: #ffd9df; }
        .btn-danger:hover { background: #ffe4e8; }
        .btn-sm { padding: 6px 11px; font-size: 12.5px; border-radius: 8px; }
        .btn-xs { padding: 2px 7px; font-size: 11px; border-radius: 6px; box-shadow: none; }

        .chips { display: flex; flex-wrap: wrap; gap: 9px; margin-bottom: 17px; }
        .chip {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 8px 15px; border-radius: 999px; background: #fff;
            border: 1px solid #e3e9f0; color: #69778c; font-size: 13px; font-weight: 600;
            box-shadow: 0 2px 6px rgba(28,43,67,.025);
        }
        .chip:hover, .chip.active {
            color: #087f5b; background: #eaf7f1; border-color: #bfe6d4;
        }

        /* Badges */
        .badge {
            display: inline-flex; align-items: center; gap: 5px;
            border-radius: 999px; padding: 5px 10px; font-size: 11px; font-weight: 750;
            letter-spacing: 0.01em; white-space: nowrap;
        }
        .badge-green { color: #087f5b; background: #e4f6ed; }
        .badge-red   { color: #c93850; background: #fff0f2; }
        .badge-amber { color: #98620d; background: #fff5dc; }
        .badge-muted { color: #68758a; background: #f0f3f7; }
        .store-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }

        /* Product Grid */
        .grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 19px; }
        .demo-notice{display:flex;align-items:center;gap:12px;padding:13px 16px;margin:0 0 20px;border:1px solid #ded5ff;background:linear-gradient(100deg,#f5f1ff,#fbfaff);border-radius:14px;color:#51427b;font-size:13px;line-height:1.55}
        .demo-notice strong,.demo-badge{flex:0 0 auto;background:#e9e1ff;color:#6545b7;border-radius:999px;padding:5px 9px;font-size:10px;font-weight:850;letter-spacing:.06em}
        .demo-badge{background:#f0ebff;color:#6844c6}
        .hero-panel{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(220px,.7fr);gap:24px;align-items:center;padding:34px 38px;margin:0 0 24px;border-radius:24px;overflow:hidden;background:radial-gradient(circle at 85% 20%,rgba(39,190,151,.32),transparent 24rem),linear-gradient(120deg,#10283a,#123d49 58%,#0b6656);color:#fff;box-shadow:0 18px 42px rgba(15,48,62,.15)}
        .hero-panel .page-title{color:#fff;margin:8px 0 10px;max-width:760px}
        .hero-panel .page-sub{color:rgba(255,255,255,.72);margin:0;max-width:700px}
        .hero-eyebrow{font-size:10px;font-weight:850;letter-spacing:.16em;color:#8ce2c4}
        .hero-pills{display:flex;gap:8px;flex-wrap:wrap;margin-top:18px}
        .hero-pills span{font-size:11px;color:#e2f5ee;border:1px solid rgba(255,255,255,.18);background:rgba(255,255,255,.08);border-radius:999px;padding:7px 10px}
        .hero-side{border:1px solid rgba(255,255,255,.16);background:rgba(255,255,255,.08);backdrop-filter:blur(10px);border-radius:18px;padding:20px}
        .hero-side .big{font-size:35px;line-height:1;font-weight:850;letter-spacing:-.06em}
        .hero-side .small{font-size:12px;color:rgba(255,255,255,.68);margin-top:8px}
        .hero-side .rule{height:1px;background:rgba(255,255,255,.15);margin:16px 0}
        .prod-card {
            background: #fff; border: 1px solid #e5eaf1; border-radius: 19px;
            overflow: hidden; display: flex; flex-direction: column;
            box-shadow: 0 7px 22px rgba(28,43,67,.045);
            transition: transform .22s ease, box-shadow .22s ease, border-color .22s ease;
        }
        .prod-card:hover {
            border-color: #c8ded5; transform: translateY(-5px);
            box-shadow: 0 17px 34px rgba(28,43,67,.10);
        }
        .prod-thumb {
            height: 218px; background: linear-gradient(180deg,#fbfcfe,#f3f6fa);
            display: flex; align-items: center; justify-content: center;
            position: relative; border-bottom: 1px solid #edf0f4; overflow: hidden;
        }
        .prod-thumb img { width: 100%; height: 100%; object-fit: contain; padding: 19px; transition: transform .35s ease; }
        .prod-card:hover .prod-thumb img { transform: scale(1.045); }
        .thumb-badges { position: absolute; top: 13px; left: 13px; right: 13px; display: flex; justify-content: space-between; gap: 6px; }
        .prod-body { padding: 18px 19px 20px; display: flex; flex-direction: column; flex: 1; gap: 12px; }
        .prod-meta { color: #8490a2; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .045em; display: flex; justify-content: space-between; }
        .prod-title { color: #1c2a3e; font-size: 16px; line-height: 1.45; font-weight: 750; min-height: 46px; margin: 0; }
        .prod-price-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-top: auto; }
        .price-big { color: #087f5b; font-size: 23px; font-weight: 850; letter-spacing: -.045em; }
        .price-old { color: #9aa4b2; font-size: 12px; text-decoration: line-through; margin-left: 6px; }
        .mini-offers { border-top: 1px solid #edf0f4; padding-top: 12px; display: flex; flex-direction: column; gap: 9px; }
        .mini-offer-line { display: flex; align-items: center; justify-content: space-between; font-size: 12px; color: #778499; }
        .mini-offer-line strong { color: #26364c; font-weight: 750; }
        .admin-offer-chip {
            display: inline-flex; align-items: center; gap: 5px;
            background: #f1f4f8; border: 1px solid #e4e9f0; border-radius: 8px;
            padding: 3px 6px; font-size: 11.5px; color: #344258; margin: 4px 4px 0 0;
        }

        /* Tables */
        .table-wrap { overflow-x: auto; border: 1px solid #e8edf3; border-radius: 13px; }
        table.data-table { width: 100%; border-collapse: collapse; color: #344258; font-size: 13px; }
        table.data-table th, table.data-table td {
            padding: 14px 15px; border-bottom: 1px solid #edf0f4; text-align: left; vertical-align: middle;
        }
        table.data-table th {
            color: #758197; background: #f7f9fc; font-size: 10.5px;
            text-transform: uppercase; letter-spacing: .07em; font-weight: 800;
        }
        table.data-table tr:last-child td { border-bottom: none; }
        table.data-table tr.winner td { background: #f0faf5; }
        table.data-table tr:hover td { background-color: #f8fbfd; }

        /* Product detail layout */
        .detail-grid { display: grid; grid-template-columns: minmax(300px,370px) minmax(0,1fr); gap: 22px; align-items: start; }
        .detail-thumb-box {
            background: #f3f6fa; border: 1px solid var(--border);
            border-radius: 14px; padding: 14px; text-align: center; margin-bottom: 16px;
        }
        .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
        .specs-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px; }
        .spec-item { background: #f7f9fc; border: 1px solid #e8edf3; border-radius: 12px; padding: 12px 14px; }
        .spec-item .k { font-size: 11.5px; color: #8490a2; }
        .spec-item .v { font-size: 13.5px; font-weight: 600; color: #26364c; margin-top: 2px; }

        /* Chart */
        .chart-wrap { position: relative; width: 100%; }
        .chart-wrap svg { width: 100%; height: auto; display: block; }
        .chart-legend { display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 10px; font-size: 12.5px; color: var(--muted); }
        .chart-legend span { display: inline-flex; align-items: center; gap: 6px; }
        .chart-tip {
            position: absolute; pointer-events: none;
            background: #172b3a; border: 1px solid #29485a; color: #fff;
            padding: 8px 11px; border-radius: 10px; font-size: 12px;
            display: none; z-index: 10; box-shadow: 0 12px 28px rgba(18,37,54,.2);
            max-width: 280px;
        }

        /* Tabs */
        .tabs { display: flex; gap: 8px; border-bottom: 1px solid #e5eaf1; margin-bottom: 20px; flex-wrap: wrap; }
        .tabs a {
            padding: 10px 16px; font-size: 14px; font-weight: 600; color: #778499;
            border-bottom: 2px solid transparent; margin-bottom: -1px;
        }
        .tabs a:hover { color: var(--text); }
        .tabs a.active { color: #087f5b; border-bottom-color: #087f5b; }

        .code-block {
            background: #172b3a; border: 1px solid #29485a; border-radius: 12px;
            padding: 12px 14px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 12.5px; color: #e8f0f5; overflow-x: auto; white-space: pre;
        }

        footer {
            border-top: 1px solid #e4e9f0; padding: 24px 0; color: #8994a5; font-size: 12.5px;
        }
        .empty { text-align: center; padding: 48px 20px; color: var(--muted); }


        /* Qiymətİzi Pro redesign: clearer hierarchy, editorial typography, refined surfaces */
        :root { --green:#087f68; --text:#142b3a; --muted:#71818d; --border:#e2e9ed; --surface-2:#f4f7f8; }
        body { background:#f1f5f6; color:#142b3a; font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif; }
        .topbar { background:rgba(250,252,252,.92); border-bottom:1px solid #e1e9eb; box-shadow:0 8px 30px rgba(14,40,52,.045); backdrop-filter:blur(18px); }
        .brand { font-weight:900; letter-spacing:-.065em; }
        .brand-mark { background:linear-gradient(145deg,#0e9a79,#075d58); box-shadow:0 8px 20px rgba(8,127,104,.23); border-radius:12px; }
        nav.main-nav a { border-radius:9px; font-weight:650; transition:background .18s ease,color .18s ease,transform .18s ease; }
        nav.main-nav a:hover { background:#e7f1ef; color:#087f68; transform:translateY(-1px); }
        nav.main-nav a.active { background:#e2f0ec; color:#087f68; }
        main.container { max-width:1320px; padding-top:42px; padding-bottom:64px; }
        h1.page-title { font-size:clamp(27px,3vw,38px); line-height:1.08; letter-spacing:-.065em; color:#102d3a; }
        p.page-sub { font-size:14px; line-height:1.75; color:#71818d; }
        .card,.stat-box,.filter-bar { background:#fff; border:1px solid #e1e9ec; border-radius:17px; box-shadow:0 8px 28px rgba(16,43,57,.045); }
        .card { padding:24px; }
        .stat-box { padding:18px 19px; }
        .stat-box .v { font-size:28px; letter-spacing:-.06em; font-weight:850; color:#143444; }
        .filter-bar { padding:15px; gap:10px; }
        input,select,textarea { border:1px solid #dce5e8; border-radius:10px; background:#fbfdfd; }
        input:focus,select:focus,textarea:focus { border-color:#62aa98; box-shadow:0 0 0 3px rgba(8,127,104,.10); outline:0; }
        .btn { border-radius:10px; font-weight:700; transition:all .18s ease; }
        .btn:hover { transform:translateY(-1px); box-shadow:0 7px 16px rgba(18,45,58,.10); }
        .btn-primary { background:linear-gradient(135deg,#0b8c70,#086557); box-shadow:0 6px 16px rgba(8,127,104,.18); }
        .prod-card { border:1px solid #e2e9ec; border-radius:17px; overflow:hidden; box-shadow:0 5px 20px rgba(17,45,59,.035); transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease; }
        .prod-card:hover { transform:translateY(-4px); border-color:#a9d5c9; box-shadow:0 18px 36px rgba(17,45,59,.10); }
        .prod-thumb { background:linear-gradient(145deg,#f8fbfb,#edf3f4); }
        .prod-title { color:#183646; font-weight:760; letter-spacing:-.025em; }
        .price-big { color:#087f68; letter-spacing:-.05em; }
        .table-wrap { border:1px solid #e3eaed; border-radius:13px; }
        table.data-table th { background:#f3f7f7; color:#70818a; }
        table.data-table td { padding-top:15px; padding-bottom:15px; }
        .tabs { gap:5px; border-bottom-color:#e2e9ec; }
        .tabs a { border-radius:9px 9px 0 0; }
        .hero-panel { border-radius:21px; background:radial-gradient(circle at 86% 12%,rgba(96,216,174,.23),transparent 21rem),linear-gradient(120deg,#102d3b,#15534e 65%,#08765e); box-shadow:0 20px 48px rgba(16,45,59,.16); }
        .analysis-mini-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:6px; margin-top:9px; }
        .analysis-mini-grid span { display:flex; flex-direction:column; gap:2px; background:#f3f7f7; border:1px solid #e6edef; border-radius:8px; padding:6px 7px; min-width:0; }
        .analysis-mini-grid b { font-size:11px; color:#193b49; }
        .analysis-mini-grid small { font-size:9px; color:#84939a; line-height:1.2; }
        .demo-notice { border:1px solid #e4dcfa; background:#f7f4ff; border-radius:12px; }
        footer { border-top-color:#e1e9ec; }
        @media(max-width:680px) { main.container{padding-top:25px}.card{padding:17px}.analysis-mini-grid{grid-template-columns:repeat(2,minmax(0,1fr))} }

        /* Qiymətİzi visual refresh */
        :root { --green:#087f68; --text:#172b3a; --muted:#718096; --border:#e4eaf0; --surface-2:#f5f8fa; }
        body { background:#f3f6f8; color:#172b3a; letter-spacing:-.01em; }
        .topbar { background:rgba(255,255,255,.94); border-bottom:1px solid #e5ebef; box-shadow:0 5px 24px rgba(18,42,58,.045); backdrop-filter:blur(16px); }
        .topbar-inner { min-height:76px; }
        .brand { font-size:23px; letter-spacing:-.055em; font-weight:850; }
        .brand-mark { width:38px; height:38px; border-radius:13px; background:linear-gradient(145deg,#0c8c70,#075d56); box-shadow:0 7px 16px rgba(8,127,104,.2); }
        nav.main-nav { gap:5px; }
        nav.main-nav a { border-radius:10px; padding:10px 13px; font-size:13px; font-weight:650; transition:all .18s ease; }
        nav.main-nav a:hover { background:#edf5f3; color:#087f68; }
        nav.main-nav a.active { background:#e8f4f1; color:#087f68; }
        nav.main-nav a.nav-cta { background:#102d3b; color:#fff; border-radius:10px; }
        main.container { padding-top:38px; padding-bottom:54px; }
        h1.page-title { color:#132d3b; font-weight:850; letter-spacing:-.065em; }
        p.page-sub { color:#718096; max-width:820px; }
        .card,.stat-box,.filter-bar { border:1px solid #e5ebef; border-radius:19px; box-shadow:0 5px 22px rgba(24,48,64,.035); }
        .card { padding:25px; }
        .stat-box { background:linear-gradient(155deg,#fff,#f9fbfc); }
        .stat-box .v { letter-spacing:-.055em; }
        .filter-bar { background:#fff; padding:16px; gap:12px; }
        input,select,textarea { border-color:#dce5e9; border-radius:11px; background:#fbfcfd; }
        input:focus,select:focus,textarea:focus { border-color:#63aa99; box-shadow:0 0 0 3px rgba(8,127,104,.10); outline:none; }
        .btn { border-radius:11px; font-weight:700; transition:transform .16s ease,box-shadow .16s ease; }
        .btn:hover { transform:translateY(-1px); }
        .btn-primary { background:linear-gradient(135deg,#0b8b70,#086b60); box-shadow:0 7px 16px rgba(8,127,104,.16); }
        .prod-card { border-radius:19px; border-color:#e4eaee; box-shadow:0 5px 20px rgba(24,48,64,.04); }
        .prod-card:hover { border-color:#a9d2c7; box-shadow:0 15px 34px rgba(24,48,64,.09); }
        .prod-thumb { background:linear-gradient(180deg,#fff,#f4f7f8); }
        .prod-body { padding:19px; }
        .prod-title { color:#1b3442; letter-spacing:-.025em; }
        .price-big { color:#087f68; }
        .table-wrap { border-color:#e5ebef; border-radius:15px; }
        table.data-table th { background:#f5f8f9; color:#738391; }
        .tabs { gap:6px; border-bottom-color:#e5ebef; }
        .tabs a { border-radius:10px 10px 0 0; }
        .hero-panel { background:radial-gradient(circle at 88% 15%,rgba(93,207,169,.25),transparent 22rem),linear-gradient(120deg,#102b3a,#124b4a 62%,#08735e); border:1px solid rgba(255,255,255,.08); box-shadow:0 18px 40px rgba(16,43,58,.13); }
        .demo-notice { border-radius:13px; }
        footer { border-top-color:#e4eaee; }
        @media(max-width:680px) {
            main.container { padding-top:24px; }
            .card { padding:18px; }
            .topbar-inner { padding-top:12px; padding-bottom:12px; }
        }
        .dropzone {
            border: 1.5px dashed #cbd5e1; border-radius: 14px; padding: 22px; background: #f8fafc;
            text-align: center; margin-bottom: 14px;
        }
        .check-line { display: flex; align-items: center; gap: 8px; font-size: 13.5px; color: var(--text); cursor: pointer; }
        .check-line input { width: auto; min-height: auto; }

        @media (max-width: 1024px) {
            .hero-panel{grid-template-columns:1fr;padding:28px}
            .hero-side{max-width:360px}

            .container { padding-left: 22px; padding-right: 22px; }
            .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .filter-bar { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .filter-bar input[type=search] { grid-column: 1 / -1; }
            .setup-form { grid-template-columns: 1fr 1fr; }
            .detail-grid { grid-template-columns: 1fr; }
            .stats-row { grid-template-columns: repeat(2, 1fr); }
            .stats-row-3 { grid-template-columns: repeat(3, 1fr); }
        }
        @media (max-width: 680px) {
            .hero-panel{padding:22px;border-radius:18px;gap:18px}
            .demo-notice{align-items:flex-start;flex-direction:column;gap:8px}

            .container { padding-left: 16px; padding-right: 16px; }
            .topbar-inner { align-items: flex-start; gap: 10px; }
            .brand { font-size: 19px; }
            nav.main-nav { width: 100%; overflow-x: auto; flex-wrap: nowrap; padding-bottom: 3px; }
            nav.main-nav a { flex: 0 0 auto; padding: 9px 11px; font-size: 12px; }
            main { padding-top: 26px; }
            .grid, .two-col, .specs-grid, .setup-form, .duel-form { grid-template-columns: 1fr; }
            .grid { gap: 14px; }
            .prod-thumb { height: 210px; }
            .filter-bar { grid-template-columns: 1fr; padding: 12px; }
            .filter-bar input[type=search] { grid-column: auto; }
            .stats-row, .stats-row-3 { grid-template-columns: 1fr 1fr; gap: 10px; }
            .stat-box { padding: 15px; }
            .stat-box .v { font-size: 25px; }
            .card { padding: 17px; }
            h1.page-title { font-size: 30px; }
            p.page-sub { font-size: 13px; }
            .table-wrap { overflow-x: auto; }
        }

        /* COMPLETE VISUAL REDESIGN — Qiymətİzi */
        :root {
            --green:#087f68; --text:#142b3a; --muted:#71818d;
            --border:#e2e9ec; --surface-2:#f4f7f8;
        }
        html { background:#f4f6f8; }
        body {
            background:#f4f6f8;
            color:#152b38;
            font-family:Inter,"Segoe UI",Arial,sans-serif;
            letter-spacing:-.018em;
        }
        .container { max-width:1440px; padding-left:36px; padding-right:36px; }
        header.topbar {
            background:rgba(255,255,255,.96);
            border-bottom:1px solid #e5eaed;
            box-shadow:0 3px 18px rgba(19,43,56,.045);
            backdrop-filter:blur(18px);
        }
        .topbar-inner { min-height:82px; gap:26px; padding:13px 0; flex-wrap:nowrap; }
        .brand { font-size:25px; font-weight:900; letter-spacing:-.075em; gap:12px; flex-shrink:0; }
        .brand-mark {
            width:43px;height:43px;border-radius:14px;
            background:linear-gradient(145deg,#0b9b78,#075a57);
            box-shadow:0 8px 18px rgba(8,127,104,.2);
        }
        .brand span em { color:#0b8b70; }
        nav.main-nav { justify-content:flex-end; gap:3px; flex:1; flex-wrap:nowrap; }
        nav.main-nav a {
            padding:10px 11px; border-radius:9px; font-size:12px;
            color:#647581; font-weight:700; white-space:nowrap;
        }
        nav.main-nav a:hover { background:#f0f5f4;color:#087f68; }
        nav.main-nav a.active { color:#087f68;background:#eaf4f1;border-color:#e0eee9; }
        nav.main-nav a.nav-cta { background:#142f3b;color:#fff;border-color:#142f3b; }
        nav.main-nav a.nav-cta:hover { background:#214b58; }
        main.container { padding-top:36px;padding-bottom:76px; }
        h1.page-title { font-size:clamp(32px,3.7vw,49px);line-height:1.04;letter-spacing:-.075em;font-weight:850;color:#fff; }
        p.page-sub { font-size:15px;line-height:1.8;color:#71818d;max-width:760px; }
        .hero-panel {
            position:relative;isolation:isolate;overflow:hidden;
            grid-template-columns:minmax(0,1.65fr) minmax(245px,.62fr);
            gap:44px;padding:54px 56px;margin:0 0 27px;
            border:1px solid rgba(255,255,255,.08);border-radius:27px;
            background:
                radial-gradient(ellipse at 78% 5%,rgba(53,210,165,.28),transparent 25rem),
                radial-gradient(ellipse at 8% 110%,rgba(30,103,126,.45),transparent 29rem),
                linear-gradient(118deg,#102a39 0%,#123f49 58%,#08705d 100%);
            box-shadow:0 22px 52px rgba(17,48,62,.16);
        }
        .hero-panel:after {
            content:"";position:absolute;z-index:-1;width:390px;height:390px;
            right:17%;top:-245px;border:1px solid rgba(255,255,255,.10);
            border-radius:50%;box-shadow:0 0 0 42px rgba(255,255,255,.025),0 0 0 84px rgba(255,255,255,.018);
        }
        .hero-eyebrow { color:#8de2c7;font-size:10px;letter-spacing:.2em;font-weight:850; }
        .hero-panel .page-title { max-width:670px;margin:15px 0 16px; }
        .hero-panel .page-sub { color:rgba(238,248,246,.76);font-size:15px;max-width:650px;margin-bottom:0; }
        .hero-pills { margin-top:25px;gap:9px; }
        .hero-pills span {
            padding:8px 12px;border-radius:8px;color:#e8f6f1;
            border:1px solid rgba(255,255,255,.17);background:rgba(255,255,255,.075);
            font-size:11px;font-weight:650;
        }
        .hero-side {
            align-self:stretch;display:flex;flex-direction:column;justify-content:center;
            padding:25px;border-radius:18px;background:rgba(255,255,255,.09);
            border:1px solid rgba(255,255,255,.17);backdrop-filter:blur(14px);
        }
        .hero-side .big { font-size:48px;letter-spacing:-.075em;font-weight:850; }
        .hero-side .small { color:rgba(239,248,246,.67);font-size:12px; }
        .hero-side .rule { background:rgba(255,255,255,.17);margin:20px 0; }
        .stats-row { grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin:0 0 29px; }
        .stat-box {
            min-height:120px;padding:21px 23px;border-radius:16px;
            border:1px solid #e5ebed;background:#fff;
            box-shadow:0 4px 18px rgba(21,48,62,.035);
        }
        .stat-box:after { width:105px;height:105px;right:-37px;top:-45px;background:rgba(8,127,104,.045); }
        .stat-box .k { font-size:10px;letter-spacing:.11em;color:#81909a;font-weight:800; }
        .stat-box .v { font-size:34px;color:#173544;font-weight:850;letter-spacing:-.07em; }
        .stat-box.green .v { color:#07866a; }
        .stat-box.red .v { color:#c84d5b; }
        .chips { gap:8px;margin:0 0 16px; }
        .chip {
            padding:9px 15px;border-radius:8px;background:transparent;
            border:1px solid #dfe7e9;color:#60737d;font-size:12px;font-weight:750;
            box-shadow:none;
        }
        .chip:hover,.chip.active { background:#e7f3ef;color:#087f68;border-color:#cde5dc; }
        .filter-bar {
            grid-template-columns:minmax(230px,2fr) repeat(4,minmax(125px,1fr)) auto;
            padding:13px;border-radius:15px;margin-bottom:24px;gap:9px;
            border:1px solid #e4eaec;box-shadow:0 4px 18px rgba(21,48,62,.035);
        }
        input[type=text],input[type=search],input[type=email],input[type=number],input[type=url],input[type=password],select,textarea {
            min-height:46px;border-radius:9px;background:#f7f9fa;border-color:#e2e9eb;
            color:#1d3541;font-size:12.5px;padding:12px 14px;
        }
        input:focus,select:focus,textarea:focus { border-color:#63ad9a;box-shadow:0 0 0 3px rgba(8,127,104,.09); }
        .btn { min-height:42px;border-radius:9px;padding:10px 15px;font-size:12.5px;font-weight:750; }
        .btn-primary { background:#087f68;border-color:#087f68;box-shadow:0 5px 13px rgba(8,127,104,.16); }
        .btn-primary:hover { background:#066b5a; }
        .grid { grid-template-columns:repeat(4,minmax(0,1fr));gap:16px; }
        .prod-card {
            border:1px solid #e4eaec;border-radius:15px;background:#fff;
            box-shadow:0 3px 15px rgba(20,48,62,.035);
            transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease;
        }
        .prod-card:hover { transform:translateY(-4px);border-color:#b7d8ce;box-shadow:0 15px 30px rgba(20,48,62,.09); }
        .prod-thumb { height:205px;background:#f8fafb;border-bottom:1px solid #edf1f2; }
        .prod-thumb img { padding:17px; }
        .thumb-badges { top:11px;left:11px;right:11px; }
        .badge { padding:5px 8px;font-size:9px;letter-spacing:.035em;border-radius:6px; }
        .prod-body { padding:16px;gap:10px; }
        .prod-meta { font-size:9px;letter-spacing:.1em;color:#8a989f; }
        .prod-title { font-size:14px;line-height:1.45;min-height:41px;color:#1a3542;font-weight:780;letter-spacing:-.025em; }
        .prod-price-row { align-items:flex-end;gap:6px; }
        .price-big { font-size:22px;color:#087f68;font-weight:850;letter-spacing:-.065em; }
        .price-old { font-size:11px; }
        .mini-offers { padding-top:10px;gap:8px; }
        .mini-offer-line { font-size:11px;color:#7b8b92; }
        .mini-offer-line strong { color:#29434e;font-weight:800; }
        .demo-notice { border-radius:11px;padding:12px 15px;font-size:12px; }
        .card,.stat-box,.filter-bar { border-color:#e4eaec; }
        .card { border-radius:16px;padding:25px;box-shadow:0 4px 18px rgba(21,48,62,.035); }
        .detail-grid { grid-template-columns:minmax(300px,410px) minmax(0,1fr);gap:25px; }
        .detail-thumb-box { background:#f7f9fa;border-color:#e5ebed;border-radius:16px; }
        .table-wrap { border-color:#e4eaec;border-radius:12px; }
        table.data-table { font-size:12.5px; }
        table.data-table th { background:#f5f8f8;color:#778992;font-size:10px; }
        table.data-table th,table.data-table td { padding:13px 15px; }
        .tabs { gap:7px;border-bottom-color:#e4eaec; }
        .tabs a { padding:11px 14px;font-size:12.5px;font-weight:750; }
        .tabs a.active { color:#087f68;border-bottom-color:#087f68; }
        .flash { border-radius:10px; }
        footer { border-color:#e3e9eb;color:#87969c; }
        @media(max-width:1250px) {
            .container { padding-left:25px;padding-right:25px; }
            .topbar-inner { flex-wrap:wrap;gap:12px; }
            nav.main-nav { width:100%;justify-content:flex-start;overflow-x:auto;padding-bottom:3px; }
            .grid { grid-template-columns:repeat(3,minmax(0,1fr)); }
        }
        @media(max-width:900px) {
            .hero-panel { grid-template-columns:1fr;padding:36px;gap:25px; }
            .hero-side { max-width:none; }
            .grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
            .filter-bar { grid-template-columns:repeat(2,minmax(0,1fr)); }
            .filter-bar input[type=search] { grid-column:1/-1; }
            .stats-row { grid-template-columns:repeat(2,minmax(0,1fr)); }
        }
        @media(max-width:600px) {
            .container { padding-left:15px;padding-right:15px; }
            .topbar-inner { padding:11px 0; }
            .brand { font-size:21px; }
            nav.main-nav { gap:4px; }
            nav.main-nav a { padding:9px 10px;font-size:11px; }
            main.container { padding-top:22px;padding-bottom:45px; }
            .hero-panel { padding:26px 22px;border-radius:19px;gap:21px; }
            .hero-panel .page-title { font-size:34px; }
            .hero-panel .page-sub { font-size:13px; }
            .hero-side { padding:19px; }
            .hero-side .big { font-size:39px; }
            .stats-row,.stats-row-3 { grid-template-columns:repeat(2,minmax(0,1fr));gap:9px; }
            .stat-box { min-height:100px;padding:14px; }
            .stat-box .k { font-size:9px; }
            .stat-box .v { font-size:26px; }
            .grid { grid-template-columns:repeat(2,minmax(0,1fr));gap:10px; }
            .prod-thumb { height:155px; }
            .prod-body { padding:12px;gap:8px; }
            .prod-title { font-size:12px;min-height:36px; }
            .prod-meta { font-size:8px; }
            .price-big { font-size:17px; }
            .mini-offer-line { font-size:10px; }
            .mini-offer-line:nth-child(n+3) { display:none; }
            .filter-bar { grid-template-columns:1fr;padding:10px; }
            .filter-bar input[type=search] { grid-column:auto; }
            .card { padding:16px; }
            .detail-grid,.two-col,.specs-grid,.setup-form,.duel-form { grid-template-columns:1fr; }
        }
        @media(max-width:370px) {
            .grid { grid-template-columns:1fr; }
        }

    
/* QIYMETIZI PREMIUM ELECTRONICS TEMPLATE */
:root{--ink:#17243c;--muted:#778094;--line:#e8eaf0;--accent:#f15b3d}
body{background:#f4f5f8!important;color:#17243c;font-family:Inter,system-ui,sans-serif}
.container{max-width:1320px!important;width:calc(100% - 56px)!important}
.announcement-bar{background:#17243c;color:#dce3f1;font-size:11px;letter-spacing:.03em}.announcement-inner{height:34px;display:flex;align-items:center;justify-content:space-between}.announcement-right{opacity:.65}
.site-header{background:#fff;border-bottom:1px solid #e9ebf0;position:relative;z-index:20}.header-main{min-height:86px;display:flex;align-items:center;gap:30px}
.brand{display:flex;align-items:center;gap:10px;text-decoration:none!important;flex:0 0 180px}.brand-mark{width:43px;height:43px;border-radius:13px;background:#f15b3d;color:white;display:grid;place-items:center}.brand-word{font-size:25px;font-weight:850;letter-spacing:-1.3px;color:#17243c}.brand-word span{color:#f15b3d}
.header-search{height:49px;border:1px solid #e4e7ed;background:#f7f8fa;border-radius:8px;display:flex;align-items:center;gap:10px;padding:4px 5px 4px 15px;flex:1;max-width:620px}.header-search input{border:0!important;background:transparent!important;box-shadow:none!important;outline:0!important;min-width:0;flex:1;font-size:12px}.search-symbol{color:#9299a8;display:flex}.header-search button{height:39px;padding:0 22px;border:0;border-radius:6px;background:#f15b3d;color:white;font-weight:750;cursor:pointer}
.header-actions{display:flex;align-items:center;gap:18px;margin-left:auto}.header-action,.header-account{display:flex;align-items:center;gap:7px;color:#333c50;text-decoration:none;font-size:11px;font-weight:700;white-space:nowrap}.header-action svg,.header-account svg{color:#778094}.header-action b{background:#f15b3d;color:#fff;border-radius:20px;padding:2px 7px}.header-account{background:#f4f5f8;padding:11px 13px;border-radius:7px}
.nav-band{border-top:1px solid #f0f1f4}.nav-band-inner{display:flex;align-items:center;justify-content:space-between;min-height:47px}.main-nav{display:flex;align-items:center;gap:27px;flex-wrap:wrap}.main-nav a{color:#626b7d!important;text-decoration:none!important;font-size:11px;font-weight:700;padding:15px 0;position:relative}.main-nav a.active,.main-nav a:hover{color:#f15b3d!important}.main-nav a.active:after{content:"";height:2px;background:#f15b3d;position:absolute;bottom:0;left:0;right:0}.admin-link{font-size:10px;font-weight:700;color:#7a8292;text-decoration:none}
.site-main{padding-top:25px!important;padding-bottom:70px!important}
.home-hero{min-height:380px;border-radius:15px;overflow:hidden;background:#17243c;position:relative;display:grid;grid-template-columns:1.1fr .9fr;align-items:center;padding:48px 7%;color:white;margin-bottom:20px}.home-hero:before{content:"";position:absolute;width:560px;height:560px;border-radius:50%;background:radial-gradient(circle,#31466b 0,rgba(49,70,107,.18) 48%,transparent 70%);right:1%;top:-25%}
.hero-copy{position:relative;z-index:2;max-width:600px}.hero-kicker,.section-eyebrow{font-size:10px;font-weight:850;letter-spacing:.16em;color:#f18b72}.live-dot{display:inline-block;width:7px;height:7px;border-radius:50%;background:#65d7a8;margin-right:8px}
.home-hero h1{font-size:clamp(36px,4.2vw,56px)!important;line-height:1.07!important;letter-spacing:-2.5px!important;color:#fff!important;margin:20px 0 16px!important;font-weight:850!important}.home-hero h1 em{font-style:normal;color:#ff8c70}.home-hero p{max-width:510px;color:#c1cada;font-size:13px;line-height:1.85;margin:0}
.hero-cta-row{display:flex;gap:11px;margin-top:25px}.hero-primary,.hero-secondary{height:44px;padding:0 18px;border-radius:6px;display:inline-flex;align-items:center;gap:18px;text-decoration:none;font-size:11px;font-weight:750}.hero-primary{background:#f15b3d;color:#fff}.hero-primary span{font-size:17px}.hero-secondary{color:#e3e8f1;border:1px solid #ffffff38}.hero-proof{display:flex;gap:17px;flex-wrap:wrap;margin-top:25px;color:#aebbd0;font-size:9px}.hero-proof span:before{content:"✓";color:#65d7a8;margin-right:5px}
.hero-visual{height:275px;position:relative;display:grid;place-items:center;z-index:1}.hero-orbit{position:absolute;border:1px solid #ffffff1c;border-radius:50%;width:260px;height:260px}.orbit-two{width:330px;height:330px;border-style:dashed;opacity:.55}.hero-product-card{position:relative;width:225px;padding:17px 19px;border-radius:13px;background:linear-gradient(145deg,#fff,#e9edf5);color:#17243c;box-shadow:0 25px 65px #090f1e66;transform:rotate(-5deg);z-index:2}.hero-product-top{display:flex;justify-content:space-between;font-size:8px;letter-spacing:.12em;font-weight:850;color:#7a8291}.hero-live{color:#2eaa79}.hero-product-icon{height:105px;display:grid;place-items:center;color:#f15b3d}.hero-product-name{font-size:16px;font-weight:850}.hero-product-desc{font-size:10px;color:#81899a;margin-top:3px}.hero-price-demo{border-top:1px solid #e1e4eb;margin-top:13px;padding-top:10px;display:flex;justify-content:space-between;font-size:10px;color:#6f7789}.hero-price-demo b{font-size:22px;color:#f15b3d}.float-tag{position:absolute;z-index:3;background:#fff;color:#28334a;padding:10px 13px;border-radius:7px;box-shadow:0 12px 35px #090f1e44;font-size:9px;font-weight:800}.float-tag span{color:#f15b3d;margin-right:5px}.tag-top{top:28px;right:0;transform:rotate(4deg)}.tag-bottom{bottom:25px;left:0;transform:rotate(-3deg)}.hero-index{position:absolute;right:25px;bottom:17px;color:#8f9bb0;font-size:9px;letter-spacing:.12em}.hero-index b{color:#ff8c70}
.trust-strip{display:grid;grid-template-columns:repeat(4,1fr);background:#fff;border:1px solid #e9ebf0;border-radius:11px;margin-bottom:40px;padding:18px 24px}.trust-item{display:flex;align-items:center;gap:12px;padding:3px 20px;border-right:1px solid #edf0f4}.trust-item:first-child{padding-left:0}.trust-item:last-child{border:0}.trust-icon{width:40px;height:40px;border-radius:10px;background:#fff0eb;color:#f15b3d;display:grid;place-items:center}.trust-item b,.trust-item small{display:block}.trust-item b{font-size:13px}.trust-item small{font-size:9px;color:#8a91a0;margin-top:4px}
.category-section{margin-bottom:42px}.section-heading,.catalog-heading{display:flex;align-items:end;justify-content:space-between;margin-bottom:18px}.section-heading h2,.catalog-heading h2{font-size:24px!important;letter-spacing:-.8px!important;margin:7px 0 0!important;color:#1c263b!important}.section-heading>a{font-size:10px;font-weight:750;color:#f15b3d;text-decoration:none}.category-tiles{display:grid;grid-template-columns:repeat(5,1fr);gap:12px}.category-tile{min-height:140px;background:#fff;border:1px solid #e9ebf0;border-radius:10px;padding:16px;position:relative;text-decoration:none!important;display:flex;flex-direction:column;align-items:flex-start;transition:.2s}.category-tile:hover{border-color:#f4a18e;transform:translateY(-3px);box-shadow:0 12px 28px #17243c0b}.category-art{width:45px;height:45px;border-radius:12px;display:grid;place-items:center;margin-bottom:13px}.art-phone{background:#fff0eb;color:#f15b3d}.art-laptop{background:#edf2ff;color:#5272c8}.art-audio{background:#f2edff;color:#8464c5}.art-watch{background:#e9f7f1;color:#309c77}.art-tv{background:#fff6df;color:#c38b2c}.category-tile b{font-size:11px;color:#263149}.category-tile small{font-size:9px;color:#9299a8;margin-top:4px}.category-tile i{position:absolute;right:13px;top:13px;color:#b3b9c5;font-style:normal}
.catalog-section{scroll-margin-top:20px}.catalog-heading{align-items:center;margin-bottom:18px}.catalog-heading p{font-size:10px;color:#858d9c;margin:7px 0 0}.catalog-count{background:#fff;border:1px solid #e9ebf0;border-radius:8px;padding:9px 14px;text-align:right}.catalog-count b,.catalog-count span{display:block}.catalog-count b{font-size:19px;color:#f15b3d}.catalog-count span{font-size:9px;color:#858d9c}
.catalog-toolbar{background:#fff;border:1px solid #e9ebf0;border-radius:11px;padding:14px;margin-bottom:19px}.catalog-categories{display:flex;gap:7px;overflow:auto;padding-bottom:12px;border-bottom:1px solid #f0f1f4;margin-bottom:12px}.catalog-chip{white-space:nowrap;padding:8px 12px;border-radius:5px;background:#f5f6f8;color:#6f788a;text-decoration:none;font-size:9px;font-weight:700}.catalog-chip.active,.catalog-chip:hover{background:#fff0eb;color:#e75134}.catalog-filters{display:grid;grid-template-columns:1.5fr 1fr 1fr 1fr 1.1fr auto;gap:8px}.catalog-filters select,.catalog-search{height:40px;border:1px solid #e8eaf0;border-radius:6px;background:#fff;color:#596275;padding:0 10px;font-size:10px;min-width:0}.catalog-search{display:flex;align-items:center;gap:7px;color:#969dad}.catalog-search input{border:0!important;outline:0!important;box-shadow:none!important;padding:0!important;min-width:0;background:transparent!important;font-size:10px}.catalog-filter-btn{height:40px;padding:0 14px;background:#17243c;color:#fff;border:0;border-radius:6px;font-size:10px;font-weight:750;display:flex;align-items:center;gap:6px;cursor:pointer}
.grid{display:grid!important;grid-template-columns:repeat(4,minmax(0,1fr))!important;gap:16px!important}.prod-card{background:#fff!important;border:1px solid #e8eaf0!important;border-radius:10px!important;overflow:hidden;box-shadow:0 2px 8px #17243c05!important;transition:transform .2s,box-shadow .2s!important}.prod-card:hover{transform:translateY(-4px)!important;box-shadow:0 15px 35px #17243c12!important}.prod-thumb{height:195px!important;background:#f8f9fb!important;border-bottom:1px solid #f0f1f4!important}.prod-thumb img{padding:17px!important;object-fit:contain!important}.prod-body{padding:14px 15px 16px!important}.prod-meta{font-size:9px!important;color:#969dad!important;text-transform:uppercase;letter-spacing:.05em}.prod-title{font-size:12px!important;line-height:1.5!important;color:#273148!important;min-height:38px}.price-big{font-size:17px!important;color:#e95134!important;font-weight:850!important}.mini-offer-line{font-size:10px!important;padding:7px 0!important;border-top:1px solid #f1f2f5!important}.badge{font-size:9px!important;border-radius:4px!important}
@media(max-width:1050px){.header-main{gap:17px}.brand{flex-basis:145px}.header-actions{gap:10px}.main-nav{gap:16px}.catalog-filters{grid-template-columns:repeat(3,1fr)}.category-tiles{grid-template-columns:repeat(3,1fr)}}
@media(max-width:760px){.container{width:calc(100% - 28px)!important}.announcement-right{display:none}.header-main{padding:13px 0;min-height:auto;flex-wrap:wrap;gap:12px}.brand{flex:1}.header-actions{gap:10px}.header-action span,.header-account span{display:none}.header-search{order:3;flex-basis:100%;max-width:none}.nav-band-inner{align-items:flex-start;gap:8px}.main-nav{gap:16px;flex-wrap:nowrap;overflow:auto;white-space:nowrap}.main-nav a{padding:13px 0}.admin-link{display:none}.home-hero{grid-template-columns:1fr;padding:32px 23px 22px;min-height:0}.home-hero h1{font-size:37px!important}.hero-visual{height:220px;margin-top:12px}.hero-proof{gap:10px}.trust-strip{grid-template-columns:repeat(2,1fr);gap:13px;padding:15px}.trust-item{border:0;padding:0}.trust-item:nth-child(odd){border-right:1px solid #edf0f4}.category-tiles{grid-template-columns:repeat(2,1fr)}.category-tile:last-child{display:none}.catalog-filters{grid-template-columns:repeat(2,1fr)}.catalog-search{grid-column:span 2}.grid{grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:10px!important}.prod-thumb{height:155px!important}}
@media(max-width:420px){.home-hero h1{font-size:31px!important}.hero-cta-row{flex-wrap:wrap}.trust-strip{padding:12px}.trust-item{gap:7px}.trust-icon{width:33px;height:33px}.trust-item b{font-size:10px}.trust-item small{font-size:8px}.catalog-filters{grid-template-columns:1fr}.catalog-search{grid-column:auto}.prod-body{padding:10px!important}.prod-title{font-size:10px!important}.prod-thumb{height:130px!important}}
</style>
</head>
<body>
<div class="announcement-bar"><div class="container announcement-inner"><span>Qiymətləri müqayisə et, ağıllı alış-veriş et</span><span class="announcement-right">Azərbaycan mağazalarında qiymət izləmə platforması</span></div></div>
<header class="site-header"><div class="container header-main">
<a href="?page=home" class="brand"><span class="brand-mark"><?= icon_svg('bolt',21) ?></span><span class="brand-word">Qiymət<span>İzi</span></span></a>
<form method="get" class="header-search"><input type="hidden" name="page" value="home"><span class="search-symbol"><?= icon_svg('search',18) ?></span><input type="search" name="q" value="<?= $page === 'home' ? e((string)($_GET['q'] ?? '')) : '' ?>" placeholder="Telefon, noutbuk, qulaqlıq və daha çox..."><button type="submit">Axtar</button></form>
<div class="header-actions"><a href="?page=compare" class="header-action"><?= icon_svg('scale',18) ?><span>Müqayisə</span></a><a href="?page=basket" class="header-action"><?= icon_svg('shopping-bag',18) ?><span>Səbət <b><?= array_sum($cartItems) ?></b></span></a><a href="?page=account" class="header-account"><?= icon_svg('user',18) ?><span><?= $user ? e($user['display_name']) : 'Daxil ol' ?></span></a></div>
</div><div class="nav-band"><div class="container nav-band-inner"><nav class="main-nav">
<a href="?page=home" class="<?= $page === 'home' ? 'active' : '' ?>">Ana səhifə</a><a href="?page=home#catalog">Məhsullar</a><a href="?page=deals" class="<?= $page === 'deals' ? 'active' : '' ?>">Endirim analizi</a><a href="?page=opportunities" class="<?= $page === 'opportunities' ? 'active' : '' ?>">Günün fürsətləri</a><a href="?page=setup" class="<?= $page === 'setup' ? 'active' : '' ?>">Büdcə setup</a><a href="?page=duel" class="<?= $page === 'duel' ? 'active' : '' ?>">Telefon duellosu</a><a href="?page=analytics" class="<?= $page === 'analytics' ? 'active' : '' ?>">Analitika</a>
</nav><a href="?page=admin&tab=csv" class="admin-link <?= $page === 'admin' ? 'active' : '' ?>">Admin panel ↗</a></div></div></header>
<main class="container site-main">
    <?php foreach ($flashes as $fl): ?>
        <div class="flash <?= $fl['type'] === 'success' ? 'success' : 'error' ?>">
            <?= icon_svg($fl['type'] === 'success' ? 'shield' : 'alert', 17) ?>
            <span><?= e($fl['message']) ?></span>
        </div>
    <?php endforeach; ?>

<?php if ($page === 'home'):
    $q        = trim((string)($_GET['q'] ?? ''));
    $catF     = (string)($_GET['cat'] ?? '');
    $storeF   = (string)($_GET['store'] ?? '');
    $brandF   = (string)($_GET['brand'] ?? '');
    $dealF    = (string)($_GET['deal'] ?? '');
    $sort     = (string)($_GET['sort'] ?? 'cheapest');

    $filtered   = $allProducts; // süzgəc, sıralama və səhifələmə artıq SQL-də edilib
    $totalPages = max(1, (int)ceil($homeTotal / $perPage));
?>
    <section class="home-hero">
<div class="hero-copy"><div class="hero-kicker"><span class="live-dot"></span> AĞILLI ALIŞ-VERİŞ PLATFORMASI</div>
<h1>Ən yaxşı qiyməti<br><em>tapmaq artıq asandır.</em></h1>
<p>Bir məhsul, bir neçə mağaza. Qiymətləri yan-yana gör, real endirimi tarixçə ilə yoxla və artıq pul ödəmə.</p>
<div class="hero-cta-row"><a href="#catalog" class="hero-primary">Məhsullara bax <span>→</span></a><a href="?page=opportunities" class="hero-secondary">Bugünkü fürsətlər</a></div>
<div class="hero-proof"><span>Mağazalar üzrə müqayisə</span><span>Qiymət tarixçəsi</span><span>Endirim yoxlaması</span></div></div>
<div class="hero-visual"><div class="hero-orbit orbit-one"></div><div class="hero-orbit orbit-two"></div><div class="hero-product-card"><div class="hero-product-top"><span>QİYMƏT İZLƏYİCİ</span><span class="hero-live">● LIVE</span></div><div class="hero-product-icon"><?= icon_svg('smartphone',66) ?></div><div class="hero-product-name">Ağıllı seçimlər</div><div class="hero-product-desc">Qiymətləri müqayisə et</div><div class="hero-price-demo"><span>Ən uyğun təklifi tap</span><b>₼</b></div></div><div class="float-tag tag-top"><span>↘</span> Daha sərfəli qiymət</div><div class="float-tag tag-bottom"><span>✓</span> Real endirim analizi</div></div>
<div class="hero-index"><b>01</b> / AĞILLI ALIŞ-VERİŞ</div></section>
<section class="trust-strip"><div class="trust-item"><span class="trust-icon"><?= icon_svg('store',19) ?></span><div><b><?= count($stores) ?> mağaza</b><small>Bir platformada</small></div></div><div class="trust-item"><span class="trust-icon"><?= icon_svg('package',19) ?></span><div><b><?= number_format($statTotalProducts,0,',','.') ?> məhsul</b><small>Kataloqda izlənir</small></div></div><div class="trust-item"><span class="trust-icon"><?= icon_svg('tags',19) ?></span><div><b><?= number_format($statTotalOffers,0,',','.') ?> təklif</b><small>Qiymət müqayisəsi</small></div></div><div class="trust-item"><span class="trust-icon"><?= icon_svg('chart-no-axes-combined',19) ?></span><div><b>35 günlük tarixçə</b><small>Qiymət dinamikası</small></div></div></section>
<section class="category-section"><div class="section-heading"><div><span class="section-eyebrow">KATEQORİYALAR</span><h2>Nə axtarırsan?</h2></div><a href="?page=home#catalog">Bütün məhsullar →</a></div>
<div class="category-tiles">
<a href="?page=home&cat=smartfonlar" class="category-tile"><span class="category-art art-phone"><?= icon_svg('smartphone',30) ?></span><b>Smartfonlar</b><small>Telefonlar və aksesuarlar</small><i>↗</i></a>
<a href="?page=home&cat=noutbuklar" class="category-tile"><span class="category-art art-laptop"><?= icon_svg('laptop',30) ?></span><b>Noutbuklar</b><small>İş və oyun üçün</small><i>↗</i></a>
<a href="?page=home&cat=audio" class="category-tile"><span class="category-art art-audio"><?= icon_svg('headphones',30) ?></span><b>Audio</b><small>Qulaqlıq və səs</small><i>↗</i></a>
<a href="?page=home&cat=smart-saatlar" class="category-tile"><span class="category-art art-watch"><?= icon_svg('watch',30) ?></span><b>Smart saatlar</b><small>Gündəlik texnologiya</small><i>↗</i></a>
<a href="?page=home&cat=televizorlar" class="category-tile"><span class="category-art art-tv"><?= icon_svg('tv',30) ?></span><b>Televizorlar</b><small>Ev əyləncəsi</small><i>↗</i></a></div></section>
<section class="catalog-section" id="catalog"><div class="catalog-heading"><div><span class="section-eyebrow">QİYMƏT MÜQAYİSƏSİ</span><h2>Məhsulları kəşf et</h2><p>Mağazalardakı təklifləri müqayisə et və ən sərfəli variantı seç.</p></div><div class="catalog-count"><b><?= number_format($homeTotal,0,',','.') ?></b><span>məhsul tapıldı</span></div></div>
<div class="catalog-toolbar"><div class="catalog-categories"><a class="catalog-chip <?= $catF === '' ? 'active' : '' ?>" href="?page=home">Hamısı</a><?php foreach ($categories as $c): ?><a class="catalog-chip <?= $catF === $c['slug'] ? 'active' : '' ?>" href="?page=home&cat=<?= e($c['slug']) ?>"><?= e($c['name']) ?></a><?php endforeach; ?></div>
<form method="get" class="catalog-filters"><input type="hidden" name="page" value="home"><?php if ($catF !== ''): ?><input type="hidden" name="cat" value="<?= e($catF) ?>"><?php endif; ?>
<label class="catalog-search"><?= icon_svg('search',16) ?><input type="search" name="q" value="<?= e($q) ?>" placeholder="Məhsul axtar..."></label>
<select name="store"><option value="">Bütün mağazalar</option><?php foreach ($stores as $st): ?><option value="<?= e($st['slug']) ?>" <?= $storeF === $st['slug'] ? 'selected' : '' ?>><?= e($st['name']) ?></option><?php endforeach; ?></select>
<select name="brand"><option value="">Bütün brendlər</option><?php foreach ($brands as $br): ?><option value="<?= e($br['slug']) ?>" <?= $brandF === $br['slug'] ? 'selected' : '' ?>><?= e($br['name']) ?></option><?php endforeach; ?></select>
<select name="deal"><option value="">Bütün endirimlər</option><option value="real" <?= $dealF === 'real' ? 'selected' : '' ?>>Real endirim</option><option value="fake" <?= $dealF === 'fake' ? 'selected' : '' ?>>Şübhəli endirim</option></select>
<select name="sort"><option value="cheapest" <?= $sort === 'cheapest' ? 'selected' : '' ?>>Ən ucuzdan</option><option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Ən bahadan</option><option value="spread" <?= $sort === 'spread' ? 'selected' : '' ?>>Mağaza fərqi çox</option><option value="real_deal" <?= $sort === 'real_deal' ? 'selected' : '' ?>>Ən böyük real endirim</option><option value="fake_risk" <?= $sort === 'fake_risk' ? 'selected' : '' ?>>Saxta endirim riski</option><option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Ən yenilər</option></select>
<button type="submit" class="catalog-filter-btn"><?= icon_svg('sliders-horizontal',16) ?> Filtrlə</button></form></div></section>
    <?php if (empty($filtered)): ?>
        <div class="card empty">
            <p>Axtarışa uyğun məhsul tapılmadı.</p>
            <a href="?page=admin&tab=csv" class="btn btn-primary">CSV ilə məhsul əlavə et</a>
        </div>
    <?php else: ?>
        <div class="grid">
            <?php foreach ($filtered as $p):
                $thumb = safe_url($p['image_url'] ?? '');
                $ph    = placeholder_data_uri((string)($p['cat_icon'] ?? 'box'), (string)$p['title']);
                $best  = $p['best_offer'];
            ?>
                <a href="?page=product&id=<?= (int)$p['id'] ?>" class="prod-card">
                    <div class="prod-thumb">
                        <img src="<?= $thumb !== '' ? e($thumb) : $ph ?>"
                             onerror="this.onerror=null;this.src='<?= $ph ?>';"
                             alt="<?= e($p['title']) ?>" loading="lazy">
                        <div class="thumb-badges">
                            <span class="badge badge-muted"><?= (int)$p['store_count'] ?> mağaza</span>
                            <?php if (!empty($p['is_demo'])): ?><span class="badge demo-badge">DEMO</span><?php endif; ?>
                            <?php if ($p['has_real']): ?>
                                <span class="badge badge-green">Real endirim</span>
                            <?php elseif ($p['has_fake']): ?>
                                <span class="badge badge-red">Saxta etiket</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="prod-body">
                        <div class="prod-meta">
                            <span><?= e($p['brand_name'] ?? 'Brend') ?></span>
                            <span><?= e($p['cat_name'] ?? 'Kateqoriya') ?></span>
                        </div>
                        <h3 class="prod-title"><?= e($p['title']) ?></h3>
                        <?php if ($best !== null): ?>
                            <div class="prod-price-row">
                                <div>
                                    <span class="price-big num"><?= money($best['price']) ?></span>
                                    <?php if (!empty($best['old_price']) && $best['old_price'] > $best['price']): ?>
                                        <span class="price-old num"><?= money($best['old_price']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <span class="badge badge-muted">
                                    <i class="store-dot" style="background:<?= e($best['store_color']) ?>"></i>
                                    <?= e($best['store_name']) ?>
                                </span>
                            </div>
                            <div class="mini-offers">
                                <?php foreach (array_slice($p['offers'], 0, 3) as $mo): ?>
                                    <div class="mini-offer-line">
                                        <span style="display:inline-flex;align-items:center;gap:6px;">
                                            <i class="store-dot" style="background:<?= e($mo['store_color']) ?>"></i>
                                            <?= e($mo['store_name']) ?>
                                        </span>
                                        <span class="num">
                                            <strong><?= money($mo['price']) ?></strong>
                                            <?php if (in_array($mo['analysis']['verdict'], ['fake', 'suspicious'], true)): ?>
                                                <span style="color:var(--red);font-size:11px;margin-left:4px;">●</span>
                                            <?php elseif ($mo['analysis']['verdict'] === 'real'): ?>
                                                <span style="color:var(--green);font-size:11px;margin-left:4px;">●</span>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="prod-price-row"><span style="color:var(--muted);font-size:13px;">Hələ qiymət təklifi yoxdur</span></div>
                        <?php endif; ?>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
        <?php if ($totalPages > 1):
            $qsBase = $_GET;
            unset($qsBase['p']);
            $pageLink = fn(int $n): string => '?' . http_build_query($qsBase + ['p' => $n]);
        ?>
            <div style="display:flex;gap:12px;justify-content:center;align-items:center;margin-top:28px;flex-wrap:wrap;">
                <?php if ($pageNo > 1): ?><a class="btn btn-sm" href="<?= e($pageLink($pageNo - 1)) ?>">← Əvvəlki</a><?php endif; ?>
                <span class="num" style="color:var(--muted);font-size:13px;">Səhifə <?= (int)$pageNo ?> / <?= (int)$totalPages ?> · cəmi <?= (int)$homeTotal ?> məhsul</span>
                <?php if ($pageNo < $totalPages): ?><a class="btn btn-sm" href="<?= e($pageLink($pageNo + 1)) ?>">Növbəti →</a><?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

<?php elseif ($page === 'product'):
    $pid = (int)($_GET['id'] ?? 0);
    $product = null;
    foreach ($allProducts as $pr) {
        if ((int)$pr['id'] === $pid) {
            $product = $pr;
            break;
        }
    }
    if ($product === null): ?>
        <div class="card empty">
            <h2>Məhsul tapılmadı</h2>
            <a href="?page=home" class="btn">Kataloqa qayıt</a>
        </div>
    <?php else:
        $thumb = safe_url($product['image_url'] ?? '');
        $ph    = placeholder_data_uri((string)($product['cat_icon'] ?? 'box'), (string)$product['title']);

        // Build inline SVG multi-series chart data
        $chartDates = [];
        $series = [];
        $allVals = [];
        foreach ($product['offers'] as $of) {
            $pts = [];
            foreach ($of['history'] as $h) {
                $d = substr((string)$h['recorded_at'], 0, 10);
                $chartDates[$d] = true;
                $val = (float)$h['price'];
                $pts[$d] = $val;
                $allVals[] = $val;
            }
            $series[] = [
                'name'  => $of['store_name'],
                'color' => $of['store_color'],
                'pts'   => $pts,
            ];
        }
        $dateList = array_keys($chartDates);
        sort($dateList);
        $minY = !empty($allVals) ? min($allVals) : 0;
        $maxY = !empty($allVals) ? max($allVals) : 100;
        $padY = max(10, ($maxY - $minY) * 0.15);
        $yLow = max(0, floor($minY - $padY));
        $yHigh = ceil($maxY + $padY);
        if ($yHigh <= $yLow) {
            $yHigh = $yLow + 100;
        }
        $W = 760; $H = 260; $PL = 66; $PR = 18; $PT = 18; $PB = 34;
        $plotW = $W - $PL - $PR; $plotH = $H - $PT - $PB;
        $dateCount = count($dateList);
    ?>
        <p style="margin:0 0 12px;font-size:13px;color:var(--muted);">
            <a href="?page=home" style="color:var(--green);">← Kataloq</a> / <?= e($product['cat_name'] ?? 'Kateqoriya') ?>
        </p>

        <div class="detail-grid">
            <div class="card">
                <div class="detail-thumb-box">
                    <img src="<?= $thumb !== '' ? e($thumb) : $ph ?>"
                         onerror="this.onerror=null;this.src='<?= $ph ?>';"
                         style="max-width:100%;max-height:240px;object-fit:contain;" alt="<?= e($product['title']) ?>">
                </div>
                <div style="font-size:12px;color:var(--muted);"><?= e($product['brand_name'] ?? '') ?> · <?= e($product['cat_name'] ?? '') ?></div>
                <h1 style="margin:4px 0 10px;font-size:22px;line-height:1.25;"><?= e($product['title']) ?></h1>
                <?php if (!empty($product['is_demo'])): ?>
                    <div class="demo-notice" style="margin:0 0 14px;"><strong>DEMO</strong><span>Bu məhsul, qiymət və 35 günlük tarixçə təqdimat üçün simulyasiya olunub; real mağaza təklifi deyil.</span></div>
                <?php endif; ?>
                <?php if ($product['min_price'] !== null): ?>
                    <div style="margin-bottom:10px;">
                        <span style="font-size:12px;color:var(--muted);display:block;">Ən ucuz cari qiymət</span>
                        <span class="price-big num" style="font-size:30px;"><?= money($product['min_price']) ?></span>
                        <?php if ($product['spread'] > 0): ?>
                            <div style="font-size:12.5px;color:var(--muted);margin-top:4px;">
                                Mağazalar arası fərq: <strong style="color:var(--text);" class="num"><?= money($product['spread']) ?></strong>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if (!empty($product['description'])): ?>
                    <p style="font-size:13px;color:var(--muted);margin:10px 0 14px;"><?= e($product['description']) ?></p>
                <?php endif; ?>

                <div style="border-top:1px solid var(--border);padding-top:14px;margin-top:14px;">
                    <div style="font-weight:600;font-size:14px;margin-bottom:8px;display:flex;align-items:center;gap:6px;">
                        <?= icon_svg('bell', 15) ?> Qiymət alarmı yarat
                    </div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
                        <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="favorite_toggle"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>"><button class="btn btn-sm" type="submit">♡ Seçilmişlər</button></form>
                        <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="cart_add"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>"><input type="number" name="quantity" min="1" max="20" value="1" style="width:66px;min-height:34px;"><button class="btn btn-sm btn-primary" type="submit">Səbətə əlavə et</button></form>
                    </div>
                    <form method="post" style="display:flex;flex-direction:column;gap:9px;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="form_action" value="add_alert">
                        <input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>">
                        <input type="email" name="email" required value="<?= e($user['email'] ?? '') ?>" placeholder="E-poçt ünvanın">
                        <input type="number" step="0.01" min="1" name="target_price" required
                               value="<?= $product['min_price'] !== null ? e((string)round($product['min_price'] * 0.92, 2)) : '' ?>"
                               placeholder="Hədəf qiymət (AZN)">
                        <button type="submit" class="btn btn-primary btn-sm">Alarmı yadda saxla</button>
                    </form>
                </div>
            </div>

            <div style="display:flex;flex-direction:column;gap:18px;">
                <div class="card">
                    <h2 style="margin:0 0 14px;font-size:17px;">Mağaza təklifləri və saxta endirim analizi</h2>
                    <?php if (empty($product['offers'])): ?>
                        <p style="color:var(--muted);font-size:14px;">Bu məhsul üçün hələ təklif yoxdur.</p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Mağaza / SKU</th>
                                        <th>Qiymət</th>
                                        <th>35 gün (Min / Orta)</th>
                                        <th>Detektor</th>
                                        <th>Keçid</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($product['offers'] as $idx => $of):
                                        $an = $of['analysis'];
                                        $bc = match ($an['color']) { 'green' => 'badge-green', 'red' => 'badge-red', 'amber' => 'badge-amber', default => 'badge-muted' };
                                        $storeUrl = safe_url($of['url'] ?? '');
                                    ?>
                                        <tr class="<?= $idx === 0 ? 'winner' : '' ?>">
                                            <td>
                                                <div style="display:flex;align-items:center;gap:7px;font-weight:600;">
                                                    <i class="store-dot" style="background:<?= e($of['store_color']) ?>"></i>
                                                    <?= e($of['store_name']) ?>
                                                    <?php if ($idx === 0): ?><span class="badge badge-green">Ən ucuz</span><?php endif; ?>
                                                </div>
                                                <div style="font-size:11.5px;color:var(--muted);margin-top:2px;">SKU: <?= e($of['sku']) ?></div>
                                            </td>
                                            <td class="num">
                                                <strong style="font-size:15.5px;"><?= money($of['price']) ?></strong>
                                                <?php if (!empty($of['old_price']) && $of['old_price'] > $of['price']): ?>
                                                    <div style="font-size:12px;color:var(--muted);text-decoration:line-through;"><?= money($of['old_price']) ?></div>
                                                    <div style="font-size:11px;color:var(--muted);">İddia: -<?= e((string)$an['claimed_pct']) ?>%</div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="num" style="font-size:12.5px;color:var(--muted);">
                                                Min: <strong style="color:var(--text);"><?= money($an['min_35']) ?></strong><br>
                                                Orta: <?= money($an['avg_35']) ?>
                                            </td>
                                            <td style="max-width:250px;">
                                                <span class="badge <?= $bc ?>"><?= e($an['label']) ?></span>
                                                <div style="font-size:12px;color:var(--muted);margin-top:4px;line-height:1.4;"><?= e($an['reason']) ?></div>
                                                <div class="analysis-mini-grid">
                                                    <span><b><?= e((string)$an['real_pct']) ?>%</b><small>Faktiki fərq</small></span>
                                                    <span><b><?= e((string)$an['volatility_pct']) ?>%</b><small>Dəyişkənlik</small></span>
                                                    <span><b><?= e((string)$an['trend_pct']) ?>%</b><small>Trend</small></span>
                                                    <span><b><?= e($an['confidence']) ?></b><small>Etibarlılıq</small></span>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if ($storeUrl !== ''): ?>
                                                    <a href="<?= e($storeUrl) ?>" target="_blank" rel="noopener" class="btn btn-sm">Mağazaya keç</a>
                                                <?php else: ?>
                                                    <span style="color:var(--muted);font-size:12px;">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($dateCount >= 2): ?>
                <div class="card">
                    <h2 style="margin:0 0 10px;font-size:17px;">35 günlük qiymət tarixçəsi</h2>
                    <div class="chart-legend">
                        <?php foreach ($series as $sr): ?>
                            <span><i class="store-dot" style="background:<?= e($sr['color']) ?>"></i><?= e($sr['name']) ?></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="chart-wrap" id="priceChartWrap">
                        <div class="chart-tip" id="chartTip"></div>
                        <svg viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="Qiymət tarixçəsi qrafiki">
                            <?php for ($g = 0; $g <= 4; $g++):
                                $yv = $yLow + (($yHigh - $yLow) * ($g / 4));
                                $yy = $PT + $plotH - ($plotH * ($g / 4));
                            ?>
                                <line x1="<?= $PL ?>" y1="<?= round($yy, 1) ?>" x2="<?= $W - $PR ?>" y2="<?= round($yy, 1) ?>" stroke="#e5eaf1" stroke-width="1"/>
                                <text x="<?= $PL - 8 ?>" y="<?= round($yy + 4, 1) ?>" fill="#68758b" font-size="11" text-anchor="end"><?= number_format($yv, 0, '.', ' ') ?> ₼</text>
                            <?php endfor; ?>

                            <?php
                            $xTickIdxs = array_unique([0, (int)floor(($dateCount - 1) / 3), (int)floor(($dateCount - 1) * 2 / 3), $dateCount - 1]);
                            foreach ($xTickIdxs as $ti):
                                $xx = $PL + ($plotW * ($ti / max(1, $dateCount - 1)));
                                $lbl = date('d.m', strtotime($dateList[$ti]));
                            ?>
                                <text x="<?= round($xx, 1) ?>" y="<?= $H - 10 ?>" fill="#68758b" font-size="11" text-anchor="middle"><?= e($lbl) ?></text>
                            <?php endforeach; ?>

                            <?php foreach ($series as $sr):
                                $dPath = [];
                                $lastVal = null;
                                foreach ($dateList as $di => $dKey) {
                                    if (isset($sr['pts'][$dKey])) {
                                        $lastVal = $sr['pts'][$dKey];
                                    }
                                    if ($lastVal === null) {
                                        continue;
                                    }
                                    $xx = $PL + ($plotW * ($di / max(1, $dateCount - 1)));
                                    $yy = $PT + $plotH - ($plotH * (($lastVal - $yLow) / ($yHigh - $yLow)));
                                    $dPath[] = (empty($dPath) ? 'M' : 'L') . round($xx, 1) . ' ' . round($yy, 1);
                                }
                                if (!empty($dPath)):
                            ?>
                                <path d="<?= implode(' ', $dPath) ?>" fill="none" stroke="<?= e($sr['color']) ?>" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round"/>
                            <?php endif; endforeach; ?>

                            <?php
                            // Interactive hover vertical zones
                            foreach ($dateList as $di => $dKey):
                                $xx = $PL + ($plotW * ($di / max(1, $dateCount - 1)));
                                $tipParts = [date('d.m.Y', strtotime($dKey))];
                                foreach ($series as $sr) {
                                    if (isset($sr['pts'][$dKey])) {
                                        $tipParts[] = $sr['name'] . ': ' . money($sr['pts'][$dKey]);
                                    }
                                }
                                $zoneW = max(12, $plotW / max(1, $dateCount));
                            ?>
                                <rect class="hover-col" x="<?= round($xx - $zoneW / 2, 1) ?>" y="<?= $PT ?>" width="<?= round($zoneW, 1) ?>" height="<?= $plotH ?>"
                                      fill="transparent" data-tip="<?= e(implode(' | ', $tipParts)) ?>"/>
                            <?php endforeach; ?>
                        </svg>
                    </div>
                </div>
                <script>
                    (function () {
                        var wrap = document.getElementById('priceChartWrap');
                        var tip = document.getElementById('chartTip');
                        if (!wrap || !tip) return;
                        wrap.querySelectorAll('.hover-col').forEach(function (el) {
                            el.addEventListener('mousemove', function (ev) {
                                var r = wrap.getBoundingClientRect();
                                tip.textContent = el.getAttribute('data-tip') || '';
                                tip.style.display = 'block';
                                var lx = ev.clientX - r.left + 12;
                                var tw = tip.offsetWidth || 240; if (lx + tw + 12 > r.width) lx = Math.max(8, r.width - tw - 12);
                                tip.style.left = lx + 'px';
                                tip.style.top = Math.max(8, ev.clientY - r.top - 36) + 'px';
                            });
                            el.addEventListener('mouseleave', function () {
                                tip.style.display = 'none';
                            });
                        });
                    })();
                </script>
                <?php endif; ?>

                <?php if (!empty($product['specs'])): ?>
                <div class="card">
                    <h2 style="margin:0 0 12px;font-size:17px;">Əsas göstəricilər</h2>
                    <div class="specs-grid">
                        <?php foreach ($product['specs'] as $sk => $sv): ?>
                            <div class="spec-item">
                                <div class="k"><?= e((string)$sk) ?></div>
                                <div class="v"><?= e((string)$sv) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

<?php elseif ($page === 'deals'):
    $realDeals = [];
    $fakeDeals = [];
    foreach ($allProducts as $pr) {
        foreach ($pr['offers'] as $of) {
            $of['product_title'] = $pr['title'];
            $of['product_id'] = $pr['id'];
            if ($of['analysis']['verdict'] === 'real') {
                $realDeals[] = $of;
            } elseif (in_array($of['analysis']['verdict'], ['fake', 'suspicious'], true)) {
                $fakeDeals[] = $of;
            }
        }
    }
    usort($realDeals, fn($a, $b) => $b['analysis']['real_pct'] <=> $a['analysis']['real_pct']);
    usort($fakeDeals, fn($a, $b) => $b['analysis']['claimed_pct'] <=> $a['analysis']['claimed_pct']);
?>
    <h1 class="page-title">Saxta vs Real endirim detektoru</h1>
    <p class="page-sub">Mağazaların yazdığı endirim faizi ilə son 35 günlük real orta qiymət müqayisə edilir.</p>

    <div class="two-col">
        <div class="card">
            <h2 style="margin:0 0 14px;font-size:18px;color:var(--green);display:flex;align-items:center;gap:8px;">
                <?= icon_svg('trend-down', 18) ?> Təsdiqlənmiş real endirimlər (<?= count($realDeals) ?>)
            </h2>
            <?php if (empty($realDeals)): ?>
                <p style="color:var(--muted);font-size:13.5px;">Hazırda real endirim tapılmadı.</p>
            <?php else: foreach ($realDeals as $d): ?>
                <a href="?page=product&id=<?= (int)$d['product_id'] ?>" style="display:block;padding:12px;border:1px solid var(--border);border-radius:10px;margin-bottom:10px;background:var(--surface-2);">
                    <div style="display:flex;justify-content:space-between;gap:8px;">
                        <strong style="font-size:14px;"><?= e($d['product_title']) ?></strong>
                        <span class="badge badge-green num">-<?= e((string)$d['analysis']['real_pct']) ?>% real</span>
                    </div>
                    <div style="font-size:12.5px;color:var(--muted);margin-top:4px;" class="num">
                        <i class="store-dot" style="background:<?= e($d['store_color']) ?>"></i> <?= e($d['store_name']) ?> ·
                        İndi: <strong style="color:var(--green);"><?= money($d['price']) ?></strong> ·
                        35 gün orta: <?= money($d['analysis']['avg_35']) ?>
                    </div>
                    <div style="font-size:12px;color:var(--muted);margin-top:4px;"><?= e($d['analysis']['reason']) ?></div>
                </a>
            <?php endforeach; endif; ?>
        </div>

        <div class="card">
            <h2 style="margin:0 0 14px;font-size:18px;color:var(--red);display:flex;align-items:center;gap:8px;">
                <?= icon_svg('alert', 18) ?> Saxta və şübhəli endirimlər (<?= count($fakeDeals) ?>)
            </h2>
            <?php if (empty($fakeDeals)): ?>
                <p style="color:var(--muted);font-size:13.5px;">Hazırda şübhəli endirim aşkarlanmayıb.</p>
            <?php else: foreach ($fakeDeals as $d): ?>
                <a href="?page=product&id=<?= (int)$d['product_id'] ?>" style="display:block;padding:12px;border:1px solid #f7d3d9;border-radius:10px;margin-bottom:10px;background:var(--surface-2);">
                    <div style="display:flex;justify-content:space-between;gap:8px;">
                        <strong style="font-size:14px;"><?= e($d['product_title']) ?></strong>
                        <span class="badge badge-red num">İddia -<?= e((string)$d['analysis']['claimed_pct']) ?>%</span>
                    </div>
                    <div style="font-size:12.5px;color:var(--muted);margin-top:4px;" class="num">
                        <i class="store-dot" style="background:<?= e($d['store_color']) ?>"></i> <?= e($d['store_name']) ?> ·
                        İndi: <strong style="color:var(--text);"><?= money($d['price']) ?></strong> ·
                        Köhnə: <?= money($d['old_price']) ?> ·
                        Real fərq: <?= e((string)$d['analysis']['real_pct']) ?>%
                    </div>
                    <div style="font-size:12px;color:var(--muted);margin-top:4px;"><?= e($d['analysis']['reason']) ?></div>
                </a>
            <?php endforeach; endif; ?>
        </div>
    </div>

<?php elseif ($page === 'setup'):
    $budget   = max(100.0, (float)($_GET['budget'] ?? 2800));
    $preset   = (string)($_GET['preset'] ?? 'balanced');
    $avoidFake = !isset($_GET['submitted']) || !empty($_GET['avoid_fake']);

    $byCat = [];
    foreach ($allProducts as $pr) {
        if (empty($pr['offers'])) {
            continue;
        }
        $cat = (string)($pr['cat_slug'] ?? 'diger');
        $best = null;
        foreach ($pr['offers'] as $of) {
            if ($avoidFake && in_array($of['analysis']['verdict'], ['fake', 'suspicious'], true)) {
                continue;
            }
            if ($best === null || $of['price'] < $best['price']) {
                $best = $of;
            }
        }
        if ($best === null) {
            if ($avoidFake) {
                continue;
            }
            $best = $pr['offers'][0];
        }
        if ($preset === 'apple' && ($pr['brand_slug'] ?? '') !== 'apple' && !in_array($cat, ['powerbank-aksesuar'], true)) {
            continue;
        }
        if ($preset === 'android' && ($pr['brand_slug'] ?? '') === 'apple') {
            continue;
        }
        $byCat[$cat][] = ['product' => $pr, 'offer' => $best];
    }
    foreach ($byCat as &$list) {
        usort($list, fn($a, $b) => $a['offer']['price'] <=> $b['offer']['price']);
    }
    unset($list);

    $slotOrder = match ($preset) {
        'work'  => ['noutbuklar', 'smartfonlar', 'qulaqliqlar', 'powerbank-aksesuar'],
        'apple' => ['smartfonlar', 'qulaqliqlar', 'planset-saat', 'powerbank-aksesuar', 'noutbuklar'],
        default => ['smartfonlar', 'qulaqliqlar', 'powerbank-aksesuar', 'planset-saat', 'noutbuklar'],
    };

    // Pass 1: cheapest item per slot that fits remaining budget
    $picked = [];
    $spent = 0.0;
    foreach ($slotOrder as $cs) {
        if (empty($byCat[$cs])) {
            continue;
        }
        $cand = $byCat[$cs][0];
        if ($spent + (float)$cand['offer']['price'] <= $budget) {
            $picked[$cs] = $cand;
            $spent += (float)$cand['offer']['price'];
        }
    }
    // Pass 2: upgrade items greedily while staying inside budget
    foreach ($slotOrder as $cs) {
        if (!isset($picked[$cs]) || empty($byCat[$cs])) {
            continue;
        }
        $currPrice = (float)$picked[$cs]['offer']['price'];
        foreach (array_reverse($byCat[$cs]) as $cand) {
            $cp = (float)$cand['offer']['price'];
            if ($cp > $currPrice && ($spent - $currPrice + $cp) <= $budget) {
                $spent = $spent - $currPrice + $cp;
                $picked[$cs] = $cand;
                break;
            }
        }
    }

    $maxStoreTotal = 0.0;
    foreach ($picked as $item) {
        $maxStoreTotal += (float)($item['product']['max_price'] ?? $item['offer']['price']);
    }
    $savedVsWorst = max(0.0, $maxStoreTotal - $spent);
?>
    <h1 class="page-title">Büdcə Setup Qurucusu</h1>
    <p class="page-sub">Büdcəni yaz — sistem 5 mağazanın ən sərfəli təkliflərindən ideal texnika dəstini yığsın.</p>

    <form method="get" class="card setup-form">
        <input type="hidden" name="page" value="setup">
        <input type="hidden" name="submitted" value="1">
        <div>
            <label class="lbl">Maksimum büdcə (AZN)</label>
            <input type="number" name="budget" min="100" step="50" value="<?= e((string)(int)$budget) ?>">
        </div>
        <div>
            <label class="lbl">Profil / Ekosistem</label>
            <select name="preset">
                <option value="balanced" <?= $preset === 'balanced' ? 'selected' : '' ?>>Balanslaşdırılmış (Hamısı)</option>
                <option value="apple" <?= $preset === 'apple' ? 'selected' : '' ?>>Apple ekosistemi</option>
                <option value="android" <?= $preset === 'android' ? 'selected' : '' ?>>Android & Aksesuar</option>
                <option value="work" <?= $preset === 'work' ? 'selected' : '' ?>>Tələbə / İş (Noutbuk öncəlikli)</option>
            </select>
        </div>
        <label class="check-line" style="padding-bottom:9px;">
            <input type="checkbox" name="avoid_fake" value="1" <?= $avoidFake ? 'checked' : '' ?>>
            Saxta endirimləri ötür
        </label>
        <button type="submit" class="btn btn-primary"><?= icon_svg('bolt', 16) ?> Setup qur</button>
    </form>

    <div class="stats-row stats-row-3">
        <div class="stat-box">
            <div class="k">Ümumi xərc</div>
            <div class="v num"><?= money($spent) ?></div>
        </div>
        <div class="stat-box green">
            <div class="k">Qalan büdcə</div>
            <div class="v num"><?= money(max(0, $budget - $spent)) ?></div>
        </div>
        <div class="stat-box green">
            <div class="k">Baha mağazalara görə qənaət</div>
            <div class="v num"><?= money($savedVsWorst) ?></div>
        </div>
    </div>

    <div class="card">
        <?php if (empty($picked)): ?>
            <p class="empty">Bu büdcəyə uyğun dəst tapılmadı. Büdcəni artır (məs. 1000–3500 AZN) və ya profil dəyiş.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr><th>Kateqoriya</th><th>Seçilən məhsul</th><th>Ən ucuz mağaza</th><th>Qiymət</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($picked as $item): $pr = $item['product']; $of = $item['offer'];
                            $bc = match ($of['analysis']['color']) { 'green' => 'badge-green', 'red' => 'badge-red', 'amber' => 'badge-amber', default => 'badge-muted' };
                        ?>
                            <tr>
                                <td style="color:var(--muted);"><?= e($pr['cat_name'] ?? '') ?></td>
                                <td><a href="?page=product&id=<?= (int)$pr['id'] ?>" style="font-weight:600;color:var(--text);"><?= e($pr['title']) ?></a></td>
                                <td><span style="display:inline-flex;align-items:center;gap:6px;"><i class="store-dot" style="background:<?= e($of['store_color']) ?>"></i><?= e($of['store_name']) ?></span></td>
                                <td class="num"><strong style="color:var(--green);"><?= money($of['price']) ?></strong></td>
                                <td><span class="badge <?= $bc ?>"><?= e($of['analysis']['label']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php elseif ($page === 'duel'):
    $phones = $pdo->query("SELECT p.id, p.title FROM products p JOIN categories c ON c.id = p.category_id WHERE c.slug = 'smartfonlar' ORDER BY p.title ASC LIMIT 1500")->fetchAll();
    if (count($phones) < 2) {
        $phones = $pdo->query('SELECT id, title FROM products ORDER BY title ASC LIMIT 1500')->fetchAll();
    }
    $idA = (int)($_GET['a'] ?? ($phones[0]['id'] ?? 0));
    $idB = (int)($_GET['b'] ?? ($phones[1]['id'] ?? ($phones[0]['id'] ?? 0)));
    $allProducts = load_catalog_data($pdo, [$idA, $idB])['products'];
    $pA = $pB = null;
    foreach ($allProducts as $pr) {
        if ((int)$pr['id'] === $idA) $pA = $pr;
        if ((int)$pr['id'] === $idB) $pB = $pr;
    }
    $extractNum = function (?array $prod, string $key): float {
        if (!$prod || empty($prod['specs'][$key])) return 0.0;
        if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', (string)$prod['specs'][$key], $m)) {
            return (float)$m[1];
        }
        return 0.0;
    };
    $scoreA = 0; $scoreB = 0;
    if ($pA && $pB) {
        if (($pA['min_price'] ?? 99999) < ($pB['min_price'] ?? 99999)) $scoreA += 2;
        elseif (($pB['min_price'] ?? 99999) < ($pA['min_price'] ?? 99999)) $scoreB += 2;
        foreach (['RAM', 'Yaddaş', 'Batareya', 'Kamera'] as $sk) {
            $va = $extractNum($pA, $sk); $vb = $extractNum($pB, $sk);
            if ($va > $vb) $scoreA++; elseif ($vb > $va) $scoreB++;
        }
        if (!$pA['has_fake'] && $pB['has_fake']) $scoreA++;
        if (!$pB['has_fake'] && $pA['has_fake']) $scoreB++;
    }
?>
    <h1 class="page-title">Telefon Duellosu</h1>
    <p class="page-sub">İki modeli qiymət, 35 günlük ortalama, saxta endirim riski və texniki göstəricilərə görə yan-yana müqayisə et.</p>

    <form method="get" class="card duel-form">
        <input type="hidden" name="page" value="duel">
        <div>
            <label class="lbl">Birinci model (A)</label>
            <select name="a">
                <?php foreach ($phones as $phItem): ?>
                    <option value="<?= (int)$phItem['id'] ?>" <?= (int)$phItem['id'] === $idA ? 'selected' : '' ?>><?= e($phItem['title']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="lbl">İkinci model (B)</label>
            <select name="b">
                <?php foreach ($phones as $phItem): ?>
                    <option value="<?= (int)$phItem['id'] ?>" <?= (int)$phItem['id'] === $idB ? 'selected' : '' ?>><?= e($phItem['title']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-primary">Müqayisə et</button>
    </form>

    <?php if ($pA && $pB):
        $specKeys = array_unique(array_merge(array_keys($pA['specs']), array_keys($pB['specs'])));
        $avgA = !empty($pA['offers']) ? $pA['offers'][0]['analysis']['avg_35'] : null;
        $avgB = !empty($pB['offers']) ? $pB['offers'][0]['analysis']['avg_35'] : null;
    ?>
        <div class="card">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Kriteriya</th>
                            <th><?= e($pA['title']) ?> <?= $scoreA > $scoreB ? '<span class="badge badge-green">Üstün</span>' : '' ?></th>
                            <th><?= e($pB['title']) ?> <?= $scoreB > $scoreA ? '<span class="badge badge-green">Üstün</span>' : '' ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Ümumi xal</td>
                            <td class="num"><strong style="font-size:18px;color:<?= $scoreA >= $scoreB ? 'var(--green)' : 'var(--text)' ?>;"><?= $scoreA ?></strong></td>
                            <td class="num"><strong style="font-size:18px;color:<?= $scoreB >= $scoreA ? 'var(--green)' : 'var(--text)' ?>;"><?= $scoreB ?></strong></td>
                        </tr>
                        <tr>
                            <td>Ən ucuz qiymət</td>
                            <td class="num" style="<?= ($pA['min_price'] ?? 99999) <= ($pB['min_price'] ?? 99999) ? 'color:var(--green);font-weight:700;' : '' ?>"><?= money($pA['min_price']) ?></td>
                            <td class="num" style="<?= ($pB['min_price'] ?? 99999) <= ($pA['min_price'] ?? 99999) ? 'color:var(--green);font-weight:700;' : '' ?>"><?= money($pB['min_price']) ?></td>
                        </tr>
                        <tr>
                            <td>Ən ucuz mağaza</td>
                            <td><?= e($pA['best_offer']['store_name'] ?? '—') ?></td>
                            <td><?= e($pB['best_offer']['store_name'] ?? '—') ?></td>
                        </tr>
                        <tr>
                            <td>35 günlük orta qiymət</td>
                            <td class="num"><?= money($avgA) ?></td>
                            <td class="num"><?= money($avgB) ?></td>
                        </tr>
                        <tr>
                            <td>Saxta endirim riski</td>
                            <td><?= $pA['has_fake'] ? '<span class="badge badge-red">Diqqət: şübhəli təklif var</span>' : '<span class="badge badge-green">Təmizdir</span>' ?></td>
                            <td><?= $pB['has_fake'] ? '<span class="badge badge-red">Diqqət: şübhəli təklif var</span>' : '<span class="badge badge-green">Təmizdir</span>' ?></td>
                        </tr>
                        <?php foreach ($specKeys as $sk): ?>
                        <tr>
                            <td><?= e((string)$sk) ?></td>
                            <td><?= e((string)($pA['specs'][$sk] ?? '—')) ?></td>
                            <td><?= e((string)($pB['specs'][$sk] ?? '—')) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr>
                            <td>Detal səhifəsi</td>
                            <td><a href="?page=product&id=<?= (int)$pA['id'] ?>" class="btn btn-sm">Aç →</a></td>
                            <td><a href="?page=product&id=<?= (int)$pB['id'] ?>" class="btn btn-sm">Aç →</a></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

<?php elseif ($page === 'account'): ?>
    <h1 class="page-title">Şəxsi kabinet</h1><p class="page-sub">Seçilmiş məhsulların və qiymət xəbərdarlıqların.</p>
    <?php if(!$user): ?><div class="two-col">
      <div class="card"><h2>Daxil ol</h2><form method="post" style="display:grid;gap:10px;"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="user_login"><input type="email" name="email" required placeholder="E-poçt"><input type="password" name="password" required placeholder="Şifrə"><button class="btn btn-primary">Daxil ol</button></form></div>
      <div class="card"><h2>Qeydiyyat</h2><form method="post" style="display:grid;gap:10px;"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="user_register"><input name="display_name" required placeholder="Ad və soyad"><input type="email" name="email" required placeholder="E-poçt"><input type="password" name="password" minlength="8" required placeholder="Şifrə (min. 8 simvol)"><button class="btn btn-primary">Hesab yarat</button></form></div>
    </div><?php else: ?>
      <div class="card" style="margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;"><div><b><?= e($user['display_name']) ?></b><div><?= e($user['email']) ?></div></div><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="user_logout"><button class="btn btn-sm">Çıxış</button></form></div>
      <?php $aa=$pdo->prepare('SELECT a.*,p.title,(SELECT MIN(price) FROM store_offers WHERE product_id=a.product_id) current_price FROM price_alerts a JOIN products p ON p.id=a.product_id WHERE a.email=? ORDER BY a.created_at DESC LIMIT 50');$aa->execute([$user['email']]);$myAlerts=$aa->fetchAll(); ?>
      <div class="card" style="margin-bottom:16px;"><h2>Qiymət xəbərdarlıqlarım</h2><?php if(!$myAlerts): ?><p>Hələ xəbərdarlıq yoxdur. Məhsul səhifəsindən hədəf qiymət təyin et.</p><?php else: ?><div class="table-wrap"><table class="data-table"><thead><tr><th>Məhsul</th><th>Hədəf</th><th>Cari</th><th>Status</th></tr></thead><tbody><?php foreach($myAlerts as $a):$hit=$a['current_price']!==null&&(float)$a['current_price']<=(float)$a['target_price']; ?><tr><td><a href="?page=product&id=<?= (int)$a['product_id'] ?>"><?= e($a['title']) ?></a></td><td><?= money($a['target_price']) ?></td><td><?= money($a['current_price']) ?></td><td><?= $hit?'Hədəfə çatıb':'İzlənir' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
      <div class="card"><h2>Seçilmiş məhsullar</h2><div class="grid"><?php foreach($allProducts as $p): ?><a class="prod-card" href="?page=product&id=<?= (int)$p['id'] ?>"><div class="prod-thumb"><img src="<?= e(safe_url($p['image_url']??'')?:placeholder_data_uri((string)($p['cat_icon']??'box'),(string)$p['title'])) ?>" alt="<?= e($p['title']) ?>"></div><div class="prod-info"><b><?= e($p['title']) ?></b><div><?= money($p['min_price']) ?></div></div></a><?php endforeach; ?></div></div>
    <?php endif; ?>

<?php elseif ($page === 'compare'): ?>
    <h1 class="page-title">Məhsul müqayisəsi</h1><p class="page-sub">2–4 məhsulu qiymət, mağaza sayı, endirim riski və texniki göstəricilərə görə yan-yana müqayisə et.</p>
    <form method="post" class="card" style="margin-bottom:16px;"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="compare_set"><label class="lbl">Məhsullar (maksimum 4)</label><select name="product_ids[]" multiple size="8" style="min-height:160px;"><?php $opts=$pdo->query('SELECT id,title FROM products ORDER BY title LIMIT 2500')->fetchAll();foreach($opts as $op): ?><option value="<?= (int)$op['id'] ?>" <?= in_array((int)$op['id'],$compareIds,true)?'selected':'' ?>><?= e($op['title']) ?></option><?php endforeach; ?></select><p class="page-sub">Bir neçə məhsul seçmək üçün Ctrl düyməsini basılı saxla.</p><button class="btn btn-primary">Müqayisə et</button></form>
    <?php if(count($allProducts)>=2): ?><div class="card"><div class="table-wrap"><table class="data-table"><thead><tr><th>Göstərici</th><?php foreach($allProducts as $p): ?><th><?= e($p['title']) ?></th><?php endforeach; ?></tr></thead><tbody><tr><td>Ən ucuz qiymət</td><?php foreach($allProducts as $p): ?><td><?= money($p['min_price']) ?></td><?php endforeach; ?></tr><tr><td>Ən ucuz mağaza</td><?php foreach($allProducts as $p): ?><td><?= e($p['best_offer']['store_name']??'—') ?></td><?php endforeach; ?></tr><tr><td>Mağaza sayı</td><?php foreach($allProducts as $p): ?><td><?= (int)$p['store_count'] ?></td><?php endforeach; ?></tr><tr><td>Endirim riski</td><?php foreach($allProducts as $p): ?><td><?= $p['has_fake']?'Şübhəli təklif var':'Şübhəli deyil' ?></td><?php endforeach; ?></tr><?php $keys=[];foreach($allProducts as $p)$keys=array_unique(array_merge($keys,array_keys($p['specs'])));foreach($keys as $k): ?><tr><td><?= e((string)$k) ?></td><?php foreach($allProducts as $p): ?><td><?= e((string)($p['specs'][$k]??'—')) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></div><?php else: ?><div class="card">Müqayisə üçün ən azı iki məhsul seç.</div><?php endif; ?>

<?php elseif ($page === 'basket'): ?>
    <h1 class="page-title">Ağıllı səbət</h1><p class="page-sub">Hər məhsulun ən ucuz mövcud təklifini seçir. Çatdırılma haqqı məlumatı olmadığından hesablamaya daxil edilmir.</p>
    <?php $basketTotal=0;$byStore=[]; ?>
    <?php if(!$allProducts): ?><div class="card">Səbət boşdur. Məhsul səhifəsindən səbətə əlavə et.</div><?php else: ?><div class="card"><div class="table-wrap"><table class="data-table"><thead><tr><th>Məhsul</th><th>Mağaza</th><th>Qiymət</th><th>Miqdar</th><th>Cəm</th><th></th></tr></thead><tbody><?php foreach($allProducts as $p):$q=max(1,(int)($cartItems[(int)$p['id']]??1));$of=$p['best_offer'];$sum=$of?(float)$of['price']*$q:0;$basketTotal+=$sum;if($of)$byStore[$of['store_name']]=($byStore[$of['store_name']]??0)+$sum; ?><tr><td><?= e($p['title']) ?></td><td><?= e($of['store_name']??'Təklif yoxdur') ?></td><td><?= money($of['price']??null) ?></td><td><?= $q ?></td><td><?= money($sum) ?></td><td><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="cart_remove"><input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>"><button class="btn btn-danger btn-xs">Sil</button></form></td></tr><?php endforeach; ?></tbody></table></div><h2 style="text-align:right;">Ən ucuz seçim: <?= money($basketTotal) ?></h2></div><div class="two-col"><?php foreach($byStore as $st=>$sum): ?><div class="card"><b><?= e($st) ?></b><div class="price-big"><?= money($sum) ?></div></div><?php endforeach; ?></div><?php endif; ?>

<?php elseif ($page === 'analytics'): ?>
    <?php $an=$pdo->query("SELECT COUNT(DISTINCT p.id) products,COUNT(o.id) offers,COUNT(DISTINCT o.store_id) stores,AVG(o.price) avg_price FROM products p LEFT JOIN store_offers o ON o.product_id=p.id WHERE p.is_demo=0")->fetch();$trend=$pdo->query("SELECT DATE(ph.recorded_at) day,AVG(ph.price) avg_price FROM price_history ph JOIN store_offers o ON o.id=ph.offer_id JOIN products p ON p.id=o.product_id WHERE p.is_demo=0 AND ph.recorded_at>=DATE_SUB(CURDATE(),INTERVAL 14 DAY) GROUP BY DATE(ph.recorded_at) ORDER BY day")->fetchAll();$spread=$pdo->query("SELECT p.id,p.title,MIN(o.price) lo,MAX(o.price) hi,MAX(o.price)-MIN(o.price) dif FROM products p JOIN store_offers o ON o.product_id=p.id WHERE p.is_demo=0 GROUP BY p.id,p.title HAVING COUNT(o.id)>1 ORDER BY dif DESC LIMIT 10")->fetchAll(); ?>
    <h1 class="page-title">Ağıllı analitika</h1><p class="page-sub">Real məhsullar üzrə faktiki məlumatlar; demo kataloq bu statistikaya daxil deyil.</p><div class="stats-row"><div class="stat-box"><div class="k">Real məhsul</div><div class="v"><?= (int)$an['products'] ?></div></div><div class="stat-box"><div class="k">Təkliflər</div><div class="v"><?= (int)$an['offers'] ?></div></div><div class="stat-box"><div class="k">Mağazalar</div><div class="v"><?= (int)$an['stores'] ?></div></div><div class="stat-box"><div class="k">Orta qiymət</div><div class="v"><?= money($an['avg_price']) ?></div></div></div>
    <div class="two-col"><div class="card"><h2>14 günlük qiymət müşahidəsi</h2><?php if(!$trend): ?><p>Real qiymət tarixçəsi hələ toplanmayıb.</p><?php else: ?><table class="data-table"><tbody><?php foreach($trend as $t): ?><tr><td><?= e($t['day']) ?></td><td><?= money($t['avg_price']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div><div class="card"><h2>Ən böyük mağazalararası fərq</h2><?php foreach($spread as $t): ?><p><a href="?page=product&id=<?= (int)$t['id'] ?>"><?= e($t['title']) ?></a><br><small>Fərq <?= money($t['dif']) ?> (<?= money($t['lo']) ?>–<?= money($t['hi']) ?>)</small></p><?php endforeach; ?></div></div>

<?php elseif ($page === 'opportunities'): ?>
    <?php
        $opps=[];
        foreach($allProducts as $prod){ if(!empty($prod['is_demo'])) continue; foreach($prod['offers'] as $offer){
            if(($offer['analysis']['verdict']??'')==='real') $opps[]=['id'=>$prod['id'],'title'=>$prod['title'],'image_url'=>$prod['image_url'],'price'=>$offer['price'],'old_price'=>$offer['old_price'],'store_name'=>$offer['store_name'],'discount'=>$offer['analysis']['real_pct']];
        }}
        usort($opps,fn($a,$b)=>(float)$b['discount']<=>(float)$a['discount']); $opps=array_slice($opps,0,32);
    ?>
    <h1 class="page-title">Günün fürsətləri</h1><p class="page-sub">Yalnız qiymət tarixçəsi əsasında real endirim kimi qiymətləndirilən real məhsullar. Demo məhsullar göstərilmir.</p><?php if(!$opps): ?><div class="card">Hazırda tarixçə ilə təsdiqlənən real fürsət yoxdur.</div><?php else: ?><div class="grid"><?php foreach($opps as $o): ?><a class="prod-card" href="?page=product&id=<?= (int)$o['id'] ?>"><div class="prod-thumb"><img src="<?= e(safe_url($o['image_url']??'')?:placeholder_data_uri('box',(string)$o['title'])) ?>" alt="<?= e($o['title']) ?>"></div><div class="prod-info"><b><?= e($o['title']) ?></b><div class="num"><?= money($o['price']) ?></div><small style="text-decoration:line-through;"><?= money($o['old_price']) ?></small><span class="badge badge-green">Real -<?= number_format((float)$o['discount'],1) ?>%</span><small><?= e($o['store_name']) ?></small></div></a><?php endforeach; ?></div><?php endif; ?>

<?php elseif ($page === 'admin'):
    if (!is_admin()): ?>
        <div class="card" style="max-width:440px;margin:40px auto;">
            <h1 style="margin:0 0 6px;font-size:22px;">Admin Panelinə Giriş</h1>
            <p style="margin:0 0 18px;font-size:13.5px;color:var(--muted);">
                CSV idxalı, canlı skreyper və məhsul idarəetməsi üçün daxil ol.<br>
                Standart məlumatlar: <code style="color:var(--green);">admin</code> / <code style="color:var(--green);">admin123</code>
            </p>
            <form method="post" style="display:flex;flex-direction:column;gap:12px;">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="form_action" value="admin_login">
                <div>
                    <label class="lbl">İstifadəçi adı</label>
                    <input type="text" name="username" required autofocus value="admin">
                </div>
                <div>
                    <label class="lbl">Şifrə</label>
                    <input type="password" name="password" required placeholder="••••••••">
                </div>
                <button type="submit" class="btn btn-primary">Daxil ol</button>
            </form>
        </div>
    <?php else:
        $tab = (string)($_GET['tab'] ?? 'csv');
        if (!in_array($tab, ['overview', 'csv', 'scraper', 'integrations', 'products', 'alerts', 'demo'], true)) {
            $tab = 'csv';
        }
        $lastCsv = $_SESSION['last_csv_report'] ?? null;
        unset($_SESSION['last_csv_report']);
    ?>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
            <div>
                <h1 class="page-title" style="margin-bottom:2px;">Admin İdarəetmə Paneli</h1>
                <p style="margin:0;color:var(--muted);font-size:13.5px;">Kataloq, demo məlumatlar, CSV idxalı, qiymət skreyperi və məhsul idarəetməsi.</p>
            </div>
            <div style="display:flex;gap:8px;">
                <a href="?action=export_csv" class="btn btn-sm"><?= icon_svg('download', 14) ?> CSV Export</a>
                <a href="?action=logout" class="btn btn-sm btn-danger">Çıxış</a>
            </div>
        </div>

        <div class="tabs">
            <a href="?page=admin&tab=overview" class="<?= $tab === 'overview' ? 'active' : '' ?>">Ümumi baxış</a>
            <a href="?page=admin&tab=csv" class="<?= $tab === 'csv' ? 'active' : '' ?>">CSV İdxalı</a>
            <a href="?page=admin&tab=scraper" class="<?= $tab === 'scraper' ? 'active' : '' ?>">Canlı Skreyper</a>
            <a href="?page=admin&tab=integrations" class="<?= $tab === 'integrations' ? 'active' : '' ?>">Mağaza API-ləri</a>
            <a href="?page=admin&tab=products" class="<?= $tab === 'products' ? 'active' : '' ?>">Məhsullar & Bağlama</a>
            <a href="?page=admin&tab=alerts" class="<?= $tab === 'alerts' ? 'active' : '' ?>">Alarmlar & Jurnallar</a>
            <a href="?page=admin&tab=demo" class="<?= $tab === 'demo' ? 'active' : '' ?>">Demo kataloq</a>
        </div>

        <?php if ($tab === 'overview'):
            $adminUsers=(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            $adminFavorites=(int)$pdo->query('SELECT COUNT(*) FROM favorites')->fetchColumn();
            $adminViews=(int)$pdo->query("SELECT COUNT(*) FROM site_events WHERE event_type='product_view' AND created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY)")->fetchColumn();
            $adminAlerts=(int)$pdo->query('SELECT COUNT(*) FROM price_alerts')->fetchColumn();
            $adminHistory=(int)$pdo->query('SELECT COUNT(*) FROM price_history')->fetchColumn();
            $adminSyncErrors=(int)$pdo->query("SELECT COUNT(*) FROM scraper_logs WHERE status IN ('error','not_found','blocked') AND created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)")->fetchColumn();
            $adminIntegrations=$pdo->query('SELECT store_slug,feed_format,updated_at FROM store_integrations ORDER BY store_slug')->fetchAll();
        ?>
            <div class="stats-row">
                <div class="stat-box"><div class="k">Real məhsullar</div><div class="v"><?= $statRealProducts ?></div></div>
                <div class="stat-box"><div class="k">Demo məhsullar</div><div class="v"><?= $statDemoProducts ?></div></div>
                <div class="stat-box"><div class="k">İstifadəçilər</div><div class="v"><?= $adminUsers ?></div></div>
                <div class="stat-box"><div class="k">Qiymət xəbərdarlıqları</div><div class="v"><?= $adminAlerts ?></div></div>
            </div>
            <div class="two-col">
                <div class="card"><h2>Platforma fəaliyyəti</h2>
                    <p>Seçilmiş məhsullar: <b><?= $adminFavorites ?></b></p>
                    <p>Məhsul baxışları (son 30 gün): <b><?= $adminViews ?></b></p>
                    <p>Qiymət tarixçəsi qeydləri: <b><?= $adminHistory ?></b></p>
                    <p>Son 7 gündə skreyper xətaları / bloklamalar: <b><?= $adminSyncErrors ?></b></p>
                    <p>Ümumi təkliflər: <b><?= $statTotalOffers ?></b></p>
                </div>
                <div class="card"><h2>Mağaza API bağlantıları</h2>
                    <?php if(!$adminIntegrations): ?><p>Hələ feed/API konfiqurasiyası əlavə edilməyib.</p><?php else: foreach($adminIntegrations as $ai): ?><p><b><?= e($ai['store_slug']) ?></b> · <?= e(strtoupper($ai['feed_format'])) ?> · Yenilənib: <?= e($ai['updated_at']) ?></p><?php endforeach; endif; ?>
                    <a class="btn btn-sm" href="?page=admin&tab=integrations">API parametrlərinə keç</a>
                </div>
            </div>
            <div class="card"><h2>Məlumatların qorunması</h2><p>Real məhsullar və onların qiymət tarixçəsi demo yenilənməsindən ayrı saxlanılır. Demo kataloqu yeniləmək üçün yalnız “Demo kataloq” bölməsindən istifadə et. CSV export ehtiyat nüsxə kimi götürülə bilər.</p><a class="btn btn-sm" href="?action=export_csv">Real və demo təkliflərini CSV ixrac et</a></div>
            <div class="card" style="border:1px solid #fecaca;background:#fffafa;margin-top:16px;">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;"><span class="badge" style="background:#fee2e2;color:#b91c1c;">TƏHLÜKƏLİ ƏMƏLİYYAT</span><h2 style="margin:0;color:#991b1b;">Bütün məhsulları sil</h2></div>
                <p style="color:#7f1d1d;line-height:1.7;margin:0 0 12px;">Bu əməliyyat demo və real məhsulların hamısını, onlara bağlı mağaza təkliflərini, qiymət tarixçəsini, qiymət xəbərdarlıqlarını və sevimliləri siləcək. İstifadəçi hesabları, mağazalar və API konfiqurasiyaları saxlanılacaq. Bu əməliyyat geri qaytarılmır.</p>
                <form method="post" onsubmit="return confirm('SON XƏBƏRDARLIQ: Demo və real məhsulların HAMISI silinəcək. Davam etmək istəyirsən?');" style="display:flex;flex-direction:column;gap:10px;max-width:460px;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="form_action" value="delete_all_products">
                    <label class="lbl" for="confirm-delete-all">Təsdiq üçün DELETE_ALL yaz:</label>
                    <input id="confirm-delete-all" name="confirm_delete_all_products" required pattern="DELETE_ALL" autocomplete="off" placeholder="DELETE_ALL">
                    <button type="submit" class="btn" style="background:#b91c1c;color:#fff;border:0;align-self:flex-start;">Bütün demo və real məhsulları sil</button>
                </form>
            </div>
        <?php elseif ($tab === 'demo'): ?>
            <div class="card" style="max-width:850px;">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;">
                    <span class="badge" style="background:#f0ebff;color:#6844c6;">DEMO MODE</span>
                    <span style="font-size:12px;color:var(--muted);">Təqdimat kataloqu</span>
                </div>
                <h2 style="margin:0 0 10px;font-size:22px;">240 məhsullu demo kataloqu yenilə</h2>
                <p style="color:var(--muted);line-height:1.7;margin:0 0 18px;">
                    Hər kateqoriyada 60 nümunə məhsul yaradılır. Altı fərqli ssenari və 35 günlük dəyişən qiymət tarixçəsi analitika, qrafik və endirim detektorunu yoxlamaq üçündür.
                    Demo məhsullar ayrıca işarələnir və real mağaza təkliflərindən ayrı saxlanılır.
                </p>
                <div class="stats-row" style="grid-template-columns:repeat(4,minmax(0,1fr));margin-bottom:20px;">
                    <div class="stat-box"><div class="k">Smartfon</div><div class="v num">60</div></div>
                    <div class="stat-box"><div class="k">Noutbuk</div><div class="v num">60</div></div>
                    <div class="stat-box"><div class="k">Televizor</div><div class="v num">60</div></div>
                    <div class="stat-box"><div class="k">Paltaryuyan</div><div class="v num">60</div></div>
                </div>
                <div style="background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;border-radius:12px;padding:14px;font-size:13px;line-height:1.65;margin-bottom:18px;">
                    <strong>Vacib:</strong> Bu əməliyyat yalnız əvvəlki demo məhsullarını və onlara bağlı demo tarixçəsini yeniləyir. Real/idxal edilmiş məhsullar və onların qiymət tarixçəsi silinmir. Yenə də əvvəlcədən ehtiyat nüsxə saxlamaq məsləhətdir.
                </div>
                <form method="post" onsubmit="return confirm('Əvvəlki demo məhsulları yenilənsin? Real məhsullar saxlanılacaq.');" style="display:flex;flex-direction:column;gap:14px;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="form_action" value="seed_demo_catalog">
                    <label class="check-line" style="align-items:flex-start;">
                        <input type="checkbox" name="confirm_replace_catalog" value="1" required>
                        Yalnız əvvəlki demo məhsullarının yenilənəcəyini başa düşürəm.
                    </label>
                    <button type="submit" class="btn btn-primary">240 demo məhsulu yarat və kataloqu əvəz et</button>
                </form>
            </div>
        <?php elseif ($tab === 'csv'): ?>
            <div class="two-col">
                <div class="card">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:14px;">
                        <h2 style="margin:0;font-size:18px;">Toplu CSV Yüklə</h2>
                        <a href="?action=download_sample_csv" class="btn btn-sm"><?= icon_svg('download', 14) ?> Nümunə CSV Yüklə</a>
                    </div>
                    <form method="post" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:12px;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="form_action" value="import_csv">
                        <div class="dropzone">
                            <div style="color:var(--green);margin-bottom:6px;"><?= icon_svg('upload', 26) ?></div>
                            <div style="font-size:14px;font-weight:600;margin-bottom:8px;">`.csv` faylını kompüterindən seç</div>
                            <input type="file" name="csv_file" accept=".csv,text/csv,text/plain" style="max-width:300px;margin:0 auto;">
                            <div style="font-size:12px;color:var(--muted);margin-top:8px;">Vergül (<code>,</code>) və ya nöqtəli vergül (<code>;</code>) avtomatik tanınır, UTF-8 dəstəklənir.</div>
                        </div>
                        <div>
                            <label class="lbl">Və ya CSV sətirlərini birbaşa bura yapışdır</label>
                            <textarea name="csv_text" placeholder="store_slug,sku,title,price,old_price,url,image_url&#10;store_slug,STORE-SKU,Real product name,actual_price,,https://store.example/product,"></textarea>
                        </div>
                        <label class="check-line">
                            <input type="checkbox" name="auto_link" value="1" checked>
                            Oxşar başlıqlı məhsulları avtomatik eyni karta bağla (mağazalar yan-yana görünsün)
                        </label>
                        <button type="submit" class="btn btn-primary"><?= icon_svg('upload', 16) ?> İdxalı başlat</button>
                    </form>

                    <?php if (is_array($lastCsv)): ?>
                        <div style="margin-top:16px;padding:12px;border-radius:10px;background:var(--surface-2);border:1px solid var(--border);">
                            <div style="font-weight:600;font-size:13.5px;margin-bottom:6px;">Son idxal hesabatı</div>
                            <div style="font-size:13px;color:var(--muted);">
                                Yeni: <strong style="color:var(--green);"><?= (int)$lastCsv['inserted'] ?></strong> ·
                                Yenilənən: <strong style="color:var(--text);"><?= (int)$lastCsv['updated'] ?></strong> ·
                                Buraxılan: <strong style="color:var(--red);"><?= (int)$lastCsv['skipped'] ?></strong>
                            </div>
                            <?php if (!empty($lastCsv['errors'])): ?>
                                <ul style="margin:8px 0 0;padding-left:18px;font-size:12px;color:var(--red);">
                                    <?php foreach (array_slice($lastCsv['errors'], 0, 15) as $er): ?>
                                        <li><?= e($er) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="card">
                    <h2 style="margin:0 0 12px;font-size:18px;">CSV Formatı (Mütləq belə olmalıdır)</h2>
                    <div class="code-block">store_slug,sku,title,price,old_price,url,image_url
# Yalnız mağazadan yoxlanılmış real məlumatları daxil et.
# Köhnə qiymət məlum deyilsə, boş saxla.</div>
                    <div class="table-wrap" style="margin-top:14px;">
                        <table class="data-table">
                            <thead><tr><th>Sütun</th><th>Məcburi?</th><th>Qeyd</th></tr></thead>
                            <tbody>
                                <tr><td><code>store_slug</code></td><td>Bəli</td><td><code>kontakt</code>, <code>irshad</code>, <code>bytelecom</code>, <code>soliton</code>, <code>bakuelectronics</code></td></tr>
                                <tr><td><code>sku</code></td><td>Bəli</td><td>Mağazaya məxsus unikal kod (yenidən yükləyəndə qiyməti yeniləyib tarixçəyə yazır)</td></tr>
                                <tr><td><code>title</code></td><td>Bəli</td><td>Məhsulun adı</td></tr>
                                <tr><td><code>price</code></td><td>Bəli</td><td>Cari qiymət (<code>2299.00</code> və ya <code>2299,00</code>)</td></tr>
                                <tr><td><code>old_price</code></td><td>Xeyr</td><td>Köhnə qiymət (boş qoya bilərsən)</td></tr>
                                <tr><td><code>url</code></td><td>Xeyr</td><td>Mağazadakı məhsul linki</td></tr>
                                <tr><td><code>image_url</code></td><td>Xeyr</td><td>Şəkil linki (boş olsa avtomatik ikon çıxır)</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'integrations'):
            $integrationConfigs=$pdo->query('SELECT * FROM store_integrations ORDER BY store_slug')->fetchAll();$integrationByStore=[];
            foreach($integrationConfigs as $ic)$integrationByStore[$ic['store_slug']]=$ic;
            $selectedIntegrationStore=normalize_store_slug((string)($_GET['store']??'kontakt'));$selectedIntegration=$integrationByStore[$selectedIntegrationStore]??null;
            $selectedMap=$selectedIntegration?json_decode((string)$selectedIntegration['field_map_json'],true):[];if(!is_array($selectedMap))$selectedMap=[];
            $integrationStores=['kontakt'=>'Kontakt Home','irshad'=>'İrşad','bytelecom'=>'Bytelecom','soliton'=>'Soliton','bakuelectronics'=>'Baku Electronics'];
        ?>
            <div class="card" style="margin-bottom:18px;">
                <h2 style="margin:0 0 8px;font-size:19px;">Mağaza API-ləri və məhsul feed-ləri</h2>
                <p style="margin:0 0 16px;color:var(--muted);font-size:13.5px;line-height:1.7;">Rəsmi API və ya JSON/XML məhsul feed ünvanını daxil et. Sahələri uyğunlaşdır, sonra idxal et. Qiymət dəyişiklikləri tarixçəyə yazılır. API girişi olmayan mağazalar üçün bu bölmə özü məlumat yaratmır.</p>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;"><?php foreach($integrationStores as $key=>$label): ?><a class="btn btn-sm <?= $selectedIntegrationStore===$key?'btn-primary':'' ?>" href="?page=admin&tab=integrations&store=<?= e($key) ?>"><?= e($label) ?></a><?php endforeach; ?></div>
                <form method="post" style="display:flex;flex-direction:column;gap:12px;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="save_integration"><input type="hidden" name="integration_store" value="<?= e($selectedIntegrationStore) ?>">
                    <div class="two-col"><div><label class="lbl">Mağaza</label><input value="<?= e($integrationStores[$selectedIntegrationStore]??$selectedIntegrationStore) ?>" disabled></div>
                    <div><label class="lbl">Feed formatı</label><select name="integration_format"><option value="json" <?= (($selectedIntegration['feed_format']??'json')==='json')?'selected':'' ?>>JSON</option><option value="xml" <?= (($selectedIntegration['feed_format']??'')==='xml')?'selected':'' ?>>XML</option></select></div></div>
                    <div><label class="lbl">API / Feed URL</label><input type="url" name="integration_endpoint" required value="<?= e($selectedIntegration['endpoint']??'') ?>" placeholder="https://store.example/api/products"></div>
                    <div class="two-col"><div><label class="lbl">Məhsulların yolu</label><input name="integration_items_path" value="<?= e($selectedIntegration['items_path']??'data.products') ?>" placeholder="data.products"><small style="color:var(--muted);">Məs: data.products. Cavab özü massivdirsə boş saxla.</small></div>
                    <div><label class="lbl">Auth header adı</label><input name="integration_auth_header" value="<?= e($selectedIntegration['auth_header']??'') ?>" placeholder="Authorization"></div></div>
                    <div><label class="lbl">Auth prefix</label><input name="integration_auth_prefix" value="<?= e($selectedIntegration['auth_prefix']??'') ?>" placeholder="Bearer "></div>
                    <h3 style="margin:4px 0 0;font-size:15px;">Məhsul sahələrinin uyğunlaşdırılması</h3><p style="margin:0;color:var(--muted);font-size:12.5px;">Feed-dəki açar adlarını yaz. İç-içə sahələr üçün nöqtəli yol: product.name.</p>
                    <div class="two-col">
                        <div><label class="lbl">SKU / kod</label><input name="map_sku" value="<?= e($selectedMap['sku']??'sku') ?>"></div><div><label class="lbl">Məhsul adı *</label><input name="map_title" required value="<?= e($selectedMap['title']??'title') ?>"></div>
                        <div><label class="lbl">Qiymət *</label><input name="map_price" required value="<?= e($selectedMap['price']??'price') ?>"></div><div><label class="lbl">Köhnə qiymət</label><input name="map_old_price" value="<?= e($selectedMap['old_price']??'old_price') ?>"></div>
                        <div><label class="lbl">Məhsul URL-i</label><input name="map_url" value="<?= e($selectedMap['url']??'url') ?>"></div><div><label class="lbl">Şəkil URL-i</label><input name="map_image" value="<?= e($selectedMap['image']??'image') ?>"></div>
                        <div><label class="lbl">Brend</label><input name="map_brand" value="<?= e($selectedMap['brand']??'brand') ?>"></div><div><label class="lbl">Stok / mövcudluq</label><input name="map_stock" value="<?= e($selectedMap['stock']??'stock') ?>"></div>
                    </div><button type="submit" class="btn btn-primary">Konfiqurasiyanı yadda saxla</button>
                </form>
            </div>
            <div class="card"><h3 style="margin:0 0 8px;font-size:17px;">Feed-i sinxronlaşdır</h3><p style="margin:0 0 14px;color:var(--muted);font-size:13px;">Əvvəl konfiqurasiyanı yadda saxla. Token tələb olunmursa boş burax. Maksimum 5000 məhsul emal edilir.</p>
                <form method="post" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="form_action" value="sync_integration"><input type="hidden" name="integration_store" value="<?= e($selectedIntegrationStore) ?>">
                    <div style="min-width:240px;flex:1;"><label class="lbl">API token (opsional)</label><input type="password" name="integration_token" autocomplete="off" placeholder="Token dəyəri"></div><button type="submit" class="btn btn-primary" <?= $selectedIntegration?'':'disabled' ?>>İndi sinxronlaşdır</button></form>
                <p style="margin:12px 0 0;color:var(--muted);font-size:12px;">Token bazada saxlanmır. Yalnız konfiqurasiya saxlanır. Rəsmi və icazəli feed-lərdən istifadə et.</p>
            </div>
            <div class="card" style="margin-top:18px;"><h3 style="margin:0 0 10px;font-size:16px;">Yadda saxlanmış inteqrasiyalar</h3><div class="table-wrap"><table class="data-table"><thead><tr><th>Mağaza</th><th>Format</th><th>Feed URL</th><th>Son yenilənmə</th></tr></thead><tbody>
                <?php if(!$integrationConfigs): ?><tr><td colspan="4" style="color:var(--muted);">Hələ API konfiqurasiyası yoxdur.</td></tr><?php else: foreach($integrationConfigs as $ic): ?><tr><td><?= e($integrationStores[$ic['store_slug']]??$ic['store_slug']) ?></td><td><?= e(strtoupper($ic['feed_format'])) ?></td><td style="max-width:360px;word-break:break-all;"><?= e($ic['endpoint']) ?></td><td><?= e($ic['updated_at']) ?></td></tr><?php endforeach;endif; ?>
            </tbody></table></div></div>

        <?php elseif ($tab === 'scraper'): ?>
            <div class="card" style="margin-bottom:18px;">
                <h2 style="margin:0 0 8px;font-size:18px;">URL Test və Canlı Qiymət Çəkmə</h2>
                <p style="margin:0 0 14px;font-size:13.5px;color:var(--muted);">
                    Əvvəlcə <code>robots.txt</code> qaydalarını yoxlayır, sonra <strong>JSON-LD → OpenGraph → XPath</strong> ardıcıllığı ilə qiyməti çıxarmağa çalışır.
                </p>
                <div style="border:1px solid var(--border);background:var(--surface-2);border-radius:12px;padding:14px;margin:14px 0;">
                    <h3 style="margin:0 0 6px;font-size:16px;">Bütün kataloqu avtomatik idxal et</h3>
                    <p style="margin:0 0 12px;color:var(--muted);font-size:13px;">Sitemap-dəki açıq məhsul səhifələrini növbə ilə yoxlayır, JSON-LD qiymətlərini oxuyur və bazaya əlavə edir. Hər klik təxminən 40 saniyə işləyir və növbə qalır; davam etmək üçün yenidən bas. Tam avtomat üçün aşağıdakı əmri istifadə et. CAPTCHA və bot qoruması keçilmir.</p>
                    <p style="margin:0 0 12px;color:var(--muted);font-size:12px;">Windows Task Scheduler-də gündə bir dəfə (məs. 03:00) işə sal: <code>C:\xampp\php\php.exe <?= e(__FILE__) ?> --sync-all --permission-confirmed</code>. Növbə bitənə qədər işləyir (sorğular arası 1 saniyə), bitmiş məhsullar 20 saatdan sonra yenidən yoxlanılır — beləcə real qiymət tarixçəsi yığılır. Test üçün <code>--limit=50</code> əlavə et. Hazırda yalnız Baku Electronics açıqdır.</p>
                    <form method="post" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="form_action" value="sync_catalog">
                        <div style="min-width:180px;flex:1;"><label class="lbl">Mağaza</label><select name="sync_store"><option value="kontakt">Kontakt Home</option><option value="irshad">İrşad</option><option value="bytelecom">Bytelecom</option><option value="soliton">Soliton</option><option value="bakuelectronics">Baku Electronics</option></select></div>
                        <button type="submit" class="btn btn-primary">Kataloqu sinxronlaşdır</button>
                        <label class="check-line" style="width:100%;"><input type="checkbox" name="catalog_permission" value="1" required> Mağazanın şərtlərini yoxlamışam və bu məlumatları toplamaq / göstərmək üçün icazəm var.</label>
                    </form>
                    <?php $catalogReport = $_SESSION['last_catalog_report'] ?? null; unset($_SESSION['last_catalog_report']); ?>
                    <?php if (is_array($catalogReport)): ?>
                        <div style="font-size:13px;margin-top:12px;">Sitemap URL: <b><?= (int)$catalogReport['found'] ?></b> · Yeni: <b><?= (int)$catalogReport['inserted'] ?></b> · Yenilənən: <b><?= (int)$catalogReport['updated'] ?></b> · Buraxılan: <b><?= (int)$catalogReport['skipped'] ?></b> · Növbədə qalan: <b><?= (int)($catalogReport['remaining'] ?? 0) ?></b></div>
                        <?php if (!empty($catalogReport['errors'])): ?><ul style="font-size:12px;color:var(--red);margin:8px 0 0;padding-left:18px;"><?php foreach (array_slice($catalogReport['errors'],0,8) as $ce): ?><li><?= e($ce) ?></li><?php endforeach; ?></ul><?php endif; ?>
                    <?php endif; ?>
                </div>
                <form method="post" style="display:flex;flex-direction:column;gap:12px;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="form_action" value="test_scraper">
                    <div class="two-col">
                        <div>
                            <label class="lbl">Məhsul URL-i</label>
                            <input type="url" name="scrape_url" required placeholder="https://kontakt.az/...">
                        </div>
                        <div>
                            <label class="lbl">Tapılan qiyməti mövcud təklifə yaz (istəyə bağlı)</label>
                            <select name="save_offer_id">
                                <option value="0">— Yalnız test et, bazanı dəyişmə —</option>
                                <?php foreach ($allOffers as $of): ?>
                                    <option value="<?= (int)$of['id'] ?>">[<?= e($of['store_slug']) ?>] <?= e($of['sku']) ?> — <?= e(mb_substr($of['title'], 0, 42)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <label class="check-line">
                        <input type="checkbox" name="respect_robots" value="1" checked>
                        robots.txt qaydalarına əməl et
                    </label>
                    <div><button type="submit" class="btn btn-primary">URL-i test et</button></div>
                </form>
            </div>
            <?php $logs = $pdo->query('SELECT * FROM scraper_logs ORDER BY id DESC LIMIT 20')->fetchAll(); ?>
            <div class="card">
                <h2 style="margin:0 0 12px;font-size:16px;">Son skreyper jurnalları</h2>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Tarix</th><th>Mağaza</th><th>Status</th><th>Qiymət</th><th>Metod</th><th>Mesaj</th></tr></thead>
                        <tbody>
                            <?php if (empty($logs)): ?>
                                <tr><td colspan="6" style="color:var(--muted);">Hələ test aparılmayıb.</td></tr>
                            <?php else: foreach ($logs as $lg): ?>
                                <tr>
                                    <td class="num" style="font-size:12px;color:var(--muted);"><?= e($lg['created_at']) ?></td>
                                    <td><?= e($lg['store_slug']) ?></td>
                                    <td><span class="badge <?= $lg['status'] === 'ok' ? 'badge-green' : 'badge-red' ?>"><?= e($lg['status']) ?></span></td>
                                    <td class="num"><?= $lg['detected_price'] !== null ? money($lg['detected_price']) : '—' ?></td>
                                    <td><?= e($lg['method']) ?></td>
                                    <td style="font-size:12px;color:var(--muted);max-width:300px;"><?= e($lg['message']) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php elseif ($tab === 'products'): ?>
            <div class="two-col" style="margin-bottom:18px;">
                <div class="card">
                    <h2 style="margin:0 0 12px;font-size:17px;">Yeni məhsul əlavə et</h2>
                    <form method="post" style="display:flex;flex-direction:column;gap:10px;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="form_action" value="add_product">
                        <input type="text" name="title" required placeholder="Məhsul adı (məs. Samsung Galaxy S26 Ultra)">
                        <div class="two-col">
                            <input type="text" name="brand" placeholder="Brend (avtomatik də tapır)">
                            <select name="category_slug">
                                <option value="smartfonlar">Smartfonlar</option>
                                <option value="qulaqliqlar">Qulaqlıqlar</option>
                                <option value="powerbank-aksesuar">Powerbank & Aksesuar</option>
                                <option value="noutbuklar">Noutbuklar</option>
                                <option value="planset-saat">Planşet & Saat</option>
                                <option value="diger">Digər</option>
                            </select>
                        </div>
                        <div class="two-col">
                            <select name="store_slug">
                                <option value="kontakt">Kontakt Home</option>
                                <option value="irshad">İrşad</option>
                                <option value="bytelecom">Bytelecom</option>
                                <option value="soliton">Soliton</option>
                                <option value="bakuelectronics">Baku Electronics</option>
                            </select>
                            <input type="text" name="sku" placeholder="SKU (boş da ola bilər)">
                        </div>
                        <div class="two-col">
                            <input type="text" name="price" placeholder="Qiymət (AZN)">
                            <input type="text" name="old_price" placeholder="Köhnə qiymət (opsional)">
                        </div>
                        <input type="url" name="url" placeholder="Mağaza linki (opsional)">
                        <input type="url" name="image_url" placeholder="Şəkil URL (opsional)">
                        <button type="submit" class="btn btn-primary btn-sm">Əlavə et</button>
                    </form>
                </div>

                <div class="card">
                    <h2 style="margin:0 0 12px;font-size:17px;">Təklifi başqa məhsula bağla</h2>
                    <p style="margin:0 0 12px;font-size:13px;color:var(--muted);">İki fərqli mağazanın adları bir az fərqlidirsə, təklifi burada eyni məhsul kartına birləşdirə bilərsən.</p>
                    <form method="post" style="display:flex;flex-direction:column;gap:10px;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="form_action" value="link_offer">
                        <div>
                            <label class="lbl">Təklif (mağaza + SKU)</label>
                            <select name="offer_id" required>
                                <?php foreach ($allOffers as $of): ?>
                                    <option value="<?= (int)$of['id'] ?>">[<?= e($of['store_slug']) ?>] <?= e($of['sku']) ?> — <?= e(mb_substr($of['title'], 0, 38)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="lbl">Hansı məhsul kartına bağlansın?<?= $statTotalProducts > 1000 ? ' (son 1000 məhsul)' : '' ?></label>
                            <select name="target_product_id" required>
                                <?php foreach ($linkProducts as $pr): ?>
                                    <option value="<?= (int)$pr['id'] ?>">#<?= (int)$pr['id'] ?> — <?= e($pr['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">Bağla</button>
                    </form>
                </div>
            </div>

            <div class="card">
                <h2 style="margin:0 0 12px;font-size:17px;">Son 200 məhsul (cəmi <?= (int)$statTotalProducts ?>)</h2>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>ID</th><th>Məhsul</th><th>Kateqoriya</th><th>Təklif sayı</th><th>Ən ucuz</th><th>Sil</th></tr></thead>
                        <tbody>
                            <?php foreach ($allProducts as $pr): ?>
                                <tr>
                                    <td class="num">#<?= (int)$pr['id'] ?></td>
                                    <td>
                                        <a href="?page=product&id=<?= (int)$pr['id'] ?>" style="font-weight:600;"><?= e($pr['title']) ?></a>
                                        <?php if (!empty($pr['offers'])): ?>
                                            <div style="margin-top:4px;">
                                                <?php foreach ($pr['offers'] as $ofItem): ?>
                                                    <div class="admin-offer-chip">
                                                        <i class="store-dot" style="background:<?= e($ofItem['store_color']) ?>"></i>
                                                        <span><?= e($ofItem['store_name']) ?> · <strong class="num"><?= money($ofItem['price']) ?></strong></span>
                                                        <form method="post" onsubmit="return confirm('Bu təklif silinsin?');" style="display:inline;margin:0;">
                                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                            <input type="hidden" name="form_action" value="delete_offer">
                                                            <input type="hidden" name="offer_id" value="<?= (int)$ofItem['id'] ?>">
                                                            <button type="submit" class="btn btn-danger btn-xs" title="Təklifi sil (SKU: <?= e($ofItem['sku']) ?>)">×</button>
                                                        </form>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($pr['cat_name'] ?? '—') ?></td>
                                    <td class="num"><?= (int)$pr['store_count'] ?></td>
                                    <td class="num"><?= money($pr['min_price']) ?></td>
                                    <td>
                                        <form method="post" onsubmit="return confirm('Bu məhsul silinsin?');" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="form_action" value="delete_product">
                                            <input type="hidden" name="product_id" value="<?= (int)$pr['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-danger">Sil</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php elseif ($tab === 'alerts'):
            $alerts = $pdo->query(
                'SELECT a.*, p.title AS prod_title,
                        (SELECT MIN(price) FROM store_offers o WHERE o.product_id = a.product_id) AS curr_min
                 FROM price_alerts a
                 JOIN products p ON p.id = a.product_id
                 ORDER BY a.id DESC LIMIT 50'
            )->fetchAll();
            $logs = $pdo->query('SELECT * FROM scraper_logs ORDER BY id DESC LIMIT 30')->fetchAll();
        ?>
            <div class="card" style="margin-bottom:18px;">
                <h2 style="margin:0 0 12px;font-size:17px;">Qiymət alarmları (<?= count($alerts) ?>)</h2>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Məhsul</th><th>E-poçt</th><th>Hədəf qiymət</th><th>Cari ən ucuz</th><th>Vəziyyət</th></tr></thead>
                        <tbody>
                            <?php if (empty($alerts)): ?>
                                <tr><td colspan="5" style="color:var(--muted);">Hələ alarm yaradılmayıb.</td></tr>
                            <?php else: foreach ($alerts as $al):
                                $hit = ($al['curr_min'] !== null && (float)$al['curr_min'] <= (float)$al['target_price']);
                            ?>
                                <tr>
                                    <td><a href="?page=product&id=<?= (int)$al['product_id'] ?>"><?= e($al['prod_title']) ?></a></td>
                                    <td><?= e($al['email']) ?></td>
                                    <td class="num"><?= money($al['target_price']) ?></td>
                                    <td class="num"><?= money($al['curr_min']) ?></td>
                                    <td><?= $hit ? '<span class="badge badge-green">Hədəfə çatdı!</span>' : '<span class="badge badge-muted">Gözləyir</span>' ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card">
                <h2 style="margin:0 0 12px;font-size:17px;">Skreyper tarixçəsi</h2>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Tarix</th><th>URL</th><th>Status</th><th>Qiymət</th><th>Mesaj</th></tr></thead>
                        <tbody>
                            <?php if (empty($logs)): ?>
                                <tr><td colspan="5" style="color:var(--muted);">Boşdur.</td></tr>
                            <?php else: foreach ($logs as $lg): ?>
                                <tr>
                                    <td class="num" style="font-size:12px;color:var(--muted);"><?= e($lg['created_at']) ?></td>
                                    <td style="font-size:12px;max-width:240px;word-break:break-all;"><?= e($lg['url']) ?></td>
                                    <td><span class="badge <?= $lg['status'] === 'ok' ? 'badge-green' : 'badge-red' ?>"><?= e($lg['status']) ?></span></td>
                                    <td class="num"><?= $lg['detected_price'] !== null ? money($lg['detected_price']) : '—' ?></td>
                                    <td style="font-size:12px;color:var(--muted);"><?= e($lg['message']) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</main>

<footer>
    <div class="container" style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;">
        <span><strong>Qiymətİzi</strong> — Tək fayllı PHP 8 + MySQL (XAMPP) qiymət izləmə və müqayisə sistemi.</span>
        <span>Baza: <code><?= e(DB_NAME) ?></code> · Mağazalar: Kontakt · İrşad · Bytelecom · Soliton · Baku Electronics</span>
    </div>
</footer>
</body>
</html>
<?php ob_end_flush(); ?>
