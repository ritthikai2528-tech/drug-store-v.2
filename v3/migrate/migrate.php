<?php
/**
 * ย้ายข้อมูลจาก Supabase → MySQL (บรรทัดคำสั่ง)
 *
 *   จากไฟล์ CSV ที่ Export ไว้:
 *     php migrate/migrate.php --from=csv --dir="C:\DrugStock\import"
 *
 *   ดึงจาก Supabase โดยตรง (ใส่คีย์ทาง environment จะไม่ค้างในประวัติคำสั่ง):
 *     set SUPABASE_URL=https://xxxx.supabase.co
 *     set SUPABASE_KEY=eyJ...
 *     php migrate/migrate.php --from=supabase
 *
 *   ตัวเลือกเพิ่ม:  --fresh   ล้างข้อมูลในตารางปลายทางก่อนนำเข้า
 *                  --images  ดาวน์โหลดรูปจาก Google Drive มาเก็บในเครื่อง
 *                  --json=report.json  บันทึกรายงานตรวจผล
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/lib_migrate.php';

$opt = getopt('', ['from:', 'dir:', 'url:', 'key:', 'fresh', 'images', 'json:']);
$from = $opt['from'] ?? '';
try {
    $src = match ($from) {
        'csv' => new CsvSource($opt['dir'] ?? throw new InvalidArgumentException('ต้องระบุ --dir')),
        'supabase' => new SupabaseSource(
            $opt['url'] ?? getenv('SUPABASE_URL') ?: throw new InvalidArgumentException('ต้องระบุ SUPABASE_URL'),
            $opt['key'] ?? getenv('SUPABASE_KEY') ?: throw new InvalidArgumentException('ต้องระบุ SUPABASE_KEY')),
        default => throw new InvalidArgumentException('ใช้ --from=csv หรือ --from=supabase'),
    };
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

$log = fn(string $m) => print("  · $m\n");
echo "▶ ต้นทาง: {$src->label()}\n";
$t0 = microtime(true);
try {
    $rep = migrate_import($src, isset($opt['fresh']), $log);
} catch (Throwable $e) {
    fwrite(STDERR, "\n❌ ย้ายข้อมูลไม่สำเร็จ: " . $e->getMessage() . "\n   ข้อมูลในฐานข้อมูลใหม่ไม่ถูกเปลี่ยนสำหรับตารางที่ล้มเหลว แก้ปัญหาแล้วรันใหม่ได้เลย\n");
    exit(1);
}
foreach ($rep['warnings'] as $w) echo "  ⚠ $w\n";

echo "\n▶ ตรวจผล\n";
$ver = migrate_verify($rep['sourceRows']);
foreach ($ver['checks'] as $c) {
    echo ($c['ok'] ? '  ✔ ' : '  ✘ ') . $c['name'] . "\n";
    foreach ($c['detail'] as $d) echo "      $d\n";
}

if (isset($opt['images'])) {
    echo "\n▶ ดาวน์โหลดรูปจาก Google Drive\n";
    $cfg = ds_config();
    $img = migrate_images($cfg['data_dir'] . '/uploads', rtrim($cfg['base_url'] ?: '', '/') . '/uploads', $log);
    echo "  ✔ ดาวน์โหลด {$img['downloaded']} รูป" . ($img['failed'] ? ', ไม่สำเร็จ ' . count($img['failed']) . ' รูป' : '') . "\n";
}

if (!empty($opt['json'])) {
    unset($rep['sourceRows']);
    file_put_contents($opt['json'], json_encode(['import' => $rep, 'verify' => $ver], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
printf("\n%s  (%.1f วินาที)\n", $ver['ok'] ? '✅ ย้ายข้อมูลสำเร็จ ตรวจผลผ่านทุกข้อ' : '❌ ตรวจผลไม่ผ่าน ยังไม่ควรเปิดใช้งาน', microtime(true) - $t0);
exit($ver['ok'] ? 0 : 1);
