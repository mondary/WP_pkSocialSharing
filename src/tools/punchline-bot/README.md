# PK Punchline — mailbot PKCLI

Ce bot tourne sur le serveur **pkcli** et poll la boîte
`punchline@pouark.com` (o2switch). Pour chaque mail autorisé :

1. archive le mail brut ;
2. extrait la punchline FR (et éventuellement EN), détecte une demande
   `MODIFICATION ... ID n`, ou une commande `RELANCER <ID>` ;
3. appelle le plugin WordPress **PK Punchline Sharing** (`/ingest`, `/update`
   ou `/retry`) ;
4. répond dans le fil avec la date programmée, les liens et, pour un thread X,
   le découpage proposé (paragraphes entiers, sans couper les phrases) ;
5. déplace le mail dans `INBOX.Publies` ;
6. appelle `POST /cron` pour publier les punchlines dues ;
7. relève les notifications d’échec (`GET /notifications`) et envoie le
   feedback dans le fil du mail d’origine, puis les acquitte.

Aucune dépendance Python externe — stdlib uniquement.

## Architecture

```
Gmail (clément)
  │  mail à punchline@pouark.com
  ▼
o2switch — boîte punchline@pouark.com (IMAP SSL 993)
  │  polling toutes les 60 s
  ▼
mailbot-punchline.service (systemd --user sur pkcli)
  │  parse → job JSON → REST WordPress (application password)
  ▼
https://mondary.design/wp-json/pkpunchline/v1/ingest (ou /update pour une modification)
  │  crée ou modifie la punchline programmée (LinkedIn FR + X EN)
  ▼
Réponse SMTP o2switch (From: punchline@pouark.com)
```

## Création de la boîte (cPanel o2switch)

1. Ouvrir cPanel → **Email Accounts** → **Create**.
2. Adresse : `punchline`, domaine : `pouark.com`.
3. Choisir un mot de passe fort (il servira aussi au SMTP).
4. Sur pkcli, enregistrer et valider le mot de passe :

```bash
bash ~/PKbots/punchline/set-password.sh
```

Le script valide l’IMAP **avant** d’écrire le secret, puis démarre
`mailbot-punchline.service`. Si l’authentification échoue, rien n’est modifié.

## Prérequis

- Boîte `punchline@pouark.com` créée dans cPanel o2switch
  (`Email Accounts`), mot de passe disponible.
- Plugin **PK Punchline Sharing** installé et activé sur `mondary.design`.
- Fichier `~/PKwp/secrets/wp-credentials` sur pkcli :
  ```
  https://mondary.design
  pouark
  xxxx xxxx xxxx xxxx xxxx xxxx
  ```
  (mot de passe d’application WordPress, pas le mot de passe du compte)

## Installation sur pkcli

```bash
# 1. copier le dossier sur le serveur (depuis le Mac)
scp -r src/tools/punchline-bot pkcli:~/PKbots/punchline

# 2. configuration non secrète
cp ~/PKbots/punchline/bot.conf.example ~/PKbots/punchline/bot.conf

# 3. secret (mot de passe de la boîte)
mkdir -p ~/.config/mailbot-punchline
cat > ~/PKsecrets/mailbot-punchline.conf <<'EOF'
MAIL_PASSWORD=LE_MOT_DE_PASSE_DE_LA_BOITE
EOF
chmod 600 ~/PKsecrets/mailbot-punchline.conf
ln -sf ~/PKsecrets/mailbot-punchline.conf ~/.config/mailbot-punchline/bot.local.conf

# ou, plus sûr (valide l'IMAP avant d'écrire le secret) :
bash ~/PKbots/punchline/set-password.sh

# 4. test de la configuration
cd ~/PKbots/punchline
python3 punchline_bot.py --status

# 5. service systemd utilisateur
mkdir -p ~/.config/systemd/user
ln -sf ~/PKbots/punchline/systemd/mailbot-punchline.service ~/.config/systemd/user/
systemctl --user daemon-reload
systemctl --user enable --now mailbot-punchline.service
loginctl enable-linger clm   # déjà actif pour les autres mailbots
```

## Commandes utiles

```bash
# état
python3 ~/PKbots/punchline/punchline_bot.py --status

# un cycle complet
python3 ~/PKbots/punchline/punchline_bot.py --once

# traiter la file sans poller
python3 ~/PKbots/punchline/punchline_bot.py --process-only

# parser un mail de test
python3 ~/PKbots/punchline/punchline_bot.py --test-parse /tmp/test.eml

# logs
tail -f ~/PKbots/punchline/var/logs/bot.log
systemctl --user status mailbot-punchline
```

## Format du mail

### Modifier une punchline existante

Un mail qui commence par une instruction de modification contenant l’ID de la
punchline est traité comme une mise à jour et non comme une nouvelle punchline :

```
MODIFICATION de la punchline existante ID 50576. Remplacer uniquement les textes FR et EN ci-dessous,
conserver l’image et la programmation existantes. Ne pas créer de nouvelle publication.

FR :
...

EN :
...
```

Le bot appelle `POST /wp-json/pkpunchline/v1/update` : seuls les textes FR et
EN sont remplacés, la date, l’heure et l’image existantes sont conservées (une
nouvelle image jointe remplace l’ancienne). La réponse mail indique
« Punchline modifiée ✅ ». Une punchline déjà publiée ne peut plus être modifiée.

Garde-fou : si le mail demande une modification (`MODIFICATION` / `UPDATE` /
`MODIFIER`…) sans fournir d’`ID` de punchline cible, le bot refuse le mail et
répond avec une erreur explicite — il ne crée jamais de nouvelle punchline.

### Créer une punchline

Corps simple — la punchline française :

```
La meilleure façon de prédire l'avenir, c'est de l'écrire.
```

Corps avancé :

```
FR: La meilleure façon de prédire l'avenir, c'est de l'écrire.
EN: The best way to predict the future is to write it.
DATE: 2026-12-10
HOUR: 11:00
```

Ou deux blocs séparés par `---` :

```
La meilleure façon de prédire l'avenir, c'est de l'écrire.
---
The best way to predict the future is to write it.
```

Sans `DATE`, le plugin choisit le prochain créneau libre (10:00 → 14:00,
un seul post par jour). Sans `EN`, la traduction est faite au moment de la
publication X.

Quand la version EN dépasse un tweet, le plugin découpe le thread par
paragraphes (séparés par une ligne vide) et par phrases entières ; la réponse
du bot inclut ce découpage proposé pour relecture.

## Échec de publication et relance par mail

Quand une punchline programmée par mail échoue à la publication sur un réseau,
le plugin met une notification en file. Le bot envoie alors une réponse **dans
le fil du mail d'origine** :

```
⚠️ Publication incomplète pour la punchline #50576.

LinkedIn : Échec — ...
X : Échec — ...

Pour relancer, réponds simplement à ce mail avec l’une de ces commandes :
RELANCER 50576 — relance les réseaux en échec
RELANCER 50576 LinkedIn — relance LinkedIn uniquement
RELANCER 50576 X — relance X uniquement
```

Le bot reconnaît ces commandes `RELANCER` / `RETRY`, appelle `POST /retry` et
répond avec le résultat (URL publiée ou nouvelle erreur).

## Images

Le mail peut contenir **une image en pièce jointe** (JPG, PNG, WebP, GIF,
10 Mo max par défaut) ou **une URL d’image** dans le corps. Le bot :

1. choisit la plus grande pièce jointe image (prioritaire sur les images inline) ;
2. l’envoie dans la médiathèque WordPress ;
3. transmet l’ID média au plugin.

L’image est ensuite publiée avec le post LinkedIn et le tweet X. Sans image,
la punchline reste textuelle. En cas d’image refusée, le bot répond avec
l’erreur et ne programme rien.

## Backup

Le plugin écrit chaque jour à 03:00 un snapshot JSON de toutes les punchlines
(passées, présentes, à venir) dans `wp-content/pkpunchline-backups/` sur
o2switch, avec les textes, les images (URL + chemin serveur) et les statuts
LinkedIn/X. Les 30 derniers snapshots sont conservés. Export manuel dans
`WP PK Punchline > Réglages > Backup`.

## Dossiers runtime

```
~/PKbots/punchline/var/
  spool/mails/       mails bruts acceptés
  spool/pending/     jobs à traiter
  spool/processed/   jobs traités + résultats
  spool/failed/      jobs en échec définitif
  spool/rejected/    expéditeurs non autorisés
  logs/bot.log
  run.lock
```

## Sécurité

- Seuls les expéditeurs de `ALLOWED_SENDERS` déclenchent une programmation.
- Le mot de passe WordPress n’est jamais écrit dans les logs.
- La boîte mail est pollée en IMAP SSL et les réponses partent en SMTP SSL.
- Le plugin déduplique par `message_id` : un renvoi du même mail ne crée pas
  de doublon.

## Dépannage

- `IMAP_HOST / IMAP_USER / MAIL_PASSWORD manquants` : vérifier
  `bot.conf` et `~/.config/mailbot-punchline/bot.local.conf`.
- `WordPress HTTP 401` : le mot de passe d’application est invalide ou
  l’utilisateur n’a pas `manage_options`.
- `WordPress HTTP 404` : le plugin n’est pas actif ou l’URL REST est mauvaise.
- `Aucune punchline détectée` : le corps du mail est vide ou uniquement cité.
- Statut X en erreur : vérifier la traduction (`Tester la traduction` dans le
  plugin) et la longueur de la version EN (280 caractères).
