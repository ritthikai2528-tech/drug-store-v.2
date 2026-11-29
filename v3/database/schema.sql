-- ============================================================
--  DrugStock v.3 — MySQL / MariaDB schema
--  รพ.สต.ตำบลหนองสองห้อง · Credit By Ritwet_hospital_DrugStock
--
--  หลักการ: ชื่อตารางและชื่อคอลัมน์เหมือน Supabase เดิมทุกตัว (รวมตัวพิมพ์ใหญ่/เล็ก)
--  เพื่อให้ย้ายข้อมูลแบบ 1:1 และโค้ดเดิมที่อ้างชื่อฟิลด์ทำงานต่อได้
--  เวลา (timestamptz เดิม) เก็บเป็น DATETIME(6) แบบ UTC
--  ต้องการ MariaDB 10.6+ หรือ MySQL 8.0+
-- ============================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `settings` (
  `key`   VARCHAR(100) NOT NULL PRIMARY KEY,
  `value` MEDIUMTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ชื่อผู้ใช้ซ้ำได้ (ระบบเดิมตรวจรหัสผ่านกับทุกคนที่ชื่อตรงกัน)
CREATE TABLE IF NOT EXISTS `users` (
  `id`       VARCHAR(40)  NOT NULL PRIMARY KEY,
  `username` VARCHAR(100) NOT NULL DEFAULT '',
  `password` VARCHAR(255) NOT NULL DEFAULT '',
  `name`     VARCHAR(255) NOT NULL DEFAULT '',
  `role`     VARCHAR(20)  NOT NULL DEFAULT 'user',
  `phone`    VARCHAR(50)  NOT NULL DEFAULT '',
  `email`    VARCHAR(255) NOT NULL DEFAULT '',
  `imageUrl` VARCHAR(1024) NOT NULL DEFAULT '',
  `active`   TINYINT(1)   NOT NULL DEFAULT 1,
  KEY `idx_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sessions` (
  `token`      CHAR(64)    NOT NULL PRIMARY KEY,
  `userId`     VARCHAR(40) NOT NULL,
  `username`   VARCHAR(100) NOT NULL DEFAULT '',
  `name`       VARCHAR(255) NOT NULL DEFAULT '',
  `role`       VARCHAR(20) NOT NULL,
  `createdAt`  DATETIME(6) NOT NULL,
  `expiresAt`  DATETIME(6) NOT NULL,
  `ip`         VARCHAR(64) NOT NULL DEFAULT '',
  KEY `idx_sessions_exp` (`expiresAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- code13 ซ้ำได้ (ข้อมูลจริงมี DTP, JE ซ้ำ)
CREATE TABLE IF NOT EXISTS `medicines` (
  `id`          VARCHAR(40)   NOT NULL PRIMARY KEY,
  `code13`      VARCHAR(64)   NOT NULL DEFAULT '',
  `nameTH`      VARCHAR(255)  NOT NULL DEFAULT '',
  `nameEN`      VARCHAR(255)  NOT NULL DEFAULT '',
  `category`    VARCHAR(64)   NOT NULL DEFAULT 'ยา',
  `unit`        VARCHAR(32)   NOT NULL DEFAULT '',
  `price`       DECIMAL(14,4) NOT NULL DEFAULT 0,
  `unitPerBox`  DECIMAL(14,3) NOT NULL DEFAULT 1,
  `minStock`    DECIMAL(14,3) NOT NULL DEFAULT 0,
  `imageUrl1`   VARCHAR(1024) NOT NULL DEFAULT '',
  `imageUrl2`   VARCHAR(1024) NOT NULL DEFAULT '',
  `description` TEXT NULL,
  KEY `idx_med_code13` (`code13`),
  KEY `idx_med_name` (`nameTH`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ทุกการเคลื่อนไหวของสต๊อก (+ IN, RETURN_GOOD, ADJUST_IN / − OUT, DIRECT_DISPENSE,
-- INNER_TO_OUTER, OUTER_DISPENSE, DEFECT, RETURN_DEFECT, ADJUST_OUT / 0 BORROW_REQUEST)
CREATE TABLE IF NOT EXISTS `transactions` (
  `id`         VARCHAR(40)   NOT NULL PRIMARY KEY,
  `type`       VARCHAR(32)   NOT NULL,
  `medicineId` VARCHAR(40)   NOT NULL DEFAULT '',
  `nameTH`     VARCHAR(255)  NOT NULL DEFAULT '',
  `lot`        VARCHAR(100)  NOT NULL DEFAULT '',
  `expDate`    DATE          NULL,
  `qty`        DECIMAL(14,3) NOT NULL DEFAULT 0,
  `date`       DATE          NULL,
  `note`       MEDIUMTEXT    NULL,
  `requestBy`  VARCHAR(255)  NOT NULL DEFAULT '',
  `receivedBy` VARCHAR(255)  NOT NULL DEFAULT '',
  `price`      DECIMAL(14,4) NOT NULL DEFAULT 0,
  `totalPrice` DECIMAL(16,4) NOT NULL DEFAULT 0,
  `imageUrl`   VARCHAR(1024) NOT NULL DEFAULT '',
  `status`     VARCHAR(32)   NOT NULL DEFAULT '',
  `condition`  VARCHAR(64)   NOT NULL DEFAULT '',
  `defectType` VARCHAR(255)  NOT NULL DEFAULT '',
  `location`   VARCHAR(32)   NOT NULL DEFAULT 'คลังใน',
  `createdAt`  DATETIME(6)   NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY `idx_tx_med` (`medicineId`, `location`, `lot`),
  KEY `idx_tx_date` (`date`),
  KEY `idx_tx_type` (`type`, `date`),
  KEY `idx_tx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `temperature_logs` (
  `id`             VARCHAR(40)  NOT NULL PRIMARY KEY,
  `logType`        VARCHAR(32)  NOT NULL,
  `logDate`        DATE         NOT NULL,
  `period`         VARCHAR(32)  NULL,
  `logTime`        VARCHAR(16)  NULL,
  `locationName`   VARCHAR(255) NULL,
  `channel`        VARCHAR(64)  NULL,
  `temperature`    DECIMAL(8,2) NULL,
  `humidity`       DECIMAL(8,2) NULL,
  `tempMin`        DECIMAL(8,2) NULL,
  `tempMax`        DECIMAL(8,2) NULL,
  `tempStatus`     VARCHAR(32)  NULL,
  `humidityStatus` VARCHAR(32)  NULL,
  `status`         VARCHAR(32)  NULL,
  `recorder`       VARCHAR(255) NULL,
  `checker`        VARCHAR(255) NULL,
  `note`           TEXT         NULL,
  `createdAt`      DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updatedAt`      DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  -- เท่ากับ unique index lower(btrim(...)) ของเดิม: กันบันทึกซ้ำช่วงเวลาเดียวกัน
  `slotKey` VARCHAR(400) AS (CONCAT_WS('|', LOWER(TRIM(COALESCE(`logType`,''))), LOWER(TRIM(COALESCE(`locationName`,''))),
                                       `logDate`, LOWER(TRIM(COALESCE(`period`,''))))) STORED,
  UNIQUE KEY `uq_temperature_logs_slot` (`slotKey`),
  KEY `idx_temperature_logs_date` (`logDate`),
  KEY `idx_temperature_logs_type` (`logType`),
  KEY `idx_temperature_logs_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `calendar_events` (
  `id`        VARCHAR(40)  NOT NULL PRIMARY KEY,
  `title`     VARCHAR(500) NOT NULL,
  `eventDate` DATE         NOT NULL,
  `startTime` VARCHAR(16)  NULL,
  `endTime`   VARCHAR(16)  NULL,
  `category`  VARCHAR(64)  NULL DEFAULT 'other',
  `note`      TEXT         NULL,
  `createdBy` VARCHAR(255) NULL,
  `updatedBy` VARCHAR(255) NULL,
  `createdAt` DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updatedAt` DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY `idx_calendar_events_date` (`eventDate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jhcis_receive_staging` (
  `source_key`   VARCHAR(255) NOT NULL PRIMARY KEY,
  `pcucode`      VARCHAR(16)  NULL,
  `receiveno`    INT          NULL,
  `receive_date` DATE         NULL,
  `receitype`    VARCHAR(32)  NULL,
  `doc_no_real`  VARCHAR(100) NULL,
  `company`      VARCHAR(255) NULL,
  `drugcode`     VARCHAR(64)  NULL,
  `drugname`     VARCHAR(255) NULL,
  `lot`          VARCHAR(100) NULL,
  `exp_date`     DATE         NULL,
  `qty`          DECIMAL(14,3) NULL,
  `cost`         DECIMAL(14,4) NULL,
  `remark`       TEXT         NULL,
  `unit`         VARCHAR(32)  NULL,
  `status`       VARCHAR(32)  NULL DEFAULT 'pending',
  `synced_at`    DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  `handled_at`   DATETIME(6)  NULL,
  `handled_by`   VARCHAR(255) NULL,
  KEY `idx_jhcis_stg_status` (`status`, `receive_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jhcis_dispense_daily` (
  `pcucode`   VARCHAR(16)  NOT NULL,
  `day`       DATE         NOT NULL,
  `drugcode`  VARCHAR(64)  NOT NULL,
  `drugname`  VARCHAR(255) NULL,
  `unit`      VARCHAR(32)  NULL,
  `qty`       DECIMAL(14,3) NULL,
  `visits`    INT          NULL,
  `synced_at` DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`pcucode`, `day`, `drugcode`),
  KEY `idx_jhcis_disp_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `medicine_fix_log` (
  `log_id`      VARCHAR(40)  NOT NULL PRIMARY KEY,
  `changed_at`  DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  `changed_by`  VARCHAR(255) NULL,
  `med_id`      VARCHAR(40)  NULL,
  `name_th`     VARCHAR(255) NULL,
  `field`       VARCHAR(64)  NULL,
  `old_value`   TEXT         NULL,
  `new_value`   TEXT         NULL,
  `source`      VARCHAR(64)  NULL,
  `note`        TEXT         NULL,
  `reverted_at` DATETIME(6)  NULL,
  `reverted_by` VARCHAR(255) NULL,
  KEY `idx_medfix_at` (`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `deleted_transactions` (
  `arch_id`     VARCHAR(40)  NOT NULL PRIMARY KEY,
  `tx_id`       VARCHAR(40)  NULL,
  `deleted_at`  DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  `deleted_by`  VARCHAR(255) NULL,
  `forced`      TINYINT(1)   NULL DEFAULT 0,
  `tx_type`     VARCHAR(32)  NULL,
  `medicine_id` VARCHAR(40)  NULL,
  `name_th`     VARCHAR(255) NULL,
  `location`    VARCHAR(32)  NULL,
  `lot`         VARCHAR(100) NULL,
  `qty`         DECIMAL(14,3) NULL,
  `tx_date`     VARCHAR(32)  NULL,
  `data`        JSON         NULL,
  `restored_at` DATETIME(6)  NULL,
  `restored_by` VARCHAR(255) NULL,
  KEY `idx_deleted_tx_at` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id`       BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `at`       DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  `username` VARCHAR(100) NULL,
  `name`     VARCHAR(255) NULL,
  `role`     VARCHAR(20)  NULL,
  `action`   VARCHAR(100) NULL,
  `target`   VARCHAR(500) NULL,
  `detail`   TEXT         NULL,
  `ok`       TINYINT(1)   NULL,
  KEY `idx_audit_at` (`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `herb_rules` (
  `no`          INT          NOT NULL PRIMARY KEY,
  `code`        VARCHAR(64)  NULL,
  `name`        VARCHAR(255) NULL,
  `family`      VARCHAR(255) NULL,
  `min_qty`     DECIMAL(14,3) NULL,
  `max_qty`     DECIMAL(14,3) NULL,
  `qty_unit`    VARCHAR(32)  NULL,
  `course_days` INT          NULL,
  `price_text`  VARCHAR(255) NULL,
  `pack_mg`     DECIMAL(14,3) NULL,
  `pack_unit`   VARCHAR(32)  NULL,
  `pack_mg2`    DECIMAL(14,3) NULL,
  `pack_unit2`  VARCHAR(32)  NULL,
  `note`        TEXT         NULL,
  `active`      TINYINT(1)   NULL DEFAULT 1,
  `updated_at`  DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_by`  VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `herb_map` (
  `drugcode`   VARCHAR(64)  NOT NULL PRIMARY KEY,
  `drugname`   VARCHAR(255) NULL,
  `unit`       VARCHAR(32)  NULL,
  `info`       TEXT         NULL,
  `uses`       INT          NULL DEFAULT 0,
  `last_used`  DATE         NULL,
  `is_herb`    TINYINT(1)   NULL,
  `rule_no`    INT          NULL,
  `synced_at`  DATETIME(6)  NULL,
  `updated_at` DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_by` VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `herb_dispense` (
  `row_key`    VARCHAR(255) NOT NULL PRIMARY KEY,
  `pcucode`    VARCHAR(16)  NULL,
  `visitno`    BIGINT       NULL,
  `visit_date` DATE         NULL,
  `pid`        VARCHAR(32)  NULL,
  `pname`      VARCHAR(255) NULL,
  `birth`      DATE         NULL,
  `sex`        VARCHAR(8)   NULL,
  `drugcode`   VARCHAR(64)  NULL,
  `qty`        DECIMAL(14,3) NULL,
  `synced_at`  DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY `idx_herb_disp_pid` (`pid`, `drugcode`, `visit_date`),
  KEY `idx_herb_disp_date` (`visit_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `drug_stats_doc` (
  `id`         VARCHAR(100) NOT NULL PRIMARY KEY,
  `pcucode`    VARCHAR(16)  NULL,
  `data`       LONGTEXT     NULL,
  `updated_at` DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ค่าระบบที่เดิมเก็บใน PropertiesService / CacheService ของ Apps Script
CREATE TABLE IF NOT EXISTS `app_kv` (
  `k`         VARCHAR(190) NOT NULL PRIMARY KEY,
  `v`         MEDIUMTEXT   NULL,
  `expiresAt` DATETIME(6)  NULL,
  KEY `idx_kv_exp` (`expiresAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
