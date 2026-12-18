<?php

namespace NextDeveloper\Flow\Http\Requests\Stages;

use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;

class StagesCreateRequest extends AbstractFormRequest
{

    /**
     * @return array
     */
    public function rules()
    {
        return [
            'flow_pipeline_id' => 'required|exists:flow_pipelines,uuid|uuid',
        'name' => 'required|string',
        'color' => 'nullable|string',
        'position' => 'integer',
        'probability' => 'integer|min:0|max:100',
        'sla_days' => 'nullable|integer',
        'is_won' => 'boolean',
        'is_lost' => 'boolean',
        'checklist' => 'nullable',
        // WIP limit: max cards in the stage at once (empty = no limit). Not the SLA (sla_days).
        'wip_limit' => 'nullable|integer|min:1',
        'wip_mode' => 'nullable|in:soft,hard',
        // Ownership rule: cards without an owner cannot enter this stage.
        'requires_owner' => 'boolean',
        // Blocked: time spent blocked does not count against this stage's SLA.
        'sla_pauses_when_blocked' => 'boolean',
        // Metrics: cycle time starts when a card first enters this stage (default: the 2nd stage).
        'is_work_start' => 'boolean',
        'is_active' => 'boolean',
        ];
    }
    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE
}