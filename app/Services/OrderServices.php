<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\ReturnOrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\CancelledOrderItem;
use App\Models\ReturnOrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrderServices
{
    public function __construct(
        private readonly StockServices $stockServices,
        private readonly CustomerPointsService $customerPointsService,
    ) {}

    /**
     * Add multiple order items to an order
     *
     * @param Order $order The order to add items to
     * @param array $items Array of item data to create
     * @return Collection<OrderItem>
     */
    public function addOrderItems(Order $order, array $items): Collection
    {
        return DB::transaction(function () use ($order, $items) {
            // Reserve stock for each item
            foreach ($items as $item) {
                $product = \App\Models\Product::findOrFail($item['product_id']);
                $totalPieces = (($item['packets_quantity'] ?? 0) * $product->packet_to_piece) + ($item['piece_quantity'] ?? 0);
                $this->stockServices->reserve($product, $totalPieces);
            }

            $createdItems = [];

            foreach ($items as $itemData) {
                $existingItem = $order->items()
                    ->where('product_id', $itemData['product_id'])
                    ->first();

                if ($existingItem) {
                    // Item with this product already exists, update quantities
                    $existingItem->update([
                        'packets_quantity' => ($existingItem->packets_quantity ?? 0) + ($itemData['packets_quantity'] ?? 0),
                        'piece_quantity' => ($existingItem->piece_quantity ?? 0) + ($itemData['piece_quantity'] ?? 0),
                    ]);
                    $createdItems[] = $existingItem->fresh();
                } else {
                    // Create new item
                    $createdItems[] = $order->items()->create($itemData);
                }
            }
            $this->updateOrderTotal($order);
            return new \Illuminate\Database\Eloquent\Collection($createdItems);
        });
    }

    /**
     * Add a single order item to an order
     *
     * @param Order $order The order to add the item to
     * @param array $data The item data to create
     * @return OrderItem
     */
    public function addOrderItem(Order $order, array $data): OrderItem
    {
        return DB::transaction(function () use ($order, $data) {
            $item = $order->items()->create($data);
            $this->updateOrderTotal($order);
            return $item;
        });
    }

    /**
     * Add multiple cancelled items to an order
     *
     * @param Order $order The order to add cancelled items to
     * @param array $items
     * ex: [
     *    [ 'order_item' => OrderItem, 'packets_quantity' => 1 , 'piece_quantity' => 1 , notes=>'test' ],
     *    [ 'order_item' => OrderItem, 'packets_quantity' => 5 , 'piece_quantity' => 9 , notes=>'test' ],
     * ]
     * @return Collection<CancelledOrderItem>
     */
    public function cancelledItems(Order $order, array $items)
    {
        return DB::transaction(function () use ($order, $items) {
            $cancelledItems = collect();
            $cancelledSnapshots = [];
            foreach ($items as $itemData) {
                $orderItemId = $itemData['order_item_id'] ?? ($itemData['order_item'] ?? null)?->id;
                $orderItem = $order->items()->findOrFail($orderItemId);
                $orderItem->load('product');  // Ensure product is loaded

                $packetsToCancel = (int) ($itemData['packets_quantity'] ?? 0);
                $piecesToCancel = (int) ($itemData['piece_quantity'] ?? 0);

                if ($packetsToCancel < 0 || $piecesToCancel < 0) {
                    throw new \Exception('لا يمكن إلغاء كمية سالبة للمنتج ' . $orderItem->product->name);
                }

                if ($packetsToCancel > $orderItem->packets_quantity || $piecesToCancel > $orderItem->piece_quantity) {
                    throw new \Exception(
                        'لا يمكن إلغاء كمية أكبر من المتاحة للمنتج ' . $orderItem->product->name
                        . '. الكمية المتاحة: ' . $orderItem->packets_quantity . ' عبوة و ' . $orderItem->piece_quantity . ' قطعة'
                    );
                }

                // Snapshot original points metadata before decrementing or deleting the order item.
                $orderItemPointsPercent = $orderItem->points_percent;
                $orderItemEarnedPoints = $orderItem->earned_points;
                $orderItemTotalBefore = (float) $orderItem->total;

                // Undo stock reservation for cancelled quantities
                $totalPiecesToUndo = ($packetsToCancel * $orderItem->product->packet_to_piece) + $piecesToCancel;
                $this->stockServices->undoReserve($orderItem->product, $totalPiecesToUndo);

                // Create the cancelled item record
                $cancelledItem = $order->cancelledItems()->create([
                    'product_id' => $itemData['product_id'],
                    'packets_quantity' => $packetsToCancel,
                    'packet_price' => $itemData['packet_price'],
                    'packet_cost' => $orderItem->packet_cost,
                    'piece_quantity' => $piecesToCancel,
                    'piece_price' => $itemData['piece_price'],
                    'officer_id' => auth()->id(),
                    'notes' => $itemData['notes'] ?? null
                ]);
                $cancelledItems->push($cancelledItem);

                // Update the original order item quantities
                $newPacketsQuantity = $orderItem->packets_quantity - $packetsToCancel;
                $newPieceQuantity = $orderItem->piece_quantity - $piecesToCancel;

                // Remove order item if both quantities are zero
                $isFullCancel = ($newPacketsQuantity == 0 && $newPieceQuantity == 0);
                if ($isFullCancel) {
                    $orderItem->delete();
                } else {
                    $orderItem->update([
                        'packets_quantity' => $newPacketsQuantity,
                        'piece_quantity' => $newPieceQuantity
                    ]);
                }

                $cancelledSnapshots[] = [
                    'cancelled_item' => $cancelledItem,
                    'order_item' => $isFullCancel ? null : $orderItem,
                    'order_item_points_percent' => $orderItemPointsPercent,
                    'order_item_earned_points' => $orderItemEarnedPoints,
                    'order_item_total_before' => $orderItemTotalBefore,
                    'cancelled_total' => (float) $cancelledItem->total,
                    'is_full_cancel' => $isFullCancel,
                ];
            }

            // check if all items are cancelled update order status to cancelled , unassign the driver
            if ($order->items()->count() == 0) {
                $order->update(['status' => OrderStatus::CANCELLED]);
                $order->driverTask()->delete();
            }

            // Deduct points using snapshotted rates and exact remainder on full cancellation.
            $this->customerPointsService->deductPointsForCancelledItems($order, $cancelledSnapshots);

            $this->updateOrderTotal($order);
        });
    }

    /**
     * Add multiple return items to an order
     *
     * @param Order $order The order to add return items to
     * @param array $items
     * @return Collection<ReturnOrderItem>
     */
    public function returnItems(Order $order, array $items)
    {
        return DB::transaction(function () use ($order, $items) {
            $returnItems = [];
            $returnMeta = [];
            $pendingReturns = [];
            foreach ($items as $itemData) {
                $orderItem = $itemData['order_item'];
                $orderItem->loadMissing('product');

                $packetsToReturn = (int) ($itemData['packets_quantity'] ?? 0);
                $piecesToReturn = (int) ($itemData['piece_quantity'] ?? 0);

                if ($packetsToReturn < 0 || $piecesToReturn < 0) {
                    throw new \Exception('لا يمكن إرجاع كمية سالبة للمنتج ' . $orderItem->product->name);
                }

                $productId = $itemData['product_id'];
                $pendingPackets = $pendingReturns[$productId]['packets'] ?? 0;
                $pendingPieces = $pendingReturns[$productId]['pieces'] ?? 0;

                // Get total previously returned quantities and deducted points for this item
                $previousReturns = $order->returnItems()
                    ->where('product_id', $productId)
                    ->selectRaw('COALESCE(SUM(packets_quantity), 0) as total_packets, COALESCE(SUM(piece_quantity), 0) as total_pieces, COALESCE(SUM(deducted_points), 0) as total_deducted_points')
                    ->first();

                $prevPackets = (int) ($previousReturns->total_packets ?? 0);
                $prevPieces = (int) ($previousReturns->total_pieces ?? 0);
                $availablePackets = $orderItem->packets_quantity - $prevPackets - $pendingPackets;
                $availablePieces = $orderItem->piece_quantity - $prevPieces - $pendingPieces;

                if ($packetsToReturn > $availablePackets || $piecesToReturn > $availablePieces) {
                    throw new \Exception('الكمية المطلوبة للإرجاع غير متوفرة للمنتج ' . $orderItem->product->name . '. الكمية المتاحة: ' . $availablePackets . ' باكيت و ' . $availablePieces . ' قطعة');
                }

                $pendingReturns[$productId] = [
                    'packets' => $pendingPackets + $packetsToReturn,
                    'pieces' => $pendingPieces + $piecesToReturn,
                ];

                $returnItems[] = [
                    'product_id' => $productId,
                    'packets_quantity' => $packetsToReturn,
                    'packet_price' => $itemData['packet_price'],
                    'packet_cost' => $orderItem->packet_cost,
                    'piece_quantity' => $piecesToReturn,
                    'piece_price' => $itemData['piece_price'],
                    'return_reason' => $itemData['return_reason'],
                    'notes' => $itemData['notes'] ?? null,
                    'status' => $itemData['status'] ?? ReturnOrderStatus::PENDING,
                    'driver_id' => $itemData['driver_id'] ?? null
                ];

                $returnMeta[] = [
                    'order_item_points_percent' => $orderItem->points_percent,
                    'order_item_earned_points' => $orderItem->earned_points,
                    'order_item_total' => (float) $orderItem->total,
                    'previously_deducted_points' => (int) ($previousReturns->total_deducted_points ?? 0),
                    'is_final_return' => ($prevPackets + $pendingPackets + $packetsToReturn === (int) $orderItem->packets_quantity)
                        && ($prevPieces + $pendingPieces + $piecesToReturn === (int) $orderItem->piece_quantity),
                ];
            }
            $returnItemsRecords = $order->returnItems()->createMany($returnItems);

            $returnSnapshots = [];
            foreach ($returnItemsRecords->values() as $index => $returnItem) {
                $returnSnapshots[] = array_merge($returnMeta[$index], [
                    'return_item' => $returnItem,
                    'return_total' => (float) $returnItem->total,
                ]);
            }

            // Deduct points using snapshotted rates and previously deducted totals per product.
            $this->customerPointsService->deductPointsForReturnedItems($order, $returnSnapshots);

            return $returnItemsRecords;
        });
    }

    /**
     * Remove return items from an order
     *
     * @param Order $order The order to remove return items from
     * @param Collection $returnItems Array of return item IDs to remove
     * @return void
     */
    public function removeReturnItems(Order $order, Collection $returnItems): void
    {
        DB::transaction(function () use ($order, $returnItems) {
            $records = $order
                ->returnItems()
                ->whereIn('id', $returnItems->pluck('id'))
                ->get();

            if ($records->isEmpty()) {
                return;
            }

            $this->customerPointsService->restorePointsForRemovedReturns($order, $records);

            $order
                ->returnItems()
                ->whereIn('id', $records->pluck('id'))
                ->delete();
        });
    }

    /**
     * Update the order's total based on its items
     * Calculates: regular items total - (cancelled items total + returned items total)
     *
     * @param Order $order The order to update the total for
     */
    public function updateOrderTotal(Order $order): void
    {
        $itemsTotal = $order->items()->sum('total');

        $order->update([
            'total' => $itemsTotal
        ]);
    }
}
