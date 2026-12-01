<?php

namespace NextDeveloper\Flow\Services;

use Illuminate\Support\Facades\DB;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\CRM\Database\Models\Opportunities;
use NextDeveloper\CRM\Database\Models\Tasks;
use NextDeveloper\CRM\Services\SalesTeamsService;
use NextDeveloper\Flow\Database\Models\Pipelines;
use NextDeveloper\IAM\Helpers\UserHelper;

/**
 * Decides who a new flow item (and the CRM object behind it) is assigned to, from the pipeline's setup:
 *  1. the pipeline has a CRM sales team: round-robin across the team members (team wins),
 *  2. otherwise, or when the team has nobody: the pipeline's responsible person,
 *  3. otherwise nobody: the item keeps its default owner (the creator).
 */
class ItemAssignmentService
{
    /**
     * The object types whose iam_user_id is the person working on them (so it follows the item's assignee).
     */
    private const OWNED_OBJECTS = [
        'NextDeveloper\CRM\Opportunities' => Opportunities::class,
        'NextDeveloper\CRM\Tasks'         => Tasks::class,
    ];

    /**
     * The iam_users.id the new item should be assigned to, or null when the pipeline has no assignment setup.
     *
     * @param int|null    $currentObjectOwnerId iam_user_id the linked object already has, if any. A team
     *                                          member who already owns the object keeps it (no reshuffle).
     */
    public static function resolveAssignee(int $pipelineId, int $accountId, ?int $currentObjectOwnerId = null): ?int
    {
        // Unscoped: the user creating the card may not be allowed to read the pipeline's assignment columns.
        $pipeline = Pipelines::withoutGlobalScopes()->where('id', $pipelineId)->first();

        // Security: only pipelines of the caller's own account drive an assignment, never another tenant's.
        if (!$pipeline || (int) $pipeline->iam_account_id !== $accountId) {
            return null;
        }

        if ($pipeline->crm_sales_team_id) {
            $assignee = self::pickTeamMember($pipeline, $currentObjectOwnerId);

            if ($assignee) {
                return $assignee;
            }
        }

        // No team, or an empty team: fall back to the responsible person.
        return $pipeline->responsible_iam_user_id ? (int) $pipeline->responsible_iam_user_id : null;
    }

    /**
     * Next team member after the one stored in flow_pipelines.last_assigned_iam_user_id (ascending user id,
     * wrapping around). The pipeline row is locked while the cursor moves, so two cards created at the
     * same moment never get the same person.
     */
    private static function pickTeamMember(Pipelines $pipeline, ?int $currentObjectOwnerId): ?int
    {
        $members = SalesTeamsService::getOrderedMemberIds((int) $pipeline->crm_sales_team_id);

        if (count($members) === 0) {
            return null;
        }

        // The object is already worked on by a team member: keep them, the rotation is not used up.
        if ($currentObjectOwnerId && in_array($currentObjectOwnerId, $members, true)) {
            return $currentObjectOwnerId;
        }

        return DB::transaction(function () use ($pipeline, $members) {
            $locked = DB::table('flow_pipelines')->where('id', $pipeline->id)->lockForUpdate()->first();
            $last   = (int) ($locked->last_assigned_iam_user_id ?? 0);

            // First member with an id above the cursor; wrap to the first member.
            $next = $members[0];
            foreach ($members as $memberId) {
                if ($memberId > $last) {
                    $next = $memberId;
                    break;
                }
            }

            // Cursor bookkeeping only (not a user-facing write), so it does not touch updated_at or the board cache.
            DB::table('flow_pipelines')->where('id', $pipeline->id)->update(['last_assigned_iam_user_id' => $next]);

            return $next;
        });
    }

    /**
     * Makes the CRM object behind a flow item belong to the assignee too: the board shows the object's owner
     * for opportunities, so only changing the item would leave the two out of sync.
     * Objects that have no per-person owner (accounts, tickets...) are left alone.
     */
    public static function assignObject(?string $objectType, ?int $objectId, int $assigneeId, int $accountId): void
    {
        $class = self::OWNED_OBJECTS[$objectType] ?? null;

        if (!$class || !$objectId) {
            return;
        }

        // Security: the caller must be able to see the object through the normal scopes (AuthorizationScope),
        // so a restricted user can not re-own a record of the same account they have no access to.
        if (!$class::where('id', $objectId)->exists()) {
            return;
        }

        $object = $class::withoutGlobalScopes()->where('id', $objectId)->first();

        // Security: the privileged write below only happens on an object of the caller's own account.
        // object_id can arrive as a raw integer (not resolved through a scoped uuid lookup), so check here.
        if (!$object || (int) $object->iam_account_id !== $accountId || (int) $object->iam_user_id === $assigneeId) {
            return;
        }

        // Run as admin: the card creator may not be allowed to write iam_user_id on the object (same as CRM ChangeOwner).
        UserHelper::runAsAdmin(function () use ($object, $assigneeId) {
            $object->update(['iam_user_id' => $assigneeId]);
        });

        // Drop cached representations of the object so the new owner shows up. Takes the UUID, not the id.
        CacheHelper::deleteKeys(get_class($object), $object->uuid);
    }

    /**
     * Owner (iam_user_id) of the object behind a card, for objects that have one.
     */
    public static function objectOwnerId(?string $objectType, ?int $objectId, int $accountId): ?int
    {
        $class = self::OWNED_OBJECTS[$objectType] ?? null;

        if (!$class || !$objectId) {
            return null;
        }

        // Only objects the caller can see (normal scopes) and of the caller's account: another tenant's or
        // an invisible record's owner must not influence the rotation.
        $owner = $class::where('id', $objectId)
            ->where('iam_account_id', $accountId)
            ->value('iam_user_id');

        return $owner ? (int) $owner : null;
    }
}
