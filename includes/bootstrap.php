<?php
/**
 * ส่วนกลางของระบบ: โหลด config, เชื่อมต่อฐานข้อมูล (PDO), session และ helper ต่างๆ
 */
declare(strict_types=1);

const ROOT_DIR   = __DIR__ . '/..';
const UPLOAD_DIR = ROOT_DIR . '/uploads';

const STOCK_PLUS  = ['IN', 'RETURN_GOOD', 'TRANSFER_IN'];
const STOCK_MINUS = ['OUT', 'DEFECT', 'RETURN_DEFECT', 'TRANSFER_OUT'];
const LOC_INNER   = 'คลังใน';
const LOC_OUTER   = 'คลังนอก';

/** คีย์ตั้งค่าที่เป็นความลับ — ส่งให้เฉพาะ admin */
const SECRET_SETTINGS = [
    'adminPassword', 'lineChannelAccessToken', 'lineChannelSecret', 'lineChatId', 'lineAdminId',
    'lineBotsList', 'telegramToken', 'telegramChatId', 'geminiApiKey',
];

function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = ROOT_DIR . '/config.php';
        if (!is_file($file)) $file = ROOT_DIR . '/config.sample.php';
        $cfg = require $file;
        date_default_timezone_set($cfg['timezone'] ?? 'Asia/Bangkok');
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config();
        $dsn = "mysql:host={$c['db_host']};port={$c['db_port']};dbname={$c['db_name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $c['db_user'], $c['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '+07:00'");
    }
    return $pdo;
}

/** รันคำสั่ง SQL แบบ prepared แล้วคืน statement */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function startSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_name('DRUGSTORESESS');
    session_start();
}

/* ─────────────── Settings ─────────────── */

function getAllSettings(): array
{
    $out = [];
    foreach (q('SELECT `key`,`value` FROM settings')->fetchAll() as $r) $out[$r['key']] = (string)$r['value'];
    return $out;
}

function getSetting(string $key, string $default = ''): string
{
    $v = q('SELECT `value` FROM settings WHERE `key`=?', [$key])->fetchColumn();
    return ($v === false || $v === null) ? $default : (string)$v;
}

function publicSettings(): array
{
    return array_diff_key(getAllSettings(), array_flip(SECRET_SETTINGS));
}

/** วันแจ้งเตือนใกล้หมดอายุ (ค่ามากสุดจาก notifyDays เช่น "7,14,30" → 30) */
function nearExpiryDays(): int
{
    $nums = array_filter(array_map('intval', explode(',', getSetting('notifyDays', '30'))));
    return $nums ? max($nums) : 30;
}

/* ─────────────── Stock helpers ─────────────── */

/** SQL expression จำนวนแบบมีเครื่องหมาย (+ รับเข้า / - จ่ายออก) */
function signedQtySql(string $alias = 't'): string
{
    $plus = "'" . implode("','", STOCK_PLUS) . "'";
    return "CASE WHEN {$alias}.type IN ({$plus}) THEN {$alias}.qty ELSE -{$alias}.qty END";
}

/** ยอดคงเหลือแยก Lot ของยา 1 ตัวในคลังที่ระบุ เรียงตามวันหมดอายุ (FEFO) */
function availableLots(int $medId, string $location, bool $forUpdate = false): array
{
    $sql = 'SELECT t.lot, t.exp_date, SUM(' . signedQtySql() . ') AS qty
            FROM transactions t WHERE t.medicine_id=? AND t.location=?
            GROUP BY t.lot, t.exp_date HAVING qty > 0
            ORDER BY (t.exp_date IS NULL), t.exp_date, t.lot';
    if ($forUpdate) {
        // ล็อกแถวยาไว้ ป้องกันการตัดสต๊อกซ้อนกันจากหลายเครื่อง
        q('SELECT id FROM medicines WHERE id=? FOR UPDATE', [$medId]);
    }
    return q($sql, [$medId, $location])->fetchAll();
}

/* ─────────────── Misc helpers ─────────────── */

function normDate($v): ?string
{
    $v = trim((string)$v);
    if ($v === '') return null;
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) {
        $y = (int)$m[1];
        if ($y > 2400) $y -= 543; // ปี พ.ศ. → ค.ศ.
        return sprintf('%04d-%02d-%02d', $y, $m[2], $m[3]);
    }
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m)) {
        $y = (int)$m[3];
        if ($y > 2400) $y -= 543;
        return sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]);
    }
    $ts = strtotime($v);
    return $ts ? date('Y-m-d', $ts) : null;
}

function baseUrl(): string
{
    $b = rtrim((string)(config()['base_url'] ?? ''), '/');
    if ($b !== '') return $b;
    $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir    = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/** HTTP request แบบง่ายด้วย cURL คืน [statusCode, body] */
function httpRequest(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => $timeout,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($res === false) return [0, $err];
    return [$code, (string)$res];
}

/* ─────────────── Notifications (LINE / Telegram) ─────────────── */

function linePush(string $to, string $text, string $token = ''): array
{
    $token = $token ?: getSetting('lineChannelAccessToken');
    if ($token === '' || $to === '') return ['ok' => false, 'error' => 'ยังไม่ได้ตั้งค่า Token หรือ Chat ID'];
    $chunks = mb_str_split($text, 4900);
    $messages = array_map(fn($c) => ['type' => 'text', 'text' => $c], array_slice($chunks, 0, 5));
    [$code, $body] = httpRequest('POST', 'https://api.line.me/v2/bot/message/push', [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token,
    ], json_encode(['to' => $to, 'messages' => $messages], JSON_UNESCAPED_UNICODE));
    if ($code === 200) return ['ok' => true];
    $msg = json_decode($body, true)['message'] ?? $body;
    return ['ok' => false, 'error' => "LINE ($code): $msg"];
}

function telegramSend(string $text): array
{
    $token = getSetting('telegramToken');
    $chat  = getSetting('telegramChatId');
    if ($token === '' || $chat === '') return ['ok' => false, 'error' => 'ยังไม่ได้ตั้งค่า Telegram'];
    [$code, $body] = httpRequest('POST', "https://api.telegram.org/bot{$token}/sendMessage",
        ['Content-Type: application/json'],
        json_encode(['chat_id' => $chat, 'text' => mb_substr($text, 0, 4000)], JSON_UNESCAPED_UNICODE));
    return $code === 200 ? ['ok' => true] : ['ok' => false, 'error' => "Telegram ($code): $body"];
}

/** ส่งข้อความไปทุกช่องทางที่เปิดใช้ คืนผลรวม */
function broadcast(string $text): array
{
    $results = [];
    $s = getAllSettings();
    if (($s['notifyGroupActive'] ?? 'TRUE') !== 'FALSE' && !empty($s['lineChatId'])) {
        $results['lineGroup'] = linePush($s['lineChatId'], $text);
    }
    if (($s['notifyAdminActive'] ?? 'TRUE') !== 'FALSE' && !empty($s['lineAdminId'])) {
        $results['lineAdmin'] = linePush($s['lineAdminId'], $text);
    }
    if (!empty($s['telegramToken']) && !empty($s['telegramChatId'])) {
        $results['telegram'] = telegramSend($text);
    }
    if (!$results) return ['ok' => false, 'error' => 'ยังไม่ได้ตั้งค่าช่องทางแจ้งเตือน (LINE/Telegram)'];
    $errors = array_filter(array_map(fn($r) => $r['ok'] ? null : $r['error'], $results));
    return $errors ? ['ok' => false, 'error' => implode(' | ', $errors), 'results' => $results]
                   : ['ok' => true, 'results' => $results];
}

/** สร้างข้อความสรุปยาใกล้หมดอายุ + ใกล้หมดสต๊อก */
function buildDailySummary(): string
{
    $days = nearExpiryDays();
    $rows = q('SELECT m.name_th, t.lot, t.exp_date, t.location, SUM(' . signedQtySql() . ') qty
               FROM transactions t JOIN medicines m ON m.id=t.medicine_id
               WHERE t.exp_date IS NOT NULL AND t.exp_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
               GROUP BY t.medicine_id, t.location, t.lot, t.exp_date HAVING qty > 0
               ORDER BY t.exp_date', [$days])->fetchAll();
    $low = q('SELECT m.name_th, m.unit, m.min_stock, COALESCE(SUM(' . signedQtySql() . '),0) stock
              FROM medicines m LEFT JOIN transactions t ON t.medicine_id=m.id
              GROUP BY m.id HAVING m.min_stock > 0 AND stock <= m.min_stock
              ORDER BY m.name_th')->fetchAll();

    $store = getSetting('storeName', 'คลังยา รพ.สต.');
    $lines = ["📋 สรุปคลังยา {$store}", '🗓 ' . date('d/m/') . (date('Y') + 543), ''];
    $lines[] = "⏰ ยาใกล้หมดอายุ (ภายใน {$days} วัน): " . count($rows) . ' รายการ';
    foreach (array_slice($rows, 0, 30) as $r) {
        $left = (int)floor((strtotime($r['exp_date']) - strtotime('today')) / 86400);
        $tag  = $left < 0 ? '❌ หมดอายุแล้ว' : "เหลือ {$left} วัน";
        $lines[] = "• {$r['name_th']} Lot {$r['lot']} ({$r['location']}) {$r['qty']} — {$tag}";
    }
    $lines[] = '';
    $lines[] = '📉 ยาใกล้หมดสต๊อก: ' . count($low) . ' รายการ';
    foreach (array_slice($low, 0, 30) as $r) {
        $lines[] = "• {$r['name_th']} คงเหลือ {$r['stock']} {$r['unit']} (ขั้นต่ำ {$r['min_stock']})";
    }
    return implode("\n", $lines);
}
