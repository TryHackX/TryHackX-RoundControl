-- Takes sql/service_grants.sql back (the rights of 1.4.0):  mariadb < sql/service_grants_undo.sql
-- Run it before the mailpanel-policy-daily.php of 1.4.0 is put back: that script reads app_settings.

DELIMITER $$
BEGIN NOT ATOMIC
    IF EXISTS (SELECT 1 FROM mysql.user WHERE User = 'mailpolicy' AND Host = 'localhost') THEN
        REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'mailpolicy'@'localhost';
        GRANT SELECT ON mailserver.virtual_users TO 'mailpolicy'@'localhost';
        GRANT SELECT ON mailserver.app_settings TO 'mailpolicy'@'localhost';
        GRANT SELECT, INSERT, UPDATE ON mailserver.send_counters TO 'mailpolicy'@'localhost';
    END IF;
    IF EXISTS (SELECT 1 FROM mysql.user WHERE User = 'roundcubepw' AND Host = 'localhost') THEN
        REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'roundcubepw'@'localhost';
        GRANT SELECT, UPDATE ON mailserver.virtual_users TO 'roundcubepw'@'localhost';
    END IF;
END$$
DELIMITER ;
