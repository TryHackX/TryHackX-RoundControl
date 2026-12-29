-- Rights of the two database accounts of the mail services:  mariadb < sql/service_grants.sql
--   mailpolicy    the daily sending limit (/etc/mailpanel-policy.cf)
--   roundcubepw   Roundcube's password plugin (password_query may use only the columns password and email)
-- An account that does not exist is left out. Run it only after sql/panel_schema.sql and after the current
-- mailpanel-policy-daily.php is installed: the script of 1.4.0 reads app_settings and stops counting without it.
-- sql/service_grants_undo.sql gives the rights of 1.4.0 back.

DELIMITER $$
BEGIN NOT ATOMIC
    IF EXISTS (SELECT 1 FROM mysql.user WHERE User = 'mailpolicy' AND Host = 'localhost') THEN
        REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'mailpolicy'@'localhost';
        GRANT SELECT (email, daily_send_limit) ON mailserver.virtual_users TO 'mailpolicy'@'localhost';
        GRANT SELECT ON mailserver.policy_settings TO 'mailpolicy'@'localhost';
        GRANT SELECT, INSERT, UPDATE ON mailserver.send_counters TO 'mailpolicy'@'localhost';
    END IF;
    IF EXISTS (SELECT 1 FROM mysql.user WHERE User = 'roundcubepw' AND Host = 'localhost') THEN
        REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'roundcubepw'@'localhost';
        GRANT SELECT (email), UPDATE (password) ON mailserver.virtual_users TO 'roundcubepw'@'localhost';
    END IF;
END$$
DELIMITER ;
