-- GMISPF V2.2 — Circuit d'approbation hiérarchique et signatures.
ALTER TABLE reports ADD COLUMN approval_state TEXT NOT NULL DEFAULT 'draft' CHECK(approval_state IN ('draft','pending','verified','approved','rejected'));
ALTER TABLE reports ADD COLUMN approval_version INTEGER NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS report_approvals (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 report_id INTEGER NOT NULL REFERENCES reports(id),
 state TEXT NOT NULL CHECK(state IN ('pending','verified','approved','rejected')),
 actor_id INTEGER NOT NULL REFERENCES users(id),
 report_version INTEGER NOT NULL,
 snapshot_hash TEXT NOT NULL,
 digest TEXT NOT NULL,
 note TEXT NOT NULL DEFAULT '',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS approvals_report ON report_approvals(report_id, id);
