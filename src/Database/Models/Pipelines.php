<?php

namespace NextDeveloper\Flow\Database\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use NextDeveloper\Commons\Database\Traits\HasStates;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Model;
use NextDeveloper\Commons\Database\Traits\Filterable;
use NextDeveloper\Flow\Database\Observers\PipelinesObserver;
use NextDeveloper\Commons\Database\Traits\UuidId;
use NextDeveloper\Commons\Database\Traits\HasObject;
use NextDeveloper\Commons\Common\Cache\Traits\CleanCache;
use NextDeveloper\Commons\Database\Traits\Taggable;
use NextDeveloper\Commons\Database\Traits\RunAsAdministrator;

/**
 * Pipelines model.
 *
 * @package  NextDeveloper\Flow\Database\Models
 * @property integer $id
 * @property string $uuid
 * @property string $name
 * @property string $description
 * @property string $object_type
 * @property integer $object_id
 * @property boolean $is_template
 * @property boolean $is_system
 * @property boolean $is_active
 * @property string $kind
 * @property integer $iam_account_id
 * @property integer $iam_user_id
 * @property integer $responsible_iam_user_id
 * @property integer $crm_sales_team_id
 * @property integer $last_assigned_iam_user_id
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property \Carbon\Carbon $deleted_at
 */
class Pipelines extends Model
{
    use Filterable, UuidId, CleanCache, Taggable, HasStates, RunAsAdministrator, HasObject;
    use SoftDeletes;

    public $timestamps = true;

    protected $table = 'flow_pipelines';


    /**
     @var array
     */
    protected $guarded = [];

    protected $fillable = [
            'name',
            'description',
            'object_type',
            'object_id',
            'is_template',
            'is_system',
            'is_active',
            'kind',
            'iam_account_id',
            'iam_user_id',
            'responsible_iam_user_id',
            // Sales team the pipeline's items are round-robined across, and the rotation cursor.
            'crm_sales_team_id',
            'last_assigned_iam_user_id',
            // Hours a card may stay blocked before the owner is notified (null = no alert).
            'blocked_alert_hours',
            // Card age warning when a stage has no SLA (days in stage): attention / danger.
            'age_attention_days',
            'age_danger_days',
    ];

    /**
      Here we have the fulltext fields. We can use these for fulltext search if enabled.
     */
    protected $fullTextFields = [

    ];

    /**
     @var array
     */
    protected $appends = [

    ];

    /**
     We are casting fields to objects so that we can work on them better
     *
     @var array
     */
    protected $casts = [
    'id' => 'integer',
    'blocked_alert_hours' => 'integer',
    'age_attention_days' => 'integer',
    'age_danger_days' => 'integer',
    'name' => 'string',
    'description' => 'string',
    'object_type' => 'string',
    'object_id' => 'integer',
    'is_template' => 'boolean',
    'is_system' => 'boolean',
    'is_active' => 'boolean',
    'kind' => 'string',
    'crm_sales_team_id' => 'integer',
    'last_assigned_iam_user_id' => 'integer',
    'created_at' => 'datetime',
    'updated_at' => 'datetime',
    'deleted_at' => 'datetime',
    ];

    /**
     We are casting data fields.
     *
     @var array
     */
    protected $dates = [
    'created_at',
    'updated_at',
    'deleted_at',
    ];

    /**
     @var array
     */
    protected $with = [

    ];

    /**
     @var int
     */
    protected $perPage = 20;

    /**
     @return void
     */
    public static function boot()
    {
        parent::boot();

        //  We create and add Observer even if we wont use it.
        parent::observe(PipelinesObserver::class);

        self::registerScopes();
    }

    public static function registerScopes()
    {
        $globalScopes = config('flow.scopes.global');
        $modelScopes = config('flow.scopes.flow_pipelines');

        if(!$modelScopes) { $modelScopes = [];
        }
        if (!$globalScopes) { $globalScopes = [];
        }

        $scopes = array_merge(
            $globalScopes,
            $modelScopes
        );

        if($scopes) {
            foreach ($scopes as $scope) {
                static::addGlobalScope(app($scope));
            }
        }
    }

    public function stages() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Flow\Database\Models\Stages::class);
    }

    public function items() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Flow\Database\Models\Items::class);
    }

    public function columns() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Flow\Database\Models\Columns::class);
    }

    public function automations() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Flow\Database\Models\Automations::class);
    }

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE











}
