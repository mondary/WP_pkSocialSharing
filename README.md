# PK Social Auto Publisher

<img src="ICON.png" alt="PK Social Auto Publisher icon" width="96">

[🇫🇷 FR](README.md) · [🇬🇧 EN](README_en.md)

Version **2026.12.53** · [Soutenir le projet sur Ko-fi](https://ko-fi.com/pouark)

✨ Plugin WordPress pour publier automatiquement ou manuellement les articles sur LinkedIn, X, Facebook, Instagram, Threads et Medium.

Le dépôt contient aussi le plugin **PK Punchline Sharing** (punchline quotidienne programmée par mail, publiée sur LinkedIn et X) — voir [PK Punchline Sharing](#-pk-punchline-sharing).

## ✅ Fonctionnalités

- Publication automatique lors du passage d’un article en `publish`.
- Partage manuel depuis l’admin pour tester ou relancer un réseau précis.
- Réseaux pris en charge : LinkedIn, X, Facebook, Instagram, Threads et Medium.
- Tableau de bord avec les articles planifiés/publiés, les statuts de partage et les liens des posts sociaux.
- Colonne “Partages” dans la liste des articles WordPress avec icônes réseau grisées ou actives.
- Image mise en avant utilisée pour Facebook et Instagram quand le réseau le permet.
- Retry WP-Cron toutes les 5 minutes pour les partages en attente.
- Fallback WP-CLI pour relancer les publications sans dépendre de WP-Cron.
- Configuration Meta centralisée : connexion OAuth, token longue durée, détection Page Facebook et compte Instagram.
- Publication X via API, ou fallback navigateur si les crédits API sont insuffisants.
- Runner navigateur X : queue REST + token + plafond quotidien, automatisable via un cron `launchd` sur ta machine (zéro crédit API, fingerprint humain). Publie via **ego-browser (EgoLite)** dans un espace de navigation isolé qui hérite de ta session X, sans perturber ton navigateur principal. Voir [`src/tools/runner/`](src/tools/runner/README.md).
- Runner navigateur Medium : importe l'URL de l'article via `medium.com/p/import`, sans dépendre de l'API Medium retirée. Mode daemon qui poll la queue toutes les 30 secondes — un clic sur **Publier maintenant** dans WordPress déclenche l'import et la publication Medium sans rien relancer. Réutilise ego-browser et la queue REST du plugin. Le runner importe une page traduite (titre + corps HTML) dans la langue choisie, anglais par défaut, avec cache par article. Voir [`src/tools/runner/`](src/tools/runner/README.md).
- Contrôleur macOS dans la menubar : clic gauche 🟢/🔴 pour activer ou arrêter tous les runners, clic droit pour les logs.
- Bot e-mail séparé pour programmer les punchlines reçues par mail : voir [`src/tools/punchline-bot/`](src/tools/punchline-bot/README.md).

## 🧠 Utilisation

1. Installer et activer le plugin WordPress.
2. Aller dans `WP Admin > WP PK SocialSharing`.
3. Configurer les réseaux nécessaires dans leurs onglets.
4. Publier ou programmer un article WordPress.
5. Vérifier le statut dans le dashboard ou dans la colonne “Partages” de la liste des articles.

Le partage automatique se déclenche au moment où l’article passe en statut `publish`. Les articles déjà publiés peuvent être partagés depuis les blocs de test ou relancés via WP-CLI.

## ⚙️ Réglages

- `Dashboard` : vue synthétique des articles planifiés/publiés et de l’état par réseau.
- `Jour` : suivi des publications du jour.
- `LinkedIn` : OAuth LinkedIn, Author URN profil ou organisation, visibilité, format du message.
- `X (Twitter)` : clés API, mode automatique si les crédits API sont disponibles, mode manuel via navigateur sinon, ou runner navigateur externe (token + plafond quotidien) pour une automatisation sans crédit.
- `Facebook` : Page ID, Page Access Token, publication sur Page avec image mise en avant si disponible.
- `Instagram` : IG User ID, Access Token, publication via Instagram Graph API.
- `Threads` : Threads User ID, Access Token, publication via API Threads.
- `Medium` : Integration token historique, ou runner navigateur qui importe l'URL de l'article sans API.
- `Meta` : App ID, App Secret et connexion OAuth pour obtenir un token longue durée et remplir Facebook/Instagram proprement.
- `Types de contenu` : choix des post types autorisés pour la publication automatique.

## 🧾 Commandes

Relancer les partages en attente :

```bash
wp pksocialsharing retry --network=x --limit=20
```

Exemples :

```bash
wp pksocialsharing retry --network=facebook --limit=10
wp pksocialsharing retry --network=instagram --limit=10
wp pksocialsharing retry --limit=50
```

Route REST de synchronisation utilisée par le workflow local quand le plugin est déjà installé :

```text
/wp-json/pksocialsharing/v1/sync-plugin
```

## 💡 PK Punchline Sharing

Ce dépôt contient un second plugin WordPress autonome : **PK Punchline Sharing**
(`src/wordpress/plugins/pk-punchline-sharing/`). Il programme une punchline par jour reçue par mail
(`punchline@pouark.com`) et la publie sur LinkedIn (FR) et X (EN, thread
automatique), avec image, calendrier admin (glisser-déposer, duplication,
dry-run), sauvegardes quotidiennes et section publique `/reflexions/`.

- Documentation plugin (fonctionnalités, API REST `pkpunchline/v1`, réglages,
  calendrier, Réflexions, réversibilité) : [`src/wordpress/plugins/pk-punchline-sharing/readme.txt`](src/wordpress/plugins/pk-punchline-sharing/readme.txt).
- Mailbot PKCLI (installation, formats de mail, modification, relances, dépannage) :
  [`src/tools/punchline-bot/README.md`](src/tools/punchline-bot/README.md).
- Procédure agent complète (exploitation, incident 422 « Aucun créneau libre »,
  remise en file des jobs, déploiement FTP, bump de version) :
  `.agent/skills/pk/pkwp-punchline-sharing/SKILL.md`.
- Publication X : mode **runner navigateur** (`x_browser_enabled`, token
  `x_browser_runner_token`) via `ego-browser`, sans crédits API. La file REST
  `pkpunchline/v1/x-browser/{next,progress,done,release,status}` est consommée
  par `src/tools/runner/pk-punchline-x-runner.js` (config
  `~/.config/pk-punchline-x-runner.json`, launchd `com.pk.punchline-x-runner`),
  qui publie threads et images avec reprise sans doublon. L’API X historique
  reste disponible si le mode navigateur est désactivé.
- Planification : `days_ahead` (365 jours par défaut, réglable jusqu’à 3650 par
  `POST /wp-json/pkpunchline/v1/settings`, ou champ « Jours d’avance » dans
  Réglages → Planification). Une date explicite (`DATE:` dans le mail ou `date`
  REST) reste acceptée au-delà de cette fenêtre.
- Changelog des deux plugins : [CHANGELOG.md](CHANGELOG.md).

## 📦 Build & Package

Il n’y a pas de build JavaScript ou CSS obligatoire.

Arborescence de `src/` :

```text
src/
├── wordpress/                     # tout ce qui va dans wp-content/
│   ├── plugins/                   # plugins activables dans Extensions
│   │   ├── pk-socialsharing/      # WP PK SocialSharing
│   │   └── pk-punchline-sharing/  # PK Punchline Sharing
│   └── mu-plugins/                # chargés automatiquement par WordPress
│       └── pk-token-alerts.php
└── tools/                         # runners macOS/Linux, bot mail, traducteur
```

Le code du plugin PK Social Auto Publisher est dans `src/wordpress/plugins/pk-socialsharing/` et se déploie dans `wp-content/plugins/pk-socialsharing/`. Il est affiché dans WordPress sous `WP PK SocialSharing` (slug `pk-socialsharing`) ; le nom public prévu pour WordPress.org reste `PK Social Auto Publisher`. Le second plugin, PK Punchline Sharing, vit dans `src/wordpress/plugins/pk-punchline-sharing/`. Le tableau source → cible est dans [`DEPLOYMENTS.md`](DEPLOYMENTS.md).

Le dossier `release/` contient uniquement la dernière archive publiable (`pk-punchline-sharing-v<VERSION>.zip`) ; les archives intermédiaires ne doivent pas y être accumulées. Les builds temporaires vont dans `build/releases/`, ignoré par Git.

Pour générer un zip de première soumission WordPress.org :

```bash
bash <(awk '/^```bash run$/{f=1;next}/^```$/{if(f){exit}}f' .agent/-pkwpsyncstore/SKILL.md) \
  --local-dir /Users/clm/Documents/GitHub/PROJECTS/WP/WP_PKSocialSharing/src/wordpress/plugins/pk-socialsharing \
  --zip --zip-slug pk-social-auto-publisher
```

Statut WordPress.org :

- Ancien slug : `pk-socialsharing` (soumission rejetée le 2026-11-10 après 90 jours d’inactivité).
- Nouveau nom public : `PK Social Auto Publisher`.
- Nouveau slug demandé : `pk-social-auto-publisher`.
- Version à resoumettre : `2026.12.14`.
- Scan automatique WordPress.org : `Pass`.
- Statut : rejetée pour inactivité ; courriel d’évaluation du 2026-06-18 retrouvé et points corrigés.
- Prochaine étape : upload du zip et réponse au fil d’évaluation pour réserver le slug.

## 🧪 Installation

Installation manuelle :

1. Copier `src/wordpress/plugins/pk-socialsharing/` dans `wp-content/plugins/pk-socialsharing/`.
2. Activer `WP PK SocialSharing` depuis `Extensions`.
3. Ouvrir `WP Admin > WP PK SocialSharing`.
4. Configurer les réseaux souhaités.

Mise à jour live :

- Le dépôt contient un workflow de synchronisation REST pour pousser les fichiers du plugin sans générer de zip.
- Après un déploiement FTP, lancer `src/tools/verify-social-deploy.sh` (avec `WP_FTP_*` exportés) : il vérifie la syntaxe, le nom/slug `WP PK SocialSharing` / `pk-socialsharing`, la présence des assets et la concordance des empreintes FTP avec le mu-plugin `pk-token-alerts.php`.
- Après une mise à jour, vérifier la version affichée dans WordPress et tester un partage manuel sur le réseau modifié.

## 🧾 Changelog

Historique complet : [CHANGELOG.md](CHANGELOG.md).
 
- `2026.10.30` : LinkedIn — image de partage personnalisable par article (`_pkliap_linkedin_image`).
- `2026.10.29` : LinkedIn — conversion des GIF en JPEG avant upload (grand visuel conservé).
- `2026.10.28` : X — traduction avec budget de caractères (280, sans troncature) ; LinkedIn — plus de ligne vide avant l'URL.
- `2026.10.27` : LinkedIn — choix carte cliquable / grande image et presets de disposition du texte.
- `2026.10.26` : LinkedIn — carte ARTICLE avec vignette explicite via `/rest/posts` (Open Graph plus scrapé par l'API).
- `2026.10.25` : LinkedIn — lien en fin de post, texte complet et carte Open Graph cliquable.
- `2026.10.24` : Medium — le runner navigateur importe une page traduite (titre + corps HTML) dans la langue choisie, anglais par défaut, avec cache par article.
- `2026.10.01` : évite les balises Open Graph/Twitter dupliquées lorsque PK SEO Head est actif.
- `2026.09.01` : endpoint REST `POST /shares/purge-ghosts` — détecte et purge les partages enregistrés avant la publication de l'article (articles reprogrammés), nettoie les flags skip des runners X/Medium, et remet tout dans la file de retry.
- `2026.08.09` : ajoute un lien `Dry-run (ne publie pas)` pour chaque réseau afin de vérifier la configuration et le texte généré avant toute publication réelle.
- `2026.08.08` : efface l’erreur X historique après une publication réussie via le runner navigateur ; l’interface de langue indique désormais quand aucun provider n’est actif ou quand la langue source détectée empêche la traduction.
- `2026.08.07` : skip Medium — après 3 échecs consécutifs le runner retire l'article de la queue WP (récupérable via « Remettre dans la queue ») pour ne pas marteler Medium ; endpoint REST `POST /medium-browser/skip`.
- `2026.08.06` : runner Medium — confirmation de publication adaptée à la nouvelle page `/submission` de Medium, retrait du contournement « bouton Import » (inutile).
- `2026.08.05` : endpoint REST read-only `pksocialsharing/v1/shares?limit=N` (statuts de partage par article, auth application password).
- `2026.08.04` : correction de l'échappement de la regex d'URL dans le script ego-browser généré.
- `2026.08.03` : runner Medium — pré-chauffage du cache de l'article avant import (PowerBoost servait les pages froides trop lentement au crawler Medium), frappe clavier réelle pour la nouvelle UI d'import, backoff après échec ; WP-Cron ne journalise plus de faux succès Medium.
- `1.3.12` : contrôleur macOS, contrôles de queue Medium équivalents à X.
- `1.3.11` : runner X, confirmation explicite obligatoire avant marquage publié et réinitialisation du compteur quotidien.
- `1.3.10` : vue de queue X macOS défilante, titres décodés et claims expirés corrigés.
- `1.3.9` : contrôleur macOS, consultation et purge confirmée de la queue X.
- `1.3.8` : bouton X adapté au runner navigateur, qui remet l'article dans la queue au lieu de forcer l'API X.
- `1.3.7` : runner Medium transformé en daemon — poll automatique toutes les 30 s, un clic sur « Publier maintenant » dans WordPress suffit.
- `1.3.6` : bouton « Publier maintenant » Medium adapté au runner — remet l'article dans la queue au lieu de tenter l'API retirée.
- `1.3.5` : restauration de la section Publication Medium (statut + traduction) — seul le bloc API obsolète (integration token) reste supprimé.
- `1.3.4` : onglet Medium nettoyé — seuls le runner navigateur et le tableau de test restent, l'API obsolète et ses champs sont retirés de l'UI.
- `1.3.3` : statut Medium reflète le runner navigateur (Auto au lieu de Off), section API marquée obsolète, URL du post Medium stockée après publication.
- `1.3.2` : ajout du runner navigateur Medium via `medium.com/p/import`, avec queue REST authentifiée et plafond quotidien.
- `1.3.1` : horodatage du test stocké dans une option dédiée pour éviter qu’une sauvegarde concurrente restaure une ancienne heure.
- `1.3.0` : l’état de traduction affiche la date et l’heure précises du dernier test réussi.
- `1.2.9` : l’état de traduction affiche `Dernier test réussi` sans timestamp persistant ambigu.
- `1.2.8` : l’état de traduction n’affiche plus une ancienne erreur après un test réussi.
- `1.2.7` : version déployable du correctif traduction ; modèle OpenCode par défaut `big-pickle`, fallback automatique vers les autres modèles autorisés si OpenCode renvoie `Model is disabled`, et diagnostics API améliorés.
- `1.2.6` : admin bar — texte `PK SocialSharing` remplacé par une icône dashicons.
- `1.2.5` : correctif endpoint OpenCode ZEN par défaut (`https://opencode.ai/zen/v1`) quand vide en base ; UI OpenCode ZEN simplifiée (clé + bouton rafraîchir modèles + dropdown).
- `1.2.4` : correctif critique — le prompt de traduction ne fuit plus dans les tweets (`system_instruction` pour Gemini) ; séparation propre prompt système / contenu utilisateur pour tous les LLM ; détection anti-fuite (rejet si la traduction contient des mots-clés du prompt) ; prompt simplifié en anglais.
- `1.2.3` : retry auto (3× backoff exponentiel) sur erreurs transitoires Gemini/ZEN (HTTP 429/500/502/503/504) ; provider OpenCode renommé OpenCode ZEN ; bouton « Rafraîchir les modèles » + suggestions de modèles gratuits ZEN ; runner X : ajout User-Agent navigateur (fix 403 WAF) + timeout `wpCall` 60 s.
- `1.2.2` : correctif onglet X — les URL `x.com/intent` sont générées uniquement au clic pour éviter les appels traduction en masse à l’affichage du tableau de test.
- `1.2.1` : correctif MyMemory (paramètre `email` optionnel, ne plus envoyer de `de` vide) ; dropdown des modèles Gemini récupérés via ListModels API + bouton Rafraîchir ; défaut Gemini `gemini-2.0-flash` (`gemini-1.5-flash` déprécié).
- `1.2.0` : traduction automatique par réseau — chaque onglet réseau choisit sa langue cible ; providers DeepL, MyMemory, Gemini, ZAI/GLM, OpenCode, OpenAI-compat local (LM Studio/mlx_lm/llama.cpp) et Apple FoundationModels natif macOS 26+ ; cache par hash de contenu.
- `1.1.9` : runner navigateur X — queue REST authentifiée par token + plafond quotidien, automatisable via un cron `launchd` sur ton Mac (zéro crédit API).
- `1.1.8` : partage X via navigateur sans doublon d’URL quand l’article est déjà inclus dans le texte.
- `1.1.7` : partage X via navigateur avec URL de l’article dans l’intent pour restaurer l’unfurl Open Graph.
- `1.1.6` : renommage du menu admin en `WP PK SocialSharing`.
- `1.1.5` : fallback Open Graph front-end pour restaurer les aperçus LinkedIn sur les articles autorisés.
- `1.1.4` : correctif du bloc Test X dans l’admin pour restaurer la liste des articles publiés.
- `1.1.3` : ajout de la licence GPL dans le header principal pour la validation WordPress.org.
- `1.1.2` : renommage public en `PK SocialSharing` pour respecter les règles WordPress.org.
- `1.1.1` : renommage documentation/plugin autour du nom SocialSharing, README FR/EN, guide Meta clarifié.
- `1.1.0` : connexion Meta OAuth longue durée, détection automatique Facebook/Instagram, dashboard et colonne de statuts.
- `0.91` : conversion d’un token Graph Explorer court en token longue durée.
- `0.90` : barre admin simplifiée avec libellé texte et badge.
- `0.80` : colonne “Partages” dans la liste des articles.
- `0.78` : Facebook publie l’image mise en avant via l’endpoint photos.
- `0.74` : ajout Medium, retry WP-Cron et commande WP-CLI.
- `0.73` : publication immédiate Facebook, Instagram et Threads.

## 🔗 Liens

- Soutenir le projet : [Ko-fi](https://ko-fi.com/pouark)

- EN README : [README_en.md](README_en.md)
- Runner navigateur X/Medium (ego-browser) : [src/tools/runner/README.md](src/tools/runner/README.md)
- Helper Apple FoundationModels (traduction) : [src/tools/translator/apple-translator/README.md](src/tools/translator/apple-translator/README.md)
- Plugin source : [src/wordpress/plugins/pk-socialsharing](src/wordpress/plugins/pk-socialsharing)
