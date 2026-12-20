<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\DriverStatus;
use App\Models\Order;
use App\Models\DriverTask;
use App\Models\ReceiptNote;
use DB;
use Illuminate\Support\Collection;
use App\Models\IssueNote;
use App\Models\IssueNoteItem;
use App\Models\StockItem;
use App\Models\User;
use App\Support\ArabicSorter;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class IssueNoteServices
{
    public function __construct(
        protected StockServices $stockServices,
    ) {
    }

    /**
     * Issue note to stock
     *
     * @param IssueNote $issueNote
     * @param Collection<\App\Models\Order> $orders
     */
    public function fromOrders(IssueNote $issueNote, Collection $orders)
    {
        DB::transaction(function () use ($issueNote, $orders) {
            // Load all order items
            $orders->each->loadMissing('items.product');

            // Group items by product and sum quantities
            $groupedItems = $orders->pluck('items')
                ->flatten()
                ->groupBy('product_id')
                ->map(function ($items) {
                    return [
                        'packets_quantity' => $items->sum('packets_quantity'),
                        'piece_quantity' => $items->sum('piece_quantity'),
                        'product' => $items->first()->product,
                        'packet_cost' => $items->first()->product->packet_cost,
                    ];
                });

            $issueNoteItems = [];

            foreach ($groupedItems as $productId => $data) {
                $product = $data['product'];
                $totalPieceQuantity = ($data['packets_quantity'] * $product->packet_to_piece) + $data['piece_quantity'];

                // Get reserved quantities by release dates
                $reservedQuantities = $this->stockServices->getReservedQuantities($product, $totalPieceQuantity);

                // Prepare issue note items for each release date
                foreach ($reservedQuantities as $releaseDate => $quantity) {
                    // Calculate packets and pieces based on the reserved quantity
                    $packetSize = $product->packet_to_piece;
                    $packetsQuantity = (int) ($quantity / $packetSize);
                    $pieceQuantity = $quantity % $packetSize;

                    $issueNoteItems[] = [
                        'issue_note_id' => $issueNote->id,
                        'product_id' => $product->id,
                        'packets_quantity' => $packetsQuantity,
                        'piece_quantity' => $pieceQuantity,
                        'packet_cost' => $data['packet_cost'],
                        'release_date' => $releaseDate,
                        'total' => ($packetsQuantity * $data['packet_cost']) + ($pieceQuantity * ($data['packet_cost'] / $packetSize)),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }

            // Upsert issue note items
            IssueNoteItem::upsert(
                $issueNoteItems,
                ['issue_note_id', 'product_id', 'release_date'],
                ['packets_quantity', 'piece_quantity', 'packet_cost', 'total']
            );

            // Update all orders status to preparing and assign issue note ID
            Order::whereIn('id', $orders->pluck('id'))->update([
                'status' => OrderStatus::PREPARING,
                'issue_note_id' => $issueNote->id
            ]);
        });
    }

    /**
     * Close issue note and mark orders as out for delivery
     *
     * @param IssueNote $issueNote
     */
    public function closeOrdersIssueNote(IssueNote $issueNote): void
    {
        DB::transaction(function () use ($issueNote) {
            // Load necessary relationships
            $issueNote->load(['items', 'orders']);

            // Remove quantities from stock for each item
            $issueNote->items->each(function ($item) {
                $this->stockServices->removeFromReserve($item->product, [
                    $item->release_date => ($item->packets_quantity * $item->product->packet_to_piece) + $item->piece_quantity
                ]);
            });

            // Update orders status to out for delivery
            $issueNote->orders()->update([
                'status' => OrderStatus::OUT_FOR_DELIVERY
            ]);

            // Update related driver tasks status to received
            DriverTask::whereIn('order_id', $issueNote->orders->pluck('id'))
                ->update(['status' => DriverStatus::RECEIVED]);
        });
    }

    /**
     * Create issue note items from return purchase invoice
     *
     * @param IssueNote $issueNote
     * @param \App\Models\ReturnPurchaseInvoice $returnPurchaseInvoice
     */
    public function fromReturnPurchaseInvoice(IssueNote $issueNote, \App\Models\ReturnPurchaseInvoice $returnPurchaseInvoice): void
    {
        DB::transaction(function () use ($issueNote, $returnPurchaseInvoice) {
            // Load the return purchase invoice items
            $returnPurchaseInvoice->load('items.product');

            $issueNoteItems = $returnPurchaseInvoice->items->map(function ($item) use ($issueNote) {
                return [
                    'issue_note_id' => $issueNote->id,
                    'product_id' => $item->product_id,
                    'packets_quantity' => $item->packets_quantity,
                    'piece_quantity' => $item->piece_quantity,
                    'packet_cost' => $item->packet_cost,
                    'release_date' => $item->release_date,
                    'total' => $item->total,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            })->toArray();

            // Insert issue note items
            IssueNoteItem::upsert(
                $issueNoteItems,
                ['issue_note_id', 'product_id', 'release_date'],
                ['packets_quantity', 'piece_quantity', 'packet_cost', 'total']
            );

            // Update return purchase invoice with issue note id
            $returnPurchaseInvoice->update([
                'issue_note_id' => $issueNote->id
            ]);
        });
    }

    /**
     * Close issue note and remove products from stock for return purchase invoice
     *
     * @param IssueNote $issueNote
     */
    public function closeReturnPurchaseIssueNote(IssueNote $issueNote): void
    {
        DB::transaction(function () use ($issueNote) {
            // Load necessary relationships
            $issueNote->load(['items.product']);

            // Remove quantities from stock for each item
            $issueNote->items->each(function ($item) {
                $this->stockServices->removeFromUnavailable($item->product, [
                    $item->release_date => ($item->packets_quantity * $item->product->packet_to_piece) + $item->piece_quantity
                ]);
            });
        });
    }

    /**
     * Create issue note items from waste
     *
     * @param IssueNote $issueNote
     * @param \App\Models\Waste $waste
     */
    public function fromWaste(IssueNote $issueNote, \App\Models\Waste $waste): void
    {
        DB::transaction(function () use ($issueNote, $waste) {
            // Load the waste items
            $waste->load('items.product');

            $issueNoteItems = $waste->items->map(function ($item) use ($issueNote) {
                return [
                    'issue_note_id' => $issueNote->id,
                    'product_id' => $item->product_id,
                    'packets_quantity' => $item->packets_quantity,
                    'piece_quantity' => $item->piece_quantity,
                    'packet_cost' => $item->packet_cost,
                    'release_date' => $item->release_date,
                    'total' => $item->total,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            })->toArray();

            // Insert issue note items
            IssueNoteItem::upsert(
                $issueNoteItems,
                ['issue_note_id', 'product_id', 'release_date'],
                ['packets_quantity', 'piece_quantity', 'packet_cost', 'total']
            );

            // Update waste with issue note id
            $waste->update([
                'issue_note_id' => $issueNote->id
            ]);
        });
    }

    /**
     * Close issue note and remove products from stock for waste
     *
     * @param IssueNote $issueNote
     */
    public function closeWasteIssueNote(IssueNote $issueNote): void
    {
        DB::transaction(function () use ($issueNote) {
            // Load necessary relationships
            $issueNote->load(['items.product']);

            // Remove quantities from stock for each item
            $issueNote->items->each(function ($item) {
                $this->stockServices->removeFromUnavailable($item->product, [
                    $item->release_date => ($item->packets_quantity * $item->product->packet_to_piece) + $item->piece_quantity
                ]);
            });
        });
    }

    /**
     * Build non-locking pre-midnight draft issue note data from eligible pending orders.
     *
     * Performs read-only FIFO allocation directly against stock_items without throwing
     * on reservation discrepancies, emitting explicit shortage rows instead.
     *
     * @param  Collection<int, Order>  $orders
     * @param  array{
     *     brand_ids?: array<int, int|string>,
     *     area_ids?: array<int, int|string>,
     *     cutoff_time?: ?string,
     *     show_costs?: bool,
     *     generated_by?: ?User,
     *     log_activity?: bool,
     * }  $options
     * @return array<string, mixed>
     */
    public function buildPreMidnightDraftData(Collection $orders, array $options = []): array
    {
        $brandIds = collect($options['brand_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $areaIds = collect($options['area_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $showCosts = (bool) ($options['show_costs'] ?? false);
        $cutoffTime = isset($options['cutoff_time']) && filled($options['cutoff_time'])
            ? (string) $options['cutoff_time']
            : null;
        $generatedBy = $options['generated_by'] ?? null;
        $logActivity = (bool) ($options['log_activity'] ?? true);

        // Defensively re-filter to eligible PENDING unissued orders from today (Cairo)
        $eligibleOrders = $orders
            ->filter(fn ($order) => $order instanceof Order && $order->isPreMidnightDraftEligible)
            ->values();

        if ($eligibleOrders->isNotEmpty()) {
            $eloquentOrders = new EloquentCollection($eligibleOrders->all());
            $eloquentOrders->loadMissing(['customer.area', 'items.product.brand']);
            $eligibleOrders = $eloquentOrders;
        }

        // Aggregate required quantities per product across matching items
        $productAggregates = [];
        $includedOrders = collect();

        foreach ($eligibleOrders as $order) {
            $matchingItems = $order->items->filter(function ($item) use ($brandIds): bool {
                if ($item->product === null) {
                    return false;
                }

                if (! empty($brandIds) && ! in_array((int) $item->product->brand_id, $brandIds, true)) {
                    return false;
                }

                return true;
            });

            if ($matchingItems->isEmpty()) {
                continue;
            }

            $includedOrders->push([
                'id' => $order->id,
                'customer_id' => $order->customer_id,
                'customer_name' => $order->customer?->name ?? '-',
                'customer_phone' => $order->customer?->phone ?? '-',
                'area_name' => $order->customer?->area?->name ?? '-',
                'created_at_cairo' => $order->created_at?->copy()->setTimezone('Africa/Cairo')->format('Y-m-d h:i A') ?? '-',
                'items_count' => $matchingItems->count(),
                'total' => (float) $order->total,
                'notes' => $order->notes,
            ]);

            foreach ($matchingItems as $item) {
                $product = $item->product;
                $productId = (int) $product->id;
                $packetToPiece = max(1, (int) ($product->packet_to_piece ?? 1));
                $itemPieces = ((int) $item->packets_quantity * $packetToPiece) + (int) $item->piece_quantity;

                if ($itemPieces <= 0) {
                    continue;
                }

                if (! isset($productAggregates[$productId])) {
                    $productAggregates[$productId] = [
                        'product' => $product,
                        'packet_to_piece' => $packetToPiece,
                        'packet_cost' => (float) ($product->packet_cost ?? 0),
                        'required_pieces' => 0,
                        'order_ids' => [],
                    ];
                }

                $productAggregates[$productId]['required_pieces'] += $itemPieces;
                $productAggregates[$productId]['order_ids'][$order->id] = true;
            }
        }

        $productIds = array_keys($productAggregates);
        $stockSums = collect();
        $stockBatchesByProduct = collect();

        if (! empty($productIds)) {
            $stockSums = StockItem::query()
                ->whereIn('product_id', $productIds)
                ->select('product_id')
                ->selectRaw('COALESCE(SUM(piece_quantity), 0) as total_pieces')
                ->selectRaw('COALESCE(SUM(reserved_quantity), 0) as total_reserved')
                ->selectRaw('COALESCE(SUM(unavailable_quantity), 0) as total_unavailable')
                ->groupBy('product_id')
                ->get()
                ->keyBy('product_id');

            $stockBatchesByProduct = StockItem::query()
                ->whereIn('product_id', $productIds)
                ->where('piece_quantity', '>', 0)
                ->orderBy('release_date')
                ->orderBy('id')
                ->get()
                ->groupBy('product_id');
        }

        $rows = [];
        $totalRequiredPieces = 0;
        $totalAllocatedPieces = 0;
        $totalShortagePieces = 0;
        $totalPackets = 0;
        $totalPieces = 0;
        $totalCost = 0.0;
        $shortageRowsCount = 0;

        foreach ($productAggregates as $productId => $aggregate) {
            $product = $aggregate['product'];
            $packetToPiece = $aggregate['packet_to_piece'];
            $packetCost = $aggregate['packet_cost'];
            $requiredPieces = $aggregate['required_pieces'];
            $orderCount = count($aggregate['order_ids']);

            $sumRow = $stockSums->get($productId);
            $currentStockPieces = (int) ($sumRow->total_pieces ?? 0);
            $reservedStockPieces = (int) ($sumRow->total_reserved ?? 0);
            $unavailableStockPieces = (int) ($sumRow->total_unavailable ?? 0);
            $availableStockPieces = max(0, $currentStockPieces - $reservedStockPieces - $unavailableStockPieces);

            $currentStockPackets = intdiv($currentStockPieces, $packetToPiece);
            $currentStockRemainder = $currentStockPieces % $packetToPiece;
            $currentStockDisplay = $this->formatStockDisplay($currentStockPackets, $currentStockRemainder);

            $brandName = $product->brand?->name ?? 'بدون علامة تجارية';
            $productName = $product->name ?? '-';
            $barcode = $product->barcode ?? '-';

            $remainingPieces = $requiredPieces;
            $batches = $stockBatchesByProduct->get($productId, collect());

            foreach ($batches as $batch) {
                if ($remainingPieces <= 0) {
                    break;
                }

                $reservedQty = max(0, (int) $batch->reserved_quantity);
                if ($reservedQty <= 0) {
                    continue;
                }

                $allocated = min($reservedQty, $remainingPieces);
                $packetsQty = intdiv($allocated, $packetToPiece);
                $piecesQty = $allocated % $packetToPiece;
                $lineCost = $showCosts
                    ? round(($packetsQty * $packetCost) + ($piecesQty * ($packetCost / $packetToPiece)), 2)
                    : null;

                $releaseDate = $batch->release_date instanceof CarbonInterface
                    ? $batch->release_date->toDateString()
                    : (string) $batch->release_date;

                $rows[] = [
                    'product_id' => $productId,
                    'brand_id' => $product->brand_id,
                    'brand_name' => $brandName,
                    'product_name' => $productName,
                    'barcode' => $barcode,
                    'release_date' => $releaseDate,
                    'release_date_label' => $releaseDate,
                    'packet_to_piece' => $packetToPiece,
                    'allocated_pieces' => $allocated,
                    'packets_quantity' => $packetsQty,
                    'piece_quantity' => $piecesQty,
                    'shortage_pieces' => 0,
                    'has_shortage' => false,
                    'current_stock_pieces' => $currentStockPieces,
                    'current_stock_packets' => $currentStockPackets,
                    'current_stock_remainder_pieces' => $currentStockRemainder,
                    'current_stock_display' => $currentStockDisplay,
                    'reserved_stock_pieces' => $reservedStockPieces,
                    'available_stock_pieces' => $availableStockPieces,
                    'packet_cost' => $showCosts ? $packetCost : null,
                    'line_cost' => $lineCost,
                    'order_count' => $orderCount,
                ];

                $remainingPieces -= $allocated;
                $totalAllocatedPieces += $allocated;
                $totalPackets += $packetsQty;
                $totalPieces += $piecesQty;

                if ($showCosts && $lineCost !== null) {
                    $totalCost += $lineCost;
                }
            }

            if ($remainingPieces > 0) {
                $shortagePackets = intdiv($remainingPieces, $packetToPiece);
                $shortagePiecesRem = $remainingPieces % $packetToPiece;

                $rows[] = [
                    'product_id' => $productId,
                    'brand_id' => $product->brand_id,
                    'brand_name' => $brandName,
                    'product_name' => $productName,
                    'barcode' => $barcode,
                    'release_date' => null,
                    'release_date_label' => 'عجز / غير محجوز',
                    'packet_to_piece' => $packetToPiece,
                    'allocated_pieces' => 0,
                    'packets_quantity' => $shortagePackets,
                    'piece_quantity' => $shortagePiecesRem,
                    'shortage_pieces' => $remainingPieces,
                    'has_shortage' => true,
                    'current_stock_pieces' => $currentStockPieces,
                    'current_stock_packets' => $currentStockPackets,
                    'current_stock_remainder_pieces' => $currentStockRemainder,
                    'current_stock_display' => $currentStockDisplay,
                    'reserved_stock_pieces' => $reservedStockPieces,
                    'available_stock_pieces' => $availableStockPieces,
                    'packet_cost' => $showCosts ? $packetCost : null,
                    'line_cost' => $showCosts ? 0.0 : null,
                    'order_count' => $orderCount,
                ];

                $totalShortagePieces += $remainingPieces;
                $shortageRowsCount++;
            }

            $totalRequiredPieces += $requiredPieces;
        }

        // Sort deterministically by brand_name ASC, product_name ASC, release_date ASC (shortage rows last)
        usort($rows, function (array $a, array $b): int {
            $brandCmp = ArabicSorter::compare($a['brand_name'], $b['brand_name']);
            if ($brandCmp !== 0) {
                return $brandCmp;
            }

            $productCmp = ArabicSorter::compare($a['product_name'], $b['product_name']);
            if ($productCmp !== 0) {
                return $productCmp;
            }

            $dateA = $a['release_date'] ?? '9999-12-31';
            $dateB = $b['release_date'] ?? '9999-12-31';

            return strcmp($dateA, $dateB);
        });

        $sortedOrders = $includedOrders
            ->sortBy([
                ['area_name', 'asc'],
                ['customer_name', 'asc'],
                ['id', 'asc'],
            ])
            ->values()
            ->all();

        $totals = [
            'orders_count' => count($sortedOrders),
            'products_count' => count($productAggregates),
            'rows_count' => count($rows),
            'shortage_rows_count' => $shortageRowsCount,
            'has_shortages' => $shortageRowsCount > 0,
            'total_required_pieces' => $totalRequiredPieces,
            'total_allocated_pieces' => $totalAllocatedPieces,
            'total_shortage_pieces' => $totalShortagePieces,
            'total_packets' => $totalPackets,
            'total_pieces' => $totalPieces,
            'total_cost' => $showCosts ? round($totalCost, 2) : null,
        ];

        $snapshotAtCairo = Carbon::now('Africa/Cairo');

        if ($logActivity && function_exists('activity')) {
            $logger = activity('issue_note')
                ->withProperties([
                    'type' => 'pre_midnight_draft',
                    'order_ids' => array_column($sortedOrders, 'id'),
                    'orders_count' => $totals['orders_count'],
                    'products_count' => $totals['products_count'],
                    'shortage_rows_count' => $totals['shortage_rows_count'],
                    'area_ids' => $areaIds,
                    'brand_ids' => $brandIds,
                    'cutoff_time' => $cutoffTime,
                    'show_costs' => $showCosts,
                ]);

            if ($generatedBy instanceof User) {
                $logger->causedBy($generatedBy);
            }

            $logger->log('تم طباعة مسودة إذن صرف قبل منتصف الليل');
        }

        return [
            'rows' => $rows,
            'orders' => $sortedOrders,
            'totals' => $totals,
            'show_costs' => $showCosts,
            'snapshot_at_cairo' => $snapshotAtCairo,
            'cutoff_time' => $cutoffTime,
            'brand_ids' => $brandIds,
            'area_ids' => $areaIds,
        ];
    }

    protected function formatStockDisplay(int $packets, int $pieces): string
    {
        if ($packets > 0 && $pieces > 0) {
            return "{$packets} عبوة و {$pieces} قطعة";
        }

        if ($packets > 0) {
            return "{$packets} عبوة";
        }

        if ($pieces > 0) {
            return "{$pieces} قطعة";
        }

        return '0';
    }
}
