#!/usr/bin/env python3
"""Mailbot PK Punchline — punchline@pouark.com.

Reçoit un mail, en extrait une punchline FR (et éventuellement EN), la programme
dans le plugin WordPress PK Punchline Sharing, puis répond dans le fil.

Architecture calquée sur les mailbots PKwp / PKai / PKrs de pkcli :
  IMAP o2switch -> archive .eml -> job JSON -> REST WordPress -> réponse SMTP
  -> déplacement du mail dans INBOX.Publies.

Aucune dépendance externe : stdlib uniquement.

Usage :
  punchline_bot.py --loop           # service systemd
  punchline_bot.py --once           # un cycle (poll + traitement + cron WP)
  punchline_bot.py --process-only   # traite la file sans poller
  punchline_bot.py --test-parse F   # parse un .eml et affiche le job
  punchline_bot.py --status         # état de la configuration et de la file
  punchline_bot.py --dry-run --once # ne poste rien sur WordPress
"""

import argparse
import base64
import fcntl
import glob
import html
import imaplib
import json
import os
import re
import smtplib
import ssl
import sys
import time
import traceback
import urllib.error
import urllib.request
from email import message_from_bytes, message_from_string
from email.header import decode_header, make_header
from email.message import EmailMessage
from email.utils import make_msgid, parseaddr
from html.parser import HTMLParser
from pathlib import Path

BASE = Path(__file__).resolve().parent
VAR = BASE / "var"
SPOOL = VAR / "spool"
MAILS = SPOOL / "mails"
MEDIA = SPOOL / "media"
PENDING = SPOOL / "pending"
PROCESSED = SPOOL / "processed"
FAILED = SPOOL / "failed"
REJECTED = SPOOL / "rejected"
LOGS = VAR / "logs"
SEEN = SPOOL / ".seen_msgids"
LOCK = VAR / "run.lock"
LOG_FILE = LOGS / "bot.log"

CONF = BASE / "bot.conf"
LOCAL_CONF = Path.home() / ".config" / "mailbot-punchline" / "bot.local.conf"

USER_AGENT = (
    "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) "
    "AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36"
)

RE_URL = re.compile(r"https?://[^\s<>\"')\]]+", re.I)
RE_DIRECTIVE = re.compile(r"^\s*(FR|EN|DATE|HOUR|HEURE)\s*:\s*(.*)$", re.I)
RE_QUOTE_START = re.compile(
    r"^(?:-{2,}\s*Original Message\s*-{2,}|On .+ wrote\s*:|Le .+ a écrit\s*:|De\s*:\s*.+)$",
    re.I,
)
RE_MODIFICATION = re.compile(
    r"\b(?:modification|modifier|modifie|mettre?\s+[aà]\s+jour|update|edit)\b",
    re.I,
)
RE_MODIFICATION_CMD = re.compile(
    r"^\s*(?:(?:peux[- ]tu|merci\s+de|il\s+faut)\s+)?(?:modification|modifier|modifie|mettre?\s+[aà]\s+jour|update|edit)\b",
    re.I | re.M,
)
RE_TARGET_ID = re.compile(
    r"\bID(?:\s+(?:de\s+(?:la\s+)?)?(?:punchline|post))?\s*[:#=]?\s*(\d{1,12})\b",
    re.I,
)
RE_TARGET_REF = re.compile(
    r"\b(?:punchline|post)\s+(?:existante?s?\s+)?(?:n[°o]\s*|#)\s*(\d{1,12})\b",
    re.I,
)


# ---------------------------------------------------------------------------
# Infrastructure
# ---------------------------------------------------------------------------

def ensure_dirs():
    for path in (MAILS, MEDIA, PENDING, PROCESSED, FAILED, REJECTED, LOGS):
        path.mkdir(parents=True, exist_ok=True)


def log(message):
    ensure_dirs()
    line = f"{time.strftime('%Y-%m-%d %H:%M:%S')} {message}\n"
    try:
        if LOG_FILE.exists() and LOG_FILE.stat().st_size > 2_000_000:
            LOG_FILE.unlink()
    except OSError:
        pass
    with open(LOG_FILE, "a", encoding="utf-8") as fh:
        fh.write(line)


def load_conf():
    conf = {}
    for path in (CONF, LOCAL_CONF):
        try:
            with open(path, encoding="utf-8") as fh:
                for raw in fh:
                    line = raw.strip()
                    if not line or line.startswith("#") or "=" not in line:
                        continue
                    key, _, value = line.partition("=")
                    conf[key.strip()] = value.strip()
        except FileNotFoundError:
            continue
    return conf


def decode_header_value(value):
    if not value:
        return ""
    try:
        return str(make_header(decode_header(value)))
    except Exception:
        return str(value)


def imap_connect(conf):
    host = conf.get("IMAP_HOST", "").strip()
    user = conf.get("IMAP_USER", "").strip() or conf.get("BOT_ADDRESS", "").strip()
    password = conf.get("MAIL_PASSWORD", "").strip()
    if not host or not user or not password:
        raise RuntimeError("IMAP_HOST / IMAP_USER / MAIL_PASSWORD manquants")
    port = int(conf.get("IMAP_PORT", "993"))
    imap = imaplib.IMAP4_SSL(host, port, timeout=30)
    imap.login(user, password)
    return imap


def imap_processed_folder(conf):
    return conf.get("IMAP_PROCESSED_FOLDER", "INBOX.Publies").strip() or "INBOX.Publies"


def move_to_processed(imap, num, folder):
    try:
        imap.create(folder)
    except Exception:
        pass
    try:
        typ, _ = imap.copy(num, folder)
        moved = typ == "OK"
    except Exception as exc:
        log(f"WARN copie IMAP vers {folder}: {exc}")
        moved = False
    if moved:
        imap.store(num, "+FLAGS", "\\Deleted")
    else:
        imap.store(num, "+FLAGS", "\\Seen")


# ---------------------------------------------------------------------------
# Parsing mail
# ---------------------------------------------------------------------------

class HTMLText(HTMLParser):
    def __init__(self):
        super().__init__()
        self.parts = []

    def handle_data(self, data):
        self.parts.append(data)

    def text(self):
        return "".join(self.parts)


def get_body(msg):
    if msg.is_multipart():
        for part in msg.walk():
            if part.get_content_type() == "text/plain":
                payload = part.get_payload(decode=True)
                if payload:
                    charset = part.get_content_charset() or "utf-8"
                    return payload.decode(charset, errors="replace")
        for part in msg.walk():
            if part.get_content_type() == "text/html":
                payload = part.get_payload(decode=True)
                if payload:
                    charset = part.get_content_charset() or "utf-8"
                    raw = payload.decode(charset, errors="replace")
                    parser = HTMLText()
                    parser.feed(raw)
                    return html.unescape(parser.text())
        return ""
    payload = msg.get_payload(decode=True)
    if payload is None:
        return str(msg.get_payload())
    charset = msg.get_content_charset() or "utf-8"
    raw = payload.decode(charset, errors="replace")
    if msg.get_content_type() == "text/html":
        parser = HTMLText()
        parser.feed(raw)
        return html.unescape(parser.text())
    return raw


def clean_body(text):
    text = text.replace("\r\n", "\n").replace("\r", "\n")
    lines = []
    for line in text.splitlines():
        stripped = line.strip()
        if stripped.startswith(">"):
            continue
        if stripped in ("--", "-- "):
            break
        if RE_QUOTE_START.match(stripped):
            break
        lines.append(line.rstrip())
    while lines and not lines[0].strip():
        lines.pop(0)
    while lines and not lines[-1].strip():
        lines.pop()
    return "\n".join(lines)


def strip_markdown(text):
    text = re.sub(r"```[a-zA-Z]*\s*", "", text)
    text = text.replace("```", "")
    text = re.sub(r"\*\*(.+?)\*\*", r"\1", text, flags=re.S)
    text = re.sub(r"__(.+?)__", r"\1", text, flags=re.S)
    text = re.sub(r"^\s*\*(.+?)\*\s*$", r"\1", text, flags=re.S)
    text = re.sub(r"^\s*(?:punchline|texte)\s*:\s*", "", text, flags=re.I)
    text = re.sub(r"\n{3,}", "\n\n", text)
    return text.strip()


def parse_directives(text):
    """Retourne {fr, en, date, hour} si des labels FR/EN/DATE/HOUR existent."""
    current = None
    sections = {"fr": [], "en": [], "date": [], "hour": []}
    found = False
    for line in text.splitlines():
        match = RE_DIRECTIVE.match(line)
        if match:
            key = match.group(1).lower()
            if key == "heure":
                key = "hour"
            current = key
            found = True
            rest = match.group(2).strip()
            if rest:
                sections[current].append(rest)
            continue
        if current:
            sections[current].append(line)
    if not found:
        return None
    return {key: "\n".join(value).strip() for key, value in sections.items()}


def split_fr_en(text):
    """Sépare FR/EN sur une ligne --- (premier séparateur)."""
    lines = text.splitlines()
    for index, line in enumerate(lines):
        if line.strip() == "---":
            first = "\n".join(lines[:index]).strip()
            second = "\n".join(lines[index + 1:]).strip()
            if first and second:
                return first, second
    return text.strip(), ""


def normalize_hour(value):
    value = value.strip()
    match = re.match(r"^(\d{1,2})[:hH](\d{2})$", value)
    if not match:
        return ""
    hour, minute = int(match.group(1)), int(match.group(2))
    if 0 <= hour <= 23 and 0 <= minute <= 59:
        return f"{hour:02d}:{minute:02d}"
    return ""


def normalize_date(value):
    value = value.strip()
    if re.match(r"^\d{4}-\d{2}-\d{2}$", value):
        return value
    return ""


IMAGE_TYPES = {"image/jpeg", "image/png", "image/webp", "image/gif"}
IMAGE_EXT = {"image/jpeg": ".jpg", "image/png": ".png", "image/webp": ".webp", "image/gif": ".gif"}


def extract_image(msg, conf):
    """Extrait la meilleure image du mail (pièce jointe prioritaire, puis la plus grande)."""
    try:
        max_mb = float(conf.get("MAX_IMAGE_MB", "10") or 10)
    except ValueError:
        max_mb = 10.0
    max_bytes = int(max_mb * 1024 * 1024)
    candidates = []
    for part in msg.walk():
        if part.get_content_maintype() != "image":
            continue
        ctype = (part.get_content_type() or "").lower()
        filename = decode_header_value(part.get_filename() or "")
        if ctype not in IMAGE_TYPES:
            ext = Path(filename).suffix.lower().lstrip(".")
            inferred = {"jpg": "image/jpeg", "jpeg": "image/jpeg", "png": "image/png", "webp": "image/webp", "gif": "image/gif"}.get(ext, "")
            if inferred:
                ctype = inferred
        if ctype not in IMAGE_TYPES:
            continue
        payload = part.get_payload(decode=True)
        if not payload:
            continue
        disposition = (part.get("Content-Disposition") or "").lower()
        candidates.append({
            "attachment": disposition.startswith("attachment"),
            "size": len(payload),
            "filename": filename,
            "type": ctype,
            "data": payload,
        })
    if not candidates:
        return None, ""
    candidates.sort(key=lambda item: (item["attachment"], item["size"]), reverse=True)
    chosen = candidates[0]
    if chosen["size"] > max_bytes:
        return None, f"Image trop lourde ({chosen['size'] / 1048576:.1f} Mo, max {max_mb:g} Mo)."
    filename = re.sub(r"[^A-Za-z0-9._-]", "_", chosen["filename"] or f"image-{int(time.time())}")
    if "." not in filename:
        filename += IMAGE_EXT.get(chosen["type"], ".img")
    path = MEDIA / f"{time.time():.0f}_{filename}"
    path.write_bytes(chosen["data"])
    return {"path": str(path), "name": filename, "type": chosen["type"]}, ""


def modification_preamble(text):
    """Premier bloc d'instruction avant les labels FR/EN ou une ligne vide."""
    preamble_lines = []
    for line in text.splitlines():
        if RE_DIRECTIVE.match(line):
            break
        if not line.strip():
            if preamble_lines:
                break
            continue
        preamble_lines.append(line)
    return "\n".join(preamble_lines)


def is_modification_request(text):
    """Vrai si le préambule demande explicitement une modification."""
    preamble = modification_preamble(text)
    if not RE_MODIFICATION_CMD.search(preamble):
        return False
    return bool(re.search(r"\b(?:punchline|post|ID)\b", preamble, re.I))


def detect_modification_target(text):
    """Retourne l'ID de la punchline à modifier si le mail est une demande de modification."""
    if not is_modification_request(text):
        return 0
    preamble = modification_preamble(text)
    match = RE_TARGET_ID.search(preamble) or RE_TARGET_REF.search(preamble)
    if match:
        target = int(match.group(1))
        if target > 0:
            return target
    return 0


def detect_retry_command(text):
    """Retourne (target_id, network) si le mail est une commande RELANCER / RETRY."""
    preamble = modification_preamble(text)
    match = re.search(
        r"(?:^|\n)\s*(?:(?:peux[- ]tu|merci\s+de|il\s+faut)\s+)?(?:relancer|relance|retry)\b[^\n]*",
        preamble,
        re.I,
    )
    if not match:
        return None
    line = match.group(0)
    id_match = re.search(r"\b(\d{1,12})\b", line)
    target = int(id_match.group(1)) if id_match else 0
    has_li = bool(re.search(r"\blinkedin\b", line, re.I))
    has_x = bool(re.search(r"(?<![A-Za-z])x(?![A-Za-z])|\btwitter\b", line, re.I))
    network = "linkedin" if has_li and not has_x else ("x" if has_x and not has_li else "")
    return target, network


def strip_modification_preamble(text, target_id):
    """Sans labels FR/EN, retire le bloc d'instruction de modification en tête."""
    if target_id <= 0:
        return text
    lines = text.splitlines()
    if any(RE_DIRECTIVE.match(line) for line in lines):
        return text
    for index, line in enumerate(lines):
        if not line.strip():
            head = "\n".join(lines[:index])
            if RE_MODIFICATION.search(head) and str(target_id) in head:
                return "\n".join(lines[index + 1:]).strip()
            break
    return text


def parse_mail(raw, conf):
    """Parse un mail brut -> dict de job, ou None si expéditeur non autorisé."""
    try:
        msg = message_from_bytes(raw)
    except Exception as exc:
        log(f"ERROR parse mail: {exc}")
        return None

    from_addr = parseaddr(decode_header_value(msg.get("From", "")))[1].lower()
    allowed = {item.strip().lower() for item in conf.get("ALLOWED_SENDERS", "").split(",") if item.strip()}
    if from_addr not in allowed:
        safe = re.sub(r"[^A-Za-z0-9@._-]", "_", from_addr or "unknown")
        (REJECTED / f"{time.time():.0f}_{safe}.eml").write_bytes(raw)
        log(f"REJECT expéditeur non autorisé: {from_addr}")
        return None

    subject = re.sub(r"[\r\n]+", " ", decode_header_value(msg.get("Subject"))).strip()
    body = strip_markdown(clean_body(get_body(msg)))
    message_id = (msg.get("Message-ID", "") or "").strip()
    image, image_error = extract_image(msg, conf)
    image_url = ""
    if image is None:
        for url in RE_URL.findall(body):
            if re.search(r"\.(?:jpe?g|png|webp|gif)(?:\?|$)", url, re.I):
                image_url = url
                break

    retry_info = detect_retry_command(body)
    if retry_info is not None:
        target_id, retry_network = retry_info
        fr, en, date, hour = "", "", "", ""
        action = "retry"
    else:
        retry_network = ""
        mod_requested = is_modification_request(body)
        target_id = detect_modification_target(body) if mod_requested else 0
        directives = parse_directives(body)
        if directives:
            fr = directives.get("fr", "").strip()
            en = directives.get("en", "").strip()
            date = normalize_date(directives.get("date", ""))
            hour = normalize_hour(directives.get("hour", ""))
        else:
            body_for_text = strip_modification_preamble(body, target_id)
            fr, en = split_fr_en(body_for_text)
            date, hour = "", ""
            if not fr:
                fr = re.sub(r"^(?:re|fwd|tr)\s*:\s*", "", subject, flags=re.I).strip()
        fr = strip_markdown(fr)
        en = strip_markdown(en)
        action = "update" if mod_requested else "create"

    return {
        "from": from_addr,
        "subject": subject or "(sans objet)",
        "message_id": message_id,
        "action": action,
        "target_id": target_id,
        "network": retry_network,
        "text_fr": fr,
        "text_en": en,
        "date": date,
        "time": hour,
        "image_path": image["path"] if image else "",
        "image_name": image["name"] if image else "",
        "image_type": image["type"] if image else "",
        "image_url": image_url,
        "image_error": image_error,
        "received_at": int(time.time()),
        "attempts": 0,
        "last_error": "",
        "next_try": 0,
    }


# ---------------------------------------------------------------------------
# WordPress REST
# ---------------------------------------------------------------------------

def wp_credentials(conf):
    url = conf.get("WP_URL", "").strip()
    user = conf.get("WP_USER", "").strip()
    password = conf.get("WP_APP_PASSWORD", "").strip()
    if url and user and password:
        return url.rstrip("/"), user, password
    path = Path(conf.get("WP_CREDENTIALS", "/home/clm/PKwp/secrets/wp-credentials")).expanduser()
    try:
        lines = [line.strip() for line in path.read_text(encoding="utf-8").splitlines()]
    except FileNotFoundError:
        raise RuntimeError(f"Credentials WordPress introuvables: {path}")
    lines = [line for line in lines if line]
    if len(lines) < 3:
        raise RuntimeError(f"Format credentials WordPress invalide: {path}")
    return lines[0].rstrip("/"), lines[1], lines[2]


def wp_request(conf, method, endpoint, payload=None, dry_run=False):
    url, user, password = wp_credentials(conf)
    full = url + endpoint
    if dry_run:
        return {"ok": True, "dry_run": True, "url": full, "payload": payload}
    token = base64.b64encode(f"{user}:{password}".encode("utf-8")).decode("ascii")
    headers = {
        "Authorization": f"Basic {token}",
        "Accept": "application/json",
        "User-Agent": USER_AGENT,
    }
    data = None
    if payload is not None:
        data = json.dumps(payload).encode("utf-8")
        headers["Content-Type"] = "application/json"
    request = urllib.request.Request(full, data=data, method=method, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=120) as response:
            body = response.read().decode("utf-8", errors="replace")
            parsed = json.loads(body) if body.strip() else {}
            return parsed if isinstance(parsed, dict) else {"ok": True, "data": parsed}
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", errors="replace")
        try:
            parsed = json.loads(body)
        except Exception:
            parsed = {"error": body}
        message = parsed.get("error") or parsed.get("message") or f"HTTP {exc.code}"
        raise RuntimeError(f"WordPress HTTP {exc.code}: {message}")
    except urllib.error.URLError as exc:
        raise RuntimeError(f"WordPress réseau: {exc.reason}")


def wp_upload_media(conf, path, filename, content_type):
    """Upload une image dans la médiathèque WordPress et retourne l'ID."""
    url, user, password = wp_credentials(conf)
    data = Path(path).read_bytes()
    token = base64.b64encode(f"{user}:{password}".encode("utf-8")).decode("ascii")
    safe_name = re.sub(r'[\r\n"]', "", filename or Path(path).name or "image.jpg")
    headers = {
        "Authorization": f"Basic {token}",
        "Accept": "application/json",
        "User-Agent": USER_AGENT,
        "Content-Type": content_type or "image/jpeg",
        "Content-Disposition": f'attachment; filename="{safe_name}"',
    }
    request = urllib.request.Request(url + "/wp-json/wp/v2/media", data=data, method="POST", headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=120) as response:
            body = response.read().decode("utf-8", errors="replace")
            try:
                parsed = json.loads(body) if body.strip() else {}
            except Exception:
                parsed = {}
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", errors="replace")
        try:
            parsed = json.loads(body)
        except Exception:
            parsed = {"error": body}
        message = parsed.get("error") or parsed.get("message") or f"HTTP {exc.code}"
        raise RuntimeError(f"Média WordPress HTTP {exc.code}: {message}")
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Média WordPress réseau: {exc.reason}")
    media_id = int(parsed.get("id", 0) or 0) if isinstance(parsed, dict) else 0
    if media_id <= 0:
        match = re.search(r'"id"\s*:\s*(\d+)', body)
        if match:
            media_id = int(match.group(1))
    if media_id <= 0:
        raise RuntimeError(f"Média WordPress: réponse sans id ({body[:200]})")
    return media_id


def wp_status(conf):
    try:
        return wp_request(conf, "GET", "/wp-json/pkpunchline/v1/status")
    except Exception as exc:
        log(f"WARN status WordPress: {exc}")
        return {}


def wp_cron(conf, dry_run=False):
    try:
        return wp_request(conf, "POST", "/wp-json/pkpunchline/v1/cron", {}, dry_run=dry_run)
    except Exception as exc:
        log(f"WARN cron WordPress: {exc}")
        return {}


# ---------------------------------------------------------------------------
# Réponse mail
# ---------------------------------------------------------------------------

def build_reply(job, result, error=""):
    msg = EmailMessage()
    bot_address = job.get("_bot_address", "")
    msg["From"] = bot_address
    msg["To"] = job.get("from", "")
    msg["Subject"] = "Re: " + (job.get("subject") or "punchline")
    if job.get("message_id"):
        msg["In-Reply-To"] = job["message_id"]
        msg["References"] = job["message_id"]
    msg["Message-ID"] = make_msgid(domain="pouark.com")

    if error:
        if job.get("action") == "retry":
            headline = "La relance n’a pas pu être effectuée."
        else:
            action_label = "modifiée" if job.get("action") == "update" else "programmée"
            headline = f"La punchline n’a pas pu être {action_label}."
        msg.set_content(
            f"{headline}\n\n"
            f"Erreur : {error}\n\n"
            "Corrige le mail puis renvoie-le. Le message d’origine est conservé dans la boîte.\n"
        )
        return msg

    date = result.get("date", "")
    hour = result.get("time", "")
    edit_url = result.get("edit_url", "")
    calendar_url = result.get("calendar_url", "")
    text_fr = result.get("text_fr", job.get("text_fr", ""))
    text_en = result.get("text_en", job.get("text_en", ""))
    existing = result.get("existing")
    is_update = job.get("action") == "update" or bool(result.get("updated"))

    lines = []
    if existing:
        lines.append("Punchline déjà programmée ✅")
    elif is_update:
        lines.append("Punchline modifiée ✅")
    else:
        lines.append("Punchline programmée ✅")
    lines.append("")
    lines.append(f"Date : {date} à {hour}")
    lines.append("LinkedIn : français")
    thread_count = int(result.get("x_thread_count", 1) or 1)
    if thread_count > 1:
        lines.append(f"X : thread de {thread_count} tweets (ou post long si X Premium)")
    else:
        lines.append("X : anglais" + (" (traduction automatique)" if not text_en else ""))
    thread_chunks = result.get("x_thread") or []
    if thread_count > 1 and isinstance(thread_chunks, list) and thread_chunks:
        lines.append("")
        lines.append("Découpage proposé pour X (paragraphes entiers, phrases non coupées) :")
        for index, chunk in enumerate(thread_chunks):
            lines.append("")
            lines.append(f"--- Tweet {index + 1}/{len(thread_chunks)} ---")
            lines.append(str(chunk))
        lines.append("")
    image_id = int(result.get("image_id", 0) or 0)
    image_url = result.get("image_url", "") or job.get("image_url", "")
    if image_id > 0 or image_url:
        lines.append("Image : oui")
        if image_url:
            lines.append(image_url)
    else:
        lines.append("Image : non")
    if result.get("dry_run"):
        lines.append("Mode dry-run : LinkedIn et X ne seront pas publiés.")
    lines.append("")
    lines.append("FR :")
    lines.append(text_fr)
    if text_en:
        lines.append("")
        lines.append("EN :")
        lines.append(text_en)
    lines.append("")
    if edit_url:
        lines.append(f"Modifier : {edit_url}")
    if calendar_url:
        lines.append(f"Calendrier : {calendar_url}")
    msg.set_content("\n".join(lines))
    return msg


def send_email_message(conf, msg, success_log):
    host = conf.get("SMTP_HOST", "").strip()
    port = int(conf.get("SMTP_PORT", "465"))
    user = conf.get("SMTP_USER", "").strip() or conf.get("BOT_ADDRESS", "").strip()
    password = conf.get("MAIL_PASSWORD", "").strip()
    if not host or not user or not password:
        log("WARN SMTP non configuré, message non envoyé")
        return False
    context = ssl.create_default_context()
    try:
        with smtplib.SMTP_SSL(host, port, timeout=30, context=context) as smtp:
            smtp.login(user, password)
            smtp.send_message(msg)
        log(success_log)
    except Exception as exc:
        log(f"ERROR SMTP: {exc}")
        return False

    # Copie dans le dossier IMAP pour garder le fil visible au webmail.
    try:
        imap = imap_connect(conf)
        try:
            folder = imap_processed_folder(conf)
            try:
                imap.create(folder)
            except Exception:
                pass
            imap.append(folder, "\\Seen", imaplib.Time2Internaldate(time.time()), msg.as_bytes())
        finally:
            imap.logout()
    except Exception as exc:
        log(f"WARN copie réponse IMAP: {exc}")
    return True


def send_reply(conf, job, result, error=""):
    bot_address = conf.get("BOT_ADDRESS", "").strip()
    if not bot_address:
        log("WARN SMTP non configuré, réponse non envoyée")
        return False
    job["_bot_address"] = bot_address
    msg = build_reply(job, result, error)
    return send_email_message(conf, msg, f"Réponse envoyée à {job.get('from')}")


def notification_recipient(conf, note):
    addr = str(note.get("from") or "").strip()
    if addr:
        return addr
    allowed = [item.strip() for item in conf.get("ALLOWED_SENDERS", "").split(",") if item.strip()]
    return allowed[0] if allowed else ""


def failure_notification_message(conf, note):
    """Construit la réponse dans le fil du mail d'origine pour signaler un échec."""
    message_id = str(note.get("message_id") or "").strip()
    to = notification_recipient(conf, note)
    bot_address = conf.get("BOT_ADDRESS", "").strip()
    if not message_id or not to or not bot_address:
        return None
    msg = EmailMessage()
    msg["From"] = bot_address
    msg["To"] = to
    msg["Subject"] = "Re: " + (str(note.get("subject") or "").strip() or "punchline")
    msg["In-Reply-To"] = message_id
    msg["References"] = message_id
    msg["Message-ID"] = make_msgid(domain="pouark.com")
    pid = int(note.get("punchline_id", 0) or 0)
    labels = {"linkedin": "LinkedIn", "x": "X"}
    errors = note.get("errors") if isinstance(note.get("errors"), dict) else {}
    lines = [f"⚠️ Publication incomplète pour la punchline #{pid}."]
    date = str(note.get("date") or "").strip()
    hour = str(note.get("time") or "").strip()
    if date:
        lines.append(f"Date : {date}" + (f" à {hour}" if hour else ""))
    lines.append("")
    for key in ("linkedin", "x"):
        if key in errors:
            lines.append(f"{labels[key]} : Échec — {errors[key]}")
    lines.extend([
        "",
        "Pour relancer, réponds simplement à ce mail avec l’une de ces commandes :",
        f"RELANCER {pid} — relance les réseaux en échec",
        f"RELANCER {pid} LinkedIn — relance LinkedIn uniquement",
        f"RELANCER {pid} X — relance X uniquement",
        "",
    ])
    edit_url = str(note.get("edit_url") or "").strip()
    calendar_url = str(note.get("calendar_url") or "").strip()
    if edit_url:
        lines.append(f"Modifier : {edit_url}")
    if calendar_url:
        lines.append(f"Calendrier : {calendar_url}")
    msg.set_content("\n".join(lines))
    return msg


def retry_reply_message(job, result):
    msg = EmailMessage()
    msg["From"] = job.get("_bot_address", "")
    msg["To"] = job.get("from", "")
    msg["Subject"] = "Re: " + (job.get("subject") or "punchline")
    if job.get("message_id"):
        msg["In-Reply-To"] = job["message_id"]
        msg["References"] = job["message_id"]
    msg["Message-ID"] = make_msgid(domain="pouark.com")
    pid = int(result.get("id", job.get("target_id", 0)) or 0)
    labels = {"linkedin": "LinkedIn", "x": "X"}
    items = result.get("results")
    if not isinstance(items, list) or not items:
        items = []
        if result.get("network"):
            items = [{
                "network": result.get("network"),
                "status": result.get("status"),
                "error": result.get("error"),
                "url": result.get("url"),
            }]
    lines = [f"Relance de la punchline #{pid} :", ""]
    for item in items:
        if not isinstance(item, dict):
            continue
        net = str(item.get("network") or "")
        label = labels.get(net, net)
        status = str(item.get("status") or "")
        url = str(item.get("url") or "").strip()
        error = str(item.get("error") or "").strip()
        if status == "ok":
            lines.append(f"{label} : publié ✅" + (f" — {url}" if url else ""))
        elif status == "disabled":
            lines.append(f"{label} : désactivé pour cette punchline")
        elif status in ("pending", "sending"):
            lines.append(f"{label} : en attente de publication (runner navigateur)")
        else:
            lines.append(f"{label} : échec ❌" + (f" — {error}" if error else ""))
    lines.append("")
    edit_url = str(result.get("edit_url") or "").strip()
    calendar_url = str(result.get("calendar_url") or "").strip()
    if edit_url:
        lines.append(f"Modifier : {edit_url}")
    if calendar_url:
        lines.append(f"Calendrier : {calendar_url}")
    msg.set_content("\n".join(lines))
    return msg


def send_retry_reply(conf, job, result):
    bot_address = conf.get("BOT_ADDRESS", "").strip()
    if not bot_address:
        log("WARN SMTP non configuré, réponse non envoyée")
        return False
    job["_bot_address"] = bot_address
    msg = retry_reply_message(job, result)
    return send_email_message(conf, msg, f"Réponse de relance envoyée à {job.get('from')}")


def process_pending_notifications(conf, dry_run=False):
    try:
        res = wp_request(conf, "GET", "/wp-json/pkpunchline/v1/notifications")
    except Exception as exc:
        log(f"WARN notifications WordPress: {exc}")
        return 0
    items = res.get("notifications") if isinstance(res, dict) else []
    if not isinstance(items, list) or not items:
        return 0
    sent_ids = []
    sent_count = 0
    for note in items:
        if not isinstance(note, dict):
            continue
        note_id = str(note.get("id") or "").strip()
        msg = failure_notification_message(conf, note)
        if msg is None:
            if note_id:
                sent_ids.append(note_id)
            continue
        if dry_run:
            log(f"DRY-RUN notification échec #{note.get('punchline_id')} ({note_id})")
            continue
        if send_email_message(conf, msg, f"Notification d’échec envoyée pour #{note.get('punchline_id')}"):
            sent_count += 1
            if note_id:
                sent_ids.append(note_id)
    if sent_ids and not dry_run:
        try:
            wp_request(conf, "POST", "/wp-json/pkpunchline/v1/notifications/ack", {"ids": sent_ids})
        except Exception as exc:
            log(f"WARN acquittement notifications WordPress: {exc}")
    return sent_count


# ---------------------------------------------------------------------------
# File d'attente
# ---------------------------------------------------------------------------

def job_paths():
    return sorted(glob.glob(str(PENDING / "*.json")), key=os.path.getmtime)


def write_job(job):
    ensure_dirs()
    name = f"{time.time():.6f}_{re.sub(r'[^A-Za-z0-9@._-]', '_', job.get('from', 'unknown'))}.json"
    path = PENDING / name
    path.write_text(json.dumps(job, ensure_ascii=False, indent=2), encoding="utf-8")
    return path


def process_job(conf, path, dry_run=False):
    try:
        job = json.loads(Path(path).read_text(encoding="utf-8"))
    except Exception as exc:
        log(f"ERROR job illisible {path}: {exc}")
        return False

    next_try = int(job.get("next_try", 0) or 0)
    if next_try > time.time():
        return False

    action = job.get("action") or "create"
    target_id = int(job.get("target_id", 0) or 0)
    if action == "update" and target_id <= 0:
        error = "Modification demandée mais aucun ID de punchline cible n’a été trouvé dans le mail. Indique « ID <numéro> » pour modifier une punchline existante ; aucune nouvelle punchline n’a été créée."
        job["last_error"] = error
        send_reply(conf, job, {}, error)
        shutil_move(path, FAILED)
        log(f"FAILED {path}: {error}")
        return False
    if action == "retry" and target_id <= 0:
        error = "Relance demandée mais aucun ID de punchline n’a été trouvé dans le mail. Indique par exemple « RELANCER 50576 » ou « RELANCER 50576 X »."
        job["last_error"] = error
        send_reply(conf, job, {}, error)
        shutil_move(path, FAILED)
        log(f"FAILED {path}: {error}")
        return False

    if action != "retry" and not job.get("text_fr"):
        error = "Aucune punchline détectée dans le mail."
        job["last_error"] = error
        send_reply(conf, job, {}, error)
        shutil_move(path, FAILED)
        log(f"FAILED {path}: {error}")
        return False

    if action != "retry" and job.get("image_error"):
        error = str(job["image_error"])
        job["last_error"] = error
        send_reply(conf, job, {}, error)
        shutil_move(path, FAILED)
        log(f"FAILED {path}: {error}")
        return False

    try:
        if action == "retry":
            retry_payload = {"id": target_id}
            if job.get("network"):
                retry_payload["network"] = job.get("network")
            result = wp_request(conf, "POST", "/wp-json/pkpunchline/v1/retry", retry_payload, dry_run=dry_run)
            if not result.get("ok"):
                raise RuntimeError(result.get("error", "Réponse WordPress invalide"))
            if dry_run:
                log(f"DRY-RUN RETRY {path}: {json.dumps(result, ensure_ascii=False)}")
                return False
            send_retry_reply(conf, job, result)
            result_path = PROCESSED / (Path(path).stem + ".result.json")
            result_path.write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
            Path(path).unlink(missing_ok=True)
            log(f"OK RELANCE {path} -> #{result.get('id')}")
            return True

        image_id = int(job.get("image_id", 0) or 0)
        if image_id <= 0 and job.get("image_path"):
            image_id = wp_upload_media(
                conf,
                job["image_path"],
                job.get("image_name") or Path(job["image_path"]).name,
                job.get("image_type") or "image/jpeg",
            )
            job["image_id"] = image_id
            Path(path).write_text(json.dumps(job, ensure_ascii=False, indent=2), encoding="utf-8")
            log(f"IMAGE {path} -> média #{image_id}")

        if action == "update":
            payload = {
                "id": target_id,
                "text_fr": job.get("text_fr", ""),
                "source": "email-modification",
                "subject": job.get("subject", ""),
                "from_email": job.get("from", ""),
                "message_id": job.get("message_id", ""),
            }
            if job.get("text_en"):
                payload["text_en"] = job.get("text_en", "")
            if image_id > 0:
                payload["image_id"] = image_id
            elif job.get("image_url"):
                payload["image_url"] = job["image_url"]
            endpoint = "/wp-json/pkpunchline/v1/update"
        else:
            payload = {
                "text_fr": job.get("text_fr", ""),
                "text_en": job.get("text_en", ""),
                "date": job.get("date", ""),
                "time": job.get("time", ""),
                "source": "email",
                "subject": job.get("subject", ""),
                "from_email": job.get("from", ""),
                "message_id": job.get("message_id", ""),
                "image_id": image_id,
                "image_url": job.get("image_url", "") if image_id <= 0 else "",
            }
            endpoint = "/wp-json/pkpunchline/v1/ingest"
        result = wp_request(conf, "POST", endpoint, payload, dry_run=dry_run)
        if not result.get("ok"):
            raise RuntimeError(result.get("error", "Réponse WordPress invalide"))
        if dry_run:
            log(f"DRY-RUN {path}: {json.dumps(result, ensure_ascii=False)}")
            return False
        send_reply(conf, job, result)
        result_path = PROCESSED / (Path(path).stem + ".result.json")
        result_path.write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
        Path(path).unlink(missing_ok=True)
        label = " (modifiée)" if action == "update" else ""
        log(f"OK {path} -> #{result.get('id')} {result.get('date')} {result.get('time')}{label}")
        return True
    except Exception as exc:
        attempts = int(job.get("attempts", 0)) + 1
        max_attempts = max(1, int(conf.get("MAX_ATTEMPTS", "3")))
        job["attempts"] = attempts
        job["last_error"] = str(exc)
        log(f"ERROR job {path} tentative {attempts}/{max_attempts}: {exc}")
        if attempts >= max_attempts:
            send_reply(conf, job, {}, str(exc))
            Path(path).write_text(json.dumps(job, ensure_ascii=False, indent=2), encoding="utf-8")
            shutil_move(path, FAILED)
        else:
            job["next_try"] = int(time.time()) + 300 * attempts
            Path(path).write_text(json.dumps(job, ensure_ascii=False, indent=2), encoding="utf-8")
        return False


def shutil_move(path, destination):
    src = Path(path)
    dst = Path(destination) / src.name
    try:
        src.replace(dst)
    except Exception as exc:
        log(f"WARN déplacement {src} -> {dst}: {exc}")


# ---------------------------------------------------------------------------
# Poll IMAP
# ---------------------------------------------------------------------------

def already_seen(message_id):
    if not message_id:
        return False
    try:
        return message_id in SEEN.read_text(encoding="utf-8").splitlines()
    except FileNotFoundError:
        return False


def mark_seen(message_id):
    if not message_id:
        return
    with open(SEEN, "a", encoding="utf-8") as fh:
        fh.write(message_id + "\n")


def poll(conf):
    try:
        imap = imap_connect(conf)
    except Exception as exc:
        log(f"ERROR connexion IMAP: {exc}")
        return 0
    moved_count = 0
    folder = imap_processed_folder(conf)
    try:
        imap.select("INBOX")
        typ, data = imap.search(None, "ALL")
        if typ != "OK":
            log("WARN recherche IMAP échouée")
            return 0
        for num in data[0].split():
            typ, parts = imap.fetch(num, "(RFC822)")
            raw = None
            if typ == "OK" and parts:
                for part in parts:
                    if isinstance(part, tuple):
                        raw = part[1]
                        break
            if raw is None:
                log(f"WARN fetch IMAP {num!r}: pas de contenu")
                continue

            ensure_dirs()
            job = parse_mail(raw, conf)
            if job is not None:
                safe = re.sub(r"[^A-Za-z0-9@._-]", "_", job["from"] or "unknown")
                (MAILS / f"{time.time():.6f}_{safe}.eml").write_bytes(raw)
                if already_seen(job["message_id"]):
                    log(f"DUPLICATE ignoré: {job['message_id']}")
                else:
                    write_job(job)
                    mark_seen(job["message_id"])
                    log(f"MAIL accepté de {job['from']} sujet={job['subject'][:80]}")
            move_to_processed(imap, num, folder)
            moved_count += 1
        imap.expunge()
    except Exception as exc:
        log(f"ERROR poll IMAP: {exc}\n{traceback.format_exc()}")
    finally:
        try:
            imap.logout()
        except Exception:
            pass
    return moved_count


def process_pending(conf, dry_run=False):
    ensure_dirs()
    LOCK.parent.mkdir(parents=True, exist_ok=True)
    with open(LOCK, "w", encoding="utf-8") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            log("WARN un autre traitement est déjà en cours")
            return 0
        count = 0
        for path in job_paths():
            if process_job(conf, path, dry_run=dry_run):
                count += 1
        return count


# ---------------------------------------------------------------------------
# CLI
# ---------------------------------------------------------------------------

def status(conf):
    ensure_dirs()
    print("=== Configuration ===")
    print(f"bot.conf     : {CONF}")
    print(f"bot.local    : {LOCAL_CONF} ({'présent' if LOCAL_CONF.exists() else 'ABSENT'})")
    print(f"adresse      : {conf.get('BOT_ADDRESS', '?')}")
    print(f"IMAP         : {conf.get('IMAP_HOST', '?')}:{conf.get('IMAP_PORT', '993')}")
    print(f"SMTP         : {conf.get('SMTP_HOST', '?')}:{conf.get('SMTP_PORT', '465')}")
    print(f"mot de passe : {'oui' if conf.get('MAIL_PASSWORD') else 'NON'}")
    print(f"WP           : {conf.get('WP_URL', '?')}")
    print(f"WP creds     : {conf.get('WP_CREDENTIALS', '?')}")
    print("=== File ===")
    for name, path in (("pending", PENDING), ("processed", PROCESSED), ("failed", FAILED), ("rejected", REJECTED)):
        count = len(list(path.glob("*"))) if path.exists() else 0
        print(f"{name:10} : {count}")
    print("=== WordPress ===")
    info = wp_status(conf)
    if info:
        print(f"version      : {info.get('version')}")
        print(f"linkedin     : {info.get('linkedin', {}).get('label')}")
        print(f"x            : {info.get('x', {}).get('label')}")
        print(f"traduction   : {info.get('translator', {}).get('label')}")
        print(f"dry-run      : {info.get('dry_run')}")
        nxt = info.get("next_slot") or {}
        print(f"prochain     : {nxt.get('date')} {nxt.get('time')}")
        print(f"counts       : {info.get('counts')}")
    else:
        print("status indisponible")


def test_parse(path):
    raw = Path(path).read_bytes()
    conf = load_conf()
    job = parse_mail(raw, conf)
    print(json.dumps(job, ensure_ascii=False, indent=2))


def run_once(conf, dry_run=False):
    poll(conf)
    processed = process_pending(conf, dry_run=dry_run)
    wp_cron(conf, dry_run=dry_run)
    process_pending_notifications(conf, dry_run=dry_run)
    return processed


def main():
    parser = argparse.ArgumentParser(description="Mailbot PK Punchline")
    parser.add_argument("--loop", action="store_true", help="boucle systemd")
    parser.add_argument("--once", action="store_true", help="un cycle complet")
    parser.add_argument("--process-only", action="store_true", help="traite la file sans poller")
    parser.add_argument("--test-parse", metavar="EML", help="parse un fichier .eml")
    parser.add_argument("--status", action="store_true", help="état de la configuration")
    parser.add_argument("--dry-run", action="store_true", help="ne poste rien sur WordPress")
    args = parser.parse_args()

    ensure_dirs()
    conf = load_conf()

    if args.test_parse:
        test_parse(args.test_parse)
        return
    if args.status:
        status(conf)
        return
    if args.process_only:
        print(f"jobs traités : {process_pending(conf, dry_run=args.dry_run)}")
        return
    if args.once:
        print(f"jobs traités : {run_once(conf, dry_run=args.dry_run)}")
        return

    if not args.loop:
        parser.print_help()
        return

    interval = max(15, int(conf.get("POLL_INTERVAL", "60")))
    log(f"Service démarré (poll {interval}s, bot {conf.get('BOT_ADDRESS', '?')})")
    while True:
        try:
            run_once(conf)
        except KeyboardInterrupt:
            log("Service arrêté (KeyboardInterrupt)")
            break
        except Exception as exc:
            log(f"ERROR cycle: {exc}\n{traceback.format_exc()}")
        time.sleep(interval)


if __name__ == "__main__":
    main()
