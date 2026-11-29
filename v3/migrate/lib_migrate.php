<?php
/**
 * ย้ายข้อมูลจาก Supabase → MySQL (ใช้ร่วมกันทั้งแบบคำสั่ง CLI และหน้าตัวช่วยบนเว็บ)
 *
 * แหล่งข้อมูล 2 แบบ:
 *   - 'supabase' : ดึงผ่าน REST API (ต้องมีเน็ตและคีย์)
 *   - 'csv'      : โฟลเดอร์ไฟล์ CSV ที่ Export จาก Supabase (ชื่อไฟล์แบบ <ตาราง>_rows.csv)
 *
 * นำเข้าแบบ upsert จึงรันซ้ำได้ไม่เกิดข้อมูลซ้ำ แล้วตรวจผลเทียบกับต้นทาง
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/supa.php';

/** ลำดับการนำเข้า (ตารางหลักก่อน) */
const MIGRATE_TABLES = [
    'settings', 'users', 'medicines', 'transactions', 'temperature_logs', 'calendar_events',
    'medicine_fix_log', 'deleted_transactions', 'audit_log', 'jhcis_receive_staging', 'jhcis_dispense_daily',
    'herb_rules', 'herb_map', 'herb_dispense', 'drug_stats_doc',
];

const STOCK_IN_TYPES  = ['IN', 'RETURN_GOOD', 'ADJUST_IN'];
const STOCK_OUT_TYPES = ['OUT', 'DIRECT_DISPENSE', 'INNER_TO_OUTER', 'OUTER_DISPENSE', 'DEFECT', 'RETURN_DEFECT', 'ADJUST_OUT'];

/* ───────────── อ่านต้นทาง ───────────── */

interface MigrateSource
{
    /** คืน array ของแถว หรือ null ถ้าต้นทางไม่มีตารางนี้ */
    public function rows(string $table): ?array;
    public function label(): string;
}

final class CsvSource implements MigrateSource
{
    public function __construct(private string $dir) {}

    public function label(): string { return 'CSV: ' . $this->dir; }

    public function file(string $table): ?string
    {
        foreach (glob(rtrim($this->dir, '/\\') . '/*.csv') ?: [] as $f) {
            $b = basename($f);
            if ($b === "$table.csv" || preg_match('/(^|[-_ ])' . preg_quote($table, '/') . '_rows( ?\(\d+\))?\.csv$/i', $b)) return $f;
        }
        return null;
    }

    public function rows(string $table): ?array
    {
        $f = $this->file($table);
        if (!$f) return null;
        $h = fopen($f, 'rb');
        $head = fgetcsv($h, 0, ',', '"', '');
        if (!$head) return [];
        $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]);   // ตัด BOM
        $out = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            if ($r === [null]) continue;
            $out[] = array_combine($head, array_pad($r, count($head), ''));
        }
        fclose($h);
        return $out;
    }
}

final class SupabaseSource implements MigrateSource
{
    private string $base;

    public function __construct(string $url, private string $key)
    {
        $url = rtrim($url, '/');
        $this->base = str_ends_with($url, '/rest/v1') ? $url : $url . '/rest/v1';
    }

    public function label(): string { return 'Supabase: ' . parse_url($this->base, PHP_URL_HOST); }

    public function rows(string $table): ?array
    {
        $all = [];
        $page = 1000;
        $total = null;
        $start = 0;
        while ($start < 2_000_000) {
            [$code, $body, $hdr] = $this->get("$table?select=*", $start, $start + $page - 1);
            if ($code === 404 || ($code === 400 && str_contains($body, 'PGRST205')) || str_contains($body, '42P01')) return null;
            if ($code === 401 || $code === 403) throw new RuntimeException("Supabase ปฏิเสธคีย์ (HTTP $code) ตรวจสอบ SUPABASE_KEY");
            if ($code < 200 || $code >= 300) throw new RuntimeException("อ่าน $table ไม่สำเร็จ (HTTP $code): " . substr($body, 0, 300));
            $rows = json_decode($body, true);
            if (!is_array($rows)) throw new RuntimeException("ข้อมูล $table อ่านไม่ได้");
            array_push($all, ...$rows);
            if (preg_match('#/(\d+)#', $hdr['content-range'] ?? '', $m)) $total = (int)$m[1];
            // เซิร์ฟเวอร์อาจส่งน้อยกว่าที่ขอ (max-rows) จึงยึดยอดรวมจาก Content-Range เป็นหลัก
            if (!$rows || ($total !== null ? count($all) >= $total : count($rows) < $page)) break;
            $start += count($rows);
        }
        // ตรวจซ้ำ: จำนวนที่ได้ต้องเท่ากับยอดรวมที่ Supabase แจ้ง ไม่งั้นข้อมูลไม่ครบ
        if ($total !== null && count($all) !== $total) {
            throw new RuntimeException("ดึง $table ได้ " . count($all) . " แถว แต่ Supabase แจ้งว่ามี $total แถว — หยุดเพื่อไม่ให้ข้อมูลขาดหาย");
        }
        return $all;
    }

    private function get(string $path, int $from, int $to): array
    {
        $hdr = [];
        $ch = curl_init($this->base . '/' . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => [
                'apikey: ' . $this->key, 'Authorization: Bearer ' . $this->key,
                'Range-Unit: items', "Range: $from-$to", 'Prefer: count=exact', 'Accept: application/json',
            ],
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$hdr) {
                if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $hdr[strtolower(trim($k))] = trim($v); }
                return strlen($line);
            },
        ]);
        for ($try = 0; $try < 3; $try++) {
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($body !== false && !in_array($code, [429, 500, 502, 503, 504], true)) break;
            usleep(500000 * ($try + 1));
        }
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new RuntimeException('เชื่อมต่อ Supabase ไม่ได้: ' . $err);
        return [$code, (string)$body, $hdr];
    }
}

/* ───────────── นำเข้า ───────────── */

/**
 * @return array{tables: array, warnings: string[]}  รายละเอียดต่อตาราง: source, imported, skippedCols
 */
function migrate_import(MigrateSource $src, bool $fresh = false, ?callable $progress = null): array
{
    $report = ['source' => $src->label(), 'tables' => [], 'warnings' => [], 'sourceRows' => []];
    foreach (MIGRATE_TABLES as $t) {
        $progress && $progress("อ่าน $t ...");
        $rows = $src->rows($t);
        if ($rows === null) {
            $report['tables'][$t] = ['source' => null, 'imported' => 0, 'note' => 'ไม่มีตารางนี้ในต้นทาง'];
            continue;
        }
        $report['sourceRows'][$t] = $rows;
        $cols = supa_columns($t);
        $skipped = [];
        $clean = [];
        foreach ($rows as $r) {
            $o = [];
            foreach ($r as $k => $v) {
                if (!isset($cols[$k]) || $cols[$k]['generated']) { $skipped[$k] = true; continue; }
                if ($cols[$k]['kind'] === 'json' && is_string($v) && $v !== '') {
                    json_decode($v);
                    if (json_last_error() !== JSON_ERROR_NONE) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
                }
                $o[$k] = $v;
            }
            if ($o) $clean[] = $o;
        }
        if ($skipped) $report['warnings'][] = "$t: ข้ามคอลัมน์ที่ระบบใหม่ไม่มี: " . implode(', ', array_keys($skipped));

        ds_tx(function () use ($t, $clean, $fresh) {
            if ($fresh) ds_db()->exec("DELETE FROM `$t`");
            foreach (array_chunk($clean, 200) as $chunk) {
                $r = supa_fetch($t, 'POST', $chunk, true);
                if (!$r['ok']) throw new RuntimeException("นำเข้า $t ไม่สำเร็จ: " . $r['message']);
            }
        });
        $report['tables'][$t] = ['source' => count($rows), 'imported' => count($clean), 'skippedCols' => array_keys($skipped)];
        $progress && $progress(sprintf('นำเข้า %s %d แถว', $t, count($clean)));
    }
    return $report;
}

/* ───────────── ตรวจผล ───────────── */

function migrate_stock_sign(string $type): int
{
    return in_array($type, STOCK_IN_TYPES, true) ? 1 : (in_array($type, STOCK_OUT_TYPES, true) ? -1 : 0);
}

/** ยอดคงเหลือ (หน่วย 1/1000 เพื่อเลี่ยงทศนิยมเพี้ยน) แยก ยา|คลัง|Lot|วันหมดอายุ จากแถวต้นทาง */
function migrate_stock_from_rows(array $txRows): array
{
    $m = [];
    foreach ($txRows as $t) {
        $s = migrate_stock_sign((string)($t['type'] ?? ''));
        if (!$s) continue;
        $loc = trim((string)(($t['location'] ?? '') ?: ($t['warehouse'] ?? '') ?: 'คลังใน'));
        $key = implode('|', [trim((string)$t['medicineId']), $loc, (string)($t['lot'] ?? ''), substr((string)($t['expDate'] ?? ''), 0, 10)]);
        $m[$key] = ($m[$key] ?? 0) + $s * (int)round((float)($t['qty'] ?? 0) * 1000);
    }
    return array_filter($m, fn($v) => $v !== 0);
}

function migrate_stock_from_db(): array
{
    $in = "'" . implode("','", STOCK_IN_TYPES) . "'";
    $out = "'" . implode("','", STOCK_OUT_TYPES) . "'";
    $rows = ds_q("SELECT TRIM(medicineId) mid, COALESCE(NULLIF(TRIM(location),''),'คลังใน') loc, lot, COALESCE(DATE_FORMAT(expDate,'%Y-%m-%d'),'') exp,
                    SUM(CASE WHEN type IN ($in) THEN ROUND(qty*1000) WHEN type IN ($out) THEN -ROUND(qty*1000) ELSE 0 END) q
                  FROM transactions GROUP BY mid, loc, lot, exp HAVING q <> 0")->fetchAll();
    $m = [];
    foreach ($rows as $r) $m["{$r['mid']}|{$r['loc']}|{$r['lot']}|{$r['exp']}"] = (int)$r['q'];
    return $m;
}

/** ผลรวมจำนวนและมูลค่า แยกประเภท × เดือน */
function migrate_sums_from_rows(array $txRows): array
{
    $m = [];
    foreach ($txRows as $t) {
        $k = ($t['type'] ?? '') . '|' . substr((string)($t['date'] ?? ''), 0, 7);
        $m[$k][0] = ($m[$k][0] ?? 0) + (int)round((float)($t['qty'] ?? 0) * 1000);
        $m[$k][1] = ($m[$k][1] ?? 0) + (int)round((float)($t['totalPrice'] ?? 0) * 100);
    }
    ksort($m);
    return $m;
}

function migrate_sums_from_db(): array
{
    $m = [];
    foreach (ds_q("SELECT type, COALESCE(DATE_FORMAT(`date`,'%Y-%m'),'') ym, SUM(ROUND(qty*1000)) q, SUM(ROUND(totalPrice*100)) v
                   FROM transactions GROUP BY type, ym")->fetchAll() as $r) {
        $m["{$r['type']}|{$r['ym']}"] = [(int)$r['q'], (int)$r['v']];
    }
    ksort($m);
    return $m;
}

/**
 * เทียบต้นทางกับ MySQL — ทุกข้อต้อง pass จึงจะเปิดใช้งานระบบใหม่
 * @param array $sourceRows ['table' => rows[]] จาก migrate_import()['sourceRows']
 */
function migrate_verify(array $sourceRows): array
{
    $checks = [];

    // 1) จำนวนแถว
    $bad = [];
    foreach ($sourceRows as $t => $rows) {
        $db = (int)ds_q("SELECT COUNT(*) FROM `$t`")->fetchColumn();
        $src = count($rows);
        if ($db !== $src) $bad[] = "$t: ต้นทาง $src / MySQL $db";
    }
    $checks[] = ['name' => 'จำนวนแถวทุกตาราง', 'ok' => !$bad, 'detail' => $bad ?: [count($sourceRows) . ' ตารางตรงกันทั้งหมด']];

    // 2) ยอดคงเหลือ ยา × คลัง × Lot × วันหมดอายุ
    $tx = $sourceRows['transactions'] ?? [];
    $a = migrate_stock_from_rows($tx);
    $b = migrate_stock_from_db();
    $diff = [];
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
        if (($a[$k] ?? 0) !== ($b[$k] ?? 0)) $diff[] = sprintf('%s ต้นทาง %s / MySQL %s', $k, ($a[$k] ?? 0) / 1000, ($b[$k] ?? 0) / 1000);
    }
    $checks[] = ['name' => 'ยอดคงเหลือรายยา × คลัง × Lot', 'ok' => !$diff,
                 'detail' => $diff ? array_slice($diff, 0, 20) : [count($a) . ' รายการ (Lot) ตรงกันทั้งหมด']];

    // 3) ผลรวมจำนวน/มูลค่า รายประเภทรายเดือน
    $sa = migrate_sums_from_rows($tx);
    $sb = migrate_sums_from_db();
    $sdiff = [];
    foreach (array_unique(array_merge(array_keys($sa), array_keys($sb))) as $k) {
        if (($sa[$k] ?? [0, 0]) !== ($sb[$k] ?? [0, 0])) $sdiff[] = "$k";
    }
    $checks[] = ['name' => 'ผลรวมจำนวนและมูลค่า แยกประเภทรายเดือน', 'ok' => !$sdiff,
                 'detail' => $sdiff ? array_slice($sdiff, 0, 20) : [count($sa) . ' กลุ่ม (ประเภท × เดือน) ตรงกัน']];

    // 4) รายการที่อ้างถึงยาที่ไม่มีอยู่
    $orphans = ds_q("SELECT COUNT(*) FROM transactions t LEFT JOIN medicines m ON m.id = t.medicineId WHERE m.id IS NULL AND t.medicineId <> ''")->fetchColumn();
    $checks[] = ['name' => 'ทุกรายการอ้างถึงยาที่มีอยู่จริง', 'ok' => (int)$orphans === 0, 'detail' => ["ไม่พบรหัสยา: $orphans รายการ"]];

    // 5) รูปแบบรหัสผ่านผู้ใช้อ่านได้
    require_once __DIR__ . '/../lib/password.php';
    $badPw = [];
    foreach (ds_q('SELECT id, username, password FROM users')->fetchAll() as $u) {
        $p = (string)$u['password'];
        if ($p === '') $badPw[] = "{$u['username']} ({$u['id']}): ไม่มีรหัสผ่าน";
        elseif (!ds_pw_is_legacy($p) && !str_starts_with($p, '$2y$')) $badPw[] = "{$u['username']}: เป็นข้อความธรรมดา (ใช้ได้ แต่จะเข้ารหัสใหม่เมื่อล็อกอิน)";
    }
    $hardFail = array_filter($badPw, fn($x) => str_contains($x, 'ไม่มีรหัสผ่าน'));
    $checks[] = ['name' => 'ผู้ใช้ทุกคนล็อกอินด้วยรหัสเดิมได้', 'ok' => !$hardFail,
                 'detail' => $badPw ?: [ds_q('SELECT COUNT(*) FROM users')->fetchColumn() . ' บัญชี รูปแบบรหัสผ่านถูกต้อง']];

    return ['ok' => !array_filter($checks, fn($c) => !$c['ok']), 'checks' => $checks];
}

/* ───────────── รูปภาพจาก Google Drive ───────────── */

/** ดึงรหัสไฟล์ Drive จากลิงก์แบบต่างๆ */
function migrate_drive_id(string $url): ?string
{
    if (preg_match('#(?:lh3\.googleusercontent\.com/d/|drive\.google\.com/(?:uc\?(?:export=\w+&)?id=|file/d/|open\?id=))([A-Za-z0-9_-]{20,})#', $url, $m)) return $m[1];
    return null;
}

/**
 * ดาวน์โหลดรูปจาก Google Drive มาเก็บในเครื่อง แล้วเปลี่ยนลิงก์ในฐานข้อมูล
 * (ต้องเปิดแชร์ไฟล์แบบ "ทุกคนที่มีลิงก์" ไว้ — ระบบเดิมเปิดไว้แล้วจึงแสดงรูปได้)
 */
function migrate_images(string $uploadDir, string $publicPrefix, ?callable $progress = null): array
{
    $targets = [
        ['medicines', 'id', ['imageUrl1', 'imageUrl2']],
        ['users', 'id', ['imageUrl']],
        ['transactions', 'id', ['imageUrl']],
    ];
    $map = [];      // driveId → local url
    $done = 0;
    $failed = [];
    @mkdir($uploadDir . '/drive', 0775, true);

    $fetch = function (string $id) use ($uploadDir, $publicPrefix, &$map, &$failed, &$done, $progress) {
        if (isset($map[$id])) return $map[$id];
        $ch = curl_init("https://lh3.googleusercontent.com/d/$id=w1600");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60]);
        $bin = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $info = $bin ? @getimagesizefromstring($bin) : false;
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime'] ?? ''] ?? null;
        if ($code !== 200 || !$ext) { $failed[] = $id; return $map[$id] = null; }
        file_put_contents("$uploadDir/drive/$id.$ext", $bin);
        $done++;
        $progress && $progress("รูปที่ $done: $id");
        return $map[$id] = "$publicPrefix/drive/$id.$ext";
    };

    foreach ($targets as [$table, $pk, $cols]) {
        foreach (ds_q("SELECT `$pk`, " . implode(',', array_map(fn($c) => "`$c`", $cols)) . " FROM `$table`")->fetchAll() as $row) {
            $set = [];
            foreach ($cols as $c) {
                $id = migrate_drive_id((string)$row[$c]);
                if ($id && ($local = $fetch($id))) $set[$c] = $local;
            }
            if ($set) supa_fetch("$table?$pk=eq." . supa_val($row[$pk]), 'PATCH', $set);
        }
    }
    // ลิงก์ในค่าตั้งระบบ (โลโก้, รูปวิ่ง)
    foreach (['storeLogo', 'marqueeImgs', 'floatingImg'] as $k) {
        $v = (string)ds_q('SELECT `value` FROM settings WHERE `key`=?', [$k])->fetchColumn();
        if ($v === '') continue;
        $nv = implode(',', array_map(function ($u) use ($fetch) {
            $id = migrate_drive_id(trim($u));
            return ($id && ($l = $fetch($id))) ? $l : trim($u);
        }, explode(',', $v)));
        if ($nv !== $v) ds_q('UPDATE settings SET `value`=? WHERE `key`=?', [$nv, $k]);
    }
    return ['downloaded' => $done, 'failed' => array_values(array_unique($failed))];
}
