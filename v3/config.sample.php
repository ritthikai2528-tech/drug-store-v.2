<?php
// คัดลอกไฟล์นี้เป็น config.php แล้วแก้รหัสผ่านฐานข้อมูลให้ตรงกับที่ตั้งไว้
return [
    'db_host'  => '127.0.0.1',
    'db_port'  => '3306',
    'db_name'  => 'drugstock',
    'db_user'  => 'drugstock',
    'db_pass'  => 'ใส่รหัสผ่านฐานข้อมูลที่นี่',
    'base_url' => 'http://drugstock:8080',   // ที่อยู่ที่เครื่องลูกใช้เปิดระบบ
    'data_dir' => 'C:/DrugStock/data',       // เก็บรูป รายงาน และไฟล์สำรอง
];
