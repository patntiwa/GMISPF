#!/usr/bin/env bash
# Environnement de démonstration LOCAL (jamais en production).
#
# Lance un serveur PHP avec une base SQLite jetable, quatre comptes de test et
# douze interventions. Aucun SMTP n'est configuré : rien ne sort de la machine.
#
#   ./bin/demo.sh              # port 8080
#   PORT=9000 ./bin/demo.sh    # autre port
#   PHP_BIN=/chemin/php ./bin/demo.sh
#
# Les identifiants de démonstration sont affichés au démarrage.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
PORT="${PORT:-8080}"
DEMO_DIR="$ROOT_DIR/storage/demo"
PASSWORD='Demo-BEAC-2026'

# APP_DEMO must stay 0: a read-only demo refuses every POST, including real
# sign-in. The dataset below is the demonstration; authentication is real.
export APP_ENV=test APP_HTTPS=0 APP_DEMO=0
export APP_DEMO_HINT=1
# Preview frames are cross-site: the session cookie must survive SameSite=None.
export APP_PREVIEW=1
export APP_DB="$DEMO_DIR/demo.sqlite"
export APP_ATTACH="$DEMO_DIR/attachments"

command -v "$PHP_BIN" >/dev/null 2>&1 || { echo "PHP introuvable. Définissez PHP_BIN." >&2; exit 1; }
mkdir -p "$DEMO_DIR"

# Base neuve à chaque lancement : la démo reste reproductible.
rm -f "$APP_DB"
rm -rf "$APP_ATTACH"

"$PHP_BIN" "$ROOT_DIR/bin/console.php" init >/dev/null
"$PHP_BIN" -r '
require $argv[1] . "/app/bootstrap.php";
$hash = password_hash($argv[2], PASSWORD_DEFAULT, ["cost" => 12]);
$users = [
    ["Awa Diallo", "admin@beac.int", "admin"],
    ["Serge Mbarga", "agent@beac.int", "agent"],
    ["Hydro-Bafoussam", "prestataire@beac.int", "prestataire"],
    ["Sanitaire Plus", "sanitaire@beac.int", "prestataire"],
];
foreach ($users as [$name, $email, $role]) {
    query("INSERT INTO users(name,email,role,password_hash) VALUES(?,?,?,?)", [$name, $email, $role, $hash]);
}
$reports = [
    ["Fuite sur la canalisation principale", "Bâtiment A · Sous-sol", "Plomberie", "Joint et raccord de canalisation", "Critique", "Urgente", "En cours", 3],
    ["Remplacement du robinet mélangeur", "Bâtiment B · Sanitaires RDC", "Sanitaire", "Cartouche céramique 35 mm", "Moyen", "Moyenne", "À traiter", 4],
    ["Maintenance de la pompe de forage", "Zone technique · Forage n° 1", "Forage", "Kit de joints pompe immergée", "Critique", "Urgente", "À traiter", 3],
    ["Contrôle des chasses d’eau", "Bâtiment A · 1er étage", "Sanitaire", "Flotteur 1/2 pouce", "À suivre", "Faible", "Résolue", 4],
    ["Baisse de pression du réseau", "Bâtiment C · Local technique", "Plomberie", "Manomètre 0-10 bars", "Moyen", "Moyenne", "En cours", 3],
    ["Nettoyage du réservoir de stockage", "Zone technique · Réservoir", "Forage", "", "À suivre", "Faible", "Résolue", 3],
    ["Joint d’étanchéité à remplacer", "Bâtiment B · 2e étage", "Sanitaire", "Joint torique 20x27", "Moyen", "Moyenne", "À traiter", 4],
    ["Inspection du réseau d’évacuation", "Bâtiment A · Extérieur", "Plomberie", "Siphon PVC 50", "À suivre", "Faible", "Résolue", 3],
    ["Vérification du compteur d’eau", "Entrée principale", "Plomberie", "", "À suivre", "Faible", "Résolue", 4],
    ["Entretien du surpresseur", "Zone technique · Forage n° 2", "Forage", "Contacteur triphasé", "Moyen", "Moyenne", "En cours", 3],
    ["Débouchage du lavabo", "Bâtiment C · Sanitaires", "Sanitaire", "", "Moyen", "Moyenne", "Résolue", 4],
    ["Contrôle de la qualité de l’eau", "Zone technique · Forage n° 1", "Forage", "", "À suivre", "Faible", "Résolue", 3],
];
$owner = 0;
foreach ($reports as $i => [$title, $place, $cat, $part, $cond, $prio, $status, $provider]) {
    $offset = "-" . ($i * 4) . " days";
    query(
        "INSERT INTO reports(title,location,category,part,condition,priority,status,notes,owner_id,created_at,updated_at)
         VALUES(?,?,?,?,?,?,?,?,?,datetime(\"now\", ?),datetime(\"now\", ?))",
        [$title, $place, $cat, $part, $cond, $prio, $status,
         "Constat effectué lors de la visite de contrôle. Intervention planifiée avec le prestataire référent.",
         $provider, $offset, $offset]
    );
    $id = (int) db()->lastInsertId();
    audit($provider, $id, $i % 3 === 0 ? "Intervention créée" : "Intervention modifiée");
    if ($i === 0) { $owner = $id; }
}
echo "Seeded " . count($reports) . " reports (first id: $owner).\n";
' "$ROOT_DIR" "$PASSWORD"

cat <<SUMMARY

  Environnement de démonstration GMISPF
  -------------------------------------
  URL          : http://localhost:$PORT
  Base         : $APP_DB  (régénérée à chaque lancement)
  Pièces joint. : $APP_ATTACH

  Comptes de test (mot de passe : $PASSWORD)
    admin@beac.int         Administrateur — accès complet
    agent@beac.int         Agent technique — consultation, export
    prestataire@beac.int   Prestataire — ses rapports uniquement
    sanitaire@beac.int     Prestataire concurrent — ne voit rien des autres

  À essayer
    - Tableau de bord, filtres, recherche clavier (/)
    - Ouvrir INT-0001 puis « Modifier » : joindre une photo ou un PDF
    - Se reconnecter en prestataire@ : seuls ses rapports apparaissent
    - Archiver une intervention en tant qu'administrateur

  Ctrl+C pour arrêter.
SUMMARY

exec "$PHP_BIN" -S "0.0.0.0:$PORT" -t "$ROOT_DIR/public" "$ROOT_DIR/public/router.php"
