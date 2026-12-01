-- PostgreSQL — a CRM sales team per pipeline: new items are assigned round-robin across the team.
-- Run once per environment (by hand). Idempotent. Existing rows are not changed (both stay NULL).
--
-- Assignment order for a new item: sales team (round-robin) -> responsible_iam_user_id -> creator.

-- 1. Columns. No FK on the team: the CRM module is deployed separately; PipelinesService checks the account on write.
ALTER TABLE flow_pipelines ADD COLUMN IF NOT EXISTS crm_sales_team_id bigint;
ALTER TABLE flow_pipelines ADD COLUMN IF NOT EXISTS last_assigned_iam_user_id bigint;

COMMENT ON COLUMN flow_pipelines.crm_sales_team_id IS
    'crm_sales_teams.id. When set, new items are assigned round-robin to the members of this team.';
COMMENT ON COLUMN flow_pipelines.last_assigned_iam_user_id IS
    'Round-robin cursor: the iam_users.id the last item was assigned to. Reset when the team changes.';

CREATE INDEX IF NOT EXISTS idx_flow_pipelines_sales_team ON flow_pipelines USING btree (crm_sales_team_id);

-- 2. The perspective exposes the team (new column at the end: CREATE OR REPLACE VIEW cannot reorder columns).
CREATE OR REPLACE VIEW flow_pipelines_perspective AS
SELECT fp.id,
    fp.uuid,
    fp.name,
    fp.description,
    fp.object_type,
    fp.object_id,
    fp.is_template,
    fp.is_system,
    fp.is_active,
    fp.iam_account_id,
    fp.iam_user_id,
    fp.created_at,
    fp.updated_at,
    fp.deleted_at,
    COALESCE(sc.stage_count, 0::bigint) AS stage_count,
    COALESCE(ic.active_item_count, 0::bigint) AS active_item_count,
    COALESCE(ic.won_item_count, 0::bigint) AS won_item_count,
    COALESCE(ic.lost_item_count, 0::bigint) AS lost_item_count,
    fp.kind,
    camp.uuid AS campaign_id,
    camp.campaign_type,
    fp.responsible_iam_user_id,
    ru.fullname AS responsible_name,
    fp.crm_sales_team_id
   FROM flow_pipelines fp
     LEFT JOIN ( SELECT flow_stages.flow_pipeline_id,
            count(*) AS stage_count
           FROM flow_stages
          WHERE flow_stages.deleted_at IS NULL AND flow_stages.is_active = true
          GROUP BY flow_stages.flow_pipeline_id) sc ON sc.flow_pipeline_id = fp.id
     LEFT JOIN ( SELECT fi.flow_pipeline_id,
            count(*) AS active_item_count,
            count(*) FILTER (WHERE fs.is_won = true) AS won_item_count,
            count(*) FILTER (WHERE fs.is_lost = true) AS lost_item_count
           FROM flow_items fi
             JOIN flow_stages fs ON fs.id = fi.flow_stage_id
          WHERE fi.deleted_at IS NULL
          GROUP BY fi.flow_pipeline_id) ic ON ic.flow_pipeline_id = fp.id
     -- The live campaign behind the pipeline, linked either way round (one row per pipeline).
     LEFT JOIN LATERAL ( SELECT c.uuid, c.campaign_type
           FROM crm_campaigns c
          WHERE c.deleted_at IS NULL
            AND ((fp.object_type LIKE '%Campaigns' AND fp.object_id = c.id) OR c.flow_pipeline_id = fp.id)
          ORDER BY c.id
         LIMIT 1) camp ON true
     -- The pipeline's responsible person (leo4#1399).
     LEFT JOIN iam_users ru ON ru.id = fp.responsible_iam_user_id;

-- Rollback:
--   DROP VIEW flow_pipelines_perspective; (re-run the previous schemas/flow_pipelines_perspective.sql)
--   ALTER TABLE flow_pipelines DROP COLUMN IF EXISTS crm_sales_team_id, DROP COLUMN IF EXISTS last_assigned_iam_user_id;
