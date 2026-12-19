#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PLUGIN_DIR="$ROOT/src/wordpress/plugins/pk-socialsharing"
MU_PLUGIN="$ROOT/src/wordpress/mu-plugins/pk-token-alerts.php"

php -l "$PLUGIN_DIR/pk-socialsharing.php" >/dev/null
php -l "$MU_PLUGIN" >/dev/null

grep -q 'Plugin Name: WP PK SocialSharing' "$PLUGIN_DIR/pk-socialsharing.php"
grep -q "const ADMIN_PAGE_SLUG = 'pk-socialsharing';" "$PLUGIN_DIR/pk-socialsharing.php"
grep -q "const ADMIN_PAGE_TITLE = 'WP PK SocialSharing';" "$PLUGIN_DIR/pk-socialsharing.php"

for asset in assets/admin.css assets/admin.js assets/admin-bar.css; do
	if [ ! -r "$PLUGIN_DIR/$asset" ]; then
		echo "ERREUR: asset local manquant: $asset" >&2
		exit 1
	fi
done

python3 - "$PLUGIN_DIR" "$MU_PLUGIN" <<'PY'
import hashlib
import io
import os
import sys
from ftplib import FTP, FTP_TLS

plugin_dir, mu_plugin = sys.argv[1], sys.argv[2]
required = [
    'pk-socialsharing.php',
    'readme.txt',
    'uninstall.php',
    'assets/admin.css',
    'assets/admin.js',
    'assets/admin-bar.css',
]
if not all(os.environ.get(k) for k in ('WP_FTP_HOST', 'WP_FTP_USER', 'WP_FTP_PASSWORD')):
    print('OK local (WP_FTP_* absents: verification distante ignoree)')
    sys.exit(0)

ftp = FTP_TLS() if os.environ.get('WP_FTP_PROTOCOL', 'ftps') == 'ftps' else FTP()
ftp.connect(os.environ['WP_FTP_HOST'], int(os.environ.get('WP_FTP_PORT', '21')), timeout=30)
ftp.login(os.environ['WP_FTP_USER'], os.environ['WP_FTP_PASSWORD'])
if isinstance(ftp, FTP_TLS):
    ftp.prot_p()
ftp.voidcmd('TYPE I')


def remote_bytes(path):
    buf = io.BytesIO()
    ftp.retrbinary('RETR ' + path, buf.write)
    return buf.getvalue()


def sha(data):
    return hashlib.sha256(data).hexdigest()


errors = []
remote_plugin = '/www/wp-content/plugins/pk-socialsharing'
for rel in required:
    local_path = os.path.join(plugin_dir, rel)
    if not os.path.isfile(local_path):
        continue
    remote_path = f'{remote_plugin}/{rel}'
    try:
        rdata = remote_bytes(remote_path)
    except Exception as exc:
        errors.append(f'absent ou illisible: {remote_path} ({exc})')
        continue
    with open(local_path, 'rb') as fh:
        ldata = fh.read()
    if sha(ldata) != sha(rdata):
        errors.append(f'hash different: {rel}')

remote_mu = '/www/wp-content/mu-plugins/pk-token-alerts.php'
try:
    with open(mu_plugin, 'rb') as fh:
        ldata = fh.read()
    if sha(ldata) != sha(remote_bytes(remote_mu)):
        errors.append('hash different: mu-plugin pk-token-alerts.php')
except Exception as exc:
    errors.append(f'absent ou illisible: {remote_mu} ({exc})')

forbidden = [
    '/www/wp-content/plugins/pk-linkedin-autopublish/pk-linkedin-autopublish.php',
    '/www/wp-content/plugins/pk-linkedin-autopublish/pk-socialsharing.php',
    remote_plugin + '/pk-linkedin-autopublish.php',
    remote_plugin + '/pk-linkedin-autopublish.php.bak-1.1.9',
    remote_plugin + '/pk-linkedin-autopublish.php.bak-20261008',
    remote_plugin + '/readme.txt.bak-20261008',
    remote_plugin + '/pk-social-backfill.php',
    remote_plugin + '/error_log',
    '/www/wp-content/mu-plugins/pk-token-alerts-v4.php',
    '/www/wp-content/mu-plugins/pk-token-alerts.php.bak-20261214',
    '/www/wp-content/mu-plugins/pk-token-alerts-v2.php.bak-20261214',
    '/www/wp-content/mu-plugins/pk-token-alerts-v3.php.bak-20261214',
    '/www/wp-content/mu-plugins/pk-seo-head.php.bak-20261008',
    '/www/wp-content/mu-plugins/pk-seo-head.php.bak-20261015-v11',
    '/www/wp-content/mu-plugins/pk-seo-head.php.bak-20261015-v11.live',
]
for path in forbidden:
    try:
        ftp.size(path)
        errors.append(f'ancien fichier encore present: {path}')
    except Exception:
        pass

if errors:
    print('\n'.join('ERREUR: ' + e for e in errors))
    sys.exit(1)
print('OK: fichiers distants et mu-plugin synchronises, anciens fichiers absents')
PY
