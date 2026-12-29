#!/usr/bin/python3
"""Uses the mail server on this machine like a person with a mailbox and like an administrator of the panel.

    python3 tests/server/mail_test.py example.org [--mail=mail.example.org] [--panel=panel.example.org] [--bans] [--all]

Run it as root on the server itself. It makes a mailbox and an administrator with random names and removes both at the end.
  --mail    the address of the webmail and the mail server (default: mail.DOMAIN)
  --panel   the address of the panel, when it has one of its own (default: the address of the webmail)
  --admin   use this administrator instead of a new one; the password comes from the environment variable ADMIN_PASSWORD
  --bans    guess passwords from made-up addresses (203.0.113.x) until Fail2Ban stops them
  --all     print the good results as well
Exit code 0: everything works, 1: something does not.
"""
import argparse
import base64
import email.utils
import hashlib
import hmac
import http.client
import imaplib
import json
import os
import re
import secrets
import shutil
import smtplib
import socket
import ssl
import struct
import subprocess
import sys
import time
import urllib.parse

options = argparse.ArgumentParser(usage=__doc__.split("\n\n")[1].strip(), add_help=False)
options.add_argument("domain")
options.add_argument("--mail")
options.add_argument("--panel")
options.add_argument("--admin")
options.add_argument("--bans", action="store_true")
options.add_argument("--all", action="store_true")
OPT = options.parse_args()
DOMAIN = OPT.domain.lower()
MAIL = (OPT.mail or "mail." + DOMAIN).lower()
PANEL = (OPT.panel or MAIL).lower()
TLS = ssl.create_default_context()
results = []
STARTED = time.time()

# Every connection goes to this machine, while certificates are still checked by name.
real_getaddrinfo = socket.getaddrinfo
socket.getaddrinfo = lambda host, *a, **k: real_getaddrinfo("127.0.0.1" if host in (MAIL, PANEL, DOMAIN) else host, *a, **k)


def check(name, good, info=""):
    results.append(bool(good))
    if not good:
        print("  FAIL: %s  -> %s" % (name, re.sub(r"\s+", " ", str(info))[:400]), flush=True)
    elif OPT.all:
        print("  ok    " + name, flush=True)
    return bool(good)


def group(name):
    print("# %s (%d s)" % (name, time.time() - STARTED), flush=True)


def run(*command, data=None):
    r = subprocess.run(command, input=data, capture_output=True, text=True, timeout=90)
    return r.returncode, (r.stdout + r.stderr).strip()


def sql(query, database="mailserver"):
    r = subprocess.run(["mariadb", "-N", "-B", database, "-e", query], capture_output=True, text=True, timeout=30)
    if r.returncode != 0:
        raise RuntimeError("the database refused: " + r.stderr.strip())
    return r.stdout.strip()


class Answer:
    def __init__(self, code, headers, body):
        self.code, self.headers, self.body = code, headers, body
        self.location = headers.get("Location", "")

    def __str__(self):
        return "HTTP %d %s %s" % (self.code, self.location, self.body[:300])


class Browser:
    """Cookies of its own, no redirects followed; source = the address it comes from."""

    def __init__(self, host=MAIL, source=None):
        self.host, self.source, self.csrf, self.cookies = host, source, "", {}

    def ask(self, path, data=None, headers=None):
        send = {"User-Agent": "Mozilla/5.0 (X11; Linux x86_64) mail_test", "Accept-Language": "en"}
        if self.cookies:
            send["Cookie"] = "; ".join("%s=%s" % c for c in self.cookies.items())
        body = None
        if data is not None:
            body = urllib.parse.urlencode(data)
            send["Content-Type"] = "application/x-www-form-urlencoded"
        send.update(headers or {})
        c = http.client.HTTPSConnection(self.host, timeout=60, context=TLS, source_address=(self.source, 0) if self.source else None)
        try:
            c.request("GET" if data is None else "POST", path, body, send)
            r = c.getresponse()
            answer = Answer(r.status, r.headers, r.read().decode("utf-8", "replace"))
        finally:
            c.close()
        for line in answer.headers.get_all("Set-Cookie") or []:
            name, value = line.split(";")[0].split("=", 1)
            if value in ("", "deleted", "-del-"):
                self.cookies.pop(name, None)
            else:
                self.cookies[name] = value
        return answer

    def fetch(self, path, data):
        a = self.ask(path, data, {"X-Requested-With": "fetch"})
        try:
            return dict(json.loads(a.body), http=a.code)
        except ValueError:
            return {"ok": None, "error": str(a), "http": a.code}

    def page(self, path):
        a = self.ask(path)
        m = re.search(r'data-csrf="([0-9a-f]{64})"', a.body)
        self.csrf = m.group(1) if m else ""
        return a

    def portal(self, action, **data):
        return self.fetch("/portal.php", dict(data, ajax_action=action, _csrf=self.csrf))

    def panel(self, **data):
        return self.fetch("/panel/index.php", dict(data, _ajax="1", _csrf=self.csrf))

    def sign_in(self, address, password):
        self.page("/portal.php?webmail=1")
        r = self.portal("check_identity", email=address)
        return self.portal("perform_login", password=password) if r.get("ok") else r


def request_token(body):
    m = re.search(r'"request_token":"([^"]+)"', body)
    return m.group(1) if m else ""


def messages_shown(body):
    return re.findall(r"display_message\([^)]*\)", body) or body[:200]


def code_now(secret, shift=0):
    mac = hmac.new(base64.b32decode(secret.replace(" ", "")), struct.pack(">Q", int(time.time()) // 30 + shift), hashlib.sha1).digest()
    at = mac[19] & 15
    return "%06d" % ((struct.unpack(">I", mac[at:at + 4])[0] & 0x7FFFFFFF) % 10**6)


def send(login, password, sender, to, subject, header=None, port=587, source=None):
    """'' when the server took the message, else its answer."""
    text = "Subject: %s\r\nFrom: %s\r\nTo: <%s>\r\nMessage-ID: <%s@%s>\r\nDate: %s\r\n\r\nTest.\r\n" % (
        subject, header or "<%s>" % sender, to, secrets.token_hex(12), DOMAIN, email.utils.formatdate(localtime=True))
    place = (source, 0) if source else None
    try:
        if port == 465:
            s = smtplib.SMTP_SSL(MAIL, 465, "client." + DOMAIN, timeout=60, context=TLS, source_address=place)
        else:
            s = smtplib.SMTP(MAIL, port, "client." + DOMAIN, timeout=60, source_address=place)
            s.starttls(context=TLS)
    except (OSError, smtplib.SMTPException) as e:
        return "no connection: %r" % e
    try:
        s.login(login, password)
        s.sendmail(sender, [to], text)
        return ""
    except smtplib.SMTPRecipientsRefused as e:
        return " ".join("%s %s" % (v[0], v[1].decode(errors="replace")) for v in e.recipients.values())
    except smtplib.SMTPResponseException as e:
        return "%s %s" % (e.smtp_code, e.smtp_error.decode(errors="replace") if isinstance(e.smtp_error, bytes) else e.smtp_error)
    except (OSError, smtplib.SMTPException) as e:
        return repr(e)
    finally:
        s.close()


class Imap(imaplib.IMAP4_SSL):
    def __init__(self, source=None):
        self.place = (source, 0) if source else None
        super().__init__(MAIL, 993, ssl_context=TLS, timeout=60)

    def _create_socket(self, timeout):
        return TLS.wrap_socket(socket.create_connection((MAIL, 993), 60, self.place), server_hostname=MAIL)


def inbox(address, password):
    """The headers of every message in the inbox."""
    box = Imap()
    try:
        box.login(address, password)
        box.select("INBOX", readonly=True)
        _, found = box.search(None, "ALL")
        return [box.fetch(n, "(BODY.PEEK[HEADER])")[1][0][1].decode("utf-8", "replace") for n in found[0].split()]
    finally:
        box.logout()


def eventually(test, seconds=20):
    until = time.time() + seconds
    while not (value := test()) and time.time() < until:
        time.sleep(0.5)
    return value


def wrong_files(host, body):
    """Styles, scripts and icons named on a page, and the modules a script loads, that do not arrive with their type."""
    kinds = {"js": "text/javascript", "css": "text/css", "svg": "image/svg+xml", "png": "image/png", "ico": "image/", "woff2": "font/woff2"}
    left = set(re.findall(r'(?:src|href)="(?:\.\./)?(assets/[^"]+)"', body))
    seen, bad = set(), []
    b = Browser(host)
    while left:
        path = left.pop()
        seen.add(path)
        a = b.ask("/" + path)
        name = path.split("?")[0]
        if a.code != 200 or not a.headers.get("Content-Type", "").startswith(kinds.get(name.rsplit(".", 1)[-1], "?")):
            bad.append("%s: %d %s" % (path, a.code, a.headers.get("Content-Type")))
        if name.endswith(".js"):
            folder = name.rsplit("/", 1)[0]
            left |= {"%s/%s" % (folder, m) for m in re.findall(r"""(?m)^\s*(?:import|export)\b[^;'"]*['"]\./([a-z-]+\.js)['"]""", a.body)} - seen
    return bad if seen else ["no styles or scripts on the page"]


def visitor(name, password):
    """What anybody can reach, and the way to a mailbox."""
    group("the portal, seen by a guest")
    g = Browser()
    a = g.ask("/")
    check("/ leads to the portal", a.code == 302 and "/portal.php" in a.location, a)
    a = g.page("/portal.php")
    if not check("the portal opens", a.code == 200 and g.csrf, a):
        return False
    check("protecting headers", "script-src 'self'" in a.headers.get("Content-Security-Policy", "") and not a.headers.get("X-Powered-By"), dict(a.headers))
    bad = wrong_files(MAIL, a.body)
    check("styles and scripts of the portal load", not bad, bad)
    hidden = ("/.env", "/app/bootstrap.php", "/config/config.inc.php", "/composer.json", "/SQL/mysql.initial.sql", "/README.md", "/scripts/mailpanel-scan.sh",
              "/install.sh", "/logs/errors.log", "/assets/panel/.htaccess")
    bad = ["%s: %d" % (p, c) for p in hidden for c in [g.ask(p).code] if c not in (403, 404)]
    check("settings, code and logs cannot be downloaded", not bad, bad)

    group("a new mailbox")
    mode = sql("SELECT v FROM app_settings WHERE k = 'registration_mode'")
    if mode == "closed":
        r = g.portal("register", local=name, domain=DOMAIN, password=password, password2=password)
        check("sign-up is closed: refused", r.get("ok") is False, r)
        return mode
    check("a free name", g.portal("check_availability", local=name, domain=DOMAIN).get("status") == "free")
    check("a reserved name", g.portal("check_availability", local="postmaster", domain=DOMAIN).get("status") == "taken")
    r = g.portal("register", local=name, domain=DOMAIN, password="abc", password2="abc")
    check("a weak password is refused", r.get("ok") is False and r.get("msg"), r)
    r = g.portal("register", local=name, domain=DOMAIN, password=password, password2=password)
    check("signed up (%s)" % mode, r.get("ok") is True and r.get("waiting") is (mode == "approval"), r)
    return mode


def enter_panel(address, password):
    """Signs in on the mail page and goes on to the panel; returns the browser and the last answer."""
    b = Browser()
    r = b.sign_in(address, password)
    if r.get("step") == "choose":
        r = b.portal("choose_target", target="admin")
    way = re.fullmatch(r"https://%s(/portal\.php\?enter=[0-9a-f]{64})" % re.escape(PANEL), r.get("redirect", ""))
    if not way:
        return b, r
    b = Browser(PANEL)
    a = b.ask(way.group(1))
    if a.location == "portal.php":
        return b, {"ok": True, "step": "code" if 'id="inpCode"' in b.page("/portal.php").body else ""}
    return b, {"ok": a.code == 302, "redirect": a.location}


def administrator(address, password):
    """Signs in to the panel; returns the browser."""
    group("the administrator")
    if PANEL != MAIL:
        seen = {(a.code, a.location) for p in ("/portal.php", "/portal.php?page=settings", "/portal.php?webmail=1") for a in [Browser(PANEL).ask(p)]}
        check("a guest at the panel address lands on the mail page", seen == {(302, "https://%s/portal.php" % MAIL)}, seen)
        a = Browser().ask("/panel/index.php")
        check("the webmail address does not mention the other one", a.code == 302 and PANEL not in a.location, a)
        a = Browser(PANEL).ask("/?_task=mail")
        check("the panel address has no webmail", a.code in (302, 403, 404) and "rcmloginuser" not in a.body, a)
    b, r = enter_panel(address, password)
    check("signed in to the panel", r.get("ok") is True and "panel/index.php" in r.get("redirect", ""), r)
    a = b.page("/panel/index.php")
    if not check("the panel opens", a.code == 200 and b.csrf, a):
        return None
    for tab in ("settings", "users", "bans", "logs", "fail2ban", "security"):
        a = b.ask("/panel/index.php?tab=" + tab)
        check("tab " + tab, a.code == 200 and not re.search(r"(Warning|Notice|Fatal error)(</b>)?: ", a.body), a)
    check("/panel/ opens the panel", b.ask("/panel/").code == 200)
    for host in dict.fromkeys((PANEL, MAIL)):
        bad = wrong_files(host, a.body)
        check("styles and scripts of the panel load from " + host, not bad, bad)
    return b


def person(address, password, new_password):
    """A day with the mailbox: sending, reading, the webmail, a new password."""
    group("signing in")
    r = Browser().sign_in(address, "wrong-" + password)
    check("a wrong password is refused", r.get("ok") is False and r.get("reset"), r)
    u = Browser()
    r = u.sign_in(address, password)
    check("the right one opens the webmail", r.get("ok") is True and "task=mail" in r.get("redirect", ""), r)
    a = u.ask("/?_task=mail")
    token = request_token(a.body)
    if not check("the list of messages", a.code == 200 and "messagelist" in a.body and token, a):
        return
    ajax = {"X-Roundcube-Request": token, "X-Requested-With": "XMLHttpRequest"}

    group("sending from a mail program")
    other = "postmaster@" + DOMAIN
    out = send(address, password, address, address, "port 587")
    check("port 587", out == "", out)
    out = send(address, password, address, address, "port 465", port=465)
    check("port 465", out == "", out)
    out = send(address, password, address, address, "ordinary name", '"Jan Kowalski" <%s>' % address)
    check("with an ordinary name of the sender", out == "", out)
    out = send(address, password, other, address, "forged envelope")
    check("somebody else's address in the envelope is refused", out.startswith("553"), out)
    out = send(address, password, address, address, "forged From", "The Boss <%s>" % other)
    check("... in the From field", out.startswith("550"), out)
    out = send(address, password, address, address, "forged name", '"%s" <%s>' % (other, address))
    check("... in the name of the sender", out.startswith("550"), out)
    s = smtplib.SMTP(MAIL, 25, "client." + DOMAIN, timeout=60)
    s.ehlo()
    code, answer = s.docmd("AUTH", "PLAIN " + base64.b64encode(("\0%s\0%s" % (address, password)).encode()).decode())
    s.close()
    check("port 25 takes no passwords", code >= 500, (code, answer))

    group("reading")
    mail = eventually(lambda: (m := inbox(address, password)) and len(m) >= 3 and m) or []
    check("the three messages arrived, the forged ones did not", len(mail) == 3 and not any("forged" in m for m in mail), [re.findall(r"(?m)^Subject: .*", m) for m in mail])
    check("signed with DKIM", mail and all(re.search(r"(?m)^DKIM-Signature: ", m) and "d=%s;" % DOMAIN in m for m in mail), mail[:1])
    a = u.ask("/?_task=mail&_action=list&_mbox=INBOX&_remote=1", headers=ajax)
    check("they are in the webmail", a.code == 200 and "port 587" in a.body, a)

    group("the webmail")
    a = u.ask("/?_task=mail&_action=compose")
    if a.location:
        a = u.ask(a.location[a.location.index("?") - 1:] if "?" in a.location else a.location)
    compose = re.search(r'"compose_id":"([^"]+)"', a.body)
    me = re.search(r'name="_from"[^>]*>.*?<option value="(\d+)"', a.body, re.S) or re.search(r'name="_from"[^>]*value="(\d+)"', a.body)
    if check("the window for a new message", a.code == 200 and compose and me, a):
        form = {"_token": request_token(a.body) or token, "_task": "mail", "_action": "send", "_id": compose.group(1), "_attachments": "", "_from": me.group(1), "_to": address,
                "_cc": "", "_bcc": "", "_replyto": "", "_followupto": "", "_subject": "from the webmail", "_draft_saveid": "", "_draft": "", "_is_html": "0", "_framed": "1",
                "_message": "Zażółć gęślą jaźń", "_store_target": "Sent", "_priority": "0"}
        a = u.ask("/?_task=mail&_unlock=loading1&_framed=1&_lang=en", form)
        check("a message sent from it", a.code == 200 and "sent_successfully" in a.body, a.body[-400:])
        check("... arrived", eventually(lambda: any("from the webmail" in m for m in inbox(address, password))))
    for path in ("?_task=settings", "?_task=settings&_action=identities", "?_task=settings&_action=folders", "?_task=settings&_action=plugin.managesieve", "?_task=addressbook"):
        a = u.ask("/" + path)
        check("page " + path, a.code == 200 and "Fatal error" not in a.body, a)

    group("a new password, chosen in the webmail")
    change = lambda new: u.ask("/?_task=settings&_action=plugin.password-save", {"_token": token, "_curpasswd": password, "_newpasswd": new, "_confpasswd": new})
    a = change("aaaaaaaaaaaa")
    check("one against the rules of the panel is refused", '"error"' in a.body and "_newpasswd" in a.body, messages_shown(a.body))
    a = change(new_password)
    check("a good one is saved", '"confirmation"' in a.body, messages_shown(a.body))
    a = u.ask("/?_task=logout&_token=" + token)
    check("signing out leads to the portal", a.code in (302, 303) and "portal.php" in a.location, a)
    check("the old password stops working", Browser().sign_in(address, password).get("ok") is False)
    x = Browser()
    r = x.sign_in(address, new_password)
    check("the new one works", r.get("ok") is True, r)
    a = Browser().ask("/?_task=mail&_action=list&_remote=1", headers={"X-Roundcube-Request": "x", "X-Requested-With": "XMLHttpRequest"})
    check("a session that ended is told to the open page", a.code == 200 and "session_error" in a.body, a)
    known = "roundcube_sessauth" in x.cookies
    x.cookies["roundcube_sessauth"] = "expired"
    a = x.ask("/?_task=mail")
    check("... and leads to the portal, not to the form of Roundcube", known and a.code == 302 and "/portal.php" in a.location, a)


def office(b, admin, admin_password, address, password):
    """The administrator's work with that mailbox, bans, the code from the phone."""
    group("the panel at work")
    confirm = {"admin_confirm_password": admin_password}
    check("the account is on the list", address in b.ask("/panel/index.php?tab=users").body)
    number = sql("SELECT id FROM virtual_users WHERE email = '%s'" % address)
    r = b.panel(ajax_stats="1")
    check("the counters see the wrong passwords", r.get("ok") is True and r.get("failed_mailbox", 0) >= 1, r)
    r = b.panel(ajax_quota_usage="1", ids=number)
    check("the size of the mailbox comes from Dovecot", (r.get("usage") or {}).get(number, {}).get("msgs", 0) >= 4, r)
    box = Imap()
    box.login(address, password)
    r = b.panel(ajax_connections="1", id=number)
    check("programs connected to the mailbox", r.get("ok") is True and "IMAP" in r.get("html", ""), r)
    r = b.panel(disconnect_user="1", user_id=number, user_email=address)
    check("... disconnected", r.get("ok") is True, r)
    for source in ("ssh", "dovecot", "postfix", "portal", "db"):
        r = b.fetch("/panel/index.php?ajax_scan=1&source=" + source, None)
        check("log scanner: " + source, "pairs" in r and not r.get("error"), r)
    r = b.panel(check_now="1")
    check("the self-check starts from the panel", r.get("ok") is True, r)
    r = b.panel(ajax_health="1")
    check("... and nothing on it is broken", r.get("ok") is True and r.get("state") in ("ok", "warn"), re.sub(r"<[^>]+>", " ", r.get("html", "")) or r)

    group("bans made in the panel")
    jail = {"f2b_ban": "1", "f2b_ip": "198.51.100.77", "f2b_jail": "recidive"}
    banned = lambda: "198.51.100.77" in run("fail2ban-client", "status", "recidive")[1]
    r = b.panel(ajax_f2b="1")
    check("Fail2Ban answers the panel", r.get("available") is True and {"mailpanel-portal", "dovecot", "postfix-sasl"} <= set(r.get("jails") or []), r)
    r = b.panel(**jail)
    check("a week needs the password", r.get("reauth") is True and not banned(), r)
    r = b.panel(**jail, **confirm)
    check("banned with it", r.get("ok") is True and banned(), r)
    r = b.panel(unban_ip="1", ip="198.51.100.77")
    check("unbanned", r.get("ok") is True and not banned(), r)
    r = b.panel(f2b_ban="1", f2b_ip="127.0.0.1", f2b_jail="recidive", **confirm)
    check("the own address is never banned", r.get("ok") is False, r)

    group("the code from the phone")
    r = b.panel(totp_start="1")
    secret = (r.get("data") or {}).get("secret", "")
    if check("a picture and a secret", "<svg" in (r.get("data") or {}).get("qr", "") and secret, r):
        r = b.panel(totp_enable="1", code=code_now(secret), **confirm)
        backup = (r.get("data") or {}).get("backup") or []
        check("switched on, with backup codes", r.get("ok") is True and len(backup) == 8, r)
        c, r = enter_panel(admin, admin_password)
        check("signing in asks for it", r.get("step") == "code", r)
        check("a wrong code is refused", c.portal("verify_code", code="000000").get("ok") is False)
        r = c.portal("verify_code", code=backup[0] if backup else "")
        check("a backup code lets in", r.get("ok") is True and "panel" in r.get("redirect", ""), r)
        r = b.panel(totp_disable="1", **confirm)
        check("switched off", r.get("ok") is True, r)

    group("deleting the mailbox and bringing it back")
    r = b.panel(delete_user_confirm="1", delete_user_id=number, delete_user_email=address, **confirm)
    check("deleted", r.get("ok") is True and r.get("done") is True, r)
    out = send(address, password, address, address, "after the deletion")
    check("it cannot send any more", out.startswith("535"), out)
    r = b.panel(ajax_fetch_deleted="1")
    stamp = re.search(r'data-email="%s" data-stamp="(\d{14})"' % re.escape(address), r.get("html", ""))
    if check("it waits among the deleted ones", stamp, r):
        r = b.panel(restore_user="1", restore_email=address, restore_stamp=stamp.group(1), restore_password=password, restore_password2=password, **confirm)
        check("brought back", r.get("ok") is True, r)
        check("with its messages", len(inbox(address, password)) >= 4)


def guesses(address):
    """Wrong passwords from three addresses, one for each service."""
    group("Fail2Ban against guessing")
    def imap(source, n):
        box = Imap(source)
        try:
            box.login(address, "wrong-%d" % n)
        except imaplib.IMAP4.error:
            pass
        finally:
            box.shutdown()

    def smtp(source, n):
        send(address, "wrong-%d" % n, address, address, "x", source=source)

    def portal(source, n):
        Browser(source=source).sign_in("guess%d@%s" % (n, DOMAIN), "wrong")

    for jail, port, last, attempt in (("dovecot", 993, 11, imap), ("postfix-sasl", 587, 12, smtp), ("mailpanel-portal", 443, 13, portal)):
        source = "203.0.113.%d" % last
        limit = int(run("fail2ban-client", "get", jail, "maxretry")[1])
        run("ip", "address", "add", source + "/32", "dev", "lo")
        try:
            for n in range(limit):
                attempt(source, n)
            check("%s: %d wrong passwords, and the address is banned" % (jail, limit), eventually(lambda: source in run("fail2ban-client", "status", jail)[1].split()),
                  run("fail2ban-client", "status", jail)[1])
            try:
                socket.create_connection((MAIL, port), 5, (source, 0)).close()
                check("... the firewall stops it", False, "port %d still answers %s" % (port, source))
            except OSError:
                check("... the firewall stops it", True)
        except OSError as e:
            check("%s: banned before %d wrong passwords" % (jail, limit), False, e)
        finally:
            run("fail2ban-client", "set", jail, "unbanip", source)
            run("ip", "address", "del", source + "/32", "dev", "lo")


def clean_up(name, address, admin):
    for table in ("virtual_users", "pending_accounts", "user_login_events", "send_counters", "deleted_accounts", "registration_events"):
        sql("DELETE FROM %s WHERE email = '%s'" % (table, address))
    sql("DELETE FROM throttle_events WHERE email IN ('%s', '%s') OR email LIKE 'guess%%@%s'" % (address, admin, DOMAIN))
    if not OPT.admin:
        sql("DELETE FROM panel_admins WHERE email = '%s'" % admin)
        sql("DELETE FROM admin_login_attempts WHERE username = '%s'" % admin)
    run("mariadb", "roundcube", "-e", "DELETE FROM users WHERE username = '%s'" % address)
    assert re.fullmatch(r"test-[0-9a-f]{8}", name)
    shutil.rmtree("/var/mail/vhosts/%s/%s" % (DOMAIN, name), ignore_errors=True)
    for entry in os.listdir("/var/mail/deleted") if os.path.isdir("/var/mail/deleted") else []:
        if name in entry:
            shutil.rmtree("/var/mail/deleted/" + entry, ignore_errors=True)


def main():
    name = "test-" + secrets.token_hex(4)
    address = "%s@%s" % (name, DOMAIN)
    password, new_password = "Aa1!" + secrets.token_urlsafe(12), "Bb2?" + secrets.token_urlsafe(12)
    admin, admin_password = OPT.admin or "admin-%s@%s" % (secrets.token_hex(4), DOMAIN), os.environ.get("ADMIN_PASSWORD") or "Cc3#" + secrets.token_urlsafe(14)
    if not OPT.admin:
        hashed = run("php", "-r", "echo password_hash(trim(stream_get_contents(STDIN)), PASSWORD_ARGON2ID);", data=admin_password)[1]
        sql("INSERT INTO panel_admins (email, pwd_hash, created_at) VALUES ('%s', '%s', NOW())" % (admin, hashed))
    try:
        mode = visitor(name, password)
        b = administrator(admin, admin_password)
        if mode and b:
            r = {"ok": True}
            if mode == "approval":
                r = b.panel(decide_pending="accept", pending_id=sql("SELECT id FROM pending_accounts WHERE email = '%s'" % address))
            elif mode == "closed":
                r = b.panel(create_user="1", nu_local=name, nu_domain=DOMAIN, nu_password=password, nu_password2=password)
            check("the mailbox exists (sign-up: %s)" % mode, r.get("ok") is True and sql("SELECT COUNT(*) FROM virtual_users WHERE email = '%s'" % address) == "1", r)
            person(address, password, new_password)
            office(b, admin, admin_password, address, new_password)
            if OPT.bans:
                guesses(address)
    except Exception as e:
        check("the test itself", False, "%s: %s (line %d)" % (type(e).__name__, e, sys.exc_info()[2].tb_next.tb_lineno if sys.exc_info()[2].tb_next else 0))
    finally:
        clean_up(name, address, admin)
    print("%s: %d passed, %d failed" % ("OK" if all(results) else "FAILED", results.count(True), results.count(False)))
    return 0 if all(results) else 1


if __name__ == "__main__":
    sys.exit(main())
