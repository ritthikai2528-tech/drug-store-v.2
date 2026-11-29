<?php
/**
 * รหัสผ่าน: อ่านได้ทั้ง 3 รูปแบบ
 *   1) h1$<รอบ>$<เกลือ>$<sha256>  — รูปแบบเดิมจาก code.gs (pwHash_)
 *   2) bcrypt ($2y$...)            — รูปแบบใหม่ของระบบ v.3
 *   3) ข้อความธรรมดา                — ข้อมูลเก่าที่ยังไม่แปลง
 * เมื่อล็อกอินสำเร็จด้วยแบบ 1 หรือ 3 ระบบจะเปลี่ยนเป็น bcrypt ให้อัตโนมัติ (ds_pw_needs_upgrade)
 */
declare(strict_types=1);

function ds_pw_legacy_hash(string $pw, string $salt, int $iter): string
{
    $h = hash('sha256', $salt . ':' . $pw);
    for ($i = 1; $i < $iter; $i++) $h = hash('sha256', $h . $salt . $pw);
    return $h;
}

function ds_pw_is_legacy(string $stored): bool
{
    return (bool)preg_match('/^h1\$\d{1,4}\$[0-9a-f]{16}\$[0-9a-f]{64}$/', $stored);
}

function ds_pw_verify(string $pw, ?string $stored): bool
{
    $pw = trim($pw);
    $stored = (string)$stored;
    if ($stored === '') return false;
    if (ds_pw_is_legacy($stored)) {
        [, $iter, $salt, $hash] = explode('$', $stored);
        $iter = min(max((int)$iter ?: 1, 1), 2000);
        return hash_equals($hash, ds_pw_legacy_hash($pw, $salt, $iter));
    }
    if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$argon2')) return password_verify($pw, $stored);
    return hash_equals(trim($stored), $pw);
}

function ds_pw_make(string $pw): string
{
    return password_hash(trim($pw), PASSWORD_BCRYPT);
}

function ds_pw_needs_upgrade(string $stored): bool
{
    return !str_starts_with($stored, '$2y$') || password_needs_rehash($stored, PASSWORD_BCRYPT);
}
