<?php

namespace App;

class PrintTemplate
{
    protected $title;

    protected $logoUrl = '/icon512_maskable.png';

    protected $infos = [];

    protected $footerInfos = [];

    protected $footerContent = '';

    protected $total = null;

    protected ?float $subtotal = null;

    protected ?float $discount = null;

    protected bool $roundTotalUp = false;

    protected string $currency = '';

    protected $itemHeaders = null;

    protected $items = null;

    protected $itemsWithHeaders = [];

    protected $layout = 'print_template';

    public function layout58mm()
    {
        $this->layout = 'print_58mm_template';
        return $this;
    }

    public function getLayout(): string
    {
        return $this->layout;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getLogoUrl(): string
    {
        return $this->logoUrl;
    }

    public function getInfos(): array
    {
        return $this->infos;
    }

    public function getFooterInfos(): array
    {
        return $this->footerInfos;
    }

    public function getFooter(): string
    {
        return $this->footerContent;
    }

    public function getTotal(): ?float
    {
        return $this->total;
    }

    public function getSubtotal(): ?float
    {
        return $this->subtotal;
    }

    public function getDiscount(): ?float
    {
        return $this->discount;
    }

    public function shouldRoundTotalUp(): bool
    {
        return $this->roundTotalUp;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function hasDiscount(): bool
    {
        return $this->discount !== null && $this->discount > 0;
    }

    public function getRoundedTotal(): ?float
    {
        if ($this->total === null) {
            return null;
        }

        // Round to 2 decimals before ceiling so IEEE-754 noise like 50.00000000000001 stays 50
        $rounded = ceil(round($this->total, 2));

        return $rounded == 0.0 ? 0.0 : (float) $rounded;
    }

    public function getFormattedTotal(): ?string
    {
        if ($this->total === null) {
            return null;
        }

        if ($this->roundTotalUp) {
            $formatted = number_format($this->getRoundedTotal(), 0);

            return $this->currency !== '' ? "{$formatted} {$this->currency}" : $formatted;
        }

        return $this->formatAmount($this->total);
    }

    public function formatAmount(float $amount, int $decimals = 2): string
    {
        $normalized = round($amount, $decimals);
        if ($normalized == 0.0) {
            $normalized = 0.0;
        }

        $formatted = number_format($normalized, $decimals);

        return $this->currency !== '' ? "{$formatted} {$this->currency}" : $formatted;
    }

    public function getItemHeaders(): ?array
    {
        return $this->itemHeaders;
    }

    public function getItems(): ?array
    {
        return $this->items;
    }

    public function getItemsWithHeaders(): array
    {
        return $this->itemsWithHeaders;
    }


    public function title(string $title)
    {
        $this->title = $title;
        return $this;
    }

    public function logoUrl(string $url): static
    {
        $this->logoUrl = $url;
        return $this;
    }

    public function info(string $key, string $value)
    {
        $this->infos[$key] = $value;
        return $this;
    }

    public function footerInfo(string $key, string $value)
    {
        $this->footerInfos[$key] = $value;
        return $this;
    }

    public function footer(string $footer)
    {
        $this->footerContent = $footer;
        return $this;
    }

    public function total(float $total)
    {
        $this->total = $total;
        return $this;
    }

    public function subtotal(?float $subtotal): static
    {
        $this->subtotal = $subtotal;
        return $this;
    }

    public function discount(?float $discount): static
    {
        $this->discount = $discount;
        return $this;
    }

    public function roundTotalUp(bool $roundTotalUp = true): static
    {
        $this->roundTotalUp = $roundTotalUp;
        return $this;
    }

    public function currency(string $currency): static
    {
        $this->currency = $currency;
        return $this;
    }

    public function itemHeaders(array $headers)
    {
        $this->itemHeaders = $headers;
        return $this;
    }

    public function items(array $items)
    {
        $this->items = $items;
        return $this;
    }

    public function itemWithHeaders(array $item, array $headers)
    {
        $this->itemsWithHeaders[] = [
            'item' => $item,
            'headers' => $headers
        ];
        return $this;
    }

    public function itemsWithHeaders(array $itemsWithHeaders)
    {
        $this->itemsWithHeaders = $itemsWithHeaders;
        return $this;
    }

    public function validate()
    {
        if (!$this->title) {
            throw new \Exception('Title is required');
        }

        if (!$this->logoUrl) {
            throw new \Exception('Logo URL is required');
        }

        // Validate standard items and headers
        if ($this->itemHeaders !== null && $this->items === null) {
            throw new \Exception('Items are required when headers are provided');
        }

        if ($this->items !== null && $this->itemHeaders === null) {
            throw new \Exception('Headers are required when items are provided');
        }

        // Only validate if both items and headers are present using the old method
        if ($this->itemHeaders !== null && $this->items !== null && count($this->items) > 0) {
            if (count($this->itemHeaders) !== count($this->items[0])) {
                throw new \Exception('Headers and items must have the same length');
            }
        }

        // Validate each item with its own headers
        foreach ($this->itemsWithHeaders as $itemWithHeader) {
            if (!isset($itemWithHeader['headers']) || !isset($itemWithHeader['item'])) {
                throw new \Exception('Each item with headers must have both item and headers keys');
            }

            if (count($itemWithHeader['headers']) !== count($itemWithHeader['item'])) {
                throw new \Exception('Item headers and item data must have the same length');
            }
        }
    }


}
