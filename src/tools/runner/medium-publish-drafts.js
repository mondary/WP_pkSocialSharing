#!/usr/bin/env node
// Publie les brouillons Medium en attente, dans la limite quotidienne réelle.
//
// État : ~/.local/run/medium-drafts-pending.json
//   [{ "wp_post_id": 49957, "medium_draft_id": "756a4f520065", "title": "..." }]
//
// Usage :
//   node medium-publish-drafts.js --dry-run
//   node medium-publish-drafts.js
//
// Medium limite les publications à 5 stories par 24 h sur ce compte. Le script
// s'arrête dès que la limite est atteinte et conserve les brouillons restants.
const fs = require('fs');
const os = require('os');
const path = require('path');
const { runEgo } = require('./ego-engine');

const CONFIG_PATH = process.env.PK_MEDIUM_RUNNER_CONF || path.join(os.homedir(), '.config', 'pk-medium-runner.json');
const STATE_PATH = process.env.PK_MEDIUM_DRAFTS_STATE || path.join(os.homedir(), '.local', 'run', 'medium-drafts-pending.json');
const LOG_PATH = process.env.PK_MEDIUM_DRAFTS_LOG || path.join(os.homedir(), '.local', 'log', 'pk-medium-drafts.log');
const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

function log(message) {
	const line = `[${new Date().toISOString()}] ${message}`;
	fs.mkdirSync(path.dirname(LOG_PATH), { recursive: true });
	fs.appendFileSync(LOG_PATH, `${line}\n`);
	console.log(line);
}

function loadConfig() {
	if (!fs.existsSync(CONFIG_PATH)) throw new Error(`Config manquante: ${CONFIG_PATH}`);
	return JSON.parse(fs.readFileSync(CONFIG_PATH, 'utf8'));
}

function loadState() {
	try { return JSON.parse(fs.readFileSync(STATE_PATH, 'utf8')); } catch (_) { return []; }
}

function saveState(items) {
	fs.mkdirSync(path.dirname(STATE_PATH), { recursive: true });
	fs.writeFileSync(STATE_PATH, `${JSON.stringify(items, null, 2)}\n`);
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function wp(config, method, route, body) {
	const options = {
		method,
		headers: {
			'X-PK-Runner-Token': config.runner_token,
			Accept: 'application/json',
			'User-Agent': UA,
		},
		signal: AbortSignal.timeout(60000),
	};
	if (body !== undefined) {
		options.headers['Content-Type'] = 'application/json';
		options.body = JSON.stringify(body);
	}
	const response = await fetch(`${config.wp_url.replace(/\/$/, '')}/wp-json/pksocialsharing/v1/${route}`, options);
	let data = {};
	try { data = await response.json(); } catch (_) {}
	return { ok: response.ok, status: response.status, data };
}

function publishScript(draftId) {
	const space = `pk-medium-draft-${draftId}-${Date.now()}`;
	return `
const task = await useOrCreateTaskSpace(${JSON.stringify(space)})
try {
	await openOrReuseTab('https://medium.com/p/${draftId}/edit', { wait: true, timeout: 60 })
	await wait(3)
	let publishMarked = false
	const d1 = Date.now() + 20000
	while (Date.now() < d1 && !publishMarked) {
		publishMarked = await js(String.raw\`(() => {
			const b = [...document.querySelectorAll('button, [role="button"]')].find((el) => {
				const t = (el.textContent || '').trim()
				if (!/^(publish|publier)$/i.test(t)) return false
				const s = window.getComputedStyle(el)
				return s.display !== 'none' && s.visibility !== 'hidden' && el.getBoundingClientRect().width > 0
			})
			if (!b) return false
			b.setAttribute('data-pk-publish', '1')
			return true
		})()\`)
		if (!publishMarked) await wait(1)
	}
	if (!publishMarked) throw new Error('bouton Publish introuvable')
	await click('[data-pk-publish="1"]', { label: 'publier sur Medium' })

	let info = await pageInfo().catch(() => ({}))
	const d2 = Date.now() + 25000
	while (!/\\/submission\\b/i.test(info.url || '') && Date.now() < d2) {
		await wait(1)
		info = await pageInfo().catch(() => ({}))
	}
	const limit = await js(String.raw\`(() => /maximum number of stories/i.test(document.body ? document.body.innerText : ''))()\`).catch(() => false)
	if (limit) throw new Error('LIMIT: maximum number of stories allowed in the past 24 hours')

	let confirmMarked = false
	const d3 = Date.now() + 30000
	while (Date.now() < d3 && !confirmMarked) {
		confirmMarked = await js(String.raw\`(() => {
			const matches = [...document.querySelectorAll('button, [role="button"]')].filter((el) => {
				const t = (el.textContent || '').trim()
				if (!/^(publish|publish now|publier|submit)$/i.test(t)) return false
				const s = window.getComputedStyle(el)
				if (s.display === 'none' || s.visibility === 'hidden') return false
				if (el.disabled || el.getAttribute('aria-disabled') === 'true') return false
				return el.getBoundingClientRect().width > 0
			})
			if (!matches.length) return false
			matches.sort((a, b) => b.getBoundingClientRect().width - a.getBoundingClientRect().width)[0].setAttribute('data-pk-confirm', '1')
			return true
		})()\`)
		if (!confirmMarked) await wait(1)
	}
	if (!confirmMarked) throw new Error('bouton de confirmation introuvable')
	await click('[data-pk-confirm="1"]', { label: 'confirmer la publication' })

	let final = await pageInfo().catch(() => ({}))
	const d4 = Date.now() + 45000
	while (/\\/(edit|submission|new)\\b/i.test(final.url || '') && Date.now() < d4) {
		await wait(1)
		final = await pageInfo().catch(() => ({}))
	}
	const limitAfter = await js(String.raw\`(() => /maximum number of stories/i.test(document.body ? document.body.innerText : ''))()\`).catch(() => false)
	if (limitAfter) throw new Error('LIMIT: maximum number of stories allowed in the past 24 hours')
	if (/\\/(edit|submission|new)\\b/i.test(final.url || '')) throw new Error('publication non confirmée: ' + final.url)
	await completeTaskSpace(task.id, { keep: false })
	cliLog('RESULT ' + JSON.stringify({ ok: true, medium_post_url: final.url }))
} catch (e) {
	try { await completeTaskSpace(task.id, { keep: false }) } catch (_) {}
	const message = String(e && e.message || e)
	cliLog('RESULT ' + JSON.stringify({ ok: false, error: message, limit: /^LIMIT:/.test(message) }))
}
`;
}

(async () => {
	const dryRun = process.argv.includes('--dry-run');
	const config = loadConfig();
	const state = loadState();
	const status = await wp(config, 'GET', 'medium-browser/status');
	if (!status.ok) throw new Error(`/status HTTP ${status.status}`);
	const dailyLimit = Math.max(1, Number(process.env.PK_MEDIUM_DAILY_LIMIT || config.daily_limit || 5));
	const sharedToday = Number(status.data?.shared_today || 0);
	const budget = Math.max(0, dailyLimit - sharedToday);

	log(`État : ${state.length} brouillon(s), ${sharedToday}/${dailyLimit} publié(s) aujourd'hui, budget ${budget}.`);
	if (dryRun) {
		for (const item of state) log(`  #${item.wp_post_id} ${item.medium_draft_id} ${item.title || ''}`);
		return;
	}
	if (budget === 0) {
		log('Limite quotidienne atteinte, rien à faire.');
		return;
	}

	const batch = state.slice(0, budget);
	for (const item of batch) {
		log(`Publication du brouillon ${item.medium_draft_id} (WP #${item.wp_post_id})...`);
		const result = await runEgo(config, publishScript(item.medium_draft_id), 180000);
		if (result.limit) {
			log('Limite Medium atteinte, arrêt du lot.');
			break;
		}
		if (!result.ok) {
			log(`ECHEC ${item.medium_draft_id}: ${result.error}`);
			continue;
		}
		const done = await wp(config, 'POST', 'medium-browser/done', {
			post_id: item.wp_post_id,
			medium_post_url: result.medium_post_url || '',
		});
		if (!done.ok) {
			log(`ECHEC /done HTTP ${done.status} pour #${item.wp_post_id}`);
			continue;
		}
		const remaining = loadState().filter((entry) => entry.medium_draft_id !== item.medium_draft_id);
		saveState(remaining);
		log(`OK ${item.medium_draft_id} -> ${result.medium_post_url}`);
		await sleep(3000);
	}
	log('Lot terminé.');
})().catch((error) => {
	log(`FATAL: ${error.message}`);
	process.exit(1);
});
