<?php

namespace NextDeveloper\Flow\Database\Filters;

use Illuminate\Database\Eloquent\Builder;
use NextDeveloper\Commons\Database\Filters\AbstractQueryFilter;
        

/**
 * This class automatically puts where clause on database so that use can filter
 * data returned from the query.
 */
class PipelinesPerspectiveQueryFilter extends AbstractQueryFilter
{

    /**
     * @var Builder
     */
    protected $builder;

    public function name($value)
    {
        return $this->builder->where('name', 'ilike', '%' . $value . '%');
    }


    public function description($value)
    {
        return $this->builder->where('description', 'ilike', '%' . $value . '%');
    }


    /** true: pipelines with a live campaign behind them; false: campaign-less pipelines. */
    public function hasCampaign($value)
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN)
            ? $this->builder->whereNotNull('campaign_id')
            : $this->builder->whereNull('campaign_id');
    }

    /** sales | marketing | project | custom (leo4#1241). */
    public function kind($value)
    {
        return $this->builder->where('kind', $value);
    }

    public function objectType($value)
    {
        return $this->builder->where('object_type', 'ilike', '%' . $value . '%');
    }

        //  This is an alias function of objectType
    public function object_type($value)
    {
        return $this->objectType($value);
    }

    public function objectId($value)
    {
        return $this->builder->where('object_id', $value);
    }

        //  This is an alias function of objectId
    public function object_id($value)
    {
        return $this->objectId($value);
    }

    public function stageCount($value)
    {
        $operator = substr($value, 0, 1);

        if ($operator != '<' || $operator != '>') {
            $operator = '=';
        } else {
            $value = substr($value, 1);
        }

        return $this->builder->where('stage_count', $operator, $value);
    }

        //  This is an alias function of stageCount
    public function stage_count($value)
    {
        return $this->stageCount($value);
    }

    public function activeItemCount($value)
    {
        $operator = substr($value, 0, 1);

        if ($operator != '<' || $operator != '>') {
            $operator = '=';
        } else {
            $value = substr($value, 1);
        }

        return $this->builder->where('active_item_count', $operator, $value);
    }

        //  This is an alias function of activeItemCount
    public function active_item_count($value)
    {
        return $this->activeItemCount($value);
    }

    public function wonItemCount($value)
    {
        $operator = substr($value, 0, 1);

        if ($operator != '<' || $operator != '>') {
            $operator = '=';
        } else {
            $value = substr($value, 1);
        }

        return $this->builder->where('won_item_count', $operator, $value);
    }

        //  This is an alias function of wonItemCount
    public function won_item_count($value)
    {
        return $this->wonItemCount($value);
    }

    public function lostItemCount($value)
    {
        $operator = substr($value, 0, 1);

        if ($operator != '<' || $operator != '>') {
            $operator = '=';
        } else {
            $value = substr($value, 1);
        }

        return $this->builder->where('lost_item_count', $operator, $value);
    }

        //  This is an alias function of lostItemCount
    public function lost_item_count($value)
    {
        return $this->lostItemCount($value);
    }

    public function isTemplate($value)
    {
        return $this->builder->where('is_template', $value);
    }

        //  This is an alias function of isTemplate
    public function is_template($value)
    {
        return $this->isTemplate($value);
    }

    public function isSystem($value)
    {
        return $this->builder->where('is_system', $value);
    }

        //  This is an alias function of isSystem
    public function is_system($value)
    {
        return $this->isSystem($value);
    }

    public function isActive($value)
    {
        return $this->builder->where('is_active', $value);
    }

        //  This is an alias function of isActive
    public function is_active($value)
    {
        return $this->isActive($value);
    }

    public function createdAtStart($date)
    {
        return $this->builder->where('created_at', '>=', $date);
    }

    public function createdAtEnd($date)
    {
        return $this->builder->where('created_at', '<=', $date);
    }

    //  This is an alias function of createdAt
    public function created_at_start($value)
    {
        return $this->createdAtStart($value);
    }

    //  This is an alias function of createdAt
    public function created_at_end($value)
    {
        return $this->createdAtEnd($value);
    }

    public function updatedAtStart($date)
    {
        return $this->builder->where('updated_at', '>=', $date);
    }

    public function updatedAtEnd($date)
    {
        return $this->builder->where('updated_at', '<=', $date);
    }

    //  This is an alias function of updatedAt
    public function updated_at_start($value)
    {
        return $this->updatedAtStart($value);
    }

    //  This is an alias function of updatedAt
    public function updated_at_end($value)
    {
        return $this->updatedAtEnd($value);
    }

    public function deletedAtStart($date)
    {
        return $this->builder->where('deleted_at', '>=', $date);
    }

    public function deletedAtEnd($date)
    {
        return $this->builder->where('deleted_at', '<=', $date);
    }

    //  This is an alias function of deletedAt
    public function deleted_at_start($value)
    {
        return $this->deletedAtStart($value);
    }

    //  This is an alias function of deletedAt
    public function deleted_at_end($value)
    {
        return $this->deletedAtEnd($value);
    }

    public function iamAccountId($value)
    {
            $iamAccount = \NextDeveloper\IAM\Database\Models\Accounts::where('uuid', $value)->first();

        if($iamAccount) {
            return $this->builder->where('iam_account_id', '=', $iamAccount->id);
        }
    }


    public function iamUserId($value)
    {
            $iamUser = \NextDeveloper\IAM\Database\Models\Users::where('uuid', $value)->first();

        if($iamUser) {
            return $this->builder->where('iam_user_id', '=', $iamUser->id);
        }
    }


    public function responsibleIamUserId($value)
    {
            $responsibleIamUser = \NextDeveloper\IAM\Database\Models\Users::where('uuid', $value)->first();

        if($responsibleIamUser) {
            return $this->builder->where('responsible_iam_user_id', '=', $responsibleIamUser->id);
        }

        // An unknown person is responsible for nothing, rather than dropping the filter.
        return $this->builder->whereRaw('1 = 0');
    }

    // Filter by CRM sales team uuid (the pipeline's items are round-robined across it).
    public function crmSalesTeamId($value)
    {
        $team = \NextDeveloper\CRM\Database\Models\SalesTeams::withoutGlobalScopes()->where('uuid', $value)->first();

        if($team) {
            return $this->builder->where('crm_sales_team_id', '=', $team->id);
        }

        // An unknown team has no pipelines, rather than dropping the filter.
        return $this->builder->whereRaw('1 = 0');
    }

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE










}
