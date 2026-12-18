<?php

namespace NextDeveloper\Flow\Http\Requests\Pipelines;

use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;

class PipelinesUpdateRequest extends AbstractFormRequest
{

    /**
     * @return array
     */
    public function rules()
    {
        return [
            'name' => 'nullable|string',
        'description' => 'nullable|string',
        'object_type' => 'nullable|string',
        'object_id' => 'nullable|integer',
        'is_template' => 'boolean',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
        'kind' => 'sometimes|string|in:sales,marketing,project,custom',
        // Must be a member of the pipeline's account; PipelinesService checks that (leo4#1399).
        'responsible_iam_user_id' => 'nullable|uuid',
        // CRM sales team the pipeline's items are round-robined across; PipelinesService checks the account.
        'crm_sales_team_id' => 'nullable|uuid',
        // Hours a card may stay blocked before its owner is notified (empty = no alert).
        'blocked_alert_hours' => 'nullable|integer|min:1',
        // Card age warning for stages without an SLA (days in stage); empty = defaults (3 / 7).
        'age_attention_days' => 'nullable|integer|min:1',
        'age_danger_days' => 'nullable|integer|min:1|gte:age_attention_days',
        // Also hand the open deals to the responsible person (manual owners and won/lost deals kept, leo4#1534).
        'assign_existing_items' => 'sometimes|boolean',
        ];
    }
    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE
}