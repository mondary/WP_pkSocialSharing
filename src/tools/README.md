# Outils hors WordPress

Ce dossier regroupe les outils qui **ne sont pas déployés comme plugins WordPress**.
Ils pilotent le site ou publient à côté de WordPress. Le code déployé dans
`wp-content/` est dans [`../wordpress/`](../wordpress/README.md).

## Contenu

| Dossier / fichier | Où ça tourne | Rôle |
|---|---|---|
| `runner/` | Mac (launchd) ou Linux (systemd) | Runners navigateur Ego pour X, Punchline X, Medium, plus les scripts de stats, followers, backfill et la menubar macOS. |
| `punchline-bot/` | Serveur `pkcli` (systemd) | Bot mail qui lit `punchline@pouark.com`, appelle les routes REST `pkpunchline/v1` et envoie les réponses/notifications. |
| `translator/` | Mac local | Helper Swift `apple-translator` (Apple FoundationModels) utilisé par le plugin social pour traduire les titres/extraits. |
| `verify-social-deploy.sh` | Mac local | Vérifie après déploiement FTP que le plugin social et le mu-plugin sur le serveur correspondent aux sources. |

## Comment les pièces s’articulent

- **WordPress** garde l’état, les files et les réglages (plugins dans
  `../wordpress/`, base de données, cron WordPress).
- **Les runners** interrogent les routes REST WordPress avec un token, publient via
  `ego-browser` (session réelle, sans crédits API) puis marquent le post comme publié.
  Configs dans `~/.config/pk-*-runner.json`, logs dans `~/.local/log/`, contrôle avec
  `runner/runnerctl.sh`.
- **Le bot mail** tourne sur `pkcli`, lit la boîte IMAP et appelle WordPress pour créer,
  modifier ou relancer une punchline ; il relève aussi les notifications de succès ou
  d’échec.
- **Le traducteur** est un binaire local appelé par le plugin social ; son chemin est
  renseigné dans les réglages WordPress, rien n’est envoyé sur un serveur.

## Déployer / installer

| Outil | Destination |
|---|---|
| Runner | Copier `runner/` ou installer les services avec `runner/runnerctl.sh` ; voir `runner/README.md`. |
| Bot mail | `scp -r src/tools/punchline-bot pkcli:~/PKbots/punchline` ; service `mailbot-punchline.service` ; voir `punchline-bot/README.md`. |
| Traducteur | Compiler localement avec `translator/apple-translator/build.sh` ; configurer le chemin dans WP Admin. |

Le dépôt est la source de vérité : ne pas modifier directement les copies sur `pkcli`
ou les configurations launchd sans mettre à jour ce dossier.
