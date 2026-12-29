-- A database as RoundControl 1.4.0 left it, much like a small real server: 12 accounts, 3 aliases, settings under
-- two names with different values, logs. Made up; the addresses belong to documentation ranges.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
CREATE TABLE `admin_audit_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `admin_email` varchar(190) NOT NULL,
  `ip` varbinary(16) NOT NULL,
  `action_type` varchar(50) NOT NULL,
  `details` text DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_admin` (`admin_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `admin_audit_logs` (`id`, `admin_email`, `ip`, `action_type`, `details`, `created_at`) VALUES
(1,'admin@example.org',0xCB007109,'CREATE_USER','Utworzono konto: an@example.org (quota 1024MB, limit wysyłki: domyślny)','2026-01-10 09:00:00'),
(2,'admin@example.org',0xCB007109,'CREATE_USER','Account created: bob_k@example.org (quota 512 MiB, send limit: default)','2026-01-11 09:00:00'),
(3,'admin@example.org',0xCB007109,'CREATE_USER','Utworzono konto: forum@example.org (quota 200 MiB, limit wysyłki: ∞) — za zgodą administratora mimo: nazwa zarezerwowana','2026-01-12 09:00:00'),
(4,'admin@example.org',0xCB007109,'CREATE_USER','Utworzono konto: ewa@example.org (quota 1 GiB, limit wysyłki: 50)','2026-06-02 09:00:00'),
(5,'admin@example.org',0xCB007109,'CREATE_USER','Utworzono konto: olek@example.org (quota 1 GiB, limit wysyłki: 50)','2025-06-02 09:00:00'),
(6,'admin@example.org',0xCB007109,'CREATE_USER','Utworzono konto: olek@example.org (quota 1 GiB, limit wysyłki: 50)','2026-07-02 09:00:00'),
(7,'admin@example.org',0xCB007109,'DELETE_USER','Usunięto konto: tracker@example.org (ID: 3)','2026-01-13 09:00:00');
CREATE TABLE `admin_login_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ip` varbinary(16) NOT NULL,
  `username` varchar(190) NOT NULL,
  `success` tinyint(1) NOT NULL,
  `details` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ip` (`ip`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_username` (`username`),
  KEY `idx_ip_success_created` (`ip`,`success`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `app_settings` (
  `k` varchar(100) NOT NULL,
  `v` text NOT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `app_settings` (`k`, `v`) VALUES
('accounts_per_ip','7'),
('admin_lock_minutes','20'),
('admin_lock_threshold','4'),
('allow_registration','0'),
('ban_duration_minutes','99'),
('daily_send_limit','50'),
('default_language','pl'),
('deleted_name_hold_days','365'),
('ip_max_accounts','2'),
('ip_total_limit','15'),
('ip_window_hours','24'),
('log_retention_days','365'),
('log_retention_last_run','1766600000'),
('mailbox_default_quota_mb','1024'),
('max_login_attempts','9'),
('pf_connection_count_limit','10'),
('pf_connection_rate_limit','10'),
('pf_message_rate_limit','15'),
('pwd_min_length','10'),
('pwd_require_digit','1'),
('pwd_require_special','1'),
('pwd_require_upper','1'),
('rc_login_rate_limit','3'),
('rc_max_disclosed_recipients','5'),
('rc_max_group_members','5'),
('rc_max_recipients','10'),
('rc_sendmail_delay','15'),
('recaptcha_enabled','0'),
('recaptcha_secret',''),
('recaptcha_site_key',''),
('register_min_interval_seconds','20'),
('registration_enabled','1'),
('reserved_local_parts','info,forum,kontakt'),
('smtp_max_per_hour','200'),
('smtp_max_rcpt_per_msg','50');
CREATE TABLE `deleted_accounts` (
  `email` varchar(100) NOT NULL,
  `deleted_at` datetime NOT NULL,
  `files_left` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`email`),
  KEY `idx_deleted_at` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `deleted_accounts` (`email`, `deleted_at`, `files_left`) VALUES
('ala@example.org','2026-04-01 00:00:00',0),
('dawny@example.org','2026-04-02 00:00:00',0),
('ewa@example.org','2026-06-01 00:00:00',0),
('zostaly@example.org','2024-01-01 00:00:00',1);
CREATE TABLE `f2b_tempbans` (
  `ip` varbinary(16) NOT NULL,
  `until_ts` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`ip`),
  KEY `idx_until_ts` (`until_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `ip_blocks` (
  `ip` varbinary(16) NOT NULL,
  `until_ts` datetime NOT NULL,
  `reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`ip`),
  KEY `idx_until_ts` (`until_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `panel_admins` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `pwd_hash` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL,
  `last_login` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `panel_admins` (`id`, `email`, `pwd_hash`, `created_at`, `last_login`) VALUES
(1,'admin@example.org','$argon2id$x','2026-01-01 10:00:00',NULL);
CREATE TABLE `registration_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ip` varbinary(16) NOT NULL,
  `email` varchar(190) NOT NULL,
  `status` enum('success','failed','blocked') NOT NULL DEFAULT 'success',
  `reason` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_email` (`email`),
  KEY `idx_ip` (`ip`),
  KEY `idx_status_created` (`status`,`created_at`),
  KEY `idx_ip_status_created` (`ip`,`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `registration_events` (`id`, `ip`, `email`, `status`, `reason`, `created_at`) VALUES
(1,0xCB007101,'jan@example.org','success','','2026-02-01 08:00:00'),
(2,0xCB007102,'ala@example.org','success','','2026-02-02 08:00:00'),
(3,0xCB007103,'ala@example.org','success','','2026-05-02 08:00:00'),
(4,0xCB007104,'ewa@example.org','success','','2026-03-03 08:00:00'),
(5,0xCB007105,'kasia@example.org','failed','x','2026-03-04 08:00:00'),
(6,0xCB007106,'dawny@example.org','success','','2026-01-04 08:00:00');
CREATE TABLE `send_counters` (
  `email` varchar(100) NOT NULL,
  `day` date NOT NULL,
  `cnt` int(10) unsigned NOT NULL DEFAULT 0,
  `notified` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`email`,`day`),
  KEY `idx_day` (`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `send_counters` (`email`, `day`, `cnt`, `notified`) VALUES
('jan@example.org','2026-12-23',5,0);
CREATE TABLE `throttle_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kind` varchar(10) NOT NULL,
  `email` varchar(190) NOT NULL DEFAULT '',
  `ip` varbinary(16) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_kind_ip_created` (`kind`,`ip`,`created_at`),
  KEY `idx_kind_email_ip_created` (`kind`,`email`,`ip`,`created_at`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `throttle_events` (`id`, `kind`, `email`, `ip`, `created_at`) VALUES
(1,'webmail','jan@example.org',0xCB007132,'2026-12-24 01:00:00');
CREATE TABLE `user_login_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `ip` varbinary(16) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_email` (`email`),
  KEY `idx_ip` (`ip`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_email_created` (`email`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `user_login_events` (`id`, `email`, `ip`, `created_at`) VALUES
(1,'jan@example.org',0xCB007114,'2026-12-01 10:00:00'),
(2,'jan@example.org',0xCB007115,'2026-12-20 10:00:00');
CREATE TABLE `virtual_aliases` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `domain_id` int(11) NOT NULL,
  `source` varchar(100) NOT NULL,
  `destination` varchar(100) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `domain_id` (`domain_id`),
  KEY `idx_source` (`source`),
  CONSTRAINT `virtual_aliases_ibfk_1` FOREIGN KEY (`domain_id`) REFERENCES `virtual_domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `virtual_aliases` (`id`, `domain_id`, `source`, `destination`) VALUES
(1,1,'postmaster@example.org','admin@example.org'),
(2,1,'abuse@example.org','admin@example.org'),
(3,1,'sklep@example.org','jan@example.org');
CREATE TABLE `virtual_domains` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `virtual_domains` (`id`, `name`) VALUES
(1,'example.org');
CREATE TABLE `virtual_users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `domain_id` int(11) NOT NULL,
  `password` varchar(255) NOT NULL,
  `email` varchar(100) NOT NULL,
  `quota_mb` int(11) NOT NULL DEFAULT 0,
  `daily_send_limit` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `domain_id` (`domain_id`),
  CONSTRAINT `virtual_users_ibfk_1` FOREIGN KEY (`domain_id`) REFERENCES `virtual_domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO `virtual_users` (`id`, `domain_id`, `password`, `email`, `quota_mb`, `daily_send_limit`) VALUES
(1,1,'$6$x$1','admin@example.org',0,0),
(2,1,'$6$x$2','jan@example.org',1024,NULL),
(3,1,'$6$x$3','an@example.org',1024,NULL),
(4,1,'$6$x$4','ala@example.org',1024,100),
(5,1,'$6$x$5','bob_k@example.org',512,NULL),
(6,1,'$6$x$6','ewa@example.org',1024,NULL),
(7,1,'$6$x$7','olek@example.org',1024,NULL),
(8,1,'$6$x$8','bobxk@example.org',1024,NULL),
(9,1,'$6$x$9','kasia@example.org',1024,NULL),
(10,1,'$6$x$10','forum@example.org',200,NULL),
(11,1,'$6$x$11','tracker@example.org',200,NULL),
(12,1,'$6$x$12','stary@example.org',1024,NULL);
SET FOREIGN_KEY_CHECKS = 1;
