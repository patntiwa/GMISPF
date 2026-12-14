# Document de Suivi : Tâches Non Réalisées, Périmètre Différé et Feuille de Route (V2.2+)

**Projet : GMISPF (Gestion de la Maintenance des Installations Sanitaires, Plomberie et Forage — BEAC Bafoussam)**

Ce document recense de manière exhaustive et transparente l'ensemble des **tâches non réalisées dans cette version 2.0**, les fonctionnalités différées, les limites actuelles du système ainsi que la feuille de route recommandée pour les évolutions futures.

---

## 1. Synthèse de l'Existant (Socle V2 Réalisé à 100%)

Pour rappel, la refonte V2 a intégralement livré :
- **Architecture technique moderne :** Passage à PHP 8.2+ strict, isolation du DocumentRoot dans `public/`, architecture MVC légère sans framework lourd.
- **Sécurité en profondeur :** Hachage des mots de passe en `bcrypt` (coût 12), requêtes 100% préparées PDO, protection CSRF systématique, échappement contextuel universel (XSS), limitation de débit anti-force brute (par compte et par IP avec retour HTTP 429), en-têtes HTTP durcis (CSP, HSTS, no-sniff, anti-clickjacking) et cookies sécurisés `__Host-`.
- **Modèle de droits (RBAC) :** 3 rôles distincts (`admin`, `agent`, `prestataire`) avec cloisonnement strict au niveau objet pour les prestataires.
- **Expérience utilisateur (UX/UI) :** Tableau de bord réactif (desktop et mobile 390px-1440px+), graphiques synthétiques natifs, recherche avec raccourci `/`, filtres dynamiques, conformité **WCAG 2.1 AA** (0 violation Axe Core).
- **Mode Démonstration :** Environnement d'aperçu dynamique de 42 rapports fictifs en lecture seule, totalement découplé de la base de données.
- **Outils d'exploitation :** Console d'administration CLI (`bin/console.php`), outil de migration depuis les anciens dumps MySQL (`bin/migrate_v1.php`).
- **Suites de tests automatisés :** 177 assertions unitaires PHP, 186 assertions d'intégration HTTP (Python) et tests navigateur Playwright (responsive 390px/1440px + WCAG 2.1 AA).
- **Circuit d'approbation hiérarchique et signature électronique (V2.2, livré) :** cycle Soumise → Vérifiée par un agent technique → Validée et signée par un administrateur, rejet ou réouverture motivés, signature HMAC-SHA256 par décision (`APP_SIGNING_KEY` ou `storage/signing.key`), détection d'altération, verrouillage en écriture des interventions signées, invalidation automatique sur modification, concurrence optimiste obligatoire. Voir README §10.
- **Pièces jointes sécurisées (V2.1, livré) :** photos JPEG/PNG et PDF (8 par rapport, 5 Mo), validation du contenu réel, stockage hors DocumentRoot à noms aléatoires, contrôle d'accès objet au téléchargement.
- **Notifications e-mail (V2.1, livré) :** File d'attente persistante (`notifications`), alertes aux administrateurs/agents lors d'une urgence et au prestataire lors de la résolution, dialogue SMTP natif (`STARTTLS`, `AUTH LOGIN`, vérification TLS), envoi différé par cron (`notify:send`), désinscription par compte. Voir README §8.
- **Intégration continue :** Workflow GitHub Actions complet fourni dans `ci/ci.yml` (à copier dans `.github/workflows/` pour l'activer) : lint PHP, garde-fou d'isolation du `DocumentRoot`, tests unitaires, tests HTTP, puis tests navigateur et accessibilité, avec actions tierces épinglées par SHA.

---

## 2. Inventaire des Tâches Non Réalisées et Fonctionnalités Différées

Les éléments ci-dessous n'ont pas été inclus dans le périmètre de la V2.0, soit parce qu'ils nécessitent des composants d'infrastructure externes spécifiques à la BEAC (serveur SMTP, annuaire LDAP, passerelle SMS), soit parce qu'ils dépassaient le cadre de la refonte du socle fonctionnel existant.

### 2.1 Notifications Externes en Temps Réel (E-mail SMTP & SMS)

- **État actuel — e-mail livré en V2.1 :** chaque rapport urgent crée une alerte e-mail pour les administrateurs et agents actifs ; la résolution d'une urgence notifie son propriétaire. Les alertes sont empilées dans la table `notifications` dans la transaction du rapport, puis transmises par le cron `php bin/console.php notify:send`. Un relais injoignable ne perd aucun message (5 tentatives, puis file visible dans `notify:status`).
- **Ce qui reste à faire :**
  - **Rattachement au relais réel de la BEAC :** l'agent d'exploitation doit fournir les paramètres `SMTP_*` (relais interne, éventuelle authentification) et autoriser les flux sortants vers ce relais à travers le pare-feu bancaire. Tant que `SMTP_HOST` est vide, les alertes sont désactivées.
  - **Notifications SMS :** non couvertes. Aucune passerelle SMS locale n'existe ; le canal reste à définir avec la BEAC.
  - **Alertes immédiates :** l'envoi dépend de la fréquence du cron (5 minutes recommandées). Une notification « temps réel » nécessiterait un service de file (Redis/beanstalkd) hors périmètre actuel.
- **Plan pour la V2.2 (optionnel) :** ajouter un canal push/navigateur ou un service de file asynchrone si le volume d'alertes devient important.

### 2.2 Téléversement Sécurisé de Pièces Jointes et Photos

- **État actuel — livré en V2.1 :** chaque intervention accepte jusqu'à 8 pièces jointes (JPEG, PNG, PDF), 5 Mo par fichier. Type réel vérifié par `finfo` + signature binaire, images décodées par `getimagesize`, PDF à contenu actif refusés, noms de fichiers aléatoires sur disque, stockage hors `DocumentRoot` (`storage/attachments`), permissions `0750`/`0640`, et lecture exclusivement via un contrôleur qui réapplique le cloisonnement objet.
- **Ce qui reste à faire :**
  - **Analyse antivirus :** aucune passerelle ClamAV/antivirus n'est disponible dans l'environnement actuel. Les contrôles structurels (signatures, décodage, refus du PDF actif) ne remplacent pas une analyse antivirus.
  - **Nettoyage des métadonnées EXIF :** les coordonnées GPS des photos peuvent subsister. Un retraitement `imagick` est possible mais ré-encode les images et n'a pas été activé pour préserver la preuve technique.
  - **Quota disque :** pas de plafond global par agence ; la surveillance de l'espace disque reste une tâche d'exploitation.
- **Plan pour la V2.2 :** brancher une analyse antivirus asynchrone (file `notifications`-like) et un retraitement EXIF configurable.

### 2.3 Authentification Multi-Facteurs (2FA / TOTP) et Annuaire d'Entreprise (LDAP / Active Directory)
- **État actuel :** Authentification par mot de passe fort (minimum 12 caractères, hachage bcrypt coût 12) avec protection anti-force brute.
- **Ce qui n'est pas fait :** Pas de second facteur d'authentification (Google Authenticator, code TOTP) ni de délégation d'authentification sur l'Active Directory de la BEAC.
- **Raison :** Complexité d'infrastructure nécessitant la mise en place d'une autorité de synchronisation avec le réseau informatique bancaire de la BEAC.
- **Plan pour la V2.2 :**
  - Intégrer une extension TOTP (RFC 6238) avec génération de QR Code pour les comptes administrateurs.
  - Option d'authentification via protocole LDAP / LDAPS pour lier les comptes des agents techniques à l'annuaire d'entreprise.

### 2.4 Module Avancé de Gestion de Stock des Pièces de Rechange
- **État actuel :** Le champ `part` permet de consigner textuellement la pièce concernée par l'intervention (ex. « Joint torique 20x27 », « Raccord PVC 50 », « Pompe immergée »).
- **Ce qui n'est pas fait :** Pas d'inventaire quantitatif en temps réel, pas de gestion d'entrées/sorties de stock, pas d'alerte de stock critique, pas de valorisation financière du matériel.
- **Raison :** L'application originale GMISPF était un outil de rapport de maintenance et non un progiciel de gestion intégrée (ERP) de stock.
- **Plan pour la V3 :**
  - Table `parts_catalog` (référence, désignation, catégorie, stock_actuel, stock_minimum, coût_unitaire).
  - Décrémentation automatique du stock lors de la clôture d'une intervention.

### 2.5 Workflow d'Approbation Hiérarchique et Signature Électronique
- **État actuel — livré en V2.2 :** circuit formel soumission (prestataire propriétaire ou administrateur) → vérification technique (agent) → validation et signature (administrateur), rejet ou réouverture motivés, signature HMAC-SHA256 par décision, détection d'altération, verrouillage après signature et invalidation sur modification. Voir README §10 et `docs/SECURITY.md` §6.
- **Ce qui reste possible en V3 :** horodatage qualifié externe (TSA RFC 3161) et signature de personne morale nécessitant une infrastructure de confiance externe (clé gérée en HSM ou certificat d'entreprise). Le socle actuel fournit déjà l'intégrité (HMAC) mais pas la non-répudiation juridique.

### 2.6 Support de Base de Données Multi-Serveurs (MySQL 8 / PostgreSQL)
- **État actuel :** Base de données SQLite locale avec mode WAL (`storage/app.sqlite`), idéale pour un serveur unique dédié.
- **Ce qui n'est pas fait :** Pas de pilote de connexion direct vers un serveur MySQL ou PostgreSQL distant.
- **Raison :** Pour une agence locale (BEAC Bafoussam), SQLite offre d'excellentes performances (accès disque direct en mémoire partagée, absence de port réseau ouvert, zéro administration de serveur de base). En revanche, si la BEAC souhaite mutualiser cette base sur un cluster de serveurs de bases de données centralisé à Yaoundé, une abstraction multi-SGBD sera nécessaire.
- **Plan pour la V2.2 :**
  - Créer un adaptateur PDO abstrait supportant SQLite, PostgreSQL et MySQL via une variable `DB_DRIVER`.

### 2.7 Purge Définitive de l'Historique Git des Anciens Secrets V1
- **État actuel :** Tous les anciens fichiers non sécurisés (`gmispf.sql`, scripts avec mots de passe en clair) ont été supprimés de l'arbre de travail de la branche V2.
- **Ce qui n'est pas fait :** L'ancien commit initial de 2022 (`dfa9761a0aec56f2b81dfc91415051ce951d1265`) sur la branche `main` contient toujours l'historique historique de ces fichiers.
- **Raison :** La réécriture de l'historique d'un dépôt Git distant nécessite des privilèges d'administration GitHub avec poussée forcée (`git push --force`), ce qui doit être réalisé sous le contrôle exclusif du propriétaire du dépôt.
- **Action à réaliser par le propriétaire :**
  - Utiliser `git-filter-repo` ou `BFG Repo-Cleaner` sur le dépôt cloné pour expurger l'ancien fichier `gmispf.sql` de tous les commits historiques, ou créer un nouveau dépôt vierge à partir de la branche V2.

---

## 3. Matrice de Priorité des Évolutions Futures

| Fonctionnalité | Priorité | Effort Estimé | Dépendances |
| :--- | :---: | :---: | :--- |
| **Purge de l'historique Git des anciens secrets** | **Critique** | 1 heure | Accès administrateur GitHub du propriétaire |
| **Alertes E-mail SMTP sur urgences** | ✅ **Livré (V2.1)** | — | Reste : paramètres du relais SMTP BEAC |
| **Téléversement de photos d'interventions** | ✅ **Livré (V2.1)** | — | Reste : antivirus et purge EXIF |
| **Circuit d'approbation hiérarchique** | ✅ **Livré (V2.2)** | — | Reste (V3) : horodatage qualifié externe (TSA) / HSM |
| **Authentification double facteur (2FA TOTP)** | **Moyenne** | 2 à 3 jours | Application TOTP sur smartphone des agents |
| **Module d'inventaire complet des pièces** | **Basse (V3)** | 1 à 2 semaines | Définition du catalogue des pièces et coûts |
| **Support multi-SGBD (PostgreSQL / MySQL)** | **Optionnelle** | 3 jours | Infrastructure clusterisée |

---

## 4. Checklist Impérative Avant la Mise en Production

Avant d'ouvrir l'application GMISPF V2 aux utilisateurs réels de la BEAC, assurez-vous de réaliser les actions suivantes :

- [ ] **1. HTTPS :** Installer un certificat SSL/TLS valide et forcer la redirection HTTP vers HTTPS.
- [ ] **2. Révocation :** Changer tous les mots de passe et adresses e-mail qui figuraient dans l'ancien fichier `gmispf.sql`.
- [ ] **3. Isolation DocumentRoot :** Vérifier dans la configuration Apache ou Nginx que seul le sous-dossier `public/` est accessible depuis le navigateur.
- [ ] **4. Permissions du stockage :**
  ```bash
  chmod 755 /chemin/vers/GMISPF
  chmod 700 /chemin/vers/GMISPF/storage
  chmod 600 /chemin/vers/GMISPF/storage/app.sqlite
  ```
- [ ] **5. Sauvegardes automatisées :** Configurer une tâche cron quotidienne pour sauvegarder la base de données :
  ```bash
  0 2 * * * sqlite3 /var/www/gmispf/storage/app.sqlite ".backup '/var/backups/gmispf/gmispf_\$(date +\%F).sqlite'"
  ```
- [ ] **6. Production désactivée de la démo :** Définir `APP_ENV=production`, `APP_DEMO=0` et `APP_HTTPS=1`.
- [ ] **7. Relais SMTP :** renseigner `SMTP_*` dans l'environnement du service PHP, tester `php bin/console.php notify:status` puis `notify:send`, et planifier le cron de 5 minutes. Sans cette étape, les alertes restent désactivées.
- [ ] **8. CI obligatoire :** installer le workflow préparé (`cp ci/ci.yml .github/workflows/ci.yml`), exiger qu'il soit vert, puis activer la protection de branche sur `main` pour bloquer tout merge en cas d'échec.
