# Changelog

## 1.5.7 (2026-12-29)

- *Bans*, *Find suspicious addresses* begins with the last 60 days. It still names the first day the server really has.

## 1.5.6 (2026-12-29)

- *Bans*, *Find suspicious addresses* names the first day it really has. The server deletes its oldest log entries when the
  log is full, and until now the window said "everything was checked" also about days that were already gone. An empty result
  for such days is no longer called clean.
- The search begins with the last 30 days instead of 7. How many days there are depends on the size of the system journal
  and on the services that write to it: `SystemMaxUse` in `/etc/systemd/journald.conf.d/`, `journalctl --disk-usage`.
- Plain names of the places: *Receiving mail (IMAP)*, *Sending mail (SMTP)*, and *Roundcube and panel* instead of *Portal*,
  because wrong passwords of the webmail and of the panel are counted there.

## 1.5.5 (2026-12-26)

- README: [Support the project](README.md#support-the-project) stands before the pictures now, and a button at the top leads
  to it. Nothing in the program has changed.

## 1.5.4 (2026-12-26)

- [Screenshots in the README](README.md#screenshots): the portal, the panel in both themes and the same on a phone, with
  made-up accounts and addresses. The installer leaves them out of the website, and `.htaccess` refuses the folder `docs`.
  Nothing else in the program has changed.

## 1.5.3 (2026-12-25)

- The sign-up page ticks the last password rule, "not from the list of common passwords and without the account name", while
  the person types. Until now the rule stayed without a tick for every password, because only the server checked it. The
  browser loads the list once, as a plain file, and checks it itself: the password leaves the browser only with the finished
  form.

## 1.5.2 (2026-12-25)

Written for the administrator of the server: what to do, what changes by itself, what is new. This version replaces 1.5.0
and 1.5.1, which were published a few hours earlier.

### How to update

One command does all of it, from version 1.4.0 on: [README, Update](README.md#update). `bash install.sh --dry-run` first
shows every change. Apache, PHP-FPM and Dovecot restart once, which takes a few seconds and concerns every site of the
server. The database is copied before the change, and every run leaves an `undo.sh` that puts the old version back.

### What changes by itself

- **People send only as themselves.** On the ports 587 and 465 Postfix refuses a sender that is not the address or an
  alias of the signed-in account, in the envelope and in the From field. One message goes to at most 50 recipients. A
  program that signs in as one account and sends as another stops sending. Before the change the installer lists the
  accounts that did so in the last 30 days: make such an address an alias of the account.
- **Wrong passwords for mailboxes lead to a ban.** Dovecot 2.4 writes them in other words than Fail2Ban expects, so the jail
  `dovecot` banned nobody. A phone with an old password is now banned too. Add your own fixed address to *Fail2Ban*,
  *Addresses never to ban*.
- **The jail of the sign-in page** (`mailpanel-portal`) moves to `jail.local` with its values and is switched on. The jail
  `roundcube-auth` is switched off, because it never saw a wrong password typed in the portal.
- **Apache runs in the group `webfpm`**, and only this group can reach PHP of the panel. Until now every site that runs as
  `www-data` could.
- **Your registration setting stays.** New is a choice between open, by approval and closed. A new server starts with
  approval. At most 20 accounts a day can be created on the whole server, you change that in *Settings*.
- **Common passwords are refused** for new mailboxes and for the panel. Existing passwords go on working.
- **`.env` gets the key `PANEL_SECRET_KEY`.** Keep it together with the other passwords.
- **Logs of Roundcube** with addresses are kept for five weeks. An older rotation file for the same logs is replaced.
- **A domain with accounts can no longer be deleted** from the database, and a domain cannot be entered twice.
- Settings that did nothing are gone, and each setting has one name. The files `sql/upgrade_*.sql` are gone as well:
  `sql/panel_schema.sql` creates and updates the database.

### What to do after the update

1. Give the panel an address of its own: add a DNS record, then `PANEL_HOST=panel.example.org bash install.sh --only=address`.
   A harmful message in the webmail then cannot reach the panel. The panel's address shows nothing to a stranger: you sign in
   on the mail page, and only the right administrator password leads on to the panel (*Security*, *Entering the panel*).
2. In *Security* turn on *Code from your phone* and save the backup codes.
3. In *Security*, *Sending limits* set *Sign-in attempts per minute* to 0. That counter of Roundcube locks an account for everybody,
   the portal counts wrong passwords better.
4. Look at *Settings*, *Mail server health*. The same check runs every day and writes to `postmaster` when something breaks.

### New in the panel

- **Mail server health**: whether Postfix, Dovecot, Fail2Ban, the certificates and every protection really work, with the
  command that repairs a failure.
- **Code from your phone** as a second step when signing in, with backup codes.
- **Accounts**: people waiting for approval, connected programs with a button that disconnects them, deleted mailboxes that
  can be restored for 30 days. A new password and a deletion disconnect every program at once. Aliases of an account are
  shown and removed with it.
- **Your password before dangerous steps**: long bans, Fail2Ban settings, looser limits, opening the registration, switching
  protections off.
- **Bans**: history of bans, unban in every jail with one click, trusted addresses that nobody can ban by mistake. The search
  for suspicious addresses also reads the sign-in page and SSH with keys, and says when a log could not be read.
- **Fail2Ban tab**: shows what really is in the file, a wrong value stops the save and names the field.
- **Limits of Postfix** separately for mail programs of your users and for everybody who connects.
- **Notices** about a sign-in to the panel from a new place, about new accounts and about accounts waiting for approval, also
  to a second address.
- **Texts of the portal**: help for a forgotten password, rules and privacy.
- Logs as a CSV file, faster lists, everything usable on a phone and with the keyboard.

### New for people with a mailbox

- **Filters and absence replies** in the webmail, carried out by the server. They cannot forward mail to other servers.
- **An e-mail when the mailbox passes 80 and 95 per cent** of its size.
- **Settings for a phone and mail programs** in the portal, a profile for iPhone and iPad, and Thunderbird that sets itself up.
- Signing in with the name alone when there is one domain. Clear messages: how long to wait, whether the password was wrong or
  the mail server did not answer.

### For the server

- **The installer** works in sections with names (`--list`, `--only`, `--skip`, `--yes`, `--dry-run`), copies the code itself
  and also sets up Postfix, Dovecot and OpenDKIM on a server without mail. It says honestly what did not work.
- **The way in when the panel is closed**: `app/cli/admin.php` sets a new password, switches off the phone code and lifts a
  ban.
- Wrong passwords of one person no longer slow down the webmail for everybody. The accounts of the daily limit and of the
  password change can no longer read the password hashes. A broken limit script lets mail through and leaves a line in the
  journal.
- PHP 8.6.

## 1.4.0 (2026-10-21)

- Every timed ban from the panel ends at its own time and survives a restart of Fail2Ban (timer
  `mailpanel-tempban-expire`, table `f2b_tempbans`, `bantime = 90d` in `[panel-tempban]`).
- One collation in the whole database. MariaDB 11.5 and newer had created tables that could not be compared.
- The name of a deleted account whose mail could not be moved is never given out again.
- The panel and its root helper refuse values that switch a jail off in practice, such as `ignoreip 0.0.0.0/0`.
- The administrator's password before resetting a mailbox password or using a reserved name. Trusted addresses cannot be
  banned and skip CAPTCHA.

## 1.3.2 (2026-10-13)

- Entries in the logs disappear after a time you choose, 365 days by default. The database itself keeps those younger than 90
  days.

## 1.3.1 (2026-10-13)

- English is the default language of a new installation. The portal and the panel fit phones better.

## 1.3.0 (2026-10-13)

- Interface in Polish and English, more languages as files added in the panel.
- CAPTCHA from four providers: reCAPTCHA v2 and v3, Cloudflare Turnstile, hCaptcha.

## 1.2.0 (2026-10-13)

- The panel saves and refreshes without reloading the page. Signing in goes from the address to the password, administrators
  with a mailbox then choose between the webmail and the panel.

## 1.1.0 (2026-10-13)

- Roundcube and the panel run in a PHP pool of their own, the code belongs to root, the panel's database account has rights to
  single tables only.
- Reserved names, names of deleted accounts and aliases cannot be registered. Mail of a deleted account moves to a quarantine
  for 30 days.
- The daily limit counts recipients. Limits for wrong passwords cannot lock the administrator out.

## 1.0.1 (2026-10-13)

- Closes a way from `www-data` to root through sudo rules with `*` and through a `jail.local` that the panel could write.

## 1.0

- First version: portal, panel, daily sending limit, Fail2Ban.
