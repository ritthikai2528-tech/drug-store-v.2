<?php
/**
 * แจ้งเตือนสรุปยาใกล้หมดอายุ/ใกล้หมดสต๊อก ไปยัง LINE / Telegram
 * ตั้งใน crontab (ทุกวัน 08:00):   0 8 * * * php /path/to/cron_notify.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/includes/bootstrap.php';

$text = buildDailySummary();
$res = broadcast($text);
echo $text, "\n\n", $res['ok'] ? "✔ ส่งแจ้งเตือนสำเร็จ\n" : '✘ ' . $res['error'] . "\n";
exit($res['ok'] ? 0 : 1);
