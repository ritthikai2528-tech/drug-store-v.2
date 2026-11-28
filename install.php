<?php
/**
 * ติดตั้งระบบครั้งแรก: สร้างตาราง + บัญชีผู้ดูแลระบบ
 *   ผ่านเว็บ:      เปิด http://<server>/install.php  (ใช้ได้เฉพาะตอนยังไม่มีผู้ใช้ในระบบ)
 *   ผ่าน CLI:      php install.php admin รหัสผ่าน "ชื่อ-นามสกุล"
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

function runSchema(): void
{
    $sql = file_get_contents(__DIR__ . '/database/schema.sql');
    $sql = preg_replace('/^--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', preg_split('/;\s*$/m', $sql))) as $stmt) db()->exec($stmt);
}

function hasUsers(): bool
{
    try { return (int)q('SELECT COUNT(*) FROM users')->fetchColumn() > 0; }
    catch (PDOException) { return false; }
}

function createAdmin(string $u, string $p, string $name): void
{
    q('INSERT INTO users (username,password_hash,name,role) VALUES (?,?,?,"admin")', [$u, password_hash($p, PASSWORD_DEFAULT), $name]);
}

if (PHP_SAPI === 'cli') {
    [$_, $u, $p, $name] = $argv + [null, 'admin', '', 'ผู้ดูแลระบบ'];
    runSchema();
    echo "✔ สร้าง/ตรวจสอบตารางแล้ว\n";
    if (hasUsers()) { echo "ℹ มีผู้ใช้อยู่แล้ว ไม่สร้าง admin ใหม่\n"; exit(0); }
    if (strlen((string)$p) < 6) { fwrite(STDERR, "ใช้: php install.php <username> <password อย่างน้อย 6 ตัว> [ชื่อ]\n"); exit(1); }
    createAdmin($u, $p, $name);
    echo "✔ สร้างผู้ดูแลระบบ '$u' แล้ว\n";
    exit(0);
}

$msg = ''; $done = false;
try {
    if (hasUsers()) {
        $done = true;
        $msg = 'ระบบติดตั้งเรียบร้อยแล้ว (มีผู้ใช้ในระบบ) — เพื่อความปลอดภัยควรลบไฟล์ install.php';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $u = trim($_POST['username'] ?? ''); $p = (string)($_POST['password'] ?? ''); $n = trim($_POST['name'] ?? '');
        if ($u === '' || strlen($p) < 6) $msg = 'กรุณากรอกชื่อผู้ใช้ และรหัสผ่านอย่างน้อย 6 ตัวอักษร';
        else { runSchema(); createAdmin($u, $p, $n ?: 'ผู้ดูแลระบบ'); $done = true; $msg = 'ติดตั้งสำเร็จ! เข้าสู่ระบบได้เลย แล้วลบไฟล์ install.php'; }
    }
} catch (PDOException $e) {
    $msg = 'เชื่อมต่อฐานข้อมูลไม่ได้: ' . htmlspecialchars($e->getMessage()) . ' — ตรวจสอบ config.php';
}
?><!doctype html>
<html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ติดตั้งระบบคลังยา</title>
<style>body{font-family:system-ui,sans-serif;background:#eef2f7;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}
form,.box{background:#fff;padding:28px;border-radius:14px;width:340px;max-width:92vw;box-shadow:0 8px 30px rgba(0,0,0,.08)}
input{width:100%;box-sizing:border-box;padding:10px;margin:6px 0 12px;border:1px solid #cbd5e1;border-radius:8px}
button,a.btn{display:block;text-align:center;width:100%;padding:11px;border:0;border-radius:8px;background:#2563eb;color:#fff;font-weight:600;text-decoration:none;cursor:pointer}
.msg{background:#fef3c7;padding:10px;border-radius:8px;margin-bottom:12px;font-size:14px}</style></head><body>
<?php if ($done): ?>
  <div class="box"><h2>ติดตั้งระบบคลังยา</h2><div class="msg"><?= $msg ?></div><a class="btn" href="index.html">ไปหน้าเข้าสู่ระบบ</a></div>
<?php else: ?>
  <form method="post"><h2>ติดตั้งระบบคลังยา</h2>
    <?php if ($msg): ?><div class="msg"><?= $msg ?></div><?php endif; ?>
    <label>ชื่อผู้ใช้ผู้ดูแลระบบ</label><input name="username" value="admin" required>
    <label>รหัสผ่าน (อย่างน้อย 6 ตัว)</label><input name="password" type="password" minlength="6" required>
    <label>ชื่อ-นามสกุล</label><input name="name" placeholder="ผู้ดูแลระบบ">
    <button>สร้างฐานข้อมูลและบัญชี Admin</button>
  </form>
<?php endif; ?>
</body></html>
