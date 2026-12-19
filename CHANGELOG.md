# Changelog

## [2026.12.55] - 2026-12-19

### Added
- Mémos `src/wordpress/README.md` et `src/tools/README.md` : rôle des dossiers, différence plugin/mu-plugin, cibles de déploiement et enchaînement WordPress ↔ runners/bot mail/traducteur.

## [2026.12.54] - 2026-12-19

### Changed
- Les plugins WordPress sont rangés directement sous `src/wordpress/`, à côté de `mu-plugins/` : `src/wordpress/pk-socialsharing/` et `src/wordpress/pk-punchline-sharing/`. Le sous-dossier `plugins/` est supprimé.

## [2026.12.53] - 2026-12-19

### Changed
- Architecture `src/` clarifiée : `src/wordpress/plugins/pk-socialsharing`, `src/wordpress/plugins/pk-punchline-sharing`, `src/wordpress/mu-plugins/pk-token-alerts.php`, `src/tools/`. Le plugin social est renommé localement et déployé dans `wp-content/plugins/pk-socialsharing/` (fichier principal `pk-socialsharing.php`, version 2026.12.18).
- Ajout de `DEPLOYMENTS.md` avec la correspondance source → cible → méthode pour WordPress, les runners, le bot mail et le traducteur.

## [2026.12.52] - 2026-12-19

### Changed
- `release/` restauré avec uniquement la dernière archive publiable : `pk-punchline-sharing-v2026.12.35.zip`, reconstruite depuis les sources 2026.12.35. Règle de nettoyage documentée dans les README.

## [2026.12.51] - 2026-12-19

### Changed
- Réorganisation de `src/` : `plugins/wp-pk-socialsharing`, `plugins/wp-pk-punchline-sharing`, `mu-plugins/`, `tools/`. Suppression du dossier `release/` et de ses archives obsolètes. Documentation et script de vérification mis à jour.

## [2026.12.50] - 2026-12-19

### Fixed
- WP PK SocialSharing 2026.12.17 : noms et slug centralisés, cache-busting des assets par mtime, avertissement admin si un asset manque et CSS critique inline pour garder les icônes lisibles même en cas de déploiement partiel.
- Nettoyage : suppression des anciens fichiers `.bak`, du `error_log` et du script obsolète `pk-social-backfill.php` sur le serveur, consolidation du mu-plugin `pk-token-alerts` (2026.12.24, invalidation OPcache) sous son nom canonique et mise à jour du lien de reconnexion vers `WP PK SocialSharing`.

## [2026.12.49] - 2026-12-19

### Fixed
- WP PK SocialSharing 2026.12.16 : restauration du menu et de la page `WP PK SocialSharing` (slug `pk-socialsharing`) à la place de « Mondary Social Publisher », avec redirection de l’ancienne URL et déploiement des assets admin manquants (icônes réseaux redevenues lisibles).

## [2026.12.48] - 2026-12-19

### Fixed
- Mondary Social Publisher 2026.12.15 (`upload_featured_image`) : les images WebP, y compris animées, sont converties en JPEG avant upload comme les GIF, évitant l’échec « LinkedIn a reçu l’image mais son traitement a échoué » (#50570).
- Runner Medium (`pk-medium-runner.js`) : détection de la limite Medium « maximum number of stories » sans retirer les posts de la file (release + pause), et file remise en état pour #50737 et le backlog Medium.

## [2026.12.47] - 2026-12-17

### Added
- E-mail de feedback positif pour les punchlines (`PK Punchline Sharing 2026.12.35` + mailbot) : quand un réseau LinkedIn/X précédemment signalé en échec est finalement publié (rattrapage cron/API ou runner navigateur X), un e-mail « Publication rétablie » est envoyé dans le fil du mail d’origine avec le lien du post et les éventuels réseaux toujours en échec.

## [2026.12.46] - 2026-12-17

### Fixed
- Runners X et Medium (`pk-x-runner.js`, `pk-punchline-x-runner.js`, `pk-medium-runner.js`, `medium-publish-drafts.js`) : après mise à jour Ego Lite, la page `p1` par défaut (`PK Web Memory` / `chrome://newtab`) n’est plus pilotable via CDP (`Not allowed`). Les runners créent désormais un espace et une nouvelle Page dédiés (`createTaskSpace` + `task.newPage()`), avec fermeture propre (`task.finish`).
- Runner Punchline X : recherche de l’ID du tweet publié avec rechargement périodique de la page (le tweet n’apparaissait pas toujours dans les 30 s), permettant de reprendre un thread interrompu sans doublon.

## [2026.12.45] - 2026-12-16

### Fixed
- Runner Medium (`pk-medium-runner.js`) : limite **24 h glissante** de Medium suivie par horodatages locaux (`~/.local/run/medium-published-times.json`) au lieu du seul compteur calendaire WordPress. Le daemon attend le prochain créneau libéré (ex. 11:19) au lieu de retenter à minuit et de retirer les posts de la queue en « brouillon conservé ».

## [2026.12.44] - 2026-12-16

### Fixed
- PK Punchline Sharing 2026.12.34 : les liens `x.com` / `twitter.com` sont retirés du texte avant découpage et publication X (`PKP_X::strip_x_links`) aussi bien via l’API que via le runner navigateur, y compris dans les aperçus de thread.

## [2026.12.43] - 2026-12-16

### Added
- PK Punchline Sharing : publication X via **runner navigateur** `ego-browser` (zéro crédit API) — classe `PKP_X_Browser`, file REST `pkpunchline/v1/x-browser/{next,progress,done,release,status}` authentifiée par token, reprise des threads et pièce jointe sur le premier tweet, réglages `x_browser_enabled` / `x_browser_runner_token` (section « Runner navigateur » dans Réglages → Réseaux + génération de token), `x.mode = browser` et bloc `x_browser` dans `/status`.
- Runner local `src/tools/runner/pk-punchline-x-runner.js` (config `~/.config/pk-punchline-x-runner.json`, exemple fourni) et service launchd `com.pk.punchline-x-runner.plist` (vérification à H:05 de 9h à 20h, rattrapage au réveil), avec script `runnerctl.sh` et log dédié.

### Changed
- PK Punchline Sharing : en mode navigateur, le scheduler n’appelle plus l’API X payante et ne relance plus X automatiquement côté WordPress ; le runner réclame les punchlines `pending`/`error`, la relance manuelle `RELANCER <ID> X` préserve la progression d’un thread en cours et le bot répond « en attente de publication (runner navigateur) » pour un statut `pending`/`sending`.
- Plugin PK Punchline Sharing en version 2026.12.33 (changelog plugin inclus), dépôt en 2026.12.43.

## [2026.12.42] - 2026-12-15

### Changed
- Documentation : ajout d’une procédure agent complète (`pkwp-punchline-sharing` dans le hub) et mise à jour des README (architecture des deux plugins, mailbot, incident 422 « Aucun créneau libre », déploiement FTP, bump de version). Le `readme.txt` du plugin est complété (changelog 2026.12.24 → 2026.12.32, réglage `days_ahead` et date explicite documentés) ; version plugin 2026.12.32 (documentation seule, aucun changement fonctionnel).

## [2026.12.41] - 2026-12-15

### Changed
- PK Punchline Sharing : fenêtre de recherche automatique des créneaux portée de 60 à 365 jours par défaut (réglable jusqu’à 3650 dans Réglages → Planification ; dates explicites déjà autorisées au-delà).

## [2026.12.40] - 2026-12-15

### Added
- PK Punchline Sharing : lien « Calendrier éditorial » dans l’en-tête du calendrier des punchlines, avec lien retour « Calendrier punchlines » dans le calendrier éditorial classique.

## [2026.12.39] - 2026-12-15

### Added
- PK Punchline Sharing : miniature de l’image dans le tableau « Dernières publiées » (onglet par mois), cliquable vers l’édition.

## [2026.12.38] - 2026-12-15

### Changed
- PK Punchline Sharing : la page calendrier devient un triptyque en onglets — Calendrier, Prochaines punchlines (toutes affichées par défaut) et Dernières publiées (affichage par mois complet, 25 par page, navigation mois précédent/suivant et sélecteur de mois).

## [2026.12.37] - 2026-12-15

### Fixed
- Réflexions : suppression du canonical WordPress en double sur les pages uniques (balise dédiée conservée).

## [2026.12.36] - 2026-12-15

### Fixed
- Réflexions : balises SEO dédiées (description, canonical, Open Graph, Twitter, JSON-LD) sur l’archive et les pages uniques, sans modifier les métas du reste du site.

## [2026.12.35] - 2026-12-15

### Fixed
- Réflexions : détection de l’archive `/reflexions/` par son chemin pour appliquer description et URL canonique Slim SEO.

## [2026.12.34] - 2026-12-15

### Fixed
- Réflexions : purge du cache LiteSpeed lors de la synchronisation, de la suppression et des changements de réglages.

## [2026.12.33] - 2026-12-15

### Fixed
- Réflexions : métadonnées de l’archive `/reflexions/` (description et URL canonique) transmises à Slim SEO ; doublon de lien RSS retiré.

## [2026.12.32] - 2026-12-15

### Added
- PK Punchline Sharing : section publique « Réflexions » sur le site (`/reflexions/`), séparée des articles d’outils : archive, pages uniques, version EN repliable, image, liens LinkedIn/X, RSS et sitemap. Case « Publier dans Réflexions » par punchline, onglet Réglages → Réflexions avec activation, resynchronisation et purge complète (réversibilité sans débris).

## [2026.12.31] - 2026-12-15

### Changed
- PK Punchline Sharing : dans le calendrier, toute la tuile d’une punchline est cliquable (image, heure, fond) pour ouvrir son édition, tout en conservant le glisser-déposer et les liens des badges réseaux.

## [2026.12.30] - 2026-12-15

### Added
- PK Punchline Sharing : miniature de l’image dans les cartes du calendrier mensuel lorsqu’une punchline a une image.

## [2026.12.29] - 2026-12-15

### Added
- PK Punchline Sharing : paramètre REST `networks` sur `/ingest` pour programmer une punchline sur un réseau précis (`["x"]` désactive LinkedIn, `["linkedin"]` désactive X).

## [2026.12.28] - 2026-12-15

### Added
- PK Punchline Sharing + mailbot : feedback d’échec de publication dans le fil du mail d’origine, avec détail des erreurs LinkedIn/X et commandes de relance `RELANCER <ID> [LinkedIn|X]`. Le plugin expose `/notifications` et `/notifications/ack` et étend `/retry` à tous les réseaux en échec.
- LinkedIn : synchronisation automatique des tokens depuis les options dédiées de PK SocialSharing lorsque le token local expire, au lieu de rester bloqué sur une copie locale périmée.

## [2026.12.27] - 2026-12-15

### Fixed
- Mailbot PK Punchline : un mail de modification sans `ID` de punchline cible est désormais refusé avec une réponse explicite, au lieu de créer une nouvelle punchline.

### Changed
- Orchestration éditoriale : mise à jour de la punchline `#50576` (Toolpocalypse) via la route REST `/update` (sans passage par le mail) avec les corrections de ton « codage agentique » / « applications utilitaires » et le hashtag `#AgenticCoding`.

## [2026.12.26] - 2026-12-15

### Fixed
- PK Punchline Sharing : le découpage des threads X suit désormais les paragraphes et les phrases entières au lieu de couper au milieu d’une phrase ; l’aperçu admin et la publication utilisent le même algorithme.
- Mailbot PK Punchline : la réponse mail d’un thread X inclut le découpage proposé tweet par tweet (paragraphes entiers, phrases non coupées).

## [2026.12.25] - 2026-12-15

### Added
- PK Punchline Sharing : duplication d’une punchline en copie programmée au prochain créneau libre, avec choix des réseaux dans l’édition et bouton rapide « Dupliquer X » / « Dupliquer LinkedIn » dans « Dernières publiées » pour les réseaux encore non publiés. Un réseau non retenu passe au statut « Désactivé » et n’est jamais publié pour cette copie ; textes et image sont repris.

## [2026.12.24] - 2026-12-15

### Added
- PK Punchline Sharing : route REST `POST /update` pour modifier les textes FR/EN d’une punchline programmée existante en conservant sa date, son heure et son image.
- Mailbot PK Punchline : les mails de modification contenant `MODIFICATION … ID <n>` mettent à jour la punchline existante via `/update` au lieu de créer une nouvelle punchline sans image ; la réponse confirme « Punchline modifiée ».

## [2026.12.23] - 2026-12-15

### Added
- PK Punchline Sharing : glisser-déposer dans le calendrier pour déplacer une punchline programmée vers une autre date. Sur un jour déjà occupé par une autre punchline programmée, les deux échangent leur date. L’heure est conservée, le déplacement passe par un AJAX nonce protégé et les règles de créneau (date passée, jour occupé) sont vérifiées côté serveur.

## [2026.12.22] - 2026-12-14

### Fixed
- Mu-plugin `pk-token-alerts` : une erreur X « compte non connecté » déclenche
  aussi l’alerte e-mail, et la route `/status` expose la version déployée.

## [2026.12.21] - 2026-12-14

### Added
- Mu-plugin `pk-token-alerts` : alerte e-mail dédiée lorsqu’un token social
  expire ou est refusé, avec SMTP o2switch, throttle de 12 h par réseau et
  routes administrateur `/test`, `/config` et `/status`.
- Skill `pkwp-social-token-reconnect` : détection, alerte et reconnexion
  LinkedIn/X/Meta/Threads via EGO sur demande explicite.

### Fixed
- LinkedIn : reprise des 10 partages manquants après reconnexion du compte.

## [2026.12.20] - 2026-12-14

### Fixed
- Runner Medium : un brouillon dont la publication n’est pas confirmée est
  ajouté automatiquement à la file `medium-drafts-pending.json`, puis retiré de
  la queue. Le publieur pourra le reprendre plus tard sans réimport ni doublon.

## [2026.12.19] - 2026-12-11

### Added
- Runner Medium : outil `medium-publish-drafts.js` pour publier les brouillons
  Medium en attente dans la limite quotidienne, mettre à jour le statut
  WordPress et conserver la file locale des brouillons restants.

## [2026.12.18] - 2026-12-11

### Fixed
- Runner Medium : respect de la limite réelle de Medium (5 stories par 24 h
  sur ce compte) via une limite locale configurable (`daily_limit`, défaut 5),
  au lieu du plafond serveur de 25. Un brouillon dont la publication n’est pas
  confirmée n’est plus marqué comme partagé : il est conservé sur Medium et
  retiré de la queue pour éviter un doublon.

## [2026.12.17] - 2026-12-11

### Fixed
- Runner Medium : la modale de consentement (Ketch) qui recouvrait le champ
  d’import est refusée automatiquement, le champ est ciblé par son sélecteur
  dédié et la saisie est retentée une fois. Chaque exécution utilise aussi un
  espace EGO unique pour ne plus rester bloquée sur un espace rendu à
  l’utilisateur.

## [2026.12.16] - 2026-12-09

### Added
- Outil mailbot PK Punchline : réception IMAP des messages autorisés,
  programmation via l’API du plugin, gestion d’image jointe et réponse SMTP.

## [2026.12.15] - 2026-12-09

### Added
- Runners locaux : collecte des statistiques par publication, suivi quotidien
  des followers X/LinkedIn/Medium et rattrapage Instagram ciblé ; jobs launchd
  documentés, dont le maintien éveillé pendant les créneaux de publication.

## [2026.12.14] - 2026-12-09

### Changed
- Plugin social : renommage public en Mondary Social Publisher, retrait du
  fournisseur Apple non distribuable et du fallback de traduction implicite ;
  les assets admin sont désormais chargés depuis des fichiers dédiés.

## [2026.12.13] - 2026-12-08

### Changed
- PK Punchline Sharing : aperçus LinkedIn/X alignés après des zones image de même hauteur ; l’image locale est visible dans l’aperçu X, avec un statut explicite si elle n’est pas publiée.
- PK Punchline Sharing : affichage complet du thread X sans défilement interne ni cadre supplémentaire.

## [2026.12.12] - 2026-12-08

### Fixed
- PK Punchline Sharing : correction de la fermeture prématurée de la grille de l’éditeur ; les deux colonnes restent côte à côte.

## [2026.12.11] - 2026-12-08

### Fixed
- PK Punchline Sharing : réduction du breakpoint mobile afin de conserver FR et EN côte à côte dans l’admin.

## [2026.12.10] - 2026-12-08

### Fixed
- PK Punchline Sharing : maintien des colonnes LinkedIn et X côte à côte sur les écrans de bureau.

## [2026.12.9] - 2026-12-08

### Changed
- PK Punchline Sharing : éditeur réorganisé en deux colonnes FR/LinkedIn et EN/X, avec programmation et statuts regroupés en tête.

### Fixed
- PK Punchline Sharing : l’aperçu X ne présente plus une image locale comme publiée lorsque le média n’est pas confirmé sur X.

## [2026.12.8] - 2026-12-08

### Added
- PK Punchline Sharing : route REST authentifiée pour synchroniser dans le calendrier une publication X effectuée manuellement (texte anglais, URL et IDs du thread).

## [2026.12.7] - 2026-12-08

### Fixed
- PK Punchline Sharing : l’action « Traduire tout » enregistre une traduction anglaise intégrale ; la traduction automatique à la publication ne résume plus le texte pour le faire tenir dans un tweet.
- PK Punchline Sharing : statuts LinkedIn/X affichés près de la programmation et dans chaque case calendrier, avec liens directs vers les publications existantes.
- PK Punchline Sharing : une erreur X HTTP 402 « credits depleted » suspend les retries automatiques ; la relance redevient manuelle après résolution des crédits API.

## [2026.11.06] - 2026-11-05

### Changed
- Version synchronisée dans les READMEs et lien de soutien Ko-fi ajouté dans les réglages du plugin, le readme WordPress et les deux READMEs.

## [2026.11.05] - 2026-11-05

### Fixed
- LinkedIn : le partage n'était pas atomique. Le meta `_pkliap_shared_at` étant écrit après l'upload/API, le cron de retry pouvait repartir pendant l'appel et publier le même article 2 ou 3 fois. Ajout d'un verrou `_pkliap_linkedin_share_lock` (15 min) et d'une clé d'idempotence `X-Restli-Idempotency-Key` sur `/rest/posts`.

## [2026.10.36] - 2026-10-30

### Fixed
- Medium : suppression du canonical/og:url de la page traduite. Avec le canonical français, l'import Medium publiait l'article FR ; avec un canonical REST auto-référent, il créait un brouillon. Il importe désormais le titre/contenu anglais de la page.

## [2026.10.35] - 2026-10-30

### Fixed
- Medium : la page traduite déclarait le canonical français ; le service d'import Medium suivait ce canonical et publiait l'article original en français. Canonical/og:url désormais auto-référents sur la version traduite, et HTTP 503 si la traduction est absente (plus d'import FR silencieux).

## [2026.10.34] - 2026-10-27

### Fixed
- Instagram : conversion JPEG robuste pour les images >1440 px. GD direct avec qualité explicite, fallback Imagick, validation taille/MIME et régénération des fichiers vides (le JPEG 0 octet provoquait un HTTP 500 Meta).

## [2026.10.33] - 2026-10-26

### Added
- Gemini : modèle de secours `gemini-3.1-flash-lite` (quota séparé) quand le modèle principal est en 429/indisponible, avec circuit 429 sur le primaire.
- X : DeepL ajouté au chemin strict avant MyMemory (clé à valider) ; MyMemory reste le dernier recours.

## [2026.10.32] - 2026-10-26

### Fixed
- Gemini : passage au modèle `gemini-3.5-flash-lite` (quota gratuit généreux) ; le modèle fait partie du hash de cache, donc un changement de modèle invalide les anciennes traductions.

## [2026.10.31] - 2026-10-26

### Fixed
- X : la traduction est condensée pour tenir en **200 caractères lien compris**, sans « … » de troncature. Lien X en shortlink WordPress (`?p=ID`), budget strict, retry sur extrait plus court, repli titre et garde-fou texte vide.

## [2026.10.30] - 2026-10-26

### Added
- LinkedIn : image de partage personnalisable par article via la méta `_pkliap_linkedin_image` (ID d'attachment). Utile quand le GIF d'origine n'a aucune frame exploitable (cas ATOMIC AGENT).

## [2026.10.29] - 2026-10-26

### Fixed
- LinkedIn : les images mises en avant au format GIF sont converties en JPEG (première image) avant upload. LinkedIn refuse les GIF ; le post garde ainsi un grand visuel au lieu d'échouer.

## [2026.10.28] - 2026-10-26

### Added
- X : la traduction Gemini reçoit un budget de caractères calculé pour tenir dans 280 avec le lien ; vérification de la sortie et repli propre, plus de troncature.

### Changed
- LinkedIn : preset « Texte puis lien » en simple retour à la ligne (plus de ligne vide), template personnalisé synchronisé.

## [2026.10.27] - 2026-10-26

### Added
- LinkedIn : option explicite « carte ARTICLE cliquable » / « grande image IMAGE non cliquable », avec les limites LinkedIn affichées.
- LinkedIn : presets de disposition du texte (texte puis lien, lien puis texte, titre + texte + lien, titre + lien + texte).

### Fixed
- Carte ARTICLE : repli sans vignette si LinkedIn refuse l'image (GIF, traitement échoué) au lieu de bloquer le partage.

## [2026.10.26] - 2026-10-26

### Fixed
- LinkedIn : partage ARTICLE via `/rest/posts` avec vignette uploadée. L'API ne scrape plus l'Open Graph ; sans vignette explicite la carte s'affichait sans visuel.

## [2026.10.25] - 2026-10-26

### Changed
- LinkedIn : lien en fin de post, texte complet (limite 2900, extrait 1200, coupe aux frontières de phrase) et carte Open Graph cliquable.
- Dry-run : aperçu complet du texte généré (1200 caractères).

## [2026.10.24] - 2026-10-26

### Added
- Medium : le runner navigateur importe une page traduite (titre + corps HTML) dans la langue choisie, anglais par défaut.
- Route signée `GET /medium-browser/article` avec cache de traduction par article et fallback sur le contenu original.

### Fixed
- Traduction HTML par lots pour les providers à limite de taille (MyMemory).
- Écritures d'options sérialisées (verrou MySQL) : les runners X/Medium ne perdent plus les compteurs et statuts concurrents.
- Garde-fou langue sur X : `/x-browser/next` retarde la publication quand la traduction échoue au lieu de tweeter en français.
- Repli multi-provider pour la traduction des textes (gemini → zai → opencode → deepl → mymemory) et cache invalidé quand le provider change.

## [2026.10.01] - 2026-10-08

### Fixed
- Évite les balises Open Graph/Twitter dupliquées lorsque PK SEO Head est actif.

## [0.10] - 2026-10-07
### Added
- Initial project scaffold
