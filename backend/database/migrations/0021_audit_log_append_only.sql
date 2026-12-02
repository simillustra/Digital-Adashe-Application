-- =============================================================================
-- 0021 · audit_log append-only enforcement
-- PRD §2 audit_log: "Append-only log". BEFORE UPDATE / BEFORE DELETE triggers
-- reject any modification at the database level.
--
-- PRIVILEGE NOTE: with binary logging ON and log_bin_trust_function_creators
-- OFF (MySQL 8 defaults), CREATE TRIGGER requires the SUPER privilege
-- (error 1419). Run migrations as the migration/owner account (e.g. Laragon
-- `root`), not the restricted runtime app user. See database/README.md.
-- =============================================================================

DROP TRIGGER IF EXISTS trg_audit_log_no_update;
DROP TRIGGER IF EXISTS trg_audit_log_no_delete;

DELIMITER $$

CREATE TRIGGER trg_audit_log_no_update
BEFORE UPDATE ON audit_log
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only: UPDATE not permitted';
END$$

CREATE TRIGGER trg_audit_log_no_delete
BEFORE DELETE ON audit_log
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only: DELETE not permitted';
END$$

DELIMITER ;
