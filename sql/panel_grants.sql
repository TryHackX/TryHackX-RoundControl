-- Rights of mailpanel, the database account of the portal and the panel (PANEL_DB_USER in .env):
--     mariadb < sql/panel_grants.sql
-- Run it after sql/panel_schema.sql. It takes every right away and gives exactly this list back, so the account is without
-- rights for a moment; it may be run again at any time. The account has to exist.
-- No INSERT or UPDATE on aliases: whoever takes this account over must not redirect mail. No DELETE on the logs: only
-- sp_prune_logs removes entries, and never those younger than 90 days.

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'mailpanel'@'localhost';

GRANT SELECT                         ON mailserver.virtual_domains      TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON mailserver.virtual_users        TO 'mailpanel'@'localhost';
GRANT SELECT, DELETE                 ON mailserver.virtual_aliases      TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, UPDATE         ON mailserver.app_settings         TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, UPDATE         ON mailserver.panel_admins         TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, DELETE         ON mailserver.pending_accounts     TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, UPDATE         ON mailserver.deleted_accounts     TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON mailserver.ip_blocks            TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON mailserver.f2b_tempbans         TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, UPDATE         ON mailserver.ban_history          TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT, DELETE         ON mailserver.throttle_events      TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT                 ON mailserver.registration_events  TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT                 ON mailserver.admin_login_attempts TO 'mailpanel'@'localhost';
GRANT SELECT, INSERT                 ON mailserver.admin_audit_logs     TO 'mailpanel'@'localhost';
GRANT SELECT, DELETE                 ON mailserver.user_login_events    TO 'mailpanel'@'localhost';
GRANT SELECT, DELETE                 ON mailserver.send_counters        TO 'mailpanel'@'localhost';
GRANT EXECUTE ON PROCEDURE mailserver.sp_register_login                 TO 'mailpanel'@'localhost';
GRANT EXECUTE ON PROCEDURE mailserver.sp_prune_logs                     TO 'mailpanel'@'localhost';
