-- =============================================================================
-- 0039 · binary tree guards                       (Phase 3, Domain Rules addendum)
--
-- Domain Rules §5 / §6.1 invariants, enforced by the DATABASE as well as by
-- PlacementService (defence in depth — a future code path, a stored procedure or a
-- manual fix cannot break the tree either):
--
--   1. "Max 2 direct downlines": at most two rows may name the same UplineBcId.
--      (The parent only has LeftChildBcId / RightChildBcId, but UplineBcId alone was
--      not limited.)
--   2. "No duplicate placement": a BC is the child of at most one parent and on one
--      side only — UNIQUE LeftChildBcId, UNIQUE RightChildBcId, never the same BC in
--      both columns or in another row's other column.
--   3. A BC is never its own parent or child.
--
-- Additive: no data is changed. Pre-check (must return no rows before migrating a
-- database that already holds data):
--   SELECT UplineBcId, COUNT(*) FROM board_contribution WHERE UplineBcId IS NOT NULL GROUP BY 1 HAVING COUNT(*) > 2;
--   SELECT LeftChildBcId  FROM board_contribution WHERE LeftChildBcId  IS NOT NULL GROUP BY 1 HAVING COUNT(*) > 1;
--   SELECT RightChildBcId FROM board_contribution WHERE RightChildBcId IS NOT NULL GROUP BY 1 HAVING COUNT(*) > 1;
--   SELECT l.Id FROM board_contribution l JOIN board_contribution r ON r.RightChildBcId = l.LeftChildBcId;
--
-- PRIVILEGE NOTE: triggers need the migration/owner account (see 0021, database/README.md).
-- =============================================================================

-- 2. one parent / one side per child (the unique keys also serve the child foreign keys)
ALTER TABLE board_contribution
    ADD UNIQUE KEY uq_bc_left_child (LeftChildBcId),
    ADD UNIQUE KEY uq_bc_right_child (RightChildBcId),
    DROP KEY idx_bc_left_child,
    DROP KEY idx_bc_right_child,
    ADD CONSTRAINT ck_bc_children_distinct CHECK (LeftChildBcId IS NULL OR RightChildBcId IS NULL OR LeftChildBcId <> RightChildBcId);

DROP TRIGGER IF EXISTS trg_bc_tree_guard_insert;
DROP TRIGGER IF EXISTS trg_bc_tree_guard_update;

DELIMITER $$

CREATE TRIGGER trg_bc_tree_guard_insert
BEFORE INSERT ON board_contribution
FOR EACH ROW
BEGIN
    IF NEW.UplineBcId IS NOT NULL
       AND (SELECT COUNT(*) FROM board_contribution WHERE UplineBcId = NEW.UplineBcId) >= 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'board_contribution tree guard: a BC may have at most 2 direct children';
    END IF;
END$$

CREATE TRIGGER trg_bc_tree_guard_update
BEFORE UPDATE ON board_contribution
FOR EACH ROW
BEGIN
    -- 3. never its own parent / child
    IF NEW.UplineBcId = NEW.Id OR NEW.LeftChildBcId = NEW.Id OR NEW.RightChildBcId = NEW.Id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'board_contribution tree guard: a BC cannot be its own parent or child';
    END IF;
    -- 1. at most two rows under one parent
    IF NEW.UplineBcId IS NOT NULL AND NOT (NEW.UplineBcId <=> OLD.UplineBcId)
       AND (SELECT COUNT(*) FROM board_contribution WHERE UplineBcId = NEW.UplineBcId AND Id <> NEW.Id) >= 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'board_contribution tree guard: a BC may have at most 2 direct children';
    END IF;
    -- 2. a child linked on one side of one parent only (same column is covered by the unique keys)
    IF NEW.LeftChildBcId IS NOT NULL AND NOT (NEW.LeftChildBcId <=> OLD.LeftChildBcId)
       AND EXISTS (SELECT 1 FROM board_contribution WHERE RightChildBcId = NEW.LeftChildBcId) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'board_contribution tree guard: this BC is already placed under another parent';
    END IF;
    IF NEW.RightChildBcId IS NOT NULL AND NOT (NEW.RightChildBcId <=> OLD.RightChildBcId)
       AND EXISTS (SELECT 1 FROM board_contribution WHERE LeftChildBcId = NEW.RightChildBcId) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'board_contribution tree guard: this BC is already placed under another parent';
    END IF;
END$$

DELIMITER ;
