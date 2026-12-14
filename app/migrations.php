<?php
declare(strict_types=1);

/**
 * Migrations incrémentales. Chaque fichier de database/migrations/ est appliqué
 * une seule fois et enregistré dans schema_migrations. Une migration s'exécute
 * dans une transaction ; en cas d'échec, rien n'est partiellement appliqué.
 */

function migrations_dir(): string
{
    return ROOT . '/database/migrations';
}

/** Liste ordonnée (nom de fichier) des migrations disponibles. */
function migration_files(): array
{
    $files = glob(migrations_dir() . '/*.sql') ?: [];
    sort($files, SORT_STRING);
    return array_map('basename', $files);
}

function ensure_migrations_table(): void
{
    db()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name TEXT PRIMARY KEY, applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
}

function applied_migrations(): array
{
    ensure_migrations_table();
    return query('SELECT name FROM schema_migrations ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
}

/** Applique les migrations en attente. @return array{applied:string[],pending:string[]} */
function run_migrations(): array
{
    $applied = applied_migrations();
    $pending = array_values(array_diff(migration_files(), $applied));
    foreach ($pending as $name) {
        $sql = file_get_contents(migrations_dir() . '/' . $name);
        if ($sql === false) {
            throw new RuntimeException('Migration illisible : ' . $name);
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->exec($sql);
            query('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw new RuntimeException('Migration ' . $name . ' annulée : ' . $e->getMessage(), 0, $e);
        }
    }
    return ['applied' => $pending, 'pending' => []];
}

/** Migrations non encore appliquées (utilisé par la console et les tests). */
function pending_migrations(): array
{
    return array_values(array_diff(migration_files(), applied_migrations()));
}
