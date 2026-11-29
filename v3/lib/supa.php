<?php
/**
 * ชั้นแปลงคำสั่งแบบ Supabase/PostgREST ให้ทำงานบน MySQL
 *
 * โค้ดเดิมใน code.gs เรียก supaFetch('transactions?select=*&type=eq.IN&order=date.desc', ...) ประมาณ 170 จุด
 * ไฟล์นี้รับรูปแบบเดียวกันแล้วแปลงเป็น SQL แบบ prepared statement ทำให้ย้ายตรรกะเดิมมาได้ตรงที่สุด
 *
 * รองรับ: select, eq, neq, gt, gte, lt, lte, like, ilike, in, is (null/true/false), not.<op>,
 *         order (asc/desc/nullsfirst/nullslast), limit, offset, on_conflict
 *         GET / POST (insert, upsert merge/ignore) / PATCH / DELETE
 * ผลลัพธ์: ['ok'=>true,'data'=>[...],'status'=>200] หรือ ['ok'=>false,'message'=>...,'status'=>4xx]
 */
declare(strict_types=1);
require_once __DIR__ . '/db.php';

final class SupaError extends RuntimeException {}

/** ข้อมูลคอลัมน์ของตาราง (อ่านจาก INFORMATION_SCHEMA ครั้งเดียวต่อ request) */
function supa_columns(string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    if (!preg_match('/^[a-z_][a-z0-9_]*$/', $table)) throw new SupaError("ชื่อตารางไม่ถูกต้อง: $table");
    $rows = ds_q('SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA, COLUMN_DEFAULT
                  FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                  ORDER BY ORDINAL_POSITION', [$table])->fetchAll();
    if (!$rows) throw new SupaError("ไม่พบตาราง: $table", 404);
    $cols = [];
    foreach ($rows as $r) {
        $dt = strtolower($r['DATA_TYPE']);
        $kind = match (true) {
            $dt === 'tinyint' && str_starts_with(strtolower($r['COLUMN_TYPE']), 'tinyint(1)') => 'bool',
            in_array($dt, ['int', 'bigint', 'smallint', 'tinyint', 'mediumint'], true) => 'int',
            in_array($dt, ['decimal', 'float', 'double'], true) => 'num',
            $dt === 'date' => 'date',
            in_array($dt, ['datetime', 'timestamp'], true) => 'ts',
            $dt === 'json' || ($dt === 'longtext' && $r['COLUMN_NAME'] === 'data' && $table === 'deleted_transactions') => 'json',
            default => 'text',
        };
        $cols[$r['COLUMN_NAME']] = [
            'kind' => $kind, 'nullable' => $r['IS_NULLABLE'] === 'YES', 'pk' => $r['COLUMN_KEY'] === 'PRI',
            'auto' => str_contains($r['EXTRA'], 'auto_increment'),
            'generated' => str_contains(strtoupper($r['EXTRA']), 'GENERATED'),
            'hasDefault' => $r['COLUMN_DEFAULT'] !== null,
        ];
    }
    return $cache[$table] = $cols;
}

function supa_pk(string $table): array
{
    return array_keys(array_filter(supa_columns($table), fn($c) => $c['pk']));
}

function supa_ident(string $table, string $col): string
{
    if (!array_key_exists($col, supa_columns($table))) {
        throw new SupaError("ไม่มีคอลัมน์ '$col' ในตาราง $table", 400);
    }
    return '`' . $col . '`';
}

/* ───────────── แปลงค่า เข้า/ออก ───────────── */

/** ค่าจาก JSON/URL → ค่าที่เก็บใน MySQL */
function supa_in_value(string $table, string $col, $v)
{
    $c = supa_columns($table)[$col];
    if (is_string($v) && $v === '' && $c['kind'] !== 'text') $v = null;
    if ($v === null) {
        if ($c['nullable']) return null;
        return match ($c['kind']) { 'num', 'int', 'bool' => 0, 'text' => '', default => null };
    }
    switch ($c['kind']) {
        case 'bool':
            if (is_string($v)) return in_array(strtolower(trim($v)), ['true', 't', '1', 'yes', 'y'], true) ? 1 : 0;
            return $v ? 1 : 0;
        case 'int':
            return is_numeric($v) ? (int)$v : ($c['nullable'] ? null : 0);
        case 'num':
            if (is_bool($v)) return $v ? 1 : 0;
            $s = is_string($v) ? str_replace(',', '', trim($v)) : $v;
            return is_numeric($s) ? (string)$s : ($c['nullable'] ? null : 0);
        case 'date':
            return supa_norm_date((string)$v);
        case 'ts':
            return supa_norm_ts((string)$v);
        case 'json':
            return is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE);
        default:
            if (is_bool($v)) return $v ? 'true' : 'false';
            if (is_array($v) || is_object($v)) return json_encode($v, JSON_UNESCAPED_UNICODE);
            return (string)$v;
    }
}

function supa_norm_date(string $v): ?string
{
    $v = trim($v);
    if ($v === '') return null;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    $ts = strtotime($v);
    return $ts ? date('Y-m-d', $ts) : null;
}

/** เวลาใดๆ (ISO มี/ไม่มี timezone) → 'Y-m-d H:i:s.u' แบบ UTC; ไม่มี timezone = เวลาไทย */
function supa_norm_ts(string $v): ?string
{
    $v = trim($v);
    if ($v === '') return null;
    try {
        $hasTz = (bool)preg_match('/(Z|[+-]\d{2}(:?\d{2})?)$/i', $v);
        $d = new DateTimeImmutable($v, $hasTz ? null : new DateTimeZone('Asia/Bangkok'));
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    } catch (Throwable) {
        return null;
    }
}

/** แถวจาก MySQL → รูปแบบเดียวกับที่ Supabase ส่งกลับ */
function supa_out_row(string $table, array $row): array
{
    $cols = supa_columns($table);
    foreach ($row as $k => $v) {
        if ($v === null || !isset($cols[$k])) continue;
        switch ($cols[$k]['kind']) {
            case 'bool': $row[$k] = (bool)$v; break;
            case 'int':  $row[$k] = (int)$v; break;
            case 'num':
                $f = (float)$v;
                $row[$k] = (floor($f) == $f && abs($f) < 9e15) ? (int)$f : $f;
                break;
            case 'ts':
                $row[$k] = (new DateTimeImmutable((string)$v, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
                break;
            case 'json':
                $d = json_decode((string)$v, true);
                $row[$k] = json_last_error() === JSON_ERROR_NONE ? $d : $v;
                break;
        }
    }
    unset($row['slotKey']);
    return $row;
}

/* ───────────── แยกส่วน endpoint ───────────── */

/** แยก query string โดยไม่ถอดรหัส % ก่อน (เพื่อไม่ให้ , ที่เข้ารหัสไว้ใน in.() กลายเป็นตัวคั่น) */
function supa_parse(string $endpoint): array
{
    $endpoint = ltrim($endpoint, '/');
    [$table, $qs] = array_pad(explode('?', $endpoint, 2), 2, '');
    $table = rawurldecode($table);
    $out = ['table' => $table, 'select' => '*', 'filters' => [], 'order' => [], 'limit' => null, 'offset' => null, 'on_conflict' => null];
    if ($qs === '') return $out;
    foreach (explode('&', $qs) as $pair) {
        if ($pair === '') continue;
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        $k = rawurldecode(str_replace('+', ' ', $k));
        switch ($k) {
            case 'select':      $out['select'] = rawurldecode($v); break;
            case 'order':       $out['order'] = supa_parse_order(rawurldecode($v)); break;
            case 'limit':       $out['limit'] = max(0, (int)$v); break;
            case 'offset':      $out['offset'] = max(0, (int)$v); break;
            case 'on_conflict': $out['on_conflict'] = array_filter(array_map('trim', explode(',', rawurldecode($v)))); break;
            case 'columns':     break;   // PostgREST bulk insert hint — ไม่ต้องใช้
            default:            $out['filters'][] = [$k, $v];
        }
    }
    return $out;
}

function supa_parse_order(string $v): array
{
    $res = [];
    foreach (array_filter(explode(',', $v)) as $part) {
        $p = explode('.', trim($part));
        $col = array_shift($p);
        $dir = 'asc';
        $nulls = null;
        foreach ($p as $mod) {
            if ($mod === 'asc' || $mod === 'desc') $dir = $mod;
            elseif ($mod === 'nullsfirst') $nulls = 'first';
            elseif ($mod === 'nullslast') $nulls = 'last';
        }
        // ค่าปริยายของ PostgreSQL: ASC → NULL ท้าย, DESC → NULL หน้า
        $nulls ??= $dir === 'asc' ? 'last' : 'first';
        $res[] = [$col, $dir, $nulls];
    }
    return $res;
}

/** filter 1 ตัว → [sql, params] */
function supa_filter_sql(string $table, string $col, string $raw): array
{
    $id = supa_ident($table, $col);
    $kind = supa_columns($table)[$col]['kind'];
    $neg = false;
    if (str_starts_with($raw, 'not.')) { $neg = true; $raw = substr($raw, 4); }
    $dot = strpos($raw, '.');
    if ($dot === false) throw new SupaError("ตัวกรองไม่ถูกต้อง: $col=$raw", 400);
    $op = substr($raw, 0, $dot);
    $val = substr($raw, $dot + 1);
    $bin = $kind === 'text' ? ' COLLATE utf8mb4_bin' : '';   // PostgreSQL เทียบข้อความแบบตรงตัวพิมพ์
    $cv = fn($x) => supa_cmp_value($table, $col, rawurldecode(str_replace('+', ' ', $x)));

    switch ($op) {
        case 'eq': case 'neq': case 'gt': case 'gte': case 'lt': case 'lte':
            $sym = ['eq' => '=', 'neq' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op];
            $sql = "$id$bin $sym ?";
            $p = [$cv($val)];
            break;
        case 'like': case 'ilike':
            $pat = str_replace('*', '%', rawurldecode(str_replace('+', ' ', $val)));
            $sql = $op === 'like' ? "$id COLLATE utf8mb4_bin LIKE ?" : "$id LIKE ?";
            $p = [$pat];
            break;
        case 'in':
            if (!preg_match('/^\((.*)\)$/s', $val, $m)) throw new SupaError("in.() ไม่ถูกต้อง: $col", 400);
            $items = $m[1] === '' ? [] : array_map(function ($x) use ($cv) {
                $x = trim($x);
                if (strlen($x) >= 2 && $x[0] === '"' && substr($x, -1) === '"') $x = substr($x, 1, -1);
                return $cv($x);
            }, explode(',', $m[1]));
            if (!$items) { $sql = '1=0'; $p = []; break; }
            $sql = "$id$bin IN (" . implode(',', array_fill(0, count($items), '?')) . ')';
            $p = $items;
            break;
        case 'is':
            $v = strtolower(rawurldecode($val));
            $sql = match ($v) { 'null' => "$id IS NULL", 'true' => "$id = 1", 'false' => "$id = 0",
                                default => throw new SupaError("is.$v ไม่รองรับ", 400) };
            $p = [];
            break;
        default:
            throw new SupaError("ไม่รองรับตัวกรอง $op", 400);
    }
    return [$neg ? "NOT ($sql)" : $sql, $p];
}

function supa_cmp_value(string $table, string $col, string $v)
{
    $kind = supa_columns($table)[$col]['kind'];
    return match ($kind) {
        'bool' => in_array(strtolower($v), ['true', 't', '1'], true) ? 1 : 0,
        'ts'   => supa_norm_ts($v) ?? $v,
        default => $v,
    };
}

function supa_where(array $q): array
{
    $sql = [];
    $params = [];
    foreach ($q['filters'] as [$col, $raw]) {
        [$s, $p] = supa_filter_sql($q['table'], $col, $raw);
        $sql[] = $s;
        array_push($params, ...$p);
    }
    return [$sql ? ' WHERE ' . implode(' AND ', $sql) : '', $params];
}

function supa_select_list(string $table, string $select): string
{
    $select = trim($select);
    if ($select === '' || $select === '*') {
        $cols = array_keys(array_filter(supa_columns($table), fn($c) => !$c['generated']));
        return implode(',', array_map(fn($c) => "`$c`", $cols));
    }
    $parts = [];
    foreach (explode(',', $select) as $c) {
        $c = trim($c);
        if ($c === '') continue;
        if (str_contains($c, ':')) {                       // alias:column
            [$alias, $real] = array_map('trim', explode(':', $c, 2));
            $parts[] = supa_ident($table, $real) . ' AS `' . str_replace('`', '', $alias) . '`';
        } else {
            $parts[] = supa_ident($table, $c);
        }
    }
    return implode(',', $parts);
}

/* ───────────── คำสั่งหลัก ───────────── */

/**
 * @param string     $endpoint  เช่น 'transactions?select=*&type=eq.IN'
 * @param string     $method    GET | POST | PATCH | DELETE
 * @param mixed      $payload   object หรือ array ของ object
 * @param bool|string $upsert   true/'merge' = merge-duplicates, 'ignore' = ignore-duplicates
 */
function supa_fetch(string $endpoint, string $method = 'GET', $payload = null, $upsert = false): array
{
    try {
        $q = supa_parse($endpoint);
        $table = $q['table'];
        supa_columns($table);
        $res = match (strtoupper($method)) {
            'GET' => supa_get($q),
            'POST' => supa_post($q, $payload, $upsert),
            'PATCH' => supa_patch($q, $payload),
            'DELETE' => supa_delete($q),
            default => throw new SupaError("method ไม่รองรับ: $method", 405),
        };
        return ['ok' => true, 'data' => $res, 'status' => 200];
    } catch (SupaError $e) {
        return ['ok' => false, 'message' => 'DB Error ' . ($e->getCode() ?: 400) . ': ' . $e->getMessage(), 'status' => $e->getCode() ?: 400];
    } catch (PDOException $e) {
        error_log('[supa] ' . $endpoint . ' :: ' . $e->getMessage());
        $code = $e->errorInfo[1] ?? 0;
        $status = $code === 1062 ? 409 : 500;
        return ['ok' => false, 'message' => 'DB Error ' . $status . ': ' . $e->getMessage(), 'status' => $status];
    }
}

function supa_get(array $q): array
{
    $t = $q['table'];
    [$where, $params] = supa_where($q);
    $sql = 'SELECT ' . supa_select_list($t, $q['select']) . " FROM `$t`" . $where;
    if ($q['order']) {
        $o = [];
        foreach ($q['order'] as [$col, $dir, $nulls]) {
            $id = supa_ident($t, $col);
            $o[] = "($id IS NULL) " . ($nulls === 'first' ? 'DESC' : 'ASC');
            $o[] = "$id " . strtoupper($dir);
        }
        $sql .= ' ORDER BY ' . implode(',', $o);
    }
    if ($q['limit'] !== null) $sql .= ' LIMIT ' . (int)$q['limit'];
    if ($q['offset'] !== null) $sql .= ($q['limit'] === null ? ' LIMIT 18446744073709551615' : '') . ' OFFSET ' . (int)$q['offset'];
    $rows = ds_q($sql, $params)->fetchAll();
    return array_map(fn($r) => supa_out_row($t, $r), $rows);
}

/** ดึงแถวตาม primary key (ใช้คืนค่าหลัง insert/update แบบ return=representation) */
function supa_rows_by_pk(string $t, array $pkRows): array
{
    if (!$pkRows) return [];
    $pk = supa_pk($t);
    $out = [];
    foreach (array_chunk($pkRows, 500) as $chunk) {
        $cond = [];
        $params = [];
        foreach ($chunk as $r) {
            $cond[] = '(' . implode(' AND ', array_map(fn($c) => "`$c` = ?", $pk)) . ')';
            foreach ($pk as $c) $params[] = $r[$c];
        }
        $sql = 'SELECT ' . supa_select_list($t, '*') . " FROM `$t` WHERE " . implode(' OR ', $cond);
        foreach (ds_q($sql, $params)->fetchAll() as $row) $out[] = supa_out_row($t, $row);
    }
    return $out;
}

function supa_post(array $q, $payload, $upsert): array
{
    $t = $q['table'];
    $cols = supa_columns($t);
    $rows = (is_array($payload) && array_is_list($payload)) ? $payload : [$payload];
    $rows = array_values(array_filter($rows, fn($r) => is_array($r) && $r));
    if (!$rows) return [];
    $mode = $upsert === 'ignore' ? 'ignore' : ($upsert ? 'merge' : 'insert');

    // คอลัมน์ทั้งหมดที่ปรากฏ (PostgREST ใช้คีย์ของแถวแรก; ที่นี่ใช้รวมทุกแถว)
    $all = [];
    foreach ($rows as $r) foreach (array_keys($r) as $k) $all[$k] = true;
    $names = array_keys($all);
    foreach ($names as $k) {
        if (!isset($cols[$k])) throw new SupaError("ไม่มีคอลัมน์ '$k' ในตาราง $t", 400);
        if ($cols[$k]['generated']) throw new SupaError("คอลัมน์ '$k' เขียนไม่ได้", 400);
    }
    $pk = supa_pk($t);
    $conflict = $q['on_conflict'] ?: $pk;
    $pkRows = [];

    return ds_tx(function () use ($t, $rows, $names, $mode, $conflict, $pk, &$pkRows, $cols) {
        foreach (array_chunk($rows, 200) as $chunk) {
            $vals = [];
            $params = [];
            foreach ($chunk as $r) {
                $ph = [];
                foreach ($names as $k) {
                    if (array_key_exists($k, $r)) { $ph[] = '?'; $params[] = supa_in_value($t, $k, $r[$k]); }
                    else { $ph[] = 'DEFAULT'; }
                }
                $vals[] = '(' . implode(',', $ph) . ')';
            }
            $colList = implode(',', array_map(fn($c) => "`$c`", $names));
            $verb = $mode === 'ignore' ? 'INSERT IGNORE' : 'INSERT';
            $sql = "$verb INTO `$t` ($colList) VALUES " . implode(',', $vals);
            if ($mode === 'merge') {
                $upd = array_values(array_diff($names, $conflict));
                $sql .= ' ON DUPLICATE KEY UPDATE ' . ($upd
                    ? implode(',', array_map(fn($c) => "`$c` = VALUES(`$c`)", $upd))
                    : "`{$conflict[0]}` = `{$conflict[0]}`");
            }
            ds_q($sql, $params);

            // จำ PK ไว้ดึงแถวกลับ
            $autoCol = null;
            foreach ($pk as $c) if ($cols[$c]['auto']) $autoCol = $c;
            if ($autoCol && count($chunk) === 1 && !isset($chunk[0][$autoCol])) {
                $pkRows[] = [$autoCol => (int)ds_db()->lastInsertId()];
            } else {
                foreach ($chunk as $r) {
                    $ok = true;
                    $k = [];
                    foreach ($pk as $c) { if (!isset($r[$c])) $ok = false; else $k[$c] = supa_in_value($t, $c, $r[$c]); }
                    if ($ok) $pkRows[] = $k;
                }
            }
        }
        return supa_rows_by_pk($t, $pkRows);
    });
}

function supa_patch(array $q, $payload): array
{
    $t = $q['table'];
    if (!is_array($payload) || !$payload) return [];
    if (!$q['filters']) throw new SupaError('PATCH ต้องมีเงื่อนไข (กันแก้ทั้งตาราง)', 400);
    $set = [];
    $params = [];
    foreach ($payload as $k => $v) {
        $id = supa_ident($t, (string)$k);
        if (supa_columns($t)[$k]['generated']) continue;
        $set[] = "$id = ?";
        $params[] = supa_in_value($t, (string)$k, $v);
    }
    $pk = supa_pk($t);
    return ds_tx(function () use ($t, $q, $set, $params, $pk, $payload) {
        [$where, $wp] = supa_where($q);
        $pkCols = implode(',', array_map(fn($c) => "`$c`", $pk));
        $keys = ds_q("SELECT $pkCols FROM `$t`$where FOR UPDATE", $wp)->fetchAll();
        if (!$keys) return [];
        ds_q("UPDATE `$t` SET " . implode(',', $set) . $where, array_merge($params, $wp));
        // ถ้าแก้ค่า PK เอง ใช้ค่าใหม่ในการดึงกลับ
        foreach ($keys as &$k) foreach ($pk as $c) if (array_key_exists($c, $payload)) $k[$c] = supa_in_value($t, $c, $payload[$c]);
        return supa_rows_by_pk($t, $keys);
    });
}

function supa_delete(array $q): array
{
    $t = $q['table'];
    if (!$q['filters']) throw new SupaError('DELETE ต้องมีเงื่อนไข (กันลบทั้งตาราง)', 400);
    return ds_tx(function () use ($t, $q) {
        [$where, $wp] = supa_where($q);
        $rows = ds_q('SELECT ' . supa_select_list($t, '*') . " FROM `$t`$where FOR UPDATE", $wp)->fetchAll();
        if ($rows) ds_q("DELETE FROM `$t`$where", $wp);
        return array_map(fn($r) => supa_out_row($t, $r), $rows);
    });
}

/** เท่ากับ supaVal() เดิม: เข้ารหัสค่าก่อนต่อใน endpoint */
function supa_val($v): string
{
    return rawurlencode(trim((string)($v ?? '')));
}
