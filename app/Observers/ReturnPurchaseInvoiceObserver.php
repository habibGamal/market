<?php

namespace App\Observers;

use App\Models\Product;
use App\Models\ReturnPurchaseInvoice;
use App\Services\ReturnPurchaseInvoiceServices;

class ReturnPurchaseInvoiceObserver
{
    public function creating(ReturnPurchaseInvoice $returnPurchaseInvoice): void
    {
        if (! array_key_exists('items', $returnPurchaseInvoice->getAttributes())) {
            $returnPurchaseInvoice->total ??= 0;

            return;
        }

        $returnPurchaseInvoice->total = collect($returnPurchaseInvoice->items)->sum(function ($item) {
            $product = Product::find($item['product_id'] ?? null);
            if (! $product) {
                return 0;
            }

            $packetsQuantity = $item['packets_quantity'] ?? 0;
            $pieceQuantity = $item['piece_quantity'] ?? 0;
            $packetCost = $item['packet_cost'] ?? 0;
            $totalPackets = $packetsQuantity + ($pieceQuantity / max(1, (int) $product->packet_to_piece));

            return $totalPackets * $packetCost;
        });
        unset($returnPurchaseInvoice->items);
    }

    public function updating(ReturnPurchaseInvoice $returnPurchaseInvoice): void
    {
        $returnPurchaseInvoice->total = $returnPurchaseInvoice->getRelationValue('items')->sum('total');
        $returnPurchaseInvoice->offsetUnset('items');
    }

    public function updated(ReturnPurchaseInvoice $returnPurchaseInvoice): void
    {

    }

    public function deleting(ReturnPurchaseInvoice $returnPurchaseInvoice): void
    {
        app(ReturnPurchaseInvoiceServices::class)->deleteReturnPurchaseInvoice($returnPurchaseInvoice);
    }



}
