# Déploiements

Ce dépôt regroupe deux types de code : ce qui va dans WordPress (`src/wordpress/`) et les outils qui tournent en dehors (`src/tools/`).

## WordPress

| Source dans le dépôt | Nature | Cible serveur | Remarque |
|---|---|---|---|
| `src/wordpress/plugins/pk-socialsharing/` | Plugin WordPress | `/wp-content/plugins/pk-socialsharing/` | Menu `WP PK SocialSharing`, slug `pk-socialsharing` |
| `src/wordpress/plugins/pk-punchline-sharing/` | Plugin WordPress | `/wp-content/plugins/pk-punchline-sharing/` | Menu `WP PK Punchline`, slug `pk-punchline` |
| `src/wordpress/mu-plugins/pk-token-alerts.php` | Mu-plugin WordPress | `/wp-content/mu-plugins/pk-token-alerts.php` | Chargé automatiquement, sans activation dans Extensions |

Un **plugin** se déploie dans `wp-content/plugins/`, s’active et se désactive depuis `Extensions`, et peut avoir un menu et des réglages.
Un **mu-plugin** est un fichier PHP posé dans `wp-content/mu-plugins/` : WordPress le charge automatiquement, il n’apparaît pas dans `Extensions`. Il est réservé au socle commun (ici les alertes de tokens).

## Outils hors WordPress

| Source dans le dépôt | Cible d’exécution | Déploiement |
|---|---|---|
| `src/tools/runner/` | Mac local (launchd) ou Linux | `~/Library/LaunchAgents/` + `~/.config/pk-*-runner.json` ; voir `src/tools/runner/README.md` |
| `src/tools/punchline-bot/` | Serveur `pkcli` | `scp -r` vers `~/PKbots/punchline` ; service `mailbot-punchline` |
| `src/tools/translator/` | Mac local | Binaire/helper local uniquement, rien à déployer sur WordPress |

## Vérification et publication

- Après un déploiement WordPress : lancer `src/tools/verify-social-deploy.sh` (avec `WP_FTP_*` exportés) pour contrôler les empreintes FTP, les assets et le mu-plugin.
- `release/` contient uniquement la dernière archive publiable ; elle n’est pas déployée automatiquement.
- `store/` contient les éléments de présentation du store, gérés manuellement.
