# ระบบคลังยา รพ.สต. (drug-store-v.2) — PHP + MySQL

ระบบบริหารคลังยา รับเข้า / เบิกจ่าย / ย้ายคลัง / คืน / ชำรุด ตัดสต๊อกแบบ **FEFO** (หมดอายุก่อนจ่ายก่อน)
พร้อม Dashboard, รายงานรายเดือน, คำนวณเบิกเดือนหน้า, แจ้งเตือน LINE/Telegram และอ่านใบส่งของด้วย AI (Gemini)

> เวอร์ชันนี้ย้ายแบ็กเอนด์จาก **Google Apps Script + Google Sheets** มาเป็น **PHP 8 + MySQL/MariaDB**
> หน้าเว็บ (`index.html`, `app.js`, `style.css`) ใช้ของเดิมเกือบทั้งหมด เปลี่ยนเฉพาะ `gas()` ให้เรียก `api.php` แทน `google.script.run`

## โครงสร้างไฟล์

| ไฟล์ | หน้าที่ |
|---|---|
| `index.html`, `app.js`, `style.css` | หน้าเว็บ (Frontend) |
| `api.php` | API หลัก — รับ `{"fn": "...", "args": [...]}` แล้วตอบ JSON (ชื่อฟังก์ชันเดิมจาก Apps Script) |
| `includes/bootstrap.php` | เชื่อมต่อฐานข้อมูล, session, ตั้งค่า, ตัวช่วยคำนวณสต๊อก, ส่ง LINE/Telegram |
| `database/schema.sql` | โครงสร้างตาราง `users`, `medicines`, `transactions`, `settings` |
| `install.php` | ติดตั้งครั้งแรก (สร้างตาราง + บัญชี Admin) |
| `cron_notify.php` | สคริปต์แจ้งเตือนรายวันผ่าน cron |
| `config.sample.php` | ตัวอย่างค่าการเชื่อมต่อฐานข้อมูล (คัดลอกเป็น `config.php`) |
| `uploads/` | เก็บรูปยา / รูปผู้ใช้ / โลโก้ (ห้ามรันสคริปต์) |
| `Dockerfile`, `docker-compose.yml` | รันทั้งระบบด้วย Docker |

## การติดตั้ง

### แบบที่ 1: Docker (ง่ายที่สุด)
```bash
docker compose up -d
```
เปิด `http://localhost:8080/install.php` ตั้งชื่อผู้ใช้/รหัสผ่าน Admin แล้วเข้าสู่ระบบที่ `http://localhost:8080`

### แบบที่ 2: เว็บโฮสติ้ง / XAMPP / AppServ (PHP 8.1+ และ MySQL 5.7+ หรือ MariaDB 10.3+)
1. อัปโหลดไฟล์ทั้งหมดไปที่โฟลเดอร์เว็บ เช่น `htdocs/drugstore`
2. สร้างฐานข้อมูล (utf8mb4) และผู้ใช้ฐานข้อมูล เช่นผ่าน phpMyAdmin
   ```sql
   CREATE DATABASE drugstore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'drugstore'@'localhost' IDENTIFIED BY 'รหัสผ่านที่แข็งแรง';
   GRANT ALL ON drugstore.* TO 'drugstore'@'localhost';
   ```
3. คัดลอก `config.sample.php` → `config.php` แล้วแก้ `db_host`, `db_name`, `db_user`, `db_pass`
4. เปิด `http://<เซิร์ฟเวอร์>/drugstore/install.php` สร้างบัญชี Admin
   (หรือใช้ CLI: `php install.php admin รหัสผ่าน "ชื่อ-นามสกุล"`)
5. **ลบไฟล์ `install.php`** หลังติดตั้งเสร็จ
6. ให้สิทธิ์เขียนโฟลเดอร์ `uploads/` แก่เว็บเซิร์ฟเวอร์ (`chown -R www-data uploads`)
7. (ไม่บังคับ) ตั้ง cron แจ้งเตือนทุกวัน 08:00
   ```
   0 8 * * * php /var/www/html/drugstore/cron_notify.php
   ```

> ใช้ Nginx? ให้ปิดการเข้าถึง `includes/`, `database/`, `config.php` และห้ามรัน PHP ใน `uploads/` (Apache ใช้ `.htaccess` ที่มีให้แล้ว)

## หลักการคำนวณสต๊อก

สต๊อกไม่ได้เก็บเป็นตัวเลขตายตัว แต่คำนวณจากตาราง `transactions` ทุกครั้ง แยกตาม **ยา × คลัง × Lot × วันหมดอายุ**

| ประเภท | ผล | ความหมาย |
|---|---|---|
| `IN` | + | รับยาเข้าคลัง |
| `RETURN_GOOD` | + | คืนยา (สภาพดี) |
| `TRANSFER_IN` | + | ย้ายเข้าคลังนอก |
| `OUT` | − | เบิกจ่าย |
| `DEFECT` | − | ชำรุด/หมดอายุ |
| `RETURN_DEFECT` | − | คืนยา (ชำรุด) |
| `TRANSFER_OUT` | − | ย้ายออกจากคลังใน |

- เบิกจ่าย/ย้ายคลัง โดยไม่ระบุ Lot → ระบบตัดแบบ FEFO อัตโนมัติ (อาจแยกเป็นหลายแถวตาม Lot)
- ทุกการตัดสต๊อกทำใน DB transaction และล็อกแถวยา (`SELECT … FOR UPDATE`) ป้องกันตัดซ้อนจากหลายเครื่อง
- แก้ไข/ลบรายการที่จะทำให้ Lot ใดติดลบ จะถูกปฏิเสธ
- ย้ายคลังสร้างรายการคู่ (`pair_id`) ลบรายการหนึ่งจะลบคู่ของมันด้วย

## ความปลอดภัย
- รหัสผ่านเก็บแบบ `password_hash` (bcrypt) — รวมถึง "รหัสผ่านยืนยันตัวตน Admin" ในหน้าตั้งค่า
- ล็อกอินด้วย PHP session (cookie `HttpOnly`, `SameSite=Lax`)
- ฟังก์ชันจัดการผู้ใช้ / ตั้งค่า / รีเซ็ตสต๊อก / ลบยา ใช้ได้เฉพาะ Admin
- ค่าลับ (LINE token, Gemini key ฯลฯ) ไม่ถูกส่งให้ผู้ใช้ทั่วไป
- อัปโหลดรับเฉพาะไฟล์รูปจริง (ตรวจด้วย `getimagesize`) และตั้งชื่อไฟล์แบบสุ่ม

## ย้ายข้อมูลจาก Google Sheets เดิม
ส่งออกแต่ละชีตเป็น CSV แล้ว import เข้าตาราง `medicines` ผ่าน phpMyAdmin
จากนั้นใช้เมนู **เริ่มต้นสต๊อกใหม่ → นำเข้าไฟล์ CSV ยอดยกมา** (คอลัมน์ `id`/`รหัส`, `ชื่อยา`, `หน่วย`, `คงเหลือ`)
หรือ **รับยาเข้าคลัง → Template CSV** เพื่อบันทึกยอดยกมาแยก Lot
