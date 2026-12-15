<?php

namespace NextDeveloper\Flow\Helpers;

/**
 * Which deals of a pipeline follow its responsible person (leo4#1534).
 *
 * The responsible person is the default owner of every deal in the pipeline. A deal follows when its
 * responsible person is set or changed, unless:
 *  - someone changed the deal's owner by hand (flow_items.is_owner_manual): that choice is kept,
 *  - the deal is closed (its stage is a won or lost stage): closed deals keep the owner who worked them,
 *  - the deal (card and opportunity) already belongs to the responsible person: nothing to do.
 */
class ResponsibleOwnerRule
{
    /**
     * @param  bool  $isOwnerManual  flow_items.is_owner_manual
     * @param  bool  $isClosed  the item's stage is a won or lost stage
     * @param  int|null  $itemOwnerId  flow_items.iam_user_id
     * @param  bool  $hasObject  an opportunity is linked to the card (and still exists)
     * @param  int|null  $objectOwnerId  iam_user_id of that opportunity (null when it has no owner)
     * @param  int  $responsibleId  the pipeline's responsible person
     */
    public static function shouldFollow(
        bool $isOwnerManual,
        bool $isClosed,
        ?int $itemOwnerId,
        bool $hasObject,
        ?int $objectOwnerId,
        int $responsibleId
    ): bool {
        if ($isOwnerManual || $isClosed) {
            return false;
        }

        // No opportunity behind the card (deleted): only the card's owner counts.
        if (! $hasObject) {
            return $itemOwnerId !== $responsibleId;
        }

        return $itemOwnerId !== $responsibleId || $objectOwnerId !== $responsibleId;
    }
}
