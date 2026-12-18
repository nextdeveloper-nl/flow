<?php

namespace NextDeveloper\Flow\Http\Requests\Items;

use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;

class ItemsUpdateRequest extends AbstractFormRequest
{

    /**
     * @return array
     */
    public function rules()
    {
        return [
            'flow_pipeline_id' => 'nullable|exists:flow_pipelines,uuid|uuid',
        'flow_stage_id' => 'nullable|exists:flow_stages,uuid|uuid',
        'object_type' => 'nullable|string',
        'object_id' => 'nullable',
        'title' => 'nullable|string|max:255',
        'position' => 'integer',
        'last_stage_changed_at' => 'date',
        'checklist_state' => 'nullable',
        // Ownership: one responsible person. owner_id = uuid of an account member (null clears the owner).
        'owner_id' => 'nullable|uuid|exists:iam_users,uuid',
        'assign_to_me' => 'boolean',
        ];
    }
    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE
}