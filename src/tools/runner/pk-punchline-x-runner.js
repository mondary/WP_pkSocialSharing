#!/usr/bin/env node
// Runner X Punchline — publie les punchlines X (threads + image) via ego-browser
// (EgoLite), sans crédits API. Le runner interroge la file WordPress, publie
// chaque tweet dans un espace de navigation isolé et signale sa progression.
const fs = require('fs');
const path = require('path');
const { runEgo } = require('./ego-engine');

process.on('uncaughtException', (e) => { log(`UNCAUGHT: ${e.message}`); process.exit(9); });
process.on('unhandledRejection', (r) => { log(`UNHANDLED REJECTION: ${r}`); process.exit(9); });

const CONFIG_PATH = process.env.PK_PUNCHLINE_X_RUNNER_CONF || path.join(process.env.HOME || '/root', '.config', 'pk-punchline-x-runner.json');
const LOG_PATH = process.env.PK_PUNCHLINE_X_RUNNER_LOG || path.join(process.env.HOME || '/root', '.local', 'log', 'pk-punchline-x-runner.log');
const KILL_SWITCH = path.join(process.env.HOME || '/root', '.config', 'pk-runners.disabled');
const NAMESPACE = 'pkpunchline/v1';
const TASK_SPACE = 'pk-punchline-x-runner';
const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0 Safari/537.36';

function loadConfig() {
	if (!fs.existsSync(CONFIG_PATH)) {
		console.error(`Config manquante: ${CONFIG_PATH}`);
		console.error('Copie src/tools/runner/pk-punchline-x-runner.config.example.json vers ~/.config/pk-punchline-x-runner.json et remplis-le.');
		process.exit(2);
	}
	try {
		return JSON.parse(fs.readFileSync(CONFIG_PATH, 'utf8'));
	} catch (e) {
		console.error(`Config invalide JSON: ${e.message}`);
		process.exit(2);
	}
}

function log(msg) {
	const line = `[${new Date().toISOString()}] ${msg}`;
	fs.mkdirSync(path.dirname(LOG_PATH), { recursive: true });
	fs.appendFileSync(LOG_PATH, `${line}\n`);
	console.log(line);
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const randInt = (a, b) => Math.floor(a + Math.random() * (b - a));

async function wpCall(cfg, method, route, body) {
	const url = `${cfg.wp_url.replace(/\/$/, '')}/wp-json/${NAMESPACE}/${route}`;
	const opts = {
		method,
		headers: {
			'X-PK-Runner-Token': cfg.runner_token,
			Accept: 'application/json',
			'User-Agent': UA,
		},
		signal: AbortSignal.timeout(120000),
	};
	if (body !== undefined) {
		opts.headers['Content-Type'] = 'application/json';
		opts.body = JSON.stringify(body);
	}
	let res;
	try {
		res = await fetch(url, opts);
	} catch (e) {
		return { ok: false, status: 0, data: { error: String(e && e.message || e) } };
	}
	let data = {};
	try { data = await res.json(); } catch (_) {}
	return { ok: res.ok, status: res.status, data };
}

function buildEgoScript(item, cfg) {
	const startIndex = Math.max(0, Math.min(Number(item.index) || 0, item.chunks.length));
	const delaySec = (randInt(cfg.human_delay_ms_min || 1500, cfg.human_delay_ms_max || 4000) / 1000).toFixed(2);
	const payload = {
		id: item.id,
		chunks: item.chunks,
		postIds: Array.isArray(item.post_ids) ? item.post_ids.slice() : [],
		startIndex,
		imageUrl: item.image_url || '',
		wpUrl: cfg.wp_url.replace(/\/$/, ''),
		token: cfg.runner_token,
		delaySec,
		clickTimeoutMs: cfg.click_timeout_ms || 15000,
		uploadWaitMs: cfg.upload_wait_ms || 9000,
		userAgent: UA,
	};
	return `
const cfg = ${JSON.stringify(payload)};
const fs = await import('node:fs/promises');
const norm = (s) => (s || '').replace(/\\s+/g, ' ').trim();
const cleanForMatch = (s) => norm(String(s || '').split(/\\s+/).filter((w) => w.indexOf('http') !== 0).join(' ')).replace(/^[^A-Za-z0-9]+/, '');
const prefixOf = (s) => { const c = cleanForMatch(s).slice(0, 60); return c || norm(s).slice(0, 60); };
const task = await createTaskSpace(${JSON.stringify(TASK_SPACE)} + '-' + Date.now());
let result = { ok: false, error: 'échec inconnu' };
try {
	const page = await task.newPage();
	const postIds = cfg.postIds.slice();
	let imageAttached = cfg.startIndex > 0 && !!cfg.imageUrl;
	const wp = async (route, body) => {
		const res = await fetch(cfg.wpUrl + '/wp-json/pkpunchline/v1/x-browser/' + route, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-PK-Runner-Token': cfg.token, 'User-Agent': cfg.userAgent },
			body: JSON.stringify(body),
		});
		let data = {};
		try { data = await res.json(); } catch (_) {}
		if (!res.ok) throw new Error('WP /' + route + ' HTTP ' + res.status + ' ' + JSON.stringify(data).slice(0, 200));
		return data;
	};
	const visibleIndex = async (selector) => await page.evaluate((sel) => {
		return [...document.querySelectorAll(sel)].findIndex((e) => !!(e.offsetWidth || e.offsetHeight || e.getClientRects().length));
	}, selector);
	const waitVisible = async (selector, timeoutMs) => {
		const deadline = Date.now() + timeoutMs;
		while (Date.now() < deadline) {
			const count = await page.evaluate((sel) => [...document.querySelectorAll(sel)].filter((e) => !!(e.offsetWidth || e.offsetHeight || e.getClientRects().length)).length, selector);
			if (count > 0) return;
			await page.waitForTimeout(300);
		}
		throw new Error('élément X introuvable : ' + selector);
	};
	const typeTweet = async (chunk) => {
		await waitVisible('[data-testid="tweetTextarea_0"]', 30000);
		const idx = await visibleIndex('[data-testid="tweetTextarea_0"]');
		if (idx < 0) throw new Error('champ de texte X introuvable');
		await page.click('[data-testid="tweetTextarea_0"] >> nth=' + idx);
		await page.waitForTimeout(250);
		await page.keyboard.insertText(chunk);
		await page.waitForTimeout(450);
		const matches = await page.evaluate((expected) => {
			const box = [...document.querySelectorAll('[data-testid="tweetTextarea_0"]')].find((e) => !!(e.offsetWidth || e.offsetHeight));
			return !!box && box.innerText.trim() === expected.trim();
		}, chunk);
		if (!matches) throw new Error('texte saisi non conforme dans X');
	};
	const clickPost = async () => {
		await page.waitForFunction(() => {
			const b = [...document.querySelectorAll('[data-testid="tweetButton"]')].find((e) => !!(e.offsetWidth || e.offsetHeight));
			return !!b && !b.disabled && b.getAttribute('aria-disabled') !== 'true';
		}, undefined, { timeout: 30000 });
		const idx = await visibleIndex('[data-testid="tweetButton"]');
		if (idx < 0) throw new Error('bouton Poster introuvable');
		await page.click('[data-testid="tweetButton"] >> nth=' + idx);
	};
	const waitPosted = async () => {
		const deadline = Date.now() + cfg.clickTimeoutMs + 10000;
		while (Date.now() < deadline) {
			const st = await page.evaluate(() => ({
				modal: !!document.querySelector('[role="dialog"] [data-testid="tweetTextarea_0"]'),
				alert: [...document.querySelectorAll('[role="alert"], [data-testid="toast"]')].map((e) => e.innerText || '').join(' '),
			}));
			if (!st.modal) return;
			if (/(?:publi|envoy|sent|posted)/i.test(st.alert)) return;
			await page.waitForTimeout(400);
		}
		throw new Error('confirmation de publication X absente');
	};
	const getHandle = async () => await page.evaluate(() => {
		const btn = document.querySelector('[data-testid="SideNav_AccountSwitcher_Button"]');
		const m = (btn && btn.innerText || '').match(/@([A-Za-z0-9_]+)/);
		if (m) return m[1];
		const prof = document.querySelector('a[data-testid="AppTabBar_Profile_Link"]');
		const href = prof && prof.getAttribute('href') || '';
		const mm = href.match(/^\\/([A-Za-z0-9_]+)$/);
		return mm ? mm[1] : '';
	});
	const findStatusByPrefix = async (prefix, exclude, refreshUrl = '') => {
		const deadline = Date.now() + 45000;
		let lastReload = Date.now();
		while (Date.now() < deadline) {
			let id = '';
			try {
				id = await page.evaluate(({ prefix, exclude }) => {
					const norm = (s) => (s || '').replace(/\\s+/g, ' ').trim();
					for (const a of document.querySelectorAll('article[data-testid="tweet"]')) {
						if (!norm(a.innerText).includes(prefix)) continue;
						const links = [...a.querySelectorAll('a[href*="/status/"]')].map((l) => l.href).filter((h) => /\\/status\\/\\d+$/.test(h));
						for (const href of links) {
							const id = (href.match(/\\/status\\/(\\d+)/) || [])[1] || '';
							if (id && !exclude.includes(id)) return id;
						}
					}
					return '';
				}, { prefix, exclude: exclude || [] });
			} catch (_) {}
			if (id) return id;
			if (refreshUrl && Date.now() - lastReload > 8000) {
				try {
					await page.goto(refreshUrl, { timeout: 60000 });
					await page.waitForTimeout(1500);
				} catch (_) {}
				lastReload = Date.now();
			}
			await page.waitForTimeout(500);
		}
		throw new Error('identifiant du post X introuvable');
	};
	let handle = '';
	await page.goto('https://x.com/compose/post', { timeout: 60000 });
	await page.waitForTimeout(1500);
	handle = await getHandle();
	if (cfg.imageUrl && cfg.startIndex === 0) {
		const res = await fetch(cfg.imageUrl, { headers: { 'User-Agent': cfg.userAgent } });
		if (!res.ok) throw new Error('téléchargement de l’image X HTTP ' + res.status);
		const extMatch = (cfg.imageUrl.split('?')[0].match(/\\.(png|jpe?g|webp|gif)$/i) || [])[1] || 'jpg';
		const tmpPath = '/tmp/pk-punchline-x-' + cfg.id + '.' + extMatch.toLowerCase();
		await fs.writeFile(tmpPath, Buffer.from(await res.arrayBuffer()));
		cfg._tmpImage = tmpPath;
	}
	for (let i = cfg.startIndex; i < cfg.chunks.length; i++) {
		const chunk = cfg.chunks[i];
		const prefix = prefixOf(chunk);
		if (i === 0) {
			if (cfg.startIndex > 0) continue;
			await typeTweet(chunk);
			if (cfg._tmpImage) {
				await page.setInputFiles('[data-testid="fileInput"] >> nth=0', [cfg._tmpImage]);
				await page.waitForTimeout(cfg.uploadWaitMs);
				const attached = await page.evaluate(() => document.querySelectorAll('[data-testid="attachments"] img').length);
				if (!attached) throw new Error('image non attachée dans le compose X');
				await fs.unlink(cfg._tmpImage).catch(() => {});
				cfg._tmpImage = '';
				imageAttached = true;
			}
			await page.waitForTimeout(parseFloat(cfg.delaySec) * 1000);
			await clickPost();
			await waitPosted();
			await page.waitForTimeout(2500);
			const profileUrl = handle ? 'https://x.com/' + handle : 'https://x.com/home';
			await page.goto(profileUrl, { timeout: 60000 });
			await page.waitForTimeout(2500);
			const id = await findStatusByPrefix(prefix, postIds, profileUrl);
			postIds[0] = id;
			await wp('progress', { id: cfg.id, post_ids: postIds, thread_count: cfg.chunks.length });
			continue;
		}
		const parent = postIds[i - 1];
		if (!parent) throw new Error('tweet parent introuvable pour ' + (i + 1));
		const statusUrl = 'https://x.com/' + (handle ? handle + '/' : 'i/') + 'status/' + parent;
		await page.goto(statusUrl, { timeout: 60000 });
		await page.waitForTimeout(2500);
		const artIdx = await page.evaluate((pid) => {
			const arts = [...document.querySelectorAll('article[data-testid="tweet"]')];
			return arts.findIndex((a) => !!a.querySelector('a[href*="/status/' + pid + '"]'));
		}, parent);
		if (artIdx < 0) throw new Error('tweet parent introuvable dans la page');
		await page.click('[data-testid="reply"] >> nth=' + artIdx);
		await page.waitForTimeout(1200);
		await typeTweet(chunk);
		const knownIds = await page.evaluate(() => [...document.querySelectorAll('article[data-testid="tweet"] a[href*="/status/"]')]
			.map((a) => (a.href.match(/\\/status\\/(\\d+)/) || [])[1])
			.filter(Boolean));
		await page.waitForTimeout(parseFloat(cfg.delaySec) * 1000);
		await clickPost();
		await waitPosted();
		const newId = await findStatusByPrefix(prefix, knownIds, statusUrl);
		postIds[i] = newId;
		await wp('progress', { id: cfg.id, post_ids: postIds, thread_count: cfg.chunks.length });
	}
	if (cfg._tmpImage) await fs.unlink(cfg._tmpImage).catch(() => {});
	if (!postIds.length || !postIds[0]) throw new Error('aucun tweet publié');
	const firstUrl = 'https://x.com/' + (handle ? handle + '/' : 'i/') + 'status/' + postIds[0];
	result = { ok: true, id: cfg.id, post_ids: postIds, url: firstUrl, image_attached: imageAttached };
} catch (e) {
	result = { ok: false, id: cfg.id, error: String(e && e.message || e) };
} finally {
	try { if (cfg._tmpImage) await fs.unlink(cfg._tmpImage); } catch (_) {}
	try { await task.finish({ keep: [] }); } catch (_) {}
}
cliLog('RESULT ' + JSON.stringify(result));
`;
}

async function processOne(cfg, item) {
	log(`#${item.id} X thread ${item.index}/${item.count}${item.index > 0 ? ' (reprise)' : ''}`);
	const res = await runEgo(cfg, buildEgoScript(item, cfg), cfg.timeout_ms || 300000);
	if (!res.ok) {
		log(`#${item.id} ECHEC: ${res.error || 'échec ego-browser'}`);
		await wpCall(cfg, 'POST', 'x-browser/release', { id: item.id, error: res.error || 'échec ego-browser' }).catch(() => {});
		return false;
	}
	const done = await wpCall(cfg, 'POST', 'x-browser/done', {
		id: item.id,
		post_ids: res.post_ids || [],
		url: res.url || '',
		image_attached: !!res.image_attached,
	});
	if (!done.ok) {
		log(`#${item.id} ERREUR /done HTTP ${done.status}: ${JSON.stringify(done.data)}`);
		return false;
	}
	log(`#${item.id} PUBLIÉ sur X (${(res.post_ids || []).length} post(s)) : ${done.data.url || res.url || ''}`);
	return true;
}

(async () => {
	const cfg = loadConfig();
	for (const k of ['wp_url', 'runner_token']) {
		if (!cfg[k]) { log(`ERREUR: champ "${k}" manquant dans ${CONFIG_PATH}`); process.exit(2); }
	}
	if (fs.existsSync(KILL_SWITCH)) {
		log(`KILL SWITCH actif (${KILL_SWITCH}) — arrêt.`);
		process.exit(0);
	}
	const max = Math.max(1, parseInt(process.env.PK_PUNCHLINE_MAX || '5', 10));
	const pauseMs = parseInt(process.env.PK_PUNCHLINE_PAUSE_MS || '10000', 10);
	for (let i = 0; i < max; i++) {
		const next = await wpCall(cfg, 'GET', 'x-browser/next');
		if (!next.ok) {
			log(`ERREUR /next HTTP ${next.status}: ${JSON.stringify(next.data)}`);
			process.exit(1);
		}
		if (next.data.empty) {
			log(`RIEN (${next.data.reason || 'empty'})`);
			break;
		}
		const ok = await processOne(cfg, next.data);
		if (!ok) process.exit(1);
		if (i + 1 < max && pauseMs > 0) await sleep(pauseMs);
	}
	process.exit(0);
})();
