#!/usr/bin/env node
// Collecte des statistiques par post (X, LinkedIn) via ego-browser.
//
// Lit les posts d'une période dans WordPress (route pk-metrics/v1/posts, qui
// expose les identifiants de partage sur douze mois), ouvre chaque post dans la
// session d'EgoLite, extrait les compteurs, puis envoie les relevés au
// mu-plugin pk-social-metrics (POST /pk-metrics/v1/ingest).
//
// Usage :
//   node post-stats.js [--days 7] [--since 2026-01-01] [--networks x,linkedin]
//                      [--limit N] [--resume today|all] [--flush 20] [--dry] [--verbose]
//
// --resume today : ignore un couple (post, réseau) déjà relevé aujourd'hui (run quotidien)
// --resume all   : ignore tout couple déjà relevé, quel que soit le jour (rattrapage)
//              avec --since, parcourt du plus récent au plus ancien et envoie au fil de l'eau.
const fs = require('fs');
const os = require('os');
const path = require('path');
const { runEgo } = require('./ego-engine');

const CONFIG = process.env.PK_X_RUNNER_CONF || path.join(os.homedir(), '.config', 'pk-x-runner.json');
const LOG = path.join(os.homedir(), '.local', 'log', 'pk-post-stats.log');
const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
const DEFAULT_NETWORKS = ['x'];  // LinkedIn suspendu (contrôle de sécurité, nov. 2026)

function log(msg) {
	const line = `[${new Date().toISOString()}] ${msg}`;
	fs.mkdirSync(path.dirname(LOG), { recursive: true });
	fs.appendFileSync(LOG, line + '\n');
	console.log(line);
}

function parseArgs(argv) {
	const args = { days: 7, since: '', networks: DEFAULT_NETWORKS, limit: 0, resume: 'today', flush: 20, dry: false, verbose: false, shard: '' };
	for (let i = 0; i < argv.length; i++) {
		const a = argv[i];
		if (a === '--days') args.days = parseInt(argv[++i], 10) || 7;
		else if (a === '--since') args.since = String(argv[++i] || '');
		else if (a === '--networks') args.networks = String(argv[++i] || '').split(',').map((s) => s.trim()).filter(Boolean);
		else if (a === '--limit') args.limit = parseInt(argv[++i], 10) || 0;
		else if (a === '--resume') args.resume = String(argv[++i] || 'today');
		else if (a === '--flush') args.flush = parseInt(argv[++i], 10) || 20;
		else if (a === '--dry') args.dry = true;
		else if (a === '--shard') args.shard = String(argv[++i] || '');
		else if (a === '--verbose') args.verbose = true;
	}
	return args;
}

const config = () => JSON.parse(fs.readFileSync(CONFIG, 'utf8'));

async function wp(cfg, route, { method = 'GET', body, timeout = 90000 } = {}) {
	const url = `${String(cfg.wp_url).replace(/\/$/, '')}/wp-json/pk-metrics/v1/${route}`;
	const res = await fetch(url, {
		method,
		headers: {
			'X-PK-Runner-Token': cfg.runner_token,
			'User-Agent': UA,
			Accept: 'application/json',
			...(body ? { 'Content-Type': 'application/json' } : {}),
		},
		body: body ? JSON.stringify(body) : undefined,
		signal: AbortSignal.timeout(timeout),
	});
	if (!res.ok) throw new Error(`${route} HTTP ${res.status}`);
	return res.json();
}

async function fetchPosts(cfg, after) {
	const all = [];
	let offset = 0;
	for (;;) {
		const data = await wp(cfg, `posts?after=${after}&limit=100&offset=${offset}`);
		const batch = data.posts || [];
		all.push(...batch);
		const total = Number(data.total || 0);
		offset += 100;
		if (total ? offset >= total : batch.length < 100) break;
	}
	return all;
}

const dayKey = (d) => [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');

function buildJobs(items, args, done) {
	const now = Date.now();
	const jobs = [];
	for (const item of items) {
		const published = Date.parse(item.date);
		if (!Number.isFinite(published)) continue;
		const ageH = Math.round(((now - published) / 3600000) * 10) / 10;
		if (ageH < 0) continue;
		for (const network of args.networks) {
			const share = (item.shares || {})[network];
			if (!share || !share.id) continue;
			if (done.has(`${item.id}:${network}`)) continue;
			const urn = String(share.id).startsWith('urn:li:') ? share.id : 'urn:li:share:' + share.id;
			const url = network === 'x'
				? `https://x.com/i/web/status/${share.id}`
				: `https://www.linkedin.com/analytics/post-summary/${urn}/`;
			jobs.push({ post_id: item.id, network, url, age_h: ageH, published: item.date, title: item.title });
		}
	}
	return jobs;
}

// ------------------------------------------------------------------ scripts ego

function wrap(body) {
	return `
const task = await useOrCreateTaskSpace('pk-post-stats')
try {
	${body}
	await completeTaskSpace(task.id, { keep: false })
} catch (e) {
	try { await completeTaskSpace(task.id, { keep: false }) } catch (_) {}
	cliLog('RESULT ' + JSON.stringify({ ok: false, error: String(e && e.message || e) }))
}
`;
}

const EXTRACT_X = `
	await openOrReuseTab(URL_PLACEHOLDER, { wait: true, timeout: 60 })
	await wait(4)
	const data = await js(String.raw\`(() => {
		const clean = (s) => (s || '').replace(/[\\u00a0\\u202f]/g, ' ').replace(/\\s+/g, ' ').trim();
		const ariaOf = (sel) => { const el = document.querySelector(sel); return el ? clean(el.getAttribute('aria-label') || '') : ''; };
		const num = (s) => { const m = String(s || '').match(/([\\d][\\d., ]*)/); return m ? parseInt(m[1].replace(/[^0-9]/g, ''), 10) : 0; };
		const views = Array.from(document.querySelectorAll('[aria-label]'))
			.map((el) => clean(el.getAttribute('aria-label')))
			.find((a) => /^[\\d., ]+\\s*(?:vues?|views?)$/i.test(a)) || '';
		return {
			loggedIn: !/\\/(login|i\\/flow)/i.test(location.href),
			likes: num(ariaOf('[data-testid="like"]')),
			reposts: num(ariaOf('[data-testid="retweet"]')),
			replies: num(ariaOf('[data-testid="reply"]')),
			bookmarks: num(ariaOf('[data-testid="bookmark"]')),
			impressions: num(views),
		};
	})()\`)
	cliLog('RESULT ' + JSON.stringify({ ok: true, data }))
`;

const EXTRACT_LINKEDIN = `
	await openOrReuseTab(URL_PLACEHOLDER, { wait: true, timeout: 60 })
	await wait(6)
	const data = await js(String.raw\`(() => {
		const clean = (s) => (s || '').replace(/[\\u00a0\\u202f]/g, ' ').replace(/\\s+/g, ' ').trim();
		const text = clean((document.querySelector('main') || document.body).innerText);
		const num = (re) => { const m = text.match(re); return m ? parseInt(String(m[1]).replace(/[^0-9]/g, ''), 10) : null; };
		const after = (label) => { const m = text.match(new RegExp(label + '[^0-9]{0,24}([0-9][0-9., ]{0,12})', 'i')); return m ? parseInt(String(m[1]).replace(/[^0-9]/g, ''), 10) : null; };
		return {
			url: location.href,
			loggedIn: !/\\/(login|authwall|checkpoint|i\\/flow)/i.test(location.href),
			impressions: num(/([\\d][\\d., ]{0,12})\\s*Impressions/i) ?? after('Impressions'),
			reach: num(/([\\d][\\d., ]{0,12})\\s*(?:Membres|Members)/i) ?? after('Membres'),
			likes: num(/([\\d][\\d., ]{0,12})\\s*(?:Réactions|Reactions)/i) ?? after('Réactions'),
			comments: num(/([\\d][\\d., ]{0,12})\\s*Commentaires/i) ?? after('Commentaires'),
			shares: num(/([\\d][\\d., ]{0,12})\\s*(?:Repartages|Republications|Reposts)/i) ?? after('Repartages'),
		};
	})()\`)
	cliLog('RESULT ' + JSON.stringify({ ok: true, data }))
`;

function scriptFor(job, taskSpace) {
	const body = job.network === 'x' ? EXTRACT_X : EXTRACT_LINKEDIN;
	return wrap(body.replaceAll('URL_PLACEHOLDER', JSON.stringify(job.url))).replaceAll("'pk-post-stats'", JSON.stringify(taskSpace));
}

function toRow(job, data, status = 'ok') {
	const base = {
		post_id: job.post_id, network: job.network, day: dayKey(new Date()),
		taken_at: new Date().toISOString().slice(0, 19).replace('T', ' '), age_h: job.age_h,
		status,
		likes: null, comments: null, shares: null, impressions: null, reach: null, clicks: null, saves: null,
	};
	if (job.network === 'x') {
		return { ...base, likes: data.likes ?? null, comments: data.replies ?? null, shares: data.reposts ?? null, impressions: data.impressions ?? null, saves: data.bookmarks ?? null };
	}
	return { ...base, likes: data.likes ?? null, comments: data.comments ?? null, shares: data.shares ?? null, impressions: data.impressions ?? null, reach: data.reach ?? null };
}

// ------------------------------------------------------------------ principal

const STATE = path.join(os.homedir(), '.local', 'state');

function liveLock() {
	try {
		for (const name of fs.readdirSync(STATE)) {
			if (!name.startsWith('pk-post-stats') || !name.endsWith('.lock')) continue;
			const pid = parseInt(fs.readFileSync(path.join(STATE, name), 'utf8'), 10);
			if (pid) {
				try {
					process.kill(pid, 0);
					return { pid, name };
				} catch (_) { /* mort */ }
			}
		}
	} catch (_) {}
	return null;
}

function acquireLock(shard) {
	fs.mkdirSync(STATE, { recursive: true });
	const own = shard ? `pk-post-stats-s${shard.replace('/', '')}.lock` : 'pk-post-stats.lock';
	let names = [];
	try { names = fs.readdirSync(STATE).filter((n) => n.startsWith('pk-post-stats') && n.endsWith('.lock')); } catch (_) {}
	for (const name of names) {
		// Un run « main » bloque tout ; un shard ne bloque que le main et son propre shard.
		if (shard && name !== own && name !== 'pk-post-stats.lock') continue;
		let pid = 0;
		try { pid = parseInt(fs.readFileSync(path.join(STATE, name), 'utf8'), 10); } catch (_) {}
		if (pid) {
			try { process.kill(pid, 0); log(`collecte déjà active (pid ${pid}, ${name}) : arrêt`); return null; } catch (_) {}
		}
	}
	const file = path.join(STATE, own);
	fs.writeFileSync(file, String(process.pid));
	process.on('exit', () => {
		try {
			if (parseInt(fs.readFileSync(file, 'utf8'), 10) === process.pid) fs.unlinkSync(file);
		} catch (_) {}
	});
	return file;
}

(async () => {
	const args = parseArgs(process.argv.slice(2));
	if (args.networks.includes('linkedin') && !process.env.PK_ALLOW_LINKEDIN) {
		log('LinkedIn désactivé par défaut (contrôle de sécurité). Pour forcer : PK_ALLOW_LINKEDIN=1 --networks linkedin');
		return;
	}
	if (!acquireLock(args.shard)) return;
	const cfg = config();
	const since = args.since || dayKey(new Date(Date.now() - args.days * 86400000));
	const items = await fetchPosts(cfg, since);
	log(`période depuis ${since} : ${items.length} post(s) partagé(s)`);
	const done = new Set();
	try {
		const rows = await wp(cfg, `rows?days=${args.resume === 'all' ? 400 : 1}`);
		for (const r of rows.rows || []) done.add(`${r.post_id}:${r.network}`);
	} catch (e) {
		log(`AVERTISSEMENT lecture /rows : ${e.message}`);
	}
	let jobs = buildJobs(items, args, done);
	let shardIndex = -1;
	if (/^\d+\/\d+$/.test(args.shard)) {
		const [k, n] = args.shard.split('/').map(Number);
		shardIndex = k;
		jobs = jobs.filter((_, i) => i % n === k);
	}
	if (args.limit > 0) jobs = jobs.slice(0, args.limit);
	log(`collecte : ${jobs.length} relevé(s) à faire (${args.networks.join(', ')}, ${done.size} déjà faits)`);

	let pending = [];
	let ok = 0;
	let failed = 0;
	const flush = async () => {
		if (!pending.length) return;
		if (args.dry) {
			console.log(JSON.stringify(pending, null, 1));
			pending = [];
			return;
		}
		for (let i = 0; i < pending.length; i += 50) {
			const chunk = pending.slice(i, i + 50);
			try {
				const res = await wp(cfg, 'ingest', { method: 'POST', body: { rows: chunk } });
				log(`ingest : ${res.saved} relevé(s) enregistré(s), ${res.skipped || 0} ignoré(s)`);
			} catch (e) {
				log(`ingest ÉCHEC : ${e.message}`);
			}
		}
		pending = [];
	};

	for (const [index, job] of jobs.entries()) {
		const label = `[${index + 1}/${jobs.length}] ${job.network} #${job.post_id} (${job.published.slice(0, 10)})`;
		const taskSpace = shardIndex >= 0 ? `pk-post-stats-${shardIndex}` : 'pk-post-stats';
		const res = await runEgo(cfg, scriptFor(job, taskSpace), 150000);
		if (!res || !res.ok || !res.data) {
			failed++;
			log(`${label} : ÉCHEC ${(res && (res.error || (res.data && res.data.error))) || 'sans résultat'}`);
			continue;
		}
		if (res.data.loggedIn === false) {
			const url = String(res.data.url || '');
			if (url.includes('/analytics/post-summary/')) {
				pending.push(toRow(job, {}, 'unavailable'));
				ok++;
				await flush();
				log(`${label} : analytics indisponible (post trop ancien)`);
				continue;
			}
			failed++;
			log(`${label} : session non connectée, arrêt (${url || '?'})`);
			process.exitCode = 2;
			break;
		}
		const row = toRow(job, res.data);
		pending.push(row);
		ok++;
		if (args.verbose) log(`${label} : ${JSON.stringify(row)}`);
		else log(`${label} : vues=${row.impressions} portée=${row.reach} likes=${row.likes} comm=${row.comments}`);
		if (pending.length >= args.flush) await flush();
	}
	await flush();
	log(`terminé : ${ok} réussi(s), ${failed} échec(s)`);
})();
