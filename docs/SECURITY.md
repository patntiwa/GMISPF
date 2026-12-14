# Politique et Architecture de Sécurité — GMISPF V2

## 1. Principes et Avertissement Préalable

> **Transparence sur la sécurité :** Bien que cette version 2 ait été conçue pour éliminer l'ensemble des vulnérabilités critiques identifiées dans la version 1, **aucun système informatique ne peut prétendre garantir une absence absolue de failles (« zéro faille »)**. La sécurité repose sur une défense en profondeur, des tests rigoureux, une configuration d'hébergement durcie (HTTPS obligatoire) et des audits réguliers.

### Avertissement impératif sur l'historique Git
Dans l'ancienne version V1 du projet, des fichiers contenant des identifiants en clair et des sauvegardes SQL (`gmispf.sql`, `connexion.php`, etc.) ont été committés. Même si ces fichiers ont été retirés de l'arbre de travail actif de la V2, **l'historique Git conserve ces données**.
- **Action requise :** Tous les identifiants, mots de passe et adresses e-mail figurant dans l'ancien historique doivent être considérés comme compromis et immédiatement révoqués ou renouvelés.
- Si le dépôt doit devenir public, nettoyez l'historique avec `git-filter-repo` ou `BFG Repo-Cleaner`, ou recréez un historique propre à partir de la branche V2.

---

## 2. Défense en Profondeur : Mesures Mises en Œuvre

### 2.1 Isolation du système de fichiers (DocumentRoot)
- Seul le dossier `public/` doit être servi par Apache ou Nginx.
- Tous les fichiers applicatifs (`app/`), le schéma SQL (`database/`), la base de données SQLite (`storage/app.sqlite`), les scripts d'administration (`bin/`) et les tests (`tests/`) se trouvent **en dehors du DocumentRoot**.
- Des fichiers `.htaccess` de blocage (`Require all denied`) protègent la racine et le répertoire `storage/` contre les mauvaises configurations serveur.

### 2.2 Authentification et Gestion des Sessions
- **Hachage des mots de passe :** Algorithme `bcrypt` (coût 12) via `password_hash()`. Aucun mot de passe en clair ou faiblement haché (MD5/SHA1).
- **Règles de mot de passe :** Minimum 12 caractères, maximum 72 octets (limite bcrypt), vérification d'encodage UTF-8.
- **Régénération de session :** `session_regenerate_id(true)` systématique lors de la connexion pour empêcher la fixation de session.
- **Cookies de session :**
  - En production (HTTPS) : préfixe `__Host-gmispf`, attributs `Secure`, `HttpOnly`, `SameSite=Lax`.
  - En développement local : cookie `gmispf_dev`, `HttpOnly`, `SameSite=Lax`.
- **Délai d'inactivité et durée maximale :** Expiration après 30 minutes d'inactivité, session invalidée au bout de 8 heures maximum.
- **Révocation centralisée :** Incrément de `auth_version` en base lors d'un changement de mot de passe ou désactivation d'un compte (`active = 0`), invalidant instantanément toutes les sessions actives existantes.

### 2.3 Protection Anti-Force Brute (Rate Limiting)
- Table dédiée `login_limits` nettoyée automatiquement.
- Limitation par compte : 5 échecs consécutifs par adresse e-mail sur une fenêtre glissante de 15 minutes.
- Limitation par adresse IP : 25 échecs par IP sur 15 minutes pour contrer les attaques par pulvérisation (*password spraying*).
- Réponse normalisée : code HTTP `429 Too Many Requests` avec en-tête `Retry-After: 900`. Message d'erreur générique lors des échecs pour éviter l'énumération d'utilisateurs.

### 2.4 Protection contre les Injections SQL
- Utilisation exclusive de requêtes préparées PDO SQLite (`ATTR_EMULATE_PREPARES => false`).
- Aucun paramètre utilisateur n'est concaténé dans les requêtes SQL.
- Les identifiants (`id`, `owner_id`, `version`) sont strictement typés en entiers (`(int)`).
- Les filtres et critères sont validés par des listes blanches strictes d'énumérations (`CATEGORIES`, `PRIORITIES`, `STATUSES`).

### 2.5 Protection contre le Cross-Site Scripting (XSS)
- Fonction d'échappement universelle `e()` appliquée systématiquement à toute sortie utilisateur :
  `htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
- Tous les scripts JavaScript sont hébergés localement dans `public/assets/app.js` (aucun script inline non contrôlé, aucune dépendance CDN externe).

### 2.6 Protection CSRF (Cross-Site Request Forgery)
- Génération d'un jeton aléatoire cryptographique de 256 bits (`random_bytes(32)`) stocké en session.
- Contrôle obligatoire sur chaque requête HTTP modifiante (`POST`) avec comparaison en temps constant (`hash_equals`).
- Déconnexion gérée obligatoirement par requête POST protégée par CSRF (pas de déconnexion par simple lien `GET`).

### 2.7 Contrôle d'Accès Basé sur les Rôles (RBAC) & Cloisonnement
- **Administrateur (`admin`) :** Supervision globale, création, modification, archivage, export et consultation de l'ensemble des interventions.
- **Agent technique (`agent`) :** Consultation en lecture seule de l'ensemble des interventions, filtres et export CSV. Interdiction formelle de création, modification ou archivage.
- **Prestataire (`prestataire`) :** Création d'interventions, modification **uniquement** des interventions dont il est le propriétaire. Cloisonnement strict au niveau objet : un prestataire ne peut ni lire, ni modifier, ni archiver une intervention appartenant à un autre prestataire (réponse HTTP 404).

### 2.8 Contrôle de Concurrence Optimiste
- Champ `version` incrémenté à chaque mise à jour.
- Si deux utilisateurs tentent de modifier ou d'archiver la même intervention simultanément, le deuxième utilisateur reçoit une réponse HTTP `409 Conflict`, empêchant l'écrasement silencieux de données.

### 2.9 En-têtes HTTP de Sécurité
- `Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'`
- `X-Content-Type-Options: nosniff`
- `Referrer-Policy: same-origin`
- `Permissions-Policy: camera=(), microphone=(), geolocation=()`
- `Strict-Transport-Security: max-age=31536000` (activé en production HTTPS)
- `Cache-Control: no-store, private` sur toutes les pages authentifiées
- Suppression de l'en-tête `X-Powered-By`

### 2.10 Protection des Exports CSV
- Préfixe d'apostrophe (`'`) ajouté automatiquement sur toute cellule débutant par un caractère interprétable comme formule par Excel ou Calc (`=`, `+`, `-`, `@`, tabulation, retour chariot).
- Export limité à 5000 lignes pour éviter la saturation mémoire.

### 2.11 Traçabilité et Audit Trail
- Table `audit` enregistrant chaque création, modification ou archivage d'intervention avec :
  - `report_id`, `user_id`, `action`, `title`, `changes` (diff JSON), `created_at`.
- Transaction atomique : si l'écriture de l'audit échoue, l'opération sur le rapport est annulée (*rollback*).

---

## 3. Bonnes Pratiques pour le Déploiement en Production

1. **Activer HTTPS obligatoirement** avec un certificat valide (Let's Encrypt ou autorité d'entreprise).
2. **Configurer les variables d'environnement dans le serveur Web :**
   - `APP_ENV=production`
   - `APP_HTTPS=1`
   - `APP_DEMO=0`
   - Ne jamais définir `APP_DEMO_HINT` (réservé à `bin/demo.sh`).

> **Note sur `frame-ancestors` :** en production, l'en-tête CSP vaut `frame-ancestors 'none'`. Hors production, `public/index.php` autorise les origines `https://arena.ai`, `https://*.arena.ai` et `https://*.e2b.app` afin qu'un aperçu de sandbox puisse afficher l'application ; cette exception est **impossible** dès que `APP_ENV=production`, et un test d'intégration le vérifie.
3. **Restreindre les droits sur le système de fichiers :**
   ```bash
   chmod 755 /var/www/gmispf
   chmod 700 /var/www/gmispf/storage
   chmod 600 /var/www/gmispf/storage/app.sqlite
   chown -R www-data:www-data /var/www/gmispf/storage
   # Pièces jointes : dossier non listable, fichiers non exécutables
   chmod 750 /var/www/gmispf/storage/attachments
   find /var/www/gmispf/storage/attachments -type f -exec chmod 640 {} +
   ```
4. **Effectuer des sauvegardes régulières :**
   Utilisez la commande SQLite en ligne pour des sauvegardes cohérentes à chaud :
   ```bash
   sqlite3 /var/www/gmispf/storage/app.sqlite ".backup '/var/backups/gmispf_$(date +%F).sqlite'"
   ```

---

## 4. Notifications E-mail : Surface de Risque et Contre-mesures (V2.1)

| Risque | Contre-mesure appliquée |
| :--- | :--- |
| **Injection d'en-têtes SMTP** (CRLF dans un titre de rapport) | Sujet et corps passent par `smtp_encode_header()` / `smtp_build_message()` ; tout `\r` ou `\n` est neutralisé et les valeurs sont bornées (200 / 20 000 caractères). |
| **Interception du mot de passe SMTP** | `SMTP_PASS` n'est lu que depuis l'environnement (jamais dans la base, les logs ou l'interface). Le dialogue n'est authentifié (`AUTH LOGIN`) qu'après `STARTTLS`, avec vérification stricte des certificats (`verify_peer`, `verify_peer_name`, SNI). `SMTP_SECURE=none` doit être réservé à un relais interne de confiance. |
| **Fuite d'informations via les erreurs SMTP** | Seul le code numérique de la réponse est journalisé (`Étape SMTP DATA refusée (code 552)`). Le texte du serveur, `$errstr` réseau et la trace ne sont jamais exposés ni stockés. |
| **Déni de service par relais lent** | Le dialogue n'a lieu qu'en CLI (cron), jamais dans une requête web ; `SMTP_TIMEOUT` borne chaque phase et la file est limitée (`notify:send 50`). |
| **Perte d'alerte** | Empilement dans la même transaction que le rapport, 5 tentatives, file inspectable (`notify:status`) ; `notify:send` sort en erreur tant que des messages abandonnés subsistent. |
| **Diffusion excessive d'informations techniques** | Le corps de l'e-mail se limite à la référence, l'intitulé, l'emplacement, l'installation, la priorité, le statut et la pièce concernée. Aucune observation, aucun nom d'agent, aucune donnée d'authentification. |
| **Envoi non sollicité** | Les comptes se désinscrivent par `notify = 0` (`user:create --no-notify`). Les comptes désactivés ne reçoivent rien. |

En-têtes ajoutés aux messages : `Auto-Submitted: auto-generated` et un `Message-ID` unique, pour éviter les boucles de réponse automatique.

---

## 5. Pièces Jointes : Surface de Risque et Contre-mesures (V2.1)

| Risque | Contre-mesure appliquée |
| :--- | :--- |
| **Téléversement de code exécutable** (`.php`, `.phtml`, `.svg` scripté) | Liste blanche de trois types, vérifiée par `finfo` (type MIME réel) **et** par signature binaire. Une extension renommée ne suffit pas : un `<?php … ?>` présenté comme `image/png` est refusé. |
| **Image piégée** (bombe de décompression, fichier tronqué) | `getimagesize` impose un décodage réussi et des dimensions entre 16 px et 12 000 px ; la taille est plafonnée à 5 Mo avant toute lecture. |
| **PDF à contenu actif** | Refus de `/JavaScript`, `/JS`, `/Launch`, `/OpenAction`, `/EmbeddedFile`, `/RichMedia`. |
| **Traversée de chemin / écrasement de fichier** | Aucun nom utilisateur n'atteint le disque : le nom stocké est `bin2hex(random_bytes(16))`. `attachment_path()` revalide le motif `^[a-f0-9]{32}\.(jpg|png|pdf)$` avant toute lecture. |
| **Exécution par le serveur web** | Stockage dans `storage/attachments/`, hors `DocumentRoot`, permissions `0750`/`0640`. Aucune URL statique ne correspond à ce dossier. |
| **Fuite entre prestataires** | Le téléchargement passe par `?page=attachment&id=N` : le rapport parent est rechargé, `can_view()` réappliqué, et l'absence de droit renvoie `404` (pas d'oracle d'existence). |
| **XSS via le fichier servi** | `X-Content-Type-Options: nosniff`, `Content-Type` issu de la base, `Content-Disposition` assaini (guillemets, antislashs et caractères non ASCII remplacés), `Cache-Control: private, no-store`. |
| **Saturation de stockage** | 5 Mo par fichier, 8 fichiers par rapport, corps de requête limité à 44 Mo, et rejet de tout fichier vide. |
| **Suppression** | Réservée au propriétaire du rapport et à l'administrateur, journalisée dans `audit`, avec suppression atomique de la ligne puis du fichier. |

**Contrôle HTTP réel :** `tests/integration.py` téléverse un PNG valide, un faux PNG contenant du PHP et un PDF à JavaScript, puis vérifie les réponses 303/422/404 par rôle (propriétaire, autre prestataire, agent, invité).

---

## 6. Circuit d'Approbation et Signature Électronique : Surface de Risque et Contre-mesures (V2.2)

| Risque | Contre-mesure appliquée |
| :--- | :--- |
| **Usurpation d'une décision** (un prestataire se valide lui-même, un agent signe à la place de l'administrateur) | `approval_actions()` détermine, côté serveur, la liste exacte des actions autorisées pour le rôle et l'état courant ; `approval_submit()` et `approval_decide()` refusent toute action hors liste (`Accès refusé.`, HTTP 403). Les tests HTTP couvrent chaque combinaison rôle × action. |
| **Altération de l'historique des décisions en base** | Chaque décision porte un HMAC-SHA256 calculé sur `rapport \| version \| état \| auteur \| empreinte du contenu`. `approval_chain_valid()` recalcule toutes les signatures ; toute divergence affiche « Signature altérée » sur la fiche. |
| **Fuite ou mauvaise gestion de la clé de signature** | La clé est lue dans `APP_SIGNING_KEY` (environnement) ou générée localement dans `storage/signing.key`, hors `DocumentRoot`, permissions `0600` et ignorée par Git. Le HMAC n'est jamais affiché en clair dans l'interface (empreinte tronquée à 16 caractères). |
| **Rejeu d'une décision après modification du rapport** | Chaque transition exige la version courante du rapport (`UPDATE … WHERE id = ? AND version = ?`) ; une version périmée renvoie `409`. Toute édition d'un rapport en attente ou vérifié enregistre automatiquement un rejet d'invalidation. |
| **Modification silencieuse d'une intervention signée** | `report_locked()` interdit toute édition, tout ajout ou retrait de pièce jointe et tout archivage dès que l'état est `approved`. Seule une réouverture explicite par un administrateur, avec motif obligatoire, débloque le rapport ; l'événement est journalisé dans `audit`. |
| **Rejet sans justification / commentaire piégé** | Un motif non vide est exigé pour rejeter ou rouvrir ; le commentaire est borné à 500 caractères, normalisé (CRLF → LF) et débarrassé des caractères de contrôle. |
| **Oracle d'existence sur le circuit d'un tiers** | Un prestataire non propriétaire reçoit `404` avant même d'atteindre la logique d'approbation (même règle de cloisonnement objet que la fiche). |
| **XSS via les commentaires de décision** | Tous les champs (note, nom d'auteur, rôle, libellé d'état) sont échappés par `e()` dans `views/detail.php`. |
| **Traçabilité** | Chaque décision est inscrite dans `audit` (soumission, vérification, signature, rejet, réouverture) avec son auteur et son horodatage. |

**Contrôle HTTP réel :** `tests/integration.py` déroule le cycle complet (soumission prestataire → vérification agent → signature administrateur → réouverture), vérifie les refus par rôle (403), le verrouillage après signature, le refus d'un motif vide (`409`), la détection d'une signature altérée et l'invalidation sur modification.
