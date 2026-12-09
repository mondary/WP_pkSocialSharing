#!/usr/bin/env node
// Rattrapage Instagram mai-août : appelle l'endpoint de backfill ciblé.
// Node (pas bash) car launchd n'a pas le droit d'exécuter un script de ~/Documents.
const fs = require('fs');
const os = require('os');
const path = require('path');

const CONF = path.join(os.homedir(), '.config', 'pk-instagram-backfill.json');
const LOG = path.join(os.homedir(), '.local', 'log', 'pk-instagram-backfill.log');

function log(msg) {
	fs.mkdirSync(path.dirname(LOG), { recursive: true });
	fs.appendFileSync(LOG, `[${new Date().toISOString()}] ${msg}\n`);
	console.log(msg);
}

(async () => {
	const cfg = JSON.parse(fs.readFileSync(CONF, 'utf8'));
	const url = `${cfg.endpoint}?k=${encodeURIComponent(cfg.secret)}&network=instagram&offset=0&limit=15`;
	const res = await fetch(url, {
		headers: {
			'User-Agent': 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/140.0 Safari/537.36',
			Accept: 'application/json',
		},
		signal: AbortSignal.timeout(300000),
	});
	const data = await res.json();
	const failed = (data.results || []).filter((r) => !r.ok).map((r) => r.id);
	log(JSON.stringify({
		status: res.status,
		total_targets: data.total_targets,
		processed: data.processed,
		ok: data.ok,
		failed: data.failed,
		failed_ids: failed,
	}));
	if (!res.ok) process.exit(1);
})().catch((e) => {
	log(`ERREUR: ${e.message}`);
	process.exit(1);
});
