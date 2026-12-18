-- PostgreSQL
-- Ordered stages within a pipeline.

CREATE TABLE flow_stages (
    id                bigint NOT NULL DEFAULT nextval('flow_stages_id_seq'::regclass),
    uuid              uuid NOT NULL DEFAULT gen_random_uuid(),
    flow_pipeline_id  bigint NOT NULL,
    name              text NOT NULL,
    color             text,
    position          integer NOT NULL DEFAULT 0, -- Sort order of the stage within its pipeline.
    probability       smallint NOT NULL DEFAULT 0, -- Default win probability % assigned to items entering this stage.
    sla_days          integer, -- Max days an item should stay in this stage before being flagged as stale.
    is_won            boolean NOT NULL DEFAULT false, -- Marks this stage as the closed-won terminal stage.
    is_lost           boolean NOT NULL DEFAULT false, -- Marks this stage as the closed-lost terminal stage.
    checklist         json, -- Checklist definition for this stage. Array of {key, label, required}. Completion state is tracked on flow_items.checklist_state.
    wip_limit         integer, -- Max active cards in this stage at once (WIP limit). NULL = no limit. Not the SLA.
    wip_mode          text NOT NULL DEFAULT 'soft', -- soft = warn when exceeded, hard = reject entering a full stage.
    is_work_start     boolean NOT NULL DEFAULT false, -- Cycle time starts when a card first enters this stage (default: the 2nd stage).
    sla_pauses_when_blocked boolean NOT NULL DEFAULT false, -- Blocked time is excluded from this stage's SLA.
    requires_owner    boolean NOT NULL DEFAULT false, -- A card without an owner cannot enter this stage.
    is_active         boolean NOT NULL DEFAULT true,
    created_at        timestamp with time zone NOT NULL DEFAULT now(),
    updated_at        timestamp with time zone NOT NULL DEFAULT now(),
    deleted_at        timestamp with time zone,
    CONSTRAINT flow_stages_flow_pipeline_id_fkey FOREIGN KEY (flow_pipeline_id) REFERENCES flow_pipelines(id) ON DELETE CASCADE,
    CONSTRAINT flow_stages_pkey PRIMARY KEY (id),
    CONSTRAINT flow_stages_wip_limit_check CHECK (wip_limit IS NULL OR wip_limit >= 1),
    CONSTRAINT flow_stages_wip_mode_check CHECK (wip_mode IN ('soft', 'hard'))
);

CREATE INDEX idx_flow_stages_pipeline ON public.flow_stages USING btree (flow_pipeline_id);
CREATE INDEX idx_flow_stages_position ON public.flow_stages USING btree (flow_pipeline_id, "position");
