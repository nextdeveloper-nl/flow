-- PostgreSQL — flow metrics (Part D of the Kanban flow metrics work).
-- Run once per environment (by hand), BEFORE deploying the flow release that reads it. Idempotent.
-- Lead / cycle time come from flow_stage_history (see 2026_12_19_flow_stage_history_events.sql, run that first).
-- The done stage is the stage with is_won (no new flag).

-- Cycle time starts when a card first enters the stage flagged here. No flag on a board = its 2nd stage.
ALTER TABLE flow_stages ADD COLUMN IF NOT EXISTS is_work_start boolean NOT NULL DEFAULT false;
COMMENT ON COLUMN flow_stages.is_work_start IS 'true = cycle time starts when a card first enters this stage. No flagged stage on the pipeline = its 2nd stage.';

-- Card age warning for stages WITHOUT an SLA, in days in the stage. NULL = defaults (3 / 7).
-- Stages with an SLA use >50% (attention) and >100% (danger) of it.
ALTER TABLE flow_pipelines ADD COLUMN IF NOT EXISTS age_attention_days integer;
ALTER TABLE flow_pipelines ADD COLUMN IF NOT EXISTS age_danger_days integer;
ALTER TABLE flow_pipelines DROP CONSTRAINT IF EXISTS flow_pipelines_age_days_check;
ALTER TABLE flow_pipelines ADD CONSTRAINT flow_pipelines_age_days_check
    CHECK ((age_attention_days IS NULL OR age_attention_days >= 1) AND (age_danger_days IS NULL OR age_danger_days >= 1));

-- Rollback:
--   ALTER TABLE flow_pipelines DROP COLUMN IF EXISTS age_danger_days, DROP COLUMN IF EXISTS age_attention_days;
--   ALTER TABLE flow_stages DROP COLUMN IF EXISTS is_work_start;
