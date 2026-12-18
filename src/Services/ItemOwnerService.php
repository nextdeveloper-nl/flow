<?php

namespace NextDeveloper\Flow\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Flow\Database\Models\Items;
use NextDeveloper\Flow\Database\Models\Stages;
use NextDeveloper\IAM\Helpers\UserHelper;

/**
 * One responsible person per card: flow_items.iam_user_id is the owner (nullable = "No owner").
 * Extra people are the card's watchers (flow_item_watchers), so there is no second owner field.
 *
 * Stage setting requires_owner: a card without an owner cannot enter that stage (same 422 / revert
 * handling as the WIP hard limit). Every owner change is logged in flow_item_owner_events.
 */
class ItemOwnerService
{
    private static ?bool $stageColumnExists = null;
    private static ?bool $eventTableExists  = null;

    /**
     * flow_stages.requires_owner exists (schemas/changes/2026_12_20_flow_item_ownership.sql).
     * Until that DDL has run, no stage requires an owner. Checked once per process.
     */
    public static function stageColumnExists(): bool
    {
        return self::$stageColumnExists ??= Schema::hasColumn('flow_stages', 'requires_owner');
    }

    public static function eventTableExists(): bool
    {
        return self::$eventTableExists ??= Schema::hasTable('flow_item_owner_events');
    }

    /**
     * requires_owner of every stage of a pipeline, keyed by stage id (the board payload). Empty before the DDL.
     *
     * @return array<int, bool>
     */
    public static function requiresOwnerForPipeline(int $pipelineId): array
    {
        if (!self::stageColumnExists()) {
            return [];
        }

        return Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipelineId)
            ->whereNull('deleted_at')
            ->get(['id', 'requires_owner'])
            ->mapWithKeys(fn ($s) => [(int) $s->id => (bool) $s->requires_owner])
            ->all();
    }

    /**
     * requires_owner to copy when a stage is cloned. Empty before the DDL.
     *
     * @return array<string, bool>
     */
    public static function cloneAttributes(Stages $stage): array
    {
        return self::stageColumnExists() ? ['requires_owner' => (bool) $stage->requires_owner] : [];
    }

    /**
     * Pure rule: may a card with this owner enter a stage?
     */
    public static function entryAllowed(bool $requiresOwner, ?int $ownerId): bool
    {
        return !$requiresOwner || $ownerId !== null;
    }

    public static function blockedMessage(string $stageName): string
    {
        return "Stage '{$stageName}' requires an owner. Assign the task to someone first.";
    }

    /**
     * Rejects (HTTP 422, error key iam_user_id so the UI can offer "Assign to me and move") a card without an
     * owner entering a stage that requires one. Call only when the card really enters the stage.
     *
     * @throws ValidationException
     */
    public static function assertCanEnter(Stages $stage, ?int $ownerId): void
    {
        if (!self::stageColumnExists()) {
            return;
        }

        // Re-read: the caller's copy may predate a settings change.
        $requires = (bool) Stages::withoutGlobalScopes()->where('id', $stage->id)->value('requires_owner');

        if (!self::entryAllowed($requires, $ownerId)) {
            throw ValidationException::withMessages([
                'iam_user_id' => [self::blockedMessage($stage->name)],
            ]);
        }
    }

    /**
     * The iam_users.id behind an owner_id (uuid) given by a request, or null to clear the owner.
     * The new owner must be a member of the caller's current account.
     *
     * @throws NotAllowedException when the user is not a member of this account.
     */
    public static function resolveOwnerId(?string $ownerUuid): ?int
    {
        if ($ownerUuid === null || $ownerUuid === '') {
            return null;
        }

        $userId = DB::table('iam_users')->where('uuid', $ownerUuid)->value('id');

        $isMember = $userId && DB::table('iam_account_user')
            ->where('iam_user_id', $userId)
            ->where('iam_account_id', UserHelper::currentAccount()->id)
            ->exists();

        if (!$isMember) {
            throw new NotAllowedException('The owner is not a member of this account.');
        }

        return (int) $userId;
    }

    /**
     * Logs an owner change. Only changes are logged (same owner twice writes nothing).
     * Query insert: owner changes also happen from jobs with nobody logged in.
     */
    public static function logChange(Items $item, ?int $fromUserId, ?int $toUserId, ?int $changedBy): void
    {
        if ($fromUserId === $toUserId || !self::eventTableExists()) {
            return;
        }

        DB::table('flow_item_owner_events')->insert(self::eventRow(
            (int) $item->id,
            $item->iam_account_id ? (int) $item->iam_account_id : null,
            $fromUserId,
            $toUserId,
            $changedBy
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public static function eventRow(int $itemId, ?int $accountId, ?int $fromUserId, ?int $toUserId, ?int $changedBy): array
    {
        return [
            'uuid'                    => (string) Str::uuid(),
            'flow_item_id'            => $itemId,
            'iam_account_id'          => $accountId,
            'from_iam_user_id'        => $fromUserId,
            'to_iam_user_id'          => $toUserId,
            'changed_by_iam_user_id'  => $changedBy,
            'created_at'              => Carbon::now(),
        ];
    }
}
