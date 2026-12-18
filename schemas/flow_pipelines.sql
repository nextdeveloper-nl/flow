-- PostgreSQL
-- Named pipeline definitions. Generic — works with any object type in the system.

CREATE TABLE flow_pipelines (
    id              bigint NOT NULL DEFAULT nextval('flow_pipelines_id_seq'::regclass),
    uuid            uuid NOT NULL DEFAULT gen_random_uuid(),
    name            text NOT NULL,
    description     text,
    object_type     text, -- Advisory: the object type this pipeline is designed for, e.g. crm_opportunity, support_ticket.
    object_id       bigint, -- Reverse relation: id of the object_type row this pipeline belongs to (e.g. crm_campaigns.id).
    is_template     boolean NOT NULL DEFAULT false, -- If true, this pipeline is a reusable blueprint accounts can clone from.
    is_system       boolean NOT NULL DEFAULT false, -- If true, this pipeline is a system-level template not owned by any account.
    is_active       boolean NOT NULL DEFAULT true,
    kind            text NOT NULL DEFAULT 'custom', -- What the pipeline is for: sales | marketing | project | custom. Not the item type (see object_type).
    iam_account_id  bigint,
    iam_user_id     bigint, -- Creator. flow-user's update/delete policy treats this as the owner.
    responsible_iam_user_id bigint, -- The person responsible for the pipeline (a member of iam_account_id). leo4#1399.
    crm_sales_team_id bigint, -- crm_sales_teams.id: new items are assigned round-robin to this team's members.
    last_assigned_iam_user_id bigint, -- Round-robin cursor (iam_users.id of the last assignee).
    age_attention_days integer, -- Card age warning (days in stage) for stages without an SLA. NULL = default 3.
    age_danger_days integer, -- Same, danger. NULL = default 7.
    blocked_alert_hours integer, -- Hours a card may stay blocked before its owner is notified. NULL = no alert.
    created_at      timestamp with time zone NOT NULL DEFAULT now(),
    updated_at      timestamp with time zone NOT NULL DEFAULT now(),
    deleted_at      timestamp with time zone,
    CONSTRAINT flow_pipelines_pkey PRIMARY KEY (id),
    CONSTRAINT flow_pipelines_responsible_iam_user_id_fkey FOREIGN KEY (responsible_iam_user_id) REFERENCES iam_users (id) ON DELETE SET NULL,
    CONSTRAINT flow_pipelines_kind_check CHECK (kind IN ('sales', 'marketing', 'project', 'custom'))
);

CREATE INDEX idx_flow_pipelines_account ON public.flow_pipelines USING btree (iam_account_id);
CREATE INDEX idx_flow_pipelines_is_template ON public.flow_pipelines USING btree (is_template);
CREATE INDEX idx_flow_pipelines_object_type ON public.flow_pipelines USING btree (object_type);
CREATE INDEX idx_flow_pipelines_object_id ON public.flow_pipelines USING btree (object_id);
CREATE INDEX idx_flow_pipelines_kind ON public.flow_pipelines USING btree (kind);
CREATE INDEX idx_flow_pipelines_responsible ON public.flow_pipelines USING btree (responsible_iam_user_id);
CREATE INDEX idx_flow_pipelines_sales_team ON public.flow_pipelines USING btree (crm_sales_team_id);
