#!/usr/bin/env node
// Relevé quotidien des followers X via ego-browser (lecture seule).
// CSV: ~/Documents/GitHub/-wp/suivi-x/followers.csv
const fs = require('fs');
const os = require('os');
const path = require('path');
const { runEgo } = require('./ego-engine');

const HANDLE = process.env.PK_X_HANDLE || 'Clement_mondary';
const LOG_CSV = process.env.PK_X_FOLLOWERS_CSV || path.join(os.homedir(), 'Documents', 'GitHub', '-wp', 'suivi-x', 'followers.csv');
const TASK_SPACE = 'pk-x-followers';

function log(msg) {
	const line = `[${new Date().toISOString()}] ${msg}`;
	fs.mkdirSync(path.dirname(LOG_CSV), { recursive: true });
	fs.appendFileSync(path.join(os.homedir(), '.local', 'log', 'x-followers.log'), line + '\n');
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
	await openOrReuseTab('https://x.com/${HANDLE}', { wait: true, timeout: 60 })
	await wait(6)
	const data = await js(String.raw\`(() => {
		const parse = (s) => {
			if (!s) return null;
			const m = String(s).replace(/\\u00a0/g, ' ').match(/([\\d][\\d.,\\s]*)\\s*([KkMm])?/);
			if (!m) return null;
			let v = parseFloat(String(m[1]).replace(/[\\s,]/g, ''));
			if (!Number.isFinite(v)) return null;
			if (m[2] && /k/i.test(m[2])) v *= 1000;
			if (m[2] && /m/i.test(m[2])) v *= 1000000;
			return Math.round(v);
		};
		const txt = (el) => el ? String(el.innerText || el.textContent || '').trim() : '';
		const body = document.body.innerText || '';
		const followersEl = document.querySelector('a[href$="/verified_followers"], a[href$="/followers"]');
		const followingEl = document.querySelector('a[href$="/following"]');
		const reF = /([\\d][\\d.,]*\\s*[KkMm]?)\\s*Followers?/i.exec(body);
		const reG = /([\\d][\\d.,]*\\s*[KkMm]?)\\s*Following/i.exec(body);
		return {
			url: location.href,
			loggedIn: !/\\/i\\/flow\\/login|\\/login|\\/account\\/access/i.test(location.href),
			followers: parse(txt(followersEl)) || (reF ? parse(reF[1]) : null),
			following: parse(txt(followingEl)) || (reG ? parse(reG[1]) : null)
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
		log(`ERREUR: X non connecté dans EgoLite (${res.url || '?'})`);
		process.exit(2);
	}
	if (!Number.isFinite(res.followers)) {
		log(`ERREUR: followers introuvables (${res.url || '?'})`);
		process.exit(3);
	}
	const prev = previousFollowers();
	const delta = prev === null ? null : res.followers - prev;
	const date = new Date().toISOString();
	const csv = [date, res.followers, res.following ?? ''].join(',');
	if (!fs.existsSync(LOG_CSV)) {
		fs.writeFileSync(LOG_CSV, 'date,followers,following\n');
	}
	fs.appendFileSync(LOG_CSV, csv + '\n');
	log(`followers=${res.followers}${delta === null ? '' : ` (${delta >= 0 ? '+' : ''}${delta} vs précédent)`} following=${res.following ?? '?'}`);
})().catch((e) => {
	log(`ERREUR: ${e.message}`);
	process.exit(1);
});
