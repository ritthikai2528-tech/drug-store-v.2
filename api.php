<?php
/**
 * API หลักของระบบคลังยา (แทน google.script.run ของ Google Apps Script)
 *
 * เรียกด้วย  POST api.php   Content-Type: application/json
 *            body: {"fn": "<ชื่อฟังก์ชัน>", "args": [...]}
 * ตอบกลับเป็น JSON รูปแบบเดิมที่หน้าเว็บใช้อยู่ เช่น {"ok":true,"data":[...]}
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

class ApiError extends RuntimeException
{
    public function __construct(string $message, public array $extra = [])
    {
        parent::__construct($message);
    }
}

/* ─────────────── Auth ─────────────── */

function currentUser(): ?array
{
    static $cache = false;
    if ($cache !== false) return $cache;
    $id = $_SESSION['uid'] ?? null;
    if (!$id) return $cache = null;
    $u = q('SELECT * FROM users WHERE id=? AND active=1', [$id])->fetch();
    return $cache = ($u ?: null);
}

function requireLogin(): array
{
    $u = currentUser();
    if (!$u) throw new ApiError('กรุณาเข้าสู่ระบบใหม่', ['authRequired' => true]);
    return $u;
}

function requireAdmin(): array
{
    $u = requireLogin();
    if ($u['role'] !== 'admin') throw new ApiError('เฉพาะผู้ดูแลระบบเท่านั้น');
    return $u;
}

/* ─────────────── Row mappers (DB → รูปแบบที่หน้าเว็บใช้) ─────────────── */

function userOut(array $u): array
{
    return [
        'id' => (string)$u['id'], 'username' => $u['username'], 'name' => $u['name'],
        'role' => $u['role'], 'phone' => $u['phone'], 'email' => $u['email'],
        'imageUrl' => $u['image_url'], 'active' => (bool)$u['active'],
    ];
}

function medicineOut(array $m): array
{
    $inner = (int)($m['stock_inner'] ?? 0);
    $outer = (int)($m['stock_outer'] ?? 0);
    return [
        'id' => (string)$m['id'], 'code13' => $m['code13'], 'nameTH' => $m['name_th'], 'nameEN' => $m['name_en'],
        'category' => $m['category'], 'unit' => $m['unit'], 'price' => (float)$m['price'],
        'unitPerBox' => (int)$m['unit_per_box'], 'minStock' => (int)$m['min_stock'],
        'description' => (string)$m['description'], 'imageUrl1' => $m['image_url1'], 'imageUrl2' => $m['image_url2'],
        'stockInner' => $inner, 'stockOuter' => $outer, 'stock' => $inner + $outer,
    ];
}

function txOut(array $t): array
{
    return [
        'id' => (string)$t['id'], 'type' => $t['type'], 'medicineId' => (string)$t['medicine_id'],
        'nameTH' => $t['name_th'] ?? '', 'unit' => $t['unit'] ?? '', 'location' => $t['location'],
        'lot' => $t['lot'], 'expDate' => (string)$t['exp_date'], 'qty' => (int)$t['qty'],
        'price' => (float)$t['price'], 'totalPrice' => round((float)$t['price'] * (int)$t['qty'], 2),
        'date' => $t['tx_date'], 'note' => $t['note'], 'requestBy' => $t['request_by'],
        'receivedBy' => $t['received_by'], 'defectType' => $t['defect_type'], 'imageUrl' => $t['image_url'],
        'pairId' => $t['pair_id'] ? (string)$t['pair_id'] : '',
    ];
}

function medicinesWithStock(?int $id = null): array
{
    $s = signedQtySql();
    $sql = "SELECT m.*,
              COALESCE(SUM(CASE WHEN t.location='" . LOC_INNER . "' THEN $s END),0) stock_inner,
              COALESCE(SUM(CASE WHEN t.location<>'" . LOC_INNER . "' THEN $s END),0) stock_outer
            FROM medicines m LEFT JOIN transactions t ON t.medicine_id=m.id"
         . ($id ? ' WHERE m.id=?' : '')
         . ' GROUP BY m.id ORDER BY m.category, m.name_th';
    return q($sql, $id ? [$id] : [])->fetchAll();
}

/* ─────────────── Session / Login ─────────────── */

function fn_session(): array
{
    $u = currentUser();
    return ['ok' => true, 'loggedIn' => (bool)$u, 'user' => $u ? userOut($u) : null, 'settings' => publicSettings()];
}

function fn_login($username = '', $password = ''): array
{
    $username = trim((string)$username);
    // หน่วงเวลาเล็กน้อยต่อครั้งที่ผิด ลดการเดารหัสผ่าน
    $fails = $_SESSION['login_fails'] ?? 0;
    if ($fails >= 5) usleep(min($fails, 20) * 200000);

    $u = q('SELECT * FROM users WHERE username=?', [$username])->fetch();
    if (!$u || !password_verify((string)$password, $u['password_hash'])) {
        $_SESSION['login_fails'] = $fails + 1;
        return ['ok' => false, 'message' => 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง'];
    }
    if (!$u['active']) return ['ok' => false, 'message' => 'บัญชีนี้ถูกระงับการใช้งาน'];
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash=? WHERE id=?', [password_hash((string)$password, PASSWORD_DEFAULT), $u['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['login_fails'] = 0;
    return ['ok' => true, 'user' => userOut($u), 'settings' => publicSettings()];
}

function fn_logout(): array
{
    $_SESSION = [];
    session_destroy();
    return ['ok' => true];
}

/* ─────────────── Medicines ─────────────── */

function fn_getMedicines(): array
{
    requireLogin();
    return ['ok' => true, 'data' => array_map('medicineOut', medicinesWithStock())];
}

function medicineParams(array $d): array
{
    $name = trim((string)($d['nameTH'] ?? ''));
    if ($name === '') throw new ApiError('กรุณาใส่ชื่อยา');
    return [
        trim((string)($d['code13'] ?? '')), $name, trim((string)($d['nameEN'] ?? '')),
        trim((string)($d['category'] ?? 'ยา')) ?: 'ยา', trim((string)($d['unit'] ?? '')),
        (float)($d['price'] ?? 0), max(1, (int)($d['unitPerBox'] ?? 1)), (int)($d['minStock'] ?? 0),
        (string)($d['description'] ?? ''), (string)($d['imageUrl1'] ?? ''), (string)($d['imageUrl2'] ?? ''),
    ];
}

function checkDuplicateMedicine(string $code13, string $name, int $exceptId = 0): void
{
    $dup = q('SELECT name_th FROM medicines WHERE id<>? AND ((code13<>"" AND code13=?) OR name_th=?) LIMIT 1',
        [$exceptId, $code13, $name])->fetchColumn();
    if ($dup !== false) {
        throw new ApiError("มีรายการยานี้อยู่แล้ว: {$dup}", ['duplicate' => true]);
    }
}

function fn_addMedicine($d = []): array
{
    requireLogin();
    $p = medicineParams((array)$d);
    checkDuplicateMedicine($p[0], $p[1]);
    q('INSERT INTO medicines (code13,name_th,name_en,category,unit,price,unit_per_box,min_stock,description,image_url1,image_url2)
       VALUES (?,?,?,?,?,?,?,?,?,?,?)', $p);
    return ['ok' => true, 'id' => (string)db()->lastInsertId()];
}

function fn_updateMedicine($d = []): array
{
    requireLogin();
    $d = (array)$d;
    $id = (int)($d['id'] ?? 0);
    $p = medicineParams($d);
    checkDuplicateMedicine($p[0], $p[1], $id);
    $p[] = $id;
    q('UPDATE medicines SET code13=?,name_th=?,name_en=?,category=?,unit=?,price=?,unit_per_box=?,min_stock=?,
       description=?,image_url1=?,image_url2=? WHERE id=?', $p);
    return ['ok' => true];
}

function fn_deleteMedicine($id = 0): array
{
    requireAdmin();
    q('DELETE FROM medicines WHERE id=?', [(int)$id]); // ประวัติธุรกรรมถูกลบตาม (ON DELETE CASCADE)
    return ['ok' => true];
}

/* ─────────────── Transactions ─────────────── */

const TX_SELECT = 'SELECT t.*, m.name_th, m.unit FROM transactions t JOIN medicines m ON m.id=t.medicine_id';

function fn_getTransactions($filters = []): array
{
    requireLogin();
    $f = (array)$filters;
    $where = [];
    $p = [];
    if (!empty($f['dateFrom'])) { $where[] = 't.tx_date >= ?'; $p[] = clampDate((string)$f['dateFrom']); }
    if (!empty($f['dateTo']))   { $where[] = 't.tx_date <= ?'; $p[] = clampDate((string)$f['dateTo']); }
    if (!empty($f['type']))     { $where[] = 't.type = ?';     $p[] = (string)$f['type']; }
    if (!empty($f['medicineId'])) { $where[] = 't.medicine_id = ?'; $p[] = (int)$f['medicineId']; }
    $sql = TX_SELECT . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY t.tx_date DESC, t.id DESC';
    return ['ok' => true, 'data' => array_map('txOut', q($sql, $p)->fetchAll())];
}

/** "2026-02-31" → "2026-02-28" (หน้าเว็บส่งวันที่ 31 มาเสมอ) */
function clampDate(string $v): string
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
        $last = (int)date('t', mktime(0, 0, 0, (int)$m[2], 1, (int)$m[1]));
        return sprintf('%04d-%02d-%02d', $m[1], $m[2], min((int)$m[3], $last));
    }
    return normDate($v) ?? date('Y-m-d');
}

function isAutoLot(string $lot): bool
{
    return $lot === '' || stripos($lot, 'auto') !== false || str_contains($lot, 'อัตโนมัติ');
}

/** ยอดคงเหลือของ Lot หนึ่งในคลังหนึ่ง */
function lotBalance(int $medId, string $loc, string $lot, ?string $exp): int
{
    return (int)q('SELECT COALESCE(SUM(' . signedQtySql() . '),0) FROM transactions t
                   WHERE medicine_id=? AND location=? AND lot=? AND exp_date <=> ?', [$medId, $loc, $lot, $exp])->fetchColumn();
}

function insertTx(array $r): int
{
    q('INSERT INTO transactions (type,medicine_id,location,lot,exp_date,qty,price,tx_date,note,request_by,received_by,
         defect_type,image_url,pair_id,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
        $r['type'], $r['medicine_id'], $r['location'], $r['lot'], $r['exp_date'], $r['qty'], $r['price'],
        $r['tx_date'], $r['note'], $r['request_by'], $r['received_by'], $r['defect_type'], $r['image_url'],
        $r['pair_id'] ?? null, $r['created_by'] ?? null,
    ]);
    return (int)db()->lastInsertId();
}

/** แปลงข้อมูลจากฟอร์ม → แถวฐานข้อมูล พร้อมตรวจความถูกต้อง */
function txRow(array $d, array $user): array
{
    $type = strtoupper(trim((string)($d['type'] ?? '')));
    $valid = ['IN', 'OUT', 'RETURN_GOOD', 'RETURN_DEFECT', 'DEFECT'];
    if (!in_array($type, $valid, true)) throw new ApiError('ประเภทรายการไม่ถูกต้อง');

    $medId = (int)($d['medicineId'] ?? 0);
    $med = $medId ? q('SELECT * FROM medicines WHERE id=?', [$medId])->fetch() : null;
    if (!$med) {
        // นำเข้าจาก OCR/CSV: ลองจับคู่ด้วยรหัส 13 หลักหรือชื่อยา
        $code = trim((string)($d['code13'] ?? ''));
        $name = trim((string)($d['nameTH'] ?? ''));
        $med = q('SELECT * FROM medicines WHERE (code13<>"" AND code13=?) OR name_th=? LIMIT 1', [$code, $name])->fetch();
        if (!$med) throw new ApiError('ไม่พบรายการยา' . ($name !== '' ? ": $name" : ''));
        $medId = (int)$med['id'];
    }
    $qty = (int)round((float)($d['qty'] ?? 0));
    if ($qty <= 0) throw new ApiError('จำนวนต้องมากกว่า 0');

    $loc = trim((string)($d['location'] ?? $d['warehouse'] ?? '')) ?: LOC_INNER;
    $price = ($d['price'] ?? '') === '' ? (float)$med['price'] : (float)$d['price'];
    $note = trim((string)($d['note'] ?? ''));
    $defect = trim((string)($d['defectType'] ?? ''));

    return [
        'type' => $type, 'medicine_id' => $medId, 'location' => $loc,
        'lot' => trim((string)($d['lot'] ?? '')), 'exp_date' => normDate($d['expDate'] ?? ''),
        'qty' => $qty, 'price' => $price, 'tx_date' => normDate($d['date'] ?? '') ?? date('Y-m-d'),
        'note' => $note, 'request_by' => trim((string)($d['requestBy'] ?? '')),
        'received_by' => trim((string)($d['receivedBy'] ?? '')), 'defect_type' => $defect,
        'image_url' => (string)($d['imageUrl'] ?? ''), 'created_by' => (int)$user['id'],
        '_name' => $med['name_th'], '_unit' => $med['unit'],
    ];
}

/**
 * บันทึกรายการ 1 รายการ (อยู่ภายใน DB transaction ของผู้เรียก)
 * รายการตัดสต๊อกที่ไม่ระบุ Lot จะตัดแบบ FEFO และอาจแตกเป็นหลายแถว
 */
function addTxInternal(array $r, bool $force): array
{
    if (!$force) {
        $dup = q('SELECT id FROM transactions WHERE type=? AND medicine_id=? AND location=? AND lot=? AND qty=? AND tx_date=? LIMIT 1',
            [$r['type'], $r['medicine_id'], $r['location'], isAutoLot($r['lot']) ? '' : $r['lot'], $r['qty'], $r['tx_date']])->fetchColumn();
        if ($dup !== false) {
            throw new ApiError("พบรายการ {$r['_name']} จำนวน {$r['qty']} วันที่ {$r['tx_date']} บันทึกไว้แล้ว", ['duplicate' => true]);
        }
    }

    if (in_array($r['type'], STOCK_PLUS, true)) {
        if (isAutoLot($r['lot'])) $r['lot'] = '';
        return [insertTx($r)];
    }

    // ── รายการตัดสต๊อก ──
    $lots = availableLots($r['medicine_id'], $r['location'], true);
    $total = array_sum(array_column($lots, 'qty'));

    if (!isAutoLot($r['lot'])) {
        $bal = 0;
        foreach ($lots as $l) {
            if ($l['lot'] === $r['lot'] && ($r['exp_date'] === null || $l['exp_date'] === $r['exp_date'])) {
                $bal += (int)$l['qty'];
                $r['exp_date'] ??= $l['exp_date'];
            }
        }
        if ($bal < $r['qty']) {
            throw new ApiError("สต๊อก {$r['_name']} Lot {$r['lot']} ใน{$r['location']} มีไม่พอ (คงเหลือ {$bal})");
        }
        return [insertTx($r)];
    }

    if ($total < $r['qty']) {
        throw new ApiError("สต๊อก {$r['_name']} ใน{$r['location']} มีไม่พอ (คงเหลือ {$total} {$r['_unit']})");
    }
    $ids = [];
    $need = $r['qty'];
    foreach ($lots as $l) {
        if ($need <= 0) break;
        $take = min($need, (int)$l['qty']);
        $ids[] = insertTx(array_merge($r, ['lot' => $l['lot'], 'exp_date' => $l['exp_date'], 'qty' => $take]));
        $need -= $take;
    }
    return $ids;
}

function inTransaction(callable $fn)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $res = $fn();
        $pdo->commit();
        return $res;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fn_addTransaction($d = []): array
{
    $u = requireLogin();
    $d = (array)$d;
    $r = txRow($d, $u);
    $ids = inTransaction(fn() => addTxInternal($r, !empty($d['forceInsert'])));
    return ['ok' => true, 'ids' => array_map('strval', $ids),
            'message' => count($ids) > 1 ? 'ตัดสต๊อกแบบ FEFO ' . count($ids) . ' Lot' : 'บันทึกสำเร็จ'];
}

function fn_addTransactionBatch($items = []): array
{
    $u = requireLogin();
    $ok = 0;
    $errors = [];
    foreach ((array)$items as $i => $d) {
        try {
            $r = txRow((array)$d, $u);
            inTransaction(fn() => addTxInternal($r, true));
            $ok++;
        } catch (ApiError $e) {
            $errors[] = 'แถว ' . ($i + 1) . ': ' . $e->getMessage();
        }
    }
    return ['ok' => !$errors, 'successCount' => $ok, 'failCount' => count($errors), 'errors' => $errors,
            'message' => $errors ? implode("\n", array_slice($errors, 0, 5)) : "บันทึก {$ok} รายการ"];
}

/** ตรวจว่า Lot ที่ได้รับผลกระทบไม่ติดลบ ถ้าติดลบให้ยกเลิก */
function assertLotsNonNegative(array $keys): void
{
    foreach ($keys as $k) {
        $bal = lotBalance((int)$k['medicine_id'], $k['location'], $k['lot'], $k['exp_date']);
        if ($bal < 0) {
            $name = q('SELECT name_th FROM medicines WHERE id=?', [$k['medicine_id']])->fetchColumn();
            throw new ApiError("ทำรายการไม่ได้: {$name} Lot " . ($k['lot'] ?: '-') . " ใน{$k['location']} จะติดลบ ({$bal}) "
                . 'เนื่องจากมีการเบิกจ่ายจาก Lot นี้ไปแล้ว');
        }
    }
}

function fn_updateTransaction($d = []): array
{
    $u = requireLogin();
    $d = (array)$d;
    $id = (int)($d['id'] ?? 0);
    $old = q('SELECT * FROM transactions WHERE id=?', [$id])->fetch();
    if (!$old) throw new ApiError('ไม่พบรายการ');
    if ($old['pair_id']) throw new ApiError('รายการย้ายคลังแก้ไขไม่ได้ กรุณาลบแล้วทำรายการย้ายใหม่');

    $r = txRow($d, $u);
    if (isAutoLot($r['lot'])) $r['lot'] = $old['lot'];
    if ($r['exp_date'] === null && $r['lot'] === $old['lot']) $r['exp_date'] = $old['exp_date'];

    inTransaction(function () use ($r, $id, $old) {
        q('SELECT id FROM medicines WHERE id IN (?,?) FOR UPDATE', [$old['medicine_id'], $r['medicine_id']]);
        q('UPDATE transactions SET type=?,medicine_id=?,location=?,lot=?,exp_date=?,qty=?,price=?,tx_date=?,note=?,
             request_by=?,received_by=?,defect_type=?,image_url=IF(?="",image_url,?) WHERE id=?', [
            $r['type'], $r['medicine_id'], $r['location'], $r['lot'], $r['exp_date'], $r['qty'], $r['price'],
            $r['tx_date'], $r['note'], $r['request_by'], $r['received_by'], $r['defect_type'],
            $r['image_url'], $r['image_url'], $id,
        ]);
        assertLotsNonNegative([$old, $r]);
    });
    return ['ok' => true];
}

function deleteTxIds(array $ids): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = q("SELECT * FROM transactions WHERE id IN ($in) OR pair_id IN ($in)", array_merge($ids, $ids))->fetchAll();
    if (!$rows) return 0;
    $all = array_column($rows, 'id');
    $in2 = implode(',', array_fill(0, count($all), '?'));
    q("DELETE FROM transactions WHERE id IN ($in2)", $all);
    assertLotsNonNegative($rows);
    return count($ids);
}

function fn_deleteTransaction($id = 0): array
{
    requireLogin();
    inTransaction(fn() => deleteTxIds([$id]));
    return ['ok' => true];
}

function fn_deleteTransactionBatch($ids = []): array
{
    requireLogin();
    $n = inTransaction(fn() => deleteTxIds((array)$ids));
    return ['ok' => true, 'deleted' => $n];
}

/** ย้ายยาจากคลังใน → คลังนอก ตัดแบบ FEFO และคง Lot/วันหมดอายุเดิม */
function fn_moveStockToOuter($d = []): array
{
    $u = requireLogin();
    $d = (array)$d;
    $medId = (int)($d['medicineId'] ?? 0);
    $qty = (int)($d['qty'] ?? 0);
    $med = q('SELECT * FROM medicines WHERE id=?', [$medId])->fetch();
    if (!$med || $qty <= 0) throw new ApiError('กรุณาเลือกยาและระบุจำนวน');

    $moved = inTransaction(function () use ($med, $medId, $qty, $d, $u) {
        $lots = availableLots($medId, LOC_INNER, true);
        $total = array_sum(array_column($lots, 'qty'));
        if ($total < $qty) throw new ApiError("สต๊อก {$med['name_th']} ในคลังในมีไม่พอ (คงเหลือ {$total})");
        $need = $qty;
        $count = 0;
        foreach ($lots as $l) {
            if ($need <= 0) break;
            $take = min($need, (int)$l['qty']);
            $base = [
                'medicine_id' => $medId, 'lot' => $l['lot'], 'exp_date' => $l['exp_date'], 'qty' => $take,
                'price' => (float)$med['price'], 'tx_date' => date('Y-m-d'),
                'note' => trim('ย้ายคลังใน → คลังนอก ' . ($d['note'] ?? '')),
                'request_by' => (string)($d['requestBy'] ?? $u['name']), 'received_by' => '',
                'defect_type' => '', 'image_url' => '', 'created_by' => (int)$u['id'],
            ];
            $outId = insertTx($base + ['type' => 'TRANSFER_OUT', 'location' => LOC_INNER]);
            $inId  = insertTx($base + ['type' => 'TRANSFER_IN', 'location' => LOC_OUTER, 'pair_id' => $outId]);
            q('UPDATE transactions SET pair_id=? WHERE id=?', [$inId, $outId]);
            $need -= $take;
            $count++;
        }
        return $count;
    });
    return ['ok' => true, 'message' => "ย้ายยาสำเร็จ ({$moved} Lot)"];
}

/* ─────────────── Dashboard / Reports ─────────────── */

function fn_getDashboardData(): array
{
    requireLogin();
    $meds = array_map('medicineOut', medicinesWithStock());
    $days = nearExpiryDays();

    $near = q('SELECT t.medicine_id, m.name_th, t.lot, t.exp_date, t.location, SUM(' . signedQtySql() . ') qty
               FROM transactions t JOIN medicines m ON m.id=t.medicine_id
               WHERE t.exp_date IS NOT NULL AND t.exp_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
               GROUP BY t.medicine_id, m.name_th, t.location, t.lot, t.exp_date HAVING qty > 0
               ORDER BY t.exp_date', [$days])->fetchAll();
    $nearExpiry = array_map(fn($r) => [
        'medicineId' => (string)$r['medicine_id'], 'nameTH' => $r['name_th'], 'lot' => $r['lot'],
        'expDate' => $r['exp_date'], 'location' => $r['location'], 'qty' => (int)$r['qty'],
    ], $near);

    $lowStock = array_values(array_filter($meds, fn($m) => $m['minStock'] > 0 && $m['stock'] <= $m['minStock']));

    $catStock = [];
    foreach ($meds as $m) $catStock[$m['category']] = ($catStock[$m['category']] ?? 0) + $m['stock'];

    $monthly = [];
    for ($i = 5; $i >= 0; $i--) $monthly[date('Y-m', strtotime("first day of -$i month"))] = ['in' => 0, 'out' => 0];
    $from = array_key_first($monthly) . '-01';
    foreach (q("SELECT DATE_FORMAT(tx_date,'%Y-%m') ym, type, SUM(qty) s FROM transactions
                WHERE tx_date >= ? AND type IN ('IN','OUT') GROUP BY ym, type", [$from])->fetchAll() as $r) {
        if (isset($monthly[$r['ym']])) $monthly[$r['ym']][$r['type'] === 'IN' ? 'in' : 'out'] = (int)$r['s'];
    }
    $thisMonth = $monthly[date('Y-m')];

    return ['ok' => true, 'data' => [
        'totalSKU' => count($meds), 'nearExpiryCount' => count($nearExpiry), 'lowStockCount' => count($lowStock),
        'nearExpiry' => $nearExpiry, 'lowStock' => $lowStock, 'catStock' => $catStock, 'monthly' => $monthly,
        'thisMonthIn' => $thisMonth['in'], 'thisMonthOut' => $thisMonth['out'], 'nearExpiryDays' => $days,
    ]];
}

function fn_getMonthlyReport($year = 0, $month = 0): array
{
    requireLogin();
    $y = (int)$year ?: (int)date('Y');
    $mo = (int)$month ?: (int)date('n');
    $from = sprintf('%04d-%02d-01', $y, $mo);
    $to = date('Y-m-t', strtotime($from));
    $s = signedQtySql();
    $rows = q("SELECT m.*,
          COALESCE(SUM(CASE WHEN t.tx_date BETWEEN :f1 AND :t1 AND t.type='IN' THEN t.qty END),0) in_qty,
          COALESCE(SUM(CASE WHEN t.tx_date BETWEEN :f2 AND :t2 AND t.type='OUT' THEN t.qty END),0) out_qty,
          COALESCE(SUM(CASE WHEN t.tx_date BETWEEN :f3 AND :t3 AND t.type IN ('RETURN_GOOD','RETURN_DEFECT') THEN t.qty END),0) ret_qty,
          COALESCE(SUM(CASE WHEN t.tx_date BETWEEN :f4 AND :t4 AND t.type='DEFECT' THEN t.qty END),0) def_qty,
          COALESCE(SUM(CASE WHEN t.tx_date BETWEEN :f5 AND :t5 AND t.type='IN' THEN t.qty*t.price END),0) in_value,
          COALESCE(SUM(CASE WHEN t.tx_date BETWEEN :f6 AND :t6 AND t.type='OUT' THEN t.qty*t.price END),0) out_value,
          COALESCE(SUM(CASE WHEN t.tx_date <= :t7 THEN $s END),0) stock_end
        FROM medicines m LEFT JOIN transactions t ON t.medicine_id=m.id
        GROUP BY m.id ORDER BY m.category, m.name_th",
        ['f1' => $from, 't1' => $to, 'f2' => $from, 't2' => $to, 'f3' => $from, 't3' => $to,
         'f4' => $from, 't4' => $to, 'f5' => $from, 't5' => $to, 'f6' => $from, 't6' => $to, 't7' => $to])->fetchAll();
    $data = array_map(fn($r) => [
        'id' => (string)$r['id'], 'code13' => $r['code13'], 'nameTH' => $r['name_th'], 'category' => $r['category'],
        'unit' => $r['unit'], 'price' => (float)$r['price'],
        'inQty' => (int)$r['in_qty'], 'outQty' => (int)$r['out_qty'], 'retQty' => (int)$r['ret_qty'],
        'defQty' => (int)$r['def_qty'], 'stock' => (int)$r['stock_end'],
        'inValue' => round((float)$r['in_value'], 2), 'outValue' => round((float)$r['out_value'], 2),
    ], $rows);
    return ['ok' => true, 'data' => $data, 'period' => ['from' => $from, 'to' => $to]];
}

/** คำนวณเบิกเดือนหน้า: เฉลี่ยจ่ายออก 3 เดือนที่ผ่านมา × 2 เดือน − คงเหลือ */
function fn_getForecast(): array
{
    requireLogin();
    $from = date('Y-m-01', strtotime('first day of -3 month'));
    $to = date('Y-m-t', strtotime('last day of -1 month'));
    $out = [];
    foreach (q("SELECT medicine_id, SUM(qty) s FROM transactions WHERE type='OUT' AND tx_date BETWEEN ? AND ? GROUP BY medicine_id",
        [$from, $to])->fetchAll() as $r) $out[$r['medicine_id']] = (int)$r['s'];

    $data = [];
    foreach (medicinesWithStock() as $row) {
        $m = medicineOut($row);
        $avg = round(($out[$row['id']] ?? 0) / 3, 1);
        $target = (int)ceil($avg * 2);
        $toOrder = max(0, $target - $m['stock']);
        // อย่างน้อยต้องเบิกให้ถึงจุดสั่งซื้อขั้นต่ำ
        if ($m['minStock'] > $m['stock']) $toOrder = max($toOrder, $m['minStock'] - $m['stock']);
        if ($toOrder <= 0) continue;
        $data[] = $m + [
            'avgOut' => $avg, 'target2months' => $target, 'toOrder' => $toOrder,
            'boxes' => (int)ceil($toOrder / max(1, $m['unitPerBox'])),
        ];
    }
    return ['ok' => true, 'data' => $data, 'period' => ['from' => $from, 'to' => $to]];
}

/* ─────────────── Reset stock ─────────────── */

function fn_getCurrentStockForReset(): array
{
    requireAdmin();
    $rows = q('SELECT t.medicine_id, m.name_th, m.unit, t.location, t.lot, t.exp_date, SUM(' . signedQtySql() . ') qty
               FROM transactions t JOIN medicines m ON m.id=t.medicine_id
               GROUP BY t.medicine_id, m.name_th, m.unit, t.location, t.lot, t.exp_date HAVING qty > 0
               ORDER BY m.name_th, t.location, t.exp_date')->fetchAll();
    return ['ok' => true, 'data' => array_map(fn($r) => [
        'medicineId' => (string)$r['medicine_id'], 'nameTH' => $r['name_th'], 'unit' => $r['unit'],
        'location' => $r['location'], 'lot' => $r['lot'], 'expDate' => (string)$r['exp_date'], 'qty' => (int)$r['qty'],
    ], $rows)];
}

function verifyAdminPassword(string $pass, array $user): bool
{
    $hash = getSetting('adminPassword');
    if ($hash !== '' && password_verify($pass, $hash)) return true;
    return password_verify($pass, $user['password_hash']);
}

function fn_resetStock($pass = '', $date = '', $items = []): array
{
    $u = requireAdmin();
    if (!verifyAdminPassword((string)$pass, $u)) throw new ApiError('รหัสผ่าน Admin ไม่ถูกต้อง');
    $date = normDate($date) ?? date('Y-m-d');
    $n = inTransaction(function () use ($items, $date, $u) {
        db()->exec('DELETE FROM transactions');
        $n = 0;
        foreach ((array)$items as $it) {
            $it = (array)$it;
            $qty = (int)($it['qty'] ?? 0);
            $med = q('SELECT * FROM medicines WHERE id=?', [(int)($it['medicineId'] ?? 0)])->fetch();
            if (!$med || $qty <= 0) continue;
            insertTx([
                'type' => 'IN', 'medicine_id' => (int)$med['id'], 'location' => trim((string)($it['location'] ?? '')) ?: LOC_INNER,
                'lot' => trim((string)($it['lot'] ?? '')), 'exp_date' => normDate($it['expDate'] ?? ''), 'qty' => $qty,
                'price' => (float)$med['price'], 'tx_date' => $date, 'note' => 'ยอดยกมา (รีเซ็ตสต๊อก)',
                'request_by' => '', 'received_by' => $u['name'], 'defect_type' => '', 'image_url' => '',
                'created_by' => (int)$u['id'],
            ]);
            $n++;
        }
        return $n;
    });
    return ['ok' => true, 'message' => "รีเซ็ตสต๊อกสำเร็จ ยอดยกมา {$n} รายการ"];
}

/* ─────────────── Users ─────────────── */

function fn_getUsers(): array
{
    requireAdmin();
    return ['ok' => true, 'data' => array_map('userOut', q('SELECT * FROM users ORDER BY id')->fetchAll())];
}

function fn_addUser($d = []): array
{
    requireAdmin();
    $d = (array)$d;
    $username = trim((string)($d['username'] ?? ''));
    $pass = (string)($d['password'] ?? '');
    if ($username === '' || $pass === '' || $pass === '***') throw new ApiError('กรุณากรอกชื่อผู้ใช้และรหัสผ่าน');
    if (mb_strlen($pass) < 6) throw new ApiError('รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร');
    if (q('SELECT 1 FROM users WHERE username=?', [$username])->fetchColumn()) throw new ApiError('ชื่อผู้ใช้นี้มีอยู่แล้ว');
    q('INSERT INTO users (username,password_hash,name,role,phone,email,image_url,active) VALUES (?,?,?,?,?,?,?,?)', [
        $username, password_hash($pass, PASSWORD_DEFAULT), trim((string)($d['name'] ?? '')),
        ($d['role'] ?? '') === 'admin' ? 'admin' : 'user', (string)($d['phone'] ?? ''), (string)($d['email'] ?? ''),
        (string)($d['imageUrl'] ?? ''), 1,
    ]);
    return ['ok' => true];
}

function fn_updateUser($d = []): array
{
    $me = requireAdmin();
    $d = (array)$d;
    $id = (int)($d['id'] ?? 0);
    $old = q('SELECT * FROM users WHERE id=?', [$id])->fetch();
    if (!$old) throw new ApiError('ไม่พบผู้ใช้');
    $username = trim((string)($d['username'] ?? $old['username']));
    if (q('SELECT 1 FROM users WHERE username=? AND id<>?', [$username, $id])->fetchColumn()) throw new ApiError('ชื่อผู้ใช้นี้มีอยู่แล้ว');
    $role = ($d['role'] ?? $old['role']) === 'admin' ? 'admin' : 'user';
    if ($old['role'] === 'admin' && $role !== 'admin' && $id === (int)$me['id']) throw new ApiError('ไม่สามารถลดสิทธิ์ตัวเองได้');
    $active = isset($d['active']) ? (int)filter_var($d['active'], FILTER_VALIDATE_BOOLEAN) : (int)$old['active'];

    $pass = (string)($d['password'] ?? '');
    $hash = $old['password_hash'];
    if ($pass !== '' && $pass !== '***') {
        if (mb_strlen($pass) < 6) throw new ApiError('รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร');
        $hash = password_hash($pass, PASSWORD_DEFAULT);
    }
    q('UPDATE users SET username=?,password_hash=?,name=?,role=?,phone=?,email=?,image_url=?,active=? WHERE id=?', [
        $username, $hash, trim((string)($d['name'] ?? $old['name'])), $role, (string)($d['phone'] ?? ''),
        (string)($d['email'] ?? ''), (string)($d['imageUrl'] ?? '') ?: $old['image_url'], $active, $id,
    ]);
    return ['ok' => true];
}

function fn_deleteUser($id = 0): array
{
    $me = requireAdmin();
    if ((int)$id === (int)$me['id']) throw new ApiError('ไม่สามารถลบบัญชีที่กำลังใช้งานอยู่ได้');
    q('DELETE FROM users WHERE id=?', [(int)$id]);
    return ['ok' => true];
}

/* ─────────────── Settings ─────────────── */

const SETTING_KEYS = [
    'storeName', 'storeAddress', 'storePhone', 'storeLogo', 'adminName', 'adminPhone', 'adminEmail', 'adminPassword',
    'lineChannelAccessToken', 'lineChannelSecret', 'lineBotName', 'lineChatId', 'lineAdminId', 'lineBotsList',
    'telegramToken', 'telegramBotName', 'telegramChatId', 'notifyDays', 'geminiApiKey', 'creditText',
    'notifyAdminActive', 'notifyGroupActive', 'marqueeText', 'marqueeImgs', 'floatingImg',
];

function fn_getSettings(): array
{
    $u = requireLogin();
    if ($u['role'] !== 'admin') return ['ok' => true, 'data' => publicSettings()];
    $s = getAllSettings();
    $s['adminPassword'] = ''; // เก็บแบบ hash ไม่ส่งกลับ (เว้นว่าง = ไม่เปลี่ยน)
    return ['ok' => true, 'data' => $s];
}

function fn_saveSettings($data = []): array
{
    requireAdmin();
    $st = db()->prepare('INSERT INTO settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)');
    foreach ((array)$data as $k => $v) {
        if (!in_array($k, SETTING_KEYS, true)) continue;
        $v = is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE);
        if ($k === 'adminPassword') {
            if ($v === '') continue;
            $v = password_hash($v, PASSWORD_DEFAULT);
        }
        $st->execute([$k, $v]);
    }
    return ['ok' => true];
}

/* ─────────────── LINE / แจ้งเตือน ─────────────── */

function fn_testLineConnection(): array
{
    requireAdmin();
    $token = getSetting('lineChannelAccessToken');
    if ($token === '') return ['ok' => false, 'message' => 'ยังไม่ได้ใส่ Channel Access Token'];
    [$code, $body] = httpRequest('GET', 'https://api.line.me/v2/bot/info', ['Authorization: Bearer ' . $token], null, 15);
    $j = json_decode($body, true) ?: [];
    if ($code !== 200) return ['ok' => false, 'message' => "LINE ตอบกลับ ($code): " . ($j['message'] ?? $body)];
    q('INSERT INTO settings (`key`,`value`) VALUES ("lineBotName",?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)',
        [$j['displayName'] ?? '']);
    return ['ok' => true, 'botName' => $j['displayName'] ?? '', 'basicId' => $j['basicId'] ?? ''];
}

function fn_sendAnnouncement($message = ''): array
{
    requireAdmin();
    $message = trim((string)$message);
    if ($message === '') return ['ok' => false, 'error' => 'ไม่มีข้อความ'];
    return broadcast($message);
}

function fn_sendDailySummary(): array
{
    requireAdmin();
    return broadcast(buildDailySummary());
}

/* ─────────────── Upload / OCR ─────────────── */

function fn_uploadImage($dataUrl = '', $filename = ''): array
{
    requireLogin();
    if (!preg_match('#^data:(image/(?:jpeg|png|webp|gif));base64,(.+)$#s', (string)$dataUrl, $m)) {
        throw new ApiError('รูปแบบไฟล์รูปไม่ถูกต้อง');
    }
    $bin = base64_decode($m[2], true);
    if ($bin === false || strlen($bin) > (int)(config()['max_upload'] ?? 5242880)) throw new ApiError('ไฟล์รูปใหญ่เกินไปหรือเสียหาย');
    $info = @getimagesizefromstring($bin);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime'] ?? ''] ?? null;
    if (!$ext) throw new ApiError('ไฟล์ไม่ใช่รูปภาพ');

    $sub = date('Y/m');
    $dir = UPLOAD_DIR . '/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) throw new ApiError('สร้างโฟลเดอร์ uploads ไม่ได้ (ตรวจสิทธิ์การเขียน)');
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (file_put_contents("$dir/$name", $bin) === false) throw new ApiError('บันทึกไฟล์ไม่สำเร็จ');
    return ['ok' => true, 'url' => baseUrl() . "/uploads/$sub/$name"];
}

/** อ่านใบส่งของ/ใบเบิกจากรูปด้วย Google Gemini */
function fn_parseImageToTransactions($dataUrl = ''): array
{
    requireLogin();
    $key = getSetting('geminiApiKey');
    if ($key === '') return ['ok' => false, 'message' => 'กรุณาใส่ Gemini API Key ในหน้าตั้งค่า'];
    if (!preg_match('#^data:(image/[a-z+]+);base64,(.+)$#s', (string)$dataUrl, $m)) return ['ok' => false, 'message' => 'ไฟล์รูปไม่ถูกต้อง'];

    $names = implode(', ', array_column(q('SELECT name_th FROM medicines ORDER BY name_th LIMIT 400')->fetchAll(), 'name_th'));
    $prompt = "อ่านรายการยา/เวชภัณฑ์จากภาพใบส่งของหรือใบเบิกนี้ แล้วตอบเป็น JSON array เท่านั้น แต่ละรายการมีฟิลด์ "
        . "nameTH (ชื่อยา ถ้าตรงกับรายชื่อในระบบให้ใช้ชื่อในระบบ), code13, lot, expDate (YYYY-MM-DD ค.ศ.), qty (ตัวเลข), unit. "
        . "ถ้าไม่พบข้อมูลฟิลด์ใดให้เป็นค่าว่าง รายชื่อยาในระบบ: {$names}";
    $payload = [
        'contents' => [['parts' => [
            ['text' => $prompt],
            ['inline_data' => ['mime_type' => $m[1], 'data' => $m[2]]],
        ]]],
        'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.1],
    ];
    [$code, $body] = httpRequest('POST',
        'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent',
        ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
        json_encode($payload, JSON_UNESCAPED_UNICODE), 90);
    $j = json_decode($body, true) ?: [];
    if ($code !== 200) return ['ok' => false, 'message' => 'Gemini ตอบกลับ (' . $code . '): ' . ($j['error']['message'] ?? 'ไม่ทราบสาเหตุ')];
    $text = $j['candidates'][0]['content']['parts'][0]['text'] ?? '[]';
    $items = json_decode(preg_replace('/^```(?:json)?|```$/m', '', trim($text)), true);
    if (!is_array($items)) return ['ok' => false, 'message' => 'อ่านผลลัพธ์จาก AI ไม่ได้'];
    if (isset($items['items'])) $items = $items['items'];
    $data = array_map(fn($it) => [
        'nameTH' => (string)($it['nameTH'] ?? ''), 'code13' => (string)($it['code13'] ?? ''),
        'lot' => (string)($it['lot'] ?? ''), 'expDate' => normDate($it['expDate'] ?? '') ?? '',
        'qty' => (int)($it['qty'] ?? 0), 'unit' => (string)($it['unit'] ?? ''),
    ], array_filter($items, 'is_array'));
    return ['ok' => true, 'data' => array_values($data)];
}

/* ─────────────── Admin tools ─────────────── */

function fn_setupDatabase(): array
{
    requireAdmin();
    $sql = file_get_contents(ROOT_DIR . '/database/schema.sql');
    foreach (array_filter(array_map('trim', preg_split('/;\s*$/m', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
        db()->exec($stmt);
    }
    return ['ok' => true, 'message' => 'ตรวจสอบ/สร้างตารางฐานข้อมูลเรียบร้อย'];
}

function fn_createTriggers(): array
{
    requireAdmin();
    $path = realpath(ROOT_DIR . '/cron_notify.php');
    return ['ok' => true, 'message' => "ตั้ง cron บนเซิร์ฟเวอร์: 0 8 * * * php {$path}  (แจ้งเตือนทุกวัน 08:00)"];
}

function fn_forceAuthorize(): array
{
    requireAdmin();
    return ['ok' => true, 'message' => 'ระบบ PHP ไม่ต้องขอสิทธิ์ Google'];
}

/* ─────────────── Dispatcher ─────────────── */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed'], 405);
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') respond(['ok' => false, 'message' => 'Bad request'], 400);

$req = json_decode(file_get_contents('php://input') ?: '', true);
$fn = is_array($req) ? (string)($req['fn'] ?? '') : '';
$args = is_array($req['args'] ?? null) ? array_values($req['args']) : [];
$handler = 'fn_' . $fn;
if (!preg_match('/^[A-Za-z]+$/', $fn) || !function_exists($handler)) {
    respond(['ok' => false, 'message' => "ไม่พบฟังก์ชัน: $fn"], 404);
}

try {
    startSession();
    if (!in_array($fn, ['session', 'login', 'logout'], true)) {
        currentUser();          // อ่าน user จาก session แล้วปลด session lock
        session_write_close();  // เพื่อให้หลาย request จากหน้าเดียวกันทำงานพร้อมกันได้
    }
    respond($handler(...$args));
} catch (ApiError $e) {
    respond(['ok' => false, 'message' => $e->getMessage(), 'error' => $e->getMessage()] + $e->extra);
} catch (PDOException $e) {
    error_log('[drugstore] ' . $e->getMessage());
    respond(['ok' => false, 'message' => 'ฐานข้อมูลผิดพลาด (ดูรายละเอียดใน error log ของเซิร์ฟเวอร์)', 'error' => 'database'], 500);
} catch (Throwable $e) {
    error_log('[drugstore] ' . $e);
    respond(['ok' => false, 'message' => 'เกิดข้อผิดพลาด: ' . $e->getMessage(), 'error' => 'server'], 500);
}

