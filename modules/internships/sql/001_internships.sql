-- modules/internships/sql/001_internships.sql — moduł „Praktyki i Staże” (SQLite).
-- Wykonywane przez internshipsMigrate() (idempotentne: IF NOT EXISTS). Ręcznie: sqlite3 database.sqlite < ten_plik.
-- Powiązania z istniejącymi tabelami SZO:
--   crm_contacts  — kandydat/praktykant (type='osoba') ORAZ uczelnia/szkoła/PUP (type='organizacja'); osobnej tabeli organizacji w CRM nie ma
--   users         — opiekun praktyki (supervisor_id) i autor zmian
--   actions       — „projekt” (Działania; w SZO nie ma tabeli projects)
--   tasks         — Moduł Zadania (powiązanie przez task_links: entity_type='internship')
--   gen_documents — Generator dokumentów EODoK/EZD (kody DocRegistry 'gen_doc', SHA-256)
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS internships (
    id                   INTEGER PRIMARY KEY AUTOINCREMENT,
    crm_contact_id       INTEGER NOT NULL REFERENCES crm_contacts(id) ON DELETE RESTRICT,
    crm_organization_id  INTEGER REFERENCES crm_contacts(id) ON DELETE SET NULL,
    supervisor_id        INTEGER REFERENCES users(id) ON DELETE SET NULL,
    project_id           INTEGER REFERENCES actions(id) ON DELETE SET NULL,
    type                 TEXT NOT NULL DEFAULT 'praktyka_studencka'
                         CHECK (type IN ('praktyka_studencka','praktyka_szkolna','staz_pup','staz_projektowy')),
    status               TEXT NOT NULL DEFAULT 'nowe'
                         CHECK (status IN ('nowe','rozmowa','zaakceptowane','umowa','w_trakcie','zakonczone','odrzucone','anulowane')),
    field_of_study       TEXT,
    agreement_number     TEXT,
    start_date           TEXT CHECK (start_date IS NULL OR start_date GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'),
    end_date             TEXT CHECK (end_date   IS NULL OR end_date   GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'),
    required_hours       REAL NOT NULL DEFAULT 0 CHECK (required_hours >= 0),
    completed_hours      REAL NOT NULL DEFAULT 0 CHECK (completed_hours >= 0),   -- suma zatwierdzonych wpisów (internshipsRecalcHours)
    work_mode            TEXT NOT NULL DEFAULT 'stacjonarnie' CHECK (work_mode IN ('stacjonarnie','zdalnie','hybrydowo')),
    accessibility_needs  TEXT,                                                    -- dane wrażliwe (art. 9 RODO): tylko opiekun i admin
    motivation           TEXT,
    availability         TEXT,
    medical_exam_until   TEXT,
    insurance_until      TEXT,
    retention_until      TEXT,                                                    -- po tej dacie: anonimizacja (odrzuceni / anulowani)
    portal_access        INTEGER NOT NULL DEFAULT 0 CHECK (portal_access IN (0,1)),
    logto_user_id        TEXT,                                                    -- „sub” z tokenu Logto (rola praktykant)
    task_workspace_id    INTEGER REFERENCES task_workspaces(id) ON DELETE SET NULL,
    ezd_sprawa_id        INTEGER REFERENCES ezd_sprawy(id) ON DELETE SET NULL,   -- koszulka EZD (JRWA 143) zakładana przy zgłoszeniu
    alert_flags          TEXT NOT NULL DEFAULT '{}',                              -- JSON: wysłane alerty Mietka (end14, end3, med, ins)
    source               TEXT NOT NULL DEFAULT 'panel',                           -- panel | www
    consent_rodo_at      TEXT,
    consent_ip           TEXT,
    anonymized_at        TEXT,
    created_by           INTEGER REFERENCES users(id) ON DELETE SET NULL,
    created_at           TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at           TEXT NOT NULL DEFAULT (datetime('now')),
    CHECK (end_date IS NULL OR start_date IS NULL OR end_date >= start_date)
);
CREATE INDEX IF NOT EXISTS idx_internships_contact   ON internships(crm_contact_id);
CREATE INDEX IF NOT EXISTS idx_internships_org       ON internships(crm_organization_id);
CREATE INDEX IF NOT EXISTS idx_internships_status    ON internships(status, end_date);
CREATE INDEX IF NOT EXISTS idx_internships_super     ON internships(supervisor_id);
CREATE INDEX IF NOT EXISTS idx_internships_retention ON internships(retention_until) WHERE anonymized_at IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uq_internships_logto ON internships(logto_user_id) WHERE logto_user_id IS NOT NULL AND portal_access = 1;

-- Dziennik praktyk (wpisy godzinowe praktykanta, zatwierdza opiekun)
CREATE TABLE IF NOT EXISTS internship_logs (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    internship_id  INTEGER NOT NULL REFERENCES internships(id) ON DELETE CASCADE,
    log_date       TEXT NOT NULL CHECK (log_date GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'),
    hours          REAL NOT NULL CHECK (hours > 0 AND hours <= 12),
    work_mode      TEXT NOT NULL DEFAULT 'stacjonarnie' CHECK (work_mode IN ('stacjonarnie','zdalnie','hybrydowo')),
    description    TEXT NOT NULL,
    task_id        INTEGER REFERENCES tasks(id) ON DELETE SET NULL,
    status         TEXT NOT NULL DEFAULT 'zgloszony' CHECK (status IN ('zgloszony','zatwierdzony','odrzucony')),
    review_note    TEXT,
    reviewed_by    INTEGER REFERENCES users(id) ON DELETE SET NULL,
    reviewed_at    TEXT,
    created_via    TEXT NOT NULL DEFAULT 'www' CHECK (created_via IN ('www','panel')),
    created_at     TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_internship_logs_i ON internship_logs(internship_id, log_date);

-- Dokumenty praktyki (wygenerowane w Generatorze EODoK/EZD; plik DOCX z SHA-256 i kodem DocRegistry)
CREATE TABLE IF NOT EXISTS internship_documents (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    internship_id    INTEGER NOT NULL REFERENCES internships(id) ON DELETE CASCADE,
    kind             TEXT NOT NULL CHECK (kind IN ('podanie','porozumienie','oswiadczenie_rodo','oswiadczenie_bhp','zaswiadczenie','opinia','inny')),
    gen_document_id  INTEGER REFERENCES gen_documents(id) ON DELETE SET NULL,
    ezd_sprawa_id    INTEGER REFERENCES ezd_sprawy(id) ON DELETE SET NULL,
    title            TEXT NOT NULL,
    file_path        TEXT,                    -- względem uploads/internships/
    sha256           TEXT,
    registry_code    TEXT,                    -- doc_registry.code (QR/kod kreskowy w stopce)
    signature_status TEXT NOT NULL DEFAULT 'do_podpisu' CHECK (signature_status IN ('do_podpisu','podpisany','odrzucony','nie_wymaga')),
    shared           INTEGER NOT NULL DEFAULT 0 CHECK (shared IN (0,1)),   -- widoczny w panelu praktykanta
    scan_path        TEXT,                    -- skan podpisanego dokumentu (PDF/JPG/PNG), względem uploads/internships/
    scan_name        TEXT,
    scan_sha256      TEXT,
    scan_uploaded_at TEXT,
    scan_uploaded_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
    scan_source      TEXT,                    -- 'www' (kandydat w panelu) albo 'panel' (koordynator)
    original_due     TEXT,                    -- termin dosłania oryginału (skan z panelu WWW + 7 dni)
    original_received_at TEXT,
    original_received_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
    created_by       INTEGER REFERENCES users(id) ON DELETE SET NULL,
    created_at       TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_internship_docs_i ON internship_documents(internship_id);

-- Osobiste tokeny dostępu do panelu WWW (alternatywa dla Logto); w bazie tylko SHA-256
CREATE TABLE IF NOT EXISTS internship_access_tokens (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    internship_id  INTEGER NOT NULL REFERENCES internships(id) ON DELETE CASCADE,
    token_hash     TEXT NOT NULL UNIQUE,
    label          TEXT,
    expires_at     TEXT NOT NULL,
    revoked_at     TEXT,
    last_used_at   TEXT,
    created_by     INTEGER REFERENCES users(id) ON DELETE SET NULL,
    created_at     TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Historia statusów (audyt procesu rekrutacji i praktyki)
CREATE TABLE IF NOT EXISTS internship_events (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    internship_id  INTEGER NOT NULL REFERENCES internships(id) ON DELETE CASCADE,
    event          TEXT NOT NULL,
    details        TEXT,
    user_id        INTEGER REFERENCES users(id) ON DELETE SET NULL,
    created_at     TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_internship_events_i ON internship_events(internship_id);

-- Limit zgłoszeń z formularza WWW (per IP, okno godzinowe)
CREATE TABLE IF NOT EXISTS internship_apply_rate (
    ip_hash      TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    count        INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (ip_hash, window_start)
);

CREATE TRIGGER IF NOT EXISTS trg_internships_updated AFTER UPDATE ON internships
FOR EACH ROW WHEN NEW.updated_at = OLD.updated_at
BEGIN
    UPDATE internships SET updated_at = datetime('now') WHERE id = NEW.id;
END;
