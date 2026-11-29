<?php
/**
 * คัดลอกไฟล์นี้เป็น config.php แล้วแก้ค่าให้ตรงกับเซิร์ฟเวอร์ของคุณ
 * (ค่าทุกตัวสามารถกำหนดผ่าน environment variable ได้ด้วย เช่นใน Docker)
 */
return [
    'db_host'    => getenv('DB_HOST') ?: '127.0.0.1',
    'db_port'    => getenv('DB_PORT') ?: '3306',
    'db_name'    => getenv('DB_NAME') ?: 'drugstore',
    'db_user'    => getenv('DB_USER') ?: 'drugstore',
    'db_pass'    => getenv('DB_PASS') ?: 'change-me',

    // URL เต็มของโฟลเดอร์ระบบ (ใช้สร้างลิงก์รูปภาพ) เว้นว่างให้ระบบเดาจาก request
    'base_url'   => getenv('BASE_URL') ?: '',

    // ขนาดไฟล์รูปสูงสุดที่อัปโหลดได้ (ไบต์)
    'max_upload' => 5 * 1024 * 1024,

    'timezone'   => 'Asia/Bangkok',
];
