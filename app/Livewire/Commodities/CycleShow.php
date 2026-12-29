<?php

namespace App\Livewire\Commodities;

use App\Models\ActivityLog;
use App\Models\CommodityCycle;
use App\Models\CommodityItem;
use App\Models\CommodityRequest;
use App\Models\CommodityRequestLine;
use App\Models\CommodityStockMovement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

class CycleShow extends Component
{
    public CommodityCycle $cycle;

    public array $prices = [];

    /** Store Officer's per-unit prices while the cycle is open (SKU key => price). */
    public array $storePrices = [];

    public string $tenure_months = '';

    public string $moratorium_months = '';

    public string $markup_admin_pct = '';

    public string $markup_profit_pct = '';

    public ?int $releaseRequestId = null;

    public array $releaseQuantities = [];

    public array $releaseReasons = [];

    public array $auditPrices = [];

    public array $stockGood = [];

    public array $stockDamaged = [];

    public bool $editingDeadline = false;

    /** Store Officer is correcting prices after authorization. */
    public bool $correctingPrices = false;

    /** Corrected unit prices being entered (commodity_cycle_prices.id => price). */
    public array $correctedPrices = [];

    /** Filters the Item Prices & Stock list. */
    public string $itemSearch = '';

    public string $correction_reason = '';

    public string $new_deadline = '';

    public function mount(CommodityCycle $cycle): void
    {
        abort_unless(
            Auth::user()->canAny(['manage_commodity_cycles', 'price_commodity_cycle', 'verify_commodity_cycle', 'approve_commodity_cycle', 'authorize_commodity_cycle', 'release_commodity_goods', 'set_loan_interest_rates']),
            403
        );

        $this->cycle = $cycle;
        $this->tenure_months = (string) ($cycle->tenure_months ?? 3);
        $this->moratorium_months = (string) ($cycle->moratorium_months ?? 1);
        $this->markup_admin_pct = (string) $cycle->markup_admin_pct;
        $this->markup_profit_pct = (string) $cycle->markup_profit_pct;

        foreach ($this->cycle->demandSummary() as $row) {
            $this->prices[$row->key] = '';
        }

        $this->fillStorePrices();

        $this->fillVerificationInputs();
    }

    public function editDeadline(): void
    {
        abort_unless(Auth::user()->can('manage_commodity_cycles'), 403);
        abort_unless($this->cycle->status === CommodityCycle::STATUS_OPEN, 400);

        $this->new_deadline = $this->cycle->request_deadline->toDateString();
        $this->resetErrorBag('new_deadline');
        $this->editingDeadline = true;
    }

    public function cancelDeadline(): void
    {
        $this->editingDeadline = false;
        $this->resetErrorBag('new_deadline');
    }

    /** Extend or change the request deadline, only while the cycle is still open for requests. */
    public function saveDeadline(): void
    {
        abort_unless(Auth::user()->can('manage_commodity_cycles'), 403);

        $this->cycle->refresh();
        if ($this->cycle->status !== CommodityCycle::STATUS_OPEN) {
            $this->editingDeadline = false;
            session()->flash('error', 'The request deadline can only be changed while the cycle is open for requests.');

            return;
        }

        $this->validate(
            ['new_deadline' => ['required', 'date', 'after_or_equal:today']],
            ['new_deadline.after_or_equal' => 'The new deadline cannot be in the past.'],
            ['new_deadline' => 'request deadline'],
        );

        $old = $this->cycle->request_deadline->toDateString();
        $new = \Illuminate\Support\Carbon::parse($this->new_deadline)->toDateString();
        $this->editingDeadline = false;

        if ($old === $new) {
            return;
        }

        $this->cycle->update(['request_deadline' => $new]);
        $from = \Illuminate\Support\Carbon::parse($old)->format('d M Y');
        $to = \Illuminate\Support\Carbon::parse($new)->format('d M Y');
        $verb = $new > $old ? 'Extended' : 'Changed';

        ActivityLog::record('commodity.deadline_changed', "{$verb} the request deadline for cycle \"{$this->cycle->name}\" from {$from} to {$to}.", $this->cycle, ['from' => $old, 'to' => $new]);
        session()->flash('status', "Request deadline ".strtolower($verb)." to {$to}. Members can submit and edit requests until the end of that day.");
    }

    public function closeRequestsNow(): void
    {
        abort_unless(Auth::user()->can('manage_commodity_cycles'), 403);
        abort_unless($this->cycle->status === CommodityCycle::STATUS_OPEN, 400);

        $this->cycle->update(['status' => CommodityCycle::STATUS_REQUESTS_CLOSED]);
        ActivityLog::record('commodity.requests_closed', "Closed the request window for cycle \"{$this->cycle->name}\".", $this->cycle);
        session()->flash('status', 'Request window closed. You can now price this cycle.');
    }

    public function saveMarkup(): void
    {
        abort_unless(Auth::user()->can('set_loan_interest_rates'), 403);
        abort_unless(in_array($this->cycle->status, [CommodityCycle::STATUS_OPEN, CommodityCycle::STATUS_REQUESTS_CLOSED], true), 400);

        $validated = $this->validate([
            'markup_admin_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'markup_profit_pct' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $this->cycle->update($validated);
        ActivityLog::record('commodity.markup_changed', "Updated markup for cycle \"{$this->cycle->name}\" to {$validated['markup_admin_pct']}% admin / {$validated['markup_profit_pct']}% profit.", $this->cycle, $validated);
        session()->flash('status', 'Markup rate updated for this cycle.');
    }

    /**
     * Drop a demanded item entirely from this cycle — every member's line
     * for it is removed — used when the committee simply couldn't source
     * it in the market.
     */
    public function removeDemandItem(string $key): void
    {
        abort_unless(Auth::user()->can('price_commodity_cycle'), 403);
        abort_unless($this->cycle->status === CommodityCycle::STATUS_REQUESTS_CLOSED, 400);

        $row = $this->cycle->demandSummary()->firstWhere('key', $key);
        abort_unless($row, 404);

        CommodityRequestLine::query()
            ->whereHas('request', fn ($q) => $q->where('commodity_cycle_id', $this->cycle->id))
            ->when($row->commodity_item_id, fn ($q) => $q->where('commodity_item_id', $row->commodity_item_id))
            ->when(! $row->commodity_item_id, fn ($q) => $q->whereNull('commodity_item_id')->where('custom_item_text', $row->custom_item_text))
            ->where('unit_basis', $row->unit_basis)
            ->delete();

        unset($this->prices[$key]);

        // Members who requested it are no longer charged for it.
        foreach ($this->cycle->requests()->where('status', '!=', CommodityRequest::STATUS_CANCELLED)->get() as $request) {
            $request->refreshTotals();
        }

        ActivityLog::record('commodity.demand_item_removed', "Removed item \"{$row->label}\" from cycle \"{$this->cycle->name}\" demand.", $this->cycle, ['commodity_item_id' => $row->commodity_item_id, 'custom_text' => $row->custom_item_text, 'unit' => $row->unit_basis]);

        session()->flash('status', 'Item removed from this cycle for every member who requested it.');
    }

    /**
     * Every active catalogue item in each of its units — what the Store
     * Officer can price for this cycle (SKU key => item, unit).
     */
    protected function catalogueSkus(): \Illuminate\Support\Collection
    {
        return CommodityItem::query()->where('is_active', true)->orderBy('description')->orderBy('type_brand')->get()
            ->flatMap(fn (CommodityItem $item) => collect($item->units())->map(fn ($unit) => (object) [
                'key' => CommodityCycle::demandKey($item->id, null, $unit),
                'item' => $item,
                'unit' => $unit,
                'label' => CommodityItem::skuLabel($item, $unit),
            ]))
            ->keyBy('key');
    }

    protected function fillStorePrices(): void
    {
        $this->storePrices = [];

        if (! $this->cycle->uses_inventory) {
            return;
        }

        foreach ($this->cycle->prices()->whereNotNull('unit')->get() as $price) {
            $this->storePrices[CommodityCycle::demandKey((int) $price->commodity_item_id, null, $price->unit)] = $this->plainNumber((float) $price->unit_price);
        }
    }

    /** Pre-fill the price inputs from the most recent earlier cycle's prices. */
    public function copyPreviousPrices(): void
    {
        abort_unless(Auth::user()->can('price_commodity_cycle'), 403);
        abort_unless($this->cycle->isPricingOpen(), 400);

        $previous = CommodityCycle::query()
            ->where('id', '!=', $this->cycle->id)
            ->where('uses_inventory', true)
            ->whereHas('prices', fn ($q) => $q->whereNotNull('unit'))
            ->latest('id')
            ->first();

        if (! $previous) {
            session()->flash('error', 'There is no earlier cycle with prices to copy.');

            return;
        }

        $skus = $this->catalogueSkus();
        $copied = 0;
        foreach ($previous->prices()->whereNotNull('unit')->get() as $price) {
            $key = CommodityCycle::demandKey((int) $price->commodity_item_id, null, $price->unit);
            if ($skus->has($key) && ($this->storePrices[$key] ?? '') === '') {
                $this->storePrices[$key] = $this->plainNumber((float) $price->unit_price);
                $copied++;
            }
        }

        session()->flash('status', "{$copied} price(s) copied from \"{$previous->name}\". Review them, then press Save Prices.");
    }

    /**
     * Store Officer sets (or updates) the fixed price of each item per unit
     * while the cycle is open. Members only see and can request priced items;
     * changing a price re-prices requests already submitted.
     */
    public function saveCyclePrices(): void
    {
        abort_unless(Auth::user()->can('price_commodity_cycle'), 403);
        abort_unless($this->cycle->isPricingOpen(), 400);

        $skus = $this->catalogueSkus();
        $rules = [];
        foreach ($skus as $key => $sku) {
            $rules["storePrices.{$key}"] = ['nullable', 'numeric', 'gt:0'];
        }
        $this->validate($rules, ['storePrices.*.gt' => 'Price must be more than zero.', 'storePrices.*.numeric' => 'Enter a number.']);

        $existing = $this->cycle->prices()->whereNotNull('unit')->get()
            ->keyBy(fn ($p) => CommodityCycle::demandKey((int) $p->commodity_item_id, null, $p->unit));

        $changes = [];

        foreach ($existing as $key => $price) {
            if (($this->storePrices[$key] ?? '') === '' && $price->quantityRequested() > 0) {
                $this->addError("storePrices.{$key}", 'Members have already requested this — it must keep a price.');

                return;
            }
        }

        DB::transaction(function () use ($skus, $existing, &$changes) {
            foreach ($skus as $key => $sku) {
                $value = trim((string) ($this->storePrices[$key] ?? ''));
                $price = $existing->get($key);

                if ($value === '') {
                    if ($price) {
                        $price->delete();
                        $changes[] = "{$sku->label}: removed";
                    }

                    continue;
                }

                $amount = round((float) $value, 2);

                if (! $price) {
                    $this->cycle->prices()->create([
                        'commodity_item_id' => $sku->item->id,
                        'unit' => $sku->unit,
                        'unit_price' => $amount,
                        'set_by' => Auth::id(),
                        'set_at' => now(),
                    ]);
                    $changes[] = "{$sku->label}: ₦".number_format($amount, 2);
                } elseif (abs((float) $price->unit_price - $amount) >= 0.005) {
                    $changes[] = "{$sku->label}: ₦".number_format((float) $price->unit_price, 2).' → ₦'.number_format($amount, 2);
                    $price->update(['unit_price' => $amount, 'set_by' => Auth::id(), 'set_at' => now()]);
                    $this->cycle->applyItemPrice($sku->item->id, $amount, $sku->unit);
                }
            }

            if ($changes) {
                $this->cycle->recalculateRequestTotals();
            }
        });

        if ($changes) {
            // The full list of item prices goes in the properties; the description stays short.
            ActivityLog::record('commodity.prices_set', 'Set '.count($changes)." item price(s) for cycle \"{$this->cycle->name}\".", $this->cycle, ['changes' => $changes]);
        }

        $this->cycle->unsetRelation('prices');
        $this->fillStorePrices();
        session()->flash('status', $changes ? count($changes).' price(s) saved. Members can now request priced items.' : 'No price changes to save.');
    }

    /** Secretary sets the repayment period and grace months members see when applying. */
    public function saveTerms(): void
    {
        abort_unless(Auth::user()->can('manage_commodity_cycles'), 403);
        abort_unless(in_array($this->cycle->status, [CommodityCycle::STATUS_OPEN, CommodityCycle::STATUS_REQUESTS_CLOSED], true), 400);

        $validated = $this->validate([
            'tenure_months' => ['required', 'integer', 'min:1', 'max:60'],
            'moratorium_months' => ['required', 'integer', 'min:0', 'max:12'],
        ]);

        $this->cycle->update($validated);
        $this->cycle->recalculateRequestTotals();

        ActivityLog::record('commodity.terms_changed', "Set repayment terms for cycle \"{$this->cycle->name}\": {$validated['tenure_months']} months, {$validated['moratorium_months']} month(s) before deductions start.", $this->cycle, $validated);
        session()->flash('status', 'Repayment terms saved.');
    }

    public function finalizePricing(): void
    {
        abort_unless(Auth::user()->can('price_commodity_cycle'), 403);
        abort_unless($this->cycle->status === CommodityCycle::STATUS_REQUESTS_CLOSED, 400);
        $this->resetErrorBag();

        if ($this->cycle->uses_inventory) {
            // Terms were set by the Secretary when opening the cycle.
            if (! $this->cycle->tenure_months) {
                session()->flash('error', 'The Secretary must set the repayment period (Repayment Terms) before prices can be finalized.');

                return;
            }
            $validated = ['tenure_months' => $this->cycle->tenure_months, 'moratorium_months' => (int) $this->cycle->moratorium_months];
        } else {
            $validated = $this->validate([
                'tenure_months' => ['required', 'integer', 'min:1'],
                'moratorium_months' => ['required', 'integer', 'min:0'],
            ]);
        }

        $demand = $this->cycle->demandSummary();

        if ($demand->isEmpty()) {
            session()->flash('error', 'There are no requested items left to price.');

            return;
        }

        // Items already priced while the cycle was open keep that price; only
        // "Other" items members asked for (and any item in an unpriced unit)
        // need one now.
        $toPrice = $demand->filter(fn ($row) => ! $row->price);

        foreach ($toPrice as $row) {
            $price = $this->prices[$row->key] ?? '';

            if (! is_numeric($price) || (float) $price <= 0) {
                $this->addError("prices.{$row->key}", 'Enter a unit price for every item before finalizing.');

                return;
            }
        }

        DB::transaction(function () use ($validated, $toPrice) {
            $userId = Auth::id();
            $promoted = [];

            foreach ($toPrice as $row) {
                $price = (float) $this->prices[$row->key];
                $itemId = $row->commodity_item_id;

                // A custom (not-in-catalogue) item gets promoted into the permanent
                // catalogue automatically, and every line referencing it is
                // re-pointed at the new catalogue entry.
                if (! $itemId) {
                    $lines = CommodityRequestLine::query()
                        ->whereHas('request', fn ($q) => $q->where('commodity_cycle_id', $this->cycle->id))
                        ->whereNull('commodity_item_id')
                        ->where('custom_item_text', $row->custom_item_text)
                        ->where('unit_basis', $row->unit_basis)
                        ->get();

                    $itemId = $promoted[strtolower(trim($row->custom_item_text))] ??= CommodityItem::create([
                        'description' => $row->custom_item_text,
                        'type_brand' => null,
                        'pack_unit' => $row->unit_basis,
                        'is_active' => true,
                        'created_from_request_line_id' => $lines->first()?->id,
                    ])->id;

                    $lines->each(fn ($line) => $line->update(['commodity_item_id' => $itemId]));
                }

                $this->cycle->prices()->create([
                    'commodity_item_id' => $itemId,
                    'unit' => $row->unit_basis,
                    'custom_item_text' => $row->custom_item_text,
                    'unit_price' => $price,
                    'set_by' => $userId,
                    'set_at' => now(),
                ]);

                $this->cycle->applyItemPrice($itemId, $price, $row->unit_basis);
            }

            $this->cycle->update([
                'tenure_months' => $validated['tenure_months'],
                'moratorium_months' => $validated['moratorium_months'],
                'status' => CommodityCycle::STATUS_PRICED,
                'priced_by' => Auth::id(),
                'priced_at' => now(),
            ]);

            $this->cycle->recalculateRequestTotals();
            $this->cycle->requests()->where('status', CommodityRequest::STATUS_SUBMITTED)->update(['status' => CommodityRequest::STATUS_PRICED]);
        });

        ActivityLog::record('commodity.priced', "Finalized pricing for cycle \"{$this->cycle->name}\".", $this->cycle, ['tenure_months' => (int) $validated['tenure_months'], 'moratorium_months' => (int) $validated['moratorium_months']]);

        $this->cycle->refresh();
        $this->fillVerificationInputs();

        session()->flash('status', 'Prices finalized. This cycle now awaits Auditor verification.');
    }

    protected function fillVerificationInputs(): void
    {
        $this->auditPrices = [];
        $this->stockGood = [];
        $this->stockDamaged = [];

        foreach ($this->cycle->prices as $price) {
            if ($this->cycle->status === CommodityCycle::STATUS_PRICED) {
                $this->auditPrices[$price->id] = $this->plainNumber((float) $price->unit_price);
            }
            if ($this->cycle->status === CommodityCycle::STATUS_AUDITOR_VERIFIED) {
                $this->stockGood[$price->id] = $this->plainNumber($price->quantityRequested());
                $this->stockDamaged[$price->id] = '0';
            }
        }
    }

    protected function plainNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * Auditor checks every unit price the Secretary set. Any price they
     * change is corrected (original kept for the record) and every affected
     * member's totals are recalculated before the cycle is marked verified.
     */
    public function verify(): void
    {
        abort_unless(Auth::user()->can('verify_commodity_cycle'), 403);
        abort_unless($this->cycle->status === CommodityCycle::STATUS_PRICED, 400);

        $prices = $this->cycle->prices()->with('commodityItem')->get();

        $rules = [];
        foreach ($prices as $price) {
            $rules["auditPrices.{$price->id}"] = ['required', 'numeric', 'gt:0'];
        }
        $this->validate($rules, ['auditPrices.*.required' => 'Enter a price.', 'auditPrices.*.gt' => 'Price must be more than zero.']);

        $changes = [];

        DB::transaction(function () use ($prices, &$changes) {
            foreach ($prices as $price) {
                $new = round((float) $this->auditPrices[$price->id], 2);
                $old = (float) $price->unit_price;

                if (abs($new - $old) < 0.001) {
                    continue;
                }

                $price->update([
                    'original_unit_price' => $price->original_unit_price ?? $old,
                    'unit_price' => $new,
                    'revised_by' => Auth::id(),
                    'revised_at' => now(),
                ]);
                $this->cycle->applyItemPrice($price->commodity_item_id, $new, $price->unit);

                $changes[] = ['item' => $price->label(), 'from' => $old, 'to' => $new];
            }

            if ($changes) {
                $this->cycle->recalculateRequestTotals();
            }

            $this->cycle->update([
                'status' => CommodityCycle::STATUS_AUDITOR_VERIFIED,
                'auditor_verified_by' => Auth::id(),
                'auditor_verified_at' => now(),
            ]);
        });

        $summary = collect($changes)->map(fn ($c) => "{$c['item']} ₦".number_format($c['from'], 2).' → ₦'.number_format($c['to'], 2))->implode('; ');

        ActivityLog::record(
            'commodity.verified',
            "Verified prices for cycle \"{$this->cycle->name}\"".($changes ? " with corrections: {$summary}." : ' with no changes.'),
            $this->cycle,
            ['price_corrections' => $changes],
        );

        $this->cycle->refresh();
        $this->fillVerificationInputs();

        session()->flash('status', ($changes
            ? count($changes).' price(s) corrected and members\' totals recalculated. '
            : 'All prices confirmed. ').'Cycle verified — awaiting Store Officer stock verification.');
    }

    /**
     * Store Officer counts what is actually in the store. Only the
     * good-condition quantity can be released to members; damaged items are
     * recorded but never released.
     */
    public function approve(): void
    {
        abort_unless(Auth::user()->can('approve_commodity_cycle'), 403);
        abort_if($this->cycle->uses_inventory, 400, 'This cycle uses the store inventory records instead of a stock count.');
        abort_unless($this->cycle->status === CommodityCycle::STATUS_AUDITOR_VERIFIED, 400);

        $prices = $this->cycle->prices()->with('commodityItem')->get();

        $rules = [];
        foreach ($prices as $price) {
            $rules["stockGood.{$price->id}"] = ['required', 'numeric', 'min:0'];
            $rules["stockDamaged.{$price->id}"] = ['nullable', 'numeric', 'min:0'];
        }
        $this->validate($rules, ['stockGood.*.required' => 'Enter the good-condition quantity (0 if none).']);

        $short = [];

        DB::transaction(function () use ($prices, &$short) {
            foreach ($prices as $price) {
                $good = round((float) $this->stockGood[$price->id], 2);
                $damaged = round((float) ($this->stockDamaged[$price->id] ?: 0), 2);
                $requested = $price->quantityRequested();

                $price->update(['quantity_in_store' => $good, 'quantity_damaged' => $damaged]);

                if ($good < $requested) {
                    $short[] = ['item' => $price->label(), 'requested' => $requested, 'in_store' => $good, 'damaged' => $damaged];
                }
            }

            $this->cycle->update([
                'status' => CommodityCycle::STATUS_STORE_APPROVED,
                'store_approved_by' => Auth::id(),
                'store_approved_at' => now(),
            ]);
        });

        $summary = collect($short)->map(fn ($s) => "{$s['item']}: ".(float) $s['in_store'].' good of '.(float) $s['requested'].' requested')->implode('; ');

        ActivityLog::record(
            'commodity.approved',
            "Verified store stock for cycle \"{$this->cycle->name}\"".($short ? " — short: {$summary}." : ' — all requested quantities in store.'),
            $this->cycle,
            ['stock' => $prices->map(fn ($p) => ['item' => $p->label(), 'good' => (float) $p->fresh()->quantity_in_store, 'damaged' => (float) $p->fresh()->quantity_damaged])->all(), 'short' => $short],
        );

        $this->cycle->refresh();
        $this->fillVerificationInputs();

        session()->flash('status', 'Store stock verified. '.($short
            ? count($short).' item(s) are short — members will be released in turn until the good stock runs out. '
            : '').'Awaiting Chairman authorization.');
    }

    public function authorize_(): void
    {
        abort_unless(Auth::user()->can('authorize_commodity_cycle'), 403);
        // Inventory cycles go straight from the Auditor to the Chairman; stock is
        // tracked by the store records rather than a separate stock count.
        abort_unless($this->cycle->status === ($this->cycle->uses_inventory ? CommodityCycle::STATUS_AUDITOR_VERIFIED : CommodityCycle::STATUS_STORE_APPROVED), 400);

        $this->cycle->update([
            'status' => CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED,
            'chairman_authorized_by' => Auth::id(),
            'chairman_authorized_at' => now(),
        ]);

        ActivityLog::record('commodity.authorized', "Authorized cycle \"{$this->cycle->name}\" for release.", $this->cycle);

        session()->flash('status', 'Cycle authorized. Goods can now be released to members.');
    }

    /** Store Officer: start correcting prices after the Chairman authorized the cycle. */
    public function startPriceCorrections(): void
    {
        abort_unless(Auth::user()->can('price_commodity_cycle'), 403);
        abort_unless(in_array($this->cycle->status, [CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED, CommodityCycle::STATUS_ACTIVE], true), 400);

        $this->correctedPrices = $this->cycle->prices()->get()
            ->mapWithKeys(fn ($price) => [$price->id => $this->plainNumber((float) $price->unit_price)])
            ->all();
        $this->correction_reason = '';
        $this->resetErrorBag();
        $this->correctingPrices = true;
    }

    public function cancelPriceCorrections(): void
    {
        $this->correctingPrices = false;
        $this->correctedPrices = [];
        $this->correction_reason = '';
        $this->resetErrorBag();
    }

    /** Prices with members still waiting for release (id => true). */
    protected function correctablePriceIds(): array
    {
        return $this->cycle->prices()->get()
            ->filter(fn ($price) => $price->lines()->whereHas('request', fn ($q) => $q->where('status', CommodityRequest::STATUS_PRICED))->exists())
            ->mapWithKeys(fn ($price) => [$price->id => true])
            ->all();
    }

    /** The entered prices that differ from the current ones (id => new price). */
    protected function changedPrices(): array
    {
        $current = $this->cycle->prices()->get()->keyBy('id');
        $correctable = $this->correctablePriceIds();
        $changed = [];

        foreach ($this->correctedPrices as $id => $value) {
            $price = $current->get((int) $id);
            if (! $price || ! isset($correctable[$price->id]) || ! is_numeric($value)) {
                continue;
            }
            if (abs(round((float) $value, 2) - (float) $price->unit_price) >= 0.005) {
                $changed[$price->id] = round((float) $value, 2);
            }
        }

        return $changed;
    }

    public function savePriceCorrections(): void
    {
        abort_unless(Auth::user()->can('price_commodity_cycle'), 403);

        $this->cycle->refresh();
        if (! in_array($this->cycle->status, [CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED, CommodityCycle::STATUS_ACTIVE], true)) {
            $this->cancelPriceCorrections();
            session()->flash('error', 'Prices can only be corrected here after the Chairman has authorized the cycle.');

            return;
        }

        $rules = ['correction_reason' => ['required', 'string', 'min:5', 'max:500']];
        foreach (array_keys($this->correctablePriceIds()) as $id) {
            $rules["correctedPrices.{$id}"] = ['required', 'numeric', 'gt:0'];
        }
        $this->validate($rules, [
            'correctedPrices.*.required' => 'Enter a price.',
            'correctedPrices.*.numeric' => 'Enter a price.',
            'correctedPrices.*.gt' => 'The price must be more than zero.',
            'correction_reason.required' => 'Say why the prices are being corrected.',
            'correction_reason.min' => 'Say why the prices are being corrected.',
        ]);

        $changed = $this->changedPrices();
        if (! $changed) {
            $this->addError('correctedPrices', 'No price was changed. Enter the correct price for the items that are wrong.');

            return;
        }

        $result = $this->cycle->correctItemPrices($changed, trim($this->correction_reason), Auth::id());

        $this->cancelPriceCorrections();
        $this->cycle->refresh();
        $this->fillVerificationInputs();

        session()->flash('status', count($result['items']).' price(s) corrected and '.$result['members']
            .' member(s) not yet released re-priced. Releases are paused until the Chairman re-authorizes the cycle.');
    }

    /** Items whose name, brand, unit or price match every word of the search. */
    protected function filterItems(\Illuminate\Support\Collection $items): \Illuminate\Support\Collection
    {
        $words = preg_split('/\s+/', mb_strtolower(trim($this->itemSearch)), -1, PREG_SPLIT_NO_EMPTY);
        if (! $words) {
            return $items;
        }

        return $items->filter(function ($price) use ($words) {
            $amount = (float) $price->unit_price;
            $haystack = mb_strtolower(implode(' ', [
                $price->label(),
                $price->custom_item_text,
                $price->unit,
                number_format($amount, 2),
                number_format($amount, 0, '', ''),
                $this->plainNumber($amount),
            ]));

            foreach ($words as $word) {
                if (! str_contains($haystack, str_replace('₦', '', $word))) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    protected function releasableRequest(int $requestId): ?CommodityRequest
    {
        abort_unless(Auth::user()->can('release_commodity_goods'), 403);
        abort_unless(in_array($this->cycle->status, [CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED, CommodityCycle::STATUS_ACTIVE], true), 400);

        $request = $this->cycle->requests()->with(['member', 'lines.commodityItem'])->findOrFail($requestId);

        return $request->status === CommodityRequest::STATUS_PRICED ? $request : null;
    }

    /**
     * Good-condition stock left per line's item (line id => quantity), or
     * null for an item the Store Officer never counted (no cap).
     */
    protected function availableStock(CommodityRequest $request): array
    {
        if ($this->cycle->uses_inventory) {
            return $request->lines
                ->mapWithKeys(fn ($line) => [$line->id => $line->commodity_item_id
                    ? max(0, CommodityStockMovement::balance($this->cycle->id, (int) $line->commodity_item_id, (string) $line->unit_basis))
                    : 0.0])
                ->all();
        }

        $stock = $this->cycle->prices()->get()->keyBy('commodity_item_id');

        return $request->lines
            ->mapWithKeys(fn ($line) => [$line->id => $stock->get($line->commodity_item_id)?->quantityAvailable($line->id)])
            ->all();
    }

    public function openRelease(int $requestId): void
    {
        $request = $this->releasableRequest($requestId);
        if (! $request) {
            return;
        }

        $available = $this->availableStock($request);

        $this->releaseRequestId = $request->id;
        $this->releaseQuantities = [];
        $this->releaseReasons = [];

        foreach ($request->lines as $line) {
            $quantity = $available[$line->id] === null ? (float) $line->quantity : min((float) $line->quantity, $available[$line->id]);
            $this->releaseQuantities[$line->id] = $this->plainNumber($quantity);
            $this->releaseReasons[$line->id] = $quantity < (float) $line->quantity ? CommodityRequestLine::SHORTFALL_NOT_IN_STOCK : '';
        }

        $this->resetErrorBag();
    }

    public function closeRelease(): void
    {
        $this->releaseRequestId = null;
        $this->releaseQuantities = [];
        $this->releaseReasons = [];
    }

    public function markNotInStock(int $lineId): void
    {
        $this->releaseQuantities[$lineId] = '0';
        $this->releaseReasons[$lineId] = CommodityRequestLine::SHORTFALL_NOT_IN_STOCK;
    }

    public function markDamaged(int $lineId): void
    {
        $this->releaseQuantities[$lineId] = '0';
        $this->releaseReasons[$lineId] = CommodityRequestLine::SHORTFALL_DAMAGED;
    }

    public function confirmRelease(): void
    {
        $request = $this->releasableRequest((int) $this->releaseRequestId);
        if (! $request) {
            $this->closeRelease();

            return;
        }

        $available = $this->availableStock($request);
        $rules = [];
        $messages = [
            'releaseQuantities.*.required' => 'Enter the quantity released (0 if none).',
            'releaseReasons.*.required' => 'Say why less than requested is being released.',
        ];

        foreach ($request->lines as $line) {
            $max = $available[$line->id] === null ? (float) $line->quantity : min((float) $line->quantity, $available[$line->id]);
            $rules["releaseQuantities.{$line->id}"] = ['required', 'numeric', 'min:0', 'max:'.$max];
            $messages["releaseQuantities.{$line->id}.max"] = $max < (float) $line->quantity
                ? 'Only '.$this->plainNumber($max).' left in good condition.'
                : 'Cannot release more than was requested ('.$this->plainNumber($max).').';

            if (is_numeric($this->releaseQuantities[$line->id] ?? null) && (float) $this->releaseQuantities[$line->id] < (float) $line->quantity) {
                $rules["releaseReasons.{$line->id}"] = ['required', 'in:'.implode(',', array_keys(CommodityRequestLine::SHORTFALL_REASONS))];
            }
        }
        $this->validate($rules, $messages);

        $quantities = collect($this->releaseQuantities)->map(fn ($q) => (float) $q)->all();
        $loan = $request->releaseGoods(Auth::id(), $quantities, $this->releaseReasons);
        $request->refresh();

        if ($this->cycle->status === CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED) {
            $this->cycle->update(['status' => CommodityCycle::STATUS_ACTIVE]);
        }

        $notReleased = $request->lines->filter(fn ($line) => $line->wasShortSupplied())
            ->map(fn ($line) => $line->label().' ('.(float) $line->quantity_released.' of '.(float) $line->quantity.' — '.$line->shortfallLabel().')')
            ->values()
            ->all();

        ActivityLog::record(
            action: $loan ? 'commodity.goods_released' : 'commodity.not_supplied',
            description: $loan
                ? "Released goods worth ₦{$request->commodity_subtotal} (of ₦{$request->requestedSubtotal()} requested) to {$request->member->full_name} (cycle \"{$this->cycle->name}\")."
                : "Nothing released to {$request->member->full_name} (cycle \"{$this->cycle->name}\") — request closed without a loan.",
            subject: $loan ?? $request,
            properties: [
                'commodity_request_id' => $request->id,
                'requested_subtotal' => $request->requestedSubtotal(),
                'released_subtotal' => (float) $request->commodity_subtotal,
                'total_repayable' => (float) $request->total_repayable,
                'short_supplied' => $notReleased,
            ],
        );

        $this->closeRelease();

        session()->flash('status', $loan
            ? 'Goods released. Loan '.$loan->loan_no.' of ₦'.number_format((float) $loan->total_repayable, 2).' is now live'.($notReleased ? ' — items not released were not charged.' : '.')
            : 'Nothing was released to this member, so no loan was created.');
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $this->cycle->refresh();

        $releaseRequest = $this->releaseRequestId
            ? $this->cycle->requests()->with(['member', 'lines.commodityItem'])->find($this->releaseRequestId)
            : null;

        $releasePreview = null;
        if ($releaseRequest) {
            $releaseRequest->setRelation('lines', $releaseRequest->lines->sortBy(fn ($line) => mb_strtolower($line->label()), SORT_NATURAL)->values());
            $subtotal = round($releaseRequest->lines->sum(
                fn ($line) => (is_numeric($this->releaseQuantities[$line->id] ?? null) ? (float) $this->releaseQuantities[$line->id] : 0) * (float) $line->fixed_unit_price
            ), 2);
            $markup = round($subtotal * $this->cycle->markupPctTotal() / 100, 2);
            $releasePreview = (object) [
                'requested' => $releaseRequest->requestedSubtotal(),
                'subtotal' => $subtotal,
                'markup' => $markup,
                'total' => round($subtotal + $markup, 2),
                'installment' => round(($subtotal + $markup) / max(1, (int) $this->cycle->tenure_months), 2),
            ];
        }

        return view('livewire.commodities.cycle-show', [
            'demand' => $this->cycle->demandSummary(),
            'requests' => $this->cycle->requests()->with(['member', 'loan', 'lines'])->get()
                ->sortBy(fn ($request) => mb_strtolower((string) $request->member?->full_name), SORT_NATURAL)->values(),
            'cycleItems' => $cycleItems = $this->cycle->prices()->with(['commodityItem', 'revisedBy'])->get()
                ->sortBy(fn ($price) => mb_strtolower($price->label()), SORT_NATURAL)->values(),
            'shownItems' => $this->filterItems($cycleItems),
            'storeSkus' => $this->cycle->isPricingOpen() ? $this->catalogueSkus() : collect(),
            'releaseRequest' => $releaseRequest,
            'releasePreview' => $releasePreview,
            'releaseAvailable' => $releaseRequest ? $this->availableStock($releaseRequest) : [],
            'priceCorrections' => $this->cycle->priceCorrections(),
            'correctable' => $this->correctingPrices ? $this->correctablePriceIds() : [],
            'changedCount' => $this->correctingPrices ? count($this->changedPrices()) : 0,
        ]);
    }
}
