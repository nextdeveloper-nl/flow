<?php

namespace NextDeveloper\Flow\Http\Controllers\Items;

use Illuminate\Http\Request;
use NextDeveloper\Flow\Http\Controllers\AbstractController;
use NextDeveloper\Commons\Http\Response\ResponsableFactory;
use NextDeveloper\Flow\Http\Requests\Items\ItemsUpdateRequest;
use NextDeveloper\Flow\Database\Filters\ItemsQueryFilter;
use NextDeveloper\Flow\Database\Models\Items;
use NextDeveloper\Flow\Services\ItemsService;
use NextDeveloper\Flow\Services\AutomationRunsService;
use NextDeveloper\Flow\Http\Requests\Items\ItemsCreateRequest;
use NextDeveloper\Commons\Http\Traits\Tags as TagsTrait;use NextDeveloper\Commons\Http\Traits\Addresses as AddressesTrait;
class ItemsController extends AbstractController
{
    private $model = Items::class;

    use TagsTrait;
    use AddressesTrait;
    /**
     * This method returns the list of items.
     *
     * optional http params:
     * - paginate: If you set paginate parameter, the result will be returned paginated.
     *
     * @param  ItemsQueryFilter $filter  An object that builds search query
     * @param  Request          $request Laravel request object, this holds all data about request. Automatically populated.
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(ItemsQueryFilter $filter, Request $request)
    {
        $data = ItemsService::get($filter, $request->all());

        return ResponsableFactory::makeResponse($this, $data);
    }

    /**
     * This function returns the list of actions that can be performed on this object.
     *
     * @return void
     */
    public function getActions()
    {
        $data = ItemsService::getActions();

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
        $actionId = ItemsService::doAction($objectId, $action, request()->all());

        return $this->withArray(
            [
            'action_id' =>  $actionId
            ]
        );
    }

    /**
     * This method receives ID for the related model and returns the item to the client.
     *
     * @param  $itemsId
     * @return mixed|null
     * @throws \Laravel\Octane\Exceptions\DdException
     */
    public function show($ref)
    {
        //  Here we are not using Laravel Route Model Binding. Please check routeBinding.md file
        //  in NextDeveloper Platform Project
        $model = ItemsService::getByRef($ref);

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
        $objects = ItemsService::relatedObjects($ref, $subObject);

        return ResponsableFactory::makeResponse($this, $objects);
    }

    /**
     * This method created Items object on database.
     *
     * @param  ItemsCreateRequest $request
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function store(ItemsCreateRequest $request)
    {
        if($request->has('validateOnly') && $request->get('validateOnly') == true) {
            return [
                'validation'    =>  'success'
            ];
        }

        $model = ItemsService::create($request->validated());

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method updates Items object on database.
     *
     * @param  $itemsId
     * @param  ItemsUpdateRequest $request
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function update($itemsId, ItemsUpdateRequest $request)
    {
        if($request->has('validateOnly') && $request->get('validateOnly') == true) {
            return [
                'validation'    =>  'success'
            ];
        }

        $model = ItemsService::update($itemsId, $request->validated());

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method updates Items object on database.
     *
     * @param  $itemsId
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function destroy($itemsId)
    {
        $model = ItemsService::delete($itemsId);

        return $this->noContent();
    }

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * Links a card to a record: { object_type, object_id (uuid) } (leo4#1243).
     */
    /**
     * Marks the card as blocked, with a reason (see ItemBlockService).
     */
    public function block(\NextDeveloper\Flow\Http\Requests\Items\ItemsBlockRequest $request, $itemsId)
    {
        $data = $request->validated();

        return ResponsableFactory::makeResponse($this, \NextDeveloper\Flow\Services\ItemBlockService::block($itemsId, $data['reason_type'], $data['note'] ?? null));
    }

    /**
     * Clears the blocked flag.
     */
    public function unblock($itemsId)
    {
        return ResponsableFactory::makeResponse($this, \NextDeveloper\Flow\Services\ItemBlockService::unblock($itemsId));
    }

    public function link(\NextDeveloper\Flow\Http\Requests\Items\ItemsLinkRequest $request, $itemsId)
    {
        $data = $request->validated();

        return ResponsableFactory::makeResponse($this, ItemsService::linkObject($itemsId, $data['object_type'], $data['object_id']));
    }

    /**
     * Detaches the record from a card on a custom pipeline (leo4#1243).
     */
    public function unlink($itemsId)
    {
        return ResponsableFactory::makeResponse($this, ItemsService::unlinkObject($itemsId));
    }

    /**
     * Debug mode: the card's stage moves, automation runs with a reason code for
     * each failure or skip, and a check of its current stage's automations (panel-v6.2#415).
     *
     * @param  string $itemsId
     * @return \Illuminate\Http\JsonResponse
     */
    public function debug($itemsId)
    {
        return ResponsableFactory::makeResponse($this, AutomationRunsService::itemTimeline($itemsId));
    }
}
