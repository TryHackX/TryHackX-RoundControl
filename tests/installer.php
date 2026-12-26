<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * For the suites of the installer: its parts with /etc, /usr/local and /var in the scratch directory and stand-ins for the
 * system commands. A flag file switches the behaviour of a stand-in. The whole installer runs on a real Debian in the trials
 * before a release.
 */
final class InstallerBox
{
    private const LOAD = <<<'SH'
set -uo pipefail
for part in lib apache database mail fail2ban code php settings roundcube files helpers postfix dovecot logs timers address autoconfig check; do . "$R/installer/$part.sh"; done
SRC="$R"; ETC="$T/etc"; LOCAL="$T/usr/local"; VAR="$T/var"; RUN="$T/run"; BACKUP_ROOT="$T/backups"
RC_DIR="$T/rc"; PANEL_USER=mailweb; APACHE_USER=www-data; RUN_USER=mailweb; PHP_VER=8.6
flag() { [ -e "$T/flag_$1" ]; }
log() { echo "$*" >> "$T/calls"; }
chown() { :; }; chmod() { :; }
rights() { [ -e "$1" ] && printf '%s %s %s' "${mode:-644}" "${owner:-root}" "${group:-root}"; }
have() { ! flag "no_$1"; }
need_packages() { log "need_packages $*"; ! flag no_packages; }
need_user() { log "need_user $1"; }
install() { while [ $# -gt 2 ]; do shift; done; cp -- "$1" "$2"; }
runuser() { shift 3; [ "$1" = test ] || "$@"; }
sleep() { :; }
id() { [ "${1:-}" != -u ] || ! flag "no_user_${2:-}"; }
systemctl() { log "systemctl $*"; case "$1" in is-active) flag "active_${!#}" ;; is-enabled) echo enabled ;; restart|reload|start|enable) ! flag "bad_${!#}" ;; esac; }
db() { log "db $*"; cat >> "$T/sql"; }
db_ready() { :; }
db_account() { flag "account_$1"; }
db_value() { case "$1" in
  *"FROM mailserver.virtual_domains"*) cat "$T/domains_count" 2>/dev/null || echo 1 ;;
  *VERSION*) echo 11.8-MariaDB ;;
  "SHOW GRANTS FOR 'mailpolicy'"*) cat "$T/grants_policy" 2>/dev/null ;;
  "SHOW GRANTS FOR 'roundcubepw'"*) cat "$T/grants_webmail" 2>/dev/null ;;
  *) echo 0 ;;
esac; }
fail2ban-client() {
  log "fail2ban-client $*"
  case "$1" in
    -t) if flag f2b_bad || { flag f2b_refuses_new && [ -f "$ETC/fail2ban/filter.d/dovecot.local" ]; }; then echo "ERROR  no such jail"; return 1; fi ;;
    status) echo '`- Jail list: mailpanel-portal, dovecot, postfix-sasl, recidive, panel-permaban, panel-tempban' ;;
  esac
}
doveconf() {
  if flag dove_bad || { flag dove_refuses_new && ls "$ETC"/dovecot/conf.d/99-* >/dev/null 2>&1; }; then echo "doveconf: Fatal: line 12" >&2; return 1; fi
  cat "$ETC/dovecot/dovecot.conf"
}
doveadm() { :; }
ss() { flag port_open && echo 'LISTEN 0 100 0.0.0.0:4190 0.0.0.0:*' || echo 'LISTEN 0 100 127.0.0.1:4190 0.0.0.0:*'; }
postfix() { log "postfix $*"; if flag postfix_refuses_new && grep -q policy-daily "$T/etc/postfix/main.cf"; then echo "fatal: bad"; return 1; fi; }
postmap() { :; }
journalctl() { cat "$T/journal" 2>/dev/null; }
postconf() {
  local a main="$T/etc/postfix/main.cf" master="$T/etc/postfix/master.cf"
  log "postconf $*"
  case "$1 ${2:-}" in
    "-h "*) sed -n "s/^$2 = //p" "$main" | tail -n 1 ;;
    "-e "*) shift; for a in "$@"; do sed -i "/^${a%% = *} = /d" "$main"; echo "$a" >> "$main"; done ;;
    "-M -e") shift 2; for a in "$@"; do echo "${a#*=}" >> "$master"; done ;;
    "-M ") grep -v ' = ' "$master" ;;
    "-M "*) grep "^${2%/*} *${2#*/}" "$master" ;;
    "-P -e") shift 2; for a in "$@"; do echo "${a%%=*} = ${a#*=}" >> "$master"; done ;;
    "-P "*) grep "^$2 = " "$master" | tail -n 1 ;;
  esac
}

SH;

    public readonly string $dir;
    public readonly string $posix;

    public function __construct(private string $bash)
    {
        $this->dir   = tmpDir('installer');
        $this->posix = posix($this->dir);
        foreach (['etc/apache2/sites-enabled', 'etc/apache2/sites-available', 'etc/apache2/conf-available', 'etc/apache2/conf-enabled', 'etc/fail2ban/jail.d',
                  'etc/fail2ban/filter.d', 'etc/dovecot/conf.d', 'etc/postfix', 'etc/logrotate.d', 'rc/config', 'rc/plugins/password', 'rc/plugins/managesieve',
                  'rc/logs', 'rc/temp', 'usr/local/bin', 'usr/local/sbin', 'var/log', 'run/dovecot'] as $d) {
            mkdir("$this->dir/$d", 0777, true);
        }
    }

    /** @return array{0:int,1:string,2:string,3:string} as runProc() */
    public function run(string $body, string $stdin = '', array $env = []): array
    {
        $php = 'php() { ' . implode(' ', array_map(static fn(string $a): string => "'$a'", phpCmd('-d', 'log_errors=0'))) . ' "$@"; }' . "\n";
        return runProc([$this->bash, '-c', self::LOAD . $php . $body], $stdin, ['T' => $this->posix, 'R' => posix(ROOT)] + $env);
    }

    public function out(string $body, string $stdin = '', array $env = []): string
    {
        return $this->run($body, $stdin, $env)[1];
    }

    public function read(string $file): string
    {
        return is_file("$this->dir/$file") ? (string) file_get_contents("$this->dir/$file") : '';
    }

    public function write(string $file, string $text): string
    {
        return putFile("$this->dir/$file", $text);
    }

    /** The stand-ins forget what they were asked, and these flags are on. */
    public function flags(string ...$on): void
    {
        foreach (array_merge(glob("$this->dir/flag_*") ?: [], glob("$this->dir/calls") ?: [], glob("$this->dir/sql") ?: []) as $f) {
            unlink($f);
        }
        foreach ($on as $f) {
            touch("$this->dir/flag_$f");
        }
    }
}
