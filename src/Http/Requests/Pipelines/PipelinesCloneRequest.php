<?php

namespace NextDeveloper\Flow\Http\Requests\Pipelines;

use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;

/**
 * POST /flow/pipelines/{id}/clone — copy a pipeline with its stages, columns, automations and campaigns (panel-v6.2#364).
 */
class PipelinesCloneRequest extends AbstractFormRequest
{
    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'include_automations' => 'sometimes|boolean',
            'include_campaigns' => 'sometimes|boolean',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Give the new pipeline a name.',
            'name.max' => 'The name may not be longer than 255 characters.',
            'include_automations.boolean' => 'Include automations must be true or false.',
            'include_campaigns.boolean' => 'Include campaigns must be true or false.',
        ];
    }
}
