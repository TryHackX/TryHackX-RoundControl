-- The database `mailserver`: tables of Postfix and Dovecot, tables of the panel, procedures, the view of the daily limit
-- and the default settings. The same file creates a new database and updates an existing one (MariaDB only):
--     mariadb mailserver < sql/panel_schema.sql && mariadb < sql/panel_grants.sql
-- It adds what is missing and may be run again at any time; a second run changes nothing. Make a dump first: tables in
-- another character set are rewritten.

SET NAMES utf8mb4;

-- ---- character set and collation

DELIMITER $$
BEGIN NOT ATOMIC
    DECLARE v_end INT DEFAULT 0;
    DECLARE v_table, v_mail, v_database VARCHAR(64);
    DECLARE c CURSOR FOR
        SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('virtual_domains', 'virtual_users', 'virtual_aliases')
          AND TABLE_COLLATION NOT LIKE 'utf8%';
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_end = 1;

    OPEN c;
    read_table: LOOP
        FETCH c INTO v_table;
        IF v_end = 1 THEN LEAVE read_table; END IF;
        EXECUTE IMMEDIATE CONCAT('ALTER TABLE `', v_table, '` CONVERT TO CHARACTER SET utf8mb4');
    END LOOP;
    CLOSE c;

    -- One collation for the whole database, that of virtual_users.email: comparing two different ones is an error.
    SET v_mail = (SELECT REPLACE(COLLATION_NAME, 'utf8mb3_', 'utf8mb4_') FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'virtual_users' AND COLUMN_NAME = 'email');
    SET v_database = (SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE());
    IF v_mail IS NOT NULL AND v_mail <> v_database THEN
        EXECUTE IMMEDIATE CONCAT('ALTER DATABASE `', DATABASE(), '` CHARACTER SET utf8mb4 COLLATE ', v_mail);
    ELSEIF v_mail IS NULL AND v_database NOT LIKE 'utf8mb4\_%' THEN
        EXECUTE IMMEDIATE CONCAT('ALTER DATABASE `', DATABASE(), '` CHARACTER SET utf8mb4');
    END IF;
END$$
DELIMITER ;

-- ---- tables of Postfix and Dovecot

CREATE TABLE IF NOT EXISTS virtual_domains (
  id INT NOT NULL AUTO_INCREMENT,
  name VARCHAR(50) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS virtual_users (
  id INT NOT NULL AUTO_INCREMENT,
  domain_id INT NOT NULL,
  password VARCHAR(255) NOT NULL,
  email VARCHAR(100) NOT NULL,
  quota_mb INT NOT NULL DEFAULT 0,
  daily_send_limit INT NULL DEFAULT NULL,
  created_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY email (email),
  KEY domain_id (domain_id),
  CONSTRAINT virtual_users_domain FOREIGN KEY (domain_id) REFERENCES virtual_domains (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS virtual_aliases (
  id INT NOT NULL AUTO_INCREMENT,
  domain_id INT NOT NULL,
  source VARCHAR(100) NOT NULL,
  destination VARCHAR(100) NOT NULL,
  PRIMARY KEY (id),
  KEY domain_id (domain_id),
  KEY idx_source (source),
  CONSTRAINT virtual_aliases_domain FOREIGN KEY (domain_id) REFERENCES virtual_domains (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE virtual_users ADD COLUMN IF NOT EXISTS quota_mb INT NOT NULL DEFAULT 0;
ALTER TABLE virtual_users ADD COLUMN IF NOT EXISTS daily_send_limit INT NULL DEFAULT NULL;
ALTER TABLE virtual_users ADD COLUMN IF NOT EXISTS created_at DATETIME NULL DEFAULT NULL;
CREATE INDEX IF NOT EXISTS idx_source ON virtual_aliases (source);

DELIMITER $$
BEGIN NOT ATOMIC
    DECLARE v_end INT DEFAULT 0;
    DECLARE v_table, v_column, v_old, v_new VARCHAR(64);
    -- Deleting a domain must not take its mailboxes along, so the foreign keys to virtual_domains refuse it.
    DECLARE c CURSOR FOR
        SELECT r.TABLE_NAME, k.COLUMN_NAME, r.CONSTRAINT_NAME, CONCAT(r.TABLE_NAME, '_domain')
        FROM information_schema.REFERENTIAL_CONSTRAINTS r
        JOIN information_schema.KEY_COLUMN_USAGE k ON k.CONSTRAINT_SCHEMA = r.CONSTRAINT_SCHEMA
             AND k.TABLE_NAME = r.TABLE_NAME AND k.CONSTRAINT_NAME = r.CONSTRAINT_NAME
        WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.TABLE_NAME IN ('virtual_users', 'virtual_aliases')
          AND r.REFERENCED_TABLE_NAME = 'virtual_domains' AND r.DELETE_RULE NOT IN ('RESTRICT', 'NO ACTION');
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_end = 1;

    IF (SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'virtual_users' AND COLUMN_NAME = 'password') < 255 THEN
        ALTER TABLE virtual_users MODIFY COLUMN password VARCHAR(255) NOT NULL;
    END IF;

    OPEN c;
    read_key: LOOP
        FETCH c INTO v_table, v_column, v_old, v_new;
        IF v_end = 1 THEN LEAVE read_key; END IF;
        EXECUTE IMMEDIATE CONCAT('ALTER TABLE `', v_table, '` DROP FOREIGN KEY `', v_old, '`, ADD CONSTRAINT `', v_new,
            '` FOREIGN KEY (`', v_column, '`) REFERENCES virtual_domains (id) ON DELETE RESTRICT');
    END LOOP;
    CLOSE c;

    IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'virtual_domains' AND NON_UNIQUE = 0
                   GROUP BY INDEX_NAME HAVING GROUP_CONCAT(COLUMN_NAME) = 'name')
       AND NOT EXISTS (SELECT 1 FROM virtual_domains GROUP BY name HAVING COUNT(*) > 1) THEN
        ALTER TABLE virtual_domains DROP INDEX IF EXISTS name, ADD UNIQUE KEY name (name);
    END IF;
END$$
DELIMITER ;

-- ---- tables of the panel

CREATE TABLE IF NOT EXISTS panel_admins (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(190) NOT NULL,
  pwd_hash VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL,
  last_login DATETIME DEFAULT NULL,
  totp_secret VARCHAR(255) NULL DEFAULT NULL,
  totp_last_step BIGINT NULL DEFAULT NULL,
  totp_backup TEXT NULL DEFAULT NULL,
  entry_hash BINARY(32) NULL DEFAULT NULL,
  entry_until DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_settings (
  k VARCHAR(100) NOT NULL,
  v TEXT NOT NULL,
  PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ip_blocks (
  ip VARBINARY(16) NOT NULL,
  until_ts DATETIME NOT NULL,
  reason VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (ip),
  KEY idx_until_ts (until_ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS f2b_tempbans (
  ip VARBINARY(16) NOT NULL,
  until_ts DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (ip),
  KEY idx_until_ts (until_ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ban_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip VARBINARY(16) NOT NULL,
  jail VARCHAR(64) NOT NULL,
  reason VARCHAR(255) NULL DEFAULT NULL,
  source VARCHAR(20) NOT NULL,
  banned_at DATETIME NOT NULL,
  until_ts DATETIME NULL DEFAULT NULL,
  ended_at DATETIME NULL DEFAULT NULL,
  ended_by VARCHAR(20) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_ip_ended (ip, ended_at),
  KEY idx_banned_at (banned_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS registration_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip VARBINARY(16) NOT NULL,
  email VARCHAR(190) NOT NULL,
  status ENUM('success','failed','blocked','pending') NOT NULL DEFAULT 'success',
  reason VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  rules_version VARCHAR(20) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_created_at (created_at),
  KEY idx_email (email),
  KEY idx_status_created (status, created_at),
  KEY idx_ip_status_created (ip, status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pending_accounts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(100) NOT NULL,
  password VARCHAR(255) NOT NULL,
  ip VARBINARY(16) NOT NULL,
  lang VARCHAR(16) NOT NULL,
  rules_version VARCHAR(20) NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY email (email),
  KEY idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS deleted_accounts (
  email VARCHAR(100) NOT NULL,
  deleted_at DATETIME NOT NULL,
  files_left TINYINT(1) NOT NULL DEFAULT 0,
  webmail_left TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (email),
  KEY idx_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS admin_login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip VARBINARY(16) NOT NULL,
  username VARCHAR(190) NOT NULL,
  success TINYINT(1) NOT NULL,
  details VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_created_at (created_at),
  KEY idx_username (username),
  KEY idx_ip_success_created (ip, success, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS admin_audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_email VARCHAR(190) NOT NULL,
  ip VARBINARY(16) NOT NULL,
  action_type VARCHAR(50) NOT NULL,
  details TEXT DEFAULT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_created (created_at),
  KEY idx_admin (admin_email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_login_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(190) NOT NULL,
  ip VARBINARY(16) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_ip (ip),
  KEY idx_created_at (created_at),
  KEY idx_email_created (email, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS throttle_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind VARCHAR(10) NOT NULL,
  email VARCHAR(190) NOT NULL DEFAULT '',
  ip VARBINARY(16) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kind_ip_created (kind, ip, created_at),
  KEY idx_kind_email_ip_created (kind, email, ip, created_at),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS send_counters (
  email VARCHAR(100) NOT NULL,
  day DATE NOT NULL,
  cnt INT UNSIGNED NOT NULL DEFAULT 0,
  notified TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (email, day),
  KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE send_counters ADD COLUMN IF NOT EXISTS notified TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE panel_admins ADD COLUMN IF NOT EXISTS totp_secret VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE panel_admins ADD COLUMN IF NOT EXISTS totp_last_step BIGINT NULL DEFAULT NULL;
ALTER TABLE panel_admins ADD COLUMN IF NOT EXISTS totp_backup TEXT NULL DEFAULT NULL;
ALTER TABLE panel_admins ADD COLUMN IF NOT EXISTS entry_hash BINARY(32) NULL DEFAULT NULL;
ALTER TABLE panel_admins ADD COLUMN IF NOT EXISTS entry_until DATETIME NULL DEFAULT NULL;
ALTER TABLE registration_events ADD COLUMN IF NOT EXISTS rules_version VARCHAR(20) NULL DEFAULT NULL;
ALTER TABLE deleted_accounts ADD COLUMN IF NOT EXISTS files_left TINYINT(1) NOT NULL DEFAULT 0;
DROP INDEX IF EXISTS idx_ip ON registration_events;
DROP INDEX IF EXISTS idx_ip ON admin_login_attempts;
DROP INDEX IF EXISTS idx_email ON user_login_events;

DELIMITER $$
BEGIN NOT ATOMIC
    DECLARE v_end INT DEFAULT 0;
    DECLARE v_table VARCHAR(64);
    DECLARE v_mail VARCHAR(64) DEFAULT (SELECT REPLACE(COLLATION_NAME, 'utf8mb3_', 'utf8mb4_') FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'virtual_users' AND COLUMN_NAME = 'email');
    DECLARE c CURSOR FOR
        SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
          AND TABLE_NAME IN ('virtual_domains', 'virtual_aliases', 'panel_admins', 'app_settings', 'ip_blocks', 'f2b_tempbans',
              'ban_history', 'registration_events', 'pending_accounts', 'deleted_accounts', 'admin_login_attempts',
              'admin_audit_logs', 'user_login_events', 'throttle_events', 'send_counters')
          AND REPLACE(TABLE_COLLATION, 'utf8mb3_', 'utf8mb4_') <> v_mail;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_end = 1;

    OPEN c;
    read_table: LOOP
        FETCH c INTO v_table;
        IF v_end = 1 THEN LEAVE read_table; END IF;
        EXECUTE IMMEDIATE CONCAT('ALTER TABLE `', v_table, '` CONVERT TO CHARACTER SET utf8mb4 COLLATE ', v_mail);
    END LOOP;
    CLOSE c;

    IF (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'registration_events' AND COLUMN_NAME = 'status') NOT LIKE '%pending%' THEN
        ALTER TABLE registration_events MODIFY COLUMN status ENUM('success','failed','blocked','pending') NOT NULL DEFAULT 'success';
    END IF;

    -- Accounts deleted before this column existed may have left data in the Roundcube database as well.
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'deleted_accounts' AND COLUMN_NAME = 'webmail_left') THEN
        ALTER TABLE deleted_accounts ADD COLUMN webmail_left TINYINT(1) NOT NULL DEFAULT 0;
        UPDATE deleted_accounts d LEFT JOIN virtual_users u ON u.email = d.email SET d.webmail_left = 1 WHERE u.id IS NULL;
    END IF;
END$$
DELIMITER ;

-- ---- when the accounts were created: the last registration or CREATE_USER entry after the last deletion of the name

UPDATE virtual_users v
JOIN (SELECT e.email, MAX(e.created_at) AS created_at
      FROM (SELECT email, created_at FROM registration_events WHERE status = 'success'
            UNION ALL
            SELECT u.email, a.created_at FROM virtual_users u
            JOIN admin_audit_logs a ON a.action_type = 'CREATE_USER' AND LOCATE(CONCAT(': ', u.email, ' ('), a.details) > 0
            WHERE u.created_at IS NULL) e
      LEFT JOIN deleted_accounts d ON d.email = e.email
      WHERE d.email IS NULL OR e.created_at > d.deleted_at
      GROUP BY e.email) x ON x.email = v.email
SET v.created_at = x.created_at
WHERE v.created_at IS NULL;

-- ---- procedures

DELIMITER $$
CREATE OR REPLACE PROCEDURE sp_register_login (IN p_email VARCHAR(190), IN p_ip_str VARCHAR(45))
BEGIN
    DECLARE v_ip VARBINARY(16) DEFAULT INET6_ATON(p_ip_str);
    DECLARE v_last_id BIGINT DEFAULT NULL;
    DECLARE v_last_ip VARBINARY(16) DEFAULT NULL;
    DECLARE v_lock VARCHAR(64) DEFAULT CONCAT('rc_login_', MD5(LOWER(p_email)));
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        DO RELEASE_LOCK(v_lock);
        RESIGNAL;
    END;

    -- Mail programs open several connections at once; without the lock each of them stores the same address again.
    DO GET_LOCK(v_lock, 2);

    SELECT id, ip INTO v_last_id, v_last_ip FROM user_login_events
    WHERE email = p_email ORDER BY created_at DESC, id DESC LIMIT 1;

    IF v_last_id IS NOT NULL AND v_last_ip = v_ip THEN
        UPDATE user_login_events SET created_at = NOW() WHERE id = v_last_id;
    ELSE
        INSERT INTO user_login_events (email, ip, created_at) VALUES (p_email, v_ip, NOW());
        DELETE FROM user_login_events
        WHERE email = p_email AND id NOT IN (
            SELECT id FROM (
                (SELECT id FROM user_login_events WHERE email = p_email ORDER BY created_at ASC, id ASC LIMIT 1)
                UNION
                (SELECT id FROM user_login_events WHERE email = p_email ORDER BY created_at DESC, id DESC LIMIT 2)
            ) AS keep_ids);
    END IF;

    DO RELEASE_LOCK(v_lock);
END$$

-- The account of the panel has no DELETE on the logs, so entries younger than 90 days stay whatever it asks for.
CREATE OR REPLACE PROCEDURE sp_prune_logs (IN p_days INT, IN p_rounds INT)
BEGIN
    DECLARE v_days, v_keep_del, v_rounds INT;
    DECLARE v_cut DATETIME;
    DECLARE v_n, v_i INT DEFAULT 0;
    DECLARE c_audit, c_admin, c_reg, c_user, c_send, c_del, c_ban, c_pend INT DEFAULT 0;

    IF p_days IS NOT NULL AND p_days > 0 THEN
        SET v_days     = GREATEST(p_days, 90);
        SET v_rounds   = LEAST(GREATEST(COALESCE(p_rounds, 20), 1), 200);
        SET v_cut      = NOW() - INTERVAL v_days DAY;
        SET v_keep_del = GREATEST(v_days, 30,
            COALESCE((SELECT CAST(v AS SIGNED) FROM app_settings WHERE k = 'deleted_name_hold_days'), 365));

        SET v_i = 0;
        REPEAT
            DELETE FROM admin_audit_logs WHERE created_at < v_cut LIMIT 1000;
            SET v_n = ROW_COUNT(); SET c_audit = c_audit + v_n; SET v_i = v_i + 1;
        UNTIL v_n < 1000 OR v_i >= v_rounds END REPEAT;

        SET v_i = 0;
        REPEAT
            DELETE FROM admin_login_attempts WHERE created_at < v_cut LIMIT 1000;
            SET v_n = ROW_COUNT(); SET c_admin = c_admin + v_n; SET v_i = v_i + 1;
        UNTIL v_n < 1000 OR v_i >= v_rounds END REPEAT;

        SET v_i = 0;
        REPEAT
            DELETE FROM registration_events
            WHERE created_at < v_cut
              AND (status <> 'success' OR email NOT IN (SELECT email FROM virtual_users))
            LIMIT 1000;
            SET v_n = ROW_COUNT(); SET c_reg = c_reg + v_n; SET v_i = v_i + 1;
        UNTIL v_n < 1000 OR v_i >= v_rounds END REPEAT;

        SET v_i = 0;
        REPEAT
            DELETE FROM user_login_events
            WHERE created_at < v_cut
              AND (email NOT IN (SELECT email FROM virtual_users)
                   OR id NOT IN (SELECT id FROM (SELECT MAX(id) AS id FROM user_login_events GROUP BY email) AS keep_last))
            LIMIT 1000;
            SET v_n = ROW_COUNT(); SET c_user = c_user + v_n; SET v_i = v_i + 1;
        UNTIL v_n < 1000 OR v_i >= v_rounds END REPEAT;

        SET v_i = 0;
        REPEAT
            DELETE FROM send_counters WHERE day < CURDATE() - INTERVAL v_days DAY LIMIT 1000;
            SET v_n = ROW_COUNT(); SET c_send = c_send + v_n; SET v_i = v_i + 1;
        UNTIL v_n < 1000 OR v_i >= v_rounds END REPEAT;

        -- A name stays blocked while files or webmail data of its former owner are left: a new owner would get them.
        SET v_i = 0;
        REPEAT
            DELETE FROM deleted_accounts
            WHERE deleted_at < NOW() - INTERVAL v_keep_del DAY AND files_left = 0 AND webmail_left = 0
            LIMIT 1000;
            SET v_n = ROW_COUNT(); SET c_del = c_del + v_n; SET v_i = v_i + 1;
        UNTIL v_n < 1000 OR v_i >= v_rounds END REPEAT;

        SET v_i = 0;
        REPEAT
            DELETE FROM ban_history WHERE COALESCE(ended_at, until_ts) < v_cut LIMIT 1000;
            SET v_n = ROW_COUNT(); SET c_ban = c_ban + v_n; SET v_i = v_i + 1;
        UNTIL v_n < 1000 OR v_i >= v_rounds END REPEAT;

        SET v_i = 0;
        REPEAT
            DELETE FROM pending_accounts WHERE created_at < v_cut LIMIT 1000;
            SET v_n = ROW_COUNT(); SET c_pend = c_pend + v_n; SET v_i = v_i + 1;
        UNTIL v_n < 1000 OR v_i >= v_rounds END REPEAT;
    END IF;

    SELECT c_audit AS audit, c_admin AS admin_logins, c_reg AS registrations, c_user AS user_logins,
           c_send AS send_counters, c_del AS deleted_accounts, c_ban AS ban_history, c_pend AS pending_accounts;
END$$
DELIMITER ;

-- ---- settings

-- Older names: the value the code really used stays, under the name it keeps.
INSERT IGNORE INTO app_settings (k, v)
    SELECT 'registration_mode', IF(v = '1', 'open', 'closed') FROM app_settings
    WHERE k IN ('allow_registration', 'registration_enabled') ORDER BY k = 'allow_registration' DESC LIMIT 1;
INSERT IGNORE INTO app_settings (k, v) SELECT 'ip_max_accounts', v FROM app_settings WHERE k = 'accounts_per_ip';
INSERT IGNORE INTO app_settings (k, v) SELECT 'admin_lock_threshold', v FROM app_settings WHERE k = 'max_login_attempts';
INSERT IGNORE INTO app_settings (k, v) SELECT 'admin_lock_minutes', v FROM app_settings WHERE k = 'ban_duration_minutes';
DELETE FROM app_settings WHERE k IN ('allow_registration', 'registration_enabled', 'accounts_per_ip', 'max_login_attempts',
    'ban_duration_minutes', 'smtp_max_per_hour', 'smtp_max_rcpt_per_msg', 'rc_max_group_members', 'rc_max_disclosed_recipients');

-- The domains open for registration: once, those that exist. A domain added later is opened in the panel.
INSERT IGNORE INTO app_settings (k, v)
    SELECT 'registration_domains', GROUP_CONCAT(DISTINCT LOWER(name) ORDER BY LOWER(name) SEPARATOR ',')
    FROM virtual_domains HAVING COUNT(*) > 0;

INSERT IGNORE INTO app_settings (k, v) VALUES
('registration_mode', 'approval'),
('registration_max_per_day', '20'),
('ip_max_accounts', '3'),
('ip_window_hours', '24'),
('ip_total_limit', '15'),
('register_min_interval_seconds', '20'),
('mailbox_default_quota_mb', '1024'),
('daily_send_limit', '50'),
('admin_lock_threshold', '5'),
('admin_lock_minutes', '15'),
('pwd_min_length', '10'),
('pwd_require_upper', '1'),
('pwd_require_digit', '1'),
('pwd_require_special', '1'),
('pwd_block_common', '1'),
('recaptcha_enabled', '0'),
('recaptcha_site_key', ''),
('recaptcha_secret', ''),
('captcha_secret_error', ''),
('rc_max_recipients', '10'),
('rc_sendmail_delay', '15'),
('rc_login_rate_limit', '0'),
('pf_message_rate_limit', '15'),
('pf_connection_rate_limit', '10'),
('pf_connection_count_limit', '10'),
('trusted_ips', ''),
('notify_email', ''),
('notify_panel_login', '1'),
('notify_new_accounts', '1'),
('rules_version', ''),
('reserved_local_parts', 'info,support,contact,sales,marketing,billing,privacy,legal,press,jobs,help,office,mail,team,service,services,staff,owner,moderator,helpdesk,server,kontakt,pomoc,biuro,administracja,administracja-*,moderacja,redakcja,rekrutacja,serwer,poczta,konto,konta,platnosci,faktury,forum,tracker,files,media'),
('deleted_name_hold_days', '365'),
('log_retention_days', '365');

-- ---- the two settings the daily limit script may read (sql/service_grants.sql)

CREATE OR REPLACE SQL SECURITY DEFINER VIEW policy_settings AS
    SELECT k, v FROM app_settings WHERE k IN ('daily_send_limit', 'default_language');

-- ---- domains entered twice are only listed, because somebody has to decide which entry stays

DELIMITER $$
BEGIN NOT ATOMIC
    IF EXISTS (SELECT 1 FROM virtual_domains GROUP BY name HAVING COUNT(*) > 1) THEN
        SELECT d.name AS domain_entered_twice, d.id, (SELECT COUNT(*) FROM virtual_users u WHERE u.domain_id = d.id) AS accounts
        FROM virtual_domains d JOIN (SELECT name FROM virtual_domains GROUP BY name HAVING COUNT(*) > 1) t ON t.name = d.name
        ORDER BY d.name, d.id;
    END IF;
END$$
DELIMITER ;
