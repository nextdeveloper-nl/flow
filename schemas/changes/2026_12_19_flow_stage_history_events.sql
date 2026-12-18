-- PostgreSQL — stage event log (Part A of the Kanban flow metrics work).
-- Run once per environment (by hand), BEFORE deploying the flow release that reads it. Idempotent.
-- flow_stage_history IS the stage event log (one row per stage change, from_stage_id NULL = created); no new table.

-- 1. Columns.
ALTER TABLE flow_stage_history ADD COLUMN IF NOT EXISTS flow_automation_id bigint; -- set when an automation moved the card (moved_by_iam_user_id is NULL then)
ALTER TABLE flow_stage_history ADD COLUMN IF NOT EXISTS is_backfilled boolean NOT NULL DEFAULT false; -- true = synthetic row, not a real transition: metrics skip it

COMMENT ON COLUMN flow_stage_history.flow_automation_id IS 'The automation that moved the card, NULL for people / system.';
COMMENT ON COLUMN flow_stage_history.is_backfilled IS 'true = inserted by the one-off backfill (card had no history): excluded from historical metrics.';

-- 2. Backfill: one row per live card that has no event yet, to_stage = current stage, moved_at = card created_at.
INSERT INTO flow_stage_history (uuid, flow_item_id, flow_pipeline_id, from_stage_id, to_stage_id, moved_by_iam_user_id, moved_at, is_backfilled)
SELECT gen_random_uuid(), fi.id, fi.flow_pipeline_id, NULL, fi.flow_stage_id, NULL, fi.created_at, true
  FROM flow_items fi
 WHERE fi.deleted_at IS NULL
   AND NOT EXISTS (SELECT 1 FROM flow_stage_history h WHERE h.flow_item_id = fi.id);

-- 3. Metrics read by item and time.
CREATE INDEX IF NOT EXISTS idx_flow_stage_history_item_moved ON flow_stage_history (flow_item_id, moved_at);
CREATE INDEX IF NOT EXISTS idx_flow_stage_history_to_stage_moved ON flow_stage_history (to_stage_id, moved_at);

-- Rollback:
--   DELETE FROM flow_stage_history WHERE is_backfilled;
--   ALTER TABLE flow_stage_history DROP COLUMN IF EXISTS is_backfilled;
--   ALTER TABLE flow_stage_history DROP COLUMN IF EXISTS flow_automation_id;
--   DROP INDEX IF EXISTS idx_flow_stage_history_item_moved, idx_flow_stage_history_to_stage_moved;
