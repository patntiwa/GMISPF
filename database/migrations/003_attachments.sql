-- GMISPF V2.1 — Pièces jointes des interventions (photos, PDF).
CREATE TABLE IF NOT EXISTS report_attachments (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 report_id INTEGER NOT NULL REFERENCES reports(id),
 uploader_id INTEGER NOT NULL REFERENCES users(id),
 stored_name TEXT NOT NULL,          -- nom aléatoire sur disque (jamais fourni par l'utilisateur)
 original_name TEXT NOT NULL,        -- libellé d'affichage, assaini
 mime_type TEXT NOT NULL CHECK(mime_type IN ('image/jpeg','image/png','application/pdf')),
 size INTEGER NOT NULL CHECK(size > 0 AND size <= 5242880),
 sha256 TEXT NOT NULL,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS attachments_report ON report_attachments(report_id, id);
