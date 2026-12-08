-- =============================================================================
-- BIDIS — Barangay Information and Document Request System, Barangay Lumbo
-- Schema of the nine tables (manuscript Table 2.2, Listing 2.2), third normal form.
--
-- Runs on MySQL 8.0 (target) and MariaDB 10.4 (bundled with XAMPP).
-- Load with:  php tools/install.php        (or import in phpMyAdmin)
--
-- Columns marked [+] are not in the manuscript's data dictionary. They close gaps
-- found while planning the backend; see docs/BACKEND_PLAN.md section 4.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS audit_log;
DROP TABLE IF EXISTS announcement;
DROP TABLE IF EXISTS document_issuance;
DROP TABLE IF EXISTS request_attachment;
DROP TABLE IF EXISTS document_request;
DROP TABLE IF EXISTS document_type;
DROP TABLE IF EXISTS user_account;
DROP TABLE IF EXISTS resident;
DROP TABLE IF EXISTS household;

SET FOREIGN_KEY_CHECKS = 1;

-- -----------------------------------------------------------------------------
-- household: one household groups many residents
-- -----------------------------------------------------------------------------
CREATE TABLE household (
    household_id      INT AUTO_INCREMENT PRIMARY KEY,
    household_number  VARCHAR(20)  NOT NULL,
    purok             VARCHAR(50)  NOT NULL,
    street_address    VARCHAR(150) NOT NULL,
    head_resident_id  INT NULL,
    date_registered   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_household_number UNIQUE (household_number),
    INDEX ix_household_purok (purok)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- resident: the single verified record every transaction refers to
-- -----------------------------------------------------------------------------
CREATE TABLE resident (
    resident_id          INT AUTO_INCREMENT PRIMARY KEY,
    household_id         INT NULL,
    first_name           VARCHAR(60)  NOT NULL,
    middle_name          VARCHAR(60)  NULL,
    last_name            VARCHAR(60)  NOT NULL,
    suffix               VARCHAR(10)  NULL,
    sex                  ENUM('Male','Female') NOT NULL,
    birth_date           DATE NOT NULL,                       -- "not later than today" is checked in PHP
    civil_status         ENUM('Single','Married','Widowed','Separated') NOT NULL,
    contact_number       VARCHAR(15)  NOT NULL,               -- stored as 11 digits, e.g. 09175550192
    email                VARCHAR(100) NULL,
    purok                VARCHAR(50)  NOT NULL,
    street_address       VARCHAR(150) NOT NULL,
    id_type              VARCHAR(50)  NOT NULL,
    id_number            VARCHAR(50)  NOT NULL,
    id_file_path         VARCHAR(255) NULL,                   -- [+] stored name of the ID uploaded at registration
    id_file_type         VARCHAR(60)  NULL,                   -- [+] its MIME type
    verification_status  ENUM('Unverified','Verified') NOT NULL DEFAULT 'Unverified',
    created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_resident_household FOREIGN KEY (household_id) REFERENCES household (household_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT ck_resident_contact CHECK (contact_number REGEXP '^09[0-9]{9}$'),
    INDEX ix_resident_name (last_name, first_name),
    INDEX ix_resident_birth (birth_date),
    INDEX ix_resident_purok (purok),
    INDEX ix_resident_contact (contact_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The head of a household is linked after both tables exist (circular reference).
ALTER TABLE household
    ADD CONSTRAINT fk_household_head FOREIGN KEY (head_resident_id) REFERENCES resident (resident_id)
        ON UPDATE CASCADE ON DELETE SET NULL;

-- -----------------------------------------------------------------------------
-- user_account: log-in credentials and role; residents link to their record
-- -----------------------------------------------------------------------------
CREATE TABLE user_account (
    account_id           INT AUTO_INCREMENT PRIMARY KEY,
    resident_id          INT NULL,
    username             VARCHAR(50)  NOT NULL,
    password_hash        VARCHAR(255) NOT NULL,
    role                 ENUM('Resident','Personnel','Official','Administrator') NOT NULL,
    account_status       ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
    last_login           DATETIME NULL,
    display_name         VARCHAR(120) NOT NULL,               -- [+] name shown for staff (who have no resident record)
    password_changed_at  DATETIME NULL,                       -- [+] an admin reset clears the 5-failure lock from this time
    CONSTRAINT uq_account_username UNIQUE (username),
    CONSTRAINT uq_account_resident UNIQUE (resident_id),      -- one resident owns at most one account
    CONSTRAINT fk_account_resident FOREIGN KEY (resident_id) REFERENCES resident (resident_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- document_type: catalogue of documents; independent of the transaction tables
-- -----------------------------------------------------------------------------
CREATE TABLE document_type (
    document_type_id  INT AUTO_INCREMENT PRIMARY KEY,
    document_name     VARCHAR(80)   NOT NULL,
    description       TEXT          NOT NULL,
    fee               DECIMAL(8,2)  NOT NULL DEFAULT 0.00,
    processing_days   INT           NOT NULL DEFAULT 1,
    template_file     VARCHAR(120)  NOT NULL,
    is_offered        TINYINT(1)    NOT NULL DEFAULT 1,
    control_prefix    VARCHAR(10)   NOT NULL,                 -- [+] e.g. BC -> control number BC-2026-000123
    requirements      JSON          NOT NULL,                 -- [+] [{"key":"valid_id","label":"...","mimes":["image/jpeg",...]}]
    requires_photo    TINYINT(1)    NOT NULL DEFAULT 0,       -- [+] 1 for the Barangay ID
    CONSTRAINT uq_document_name UNIQUE (document_name),
    CONSTRAINT uq_control_prefix UNIQUE (control_prefix),
    CONSTRAINT ck_doc_fee CHECK (fee >= 0),
    CONSTRAINT ck_doc_days CHECK (processing_days >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- document_request: replaces the logbook; one row per request
-- -----------------------------------------------------------------------------
CREATE TABLE document_request (
    request_id        INT AUTO_INCREMENT PRIMARY KEY,
    reference_number  VARCHAR(20)  NOT NULL,                  -- BL-YYYY-NNNNNN
    resident_id       INT NOT NULL,
    document_type_id  INT NOT NULL,
    purpose           VARCHAR(255) NOT NULL,
    status            ENUM('Submitted','Under Review','Approved','For Printing',
                           'Ready for Pickup','Released','Returned','Rejected')
                      NOT NULL DEFAULT 'Submitted',
    date_submitted    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_processed    DATETIME NULL,
    processed_by      INT NULL,
    remarks           VARCHAR(255) NULL,
    is_urgent         TINYINT(1) NOT NULL DEFAULT 0,
    urgency_reason    VARCHAR(255) NULL,
    CONSTRAINT uq_reference_number UNIQUE (reference_number),
    CONSTRAINT fk_request_resident  FOREIGN KEY (resident_id)      REFERENCES resident (resident_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_request_type      FOREIGN KEY (document_type_id) REFERENCES document_type (document_type_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_request_processor FOREIGN KEY (processed_by)     REFERENCES user_account (account_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT ck_request_urgent CHECK (is_urgent = 0 OR (urgency_reason IS NOT NULL AND urgency_reason <> '')),
    INDEX ix_request_dupe  (resident_id, document_type_id, status),   -- pending-duplicate check
    INDEX ix_request_queue (status, is_urgent, date_submitted)        -- personnel queue
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- request_attachment: files submitted with a request (stored outside the web root)
-- -----------------------------------------------------------------------------
CREATE TABLE request_attachment (
    attachment_id      INT AUTO_INCREMENT PRIMARY KEY,
    request_id         INT NOT NULL,
    requirement        VARCHAR(60)  NOT NULL,                 -- [+] which requirement it satisfies, e.g. valid_id, photo
    original_filename  VARCHAR(150) NOT NULL,
    stored_path        VARCHAR(255) NOT NULL,
    file_type          VARCHAR(60)  NOT NULL,
    uploaded_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_attachment_request FOREIGN KEY (request_id) REFERENCES document_request (request_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT ck_attachment_type CHECK (file_type IN ('image/jpeg','image/png','application/pdf')),
    INDEX ix_attachment_request (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- document_issuance: one generated document per request, with its control number
-- -----------------------------------------------------------------------------
CREATE TABLE document_issuance (
    issuance_id     INT AUTO_INCREMENT PRIMARY KEY,
    request_id      INT NOT NULL,
    control_number  VARCHAR(20)  NOT NULL,
    generated_by    INT NOT NULL,
    date_generated  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_released   DATETIME NULL,
    released_by     INT NULL,
    received_by     VARCHAR(120) NULL,
    CONSTRAINT uq_issuance_request UNIQUE (request_id),
    CONSTRAINT uq_control_number   UNIQUE (control_number),
    CONSTRAINT fk_issuance_request   FOREIGN KEY (request_id)   REFERENCES document_request (request_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_issuance_generator FOREIGN KEY (generated_by) REFERENCES user_account (account_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_issuance_releaser  FOREIGN KEY (released_by)  REFERENCES user_account (account_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX ix_issuance_released (date_released)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- announcement: withdrawn by is_published = 0, never deleted (FR-48)
-- -----------------------------------------------------------------------------
CREATE TABLE announcement (
    announcement_id  INT AUTO_INCREMENT PRIMARY KEY,
    title            VARCHAR(120) NOT NULL,
    content          TEXT NOT NULL,
    summary          VARCHAR(255) NULL,                       -- [+] short teaser shown in lists
    category         VARCHAR(30)  NOT NULL DEFAULT 'General', -- [+] e.g. Assembly, Health, Advisory
    is_pinned        TINYINT(1)   NOT NULL DEFAULT 0,         -- [+] pinned items are listed first
    posted_by        INT NOT NULL,
    date_posted      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_published     TINYINT(1)   NOT NULL DEFAULT 1,
    CONSTRAINT fk_announcement_author FOREIGN KEY (posted_by) REFERENCES user_account (account_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX ix_announcement_list (is_published, is_pinned, date_posted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- audit_log: append-only trail of every change, failed log-in, and denied access
-- -----------------------------------------------------------------------------
CREATE TABLE audit_log (
    log_id          BIGINT AUTO_INCREMENT PRIMARY KEY,
    account_id      INT NULL,                                 -- null for anonymous events (unknown username)
    action          VARCHAR(80)  NOT NULL,
    table_affected  VARCHAR(50)  NOT NULL,
    record_id       INT NULL,                                 -- manuscript says required; null allowed for anonymous events
    details         VARCHAR(255) NULL,                        -- [+] human-readable description
    date_time       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip_address      VARCHAR(45)  NOT NULL,
    CONSTRAINT fk_audit_account FOREIGN KEY (account_id) REFERENCES user_account (account_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX ix_audit_record  (table_affected, record_id, date_time),
    INDEX ix_audit_action  (action, record_id, date_time),    -- failed-log-in count per account
    INDEX ix_audit_account (account_id, date_time),
    INDEX ix_audit_time    (date_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
