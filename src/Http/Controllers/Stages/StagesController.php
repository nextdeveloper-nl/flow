<?php

namespace NextDeveloper\Flow\Http\Controllers\Stages;

use Illuminate\Http\Request;
use NextDeveloper\Flow\Http\Controllers\AbstractController;
use NextDeveloper\Commons\Http\Response\ResponsableFactory;
use NextDeveloper\Flow\Http\Requests\Stages\StagesUpdateRequest;
use NextDeveloper\Flow\Database\Filters\StagesQueryFilter;
use NextDeveloper\Flow\Database\Models\Stages;
use NextDeveloper\Flow\Services\StagesService;
use NextDeveloper\Flow\Http\Requests\Stages\StagesCreateRequest;
use NextDeveloper\Commons\Http\Traits\Tags as TagsTrait;use NextDeveloper\Commons\Http\Traits\Addresses as AddressesTrait;
class StagesController extends AbstractController
{
    private $model = Stages::class;

    use TagsTrait;
    use AddressesTrait;
    /**
     * This method returns the list of stages.
     *
     * optional http params:
     * - paginate: If you set paginate parameter, the result will be returned paginated.
     *
     * @param  StagesQueryFilter $filter  An object that builds search query
     * @param  Request           $request Laravel request object, this holds all data about request. Automatically populated.
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(StagesQueryFilter $filter, Request $request)
    {
        $data = StagesService::get($filter, $request->all());

        return ResponsableFactory::makeResponse($this, $data);
    }

    /**
     * This function returns the list of actions that can be performed on this object.
     *
     * @return void
     */
    public function getActions()
    {
        $data = StagesService::getActions();

        return ResponsableFactory::makeResponse($this, $data);
    }

    /**
     * Makes the related action to the object
     *
     * @param  $objectId
     * @param  $action
     * @return array
     */
    public function doAction($objectId, $action)
    {
        $actionId = StagesService::doAction($objectId, $action, request()->all());

        return $this->withArray(
            [
            'action_id' =>  $actionId
            ]
        );
    }

    /**
     * This method receives ID for the related model and returns the item to the client.
     *
     * @param  $stagesId
     * @return mixed|null
     * @throws \Laravel\Octane\Exceptions\DdException
     */
    public function show($ref)
    {
        //  Here we are not using Laravel Route Model Binding. Please check routeBinding.md file
        //  in NextDeveloper Platform Project
        $model = StagesService::getByRef($ref);

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method returns the list of sub objects the related object. Sub object means an object which is preowned by
     * this object.
     *
     * It can be tags, addresses, states etc.
     *
     * @param  $ref
     * @param  $subObject
     * @return void
     */
    public function relatedObjects($ref, $subObject)
    {
        $objects = StagesService::relatedObjects($ref, $subObject);

        return ResponsableFactory::makeResponse($this, $objects);
    }

    /**
     * This method created Stages object on database.
     *
     * @param  StagesCreateRequest $request
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function store(StagesCreateRequest $request)
    {
        if($request->has('validateOnly') && $request->get('validateOnly') == true) {
            return [
                'validation'    =>  'success'
            ];
        }

        $model = StagesService::create($request->validated());

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method updates Stages object on database.
     *
     * @param  $stagesId
     * @param  StagesUpdateRequest $request
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function update($stagesId, StagesUpdateRequest $request)
    {
        if($request->has('validateOnly') && $request->get('validateOnly') == true) {
            return [
                'validation'    =>  'success'
            ];
        }

        $model = StagesService::update($stagesId, $request->validated());

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method updates Stages object on database.
     *
     * @param  $stagesId
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function destroy($stagesId)
    {
        $model = StagesService::delete($stagesId);

        return $this->noContent();
    }

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * Fields a card needs before entering this stage: { data: [column uuid] } (leo4#1243).
     */
    public function requiredColumns($stagesId)
    {
        return ResponsableFactory::makeResponse($this, StagesService::requiredColumnUuids($stagesId));
    }

    /**
     * Suggested WIP limit of the stage, or an empty answer when there is no SLA / history to base it on.
     */
    public function wipSuggestion($stagesId)
    {
        return ResponsableFactory::makeResponse($this, StagesService::wipSuggestion($stagesId) ?? []);
    }

    /**
     * Replaces the stage's required fields: { flow_column_ids: [column uuid] } (leo4#1243).
     */
    public function syncRequiredColumns(\NextDeveloper\Flow\Http\Requests\Stages\StagesRequiredColumnsRequest $request, $stagesId)
    {
        return ResponsableFactory::makeResponse($this, StagesService::syncRequiredColumns($stagesId, $request->validated()['flow_column_ids'] ?? []));
    }

}
