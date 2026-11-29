<?php
/**
 * DrugStock v.3 — การเชื่อมต่อฐานข้อมูลและค่าตั้งพื้นฐาน
 */
declare(strict_types=1);

const DS_ROOT = __DIR__ . '/..';

function ds_config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $defaults = [
        'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_name' => 'drugstock',
        'db_user' => 'drugstock', 'db_pass' => '',
        'base_url' => '',                       // เว้นว่าง = เดาจาก request (เช่น http://drugstock:8080)
        'data_dir' => DS_ROOT . '/data',        // uploads / reports / backup
        'timezone' => 'Asia/Bangkok',
        'session_hours' => 12,
    ];
    $file = getenv('DRUGSTOCK_CONFIG') ?: DS_ROOT . '/config.php';
    $cfg = is_file($file) ? array_merge($defaults, (array)require $file) : $defaults;
    foreach (['db_host', 'db_port', 'db_name', 'db_user', 'db_pass', 'base_url'] as $k) {
        $env = getenv('DS_' . strtoupper($k));
        if ($env !== false) $cfg[$k] = $env;
    }
    date_default_timezone_set($cfg['timezone']);
    return $cfg;
}

function ds_db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = ds_config();
    $pdo = new PDO("mysql:host={$c['db_host']};port={$c['db_port']};dbname={$c['db_name']};charset=utf8mb4",
        $c['db_user'], $c['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    $pdo->exec("SET time_zone = '+00:00'");   // DATETIME เก็บเป็น UTC เหมือน timestamptz เดิม
    return $pdo;
}

function ds_q(string $sql, array $params = []): PDOStatement
{
    $st = ds_db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/** รันคำสั่งใน DB transaction (ซ้อนได้: ชั้นในไม่เปิดใหม่) */
function ds_tx(callable $fn)
{
    $pdo = ds_db();
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
