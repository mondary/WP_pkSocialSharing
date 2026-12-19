#!/usr/bin/env node
// Runner Medium (daemon) — importe et publie via ego-browser (EgoLite) :
// espace de navigation isolé qui hérite de la session Medium de l'utilisateur.
const fs = require('fs');
const path = require('path');
const { runEgo } = require('./ego-engine');

const CONFIG_PATH = process.env.PK_MEDIUM_RUNNER_CONF || path.join(process.env.HOME || '/root', '.config', 'pk-medium-runner.json');
const LOG_PATH = process.env.PK_MEDIUM_RUNNER_LOG || path.join(process.env.HOME || '/root', '.local', 'log', 'pk-medium-runner.log');
const DRAFTS_STATE = process.env.PK_MEDIUM_DRAFTS_STATE || path.join(process.env.HOME || '/root', '.local', 'run', 'medium-drafts-pending.json');
const KILL_SWITCH = path.join(process.env.HOME || '/root', '.config', 'pk-runners.disabled');
const NAMESPACE = 'pksocialsharing/v1';
const POLL_INTERVAL_MS = 30000;
const ERROR_BACKOFF_MS = 60000;
const TASK_SPACE = 'pk-medium-runner';
const PUBLISHED_STATE = process.env.PK_MEDIUM_PUBLISHED_STATE || path.join(process.env.HOME || '/root', '.local', 'run', 'medium-published-times.json');
const ROLLING_WINDOW_MS = 24 * 60 * 60 * 1000;
const LIMIT_MARGIN_MS = 60 * 1000;

function loadPublishedTimes() {
	try {
		const items = JSON.parse(fs.readFileSync(PUBLISHED_STATE, 'utf8'));
		return Array.isArray(items) ? items.filter((t) => Number.isFinite(Number(t))).map(Number) : [];
	} catch (_) {
		return [];
	}
}

function savePublishedTimes(times) {
	fs.mkdirSync(path.dirname(PUBLISHED_STATE), { recursive: true });
	fs.writeFileSync(PUBLISHED_STATE, JSON.stringify(times));
}

function prunePublishedTimes(times, now = Date.now()) {
	return times.filter((t) => now - t < ROLLING_WINDOW_MS).sort((a, b) => a - b);
}

function log(message) {
	const line = `[${new Date().toISOString()}] ${message}`;
	fs.mkdirSync(path.dirname(LOG_PATH), { recursive: true });
	fs.appendFileSync(LOG_PATH, `${line}\n`);
	console.log(line);
}

// Un brouillon dont Medium n'a pas confirmé la publication est conservé ici :
// le publieur `medium-publish-drafts.js` le reprendra quand la limite 24 h le
// permettra, sans réimport ni doublon.
function addPendingDraft(postId, draftId, title) {
	if (!draftId) return;
	let items = [];
	try { items = JSON.parse(fs.readFileSync(DRAFTS_STATE, 'utf8')); } catch (_) {}
	if (!Array.isArray(items)) items = [];
	if (items.some((entry) => String(entry.medium_draft_id) === String(draftId))) return;
	items.push({ wp_post_id: postId, medium_draft_id: draftId, title: title || '' });
	fs.mkdirSync(path.dirname(DRAFTS_STATE), { recursive: true });
	fs.writeFileSync(DRAFTS_STATE, `${JSON.stringify(items, null, 2)}\n`);
}

function loadConfig() {
	if (!fs.existsSync(CONFIG_PATH)) throw new Error(`Config manquante: ${CONFIG_PATH}`);
	return JSON.parse(fs.readFileSync(CONFIG_PATH, 'utf8'));
}

function sleep(ms) { return new Promise((resolve) => setTimeout(resolve, ms)); }

async function wpCall(config, method, route, body) {
	const options = {
		method,
		headers: {
			'X-PK-Runner-Token': config.runner_token,
			Accept: 'application/json',
			// Même UA que le runner X : évite les « fetch failed » des WAF
			// (Cloudflare/Wordfence) qui bloquent le UA undici par défaut.
			'User-Agent': 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
		},
		signal: AbortSignal.timeout(60000),
	};
	if (body !== undefined) {
		options.headers['Content-Type'] = 'application/json';
		options.body = JSON.stringify(body);
	}
	const response = await fetch(`${config.wp_url.replace(/\/$/, '')}/wp-json/${NAMESPACE}/${route}`, options);
	let data = {};
	try { data = await response.json(); } catch (_) {}
	return { ok: response.ok, status: response.status, data };
}

// Apres MAX_FAILS echecs consecutifs, le post est retire de la queue WP (recuperable
// via « Remettre dans la queue » dans l'admin) pour ne pas marteler Medium.
const MAX_FAILS = 3;
const FAIL_STATE = process.env.PK_MEDIUM_RUNNER_FAILS || path.join(process.env.HOME || '/root', '.local', 'run', 'pk-medium-runner-fails.json');

function loadFails() {
	try { return JSON.parse(fs.readFileSync(FAIL_STATE, 'utf8')); } catch (_) { return {}; }
}

function saveFails(fails) {
	fs.mkdirSync(path.dirname(FAIL_STATE), { recursive: true });
	fs.writeFileSync(FAIL_STATE, JSON.stringify(fails));
}

function clearFails(postId) {
	const fails = loadFails();
	if (fails[postId]) { delete fails[postId]; saveFails(fails); }
}

async function registerFail(config, postId, reason) {
	const fails = loadFails();
	const count = (fails[postId] || 0) + 1;
	delete fails[postId];
	if (count >= MAX_FAILS) {
		saveFails(fails);
		await wpCall(config, 'POST', 'medium-browser/skip', { post_id: postId }).catch(() => {});
		log(`POST #${postId}: ${count} echecs consecutifs — retire de la queue (${reason}). Remettre via « Remettre dans la queue » dans WP.`);
		return;
	}
	fails[postId] = count;
	saveFails(fails);
	log(`POST #${postId}: echec ${count}/${MAX_FAILS} (${reason}).`);
}

const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

// o2switch-PowerBoost sert les pages hors cache trop lentement au crawler Medium
// ("The server stopped responding"). On pré-charge la page pour chauffer le cache,
// sinon l'import échoue. Retourne le dernier code HTTP (0 si erreur réseau).
async function warmCache(link) {
	let last = 0;
	for (let i = 0; i < 3; i++) {
		try {
			const res = await fetch(link, { headers: { 'User-Agent': UA }, redirect: 'follow', signal: AbortSignal.timeout(360000) });
			last = res.status;
			await res.arrayBuffer().catch(() => {});
			log(`warm cache ${i + 1}/3: HTTP ${res.status}`);
		} catch (e) {
			log(`warm cache ${i + 1}/3 échec: ${e.message}`);
			return 0;
		}
	}
	return last;
}

// Script ego-browser : colle l'URL dans medium.com/p/import, clique Importer,
// puis Publish si autopublish. Retourne { ok, manual?, medium_post_url?, error? }.
function mediumScript(next, opts) {
	const importUrl = next.import_link || next.link;
	// Un espace EGO ne peut pas être réutilisé s'il a été rendu à l'utilisateur
	// (mode manuel, tâche terminée). Un nom unique par exécution évite ce blocage ;
	// la session Medium est héritée du navigateur principal, pas de l'espace.
	const taskSpaceName = `${TASK_SPACE}-${Date.now()}`;
	return `
const task = await createTaskSpace(${JSON.stringify(taskSpaceName)})
try {
	const page = await task.newPage()
	await page.goto(${JSON.stringify(next.import_url)}, { timeout: 60000 })
	await wait(2)
	// Medium affiche depuis début décembre une modale de consentement (Ketch)
	// qui recouvre le champ d'import et intercepte clic et saisie.
	const consent = await js(String.raw\`(() => {
		const buttons = [...document.querySelectorAll('button, [role="button"]')]
		const reject = buttons.find((el) => /^(reject all|tout refuser)$/i.test((el.textContent || '').trim()))
		if (reject) { reject.click(); return 'reject' }
		const accept = buttons.find((el) => /^(accept all|tout accepter)$/i.test((el.textContent || '').trim()))
		if (accept) { accept.click(); return 'accept' }
		const close = document.querySelector('button[aria-label="close modal"]')
		if (close) { close.click(); return 'close' }
		return ''
	})()\`)
	if (consent) await wait(1.5)

	let tb = 'div[role="textbox"].js-importUrl'
	try {
		await waitForElement(tb, { timeout: 15 })
	} catch (_) {
		tb = 'div[role="textbox"]'
		await waitForElement(tb, { timeout: 5 })
	}
	await click(tb, { label: 'champ import medium' })
	await js(String.raw\`(() => {
		document.execCommand('selectAll')
		document.execCommand('delete')
	})()\`)
	await typeText(${JSON.stringify(importUrl)})
	let typed = await js(String.raw\`(() => {
		const el = document.querySelector('div[role="textbox"].js-importUrl') || document.querySelector('div[role="textbox"]')
		return !!(el && (el.textContent || '').includes(${JSON.stringify(importUrl)}))
	})()\`)
	if (!typed) {
		// Deuxième tentative : le champ peut perdre le focus après la fermeture
		// de la modale ou un re-rendu de l'éditeur.
		await click(tb, { label: 'champ import medium' })
		await js(String.raw\`(() => {
			document.execCommand('selectAll')
			document.execCommand('delete')
		})()\`)
		await typeText(${JSON.stringify(importUrl)})
		typed = await js(String.raw\`(() => {
			const el = document.querySelector('div[role="textbox"].js-importUrl') || document.querySelector('div[role="textbox"]')
			return !!(el && (el.textContent || '').includes(${JSON.stringify(importUrl)}))
		})()\`)
	}
	if (!typed) throw new Error('URL non insérée dans le champ Medium')

	if (!${opts.autoclick}) {
		await task.finish({ keep: 'all' })
		cliLog('RESULT ' + JSON.stringify({ ok: true, manual: true }))
	} else {
		await wait(${(opts.humanDelayMs / 1000).toFixed(2)})
		const importButton = await js(String.raw\`(() => {
			const button = [...document.querySelectorAll('button, [role="button"]')].find((element) => {
				const text = (element.textContent || '').trim()
				return /^import$/i.test(text) || /^importer$/i.test(text)
			})
			if (!button) return ''
			button.setAttribute('data-pk-medium-import', '1')
			return '[data-pk-medium-import="1"]'
		})()\`)
		if (!importButton) throw new Error('bouton Importer introuvable; Medium a probablement changé son interface')
		await click(importButton, { label: 'importer sur Medium' })

		const deadline = Date.now() + ${opts.importTimeoutMs}
		let editorUrl = ''
		while (Date.now() < deadline) {
			let info
			try { info = await pageInfo() } catch (_) { await wait(1); continue }
			if (/^https:\\/\\/medium\\.com\\/p\\/[a-f0-9]+\\/edit(?:[?#]|$)/i.test(info.url || '')) {
				editorUrl = info.url
				break
			}
			const failed = await js(String.raw\`(() => /import failed/i.test(document.body ? document.body.innerText : ''))()\`)
			if (failed) throw new Error('Medium n’a pas pu importer l’article')
			await wait(1)
		}
		if (!editorUrl) throw new Error('éditeur Medium introuvable après import')
		await wait(3)

		let mediumPostUrl = ''
		if (${opts.autopublish}) {
			// L'éditeur peut mettre plusieurs secondes à afficher Publish.
			let publishClicked = false
			const publishDeadline = Date.now() + 15000
			while (Date.now() < publishDeadline && !publishClicked) {
				publishClicked = await js(String.raw\`(() => {
					const btn = [...document.querySelectorAll('button, [role="button"]')].find((el) => {
						const t = (el.textContent || '').trim()
						return /^publish$/i.test(t) || /^publier$/i.test(t)
					})
					if (!btn) return false
					btn.click()
					return true
				})()\`)
				if (!publishClicked) await wait(1)
			}
			if (!publishClicked) {
				// brouillon laissé sur Medium
			} else {
				// Medium affiche un message de limite 5 stories/24 h et ne publie rien.
				const limitHit = await js(String.raw\`(() => /maximum number of stories/i.test(document.body ? document.body.innerText : ''))()\`)
				if (limitHit) throw new Error('LIMIT: maximum number of stories allowed in the past 24 hours')
				// La page /submission peut mettre plusieurs secondes à rendre
				// son bouton final ; attendre sa présence au lieu d'un délai fixe.
				let confirmed = false
				const confirmDeadline = Date.now() + 25000
				while (Date.now() < confirmDeadline && !confirmed) {
					const limitNow = await js(String.raw\`(() => /maximum number of stories/i.test(document.body ? document.body.innerText : ''))()\`).catch(() => false)
					if (limitNow) throw new Error('LIMIT: maximum number of stories allowed in the past 24 hours')
					confirmed = await js(String.raw\`(() => {
						// UI 08/2026: apres Publish, page /submission avec Submit (42px), Publish (69px), Schedule.
						const matches = [...document.querySelectorAll('button, [role="button"]')].filter((el) => {
							const t = (el.textContent || '').trim()
							if (!/^(publish|publish now|publier|submit)$/i.test(t)) return false
							const style = window.getComputedStyle(el)
							if (style.display === 'none' || style.visibility === 'hidden') return false
							return el.getBoundingClientRect().width > 0
						})
						if (matches.length === 0) return false
						matches.sort((a, b) => b.getBoundingClientRect().width - a.getBoundingClientRect().width)[0].click()
						return true
					})()\`)
					if (!confirmed) await wait(1)
				}
				if (!confirmed) {
					// brouillon laissé sur Medium
				} else {
					const deadline2 = Date.now() + 30000
					let info2 = await pageInfo()
					while (info2.url && /\\/(edit|submission|new)\\b/i.test(info2.url) && Date.now() < deadline2) {
						await wait(1)
						info2 = await pageInfo()
					}
					await wait(2)
					mediumPostUrl = info2.url || ''
				}
			}
		}
		await task.finish({ keep: [] })
		cliLog('RESULT ' + JSON.stringify({ ok: true, medium_post_url: mediumPostUrl, editor_url: editorUrl }))
	}
} catch (e) {
	try { await task.finish({ keep: [] }) } catch (_) {}
	const message = String(e && e.message || e)
	cliLog('RESULT ' + JSON.stringify({ ok: false, error: message, limit: /^LIMIT:/.test(message) }))
}
`;
}

async function processNext(config, next) {
	const postId = next.post_id;
	const importUrl = next.import_link || next.link;
	log(`POST #${postId} « ${next.title} » — ${next.link}${importUrl !== next.link ? ` (import traduit: ${importUrl})` : ''} (moteur ego-browser)`);

	const warm = await warmCache(importUrl);
	if (warm !== 200) {
		log(`POST #${postId} ECHEC: article inaccessible (HTTP ${warm}) — claim conservé 15 min.`);
		await registerFail(config, postId, `article inaccessible HTTP ${warm}`);
		return false;
	}

	const autoclick = config.autoclick_override === null ? !!next.autoclick : !!config.autoclick_override;
	const result = await runEgo(config, mediumScript(next, {
		autoclick,
		humanDelayMs: config.human_delay_ms || 1500,
		importTimeoutMs: Math.max(config.click_timeout_ms || 0, 60000),
		autopublish: config.autopublish === undefined ? true : !!config.autopublish,
	}), 240000);

	if (!result.ok && result.limit) {
		log(`POST #${postId} LIMITE Medium (5 stories/24h) — non retiré de la queue.`);
		await wpCall(config, 'POST', 'medium-browser/release', { post_id: postId }).catch(() => {});
		return 'limit';
	}
	if (!result.ok) {
		log(`POST #${postId} ECHEC: ${result.error} — claim conservé 15 min.`);
		await registerFail(config, postId, result.error);
		return false;
	}
	if (result.manual) {
		log(`POST #${postId}: URL collée dans EgoLite, validation manuelle requise — claim conservé 15 min.`);
		clearFails(postId);
		return false;
	}

	// Une URL /submission, /edit ou /new signifie que Medium a créé le
	// brouillon mais n'a pas confirmé la publication (limite 24 h, clic
	// manqué). Ne jamais le marquer comme partagé : on retire l'article de la
	// queue pour éviter un doublon, le brouillon reste disponible sur Medium.
	const publishedUrl = String(result.medium_post_url || '').trim();
	if (!publishedUrl || /\/(edit|submission|new)\b/i.test(publishedUrl)) {
		const draftMatch = String(result.editor_url || '').match(/\/p\/([a-f0-9]+)/i);
		if (draftMatch) addPendingDraft(postId, draftMatch[1], next.title || '');
		log(`POST #${postId}: publication Medium non confirmée — brouillon conservé (${result.editor_url || publishedUrl || '?'}), retiré de la queue.`);
		await wpCall(config, 'POST', 'medium-browser/skip', { post_id: postId }).catch(() => {});
		clearFails(postId);
		return false;
	}

	log(`POST #${postId}: import OK, éditeur ouvert — ${result.editor_url || '?'}`);
	const done = await wpCall(config, 'POST', 'medium-browser/done', { post_id: postId, medium_post_url: publishedUrl });
	if (!done.ok) {
		log(`POST #${postId} ERREUR /done HTTP ${done.status} — importé mais non marqué, vérifie WP.`);
		clearFails(postId);
		return false;
	}
	clearFails(postId);
	log(`POST #${postId}: import Medium marqué comme traité et publié.`);
	return true;
}

async function daemon() {
	let stopping = false;
	const stop = (signal) => {
		if (stopping) return;
		stopping = true;
		log(`Arrêt demandé (${signal}), fermeture propre...`);
	};
	process.on('SIGINT', () => stop('SIGINT'));
	process.on('SIGTERM', () => stop('SIGTERM'));

	const config = loadConfig();
	for (const key of ['wp_url', 'runner_token']) {
		if (!config[key]) throw new Error(`Champ "${key}" manquant dans ${CONFIG_PATH}`);
	}
	// Medium limite le nombre de stories publiées par 24 h (5 en pratique sur
	// ce compte), bien en dessous du plafond serveur de 25. On s'arrête avant
	// d'atteindre la limite pour ne pas laisser de brouillons bloqués.
	const localDailyLimit = Math.max(1, Number(config.daily_limit || 5));
	let lastLimitCheck = 0;
	let limitReached = false;
	// Medium applique une limite glissante de 5 stories/24 h (pas calendaire).
	// Sans ce garde-fou, le daemon réessaie au passage de minuit, déclenche la
	// limite Medium et retire les posts de la queue (« brouillon conservé »).
	let publishedTimes = prunePublishedTimes(loadPublishedTimes());
	savePublishedTimes(publishedTimes);

	if (fs.existsSync(KILL_SWITCH)) {
		log(`KILL SWITCH actif (${KILL_SWITCH}) — arrêt.`);
		return;
	}

	log(`Démarrage daemon (poll ${POLL_INTERVAL_MS / 1000}s, wp=${config.wp_url}, moteur ego-browser, limite locale ${localDailyLimit}/jour)`);
	while (!stopping) {
		if (fs.existsSync(KILL_SWITCH)) {
			log(`KILL SWITCH actif (${KILL_SWITCH}) — arrêt daemon.`);
			break;
		}
		try {
			if (Date.now() - lastLimitCheck > 5 * 60 * 1000) {
				const status = await wpCall(config, 'GET', 'medium-browser/status');
				if (status.ok) {
					const sharedToday = Number(status.data?.shared_today || 0);
					limitReached = sharedToday >= localDailyLimit;
					lastLimitCheck = Date.now();
					if (limitReached) log(`RIEN (daily_limit local ${sharedToday}/${localDailyLimit})`);
				}
			}
			const now = Date.now();
			publishedTimes = prunePublishedTimes(publishedTimes, now);
			if (publishedTimes.length >= localDailyLimit) {
				const nextSlot = publishedTimes[publishedTimes.length - localDailyLimit] + ROLLING_WINDOW_MS + LIMIT_MARGIN_MS;
				const waitMs = Math.max(1000, nextSlot - now);
				log(`RIEN (limite Medium 24h locale ${publishedTimes.length}/${localDailyLimit}, prochain créneau ${new Date(nextSlot).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })})`);
				await sleep(Math.min(waitMs, 5 * 60 * 1000));
				continue;
			}
			if (limitReached) {
				await sleep(5 * 60 * 1000);
				continue;
			}
			const response = await wpCall(config, 'GET', 'medium-browser/next');
			if (!response.ok) throw new Error(`/next HTTP ${response.status}: ${JSON.stringify(response.data)}`);
			if (response.data.empty) {
				log(`RIEN (${response.data.reason || 'queue_empty'})`);
				await sleep(POLL_INTERVAL_MS);
				continue;
			}
			const processed = await processNext(config, response.data);
			if (processed === 'limit') {
				lastLimitCheck = 0;
				await sleep(30 * 60 * 1000);
				continue;
			}
			if (processed) {
				publishedTimes = prunePublishedTimes([...publishedTimes, Date.now()]);
				savePublishedTimes(publishedTimes);
			}
			lastLimitCheck = 0;
			if (!processed) await sleep(ERROR_BACKOFF_MS);
			// dès qu'un post est traité, on reboucle tout de suite au cas où la queue contient plusieurs posts
			continue;
		} catch (error) {
			log(`ERREUR boucle: ${error.message}`);
			log(`Retry dans ${ERROR_BACKOFF_MS / 1000}s.`);
			await sleep(ERROR_BACKOFF_MS);
		}
	}

	log('Daemon arrêté.');
}

if (require.main === module) {
	daemon().catch((err) => {
		log(`FATAL: ${err.message}`);
		process.exit(1);
	});
}

module.exports = { mediumScript, daemon };
