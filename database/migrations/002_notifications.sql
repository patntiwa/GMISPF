-- GMISPF V2.1 — Migration depuis une base V2.0 existante.
-- Exécutée une seule fois par `php bin/console.php migrate`
-- (le suivi est assuré par la table schema_migrations).
ALTER TABLE users ADD COLUMN notify INTEGER NOT NULL DEFAULT 1 CHECK(notify IN (0,1));

CREATE TABLE IF NOT EXISTS notifications (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 report_id INTEGER REFERENCES reports(id),
 event TEXT NOT NULL CHECK(event IN ('urgent','resolved')),
 recipient TEXT NOT NULL,
 subject TEXT NOT NULL,
 body TEXT NOT NULL,
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','sent','failed')),
 attempts INTEGER NOT NULL DEFAULT 0,
 last_error TEXT NOT NULL DEFAULT '',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 sent_at TEXT
);
CREATE INDEX IF NOT EXISTS notifications_pending ON notifications(status, attempts, id);
CREATE INDEX IF NOT EXISTS notifications_report ON notifications(report_id, id);
