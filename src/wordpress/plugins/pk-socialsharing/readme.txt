=== WP PK SocialSharing ===
Contributors: cmondary
Tags: linkedin, x, facebook, instagram, social-media
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2026.12.18
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically publishes your WordPress posts to LinkedIn, X, Facebook, Instagram, Threads and Medium.

== Description ==

WP PK SocialSharing connects your WordPress site to the social networks you use. When a post is published, the plugin can share it automatically, or you can share it manually from the WordPress admin.

Supported networks:

* LinkedIn profiles and organizations
* X (Twitter)
* Facebook Pages
* Instagram
* Threads
* Medium

Features:

* Automatic sharing when a post is published.
* Manual sharing, connection checks and dry-run tests from the plugin settings.
* Per-network message templates, prefixes, suffixes, hashtags and content order.
* Featured image support for Facebook and Instagram.
* Optional automatic translation of shared text with Google Gemini, DeepL, MyMemory, Z.ai (GLM), OpenCode ZEN, or an OpenAI-compatible endpoint.
* A "Shares" column in the posts list and a dashboard showing the latest posts and their share status.
* WP-Cron retry every 5 minutes and a WP-CLI command to retry pending shares.
* OAuth connections for LinkedIn, X and Meta (Facebook/Instagram).

Optional companion runners:

The plugin includes authenticated REST endpoints for optional browser-based runners for X and Medium. These runners are not bundled with the plugin; they are separate tools that run on the administrator's computer and use the administrator's browser session. The endpoints are disabled by default and require a token generated in the plugin settings. No data is sent to the plugin author.

== External services ==

This plugin connects to external services only when the administrator configures them and triggers a share, connection test, or translation. The plugin does not send data to the plugin author and does not load analytics or tracking scripts.

= LinkedIn =

* Service: LinkedIn API for OAuth, profile/organization lookup, posts and image uploads.
* Data sent: post text, article URL, featured image, LinkedIn author URN, and the OAuth access token.
* When: when a post is shared to LinkedIn or a connection test is run.
* Terms: https://www.linkedin.com/legal/user-agreement
* Privacy: https://www.linkedin.com/legal/privacy-policy

= X (Twitter) =

* Service: X API for OAuth, account lookup and post creation. The optional browser runner uses the administrator's X session instead of the API.
* Data sent: post text, article URL, media, and the OAuth access token.
* When: when a post is shared to X or a connection test is run.
* Terms: https://x.com/en/tos
* Privacy: https://x.com/en/privacy

= Meta / Facebook =

* Service: Meta Graph API for OAuth, Page lookup and Page posts.
* Data sent: post message, article URL, featured image, Facebook Page ID, and the Page access token.
* When: when a post is shared to a Facebook Page, when the account is connected, or when a connection test is run.
* Terms: https://www.facebook.com/legal/terms
* Privacy: https://www.facebook.com/privacy/policy

= Instagram =

* Service: Instagram Graph API for media containers and publishing.
* Data sent: image URL, caption, Instagram user ID, and the access token.
* When: when a post is shared to Instagram or a connection test is run.
* Terms: https://help.instagram.com/581066165581870
* Privacy: https://privacycenter.instagram.com/policy

= Threads =

* Service: Threads API for publishing text and image posts.
* Data sent: post text, article URL, image, Threads user ID, and the access token.
* When: when a post is shared to Threads or a connection test is run.
* Terms: https://help.instagram.com/769983657850450
* Privacy: https://privacycenter.instagram.com/policy

= Medium =

* Service: Medium API for publishing posts. The optional Medium import runner uses Medium's import page and a signed article URL served by this plugin.
* Data sent: post title, HTML content, canonical URL, and the Medium integration token. For the optional runner, Medium's import service fetches the signed article page from your site.
* When: when a post is shared to Medium or a connection test is run.
* Terms: https://policy.medium.com/medium-terms-of-service-9db0094a1e0f
* Privacy: https://policy.medium.com/medium-privacy-policy-f03bf92035c9

= Translation providers (optional) =

If automatic translation is enabled, the plugin sends the post title and/or content to the provider selected by the administrator. The API key is sent as authentication. Translation is only requested when a share, test, or manual translation is triggered. The plugin only contacts the provider explicitly selected by the administrator; it does not automatically fall back to another provider.

* Google Gemini: https://ai.google.dev/gemini-api/terms and https://policies.google.com/privacy
* DeepL: https://www.deepl.com/pro-license and https://www.deepl.com/privacy
* MyMemory (Translated): https://mymemory.translated.net/terms-and-conditions and https://translated.com/confidentiality
* Z.ai / Zhipu GLM: https://docs.z.ai/legal-agreement/terms-of-use and https://docs.z.ai/legal-agreement/privacy-policy
* OpenCode ZEN: https://opencode.ai/legal/terms-of-service and https://opencode.ai/legal/privacy-policy
* OpenAI-compatible endpoint: the endpoint configured by the administrator (for example LM Studio, llama.cpp or mlx_lm). The plugin does not provide a default endpoint; the administrator supplies its URL and is responsible for its terms of service and privacy policy. Data is sent only to that endpoint.

= Data storage =

OAuth tokens and plugin settings are stored in the WordPress database (`wp_options`). Per-post share status is stored in `wp_postmeta`. Translation cache entries are stored in the WordPress database. Generated Instagram JPEGs are stored in the WordPress uploads directory (`wp-content/uploads/pk-socialsharing-instagram/`). The plugin does not store credentials or user data in the plugin folder.

== Installation ==

1. Upload the `pk-socialsharing` folder to `/wp-content/plugins/`.
2. Activate the plugin through the "Plugins" screen in WordPress.
3. Open "WP PK SocialSharing" in the WordPress admin menu.
4. Configure the networks you want to use and connect your accounts.
5. Publish or schedule a post. If the network is enabled, the plugin shares it automatically.

== Support ==

If WP PK SocialSharing is useful to you, support the project on <a href="https://ko-fi.com/pouark" target="_blank" rel="noopener noreferrer">Ko-fi</a>.

== Frequently asked questions ==

= Does the plugin require paid API access? =

Some networks require a developer app, API credentials, or paid API credits. LinkedIn, X and Meta apply their own access rules and limits. The plugin does not sell API access.

= Where are my credentials stored? =

OAuth tokens and settings are stored in the WordPress database. They are not written to the plugin folder.

= Does the plugin track users? =

No. The plugin does not load analytics or tracking scripts. It contacts a social network or translation provider only when the administrator configures it and triggers an action.

= Do I need the browser runners? =

No. The X and Medium browser runners are optional. The plugin can publish through the official APIs without them.

== Changelog ==

= 2026.12.18 =
* Renamed the plugin folder and main file to `pk-socialsharing` (`pk-socialsharing/pk-socialsharing.php`) to match the WordPress plugin slug.

= 2026.12.17 =
* Hardened the admin UI against partial deployments: CSS/JS handles are cache-busted with their file mtime, missing assets are reported in admin and a critical inline CSS fallback keeps network icons readable.
* Centralized the menu title and slug (`WP PK SocialSharing` / `pk-socialsharing`) in class constants.
* Restored the Instagram generated-image upload directory to `pk-socialsharing-instagram`.

= 2026.12.16 =
* Restored the plugin menu and page name to "WP PK SocialSharing" with the legacy `pk-socialsharing` slug.
* Restored the missing admin CSS and JS assets in the deployed plugin, fixing oversized social-network icons and the unreadable settings page.
* Added a redirect from the former `mondary-social-publisher` page URL to `pk-socialsharing`.

= 2026.12.15 =
* LinkedIn: convert WebP images (including animated WebP) to JPEG before upload, as already done for GIFs, preventing LinkedIn image processing failures (#50570).

= 2026.12.14 =
* Renamed the plugin to Mondary Social Publisher and updated the public slug.
* Translation now uses only the provider selected by the administrator; removed the automatic MyMemory fallback and documented the opt-in behavior.
* Updated the external services documentation.

= 2026.11.11 =
* First WordPress.org resubmission: English readme and external services documentation.
* Moved inline admin CSS and JavaScript to enqueued assets.
* Removed the development-only plugin sync endpoint from the public package.
* Removed the macOS-only Apple FoundationModels provider from the public package (forbidden proc_open helper).
* Replaced unlink()/parse_url() calls with WordPress equivalents and escaped the X runner label.
* Fixed the WordPress.org contributor name.
* Updated "Tested up to" to WordPress 7.1.

= 2026.11.06 =
* Added the Ko-fi support link in the settings and readme.

= 2026.11.05 =
* LinkedIn: atomic per-post lock and idempotency key to prevent duplicate shares.

= 2026.10.30 =
* LinkedIn: per-post custom share image.

== Upgrade notice ==

= 2026.11.17 =
This release renames the plugin to Mondary Social Publisher and removes the automatic translation fallback. No data migration is required.
