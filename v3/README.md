# DrugStock v.3 — PHP + MySQL บน Windows (กำลังพัฒนา)

ย้ายระบบคลังยา รพ.สต.ตำบลหนองสองห้อง จาก Google Apps Script + Supabase มาเป็นโปรแกรมบน Windows ในวง LAN
แผนออกแบบทั้งหมด: ดู artifact "แผนระบบคลังยา v.3"

## สถานะ
| ส่วน | สถานะ |
|---|---|
| `database/schema.sql` — 15 ตารางเดิม + sessions + app_kv | ✅ |
| `lib/supa.php` — แปลงคำสั่งแบบ Supabase (PostgREST) ให้ทำงานบน MySQL | ✅ ทดสอบ 27 ข้อ |
| `lib/password.php` — อ่านรหัสผ่านเดิม `h1$…` ได้ แล้วเปลี่ยนเป็น bcrypt | ✅ ตรงกับ code.gs |
| `migrate/` — ย้ายข้อมูลจาก CSV หรือ Supabase + ตรวจผล | ✅ ทดสอบกับข้อมูลจริง |
| ย้าย API ~110 ฟังก์ชันจาก code.gs | ⏳ |
| ปรับ index.html, JHCIS, ตัวติดตั้ง Windows (พอร์ต 8080) | ⏳ |

## ย้ายข้อมูล
```
php migrate/migrate.php --from=csv --dir="C:\DrugStock\import"
set SUPABASE_URL=https://xxxx.supabase.co & set SUPABASE_KEY=...
php migrate/migrate.php --from=supabase --images
```
ตรวจผลอัตโนมัติ 5 ข้อ: จำนวนแถว, ยอดคงเหลือราย Lot, ผลรวมรายเดือน, รหัสยาที่อ้างถึง, รูปแบบรหัสผ่าน
ถ้าไม่ผ่านข้อใด คำสั่งจะจบด้วย exit code 1

## ทดสอบ
```
DS_DB_NAME=... php tests/supa_test.php
```
> ห้าม commit ไฟล์ CSV ข้อมูลจริง (มีโทเค็น LINE และข้อมูลส่วนบุคคล) — .gitignore กันไว้แล้ว
