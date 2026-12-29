<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CommodityCycle extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_REQUESTS_CLOSED = 'requests_closed';

    public const STATUS_PRICED = 'priced';

    public const STATUS_AUDITOR_VERIFIED = 'auditor_verified';

    public const STATUS_STORE_APPROVED = 'store_approved';

    public const STATUS_CHAIRMAN_AUTHORIZED = 'chairman_authorized';

    public const STATUS_ACTIVE = 'active';

    protected $fillable = [
        'name',
        'request_deadline',
        'status',
        'uses_inventory',
        'tenure_months',
        'moratorium_months',
        'markup_admin_pct',
        'markup_profit_pct',
        'opened_by',
        'priced_by',
        'priced_at',
        'auditor_verified_by',
        'auditor_verified_at',
        'store_approved_by',
        'store_approved_at',
        'chairman_authorized_by',
        'chairman_authorized_at',
    ];

    protected $casts = [
        'request_deadline' => 'date',
        'uses_inventory' => 'boolean',
        'markup_admin_pct' => 'decimal:2',
        'markup_profit_pct' => 'decimal:2',
        'priced_at' => 'datetime',
        'auditor_verified_at' => 'datetime',
        'store_approved_at' => 'datetime',
        'chairman_authorized_at' => 'datetime',
    ];

    public function requests(): HasMany
    {
        return $this->hasMany(CommodityRequest::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(CommodityCyclePrice::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(CommodityStockMovement::class);
    }

    /** Prices are set while open, and only then can members see totals. */
    public function isPricingOpen(): bool
    {
        return $this->uses_inventory && $this->status === self::STATUS_OPEN;
    }

    /**
     * The price row for an item in a unit — an exact unit match, or an old
     * row priced for the item whatever its unit.
     */
    public function priceFor(?int $itemId, ?string $unit): ?CommodityCyclePrice
    {
        if (! $itemId) {
            return null;
        }

        $prices = $this->relationLoaded('prices') ? $this->prices : $this->prices()->get();

        return $prices->first(fn ($p) => (int) $p->commodity_item_id === $itemId && $p->unit !== null && $p->unit === $unit)
            ?? $prices->first(fn ($p) => (int) $p->commodity_item_id === $itemId && $p->unit === null);
    }

    /** Stable key for a demand row, usable as a Livewire array key. */
    public static function demandKey(?int $itemId, ?string $customText, ?string $unit): string
    {
        return 'd'.substr(md5(($itemId ? "item:{$itemId}" : 'custom:'.strtolower(trim((string) $customText))).'|'.strtolower(trim((string) $unit))), 0, 12);
    }

    /**
     * Cost of a request's lines for a member: subtotal of priced lines, the
     * cycle's markup on it, total and monthly deduction.
     */
    public function quote(float $subtotal): object
    {
        $subtotal = round($subtotal, 2);
        $markup = round($subtotal * $this->markupPctTotal() / 100, 2);
        $total = round($subtotal + $markup, 2);

        return (object) [
            'subtotal' => $subtotal,
            'markup' => $markup,
            'total' => $total,
            'installment' => $this->tenure_months ? round($total / (int) $this->tenure_months, 2) : null,
        ];
    }

    public function isRequestWindowOpen(): bool
    {
        return $this->status === self::STATUS_OPEN && now()->toDateString() <= $this->request_deadline->toDateString();
    }

    public function markupPctTotal(): float
    {
        return (float) $this->markup_admin_pct + (float) $this->markup_profit_pct;
    }

    /**
     * Set the unit price on every request line for this item, then refresh
     * each affected member's subtotal, markup, total and installment.
     */
    public function applyItemPrice(int $commodityItemId, float $price, ?string $unit = null): void
    {
        CommodityRequestLine::query()
            ->where('commodity_item_id', $commodityItemId)
            ->when($unit !== null, fn ($q) => $q->where('unit_basis', $unit))
            ->whereHas('request', fn ($q) => $q->where('commodity_cycle_id', $this->id))
            ->get()
            ->each(fn (CommodityRequestLine $line) => $line->update([
                'fixed_unit_price' => $price,
                'line_total' => round((float) $line->quantity * $price, 2),
            ]));
    }

    /**
     * Correct one or more item prices after the cycle was authorized, in one
     * go. Only requests not yet released are re-priced; goods already
     * released keep the price their loan was made at. The cycle goes back to
     * the Chairman, so nothing is released until the corrected prices are
     * re-authorized. Each item's correction is logged on its own, sharing a
     * batch id.
     *
     * @param  array<int, float>  $newPrices  commodity_cycle_prices.id => corrected unit price
     * @return array{items: array<int, array{item: string, old_price: float, new_price: float}>, members: int}
     */
    public function correctItemPrices(array $newPrices, string $reason, int $correctedBy): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($newPrices, $reason, $correctedBy) {
            $batch = (string) \Illuminate\Support\Str::uuid();
            $prices = CommodityCyclePrice::query()
                ->where('commodity_cycle_id', $this->id)
                ->whereKey(array_keys($newPrices))
                ->lockForUpdate()
                ->get();

            $corrections = [];
            $touchedRequests = [];

            foreach ($prices as $price) {
                $oldPrice = (float) $price->unit_price;
                $newPrice = round((float) $newPrices[$price->id], 2);

                $lines = $price->lines()
                    ->whereHas('request', fn ($q) => $q->where('status', CommodityRequest::STATUS_PRICED))
                    ->get();

                $price->update(['unit_price' => $newPrice]);
                foreach ($lines as $line) {
                    $line->update([
                        'fixed_unit_price' => $newPrice,
                        'line_total' => round((float) $line->quantity * $newPrice, 2),
                    ]);
                    $touchedRequests[$line->commodity_request_id][] = $price->id;
                }

                $corrections[$price->id] = [
                    'price' => $price,
                    'old_price' => $oldPrice,
                    'new_price' => $newPrice,
                    'released' => $price->lines()
                        ->whereHas('request', fn ($q) => $q->whereIn('status', [CommodityRequest::STATUS_ACTIVE, CommodityRequest::STATUS_NOT_SUPPLIED]))
                        ->where('quantity_released', '>', 0)
                        ->count(),
                    'members' => [],
                ];
            }

            // Each request is re-totalled once, after all its lines are re-priced.
            $requests = CommodityRequest::query()->with('member')->whereKey(array_keys($touchedRequests))->get();
            foreach ($requests as $request) {
                $before = ['total' => (float) $request->total_repayable, 'installment' => (float) $request->monthly_installment];
                $this->recalculateRequest($request);
                $change = [
                    'member' => (string) $request->member?->full_name,
                    'old_total' => $before['total'],
                    'new_total' => (float) $request->total_repayable,
                    'old_installment' => $before['installment'],
                    'new_installment' => (float) $request->monthly_installment,
                ];
                foreach (array_unique($touchedRequests[$request->id]) as $priceId) {
                    $corrections[$priceId]['members'][] = $change;
                }
            }

            $this->update([
                'status' => $this->uses_inventory ? self::STATUS_AUDITOR_VERIFIED : self::STATUS_STORE_APPROVED,
                'chairman_authorized_by' => null,
                'chairman_authorized_at' => null,
            ]);

            foreach ($corrections as $correction) {
                $label = $correction['price']->label();
                ActivityLog::record(
                    'commodity.price_corrected',
                    "Corrected the price of {$label} in cycle \"{$this->name}\" from ₦".number_format($correction['old_price'], 2).' to ₦'.number_format($correction['new_price'], 2).'. Awaiting Chairman re-authorization.',
                    $this,
                    [
                        'batch' => $batch,
                        'item' => $label,
                        'commodity_cycle_price_id' => $correction['price']->id,
                        'old_price' => $correction['old_price'],
                        'new_price' => $correction['new_price'],
                        'reason' => $reason,
                        'members_repriced' => $correction['members'],
                        'already_released_lines' => $correction['released'],
                    ],
                    $correctedBy,
                );
            }

            return [
                'items' => array_values(array_map(fn ($c) => ['item' => $c['price']->label(), 'old_price' => $c['old_price'], 'new_price' => $c['new_price']], $corrections)),
                'members' => count($requests),
            ];
        });
    }

    /** Refresh one request's subtotal, markup, total and installment from its lines. */
    protected function recalculateRequest(CommodityRequest $request): void
    {
        $subtotal = round((float) $request->lines()->sum('line_total'), 2);
        $markup = round($subtotal * $this->markupPctTotal() / 100, 2);
        $total = round($subtotal + $markup, 2);

        $request->update([
            'commodity_subtotal' => $subtotal,
            'markup_amount' => $markup,
            'total_repayable' => $total,
            'monthly_installment' => round($total / max(1, (int) $this->tenure_months), 2),
        ]);
    }

    /** Price corrections made after authorization, newest first. */
    public function priceCorrections(): \Illuminate\Support\Collection
    {
        return ActivityLog::query()
            ->where('subject_type', $this->getMorphClass())
            ->where('subject_id', $this->id)
            ->where('action', 'commodity.price_corrected')
            ->latest('id')
            ->get();
    }

    public function recalculateRequestTotals(): void
    {
        foreach ($this->requests()->with('lines')->where('status', '!=', CommodityRequest::STATUS_CANCELLED)->get() as $request) {
            $subtotal = round((float) $request->lines->sum('line_total'), 2);
            $markup = round($subtotal * $this->markupPctTotal() / 100, 2);
            $total = round($subtotal + $markup, 2);

            $request->update([
                'commodity_subtotal' => $subtotal,
                'markup_amount' => $markup,
                'total_repayable' => $total,
                'monthly_installment' => round($total / max(1, (int) $this->tenure_months), 2),
            ]);
        }
    }

    /**
     * Aggregated demand across every (non-cancelled) request line in this
     * cycle — the sheet the committee takes to market, and what the
     * Secretary prices against.
     */
    public function demandSummary(): \Illuminate\Support\Collection
    {
        return CommodityRequestLine::query()
            ->whereHas('request', fn ($q) => $q->where('commodity_cycle_id', $this->id)->where('status', '!=', 'cancelled'))
            ->with('commodityItem')
            ->get()
            ->groupBy(fn (CommodityRequestLine $line) => self::demandKey($line->commodity_item_id, $line->custom_item_text, $line->unit_basis))
            ->map(function ($lines, $key) {
                $first = $lines->first();

                return (object) [
                    'key' => $key,
                    'commodity_item_id' => $first->commodity_item_id,
                    'commodity_item' => $first->commodityItem,
                    'custom_item_text' => $first->custom_item_text,
                    'label' => $first->commodityItem
                        ? CommodityItem::skuLabel($first->commodityItem, $first->unit_basis)
                        : $first->custom_item_text.' — '.$first->unit_basis.' (custom)',
                    'price' => $this->priceFor($first->commodity_item_id, $first->unit_basis),
                    'total_quantity' => $lines->sum('quantity'),
                    'unit_basis' => $first->unit_basis,
                    'request_count' => $lines->pluck('commodity_request_id')->unique()->count(),
                ];
            })
            ->sortBy(fn ($row) => mb_strtolower($row->label), SORT_NATURAL)
            ->values();
    }
}
