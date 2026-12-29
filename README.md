# TryHackX RoundControl

![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg) [![Donate: XMR · BTC · ETH](https://img.shields.io/badge/donate-XMR%20%C2%B7%20BTC%20%C2%B7%20ETH-f26822.svg)](#support-the-project)

An administrator panel and a sign-in portal for [Roundcube](https://roundcube.net), together with the protections a small
mail server needs. It is plain PHP without packages from elsewhere. One installer for Debian 13 sets everything up, and
the same installer updates it.

- **Portal.** One page to sign in to the webmail and the panel, to create a mailbox and to find the settings for a phone
  or a mail program. You decide whether new mailboxes work at once, wait for your approval or are not possible.
- **Panel.** Accounts, sizes, sending limits, connected devices, deleted mailboxes, bans, logs, Fail2Ban, limits of
  Postfix, texts of the portal, languages and the state of the whole mail server.
- **Protection of accounts.** Limits for wrong passwords, a code from your phone for the panel, rejected common
  passwords, CAPTCHA (reCAPTCHA, Turnstile or hCaptcha) if you want it.
- **Protection of the server.** People send mail only as themselves and only up to a daily limit. Roundcube and the panel
  run as a user of their own, and the panel can start only a short list of commands as root.
- **Polish and English**, more languages as files added in the panel.

The version stands in the footer of the panel. What is new: [CHANGELOG](CHANGELOG.md).

## Support the project

TryHackX RoundControl is free and open source under the MIT license. If it is useful to you, please consider a donation:
it pays for the server and keeps new releases coming. Any amount helps. Thank you!

<table>
  <thead>
    <tr><th>Currency</th><th>Network</th></tr>
  </thead>
  <tbody>
    <tr><td><b>Monero</b> (XMR)</td><td>Monero</td></tr>
    <tr><td colspan="2"><code>45hvee4Jv7qeAm6SrBzXb9YVjb8DkHtFtFh7qkDMxS9zYX3NRi1dV27MtSdVC5X8T1YVoiG8XFiJkh4p9UncqWGxHi4tiwk</code></td></tr>
    <tr><td><b>Bitcoin</b> (BTC)</td><td>Bitcoin (on-chain)</td></tr>
    <tr><td colspan="2"><code>bc1qncavcek4kknpvykedxas8kxash9kdng990qed2</code></td></tr>
    <tr><td><b>Ethereum</b> (ETH)</td><td>Ethereum (mainnet)</td></tr>
    <tr><td colspan="2"><code>0xa3d38d5Cf202598dd782C611e9F43f342C967cF5</code></td></tr>
  </tbody>
</table>

Send each coin only over the network named beside it. A transfer over a different network may never arrive. The same
addresses are on the home page of [tracker.tryhackx.org](https://tracker.tryhackx.org/), so you can compare each one with
a second source before you send.

## Screenshots

*Version 1.5.7 with made-up accounts and addresses. Click a picture to see it in full size.*

<p align="center">
  <a href="docs/images/portal.webp"><img src="docs/images/portal.webp" alt="Three pages of the portal: the choice between mail and panel, a new account, settings for mail programs" width="900"></a>
</p>
<p align="center"><em>The portal: an administrator chooses between mail and panel, somebody new creates a mailbox, everybody finds the settings for a phone.</em></p>

<table>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/images/accounts.webp"><img src="docs/images/accounts.webp" alt="The Accounts tab of the panel: people waiting for approval and the table of mailboxes" width="100%"></a>
      <p align="center"><em>Accounts: who waits for approval, how full each mailbox is, from where it was used, which programs are connected.</em></p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/images/settings.webp"><img src="docs/images/settings.webp" alt="The Settings tab of the panel with the health of the mail server" width="100%"></a>
      <p align="center"><em>Settings: the health of the whole mail server, who may register, sizes and sending limits.</em></p>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/images/bans.webp"><img src="docs/images/bans.webp" alt="The Bans tab of the panel" width="100%"></a>
      <p align="center"><em>Bans: every address stopped by the panel or by Fail2Ban, and the history of the earlier ones.</em></p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/images/fail2ban.webp"><img src="docs/images/fail2ban.webp" alt="The Fail2Ban tab of the panel" width="100%"></a>
      <p align="center"><em>Fail2Ban without files: how many errors, within what time, for how long.</em></p>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/images/security.webp"><img src="docs/images/security.webp" alt="The Security tab of the panel in the light theme" width="100%"></a>
      <p align="center"><em>Security in the light theme: a code from your phone, password rules, trusted addresses.</em></p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/images/phone.webp"><img src="docs/images/phone.webp" alt="Four screens on a phone: signing in, accounts, settings and bans" width="100%"></a>
      <p align="center"><em>The same on a phone.</em></p>
    </td>
  </tr>
</table>

## Contents

1. [What you need](#what-you-need)
2. [Installation](#installation)
3. [Update](#update)
4. [Sections of the installer](#sections-of-the-installer)
5. [When the panel does not let you in](#when-the-panel-does-not-let-you-in)
6. [Settings in .env](#settings-in-env)
7. [Files and rights](#files-and-rights)
8. [Good to know](#good-to-know)
9. [Troubleshooting](#troubleshooting)
10. [Work on the code](#work-on-the-code)
11. [Parts made by others](#parts-made-by-others)

## What you need

| | |
|---|---|
| System | Debian 13 on a server with a public address, and a root shell (`sudo -i`) |
| Roundcube | 1.7 (tried with 1.7.7) |
| PHP | 8.1 or newer with PHP-FPM. Debian 13 brings 8.4 |
| Database | MariaDB. Debian 13 brings 11.8. MySQL does not work |
| Web server | Apache 2.4 |
| Mail | Postfix and Dovecot 2.4. On a server without mail the installer sets both up |
| sudo | 1.9.10 or newer. Debian 13 brings 1.9.16 |

**You already have a mail server?** Then start at [step 5](#5-roundcontrol). The installer needs Roundcube in
`/var/www/roundcube` and mailboxes in a MariaDB database `mailserver` with the tables `virtual_domains`, `virtual_users`
and `virtual_aliases`. It leaves your base settings of Postfix and Dovecot alone and only adds its own.

## Installation

Every command runs as root, in this order. The steps lead from an empty Debian 13 to a working server.

### 1. Names

Choose the names and type them once. The other commands use them.

```bash
DOMAIN=example.org
MAIL_HOST=mail.example.org
PANEL_HOST=panel.example.org
ADMIN_EMAIL=admin@example.org
```

Add these records at your DNS provider. The panel has a name of its own on purpose: a harmful message opened in the
webmail then cannot reach the panel.

| Name | Type | Value |
|---|---|---|
| `mail.example.org`, `panel.example.org` | A and AAAA | the addresses of the server |
| `example.org` | MX | `10 mail.example.org.` |
| `example.org` | TXT | `v=spf1 mx -all` |
| `_dmarc.example.org` | TXT | `v=DMARC1; p=quarantine; rua=mailto:postmaster@example.org` |
| `mail._domainkey.example.org` | TXT | comes in step 7 |
| `_imaps._tcp.example.org` | SRV | `0 1 993 mail.example.org.` |
| `_submissions._tcp.example.org` | SRV | `0 1 465 mail.example.org.` |

The two SRV records help mail programs to find the server, the rest is necessary.

At the provider of the server set the reverse name (PTR) of its addresses to `mail.example.org`. The firewall has to let
in the ports 25, 80, 443, 465, 587 and 993.

### 2. Packages

```bash
apt update
apt install -y mariadb-server apache2 php-fpm php-cli php-mysql php-mbstring php-curl php-intl php-xml php-zip php-gd certbot git curl openssl sudo rsync
```

The installer asks about the remaining ones when it needs them.

### 3. Certificate

```bash
certbot certonly --webroot -w /var/www/html -d "$MAIL_HOST"
```

Certbot renews it by itself. The certificate for the panel comes in step 5.

### 4. Roundcube

Download it, compare the checksum with the one on [roundcube.net](https://roundcube.net/download/) and unpack it:

```bash
cd /root
curl -fsSLO https://github.com/roundcube/roundcubemail/releases/download/1.7.7/roundcubemail-1.7.7-complete.tar.gz
echo "cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb  roundcubemail-1.7.7-complete.tar.gz" | sha256sum -c
tar -xzf roundcubemail-1.7.7-complete.tar.gz
mv roundcubemail-1.7.7 /var/www/roundcube
```

Its database and its settings:

```bash
RC_PASSWORD=$(openssl rand -hex 24)
mariadb <<SQL
CREATE DATABASE roundcube CHARACTER SET utf8mb4;
CREATE USER 'roundcube'@'localhost' IDENTIFIED BY '$RC_PASSWORD';
GRANT ALL PRIVILEGES ON roundcube.* TO 'roundcube'@'localhost';
SQL
mariadb roundcube < /var/www/roundcube/SQL/mysql.initial.sql
cat > /var/www/roundcube/config/config.inc.php <<PHP
<?php
\$config['db_dsnw'] = 'mysql://roundcube:$RC_PASSWORD@localhost/roundcube';
\$config['imap_host'] = 'ssl://$MAIL_HOST:993';
\$config['smtp_host'] = 'tls://$MAIL_HOST:587';
\$config['smtp_user'] = '%u';
\$config['smtp_pass'] = '%p';
\$config['des_key'] = '$(openssl rand -hex 12)';
\$config['product_name'] = 'Webmail';
\$config['plugins'] = ['archive', 'zipdownload'];
\$config['skin'] = 'elastic';
PHP
chown root:www-data /var/www/roundcube/config/config.inc.php
chmod 640 /var/www/roundcube/config/config.inc.php
```

Its site in Apache:

```bash
cat > /etc/apache2/sites-available/roundcube.conf <<APACHE
<VirtualHost *:80>
    ServerName $MAIL_HOST
    DocumentRoot /var/www/html
    RedirectMatch permanent "^/(?!\.well-known/acme-challenge/)(.*)$" "https://$MAIL_HOST/\$1"
</VirtualHost>
<VirtualHost *:443>
    ServerName $MAIL_HOST
    DocumentRoot /var/www/roundcube/public_html
    <Directory /var/www/roundcube/public_html>
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    SSLEngine on
    SSLProtocol -all +TLSv1.2 +TLSv1.3
    SSLCertificateFile /etc/letsencrypt/live/$MAIL_HOST/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/$MAIL_HOST/privkey.pem
</VirtualHost>
APACHE
a2enmod -q ssl rewrite headers expires
a2ensite -q roundcube
apache2ctl configtest && systemctl restart apache2
```

The site does not show Roundcube yet. PHP comes with the next step.

### 5. RoundControl

Unpack the package next to Roundcube, never into its directory. The installer copies what belongs there.

```bash
git -c advice.detachedHead=false clone -q --depth 1 --branch v1.5.7 https://github.com/TryHackX/TryHackX-RoundControl.git /opt/roundcontrol
cd /opt/roundcontrol
MAIL_DOMAIN="$DOMAIN" MAIL_HOST="$MAIL_HOST" PANEL_HOST="$PANEL_HOST" bash install.sh
```

It asks before every section, and on a new server the answer is `y` each time. Along the way it asks for the first
administrator of the panel and gets the certificate for the panel. At the end it lists what still needs your attention.

`bash install.sh --dry-run` shows every change without making any. Without questions it works like this, and the
administrator gets a random password, shown once:

```sh
MAIL_DOMAIN=example.org MAIL_HOST=mail.example.org PANEL_HOST=panel.example.org ADMIN_EMAIL=admin@example.org bash install.sh --yes
```

### 6. The first mailbox

Open `https://mail.example.org` and sign in with the address and password of the administrator: the panel opens. Go to
*Accounts*, choose *Add an account* and create the mailbox of the address you signed in with, notices for the administrator
go there.

The panel's own address shows nothing to a stranger. Whoever is not signed in lands on the mail page, and only the right
administrator password leads on to the panel. If you prefer a visible sign-in page at `https://panel.example.org`, switch
that in *Security*, *Entering the panel*.

Every mail domain needs the addresses `postmaster` and `abuse`. This makes them aliases of your mailbox:

```bash
mariadb mailserver <<SQL
INSERT INTO virtual_aliases (domain_id, source, destination)
SELECT d.id, CONCAT(n.name, '@', d.name), '$ADMIN_EMAIL'
FROM virtual_domains d JOIN (SELECT 'postmaster' AS name UNION SELECT 'abuse') n
WHERE d.name = '$DOMAIN'
  AND NOT EXISTS (SELECT 1 FROM virtual_aliases a WHERE a.source = CONCAT(n.name, '@', d.name));
SQL
```

### 7. The signature of your mail

Add the last DNS record. The text between the quotation marks is one value, without the line breaks:

```bash
cat "/etc/opendkim/keys/$DOMAIN/mail.txt"
```

### 8. A look at everything

```bash
mailpanel-check
```

Every line should start with `ok` or `skip`. A line with `FAIL` says what does not work and which command repairs it. The
same list stands in the panel under *Settings*, *Mail server health*. The check runs every day and sends an e-mail to
`postmaster` when something breaks.

A new server accepts new mailboxes only after your approval. You change that in *Settings*, *Registration*.

## Update

The same installer updates every older version from 1.4.0 on. It first copies the database, then changes only what is
different. Passwords, accounts, settings and your own changes in other files stay.

```bash
cd /opt/roundcontrol
git fetch -q --depth 1 origin 'refs/tags/*:refs/tags/*'
git checkout -q "$(git tag --sort=-v:refname | head -n 1)"
bash install.sh --dry-run
bash install.sh --yes
```

Version 1.4.0 was unpacked by hand. Get the package once with the `git clone` command of [step 5](#5-roundcontrol), then
run the last two commands. Give the panel its own address at the same time with `PANEL_HOST=panel.example.org` in front of
the last command.

**Going back.** Every run that changes something keeps copies in `/var/backups/roundcontrol/DATE/`. The script in that
directory puts back the files, the settings of the panel and the rights in the database:

```sh
bash /var/backups/roundcontrol/20270115-201500/undo.sh
```

The whole database from before the update is in `mailserver.sql` in the same directory. You need it only when accounts were
lost, because it also takes back every password changed since then.

**After a new version of PHP** the panel needs its pool there. Run `bash install.sh --only=php`. It takes the newest PHP
that runs and offers to remove what the old one left behind.

## Sections of the installer

`bash install.sh --only=php,fail2ban` runs just these two, `--skip=dovecot` leaves one out, `--list` names them all and
`--help` explains the rest. A second run changes nothing that is already right.

| Section | What it does | What it changes |
|---|---|---|
| `database` | copies the database, then creates or updates tables, accounts, rights and the first mail domain | database `mailserver`, accounts `mailuser`, `mailpanel`, `mailpostlogin` |
| `mail` | base settings for a server that has no mail yet, with a DKIM key | `/etc/postfix`, `/etc/dovecot/dovecot.conf`, `/etc/opendkim`, user `vmail`, `/var/mail/vhosts` |
| `fail2ban` | recognises wrong passwords in the portal and in Dovecot 2.4, adds two jails for bans made in the panel | `/etc/fail2ban/filter.d`, `jail.local`, `jail.d/mailpanel.local` |
| `code` | copies the portal and the panel, removes files of older versions | `app`, `assets`, `panel`, `portal.php`, `.htaccess`, `config/panel_config.php`, `plugins/custom_auth` in Roundcube |
| `php` | a PHP-FPM pool of its own for Roundcube and the panel, open only to Apache. Restarts Apache and PHP-FPM | user `mailweb`, group `webfpm`, `/etc/php/*/fpm`, `/etc/apache2/envvars`, the sites of Roundcube and the panel |
| `settings` | the file `.env` with a secret key, the first administrator | `.env` |
| `roundcube` | the portal takes over the sign-in, people can change their password | `config.inc.php`, `plugins/password/config.inc.php`, account `roundcubepw` |
| `files` | links in `public_html`, owners and rights | the Roundcube directory, `/var/lib/roundcontrol/lang` |
| `helpers` | commands the panel starts as root, sudo rules for exactly these | `/usr/local/bin`, `/usr/local/sbin`, `/etc/sudoers.d/mailpanel` |
| `postfix` | on the ports 587 and 465: own address as the sender, the daily limit, at most 50 recipients in one message | `main.cf`, `master.cf`, `mysql-sender-login-maps.cf`, `/etc/mailpanel-policy.cf`, service `mailpanel-from-check`, user `mailfrom` |
| `dovecot` | sign-in history, an e-mail when a mailbox is nearly full, filters and absence replies in the webmail | `/etc/dovecot/conf.d/99-roundcontrol-*.conf` |
| `logs` | keeps the logs of Roundcube for five weeks | `/etc/logrotate.d/roundcontrol` |
| `timers` | the job of every minute, the quarantine of deleted mailboxes, the daily check | `/etc/systemd/system/mailpanel-*`, `/var/mail/deleted` |
| `address` | the panel under its own name | `/etc/apache2/sites-available/roundcontrol-panel.conf`, `/var/www/roundcontrol-panel` |
| `autoconfig` | Thunderbird finds the settings of a mailbox from the address alone | `/var/www/roundcontrol-autoconfig`, `roundcontrol-autoconfig.conf` in Apache |
| `check` | looks whether everything works | nothing |

Other values go in front of the command, for example `RC_DIR=/srv/webmail bash install.sh`. Give the same ones at every
run.

## When the panel does not let you in

These commands need a root shell on the server. If your own address is banned, connect from another network or use the
console of your server provider. The tool runs as the user of the panel and writes every change to the change log.

```bash
cd /var/www/roundcube
sudo -u mailweb php app/cli/admin.php list
```

| What happened | What helps |
|---|---|
| You do not know the password | `sudo -u mailweb php app/cli/admin.php password admin@example.org` shows a new one, once. With ` -` at the end you type your own |
| The phone with the codes is gone | first try one of the backup codes, then `sudo -u mailweb php app/cli/admin.php code-off admin@example.org` |
| Your address is banned | `sudo -u mailweb php app/cli/admin.php unban 203.0.113.7` lifts the ban in the portal and in every jail |
| CAPTCHA does not work | `mariadb mailserver -e "UPDATE app_settings SET v = '0' WHERE k = 'recaptcha_enabled'"` turns it off |
| The mail page does not open, the panel's address does | `mariadb mailserver -e "REPLACE INTO app_settings (k, v) VALUES ('panel_login_hidden', '0')"` brings back a sign-in page at the address of the panel |
| There is no administrator at all | `cd /opt/roundcontrol && ADMIN_EMAIL=admin@example.org php install.php --yes` adds one and shows the password |

To keep this from happening, turn on the code from your phone, save the backup codes, and add a fixed address of yours to
*Security*, *Trusted addresses* and to *Fail2Ban*, *Addresses never to ban*.

## Settings in .env

The file is `/var/www/roundcube/.env`. If `/etc/mailpanel/panel.env` exists, the panel reads only that one. Both belong to
root and are readable for the group `mailweb` (640). Everything else is set in the panel.

| Key | Meaning |
|---|---|
| `APP_ENV` | `prod` on a server. `dev` is for work on the code: it needs no mail server and shows errors on the page |
| `APP_TIMEZONE` | time zone of this server, for example `Europe/Warsaw`. The panel reads the end of the bans of Fail2Ban in it, another zone shifts them |
| `PANEL_DB_DSN`, `PANEL_DB_USER`, `PANEL_DB_PASS` | the database of the mail server and the account of the panel in it |
| `PANEL_SECRET_KEY` | 64 hexadecimal digits that encrypt the secrets of the phone codes. If it changes, every administrator has to set the code up again |
| `SCAN_TRUSTED_IPS` | addresses and networks that are yours for good, separated by commas. No limits, no CAPTCHA, no bans |
| `MAIL_HOST` | the server name shown to people for their mail programs |
| `PANEL_URL`, `WEBMAIL_URL` | both addresses, when the panel has its own |
| `NOTIFY_FROM` | sender of the notices to administrators. Without it: `postmaster` of the first mail domain |
| `LANG_DATA_DIR` | directory for languages added in the panel (`/var/lib/roundcontrol/lang`) |

One command changes single settings and leaves the rest of the file alone:

```sh
php /opt/roundcontrol/install.php --update MAIL_HOST=mail.example.org
```

## Files and rights

| Path | Owner and rights | What it is |
|---|---|---|
| `/opt/roundcontrol` | root | the package, needed again for updates |
| `/var/www/roundcube` | root, 755 and 644 | code. PHP can read it and never change it |
| `temp/`, `logs/` in Roundcube | `mailweb` | the only directories there PHP writes to |
| `.env`, `config/config.inc.php`, `plugins/password/config.inc.php` in Roundcube | root:mailweb 640 | passwords |
| `/run/php/php*-fpm-mailweb.sock` | root:webfpm 660 | the door to PHP of the panel. Only Apache is in the group `webfpm`. Never add `www-data` to it |
| `/var/lib/php/sessions-mailweb` | mailweb 700 | sessions of the portal and the panel |
| `/var/lib/roundcontrol/lang` | mailweb 750 | languages added in the panel |
| `/var/lib/roundcontrol/check.json` | root 644 | result of the last check |
| `/usr/local/bin/mailpanel-scan.sh`, `update-postfix-limits.sh` | root 755 | failed sign-ins from the journal, limits of Postfix |
| `/usr/local/bin/mailpanel-delete-user.sh`, `mailpanel-restore-user.sh` | root 700 | move a mailbox to the quarantine and back |
| `/usr/local/sbin/mailpanel-f2b-apply` | root 755 | writes `jail.local` for the *Fail2Ban* tab after checking every value |
| `/usr/local/sbin/mailpanel-check`, `mailpanel-purge-deleted` | root 755 | the check, the clean-up of the quarantine |
| `/usr/local/bin/mailpanel-policy-daily.php` | root 755 | the daily limit, started by Postfix as `nobody` |
| `/usr/local/bin/mailpanel-from-check.py` | root 755 | compares the From field with the signed-in account, runs as `mailfrom` |
| `/usr/local/bin/mailpanel-quota-warning.sh` | root 755 | the e-mail about a nearly full mailbox |
| `/usr/local/bin/dovecot-postlogin.sh` | root:dovecot 750 | stores the address of an IMAP sign-in. Every IMAP session starts through it |
| `/etc/sudoers.d/mailpanel` | root 440 | what `mailweb` may start as root, with exact arguments |
| `/etc/mailpanel-policy.cf` | root:nogroup 640 | database access of the daily limit |
| `/etc/postfix/mysql-sender-login-maps.cf` | root:postfix 640 | whose address is whose |
| `/etc/dovecot/mysql-mailpanel.cnf` | dovecot 400 | database access of the sign-in history |
| `/etc/fail2ban/jail.local` | root 644 | jails, changed in the *Fail2Ban* tab or by hand |
| `/var/mail/vhosts/DOMAIN/NAME` | vmail | mailboxes, with the filters in `sieve` |
| `/var/mail/deleted` | root 700 | mailboxes of deleted accounts, for 30 days |
| `/var/backups/roundcontrol` | root 700 | copies made by the installer. They hold passwords. Old ones can be deleted |

## Good to know

- **Aliases.** The panel cannot create them, so nobody who takes over the panel can redirect mail. You add one in the
  database, as in [step 6](#6-the-first-mailbox). The panel shows aliases of an account when you delete it.
- **More mail domains.** Add the domain with a key for its signature, then its DNS records from steps 1 and 7. Whether
  people may register in it is a tick in *Settings*.

  ```sh
  NEW=example.net
  mariadb mailserver -e "INSERT INTO virtual_domains (name) VALUES ('$NEW')"
  install -d -o opendkim -g opendkim -m 750 "/etc/opendkim/keys/$NEW"
  runuser -u opendkim -- opendkim-genkey -b 2048 -s mail -d "$NEW" -D "/etc/opendkim/keys/$NEW"
  echo "mail._domainkey.$NEW $NEW:mail:/etc/opendkim/keys/$NEW/mail.private" >> /etc/opendkim/KeyTable
  echo "*@$NEW mail._domainkey.$NEW" >> /etc/opendkim/SigningTable
  systemctl restart opendkim
  bash /opt/roundcontrol/install.sh --only=autoconfig --yes
  cat "/etc/opendkim/keys/$NEW/mail.txt"
  ```

- **Thunderbird** asks the website of the domain for the settings of a mailbox. When that website is on another server, copy
  `/var/www/roundcontrol-autoconfig/config-v1.1.xml` to `https://example.org/.well-known/autoconfig/mail/config-v1.1.xml`.
  An iPhone gets its settings from the portal, on the page about mail programs.
- **Programs that send mail** through the ports 587 or 465 have to use the address of the account they sign in with, or an
  alias of that account. Mail of websites on the same server (PHP `mail()`, port 25 on `localhost`) is not affected. During
  an update the installer lists accounts that sent with a foreign address in the last 30 days.
- **The daily limit counts recipients.** A message to 20 people counts as 20. If the limit itself breaks, mail still goes
  out, and `journalctl -t mailpanel-policy` says why.
- **Filters** cannot forward mail to another server. Absence replies go to each person once in several days.
- **Two passwords.** The password of the panel and the password of a mailbox are separate, also for the same address.
- **Deleted mailboxes** wait 30 days in the quarantine. Until then *Accounts*, *Deleted mailboxes* brings them back.
- **Fail2Ban by hand.** Edit `jail.local` with an editor that writes into the same file, for example `nano`. An editor that
  puts a new file in its place cuts the panel off until PHP-FPM restarts. Keep `bantime = 90d` in `[panel-tempban]`, the
  panel ends every ban itself when its time is up.
- **sudo rules.** One old rule with `*` in another file opens everything again.
  `WEB_USER=mailweb bash /opt/roundcontrol/scripts/mailpanel-sudoers-cleanup.sh` finds such rules.
- **Other sites on the server** must never use the socket of `mailweb`, and `www-data` must not get the sudo rules. Keep
  `opcache.validate_permission = 1`, which the installer sets: without it another site can read the passwords of Roundcube from
  the memory that all PHP pools share.
- **Updates of Roundcube** do not touch the panel. Afterwards run `bash install.sh --only=code,roundcube,files` and
  sign in to the webmail once. If that fails, the logs in `/var/log/apache2/` name the reason.
- **Backups.** Save the databases `mailserver` and `roundcube`, `/var/mail`, `/etc` and `.env`, and never keep the copies in
  a directory of a website.

## Troubleshooting

`mailpanel-check` finds most problems and names the command that repairs them. The logs:
`journalctl -t mailpanel` (portal), `journalctl -u 'postfix*' -u dovecot`, `/var/log/apache2/` and
`/var/www/roundcube/logs/errors.log`.

| What you see | What it is |
|---|---|
| 503 on the webmail and the panel | PHP-FPM or its pool does not run: `systemctl status 'php*-fpm.service'`, then `bash install.sh --only=php` |
| The portal says "The service is temporarily unavailable" | the database does not answer or `.env` has a wrong password: `systemctl status mariadb`, `cd /opt/roundcontrol && php install.php` |
| The sign-in page has no colours | the browser holds an old copy: Ctrl+Shift+R. If that does not help: `bash install.sh --only=code,files` |
| The panel says that Fail2Ban does not answer, or that Postfix limits cannot be changed | `bash install.sh --only=helpers` |
| The *Fail2Ban* tab cannot save, the file is read-only | `systemctl restart 'php*-fpm.service'`. If it stays: `bash install.sh --only=php` |
| *Code from your phone* asks for `PANEL_SECRET_KEY` | `bash install.sh --only=settings` adds it |
| 553 "not owned by user" while sending | the sender is not the address of the account. Correct it in the program or add an alias |
| 550 about the From address | the same for the From field of the message |
| 554 about the daily limit | the limit of the account is used up. *Accounts* sets another one for a single account |
| The webmail opens, but *Filters* reports an error | Dovecot does not listen on 127.0.0.1:4190: `bash install.sh --only=dovecot` |
| A mailbox cannot sign in after a change in Dovecot | `doveconf -n` shows the mistake. The last run of the installer goes back with its `undo.sh` |
| Mail from the server lands in spam | look at the records SPF, DKIM, DMARC and the reverse name from step 1 |

## Work on the code

With `APP_ENV=dev` in `.env` the panel runs without a mail server: passwords are compared with the database, and Fail2Ban,
Postfix and Dovecot are left alone.

```
install.sh, installer/     the installer, one file for each part of the server
install.php                .env and the first administrator
portal.php, panel/         the two entry points
app/                       classes, templates, texts in app/lang, commands in app/cli
assets/                    styles, scripts, icons
config/, plugins/          what Roundcube loads
scripts/                   programs for /usr/local, started by root, Postfix, Dovecot and systemd
system/                    templates for Apache, Dovecot, Fail2Ban, PHP-FPM, Postfix, sudo, systemd
sql/                       tables and rights of the database
tests/                     tests, never needed on a server. tests/server/ tries the whole installer in a container
```

Tests need PHP with `pdo_mysql`, `mbstring` and `curl`, bash and a scratch MariaDB, never the one with your mail:

```sh
export MP_TEST_DB_DSN="mysql:host=127.0.0.1;port=3306" MP_TEST_DB_USER=root MP_TEST_DB_PASS=...
php tests/run.php                  # every suite side by side, about a minute
php tests/run.php http db_login    # one area, one suite
php tests/run.php --serve          # no tests: portal and panel with demo accounts, to look at
php tests/mutations.php            # breaks one protection at a time in a copy, a suite has to notice each of them
bash tests/server/docker.sh        # a whole server: an empty Debian 13 in a container, install.sh, mail, panel, undo.sh
```

The last one needs Docker (or `DOCKER=podman`) and a few minutes.

| Area | What it checks | Needs |
|---|---|---|
| `db_*` | sign-in and sign-up limits, accounts, bans, settings, log cleaning, the sending limit, rights of the database accounts, updating an old database, `install.php` | MariaDB |
| `http_*` | the real pages on PHP's own server: headers, sessions, CSRF, CAPTCHA, the code from the phone, lists, languages, a separate address of the panel | MariaDB, PHP `curl` |
| `roundcube_*` | the sign-in to Roundcube and the webmail plugin, next to a stand-in for Roundcube | `roundcube_plugin`: MariaDB |
| `scripts_*` | the root scripts, the installer, `.htaccess`, Fail2Ban filters, Dovecot files, with stand-ins for the system commands | bash, on Linux also as root |
| `sudoers`, `system`, `security`, `i18n`, `js` | sudo rules against every command the panel runs, answers of Fail2Ban, Postfix and Dovecot, address and quota rules, texts in both languages, the script of the panel | `js`: Node.js 20.19 or newer |

Without `MP_TEST_DB_DSN` the database suites are skipped, `MP_TEST_REQUIRE_DB=1` makes that a failure.
`MP_TEST_DB_ACCOUNT_HOST` is the host part of the scratch accounts (`localhost`, or `%` for a database in a container). A
PHP warning or notice fails a suite. After a hard kill remove databases `mp_test_*`, accounts `mp_t_*` and the directories
`mp_test_*` in the temporary directory of the system.

GitHub runs ShellCheck and every suite on PHP 8.1, 8.4 and 8.6 with MariaDB 11.4 and 11.8.

## Parts made by others

| Part | Where | Licence |
|---|---|---|
| Remix Icon 3.5.0 | `assets/vendor/remixicon/` | Apache 2.0, text in `assets/vendor/remixicon/LICENSE` |
| List of the 10 000 most common passwords from [SecLists](https://github.com/danielmiessler/SecLists) | `assets/common-passwords.txt` | MIT, Copyright (c) 2018 Daniel Miessler |

Everything else is the work of this project under the MIT licence ([LICENSE](LICENSE)).
