<?php

namespace NextDeveloper\Flow\Http\Requests\Items;

use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;

/**
 * POST /flow/items/{id}/block: stop a card with a reason. The note is required for 'other'
 * (the service re-checks, so a non-HTTP caller cannot skip it).
 */
class ItemsBlockRequest extends AbstractFormRequest
{
    public function rules(): array
    {
        return [
            'reason_type' => 'required|string|in:waiting_customer,internal_dependency,external_vendor,technical,other',
            'note' => 'nullable|string|required_if:reason_type,other',
        ];
    }
}
