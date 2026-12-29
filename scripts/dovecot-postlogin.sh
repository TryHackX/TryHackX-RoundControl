#!/bin/bash
# Dovecot post-login script: stores the address of an IMAP/POP3 sign-in in the panel's database, then starts the mail
# process given in "$@". Every path through this file must end in exec "$@"; without it nobody can open a mailbox.
# Settings of the database account: /etc/dovecot/mysql-mailpanel.cnf.

LC_ALL=C
address=${USER:-}
address=${address,,}
ip=${IP:-${REMOTE_IP:-}}
ip=${ip#::ffff:}

re_address='^[a-z0-9][a-z0-9._%+-]*@[a-z0-9.-]+\.[a-z]{2,}$'
re_ip='^([0-9]{1,3}\.){3}[0-9]{1,3}$|^([0-9a-fA-F]{0,4}:){2,7}[0-9a-fA-F]{0,4}$'

case "$ip" in
    127.* | ::1 | fe80:*) ip='' ;;
esac

if [[ "$address" =~ $re_address && "$ip" =~ $re_ip && ${#address} -le 190 ]]; then
    client=mysql
    type -P mariadb >/dev/null && client=mariadb
    ( timeout 10 "$client" --defaults-extra-file=/etc/dovecot/mysql-mailpanel.cnf --batch --skip-column-names --connect-timeout=2 \
        -e "CALL mailserver.sp_register_login('$address', '$ip');" </dev/null >/dev/null & )
fi

exec "$@"
