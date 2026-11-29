<?php
// จำลอง Supabase REST (แบ่งหน้าด้วย Range + Content-Range) จากไฟล์ CSV เพื่อทดสอบ SupabaseSource
require __DIR__ . '/../migrate/lib_migrate.php';
if (($_SERVER['HTTP_APIKEY'] ?? '') !== 'test-key') { http_response_code(401); exit('{"message":"bad key"}'); }
$t = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$rows = (new CsvSource(getenv('CSV_DIR')))->rows($t);
if ($rows === null) { http_response_code(404); exit('{"code":"PGRST205"}'); }
[$a, $b] = array_map('intval', explode('-', $_SERVER['HTTP_RANGE'] ?? '0-999'));
$b = min($b, $a + 299);                       // ตอบทีละ 300 แถว ทดสอบการวนหน้า
$page = array_slice($rows, $a, $b - $a + 1);
header('Content-Range: ' . $a . '-' . ($a + count($page) - 1) . '/' . (count($rows) + (int)getenv('LIE')));
header('Content-Type: application/json');
echo json_encode($page, JSON_UNESCAPED_UNICODE);
