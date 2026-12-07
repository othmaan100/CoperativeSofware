<?php

namespace App\Livewire\Commodities;

use App\Models\ActivityLog;
use App\Models\CommodityCycle;
use App\Models\CommodityItem;
use App\Models\CommodityRequest;
use App\Models\CommodityRequestLine;
use App\Models\CommodityStockMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The commodity store's inventory, per cycle. The Store Officer records goods
 * received, damage, write-offs, count adjustments and carrying leftovers over
 * to the next cycle; releases to members are recorded automatically. The
 * Chairman and Secretary can watch it all (read-only).
 */
class Inventory extends Component
{
    use WithPagination;

    #[Url(as: 'cycle')]
    public ?int $cycleId = null;

    #[Url(as: 'type')]
    public string $typeFilter = '';

    /** Which form is open: received, damaged, written_off, adjustment, carry. */
    public string $mode = '';

    public string $sku = '';

    public string $quantity = '';

    public string $direction = 'add';

    public string $unit_cost = '';

    public string $reference = '';

    public string $note = '';

    public string $occurred_on = '';

    public ?int $carryTargetId = null;

    public array $carryQuantities = [];

    public function mount(): void
    {
        abort_unless(Auth::user()->canAny(['manage_commodity_inventory', 'view_commodity_inventory']), 403);

        if (! $this->cycleId || ! CommodityCycle::where('uses_inventory', true)->whereKey($this->cycleId)->exists()) {
            $this->cycleId = CommodityCycle::where('uses_inventory', true)->latest('id')->value('id');
        }
    }

    public function updatedCycleId(): void
    {
        $this->closeForm();
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
    {
        $this->resetPage();
    }

    protected function cycle(): ?CommodityCycle
    {
        return $this->cycleId ? CommodityCycle::where('uses_inventory', true)->find($this->cycleId) : null;
    }

    protected function canManage(): bool
    {
        return Auth::user()->can('manage_commodity_inventory');
    }

    /**
     * Item-and-unit combinations relevant to the cycle: the whole active
     * catalogue (so new goods can be received) plus anything priced, requested
     * or already moved in this cycle.
     */
    public function skus(CommodityCycle $cycle): Collection
    {
        $skus = collect();
        $add = function (?CommodityItem $item, ?string $unit) use (&$skus) {
            if (! $item || $unit === null || $unit === '') {
                return;
            }
            $key = CommodityCycle::demandKey($item->id, null, $unit);
            if (! $skus->has($key)) {
                $skus->put($key, (object) ['key' => $key, 'item' => $item, 'unit' => $unit, 'label' => CommodityItem::skuLabel($item, $unit)]);
            }
        };

        foreach (CommodityItem::where('is_active', true)->get() as $item) {
            foreach ($item->units() as $unit) {
                $add($item, $unit);
            }
        }
        foreach ($cycle->prices()->with('commodityItem')->whereNotNull('unit')->get() as $price) {
            $add($price->commodityItem, $price->unit);
        }
        foreach ($cycle->stockMovements()->with('commodityItem')->select('commodity_item_id', 'unit')->distinct()->get() as $movement) {
            $add($movement->commodityItem, $movement->unit);
        }
        foreach (CommodityRequestLine::query()->with('commodityItem')->whereNotNull('commodity_item_id')
            ->whereHas('request', fn ($q) => $q->where('commodity_cycle_id', $cycle->id))
            ->select('commodity_item_id', 'unit_basis')->distinct()->get() as $line) {
            $add($line->commodityItem, $line->unit_basis);
        }

        return $skus->sortBy(fn ($sku) => mb_strtolower($sku->label), SORT_NATURAL);
    }

    /**
     * One row per item and unit with stock or demand in this cycle: what came
     * in, what went out (and why), what members asked for, what is still to
     * be released, and the good stock on hand.
     */
    public function stockStatus(CommodityCycle $cycle, Collection $skus): Collection
    {
        $moves = $cycle->stockMovements()
            ->select('commodity_item_id', 'unit', 'type', DB::raw('SUM(quantity) as qty'), DB::raw('SUM(quantity * COALESCE(unit_cost, 0)) as value'))
            ->groupBy('commodity_item_id', 'unit', 'type')
            ->get()
            ->groupBy(fn ($m) => CommodityCycle::demandKey((int) $m->commodity_item_id, null, $m->unit));

        $lines = CommodityRequestLine::query()
            ->whereNotNull('commodity_item_id')
            ->whereHas('request', fn ($q) => $q->where('commodity_cycle_id', $cycle->id)->where('status', '!=', CommodityRequest::STATUS_CANCELLED))
            ->with('request:id,status')
            ->get()
            ->groupBy(fn ($l) => CommodityCycle::demandKey((int) $l->commodity_item_id, null, $l->unit_basis));

        return $skus->map(function ($sku) use ($moves, $lines) {
            $byType = ($moves->get($sku->key) ?? collect())->keyBy('type');
            $sum = fn (string $type) => round(abs((float) ($byType->get($type)?->qty ?? 0)), 2);
            $skuLines = $lines->get($sku->key) ?? collect();

            $row = (object) [
                'key' => $sku->key,
                'label' => $sku->label,
                'unit' => $sku->unit,
                'carried_in' => $sum(CommodityStockMovement::TYPE_CARRIED_IN),
                'received' => $sum(CommodityStockMovement::TYPE_RECEIVED),
                'received_value' => round((float) ($byType->get(CommodityStockMovement::TYPE_RECEIVED)?->value ?? 0), 2),
                'adjusted' => round((float) ($byType->get(CommodityStockMovement::TYPE_ADJUSTMENT)?->qty ?? 0), 2),
                'damaged' => $sum(CommodityStockMovement::TYPE_DAMAGED),
                'released' => $sum(CommodityStockMovement::TYPE_RELEASED),
                'written_off' => $sum(CommodityStockMovement::TYPE_WRITTEN_OFF),
                'carried_out' => $sum(CommodityStockMovement::TYPE_CARRIED_OUT),
                'on_hand' => round((float) ($moves->get($sku->key) ?? collect())->sum('qty'), 2),
                'requested' => round((float) $skuLines->sum('quantity'), 2),
                'to_release' => round((float) $skuLines->filter(fn ($l) => in_array($l->request->status, [CommodityRequest::STATUS_SUBMITTED, CommodityRequest::STATUS_PRICED], true))->sum('quantity'), 2),
            ];
            $row->shortfall = max(0, round($row->to_release - $row->on_hand, 2));
            $row->active = $byType->isNotEmpty() || $row->requested > 0;

            return $row;
        })->filter(fn ($row) => $row->active)->values();
    }

    public function openForm(string $mode, string $sku = ''): void
    {
        abort_unless($this->canManage(), 403);
        abort_unless(in_array($mode, [CommodityStockMovement::TYPE_RECEIVED, CommodityStockMovement::TYPE_DAMAGED, CommodityStockMovement::TYPE_WRITTEN_OFF, CommodityStockMovement::TYPE_ADJUSTMENT], true), 400);

        $this->resetForm();
        $this->mode = $mode;
        $this->sku = $sku;
        $this->occurred_on = now()->toDateString();
    }

    public function closeForm(): void
    {
        $this->resetForm();
    }

    protected function resetForm(): void
    {
        $this->reset(['mode', 'sku', 'quantity', 'direction', 'unit_cost', 'reference', 'note', 'occurred_on', 'carryTargetId', 'carryQuantities']);
        $this->resetErrorBag();
    }

    public function record(): void
    {
        abort_unless($this->canManage(), 403);
        $cycle = $this->cycle();
        abort_unless($cycle, 404);

        $skus = $this->skus($cycle);
        $isReceipt = $this->mode === CommodityStockMovement::TYPE_RECEIVED;

        $this->validate([
            'sku' => ['required', 'in:'.$skus->keys()->implode(',')],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'direction' => ['in:add,remove'],
            'unit_cost' => [$isReceipt ? 'nullable' : 'prohibited', 'numeric', 'min:0'],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => [$isReceipt ? 'nullable' : 'required', 'string', 'max:1000'],
            'occurred_on' => ['required', 'date', 'before_or_equal:today'],
        ], [
            'sku.required' => 'Choose the item.',
            'note.required' => 'Say what happened (this is kept on the record).',
        ]);

        $sku = $skus->get($this->sku);
        $quantity = round((float) $this->quantity, 2);
        $signed = match ($this->mode) {
            CommodityStockMovement::TYPE_RECEIVED => $quantity,
            CommodityStockMovement::TYPE_ADJUSTMENT => $this->direction === 'remove' ? -$quantity : $quantity,
            default => -$quantity,
        };

        if ($signed < 0) {
            $onHand = CommodityStockMovement::balance($cycle->id, $sku->item->id, $sku->unit);
            if ($quantity > $onHand) {
                $this->addError('quantity', 'Only '.($onHand + 0).' in good stock — you cannot take out more than that.');

                return;
            }
        }

        $movement = CommodityStockMovement::create([
            'commodity_cycle_id' => $cycle->id,
            'commodity_item_id' => $sku->item->id,
            'unit' => $sku->unit,
            'type' => $this->mode,
            'quantity' => $signed,
            'unit_cost' => $isReceipt && $this->unit_cost !== '' ? round((float) $this->unit_cost, 2) : null,
            'reference' => $this->reference !== '' ? $this->reference : null,
            'note' => $this->note !== '' ? $this->note : null,
            'occurred_on' => $this->occurred_on,
            'recorded_by' => Auth::id(),
        ]);

        ActivityLog::record(
            'commodity.stock_'.$this->mode,
            "{$movement->typeLabel()}: ".($signed + 0)." × {$sku->label} (cycle \"{$cycle->name}\").",
            $cycle,
            ['movement_id' => $movement->id, 'quantity' => $signed, 'note' => $movement->note, 'reference' => $movement->reference],
        );

        session()->flash('status', "{$movement->typeLabel()} recorded for {$sku->label}.");
        $this->resetForm();
    }

    /** Cycles that leftovers can move on to: later inventory cycles. */
    protected function carryTargets(CommodityCycle $cycle): Collection
    {
        return CommodityCycle::query()->where('uses_inventory', true)->where('id', '>', $cycle->id)->latest('id')->get();
    }

    public function openCarryOver(): void
    {
        abort_unless($this->canManage(), 403);
        $cycle = $this->cycle();
        abort_unless($cycle, 404);

        $targets = $this->carryTargets($cycle);
        if ($targets->isEmpty()) {
            session()->flash('error', 'There is no later cycle to carry stock into yet. Leftovers can be carried over once the Secretary opens the next cycle.');

            return;
        }

        $this->resetForm();
        $this->mode = 'carry';
        $this->carryTargetId = $targets->first()->id;
        $this->occurred_on = now()->toDateString();

        foreach ($this->stockStatus($cycle, $this->skus($cycle)) as $row) {
            if ($row->on_hand > 0) {
                $this->carryQuantities[$row->key] = (string) ($row->on_hand + 0);
            }
        }
    }

    /**
     * Move leftover good stock into a later cycle: a "carried out" entry here
     * and a matching "carried in" entry there, so both cycles' records balance.
     */
    public function carryOver(): void
    {
        abort_unless($this->canManage(), 403);
        $cycle = $this->cycle();
        abort_unless($cycle, 404);

        $target = $this->carryTargets($cycle)->firstWhere('id', $this->carryTargetId);
        if (! $target) {
            $this->addError('carryTargetId', 'Choose the cycle to carry the stock into.');

            return;
        }

        $skus = $this->skus($cycle);
        $rules = [];
        foreach (array_keys($this->carryQuantities) as $key) {
            $rules["carryQuantities.{$key}"] = ['nullable', 'numeric', 'min:0'];
        }
        $this->validate($rules + ['occurred_on' => ['required', 'date', 'before_or_equal:today']]);

        $moved = [];
        foreach ($this->carryQuantities as $key => $value) {
            $sku = $skus->get($key);
            $quantity = round((float) ($value ?: 0), 2);
            if (! $sku || $quantity <= 0) {
                continue;
            }
            $onHand = CommodityStockMovement::balance($cycle->id, $sku->item->id, $sku->unit);
            if ($quantity > $onHand) {
                $this->addError("carryQuantities.{$key}", 'Only '.($onHand + 0).' in good stock.');

                return;
            }
            $moved[] = [$sku, $quantity];
        }

        if (! $moved) {
            $this->addError('carryQuantities', 'Enter a quantity to carry over for at least one item.');

            return;
        }

        DB::transaction(function () use ($moved, $cycle, $target) {
            foreach ($moved as [$sku, $quantity]) {
                $common = [
                    'commodity_item_id' => $sku->item->id,
                    'unit' => $sku->unit,
                    'note' => $this->note !== '' ? $this->note : null,
                    'occurred_on' => $this->occurred_on,
                    'recorded_by' => Auth::id(),
                ];
                CommodityStockMovement::create($common + [
                    'commodity_cycle_id' => $cycle->id,
                    'type' => CommodityStockMovement::TYPE_CARRIED_OUT,
                    'quantity' => -$quantity,
                    'related_cycle_id' => $target->id,
                ]);
                CommodityStockMovement::create($common + [
                    'commodity_cycle_id' => $target->id,
                    'type' => CommodityStockMovement::TYPE_CARRIED_IN,
                    'quantity' => $quantity,
                    'related_cycle_id' => $cycle->id,
                ]);
            }
        });

        $summary = collect($moved)->map(fn ($m) => ($m[1] + 0).' × '.$m[0]->label)->implode('; ');
        ActivityLog::record('commodity.stock_carried_over', "Carried leftover stock from \"{$cycle->name}\" to \"{$target->name}\": {$summary}.", $cycle, ['target_cycle_id' => $target->id]);

        session()->flash('status', count($moved)." item(s) carried over to \"{$target->name}\".");
        $this->resetForm();
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $cycle = $this->cycle();
        $skus = $cycle ? $this->skus($cycle) : collect();
        $status = $cycle ? $this->stockStatus($cycle, $skus) : collect();

        $movements = $cycle
            ? $cycle->stockMovements()
                ->with(['commodityItem', 'recordedBy', 'request.member', 'relatedCycle'])
                ->when($this->typeFilter !== '', fn ($q) => $q->where('type', $this->typeFilter))
                ->latest('occurred_on')
                ->latest('id')
                ->paginate(20)
            : null;

        return view('livewire.commodities.inventory', [
            'cycle' => $cycle,
            'cycles' => CommodityCycle::where('uses_inventory', true)->latest('id')->get(['id', 'name', 'status']),
            'skus' => $skus,
            'status' => $status,
            'movements' => $movements,
            'canManage' => $this->canManage(),
            'carryTargets' => $cycle && $this->mode === 'carry' ? $this->carryTargets($cycle) : collect(),
            'totals' => (object) [
                'on_hand' => $status->sum('on_hand'),
                'received_value' => $status->sum('received_value'),
                'damaged' => $status->sum('damaged'),
                'short_items' => $status->filter(fn ($row) => $row->shortfall > 0)->count(),
            ],
        ]);
    }
}
