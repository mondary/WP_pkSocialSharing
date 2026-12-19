# Code WordPress

Ce dossier contient uniquement le code déployé dans `wp-content/` sur `mondary.design`.
Rien ici ne tourne sur le Mac : les runners, le bot mail et le traducteur sont dans
[`../tools/`](../tools/README.md).

## Contenu

| Dossier / fichier | Type | Cible serveur |
|---|---|---|
| `pk-socialsharing/` | Plugin WordPress **WP PK SocialSharing** | `wp-content/plugins/pk-socialsharing/` |
| `pk-punchline-sharing/` | Plugin WordPress **PK Punchline Sharing** | `wp-content/plugins/pk-punchline-sharing/` |
| `mu-plugins/pk-token-alerts.php` | Mu-plugin **PK Social Token Alerts** | `wp-content/mu-plugins/pk-token-alerts.php` |

### Plugin ou mu-plugin ?

- **Plugin** : dossier dans `wp-content/plugins/`, activé/désactivé depuis `Extensions`,
  peut créer des menus, des réglages et des routes REST. Un plugin = un dossier = un
  fichier principal du même nom (`pk-socialsharing/pk-socialsharing.php`).
- **Mu-plugin** : fichier PHP posé directement dans `wp-content/mu-plugins/`. WordPress
  le charge automatiquement, il n’apparaît pas dans `Extensions` et ne se désactive pas
  depuis l’admin. Réservé au socle commun (ici, les alertes d’expiration de tokens).

## Rôle des plugins

- `pk-socialsharing/` : publie les articles WordPress sur LinkedIn, X, Facebook,
  Instagram, Threads et Medium, et expose la file REST `pksocialsharing/v1`.
- `pk-punchline-sharing/` : gère les punchlines quotidiennes, le calendrier admin, les
  threads X et la file REST `pkpunchline/v1`.
- `mu-plugins/pk-token-alerts.php` : envoie un e-mail quand un token social expire ou est
  refusé.

## Déployer

La correspondance complète source → cible est dans [`../../DEPLOYMENTS.md`](../../DEPLOYMENTS.md).
Après un déploiement FTP, lancer :

```bash
set -a; . /chemin/vers/wp-ftp.env; set +a
bash src/tools/verify-social-deploy.sh
```

Le script vérifie la syntaxe PHP, les invariants de nom/slug du plugin social, la
présence des assets et les empreintes FTP du plugin et du mu-plugin.
