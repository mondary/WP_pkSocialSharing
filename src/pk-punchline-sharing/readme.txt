=== PK Punchline Sharing ===
Contributors: cmondary
Tags: linkedin, x, twitter, punchline, scheduling, social
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 2026.12.35
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Programme une punchline par jour et la publie sur LinkedIn en français et sur X en anglais.

== Description ==

PK Punchline Sharing est un plugin WordPress autonome, séparé de PK SocialSharing.
Il gère un calendrier de punchlines quotidiennes :

* une punchline par jour (réglable) sur les créneaux 10:00 → 14:00 ;
* images (pièce jointe du mail ou URL) publiées avec LinkedIn et X ;
* publication LinkedIn en français ;
* publication X en anglais, traduction intégrale et thread automatique au-delà de 280 caractères ;
* calendrier mensuel dans l’admin, statuts LinkedIn/X et liens directs vers les posts publiés ;
* duplication d’une punchline en copie programmée au prochain créneau libre, avec choix des réseaux (ex. X uniquement) ;
* section publique « Réflexions » sur le site (`/reflexions/`) pour les punchlines publiées, séparée des articles d’outils, avec version EN, image, liens sociaux, flux RSS et sitemap ;
* ingestion par mail via l’endpoint REST `pkpunchline/v1/ingest` ;
* modification d’une punchline existante via l’endpoint REST `pkpunchline/v1/update` (textes FR/EN remplacés, date, heure et image conservées) ;
* relances automatiques et manuelles en cas d’échec ;
* notifications d’échec en file (`/notifications`) envoyées par le mailbot dans le fil du mail d’origine, avec commandes de relance ;
* backup JSON quotidien sur o2switch (passé, présent, à venir) ;
* mode dry-run : simule LinkedIn/X sans publier, journalise textes et image ;
* aperçus visuels LinkedIn et X dans la page d’édition.
* réglages autonomes : copies locales des clés, bouton « Rendre autonome ».

Le calendrier WordPress sert de back-office de planification et de suivi ; lorsqu’une
punchline est publiée, elle alimente aussi la section publique « Réflexions » du site
(activée par défaut, désactivable dans Réglages → Réflexions).

== Installation ==

1. Copier le dossier `pk-punchline-sharing` dans `wp-content/plugins/`.
2. Activer le plugin dans `Plugins`.
3. Aller dans `PK Punchline > Réglages`.
4. Les réglages LinkedIn, X et traduction vides héritent automatiquement de
   PK SocialSharing. Le bouton « Importer les réglages PK SocialSharing » copie
   les valeurs dans les options du plugin.
5. Vérifier avec « Tester LinkedIn », « Tester X » et « Tester la traduction ».

== Configuration des réseaux ==

= LinkedIn =

* Access token et Author URN (`urn:li:person:…` ou `urn:li:organization:…`).
* Les valeurs vides sont lues dans PK SocialSharing.
* Le refresh token, le Client ID et le Client Secret permettent de renouveler
  automatiquement l’access token expiré.

= X =

* API Key, API Key Secret, Access Token, Access Token Secret (OAuth 1.0a).
* Les valeurs vides sont lues dans PK SocialSharing.

= Traduction =

* Providers : Gemini, DeepL, MyMemory, OpenCode (ou héritage PK SocialSharing).
* La version EN est obligatoire pour X. Si le champ EN est vide, elle est
  traduite au moment de la publication, puis mise en cache sur la punchline.
* En cas d’échec de traduction, X n’est pas publié en français : le statut
  passe en erreur et une relance est possible.

== Threads X ==

* Champ EN ≤ 280 caractères : un tweet unique.
* Champ EN > 280 caractères : thread numéroté, avec l’image sur le premier tweet.
* Le découpage du thread suit les paragraphes (séparés par une ligne vide) et ne coupe jamais une phrase en plein milieu ; un paragraphe trop long est réparti par phrases entières.
* La traduction complète conserve les idées et paragraphes au lieu de résumer le texte FR.
* Si le champ EN reste vide, la traduction automatique à la publication est également complète.
* L’aperçu X affiche le premier tweet et la liste complète du thread.
* En cas d’échec au milieu du thread, la relance reprend au tweet suivant sans republier les précédents.

== Images ==

* Le mail peut contenir une image en pièce jointe (JPG, PNG, WebP, GIF)
  ou une URL d’image dans le corps.
* L’image est stockée dans la médiathèque WordPress (o2switch), puis
  publiée avec le post LinkedIn et le tweet X.
* Sans image, la punchline reste textuelle.
* L’édition permet aussi d’ajouter, remplacer ou supprimer une image.

== Aperçus LinkedIn / X ==

* La page d’édition affiche un aperçu du post LinkedIn (français) et du tweet X (anglais).
* Nom, avatar, texte, image et boutons sont repris du profil réel quand les API répondent.
* « Générer une punchline EN courte » remplit l’aperçu sans enregistrer.
* « Traduire tout le FR en EN » traduit puis enregistre le texte complet.
* L’aperçu se met à jour en direct quand tu modifies le texte ou l’image.

== Dry-run ==

* `Réglages > Planification > Mode dry-run` : la punchline est programmée et
  publiée dans WordPress, mais LinkedIn et X ne reçoivent rien.
* Le journal contient le texte LinkedIn, le texte X, la longueur et l’image
  qui auraient été envoyés.
* Le calendrier affiche le statut « Dry-run ».
* Repasser en mode réel puis cliquer sur « Relancer » pour publier.

== Backup ==

* Un snapshot JSON quotidien à 03:00 contient toutes les punchlines
  (passées, présentes, à venir), les textes, les images (URL + chemin local)
  et les statuts LinkedIn/X.
* Dossier : `wp-content/pkpunchline-backups/` sur o2switch.
* Les 30 derniers snapshots sont conservés.
* Export manuel et téléchargement dans `Réglages > Backup`.

== Calendrier ==

* Trois vues en onglets sur la page calendrier : Calendrier, Prochaines punchlines (toutes les punchlines programmées) et Dernières publiées (mois complet, 25 par page, navigation de mois).
* Vue mensuelle, navigation mois précédent / suivant.
* Glisser-déposer une punchline programmée sur une autre date pour la reprogrammer : l’heure existante est conservée et les règles de créneau sont vérifiées (date passée, jour occupé). Sur un jour déjà occupé par une autre punchline programmée, les deux échangent leur date.
* Chaque journée affiche l’heure, une miniature de l’image lorsqu’elle existe, un extrait et les statuts LinkedIn/X.
* Les badges du calendrier ouvrent directement le post du réseau lorsqu’il existe.
* « Prochaines punchlines » liste les prochains créneaux avec les statuts
  LinkedIn et X.
* « Dernières publiées » propose de dupliquer une punchline publiée : par
  défaut seuls les réseaux en échec sont cochés (ex. « Dupliquer X » pour un
  post publié sur LinkedIn mais pas sur X). La copie est programmée au prochain
  créneau libre avec les mêmes textes et la même image ; le réseau non retenu
  reste désactivé pour cette copie.
* L’édition permet de modifier le texte FR, la version EN, la date, l’heure,
  de traduire manuellement, de publier immédiatement ou de relancer un réseau.

== Réflexions (section publique du site) ==

* Archive publique : `/reflexions/` ; page unique : `/reflexions/<slug>/` ; flux RSS : `/reflexions/feed/`.
* Chaque punchline publiée est publiée dans Réflexions si la case « Publier dans Réflexions » est cochée dans son édition (cochée par défaut ; décochable pour exclure un texte).
* La page reprend le texte FR sans hashtags ni Markdown, l’image, la version EN repliable et les liens vers les posts LinkedIn/X.
* Réglages → Réflexions : activer/désactiver, resynchroniser, purger.
* Réversibilité :
  1. Décocher « Activer la section publique Réflexions » (ou `POST /wp-json/pkpunchline/v1/settings` avec `{"site_reflections_enabled":0}`) masque immédiatement archive, pages, lien de menu, RSS et sitemap sans supprimer les données.
  2. « Supprimer la section et les marqueurs » supprime tous les posts `pkp_reflection`, les métas `_pkp_site_publish` / `_pkp_reflection_id` et remet l’option à 0 : aucun débris en base.
  3. Pour retirer le code, purger d’abord puis redéployer l’archive précédente (`release/pk-punchline-sharing-v2026.12.21.zip`) par FTP ; aucune table ni menu n’a été créé en base (le lien de menu est ajouté à l’affichage par filtre).

== Créneaux ==

Par défaut : `10:00`, `11:00`, `12:00`, `13:00`, `14:00`.
Un seul post par jour : le prochain jour libre est choisi, au premier créneau.
La date du jour est utilisable si le créneau est encore devant.

* Fenêtre de recherche automatique : `days_ahead` (Réglages → Planification, champ
  « Jours d’avance », ou `POST /settings`), **365 jours par défaut** (plafond REST 3650).
  Une erreur `Aucun créneau libre dans les N prochains jours` signifie que le calendrier
  est rempli au-delà de cette fenêtre : augmenter `days_ahead` suffit, sans redéploiement.
* Date explicite (`DATE:` dans le mail, `date` dans `/ingest` ou `/update`) : acceptée
  au-delà de la fenêtre `days_ahead` ; refusée si elle est passée ou si le jour est déjà
  occupé (avec `one_per_day`).

== API REST ==

Namespace : `pkpunchline/v1`. Authentification : mot de passe d’application
WordPress avec la capacité `manage_options`.

* `POST /ingest` — crée et programme une punchline (retourne `x_thread` : découpage X proposé). `networks` optionnel (`["x"]`, `["linkedin"]` ou les deux) désactive les réseaux non retenus pour cette punchline.
* `POST /update` — remplace les textes FR/EN d’une punchline existante sans modifier sa date, son heure ni son image (sauf si `date`/`time` ou une nouvelle image sont fournis ; retourne aussi `x_thread`).
* `POST /retry` — relance un réseau (`network`: `linkedin` ou `x`) ou tous les réseaux en échec si `network` est omis.
* `GET /notifications` — liste les e-mails d’échec en attente d’envoi dans le fil du mail d’origine ; `POST /notifications/ack` avec `ids` les acquitte.
* `POST /reflections/sync` — crée/met à jour les pages Réflexions des punchlines publiées ; `ids` optionnel, `publish` optionnel pour cocher/décocher la publication site.
* `GET /calendar?from=YYYY-MM-DD&to=YYYY-MM-DD` — liste les punchlines.
* `GET /status` — état des réseaux, traduction, prochain créneau, compteurs.
* `POST /cron` — force la publication des punchlines dues et les relances.
* `POST /translate-preview` — teste une traduction FR → EN.
* `POST /test/linkedin`, `POST /test/x` — tests en lecture seule.
* `POST /retry` — relance un réseau (`linkedin` ou `x`).
* `POST /mark-x-published` — enregistre un post/thread X publié manuellement (`id`, `text`, `url`, `post_ids`, `image_attached`).
* `POST /delete` — met une punchline à la corbeille (id).
* `POST /settings` — ajuste les réglages simples (activation réseaux, créneaux, `days_ahead` 1–3650, `one_per_day`, `dry_run`, `retry_minutes`, `max_attempts`, `site_reflections_enabled`, tailles max LinkedIn/X).
* `POST /test/linkedin-media`, `POST /test/x-media` — testent l’upload d’une image sans publier.
* `POST /backup` — écrit un snapshot JSON ; `GET /backup/list` — liste les snapshots.
* `GET /log?limit=50` — journal des événements (dont les aperçus dry-run).
* `POST /profiles/refresh` — recharge les profils LinkedIn/X des aperçus.
* `POST /thread-preview` — découpe un texte en tweets de thread (test).

Exemple d’ingestion :

{
  "text_fr": "La punchline en français…",
  "text_en": "The English punchline… (optionnel)",
  "date": "2026-12-10",
  "time": "10:00",
  "source": "email",
  "subject": "Sujet du mail",
  "message_id": "<id@mail>"
}

Sans `date`, le plugin prend le prochain créneau libre. `text_en` vide déclenche
la traduction automatique à la publication.

== Tâches planifiées ==

* `pkp_cron_tick` toutes les 5 minutes : publie les punchlines dues et relance
  les échecs.
* `pkp_publish_punchline` : événement unique à l’heure programmée, en secours.
* Le mailbot PKCLI appelle `POST /cron` à chaque cycle pour garantir la
  ponctualité même sans trafic sur le site.

== Format du mail ==

Corps simple : la punchline française.

Corps avancé :

FR: La punchline française…
EN: The English punchline…
DATE: 2026-12-10
HOUR: 11:00

Ou deux blocs séparés par une ligne `---` (FR puis EN).

== Changelog ==

= 2026.12.35 =
* Notifications : e-mail de feedback positif dans le fil du mail d’origine lorsqu’un échec LinkedIn/X précédemment signalé est rattrapé (cron/API ou runner navigateur X), avec URL publiée et éventuels réseaux encore en échec.

= 2026.12.34 =
* X : retrait automatique des liens `x.com` / `twitter.com` avant découpage et publication (API ou runner navigateur), pour ne jamais reposter un lien de citation.

= 2026.12.33 =
* X : publication des punchlines via le runner navigateur local ego-browser (sans crédits API), file REST `x-browser/next|progress|done|release|status`, reprise des threads, réglages « Runner navigateur » et mode `x.mode = browser` dans `/status`.

= 2026.12.32 =
* Documentation : changelog plugin complété (2026.12.24 → 2026.12.31), fenêtre de planification `days_ahead` (365 jours par défaut, max 3650 via REST) et date explicite documentées.

= 2026.12.31 =
* Planification : fenêtre de recherche automatique des créneaux portée de 60 à 365 jours par défaut (réglable jusqu’à 3650 dans Réglages → Planification et par REST).

= 2026.12.30 =
* Calendrier : lien croisé avec le calendrier éditorial classique (et lien retour dans celui-ci).

= 2026.12.29 =
* Calendrier : miniature de l’image dans l’onglet « Dernières publiées » (par mois).

= 2026.12.28 =
* Calendrier : page en trois onglets — Calendrier, Prochaines punchlines, Dernières publiées (par mois, 25 par page).

= 2026.12.27 =
* Réflexions : canonical WordPress en double supprimé sur les pages uniques.

= 2026.12.26 =
* Réflexions : balises SEO dédiées (description, canonical, Open Graph, Twitter, JSON-LD) sur l’archive et les pages uniques.

= 2026.12.25 =
* Réflexions : détection de l’archive `/reflexions/` par son chemin pour description et URL canonique Slim SEO.

= 2026.12.24 =
* Réflexions : purge du cache LiteSpeed lors de la synchronisation, de la suppression et des changements de réglages.

= 2026.12.23 =
* Réflexions : description et URL canonique de l’archive `/reflexions/` fournies à Slim SEO.

= 2026.12.22 =
* Section publique « Réflexions » (`/reflexions/`) : archive, pages uniques, version EN repliable, image, liens LinkedIn/X, RSS, sitemap, lien de menu à l’affichage ; case de publication par punchline, onglet Réglages → Réflexions avec activation, resynchronisation et purge complète pour la réversibilité.

= 2026.12.21 =
* Calendrier : toute la tuile d’une punchline (image, heure, fond) est cliquable pour ouvrir l’édition, pas seulement son titre.

= 2026.12.20 =
* Calendrier : miniature de l’image affichée dans chaque carte de punchline lorsqu’une image est présente.

= 2026.12.19 =
* API REST `/ingest` : paramètre optionnel `networks` pour programmer une punchline sur un seul réseau (ex. `["x"]` désactive LinkedIn).

= 2026.12.18 =
* Notifications d’échec : quand une punchline publiée depuis un mail échoue sur LinkedIn ou X, une entrée est mise en file pour que le mailbot réponde dans le fil d’origine avec le détail et les commandes « RELANCER <ID> [LinkedIn|X] ». Routes REST `/notifications` et `/notifications/ack` ; route `/retry` étendue à tous les réseaux en échec.
* LinkedIn : synchronisation automatique du token/refresh token depuis les options dédiées de PK SocialSharing quand le token local est expiré.

= 2026.12.17 =
* Thread X : découpage par paragraphes et par phrases entières (plus de coupure en plein milieu d’une phrase), identique dans l’aperçu admin et à la publication ; les réponses REST `/ingest` et `/update` exposent le découpage proposé `x_thread`.

= 2026.12.16 =
* Duplication d’une punchline existante en copie programmée au prochain créneau libre, avec choix des réseaux (LinkedIn, X ou les deux). Depuis « Dernières publiées », les réseaux déjà publiés sont décochés par défaut (ex. « Dupliquer X »). Un réseau non retenu est marqué « Désactivé » et ignoré à la publication.

= 2026.12.15 =
* Route REST `POST /update` : modification des textes FR/EN d’une punchline programmée existante, en conservant sa date, son heure et son image (date/heure et image modifiables si explicitement fournies).

= 2026.12.14 =
* Calendrier : glisser-déposer une punchline programmée sur une autre date pour la reprogrammer (AJAX sécurisé, heure conservée, échange automatique si le jour est déjà occupé, erreurs de créneau affichées).

= 2026.12.13 =
* Alignement des aperçus LinkedIn et X après leur zone image commune ; l’image choisie apparaît dans l’aperçu X sans être présentée comme publiée si elle ne l’est pas.
* Le thread X s’affiche en entier, sans conteneur à défilement interne.

= 2026.12.12 =
* Correction du HTML de l’éditeur : le français et LinkedIn restent à gauche, l’anglais et X à droite, y compris sur écran étroit.

= 2026.12.11 =
* Les colonnes restent côte à côte jusqu’à 520 px ; la mise en pile est réservée aux très petits écrans.

= 2026.12.10 =
* Les colonnes LinkedIn et X restent côte à côte sur les écrans de bureau ; le repli en une colonne est réservé aux petits écrans.

= 2026.12.7 =
* La traduction complète est conservée à l’enregistrement et utilisée par défaut si EN est vide.
* Statuts des deux réseaux rapprochés de la programmation ; badges du calendrier avec liens directs vers les posts.
* Une erreur X HTTP 402 pour crédits épuisés suspend les retries automatiques jusqu’à une relance manuelle.

= 2026.12.9 =
* Éditeur réorganisé en deux colonnes FR/LinkedIn et EN/X, avec programmation et statuts regroupés en tête.
* L’aperçu X distingue l’image prévue de l’image confirmée sur une publication réelle.
* La sauvegarde enregistre si le média est confirmé sur X, y compris dans les sauvegardes.

= 2026.12.8 =
* Route REST sécurisée pour enregistrer une publication X faite manuellement, son texte EN, son lien et les posts du thread.

= 2026.12.6 =
* Threads X automatiques pour les textes EN > 280, avec tentative de post long Premium d’abord.
* Reprise du thread au tweet suivant en cas d’échec, image sur le premier tweet.
* Aperçu X du thread complet et bouton de traduction complète FR → EN.

= 2026.12.5 =
* Aperçus LinkedIn et X dans l’édition, avec profils réels, image et traduction à la demande.

= 2026.12.4 =
* Mode dry-run global (simulation LinkedIn/X, journal détaillé, statut Dry-run).

= 2026.12.3 =
* Images dans le mail, la médiathèque, LinkedIn et X.
* Backup JSON quotidien sur o2switch (passé/présent/à venir).
* Autonomie : copies locales des clés, bouton « Rendre autonome ».
* Tests média LinkedIn/X et backup via REST.

= 2026.12.2 =
* Menu renommé « WP PK Punchline » (le plugin reste « PK Punchline Sharing »).
* Sources des clés visibles dans les réglages : synchronisé depuis PK SocialSharing.
* Test de bout en bout du mailbot punchline@ : OK.

= 2026.12.1 =
* Version initiale : calendrier, LinkedIn FR, X EN, traduction, ingestion REST,
  relances, tests de connexion, héritage PK SocialSharing.
