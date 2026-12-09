#!/usr/bin/env bash
# Enregistre le mot de passe de punchline@pouark.com APRÈS validation IMAP,
# puis démarre/redémarre le mailbot. Ne touche à rien si l'authentification échoue.
#
# Usage : bash ~/PKbots/punchline/set-password.sh
set -euo pipefail

UNIT="mailbot-punchline"
BOTCONF="$HOME/PKbots/punchline/bot.conf"
SECRETS="${SECRETS_DIR:-$HOME/PKsecrets}"
CONF="$SECRETS/mailbot-punchline.conf"

mkdir -p "$SECRETS"
touch "$CONF"
chmod 600 "$CONF"

read -rsp "Mot de passe de punchline@pouark.com : " PW
echo
read -rsp "Répète le mot de passe : " PW2
echo
[ -n "$PW" ] || { echo "vide, abandon" >&2; exit 1; }
[ "$PW" = "$PW2" ] || { echo "les deux saisies diffèrent, abandon (rien n'a été écrit)" >&2; exit 1; }

# 1. Valider avant d'écrire : si l'auth échoue, le fichier reste intact.
PW="$PW" python3 - "$BOTCONF" "$CONF" <<'PY'
import imaplib, os, sys

def read_conf(path):
    conf = {}
    try:
        for line in open(path, encoding="utf-8"):
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, _, v = line.partition("=")
            conf[k.strip()] = v.strip()
    except FileNotFoundError:
        pass
    return conf

conf = read_conf(sys.argv[1])
conf.update(read_conf(sys.argv[2]))
host = conf.get("IMAP_HOST", "").strip()
port = int(conf.get("IMAP_PORT", "993"))
user = conf.get("IMAP_USER", "").strip()
pwd = os.environ["PW"]
if not (host and user):
    print("KO : IMAP_HOST / IMAP_USER absents")
    sys.exit(1)
try:
    imap = imaplib.IMAP4_SSL(host, port, timeout=20)
    imap.login(user, pwd)
    typ, data = imap.select("INBOX")
    imap.logout()
    print(f"IMAP OK : {user} sur {host} ({data[0].decode()} message(s) dans INBOX)")
except Exception as exc:
    print(f"IMAP KO : {exc}")
    sys.exit(1)
PY

# 2. Écrire le mot de passe validé.
PW="$PW" python3 - "$CONF" <<'PY'
import os, pathlib, re, sys
p = pathlib.Path(sys.argv[1])
pw = os.environ["PW"]
text = p.read_text()
if re.search(r"^MAIL_PASSWORD=", text, re.M):
    text = re.sub(r"^MAIL_PASSWORD=.*$", "MAIL_PASSWORD=" + pw, text, flags=re.M)
else:
    text = text.rstrip("\n") + f"\nMAIL_PASSWORD={pw}\n"
p.write_text(text)
PY
chmod 600 "$CONF"

systemctl --user daemon-reload
systemctl --user enable "$UNIT"
systemctl --user restart "$UNIT"
sleep 2
printf '%s : %s\n' "$UNIT" "$(systemctl --user is-active "$UNIT")"
systemctl --user status "$UNIT" --no-pager | head -15
