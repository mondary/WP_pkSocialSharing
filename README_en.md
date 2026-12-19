# PK Social Auto Publisher

<img src="ICON.png" alt="PK Social Auto Publisher icon" width="96">

[🇬🇧 EN](README_en.md) · [🇫🇷 FR](README.md)

Version **2026.12.53** · [Support the project on Ko-fi](https://ko-fi.com/pouark)

✨ WordPress plugin to automatically or manually share posts to LinkedIn, X, Facebook, Instagram, Threads, and Medium.

This repository also contains the **PK Punchline Sharing** plugin (a daily punchline scheduled by email and published to LinkedIn and X) — see [PK Punchline Sharing](#-pk-punchline-sharing).

## ✅ Features

- Automatic sharing when a post reaches the `publish` status.
- Manual sharing from the admin to test or retry a specific network.
- Supported networks: LinkedIn, X, Facebook, Instagram, Threads, and Medium.
- Dashboard with scheduled/published posts, share status, and social post links.
- “Shares” column in the WordPress posts list with grey or active network icons.
- Featured image support for Facebook and Instagram when the network allows it.
- WP-Cron retry every 5 minutes for pending shares.
- WP-CLI fallback to retry shares without relying on WP-Cron.
- Centralized Meta setup: OAuth connection, long-lived token, Facebook Page and Instagram account detection.
- X publishing through the API or browser fallback when API credits are not available.
- X browser runner: token-authenticated REST queue + daily cap, automatable via a local `launchd` cron on your machine (zero API credits, human fingerprint). Posts through **ego-browser (EgoLite)** in an isolated task space that inherits your X session, without disrupting your main browser. See [`src/tools/runner/`](src/tools/runner/README.md).
- Medium browser runner: imports the article URL via `medium.com/p/import`, without relying on the retired Medium API. Daemon mode polls the queue every 30 seconds — clicking **Publish now** in WordPress triggers the Medium import and publication without restarting anything. Reuses ego-browser and the plugin's REST queue. The runner imports a translated page (title + HTML body) in the selected language, English by default, with per-article caching. See [`src/tools/runner/`](src/tools/runner/README.md).
- macOS menu bar controller: left-click 🟢/🔴 to enable or stop all runners, right-click for logs.
- Separate email bot for scheduling punchlines received by email: see [`src/tools/punchline-bot/`](src/tools/punchline-bot/README.md).

## 🧠 Usage

1. Install and activate the WordPress plugin.
2. Go to `WP Admin > WP PK SocialSharing`.
3. Configure the networks you need in their tabs.
4. Publish or schedule a WordPress post.
5. Check the status from the dashboard or from the “Shares” column in the posts list.

Automatic sharing runs when the post switches to `publish`. Already-published posts can be shared from the test blocks or retried with WP-CLI.

## ⚙️ Settings

- `Dashboard`: overview of scheduled/published posts and per-network status.
- `Day`: daily publication tracking.
- `LinkedIn`: LinkedIn OAuth, profile or organization Author URN, visibility, message format.
- `X (Twitter)`: API keys, automatic mode when API credits are available, manual browser mode otherwise, or an external browser runner (token + daily cap) for credit-free automation.
- `Facebook`: Page ID, Page Access Token, Page publishing with featured image when available.
- `Instagram`: IG User ID, Access Token, publishing through the Instagram Graph API.
- `Threads`: Threads User ID, Access Token, publishing through the Threads API.
- `Medium`: Integration token, User ID, `public`, `draft`, or `unlisted` status.
- `Meta`: App ID, App Secret, and OAuth connection to obtain a long-lived token and configure Facebook/Instagram cleanly.
- `Content types`: post types allowed for automatic sharing.

## 🧾 Commands

Retry pending shares:

```bash
wp pksocialsharing retry --network=x --limit=20
```

Examples:

```bash
wp pksocialsharing retry --network=facebook --limit=10
wp pksocialsharing retry --network=instagram --limit=10
wp pksocialsharing retry --limit=50
```

REST sync route used by the local workflow when the plugin is already installed:

```text
/wp-json/pksocialsharing/v1/sync-plugin
```

## 💡 PK Punchline Sharing

This repository contains a second standalone WordPress plugin: **PK Punchline
Sharing** (`src/wordpress/plugins/pk-punchline-sharing/`). It schedules one daily punchline received
by email (`punchline@pouark.com`) and publishes it to LinkedIn (FR) and X (EN,
automatic thread), with an image, admin calendar (drag and drop, duplicate,
dry-run), daily backups and the public `/reflexions/` section.

- Plugin documentation (features, `pkpunchline/v1` REST API, settings, calendar,
  Réflexions, reversibility): [`src/wordpress/plugins/pk-punchline-sharing/readme.txt`](src/wordpress/plugins/pk-punchline-sharing/readme.txt).
- PKCLI mail bot (setup, email formats, updates, retries, troubleshooting):
  [`src/tools/punchline-bot/README.md`](src/tools/punchline-bot/README.md).
- Full agent procedure (operations, 422 “Aucun créneau libre” incident, requeueing
  failed jobs, FTP deployment, version bump):
  `.agent/skills/pk/pkwp-punchline-sharing/SKILL.md`.
- X publishing: **browser runner** mode (`x_browser_enabled`,
  `x_browser_runner_token`) through `ego-browser`, with no API credits. The
  `pkpunchline/v1/x-browser/{next,progress,done,release,status}` REST queue is
  consumed by `src/tools/runner/pk-punchline-x-runner.js` (config
  `~/.config/pk-punchline-x-runner.json`, launchd `com.pk.punchline-x-runner`),
  publishing threads and images with duplicate-safe resume. The legacy X API
  remains available when browser mode is disabled.
- Scheduling: `days_ahead` (default 365 days, up to 3650 via
  `POST /wp-json/pkpunchline/v1/settings`, or the “Jours d’avance” field in
  Settings → Planification). An explicit date (`DATE:` in the email or REST
  `date`) is still accepted beyond that window.
- Changelog for both plugins: [CHANGELOG.md](CHANGELOG.md).

## 📦 Build & Package

There is no required JavaScript or CSS build step.

`src/` layout:

```text
src/
├── wordpress/                     # everything deployed to wp-content/
│   ├── plugins/                   # plugins activated in Plugins
│   │   ├── pk-socialsharing/      # WP PK SocialSharing
│   │   └── pk-punchline-sharing/  # PK Punchline Sharing
│   └── mu-plugins/                # auto-loaded by WordPress
│       └── pk-token-alerts.php
└── tools/                         # macOS/Linux runners, mail bot, translator
```

The PK Social Auto Publisher plugin source lives in `src/wordpress/plugins/pk-socialsharing/` and is deployed to `wp-content/plugins/pk-socialsharing/`. It is shown in WordPress as `WP PK SocialSharing` (slug `pk-socialsharing`); the public WordPress.org name remains `PK Social Auto Publisher`. The second plugin, PK Punchline Sharing, lives in `src/wordpress/plugins/pk-punchline-sharing/`. See [`DEPLOYMENTS.md`](DEPLOYMENTS.md) for the source → target map.

The `release/` folder contains only the latest publishable archive (`pk-punchline-sharing-v<VERSION>.zip`); intermediate archives should not accumulate there. Temporary builds go to `build/releases/`, which is ignored by Git.

To generate a first-submission WordPress.org zip:

```bash
bash <(awk '/^```bash run$/{f=1;next}/^```$/{if(f){exit}}f' .agent/-pkwpsyncstore/SKILL.md) \
  --local-dir /Users/clm/Documents/GitHub/PROJECTS/WP/WP_PKSocialSharing/src/wordpress/plugins/pk-socialsharing \
  --zip --zip-slug pk-social-auto-publisher
```

WordPress.org status:

- Assigned slug: `pk-socialsharing`.
- Version to resubmit: `2026.12.14`.
- WordPress.org automated scan: `Pass`.
- Status: rejected for inactivity; the 2026-06-18 review email was recovered and the issues were fixed.
- Next step: upload the zip and reply to the review thread to reserve the slug.

## 🧪 Installation

Manual installation:

1. Copy `src/wordpress/plugins/pk-socialsharing/` to `wp-content/plugins/pk-socialsharing/`.
2. Activate `WP PK SocialSharing` from `Plugins`.
3. Open `WP Admin > WP PK SocialSharing`.
4. Configure the networks you want to use.

Live update:

- The repository includes a REST sync workflow to push plugin files without generating a zip.
- After an FTP deployment, run `src/tools/verify-social-deploy.sh` (with `WP_FTP_*` exported): it checks PHP syntax, the `WP PK SocialSharing` / `pk-socialsharing` name/slug invariants, asset presence, and FTP checksums including the `pk-token-alerts.php` mu-plugin.
- After an update, verify the version shown in WordPress and test a manual share on the modified network.

## 🧾 Changelog

Full history: [CHANGELOG.md](CHANGELOG.md).

- `2026.10.30`: LinkedIn — per-article share image override (`_pkliap_linkedin_image`).
- `2026.10.29`: LinkedIn — GIFs converted to JPEG before upload (large visual preserved).
- `2026.10.28`: X — character-budgeted translation (280, no truncation); LinkedIn — no blank line before the URL.
- `2026.10.27`: LinkedIn — clickable card / large image choice and text order presets.
- `2026.10.26`: LinkedIn — ARTICLE card with explicit thumbnail via `/rest/posts` (the API no longer scrapes Open Graph).
- `2026.10.25`: LinkedIn — link moved to the end, full post text and clickable Open Graph card.
- `2026.10.24`: Medium — the browser runner imports a translated page (title + HTML body) in the selected language, English by default, cached per article.
- `2026.10.01`: avoids duplicate Open Graph/Twitter tags when PK SEO Head is active.
- `2026.09.01`: REST endpoint `POST /shares/purge-ghosts` — detects and purges shares recorded before the article's publication date (rescheduled posts), clears X/Medium runner skip flags, and puts everything back into the retry queue.
- `2026.08.09`: adds a `Dry-run (does not publish)` link for each network to validate configuration and generated text before any real publication.
- `2026.08.08`: clears stale X errors after a successful browser-runner publication; the language UI now warns when no provider is active or when the detected source language prevents translation.
- `2026.08.07`: Medium skip — after 3 consecutive failures the runner removes the article from the WP queue (recoverable via "Remettre dans la queue") so Medium is no longer hammered; REST endpoint `POST /medium-browser/skip`.
- `2026.08.06`: Medium runner — publish confirmation adapted to Medium's new `/submission` page, removed the unneeded "Import" button workaround.
- `2026.08.05`: read-only REST endpoint `pksocialsharing/v1/shares?limit=N` (per-post share statuses, application password auth).
- `2026.08.04`: fixed URL regex escaping in the generated ego-browser script.
- `2026.08.03`: Medium runner — warms the article cache before import (PowerBoost served cold pages too slowly for Medium's crawler), real keyboard typing for the new import UI, backoff after failure; WP-Cron no longer logs fake Medium successes.
- `1.2.6`: admin bar — replaced `PK SocialSharing` text with a dashicons icon.
- `1.1.9`: X browser runner — token-authenticated REST queue + daily cap to automate X sharing via a local cron on your Mac without API credits.
- `1.1.8`: X browser share avoids duplicate URLs when the article is already included in the text.
- `1.1.7`: X browser share now includes the article URL in the intent to restore Open Graph unfurling.
- `1.1.6`: renamed the admin menu to `WP PK SocialSharing`.
- `1.1.5`: added a front-end Open Graph fallback to restore LinkedIn previews on allowed posts.
- `1.1.4`: fixed the Test X admin block so the published posts list renders again.
- `1.1.3`: added GPL license fields to the main plugin header for WordPress.org validation.
- `1.1.2`: public rename to `PK SocialSharing` to comply with WordPress.org plugin-name rules.
- `1.1.1`: renamed documentation/plugin around the SocialSharing name, added FR/EN README, clarified Meta guide.
- `1.1.0`: long-lived Meta OAuth connection, automatic Facebook/Instagram detection, dashboard and share-status column.
- `0.91`: converted a short Graph Explorer token into a long-lived token.
- `0.90`: simplified admin bar with text label and badge.
- `0.80`: added the “Shares” column in the posts list.
- `0.78`: Facebook now publishes the featured image through the photos endpoint.
- `0.74`: added Medium, WP-Cron retry, and WP-CLI command.
- `0.73`: immediate publishing for Facebook, Instagram, and Threads.

## 🔗 Links

- Support the project: [Ko-fi](https://ko-fi.com/pouark)

- FR README: [README.md](README.md)
- X/Medium browser runner (ego-browser): [src/tools/runner/README.md](src/tools/runner/README.md)
- Plugin source: [src/wordpress/plugins/pk-socialsharing](src/wordpress/plugins/pk-socialsharing)
