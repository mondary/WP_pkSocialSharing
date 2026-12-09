#!/usr/bin/env node
// Relevé quotidien des followers Medium via ego-browser (lecture seule).
// CSV: ~/Documents/GitHub/-wp/suivi-medium/followers.csv
const fs = require('fs');
const os = require('os');
const path = require('path');
const { runEgo } = require('./ego-engine');

const HANDLE = process.env.PK_MEDIUM_HANDLE || 'clement.mondary';
const LOG_CSV = process.env.PK_MEDIUM_FOLLOWERS_CSV || path.join(os.homedir(), 'Documents', 'GitHub', '-wp', 'suivi-medium', 'followers.csv');
const TASK_SPACE = 'pk-medium-followers';

function log(msg) {
	const line = `[${new Date().toISOString()}] ${msg}`;
	fs.mkdirSync(path.dirname(LOG_CSV), { recursive: true });
	fs.appendFileSync(path.join(os.homedir(), '.local', 'log', 'medium-followers.log'), line + '\n');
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
	await openOrReuseTab('https://medium.com/@${HANDLE}', { wait: true, timeout: 60 })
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
		const body = document.body.innerText || '';
		const reF = /([\\d][\\d.,]*\\s*[KkMm]?)\\s*followers?/i.exec(body);
		const reG = /([\\d][\\d.,]*\\s*[KkMm]?)\\s*following/i.exec(body);
		return {
			url: location.href,
			loggedIn: !/\\/m\\/signin|\\/signin|\\/m\\/sign\\s?in/i.test(location.href),
			followers: reF ? parse(reF[1]) : null,
			following: reG ? parse(reG[1]) : null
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
		log(`ERREUR: Medium non connecté dans EgoLite (${res.url || '?'})`);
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
