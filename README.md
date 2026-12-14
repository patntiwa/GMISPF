# GMISPF 2.0 — Gestion de la Maintenance des Installations Sanitaires, Plomberie et Forage

**Application métier de suivi des interventions techniques pour la Direction Nationale de la BEAC à Bafoussam.**

---

## 1. Présentation du Projet

**GMISPF V2** est une refonte intégrale de l'application originale de gestion technique. Elle transforme une application PHP procédurale vulnérable en une plateforme web moderne, sécurisée, performante et accessible, conçue selon les meilleures pratiques d'ingénierie logicielle.

### Problématiques résolues par rapport à la V1 :
- **Sécurité critique :** Élimination complète des injections SQL, des vulnérabilités XSS, de l'absence de CSRF, des suppressions arbitraires par URL `GET`, et des mots de passe stockés en clair.
- **Expérience Utilisateur (UX/UI) :** Remplacement de l'interface vieillissante par un tableau de bord épuré, réactif et accessible, respectant les standards **WCAG 2.1 AA** et parfaitement adapté aux écrans mobiles et ordinateurs.
- **Architecture logicielle :** Cloisonnement strict des accès, isolation du répertoire public (`DocumentRoot`), base de données SQLite performante avec journalisation d'audit transactionnelle, et mode démonstration interactif sans base de données.

---

## 2. Tableau Comparatif V1 vs V2

| Fonctionnalité / Critère | Version 1 (Historique) | Version 2 (Nouvelle Version) |
| :--- | :--- | :--- |
| **PHP Supporté** | PHP 5.6 / obsolète | **PHP 8.2+ moderne avec typage strict (`declare(strict_types=1)`)** |
| **Sécurité des Mots de Passe** | En clair dans la base (`mdp`) | **Hachage adaptatif `bcrypt` (coût 12)** |
| **Protection Base de Données** | Concaténations SQL vulnérables | **Requêtes 100% préparées PDO (émulation désactivée)** |
| **Contrôle d'Accès** | Pages accessibles sans authentification | **RBAC strict (`admin`, `agent`, `prestataire`) vérifié côté serveur** |
| **Cloisonnement Prestataires** | Tous voient et modifient tout | **Cloisonnement au niveau objet : un prestataire ne voit que ses rapports** |
| **Protection CSRF** | Aucune protection | **Jetons cryptographiques 256 bits systématiques sur tous les `POST`** |
| **Suppression / Cycle de vie** | Suppression physique directe sans confirmation | **Archivage logique avec contrôle de concurrence optimiste (`HTTP 409`)** |
| **Journal d'Audit** | Simple copie de ligne dans une table | **Audit trail immuable avec diffs JSON et rollback atomique** |
| **Structure Web** | Fichiers PHP et dumps SQL exposés à la racine | **Seul `public/` est accessible par le serveur web** |
| **En-têtes HTTP & Cookies** | Aucun en-tête de sécurité | **CSP stricte, HSTS, `X-Content-Type-Options`, cookie `__Host-gmispf`** |
| **Accessibilité & Mobile** | Non responsive, contrastes insuffisants | **Responsive 390px-1440px+, validé WCAG 2.1 AA (0 violation Axe)** |
| **Mode Démonstration** | Inexistant | **Mode démo interactif autonome en lecture seule (sans base de données)** |

---

## 3. Architecture Technique

Le projet est conçu pour être **ultra-léger, sans dépendance externe en production** (aucun framework lourd, aucun appel à un CDN distant).

```
GMISPF/
├── ci/ci.yml                     # Workflow CI prêt à installer dans .github/workflows/ (lint, tests unitaires, HTTP, navigateur)
├── .env.example                  # Modèle de variables d'environnement
├── app/                          # Logique métier & cœur applicatif (hors DocumentRoot)
│   ├── bootstrap.php             # Initialisation PDO, session, CSRF, utilitaires de sécurité
│   ├── auth.php                  # Gestion des utilisateurs, rôles, sessions et rate-limiting
│   ├── reports.php               # CRUD des interventions, validation, statistiques, audit
│   ├── ui.php                    # Helpers de rendu (badges, icônes SVG locales, formats de dates)
│   ├── notifications.php         # File d'attente e-mail et dialogue SMTP natif (V2.1)
│   ├── attachments.php           # Validation stricte et stockage des pièces jointes (V2.1)
│   ├── approval.php              # Circuit d'approbation hiérarchique et signature HMAC (V2.2)
│   ├── migrations.php            # Migrations incrémentales suivies dans schema_migrations
│   └── demo.php                  # Données fictives dynamiques pour le mode démonstration
├── bin/                          # Outils d'administration en ligne de commande
│   ├── demo.sh                   # Environnement de démonstration local jetable (base + comptes)
│   ├── console.php               # Init, utilisateurs, migrations, notifications
│   └── migrate_v1.php            # Script de migration depuis les dumps MySQL V1
├── database/
│   ├── schema.sql                # Schéma relationnel SQLite (tables, index, clés étrangères)
│   └── migrations/               # Migrations incrémentales (002 notifications, 003 pièces jointes, 004 approbations)
├── docs/
│   ├── FONT-LICENSE.txt          # Licence de la police Inter
│   ├── MIGRATION.md              # Procédure détaillée de migration depuis la V1
│   ├── SECURITY.md               # Architecture de sécurité et modèle de menaces
│   ├── TACHES_RESTANTES.md       # Tâches différées, limites et feuille de route
│   └── screenshots/              # Captures de référence (desktop 1440px, mobile 390px)
├── public/                       # Seul répertoire exposé au serveur Web (DocumentRoot)
│   ├── index.php                 # Contrôleur frontal unique
│   ├── router.php                # Routeur pour le serveur de développement local
│   ├── .htaccess                 # Règles de réécriture et restrictions d'accès Apache
│   └── assets/                   # Ressources statiques (CSS, JS, police Inter WOFF2, Favicon)
├── storage/                      # Données persistantes locales (hors DocumentRoot, chmod 700)
│   ├── app.sqlite                # Base de données SQLite opérationnelle
│   ├── signing.key               # Clé HMAC des signatures (générée 0600, jamais dans Git)
│   └── attachments/              # Photos et PDF téléversés (noms aléatoires, jamais dans Git)
├── tests/                        # Suites de tests automatisés
│   ├── unit.php                  # Tests unitaires métier, permissions et parsing PHP
│   ├── integration.py            # Tests d'intégration HTTP (sécurité, sessions, CSRF, rôles)
│   └── browser.mjs               # Tests navigateur & accessibilité WCAG (Playwright + Axe)
└── views/                        # Gabarits de présentation HTML/PHP avec échappement systématique
    ├── layout.php                # Shell applicatif (sidebar responsive, topbar, recherche)
    ├── dashboard.php             # Tableau de bord principal avec statistiques
    ├── reports.php               # Liste filtrable et paginée des interventions
    ├── form.php                  # Formulaire de création / édition avec validation
    ├── detail.php                # Fiche détaillée avec historique d'audit
    ├── login.php                 # Page d'authentification sécurisée
    ├── secondary.php             # Pages installations, historique, compte et aide
    ├── activity.php              # Fil d'activité réutilisable (complet ou compact)
    ├── table.php                 # Tableau des interventions réutilisable
    ├── input.php / select.php    # Champs de formulaire avec gestion d'erreurs
    └── error.php                 # Page d'erreur minimaliste (sans dépendance applicative)
```

---

## 4. Prérequis

- **PHP 8.2 ou supérieur** avec les extensions :
  - `pdo` et `pdo_sqlite`
  - `mbstring`
  - `json`
  - `session`
  - `filter`
- Serveur HTTP : **Apache 2.4+** (avec `mod_rewrite`) ou **Nginx 1.20+**
- Navigateur web moderne supportant CSS Grid et Flexbox

---

## 5. Démarrage Rapide (Environnement Local)

### 1. Configuration
Copiez le fichier d'exemple pour préparer les variables d'environnement :
```bash
cp .env.example .env
```

### 2. Initialiser la base de données
```bash
php bin/console.php init
```
La base SQLite est créée dans `storage/app.sqlite` avec les permissions adaptées (`0600`).
Sur une installation existante, appliquez le schéma incrémental avec `php bin/console.php migrate`.

### 3. Créer un compte administrateur
```bash
php bin/console.php user:create admin@beac.int "Super Administrateur" admin
```
*Le mot de passe vous est demandé sur l'entrée standard avec masquage de l'écho terminal (minimum 12 caractères).*

### 4. Lancer le serveur local
```bash
php -S 0.0.0.0:8080 -t public public/router.php
```
Accédez à l'application dans votre navigateur : `http://localhost:8080`.

### Alternative : environnement de démonstration jetable
Pour une prise en main immédiate, sans toucher à votre base :
```bash
./bin/demo.sh            # ou : PORT=9000 PHP_BIN=/chemin/php ./bin/demo.sh
```
Le script recrée une base SQLite jetable (`storage/demo/`), quatre comptes et douze interventions, puis affiche les identifiants. **Ne l'exécutez jamais sur une installation de production** : il remplace la base de démonstration à chaque lancement et active `APP_ENV=test`.

| Compte | Rôle | Mot de passe |
| :--- | :--- | :--- |
| `admin@beac.int` | Administrateur — accès complet | `Demo-BEAC-2026` |
| `agent@beac.int` | Agent technique — consultation, export | `Demo-BEAC-2026` |
| `prestataire@beac.int` | Prestataire — ses rapports uniquement | `Demo-BEAC-2026` |
| `sanitaire@beac.int` | Prestataire concurrent — cloisonnement | `Demo-BEAC-2026` |

Ce mode est distinct du mode démonstration public `APP_DEMO=1` (lecture seule, sans base) décrit à la section 10.

---

## 6. Déploiement en Production

### 1. Variables d'environnement
Dans votre environnement système ou votre configuration de VirtualHost :
```ini
APP_ENV=production
APP_HTTPS=1
APP_DEMO=0
APP_DB=/chemin/absolu/vers/GMISPF/storage/app.sqlite
```

### 2. Permissions sur les fichiers
```bash
# Propriété www-data (ou l'utilisateur de votre serveur web)
chown -R www-data:www-data /var/www/gmispf/storage
chmod 755 /var/www/gmispf
chmod 700 /var/www/gmispf/storage
chmod 600 /var/www/gmispf/storage/app.sqlite
```

### 3. Configuration Apache
Pointez **impérativement** le `DocumentRoot` sur le sous-dossier `public` :
```apache
<VirtualHost *:443>
    ServerName gmispf.beac.int
    DocumentRoot /var/www/gmispf/public

    SSLEngine on
    SSLCertificateFile /etc/ssl/certs/gmispf.crt
    SSLCertificateKeyFile /etc/ssl/private/gmispf.key

    <Directory /var/www/gmispf/public>
        AllowOverride All
        Require all granted
    </Directory>

    # Bloquer tout accès accidentel à la racine parente
    <Directory /var/www/gmispf>
        Require all denied
    </Directory>
    <Directory /var/www/gmispf/public>
        Require all granted
    </Directory>
</VirtualHost>
```

### 4. Configuration Nginx
```nginx
server {
    listen 443 ssl http2;
    server_name gmispf.beac.int;
    root /var/www/gmispf/public;
    index index.php;

    ssl_certificate /etc/ssl/certs/gmispf.crt;
    ssl_certificate_key /etc/ssl/private/gmispf.key;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param APP_ENV production;
        fastcgi_param APP_HTTPS 1;
        fastcgi_param APP_DEMO 0;
    }

    # Bloquer tout accès aux fichiers cachés
    location ~ /\. {
        deny all;
    }
}
```

---

## 7. Gestion des Utilisateurs et Rôles (CLI)

Toutes les opérations d'administration de comptes s'effectuent via l'outil en ligne de commande `bin/console.php` :

- **Lister les utilisateurs :**
  ```bash
  php bin/console.php user:list
  ```
- **Créer un utilisateur :**
  ```bash
  php bin/console.php user:create email@exemple.com "Nom Complet" [admin|agent|prestataire]
  ```
- **Réinitialiser un mot de passe (invalide immédiatement les sessions en cours) :**
  ```bash
  php bin/console.php user:password email@exemple.com
  ```
- **Désactiver un compte (révocation immédiate) :**
  ```bash
  php bin/console.php user:disable email@exemple.com
  ```
- **Exclure un compte des alertes e-mail :** ajouter `--no-notify` à `user:create`.
- **Appliquer les migrations de schéma :**
  ```bash
  php bin/console.php migrate
  ```
- **Traiter la file d'alertes e-mail (cron) :** voir la section 8.

### Matrice des Rôles et Permissions :
| Action | Administrateur (`admin`) | Agent Technique (`agent`) | Prestataire (`prestataire`) |
| :--- | :---: | :---: | :---: |
| Consulter le tableau de bord | Oui (Global) | Oui (Global) | Oui (Ses interventions) |
| Voir la liste des interventions | Oui (Toutes) | Oui (Toutes) | Oui (Ses interventions uniquement) |
| Rechercher & Filtrer | Oui | Oui | Oui (Périmètre restreint) |
| Créer une intervention | Oui | Non | Oui |
| Modifier une intervention | Oui (Toutes) | Non | Oui (Les siennes uniquement) |
| Soumettre une intervention résolue au circuit de validation | Oui | Non | Oui (Ses interventions uniquement) |
| Vérifier techniquement une soumission en attente | Non | Oui | Non |
| Valider et signer une intervention vérifiée | Oui | Non | Non |
| Rejeter ou rouvrir une intervention signée | Oui | Non | Non |
| Archiver une intervention | Oui (hors intervention signée) | Non | Non |
| Exporter les données (CSV) | Oui (Global) | Oui (Global) | Oui (Ses interventions) |
| Consulter le journal d'audit | Oui (Global) | Oui (Global) | Oui (Ses interventions) |

---

## 8. Notifications E-mail (V2.1)

Le système prévient par e-mail les personnes concernées sans jamais bloquer l'utilisateur :

| Événement | Destinataires |
| :--- | :--- |
| Intervention créée avec la priorité **Urgente**, ou reprise en urgence | Tous les comptes `admin` et `agent` actifs |
| Intervention **Urgente** passée au statut **Résolue** | Le prestataire propriétaire du rapport |

**Principes de conception**
- **La base est la source de vérité :** chaque alerte est empilée dans la table `notifications` *dans la même transaction* que le rapport. Un relais injoignable ne perd aucune alerte et ne fait jamais échouer l'enregistrement.
- **Envoi différé par cron :** l'envoi n'a jamais lieu pendant une requête web (`php bin/console.php notify:send`).
- **Sans dépendance :** dialogue SMTP natif (`EHLO`, `STARTTLS`, `AUTH LOGIN`, `MAIL/RCPT/DATA`) avec vérification stricte des certificats TLS. Aucune bibliothèque tierce.
- **Désactivé par défaut :** sans `SMTP_HOST`, rien n'est envoyé ni empilé.
- **Désinscription par compte :** `notify = 0` (option `--no-notify` de `user:create`) exclut un compte des alertes.

**Configuration**
```ini
SMTP_HOST=smtp.beac.int
SMTP_PORT=587
SMTP_SECURE=tls        # tls (STARTTLS) | ssl (465) | none (relais interne)
SMTP_FROM=gmispf@beac.int
SMTP_FROM_NAME=GMISPF BEAC Bafoussam
SMTP_USER=             # laisser vide pour un relais sans authentification
SMTP_PASS=
SMTP_TIMEOUT=10
```

**Exploitation**
```bash
php bin/console.php migrate          # applique les migrations en attente (idempotent)
php bin/console.php notify:status    # état de la file et dernières erreurs
php bin/console.php notify:send 25   # envoie jusqu'à 25 messages ; sortie ≠ 0 si échec
```
Tâche cron recommandée (toutes les 5 minutes) :
```cron
*/5 * * * * cd /var/www/gmispf && php bin/console.php notify:send 50 >> /var/log/gmispf-notify.log 2>&1
```

Un message est réessayé jusqu'à **5 tentatives** ; au-delà il reste `pending` et la commande `notify:send` continue de sortir en erreur tant que la file n'est pas assainie (visible dans `notify:status`), afin qu'un incident passe rarement inaperçu.

---

## 9. Pièces Jointes (V2.1)

Chaque intervention peut porter jusqu'à **8 pièces jointes** : photos du constat (JPEG/PNG) et documents PDF (devis, bons de commande), **5 Mo maximum par fichier**.

**Défenses appliquées** (détail dans `docs/SECURITY.md`)
- **Type réel vérifié** par `finfo` + signature binaire ; l'extension et le `Content-Type` envoyés par le navigateur sont ignorés.
- **Images** : `getimagesize` impose un fichier décodable et des dimensions entre 16 px et 12 000 px.
- **PDF** : refus si le document contient `/JavaScript`, `/JS`, `/Launch`, `/OpenAction`, `/EmbeddedFile` ou `/RichMedia`.
- **Nom sur disque aléatoire** (32 caractères hexadécimaux) : aucun nom fourni par l'utilisateur n'atteint le système de fichiers.
- **Hors DocumentRoot** : `storage/attachments/<id_rapport>/`, permissions `0750`/`0640`.
- **Jamais servis par le serveur web** : la lecture passe par `?page=attachment&id=N`, qui réapplique le cloisonnement objet (un prestataire ne voit que ses rapports) puis répond avec `nosniff`, `no-store` et `Content-Disposition` contrôlé.

**Exploitation**
```bash
php bin/console.php migrate                    # crée la table report_attachments
# Emplacement facultatif, hors du dépôt :
# APP_ATTACH=/var/lib/gmispf/attachments
```
Sauvegarde : ajoutez `storage/attachments/` à la sauvegarde quotidienne (les noms de fichiers sont référencés dans la table `report_attachments`).

---

## 10. Circuit d'Approbation et Signature Électronique (V2.2)

Une intervention **résolue** suit un circuit hiérarchique à trois signatures, conservé dans la table `report_approvals` (source de vérité) et reflété dans `reports.approval_state` pour les listes et filtres SQL.

| Étape | État | Qui agit | Condition |
| :--- | :--- | :--- | :--- |
| Soumission | `pending` (« À vérifier ») | Prestataire propriétaire ou administrateur | Statut du rapport = **Résolue** |
| Vérification technique | `verified` | Agent technique uniquement | Demande en attente |
| Validation et signature | `approved` (« Validée et signée ») | Administrateur uniquement | Demande vérifiée |
| Rejet | `rejected` | Administrateur | À tout moment avant signature, **motif obligatoire** |
| Réouverture | `rejected` | Administrateur | Sur une intervention signée, **motif obligatoire** |

**Règles de conception**
- **Une seule action par rôle et par étape :** l'agent ne peut pas signer, l'administrateur ne réalise pas la vérification technique, un prestataire ne peut ni vérifier ni signer, et nul ne peut agir sur le rapport d'un autre prestataire.
- **Signature HMAC-SHA256 :** chaque décision est scellée par un HMAC calculé sur `rapport | version | état | auteur | empreinte du contenu`. La clé provient de `APP_SIGNING_KEY` ; à défaut, une clé locale est générée une seule fois dans `storage/signing.key` (`0600`, jamais dans Git).
- **Altération détectée :** toute modification de l'historique en base invalide la vérification et affiche un avertissement « Signature altérée » sur la fiche.
- **Verrouillage après signature :** une intervention validée et signée n'est plus modifiable, ni par son auteur, ni par un administrateur, et ne peut être archiver tant qu'elle n'a pas été rouverte avec un motif.
- **Invalidation sur modification :** toute édition d'une intervention en attente ou vérifiée enregistre un rejet explicite (« Soumission invalidée par une modification du rapport ») ; l'auteur doit la re-soumettre.
- **Concurrence optimiste :** chaque décision exige la version courante du rapport ; une version périmée renvoie `409`.
- **Traçabilité :** chaque décision est horodatée, attribuée à son auteur et inscrite dans le journal `audit`. L'empreinte HMAC tronquée (16 caractères) est affichée dans la frise chronologique de la fiche.

**Exploitation**
```bash
php bin/console.php migrate          # crée la table report_approvals et les colonnes d'état
# Clé de signature (recommandé en production) :
# APP_SIGNING_KEY=<chaîne aléatoire d'au moins 32 caractères>
```
Sans `APP_SIGNING_KEY`, la clé est générée automatiquement dans `storage/signing.key`. **Sauvegardez cette clé** avec la base : sans elle, les signatures historiques ne peuvent plus être vérifiées.

---

## 11. Mode Démonstration (Aperçu)

L'application inclut un mode démonstration intégré (`APP_DEMO=1`) :
- Il permet de visualiser et d'interagir avec l'interface via 42 rapports fictifs générés à la volée.
- **Aucune base de données requise :** Les données réelles ne sont jamais touchées.
- **Lecture seule stricte :** Toute tentative de création, modification ou suppression est rejetée avec un code `HTTP 403`.
- **Protection en production :** Même si `APP_DEMO=1` est configuré, dès que `APP_ENV=production`, l'accès requiert obligatoirement une authentification réelle.

---

## 12. Tests et Assurance Qualité

Le projet dispose d'une couverture de tests automatisés sans dépendance externe lourde :

### Tests unitaires & logique métier (PHP)
```bash
php tests/unit.php
```
*Vérifie 177 assertions : circuit d'approbation (rôles, machine à états, anti-rejeu 409, HMAC, détection d'altération, verrouillage après signature, invalidation sur modification), validation des pièces jointes (path traversal, faux PNG, PDF actif, taille),  validation de formulaire, échappement HTML, règles RBAC, contrôle de concurrence 409, transactions et rollback, limitation de débit, dialogue SMTP simulé (STARTTLS, AUTH LOGIN, dot-stuffing, erreurs assainies), file de notifications et migrations.*

### Tests d'intégration HTTP (Python)
```bash
python3 tests/integration.py
```
*Vérifie 186 assertions sur un serveur réel temporaire : parcours d'approbation complet soumission → vérification → signature → réouverture, refus par rôle, verrouillage en écriture après signature, détection d'une signature altérée, téléversement multipart, cloisonnement des pièces jointes, refus CSRF, cycle de session, protection CSRF, en-têtes HTTP de sécurité, tentative d'injection SQL/XSS stockée, neutralisation des formules CSV, cloisonnement multi-utilisateurs, empilement transactionnel des alertes urgentes et résolues, et comportement du cron `notify:send` face à un relais injoignable.*

### Tests navigateur & accessibilité (Playwright + Axe)
```bash
npm ci
npx playwright install chromium --with-deps
APP_ENV=test APP_DEMO=1 APP_HTTPS=0 php -S 127.0.0.1:8080 -t public public/router.php &
BASE_URL=http://127.0.0.1:8080 npm run test:ui
```
*Vérifie l'absence totale de violation WCAG 2.1 AA (Axe Core), l'absence de débordement horizontal sur 390px (mobile) et 1440px (desktop), et l'interaction avec les filtres, le menu et l'export. Ce test s'exécute uniquement contre le serveur de démonstration en lecture seule.*

### Intégration continue (GitHub Actions)
> ⚠️ **Installation en une étape par le propriétaire du dépôt.** Le workflow est prêt dans le dossier `ci/` du dépôt ; il n'a pas encore été publié dans `.github/workflows/`, car un jeton GitHub sans permission `workflows` ne peut pas créer ce fichier. Pour l'activer :
> ```bash
> mkdir -p .github/workflows && cp ci/ci.yml .github/workflows/ci.yml
> git add .github/workflows/ci.yml && git commit -m "ci: enable GitHub Actions" && git push
> ```
> Puis, dans **Settings → Branches**, exiger que la vérification `CI` soit verte avant tout merge sur `main`.

Une fois installé, le workflow s'exécute sur chaque `push` et chaque pull request et comporte deux tâches :

| Tâche | Contenu |
| :--- | :--- |
| **`test`** | Lint syntaxique de tous les fichiers PHP (`php -l`), garde-fou d'isolation du `DocumentRoot` (`public/` ne doit contenir que `index.php` et `router.php`, ni base, ni `.env`, ni archive), tests unitaires (177 assertions), tests HTTP d'intégration (186 assertions). |
| **`browser-tests`** | Après succès de `test` : installation de Playwright/Chromium, démarrage du serveur de démonstration et exécution des tests navigateur, responsive et accessibilité WCAG (`tests/browser.mjs`). |

Les actions tierces sont épinglées par empreinte de commit (SHA) pour prévenir toute attaque par retag.

---

## 13. Avertissement de Sécurité sur l'Historique Git

> **Important :** L'ancienne version du projet stockait des identifiants et des sauvegardes SQL en clair dans ses commits initiaux (`dfa9761a...`). Bien que ces fichiers aient été supprimés de la branche active de la V2, **tout mot de passe ou compte ayant figuré dans l'ancien historique doit être immédiatement changé et révoqué**.

---

## 14. Tâches Restantes et Feuille de Route (V2.2+)

Un document d'audit dédié recense exhaustivement les tâches différées, les limites actuelles et la feuille de route :
👉 **[Consulter le document complet : docs/TACHES_RESTANTES.md](docs/TACHES_RESTANTES.md)**

### Résumé des tâches différées pour la V2.2 / V3 :
1. **Notifications SMS / temps réel :** le relais SMTP est configuré (V2.1) ; reste un canal SMS ou push nécessitant une passerelle externe.
2. **Analyse antivirus asynchrone des pièces jointes :** les pièces jointes sont déjà validées par type réel et signature binaire (V2.1) ; reste un moteur antivirus externe et la purge EXIF.
3. **Authentification 2FA / TOTP & LDAP :** Extension pour l'intégration à l'annuaire d'entreprise Active Directory de la BEAC.
4. **Gestion de stock avancée :** Suivi quantitatif et valorisation financière du matériel.
5. **Support multi-SGBD (PostgreSQL / MySQL) :** abstraction PDO pour un déploiement centralisé à Yaoundé.
6. **Purge définitive de l'historique Git :** Élimination définitive des anciens secrets du commit initial de 2022 via `git-filter-repo` (nécessite les droits d'administration du propriétaire sur GitHub).
