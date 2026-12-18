-- PostgreSQL — WIP (work-in-progress) limits on stages.
-- Run once per environment (by hand), BEFORE deploying the flow release that reads it. Idempotent.
-- Not an SLA: wip_limit caps HOW MANY cards a stage holds at once, sla_days caps HOW LONG one card may stay.

-- 1. Columns. Existing stages get wip_limit = NULL (no limit) and wip_mode = 'soft', so nothing changes for them.
ALTER TABLE flow_stages ADD COLUMN IF NOT EXISTS wip_limit integer;
ALTER TABLE flow_stages ADD COLUMN IF NOT EXISTS wip_mode text NOT NULL DEFAULT 'soft';

COMMENT ON COLUMN flow_stages.wip_limit IS 'Max active cards allowed in this stage at once. NULL = no limit.';
COMMENT ON COLUMN flow_stages.wip_mode IS 'soft = exceeding is allowed with a warning, hard = entering a full stage is rejected.';

-- 2. Constraints (text + CHECK, no enum type).
ALTER TABLE flow_stages DROP CONSTRAINT IF EXISTS flow_stages_wip_limit_check;
ALTER TABLE flow_stages ADD CONSTRAINT flow_stages_wip_limit_check CHECK (wip_limit IS NULL OR wip_limit >= 1);

ALTER TABLE flow_stages DROP CONSTRAINT IF EXISTS flow_stages_wip_mode_check;
ALTER TABLE flow_stages ADD CONSTRAINT flow_stages_wip_mode_check CHECK (wip_mode IN ('soft', 'hard'));

-- 3. Then re-run schemas/flow_stages_perspective.sql (CREATE OR REPLACE VIEW; the two columns are appended last).

-- Rollback:
--   ALTER TABLE flow_stages DROP CONSTRAINT IF EXISTS flow_stages_wip_mode_check;
--   ALTER TABLE flow_stages DROP CONSTRAINT IF EXISTS flow_stages_wip_limit_check;
--   ALTER TABLE flow_stages DROP COLUMN IF EXISTS wip_mode;
--   ALTER TABLE flow_stages DROP COLUMN IF EXISTS wip_limit;
--   (and re-run the previous flow_stages_perspective.sql)
