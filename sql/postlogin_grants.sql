-- Rights of mailpostlogin, the database account of /usr/local/bin/dovecot-postlogin.sh (/etc/dovecot/mysql-mailpanel.cnf):
--     mariadb < sql/postlogin_grants.sql
-- Run it after sql/panel_schema.sql. One procedure, no table. The account has to exist.

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'mailpostlogin'@'localhost';
GRANT EXECUTE ON PROCEDURE mailserver.sp_register_login TO 'mailpostlogin'@'localhost';
