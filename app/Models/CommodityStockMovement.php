<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in the commodity store's inventory ledger. Quantity is signed:
 * positive adds to good stock in the store, negative takes it out. Stock on
 * hand for a cycle, item and unit is simply the sum of its movements.
 */
class CommodityStockMovement extends Model
{
    public const TYPE_RECEIVED = 'received';

    public const TYPE_CARRIED_IN = 'carried_in';

    public const TYPE_DAMAGED = 'damaged';

    public const TYPE_RELEASED = 'released';

    public const TYPE_CARRIED_OUT = 'carried_out';

    public const TYPE_WRITTEN_OFF = 'written_off';

    public const TYPE_ADJUSTMENT = 'adjustment';

    public const TYPES = [
        self::TYPE_RECEIVED => 'Received into store',
        self::TYPE_CARRIED_IN => 'Carried over from earlier cycle',
        self::TYPE_DAMAGED => 'Damaged / spoilt',
        self::TYPE_RELEASED => 'Released to member',
        self::TYPE_CARRIED_OUT => 'Carried over to next cycle',
        self::TYPE_WRITTEN_OFF => 'Written off / returned',
        self::TYPE_ADJUSTMENT => 'Stock count adjustment',
    ];

    protected $fillable = [
        'commodity_cycle_id',
        'commodity_item_id',
        'unit',
        'type',
        'quantity',
        'unit_cost',
        'reference',
        'note',
        'commodity_request_id',
        'related_cycle_id',
        'occurred_on',
        'recorded_by',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'occurred_on' => 'date',
    ];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(CommodityCycle::class, 'commodity_cycle_id');
    }

    public function relatedCycle(): BelongsTo
    {
        return $this->belongsTo(CommodityCycle::class, 'related_cycle_id');
    }

    public function commodityItem(): BelongsTo
    {
        return $this->belongsTo(CommodityItem::class);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CommodityRequest::class, 'commodity_request_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucwords(str_replace('_', ' ', $this->type));
    }

    public function itemLabel(): string
    {
        return CommodityItem::skuLabel($this->commodityItem, $this->unit);
    }

    /** Good stock on hand for one cycle, item and unit. */
    public static function balance(int $cycleId, int $itemId, string $unit): float
    {
        return round((float) self::query()
            ->where('commodity_cycle_id', $cycleId)
            ->where('commodity_item_id', $itemId)
            ->where('unit', $unit)
            ->sum('quantity'), 2);
    }
}
