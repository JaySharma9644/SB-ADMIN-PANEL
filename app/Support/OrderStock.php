<?php

namespace App\Support;

use App\Helpers\AddonHelper;
use App\Helpers\ProductHelper;
use App\Models\OrderItem;

/**
 * The stock an order line owns, moved exactly once.
 *
 * An unpaid online order used to lean on the customer's cart for its reservation: remove the
 * cart line (released), then delete the order (released again from what other carts held).
 * Release and commit also used the order line's branch, not the one reserved from. Now each
 * order line records what it holds:
 *
 *   stock_state        reserved | committed | returned (NULL: placed before this existed)
 *   reserved_branch_id the branch the units were taken from
 *   reserved_qty       how many
 *
 * Every move claims the state with one conditional UPDATE, so two requests at once cannot
 * both release, commit or restock the same units.
 */
final class OrderStock
{
    public const RESERVED = 'reserved';
    public const COMMITTED = 'committed';
    public const RETURNED = 'returned';

    /** Placement, online: the reservation passes from the cart line to this order line. */
    public static function hold(OrderItem $item, ?int $branchId): void
    {
        self::stamp($item, self::RESERVED, $branchId);
    }

    /** Placement, paid at once (COD, wallet): already committed by the caller. */
    public static function committedAtPlacement(OrderItem $item, ?int $branchId): void
    {
        self::stamp($item, self::COMMITTED, $branchId);
    }

    /** Payment confirmed: the reserved units become sold. */
    public static function commit(OrderItem $item): void
    {
        if ($item->stock_state === null) {
            // Placed before this release: the cart held the reservation, as it always did.
            if (self::claim($item, null, self::COMMITTED)) {
                ProductHelper::commitReservedStock($item->product_variant_id, $item->branch_id, (int) $item->quantity);
                AddonHelper::moveOrderItemStock($item, 'commit');
            }

            return;
        }
        if (self::claim($item, self::RESERVED, self::COMMITTED)) {
            $branch = self::branch($item);
            ProductHelper::commitReservedStock($item->product_variant_id, $branch, self::qty($item));
            AddonHelper::moveOrderItemStock($item, 'commit', $branch);

            return;
        }
        // Paid after a failure had given the units back (the gateway changed its answer): they
        // are sold after all, so they come off what is available again. Never for
        // a line someone cancelled or returned: those units stay back.
        if (in_array((int) $item->active_status, [\App\Models\OrderStatusList::$cancelled, \App\Models\OrderStatusList::$returned], true)) {
            return;
        }
        if (self::claim($item, self::RETURNED, self::COMMITTED)) {
            $branch = self::branch($item);
            self::takeFromAvailable($item->product_variant_id, $branch, self::qty($item));
            foreach (AddonHelper::snapshotDemand($item->addons) as $variantId => $perUnit) {
                self::takeFromAvailable($variantId, $branch, (int) $perUnit * self::qty($item));
            }
        }
    }

    private static function takeFromAvailable($variantId, ?int $branch, int $qty): void
    {
        if (!$branch || $qty <= 0 || ProductHelper::isVariantUnlimited($variantId, $branch)) {
            return;
        }
        \App\Models\ProductVariantBranchStock::where('product_variant_id', $variantId)->where('branch_id', $branch)
            ->update([
                'available'    => \Illuminate\Support\Facades\DB::raw('GREATEST(available - ' . (int) $qty . ', 0)'),
                'stock_status' => \Illuminate\Support\Facades\DB::raw('IF(available > 0, 1, 0)'),
            ]);
    }

    /**
     * Cancelled, returned or abandoned: the units go back once. Reserved units are released,
     * sold units restocked. Answers whether anything moved.
     */
    public static function giveBack(OrderItem $item): bool
    {
        if (self::claim($item, self::RESERVED, self::RETURNED)) {
            $branch = self::branch($item);
            ProductHelper::releaseStock($item->product_variant_id, $branch, self::qty($item));
            AddonHelper::moveOrderItemStock($item, 'release', $branch);

            return true;
        }
        if (self::claim($item, self::COMMITTED, self::RETURNED)) {
            $branch = self::branch($item);
            ProductHelper::restockStock($item->product_variant_id, $branch, self::qty($item));
            AddonHelper::moveOrderItemStock($item, 'restock', $branch);

            return true;
        }
        if ($item->stock_state === null && self::claim($item, null, self::RETURNED)) {
            // Placed before this release, and sold: restocked as before.
            ProductHelper::restockStock($item->product_variant_id, $item->branch_id, (int) $item->quantity);
            AddonHelper::moveOrderItemStock($item, 'restock');

            return true;
        }

        return false;
    }

    private static function stamp(OrderItem $item, string $state, ?int $branchId): void
    {
        $values = [
            'stock_state'        => $state,
            'reserved_branch_id' => $branchId ?: $item->branch_id,
            'reserved_qty'       => (int) $item->quantity,
        ];
        OrderItem::whereKey($item->id)->update($values);
        $item->forceFill($values);
    }

    /** One conditional UPDATE: true only for the request that moved the state. */
    private static function claim(OrderItem $item, ?string $from, string $to): bool
    {
        $query = OrderItem::whereKey($item->id);
        $from === null ? $query->whereNull('stock_state') : $query->where('stock_state', $from);
        if ($query->update(['stock_state' => $to]) === 0) {
            return false;
        }
        $item->stock_state = $to;

        return true;
    }

    private static function branch(OrderItem $item): ?int
    {
        return (int) ($item->reserved_branch_id ?: $item->branch_id) ?: null;
    }

    private static function qty(OrderItem $item): int
    {
        return (int) ($item->reserved_qty ?: $item->quantity);
    }
}
