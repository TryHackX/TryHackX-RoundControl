#!/bin/bash
# mailpanel-quota-warning.sh PERCENT user@domain
# Puts one e-mail into a mailbox that has passed PERCENT of its limit, also when it is full (99-roundcontrol-quota.conf).
# Exit codes: 0 delivered, 1 bad arguments, otherwise the code of dovecot-lda
LDA="/usr/lib/dovecot/dovecot-lda"
DOVEADM="/usr/bin/doveadm"

set -uo pipefail
export LC_ALL=C

percent=${1:-}
user=${2:-}
if [ "$#" -ne 2 ] || ! [[ "$percent" =~ ^[0-9]{1,3}$ ]] || ! [[ "$user" =~ ^[a-z0-9][a-z0-9._+-]*@[a-z0-9.-]+$ ]]; then
    echo "mailpanel-quota-warning: bad arguments" >&2
    exit 1
fi

mb() {
    awk -v kb="$1" 'BEGIN { mb = kb / 1024; if (mb < 10) printf "%.1f", mb; else printf "%d", mb }'
}
used='' limit='' left_pl='' left_en=''
read -r used limit < <("$DOVEADM" -f tab quota get -u "$user" 2>/dev/null | awk -F'\t' '$2 == "STORAGE" { print $3, $4 }')
if [[ "$used" =~ ^[0-9]+$ && "$limit" =~ ^[0-9]+$ ]] && [ "$limit" -gt 0 ]; then
    free=$((limit > used ? limit - used : 0))
    left_pl="Zajęte: $(mb "$used") MB z $(mb "$limit") MB, zostało: $(mb "$free") MB.
"
    left_en="Used: $(mb "$used") MB of $(mb "$limit") MB, left: $(mb "$free") MB.
"
fi

"$LDA" -d "$user" -o quota_enforce=no <<MAIL
From: "Serwer poczty / Mail server" <postmaster@${user##*@}>
To: <$user>
Subject: =?UTF-8?Q?Skrzynka_jest_zaj=C4=99ta_w_ponad_${percent}%?= / Your mailbox is more than ${percent}% full
Date: $(date -R)
Message-ID: <quota.$(date +%s).$$@${user##*@}>
MIME-Version: 1.0
Content-Type: text/plain; charset=UTF-8
Content-Transfer-Encoding: 8bit
Auto-Submitted: auto-generated

Twoja skrzynka $user jest zajęta w ponad $percent%.
${left_pl}Gdy miejsce się skończy, nowe wiadomości będą wracać do nadawców.
Żeby zwolnić miejsce, usuń stare wiadomości z dużymi załącznikami, a potem opróżnij foldery Kosz i Spam.

----

Your mailbox $user is more than $percent% full.
${left_en}When it is full, new messages will go back to their senders.
To make room, delete old messages with large attachments, then empty the folders Trash and Junk.
MAIL
