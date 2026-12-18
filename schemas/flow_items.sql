-- PostgreSQL
-- Polymorphic link between any object and a pipeline stage. One object can be in multiple pipelines but only one stage per pipeline.

CREATE TABLE flow_items (
    id                     bigint NOT NULL DEFAULT nextval('flow_items_id_seq'::regclass),
    uuid                   uuid NOT NULL DEFAULT gen_random_uuid(),
    flow_pipeline_id       bigint NOT NULL,
    flow_stage_id          bigint NOT NULL,
    object_type            text, -- The type of the linked object, e.g. crm_opportunity, support_ticket.
    object_id              bigint, -- The id of the linked object.
    position               integer NOT NULL DEFAULT 0, -- Kanban sort order within the stage.
    last_stage_changed_at  timestamp with time zone NOT NULL DEFAULT now(), -- Timestamp of the last stage transition. Used with flow_stages.sla_days to detect stale items.
    checklist_state        json, -- Completion state for the current stage checklist. Map of {key: {completed, completed_by, completed_at}}.
    iam_account_id         bigint,
    iam_user_id            bigint,
    is_blocked             boolean NOT NULL DEFAULT false, -- Stopped by something outside the team's control; see flow_item_block_events.
    blocked_reason_type    text, -- waiting_customer | internal_dependency | external_vendor | technical | other
    blocked_note           text, -- Required when blocked_reason_type = other.
    blocked_at             timestamp with time zone,
    blocked_by_iam_user_id bigint,
    is_owner_manual        boolean NOT NULL DEFAULT false, -- The owner was changed by hand: a new responsible person of the pipeline does not take this card over.
    created_at             timestamp with time zone NOT NULL DEFAULT now(),
    updated_at             timestamp with time zone NOT NULL DEFAULT now(),
    deleted_at             timestamp with time zone,
    CONSTRAINT flow_items_flow_pipeline_id_fkey FOREIGN KEY (flow_pipeline_id) REFERENCES flow_pipelines(id) ON DELETE CASCADE,
    CONSTRAINT flow_items_flow_stage_id_fkey FOREIGN KEY (flow_stage_id) REFERENCES flow_stages(id),
    CONSTRAINT flow_items_pkey PRIMARY KEY (id),
    CONSTRAINT flow_items_object_pair_check CHECK ((object_type IS NULL) = (object_id IS NULL)),
    CONSTRAINT flow_items_object_or_title_check CHECK (object_id IS NOT NULL OR (title IS NOT NULL AND btrim(title) <> '')),
    CONSTRAINT flow_items_flow_pipeline_id_object_type_object_id_key UNIQUE (flow_pipeline_id, object_type, object_id)
);

CREATE INDEX idx_flow_items_account ON public.flow_items USING btree (iam_account_id);
CREATE INDEX idx_flow_items_object ON public.flow_items USING btree (object_type, object_id);
CREATE INDEX idx_flow_items_pipeline ON public.flow_items USING btree (flow_pipeline_id);
CREATE INDEX idx_flow_items_stage ON public.flow_items USING btree (flow_stage_id);
CREATE INDEX idx_flow_items_stage_changed ON public.flow_items USING btree (last_stage_changed_at);
