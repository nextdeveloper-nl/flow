-- PostgreSQL — plusclouds/leo4#1534: the pipeline's responsible person is the default owner of its deals,
-- but an owner someone picked by hand is kept.
-- Run once per environment (by hand), BEFORE deploying the flow release that reads it. Idempotent.
--
-- Set to true by ItemsService::update() whenever an owner is given explicitly (the CRM change-owner action).
-- PipelinesService::assignResponsibleToItems() skips these cards and never sets the flag itself.

-- 1. Column. Existing cards start as "not manual" (they follow the responsible person) ...
ALTER TABLE flow_items ADD COLUMN IF NOT EXISTS is_owner_manual boolean NOT NULL DEFAULT false;

COMMENT ON COLUMN flow_items.is_owner_manual IS
    'true when someone changed the owner of this card by hand: changing the pipeline''s responsible person leaves it alone.';

-- 2. ... except the deals already reassigned by hand: an opportunity with a finished change-owner action.
UPDATE flow_items fi
   SET is_owner_manual = true
 WHERE fi.is_owner_manual = false
   AND fi.object_type = 'NextDeveloper\CRM\Opportunities'
   AND EXISTS (
        SELECT 1
          FROM common_actions ca
         WHERE ca.action = 'NextDeveloper\CRM\Actions\Opportunities\ChangeOwner'
           AND ca.object_type = 'NextDeveloper\CRM\Database\Models\Opportunities'
           AND ca.object_id = fi.object_id
           AND ca.progress = 100
   );

-- Rollback:
--   ALTER TABLE flow_items DROP COLUMN IF EXISTS is_owner_manual;
