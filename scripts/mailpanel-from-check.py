#!/usr/bin/python3 -I
"""Milter of the submission ports (587, 465): the From header has to belong to the signed-in account.

Runs as mailpanel-from-check.service. `mailpanel-from-check.py --probe` asks the running service whether it still
rejects a foreign From: exit 0 it does, 1 it lets such mail through, 2 no answer.
"""

import argparse
import re
import socket
import struct
import subprocess
import sys
import threading
import time
import unicodedata
from email.errors import HeaderParseError
from email.header import decode_header
from email.utils import getaddresses

HOST = "127.0.0.1"
PORT = 8892
POSTMAP = "/usr/sbin/postmap"
POSTCONF = "/usr/sbin/postconf"
SENDER_MAP = "mysql:/etc/postfix/mysql-sender-login-maps.cf"

LOOKUP_SECONDS = 5
CACHE_SECONDS = 30
CACHE_ENTRIES = 2000
MAX_HEADER = 4096
MAX_SHOWN = 10
MAX_LABELS = 6

NOT_ONE = "The message must have exactly one From address"
NOT_YOURS = "The From address does not belong to the signed-in account"
NAME = "The name in the From field shows an address of somebody else"
SENDER = "The Sender field shows an address of somebody else"

SIMPLE = re.compile(r'\s*[^"<>(),;:\\]*<(?P<address>[^<>\s"(),;:\\@]+@[^<>\s"(),;:\\@]+)>\s*')
HIDDEN = re.compile(r'"(?:[^"\\]|\\.)*"|\((?:[^()\\]|\\.)*\)')
LOCAL_END = re.compile(r'[^\s@<>()\[\],;:]+$')
DOMAIN = re.compile(r'[A-Za-z0-9.-]+')
LABEL = re.compile(r'[a-z0-9_-]+')
REVERSED = re.compile("[\u202d\u202e]")
UNSEEN = {"\u115f", "\u1160", "\u2800", "\u3164", "\uffa0"}
ALIKE = str.maketrans("\u0430\u0435\u043e\u0440\u0441\u0443\u0445\u0456\u0458\u0455\u0501\u051b\u051d\u04bb\u04cf\u0261\u0131\u03bf\u03b1\u03bd\u03c1\u03c4\u03c5\u03b9\u03ba\u03c7",
                      "aeopcyxijsdqwhlgioavptuikx")


class MapError(Exception):
    """A Postfix table did not answer."""


class Unreadable(Exception):
    """A header that mail programs may decode in different ways."""


def log(level, text):
    clean = "".join(c if c.isprintable() else "?" for c in text)
    print(f"<{level}>{clean[:600]}", file=sys.stderr, flush=True)


def fold(text):
    """The text as a reader sees it: other forms of letters made plain, invisible characters left out."""
    text = unicodedata.normalize("NFKC", text).replace("\u3002", ".")
    return "".join(c for c in text if unicodedata.category(c) not in ("Cf", "Mn", "Me") and c not in UNSEEN)


class Maps:
    """Postfix lookup tables, asked through postmap -q and remembered for a short while."""

    def __init__(self, config_dir, sender_map, domains):
        self.config_dir = config_dir
        self.sender_map = sender_map
        self.domain_names = {d.lower() for d in domains if ":" not in d}
        self.domain_maps = [re.sub(r"^proxy:", "", d) for d in domains if ":" in d]
        self.cache = {}
        self.lock = threading.Lock()

    def lookup(self, table, key):
        now = time.monotonic()
        with self.lock:
            until, value = self.cache.get((table, key), (0, None))
        if until > now:
            return value
        try:
            p = subprocess.run([POSTMAP, "-c", self.config_dir, "-q", key, table], stdin=subprocess.DEVNULL,
                               capture_output=True, timeout=LOOKUP_SECONDS, encoding="utf-8", errors="replace")
        except (OSError, subprocess.TimeoutExpired) as e:
            raise MapError(f"{table}: {e.__class__.__name__}") from e
        if p.returncode != 0 and (p.returncode != 1 or re.search(r"\b(?:fatal|panic):", p.stderr)):
            raise MapError(f"{table}: {p.stderr.strip()[-300:] or 'exit ' + str(p.returncode)}")
        value = p.stdout.strip() if p.returncode == 0 else None
        with self.lock:
            if len(self.cache) >= CACHE_ENTRIES:
                self.cache.clear()
            self.cache[(table, key)] = (now + CACHE_SECONDS, value)
        return value

    def ours(self, domain):
        """Whether this is a mail domain of the server or a name inside of one."""
        labels = fold(domain).lower().strip(".").split(".")[-MAX_LABELS:]
        if not all(LABEL.fullmatch(part) for part in labels):
            return False
        names = [".".join(labels[i:]) for i in range(max(1, len(labels) - 1))]
        return any(n in self.domain_names or any(self.lookup(t, n) is not None for t in self.domain_maps) for n in names)

    def owns(self, login, address):
        login, address = login.lower(), address.lower()
        local, _, domain = address.rpartition("@")
        plain = local.partition("+")[0] + "@" + domain
        if login in (address, plain):
            return True
        if not address.isascii():
            return False
        for key in dict.fromkeys((address, plain, "@" + domain)):
            owners = self.lookup(self.sender_map, key)
            if owners:
                return login in re.split(r"[\s,]+", owners.lower())
        return False


def unfold(value):
    value = re.sub(r"\r?\n[ \t]+", " ", value).strip()
    if len(value) > MAX_HEADER or re.search(r"[\x00-\x08\x0a-\x1f\x7f]", value):
        raise Unreadable
    return value


def one_address(value):
    """The address of a header with exactly one address, otherwise None."""
    m = SIMPLE.fullmatch(value)
    if m:
        return m["address"]
    if re.search(r"[;:]", HIDDEN.sub("", value)):
        return None
    found = getaddresses([value], strict=True)
    if len(found) == 1 and re.fullmatch(r"[^\s@]+@[^\s@]+", found[0][1]):
        return found[0][1]
    return None


def shown_addresses(value):
    """Every address a reader may see in the header: in the name, in a comment, encoded or written with look-alikes."""
    parts = []
    try:
        for part, charset in decode_header(value):
            if isinstance(part, bytes):
                part = part.decode(charset or "latin-1", "replace")
            parts.append(part)
    except (HeaderParseError, LookupError, ValueError) as e:
        raise Unreadable from e
    text = "".join(parts)
    if REVERSED.search(text):
        raise Unreadable
    text = re.sub(r"\\(.)", r"\1", fold(text)).replace('"', "").lower().translate(ALIKE)
    found = []
    for at in (m.start() for m in re.finditer("@", text)):
        before, after = text[max(0, at - 320):at], text[at + 1:at + 320]
        if before[-1:].isspace() and after[:1].isspace():
            continue
        local = LOCAL_END.search(before.rstrip())
        domain = DOMAIN.match(after.lstrip())
        if domain:
            found.append(((local[0] if local else ""), domain[0].strip(".-")))
    return found


def foreign(login, shown, maps):
    """Whether one of these addresses belongs to this server, but not to the account."""
    return any(maps.ours(domain) and not maps.owns(login, f"{local}@{domain}") for local, domain in shown)


def verdict(login, froms, resents, maps, senders=()):
    """None when the message may go out, otherwise the sentence for the sender."""
    if len(froms) != 1:
        return NOT_ONE
    try:
        value = unfold(froms[0])
        address = one_address(value)
        if address is None:
            return NOT_ONE
        if not maps.owns(login, address):
            resent = one_address(unfold(resents[0])) if resents else None
            if resent is None or not maps.owns(login, resent) or maps.ours(address.rpartition("@")[2]):
                return NOT_YOURS
        shown = shown_addresses(value)
        others = [(local, domain) for local, domain in shown if f"{local}@{domain}".lower() != address.lower()]
        if len(shown) > MAX_SHOWN or foreign(login, others, maps):
            return NAME
        shown = [found for header in senders for found in shown_addresses(unfold(header))]
        if len(shown) > MAX_SHOWN or foreign(login, shown, maps):
            return SENDER
    except (Unreadable, RecursionError, ValueError):
        return NOT_ONE
    return None


def serve(host, port, maps):
    import Milter

    class FromCheck(Milter.Base):
        def __init__(self):
            self.login = None
            self.froms = []
            self.resents = []
            self.senders = []

        def envfrom(self, sender, *args):
            self.login = self.getsymval("{auth_authen}")
            self.froms = []
            self.resents = []
            self.senders = []
            return Milter.CONTINUE if self.login else Milter.ACCEPT

        @Milter.noreply
        def header(self, name, value):
            name = name.strip().lower()
            if name == "from":
                self.froms.append(value)
            elif name == "resent-from":
                self.resents.append(value)
            elif name == "sender":
                self.senders.append(value)
            return Milter.CONTINUE

        def eom(self):
            queue_id = self.getsymval("i") or "-"
            try:
                reason = verdict(self.login, self.froms, self.resents, maps, self.senders)
            except (MapError, OSError, MemoryError) as e:
                log(4, f"{queue_id}: NOT CHECKED, the mail of {self.login} was let through: {e.__class__.__name__}: {e}")
                return Milter.ACCEPT
            except Exception as e:
                log(4, f"{queue_id}: this From header stopped the check: {e.__class__.__name__}: {e}")
                reason = NOT_ONE
            if reason is None:
                return Milter.ACCEPT
            log(5, f"{queue_id}: rejected: login={self.login} from={' | '.join(self.froms)[:200]!r}: {reason}")
            self.setreply("550", "5.7.1", reason)
            return Milter.REJECT

    Milter.factory = FromCheck
    Milter.set_flags(0)
    log(6, f"listening on {host}:{port}, senders {maps.sender_map}, domains {', '.join(sorted(maps.domain_names) + maps.domain_maps)}")
    Milter.runmilter("mailpanel-from-check", f"inet:{port}@{host}", timeout=60)


def probe(host, port, login, sender):
    """Speaks the milter protocol as Postfix does: exit code 0 rejected, 1 let through, 2 no answer."""
    skip = {b"M": 0x4, b"L": 0x20, b"N": 0x40}
    silent = {b"M": 0x4000, b"L": 0x80, b"N": 0x40000}
    try:
        with socket.create_connection((host, port), timeout=10) as s, s.makefile("rwb") as f:

            def ask(command, data=b"", answer=True):
                f.write(struct.pack("!I", len(data) + 1) + command + data)
                f.flush()
                if not answer:
                    return b""
                return f.read(struct.unpack("!I", f.read(4))[0])

            options = struct.unpack("!III", ask(b"O", struct.pack("!III", 6, 0x1FF, 0x1FFFFF))[1:13])[2]
            ask(b"D", b"M{auth_authen}\0" + login.encode() + b"\0", answer=False)
            for command, data in ((b"M", b"<" + login.encode() + b">\0"), (b"L", b"From\0" + sender.encode() + b"\0"), (b"N", b"")):
                if options & skip[command]:
                    continue
                reply = ask(command, data, answer=not options & silent[command])
                if reply[:1] in (b"y", b"r", b"t", b"a"):
                    break
            else:
                reply = ask(b"E")
            ask(b"Q", answer=False)
    except (OSError, struct.error) as e:
        print(f"no answer: {e}")
        return 2
    print(reply[1:].rstrip(b"\0").decode("utf-8", "replace") if reply[:1] == b"y" else "let through")
    return 0 if reply[:1] in (b"y", b"r") else 1


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--host", default=HOST)
    p.add_argument("--port", type=int, default=PORT)
    p.add_argument("--config-dir", default="/etc/postfix")
    p.add_argument("--sender-map", default=SENDER_MAP)
    p.add_argument("--domains", help="tables or names of the mail domains (default: virtual_mailbox_domains of Postfix)")
    p.add_argument("--probe", action="store_true", help="ask the running service instead of starting one")
    p.add_argument("--login", default="probe@from-check.invalid")
    p.add_argument("--sender", default="someone@from-check.invalid")
    a = p.parse_args()
    if a.probe:
        return probe(a.host, a.port, a.login, a.sender)
    domains = a.domains
    if domains is None:
        domains = subprocess.run([POSTCONF, "-c", a.config_dir, "-hx", "virtual_mailbox_domains"], capture_output=True,
                                 timeout=20, check=True, encoding="utf-8").stdout
    names = [d for d in re.split(r"[\s,]+", domains) if d]
    if not names:
        log(4, "virtual_mailbox_domains is empty: names in the From field are not checked")
    serve(a.host, a.port, Maps(a.config_dir, a.sender_map, names))
    return 0


if __name__ == "__main__":
    sys.exit(main())
