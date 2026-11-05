=== PK SocialSharing ===
Contributors: pk
Tags: linkedin, facebook, instagram, threads, medium, x, twitter, social, autopublish
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 2026.11.06
License: GPLv2 or later

Publie automatiquement vos articles WordPress sur LinkedIn, X, Facebook, Instagram, Threads et Medium lors de la publication.

== Description ==

Fonctionnalites :

* Publication automatique sur 6 reseaux : LinkedIn, X (Twitter), Facebook, Instagram, Threads, Medium
* Traitement immediat a la publication + retry WP-Cron toutes les 5 minutes + commande WP-CLI
* Image mise en avant + extrait + lien (shortlink WP si disponible)
* Personnalisation independante par reseau : prefixe, suffixe, template, ordre du contenu
* Support profil LinkedIn (urn:li:person:*) ou page (urn:li:organization:*)
* Publication X via l'API ou via le navigateur si les credits API X sont epuises
* Facebook : publication sur une Page via le Graph API (Page Access Token)
* Instagram : publication de posts image via l'API Instagram Graph
* Threads : publication via l'API Threads
* Medium : publication via integration token, contenu HTML et canonical URL WordPress
* Connexion Meta OAuth pour obtenir un token longue duree et remplir Facebook/Instagram proprement
* Journal de debug interne visible dans l'admin
* Page de reglages PK SocialSharing

== Installation ==

1. Televersez le dossier `pk-linkedin-autopublish` dans `wp-content/plugins/`
2. Activez le plugin
3. Configurez les reseaux souhaites depuis l'onglet correspondant dans la page de reglages

== Notes ==

* LinkedIn impose des contraintes d'acces a l'API (scopes, validation d'application).
* La publication X via l'API necessite des credits sur le compte developpeur X. Si X renvoie HTTP 402, utilisez "Publier via navigateur" ou rechargez les credits.
* Si WP-Cron est desactive, ajoutez un cron serveur avec `wp pksocialsharing retry --network=x --limit=20`.
* Facebook et Instagram necessitent un Page Access Token Meta avec les permissions `pages_show_list`, `pages_read_engagement` et `pages_manage_posts`.
* Les tokens Meta generes depuis Graph Explorer expirent vite. Utilisez la connexion Meta OAuth du plugin pour obtenir un token longue duree.
* Medium necessite un integration token disponible dans les reglages Medium du compte.

== Soutenir ==

Si PK SocialSharing vous est utile, vous pouvez soutenir le projet sur <a href="https://ko-fi.com/pouark" target="_blank" rel="noopener">Ko-fi</a>.

== Changelog ==

= 2026.11.06 =
* Lien de soutien Ko-fi dans les reglages du plugin et le readme ; version synchronisee dans les READMEs.

= 2026.11.05 =
* LinkedIn : verrou atomique par article + cle d'idempotence Rest.li ; plus de doublons quand le retry cron (5 min) ou le share auto se chevauchent pendant l'upload/API.

= 2026.10.36 =
* Medium : suppression du canonical/og:url de la page traduite ; le service d'import suivait le canonical francais ou creait un brouillon avec le canonical REST. Il importe maintenant le titre/contenu anglais.

= 2026.10.35 =
* Medium : canonical auto-referent sur la version traduite + garde-fou 503 si la traduction manque ; l'import Medium ne publie plus le francais via le canonical.

= 2026.10.34 =
* Instagram : conversion JPEG robuste (GD direct + fallback Imagick), validation taille/MIME et regeneration des fichiers vides ; corrige les images >1440 px.

= 2026.10.33 =
* Gemini : modele de secours gemini-3.1-flash-lite si le modele principal est en 429/indisponible ; DeepL ajoute au chemin strict X avant MyMemory (cle a valider).

= 2026.10.32 =
* Gemini : modele par defaut gemini-3.5-flash-lite (quota gratuit genereux) ; le modele entre dans le hash de cache, donc un changement de modele invalide les anciennes traductions.

= 2026.10.31 =
* X : texte condensé pour tenir en 200 caractères lien compris, sans troncature « … » ; lien court WordPress (?p=ID), budget de traduction strict, retry sur extrait plus court et repli titre.

= 2026.10.30 =
* LinkedIn : image de partage personnalisable par article (_pkliap_linkedin_image), pour les GIF sans frame exploitable.

= 2026.10.29 =
* LinkedIn : conversion automatique des GIF en JPEG (premiere image) pour conserver un grand visuel.

= 2026.10.28 =
* X : traduction Gemini avec budget de caracteres pour tenir dans 280 sans troncature.
* LinkedIn : plus de ligne vide entre l'extrait et l'URL (simple retour a la ligne).

= 2026.10.27 =
* LinkedIn : choix explicite carte ARTICLE cliquable / grande image IMAGE non cliquable.
* Presets de disposition du texte (texte puis lien, lien puis texte, titre + texte + lien, titre + lien + texte).
* Repli sans vignette si LinkedIn refuse l'image d'un article.

= 2026.10.26 =
* LinkedIn : partage ARTICLE via /rest/posts avec vignette uploadee (l'API ne scrape plus l'Open Graph).
* Carte cliquable conservee ; le texte et le lien en fin de post restent inchanges.

= 2026.10.25 =
* LinkedIn : lien en fin de post, texte complet (limite 2900, extrait 1200, coupe aux frontieres de phrase) et carte Open Graph cliquable.
* Dry-run : apercu complet du texte genere (1200 caracteres).

= 2026.10.24 =
* Medium : le runner navigateur importe une page traduite (titre + corps HTML) dans la langue choisie, anglais par défaut.
* Nouvelle route signée `GET /medium-browser/article`, cache de traduction par article et fallback sur le contenu original si le provider échoue.
* Traduction HTML par lots (MyMemory inclus) et écritures d'options sérialisées pour éviter les compteurs/statuts perdus entre runners.
* Garde-fou langue X (pas de tweet en français si la traduction échoue) et repli multi-provider pour la traduction des textes.

= 2026.10.01 =
* Evite les balises Open Graph/Twitter dupliquees quand PK SEO Head est actif.

= 2026.08.09 =
* Ajout d'un lien Dry-run par reseau pour verifier la configuration et le texte genere sans publier.

= 2026.08.08 =
* Effacement des erreurs X historiques apres une publication reussie via le runner navigateur.
* Ajout d'avertissements dans l'interface de langue quand aucun provider n'est actif ou quand la cible correspond a la langue source detectee.

= 2026.08.07 =
* Runner Medium: apres 3 echecs consecutifs, l'article est retire de la queue WP (recuperable via "Remettre dans la queue") pour ne pas marteler Medium.
* Endpoint REST /medium-browser/skip: marque l'article comme ignore et libere le claim.

= 2026.08.06 =
* Runner Medium: confirmation de publication adaptee a la nouvelle page /submission de Medium (boutons Publish/Submit sans seuil de largeur), attente de l'URL finale hors /submission, retrait du contournement "bouton Import" (inutile: le champ URL est present au chargement).

= 2026.08.05 =
* Endpoint REST read-only /wp-json/pksocialsharing/v1/shares?limit=N : statuts de partage par article (tous reseaux, dates et URLs), auth application password.

= 2026.08.04 =
* Runner Medium: correction de l'echappement de la regex d'URL dans le script ego-browser genere.

= 2026.08.03 =
* Runner Medium: pre-chauffage du cache de l'article avant import (PowerBoost servait les pages froides trop lentement au crawler Medium), frappe clavier reelle pour la nouvelle UI d'import, backoff apres echec.
* WP-Cron ne consigne plus de faux succes Medium quand le runner navigateur est actif.

= 1.3.12 =
* Controleur macOS: controles de queue Medium (voir, traiter, vider et logs) equivalents a X.

= 1.3.11 =
* Runner X: une publication n'est plus marquee reussie sans confirmation explicite de X; endpoint de reinitialisation du compteur quotidien.

= 1.3.10 =
* Controleur macOS: vue de queue X defilante, titres decodees et claims expires non affiches comme actifs.

= 1.3.9 =
* Controleur macOS: consultation et purge confirmee de la queue X.

= 1.3.8 =
* Bouton X adapte au runner navigateur: remet l'article dans sa queue au lieu de forcer l'API X.

= 1.3.7 =
* Runner Medium en daemon: poll automatique de la queue toutes les 30 secondes, un clic sur "Publier maintenant" dans WordPress suffit pour declencher import + publication Medium

= 1.3.6 =
* Bouton Medium "Publier maintenant" adapte au runner: remet l'article dans la queue au lieu de tenter l'API Medium retiree

= 1.3.5 =
* Restauration de la section Publication Medium (statut + traduction); seul le bloc API obsolete (integration token) reste supprime

= 1.3.4 =
* Onglet Medium nettoye: seuls le runner navigateur et le tableau de test restent, l'API obsolète et ses champs sont retires de l'UI

= 1.3.3 =
* Statut Medium reflete le runner navigateur (Auto au lieu de Off), section API marquee obsolete, URL du post Medium stockee apres publication

= 1.3.2 =
* Ajout du runner navigateur Medium via medium.com/p/import, avec queue REST authentifiee et plafond quotidien

= 1.3.1 =
* Horodatage du test stocke dans une option dediee pour eviter qu'une sauvegarde concurrente restaure une ancienne heure

= 1.3.0 =
* L'etat de traduction affiche la date et l'heure precises du dernier test reussi

= 1.2.2 =
* Fix onglet X: ne plus generer toutes les URL x.com/intent a l'affichage pour eviter les appels traduction en masse
* Le lien "Publier via navigateur" genere maintenant l'intent X uniquement au clic

= 1.2.1 =
* Fix MyMemory: parametre email optionnel (ne plus envoyer de=vide)
* Dropdown des modeles Gemini recuperes via ListModels API + bouton Rafraichir
* Defaut Gemini: gemini-2.0-flash (gemini-1.5-flash deprécié)

= 1.2.0 =
* Traduction automatique par reseau: chaque onglet reseau choisit sa langue cible
* Providers: DeepL, MyMemory (gratuit sans CB), Gemini, ZAI/GLM, OpenCode, OpenAI-compat local (LM Studio/mlx_lm/llama.cpp) et Apple FoundationModels natif macOS 26+
* Cache de traduction par hash de contenu (1 traduction par version d'article)
* Section de configuration globale dans le Dashboard + bouton de test
* Helper Swift apple-translator pour Apple FoundationModels (src/tools/translator/apple-translator/)

= 1.1.9 =
* Runner navigateur X: queue REST + token + plafond quotidien pour automatiser le partage X via un cron local sur ton Mac sans credits API

= 1.1.8 =
* Partage X via navigateur: evite le doublon d'URL quand l'article est deja inclus dans le texte

= 1.1.7 =
* Partage X via navigateur: ajout de l'URL de l'article dans l'intent pour restaurer l'unfurl Open Graph

= 1.1.6 =
* Renommage du menu admin en WP PK SocialSharing

= 1.1.5 =
* Ajout d'un fallback Open Graph front-end pour restaurer les apercus LinkedIn sur les articles autorises

= 1.1.4 =
* Correctif du bloc Test X dans l'admin pour restaurer la liste des articles publies

= 1.1.3 =
* Ajout des champs License et License URI dans le header principal pour la validation WordPress.org

= 1.1.2 =
* Renommage public en PK SocialSharing pour respecter les regles WordPress.org sur les noms d'extensions

= 1.1.1 =
* Renommage du plugin et de la documentation autour du nouveau nom SocialSharing
* Ajout d'un README francais et d'un README anglais alignes
* Clarification du guide Meta: App ID et App Secret viennent du dashboard Meta, pas de Graph Explorer

= 1.1.0 =
* Ajout de la connexion Meta OAuth pour obtenir un token longue duree
* Detection automatique de la Page Facebook, du Page Access Token et du compte Instagram lie
* Dashboard et colonne articles enrichis avec statuts et liens de partage

= 0.91 =
* Ajout d'un flux Meta pour convertir un token Graph Explorer court en token longue duree
* Remplissage automatique des credentials Facebook/Instagram depuis `me/accounts`

= 0.90 =
* Barre admin: suppression de l'icone et retour a un libelle texte Partages avec badge

= 0.89 =
* Barre admin: remplacement du pictogramme par une icone share blanche plus lisible

= 0.88 =
* Onglet Dashboard simplifie: suppression du libelle Aujourd'hui

= 0.87 =
* Recap dashboard: separation du statut Connexion et du mode Auto/Manuel
* X sans credits API est affiche Connecte mais en mode Manuel

= 0.86 =
* Barre admin: suppression du texte visible parasite et alignement strict icone + badge

= 0.85 =
* Onglets reseaux: remplacement des versions V1/V2 par des pastilles de statut
* Recap dashboard: icones reseaux et statut unique Auto, Manuel, Erreur ou Deconnecte

= 0.84 =
* Dashboard: ajout des images mises en avant dans les articles du jour
* Dashboard: inclusion des articles planifies aujourd'hui en plus des articles publies

= 0.83 =
* Dashboard simplifie: suppression des blocs Statut des connexions et Dernieres erreurs
* Ajout du tableau des articles publies aujourd'hui avec statut par reseau
* Barre admin: icone et badge recentres et contrastes

= 0.82 =
* Barre admin remplace le texte Partages par l'icone `pi pi-share-alt` avec badge numerique

= 0.81 =
* Libelle de la barre admin clarifie: Partages + nombre d'alertes explicite

= 0.80 =
* Colonne Partages deplacee a droite apres Date
* Remplacement des initiales par des icones reseaux grises ou colorees selon le statut
* Ajout du permalink Threads pour les nouveaux partages quand l'API le renvoie

= 0.79 =
* Ajout d'une colonne Partages dans la liste des articles pour voir les statuts et liens publies

= 0.78 =
* Facebook publie maintenant l'image mise en avant via l'endpoint photos quand elle existe
* Fallback conserve le partage lien classique quand aucun visuel n'est disponible

= 1.2.5 =
* FIX : endpoint OpenCode ZEN par défaut quand vide en base (https://opencode.ai/zen/v1)
* UI OpenCode ZEN simplifiée : clé + bouton rafraîchir modèles + dropdown (comme Gemini)

= 1.2.4 =
* FIX CRITIQUE : le prompt de traduction ne fuit plus dans les tweets (system_instruction pour Gemini)
* Séparation propre prompt système / contenu utilisateur pour tous les LLM
* Détection anti-fuite : si la traduction contient des mots-clés du prompt, elle est rejetée
* Prompt simplifié en anglais (meilleure obéissance des modèles)

= 1.2.3 =
* Retry auto (3× backoff exponentiel) sur erreurs transitoires Gemini/ZEN (HTTP 429/500/502/503/504)
* Provider OpenCode renomme en OpenCode ZEN avec endpoint par defaut https://opencode.ai/zen/v1
* Ajout du bouton « Rafraîchir les modèles » pour OpenCode ZEN (fetch /v1/models + dropdown)
* Suggestion des modèles gratuits ZEN : gpt-5-nano, deepseek-v4-flash-free, mimo-v2.5-free, etc.
* Runner X : ajout User-Agent navigateur (fix 403 WAF) + timeout wpCall 60s

= 0.77 =
* Reglages Facebook alignes sur Instagram avec lien Graph Explorer et requete a lancer dans les champs
* Suppression du bloc Depannage Facebook redondant

= 0.76 =
* Interface Facebook simplifiee pour supprimer les doublons d'aide
* Message d'erreur Meta reduit a l'action utile: regenerer le Page Access Token

= 0.75 =
* Suppression de la synchronisation automatique du token Facebook/Instagram
* Tokens Meta désormais stockés et modifiés séparément pour éviter les écrasements croisés
* Version plugin montee a 0.75

= 0.74 =
* Ajout du partage Medium via API officielle (`/v1/me` et `/v1/users/{id}/posts`)
* Ajout d'un retry WP-Cron recurrent toutes les 5 minutes pour les partages non effectues
* Ajout de la commande WP-CLI `wp pksocialsharing retry --network=x --limit=20`
* Version plugin montee a 0.74

= 0.73 =
* Publication immediate pour Facebook, Instagram et Threads (plus uniquement via WP-Cron)
* Ajout de la methode `maybe_recheck_network_errors` pour rafraichir les erreurs a l'ouverture d'un onglet
* Carte de depannage Facebook amelioree : couvre les erreurs 403 (permissions) et 400 (token expire)
* Instructions elargies : distinction Token utilisateur / Page Token, rappel Instagram
* Permissions Facebook corrigees dans les instructions (ajout de `pages_read_engagement`)
* Support Threads complet (API, reglages, publication, tests)
