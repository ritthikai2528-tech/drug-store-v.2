-- ระบบคลังยา รพ.สต. — โครงสร้างฐานข้อมูล MySQL / MariaDB
-- ใช้ได้กับ MySQL 5.7+ / MariaDB 10.3+  (utf8mb4 รองรับภาษาไทยและอีโมจิ)

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(64)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  name          VARCHAR(255) NOT NULL DEFAULT '',
  role          ENUM('admin','user') NOT NULL DEFAULT 'user',
  phone         VARCHAR(32)  NOT NULL DEFAULT '',
  email         VARCHAR(255) NOT NULL DEFAULT '',
  image_url     VARCHAR(1024) NOT NULL DEFAULT '',
  active        TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS medicines (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code13       VARCHAR(32)   NOT NULL DEFAULT '',
  name_th      VARCHAR(255)  NOT NULL,
  name_en      VARCHAR(255)  NOT NULL DEFAULT '',
  category     VARCHAR(64)   NOT NULL DEFAULT 'ยา',
  unit         VARCHAR(32)   NOT NULL DEFAULT 'เม็ด',
  price        DECIMAL(12,2) NOT NULL DEFAULT 0,
  unit_per_box INT UNSIGNED  NOT NULL DEFAULT 1,
  min_stock    INT           NOT NULL DEFAULT 0,
  description  TEXT          NULL,
  image_url1   VARCHAR(1024) NOT NULL DEFAULT '',
  image_url2   VARCHAR(1024) NOT NULL DEFAULT '',
  created_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_code13 (code13),
  KEY idx_name_th (name_th)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ทุกการเคลื่อนไหวของสต๊อกเป็น 1 แถว ยอดคงเหลือ = ผลรวมแบบมีเครื่องหมาย
--   + IN, RETURN_GOOD, TRANSFER_IN
--   - OUT, DEFECT, RETURN_DEFECT, TRANSFER_OUT
CREATE TABLE IF NOT EXISTS transactions (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type        ENUM('IN','OUT','RETURN_GOOD','RETURN_DEFECT','DEFECT','TRANSFER_IN','TRANSFER_OUT') NOT NULL,
  medicine_id INT UNSIGNED  NOT NULL,
  location    VARCHAR(32)   NOT NULL DEFAULT 'คลังใน',
  lot         VARCHAR(64)   NOT NULL DEFAULT '',
  exp_date    DATE          NULL,
  qty         INT           NOT NULL,
  price       DECIMAL(12,2) NOT NULL DEFAULT 0,
  tx_date     DATE          NOT NULL,
  note        VARCHAR(1024) NOT NULL DEFAULT '',
  request_by  VARCHAR(255)  NOT NULL DEFAULT '',
  received_by VARCHAR(255)  NOT NULL DEFAULT '',
  defect_type VARCHAR(255)  NOT NULL DEFAULT '',
  image_url   VARCHAR(1024) NOT NULL DEFAULT '',
  pair_id     INT UNSIGNED  NULL COMMENT 'การย้ายคลัง: id ของรายการคู่กัน (TRANSFER_OUT ↔ TRANSFER_IN)',
  created_by  INT UNSIGNED  NULL,
  created_at  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_med_loc (medicine_id, location, lot, exp_date),
  KEY idx_date (tx_date),
  CONSTRAINT fk_tx_medicine FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  `key`   VARCHAR(64) PRIMARY KEY,
  `value` MEDIUMTEXT  NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (`key`,`value`) VALUES
  ('storeName',   'คลังยา รพ.สต.หนองสองห้อง'),
  ('storeAddress','ต.หนองสองห้อง อ.บ้านแพ้ว จ.สมุทรสาคร'),
  ('notifyDays',  '7,14,30'),
  ('notifyAdminActive','TRUE'),
  ('notifyGroupActive','TRUE'),
  ('creditText',  'Credit By Ritwet_hospital_DrugStock');
