#!/usr/bin/env node
// Relevé quotidien des followers LinkedIn via ego-browser (lecture seule).
// CSV: ~/.local/log/linkedin-followers.csv
const fs = require('fs');
const os = require('os');
const path = require('path');
const { runEgo } = require('./ego-engine');

const LOG_CSV = process.env.PK_LINKEDIN_FOLLOWERS_CSV || path.join(os.homedir(), 'Documents', 'GitHub', '-wp', 'suivi-linkedin', 'followers.csv');
const TASK_SPACE = 'pk-linkedin-followers';

function log(msg) {
	const line = `[${new Date().toISOString()}] ${msg}`;
	fs.mkdirSync(path.dirname(LOG_CSV), { recursive: true });
	fs.appendFileSync(path.join(os.homedir(), '.local', 'log', 'linkedin-followers.log'), line + '\n');
	console.log(line);
}

function previousFollowers() {
	try {
		const lines = fs.readFileSync(LOG_CSV, 'utf8').trim().split('\n').filter(Boolean);
		for (let i = lines.length - 1; i >= 1; i--) {
			const cols = lines[i].split(',');
			if (cols.length >= 2 && /^\d+$/.test(cols[1])) return parseInt(cols[1], 10);
		}
	} catch (_) {}
	return null;
}

(async () => {
	const script = `
const task = await useOrCreateTaskSpace('${TASK_SPACE}')
try {
	await openOrReuseTab('https://www.linkedin.com/in/clementmondary/', { wait: true, timeout: 60 })
	await wait(5)
	const data = await js(String.raw\`(() => {
		const text = document.body.innerText || '';
		const num = (re) => {
			const m = text.match(re);
			if (!m) return null;
			const n = parseInt(String(m[1]).replace(/[^0-9]/g, ''), 10);
			return Number.isFinite(n) ? n : null;
		};
		return {
			url: location.href,
			loggedIn: !/\\/login|\\/authwall|\\/checkpoint/i.test(location.href),
			followers: num(/([\\d\\s\\u00a0\\u202f]+)\\s*(abonnés|followers)/i),
			profileViews: num(/([\\d\\s\\u00a0\\u202f]+)\\s*(vues du profil|profile views)/i),
			impressions: num(/([\\d\\s\\u00a0\\u202f]+)\\s*(impressions de post|post impressions)/i),
			searches: num(/([\\d\\s\\u00a0\\u202f]+)\\s*(apparitions dans les recherches|search appearances)/i)
		};
	})()\`)
	await completeTaskSpace(task.id, { keep: false })
	cliLog('RESULT ' + JSON.stringify({ ok: true, ...data }))
} catch (e) {
	try { await completeTaskSpace(task.id, { keep: false }) } catch (_) {}
	cliLog('RESULT ' + JSON.stringify({ ok: false, error: String(e && e.message || e) }))
}
`;
	const res = await runEgo(null, script, 120000);
	if (!res.ok) {
		log(`ERREUR: ${res.error || 'inconnue'}`);
		process.exit(1);
	}
	if (!res.loggedIn) {
		log(`ERREUR: LinkedIn non connecté dans EgoLite (${res.url || '?'})`);
		process.exit(2);
	}
	if (!Number.isFinite(res.followers)) {
		log(`ERREUR: followers introuvables (${res.url || '?'})`);
		process.exit(3);
	}
	const prev = previousFollowers();
	const delta = prev === null ? null : res.followers - prev;
	const date = new Date().toISOString();
	const csv = [date, res.followers, res.profileViews ?? '', res.impressions ?? '', res.searches ?? ''].join(',');
	if (!fs.existsSync(LOG_CSV)) {
		fs.writeFileSync(LOG_CSV, 'date,followers,profile_views,impressions,searches\n');
	}
	fs.appendFileSync(LOG_CSV, csv + '\n');
	log(`followers=${res.followers}${delta === null ? '' : ` (${delta >= 0 ? '+' : ''}${delta} vs précédent)`} vues=${res.profileViews ?? '?'} impressions=${res.impressions ?? '?'} recherches=${res.searches ?? '?'}`);
})().catch((e) => {
	log(`ERREUR: ${e.message}`);
	process.exit(1);
});
