<?php
// ทดสอบชั้น supa.php กับ MariaDB จริง:  DS_DB_NAME=dsv3 php tests/supa_test.php
declare(strict_types=1);
require __DIR__ . '/../lib/supa.php';
$fail = 0; $n = 0;
function ok($cond, string $name) { global $fail, $n; $n++; if (!$cond) { $fail++; echo "✘ $name\n"; } }
function d($r) { if (!$r['ok']) { echo "  ! {$r['message']}\n"; } return $r['data'] ?? []; }

ds_db()->exec('DELETE FROM transactions; DELETE FROM audit_log; DELETE FROM temperature_logs; DELETE FROM users');

// insert + return representation + type conversion
$r = d(supa_fetch('transactions', 'POST', [
  ['id'=>'T1','type'=>'IN','medicineId'=>'M1','lot'=>'A','expDate'=>'2027-01-31','qty'=>10,'date'=>'2026-11-01','location'=>'คลังใน','price'=>'1.5','createdAt'=>'2026-11-22 03:49:35.447741+00'],
  ['id'=>'T2','type'=>'OUT','medicineId'=>'M1','lot'=>'A','qty'=>3,'date'=>'2026-11-05','location'=>'คลังนอก','note'=>null],
  ['id'=>'T3','type'=>'IN','medicineId'=>'M2','lot'=>'','qty'=>'7','date'=>'2026-10-30','location'=>'คลังใน'],
]));
ok(count($r) === 3, 'insert returns 3 rows');
$t1 = array_values(array_filter($r, fn($x)=>$x['id']==='T1'))[0];
ok($t1['qty'] === 10 && $t1['price'] === 1.5, 'numeric → JSON number');
ok($t1['createdAt'] === '2026-11-22T03:49:35.447741+00:00', 'timestamptz round-trip UTC: '.$t1['createdAt']);
ok($t1['expDate'] === '2027-01-31', 'date');

// filters
ok(count(d(supa_fetch('transactions?select=id&type=eq.IN'))) === 2, 'eq');
ok(count(d(supa_fetch('transactions?select=id&type=eq.in'))) === 0, 'eq is case-sensitive like Postgres');
ok(count(d(supa_fetch('transactions?select=id&date=gte.2026-11-01&date=lte.2026-11-30'))) === 2, 'gte/lte range');
ok(count(d(supa_fetch('transactions?select=id&id=in.(T1,T3,ZZ)'))) === 2, 'in()');
ok(count(d(supa_fetch('transactions?select=id&expDate=is.null'))) === 2, 'is.null');
ok(count(d(supa_fetch('transactions?select=id&expDate=not.is.null'))) === 1, 'not.is.null');
ok(count(d(supa_fetch('transactions?select=id&location=eq.' . rawurlencode('คลังนอก')))) === 1, 'thai url-encoded value');
$o = d(supa_fetch('transactions?select=id,date&order=date.desc,id.desc&limit=2'));
ok(array_column($o,'id') === ['T2','T1'], 'order desc + limit');
ok(array_column(d(supa_fetch('transactions?select=id&order=expDate.asc')),'id')[0] === 'T1', 'nulls last on asc');
$a = d(supa_fetch('transactions?select=txid:id&id=eq.T1'));
ok(($a[0]['txid'] ?? null) === 'T1', 'alias in select');
ok(!supa_fetch('transactions?select=nope')['ok'], 'unknown column rejected');
ok(!supa_fetch("transactions?select=id&id=eq.T1'%20OR%201=1")['ok'] || count(d(supa_fetch("transactions?select=id&id=eq.T1'%20OR%201=1")))===0, 'injection is just a value');

// patch / delete
$p = d(supa_fetch('transactions?id=eq.T2', 'PATCH', ['status'=>'deleted','note'=>'x']));
ok(count($p) === 1 && $p[0]['status'] === 'deleted', 'patch returns updated row');
ok(!supa_fetch('transactions', 'PATCH', ['status'=>'x'])['ok'], 'patch without filter refused');
$del = d(supa_fetch('transactions?id=eq.T3', 'DELETE'));
ok(count($del) === 1 && $del[0]['id'] === 'T3', 'delete returns deleted row');

// upsert merge + ignore
d(supa_fetch('transactions', 'POST', ['id'=>'T1','type'=>'IN','medicineId'=>'M1','qty'=>99], true));
ok(d(supa_fetch('transactions?select=qty&id=eq.T1'))[0]['qty'] === 99, 'upsert merge updates');
d(supa_fetch('transactions', 'POST', ['id'=>'T1','type'=>'IN','medicineId'=>'M1','qty'=>5], 'ignore'));
ok(d(supa_fetch('transactions?select=qty&id=eq.T1'))[0]['qty'] === 99, 'upsert ignore keeps');
ok(!supa_fetch('transactions', 'POST', ['id'=>'T1','type'=>'IN'])['ok'], 'plain insert duplicate → error 409');

// auto-increment + bool
$al = d(supa_fetch('audit_log', 'POST', ['username'=>'rit','action'=>'login','ok'=>true]));
ok(is_int($al[0]['id']) && $al[0]['ok'] === true, 'auto id + bool');

// temperature unique slot (generated column)
$tl = ['id'=>'L1','logType'=>'fridge','logDate'=>'2026-11-01','period'=>'เช้า','locationName'=>' ตู้ยา ','temperature'=>4.5];
d(supa_fetch('temperature_logs','POST',$tl));
ok(!supa_fetch('temperature_logs','POST',['id'=>'L2']+$tl)['ok'], 'temperature slot unique');
ok(d(supa_fetch('temperature_logs?select=*&id=eq.L1'))[0]['temperature'] === 4.5 && !isset(d(supa_fetch('temperature_logs?select=*&id=eq.L1'))[0]['slotKey']), 'decimal + hidden generated col');

// users bool from text 'true' and ilike
d(supa_fetch('users','POST',['id'=>'U1','username'=>'Rit','password'=>'x','active'=>'true']));
ok(d(supa_fetch('users?select=active&id=eq.U1'))[0]['active'] === true, "'true' text → bool");
ok(count(d(supa_fetch('users?select=id&username=ilike.*ri*'))) === 1, 'ilike case-insensitive');

echo ($fail ? "FAILED $fail/$n\n" : "ALL $n PASSED\n");
exit($fail ? 1 : 0);
