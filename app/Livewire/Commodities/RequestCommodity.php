<?php

namespace App\Livewire\Commodities;

use App\Models\CommodityCycle;
use App\Models\CommodityCyclePrice;
use App\Models\CommodityRequest;
use App\Models\Member;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

class RequestCommodity extends Component
{
    public Member $member;

    /**
     * Each line: price_id (an item priced for this cycle, '' for "Other"),
     * custom_item_text and unit_basis (only for "Other"), and quantity.
     */
    public array $lines = [];

    public bool $salary_deduction_authorized = false;

    public function mount(): void
    {
        $this->member = Auth::user()->member()->firstOrFail();

        abort_unless($this->member->status === 'active', 403, 'Only active members can request a commodity loan.');
        abort_unless(Auth::user()->can('request_commodity_loan'), 403);

        $editable = $this->editableRequest();

        if ($editable) {
            $this->lines = $editable->lines->map(function ($line) {
                $price = $this->openCycle->priceFor($line->commodity_item_id, $line->unit_basis);

                return [
                    // A stable identifier (not the array position) for wire:key,
                    // so removing a line never confuses one line's state with another's.
                    'key' => (string) $line->id,
                    'price_id' => $price && $price->unit !== null ? (string) $price->id : '',
                    'custom_item_text' => $price && $price->unit !== null ? '' : ($line->custom_item_text ?? $line->commodityItem?->description ?? ''),
                    'quantity' => (string) (float) $line->quantity,
                    'unit_basis' => $line->unit_basis,
                ];
            })->all();
            $this->salary_deduction_authorized = (bool) $editable->salary_deduction_authorized;
        }

        if (empty($this->lines)) {
            $this->addLine();
        }
    }

    /**
     * A cycle currently accepting brand-new requests — used only to decide
     * whether the "apply" form should be offered, never to look up a
     * request the member already has once its cycle has moved on.
     */
    #[Computed]
    public function openCycle(): ?CommodityCycle
    {
        return CommodityCycle::query()
            ->where('status', CommodityCycle::STATUS_OPEN)
            ->where('request_deadline', '>=', now()->toDateString())
            ->latest('request_deadline')
            ->first();
    }

    /**
     * What members can pick: every item the Store Officer has priced for the
     * open cycle, in each priced unit (price id => price row).
     */
    #[Computed]
    public function pricedItems()
    {
        if (! $this->openCycle) {
            return collect();
        }

        return $this->openCycle->prices()
            ->with('commodityItem')
            ->whereNotNull('unit')
            ->whereHas('commodityItem', fn ($q) => $q->where('is_active', true))
            ->get()
            ->sortBy(fn ($price) => $price->label())
            ->keyBy('id');
    }

    protected function priceForLine(array $line): ?CommodityCyclePrice
    {
        return ($line['price_id'] ?? '') !== '' ? $this->pricedItems->get((int) $line['price_id']) : null;
    }

    /**
     * The request as it stands on the form: each line's amount, then the
     * subtotal, interest (markup), total payable and monthly deduction.
     */
    public function quote(): ?object
    {
        $cycle = $this->openCycle;
        if (! $cycle) {
            return null;
        }

        $amounts = [];
        $unpriced = 0;
        foreach ($this->lines as $i => $line) {
            $price = $this->priceForLine($line);
            $qty = is_numeric($line['quantity'] ?? null) ? max(0, (float) $line['quantity']) : 0;

            if ($price) {
                $amounts[$i] = round($qty * (float) $price->unit_price, 2);
            } elseif (trim((string) ($line['custom_item_text'] ?? '')) !== '') {
                $unpriced++;
            }
        }

        $quote = $cycle->quote(array_sum($amounts));
        $quote->lineAmounts = $amounts;
        $quote->unpricedLines = $unpriced;
        $quote->markupPct = $cycle->markupPctTotal();
        $quote->tenure = $cycle->tenure_months;
        $quote->moratorium = (int) $cycle->moratorium_months;

        return $quote;
    }

    /**
     * The request the member can still edit right now — only ever the one
     * tied to the currently open cycle, and only before requests close.
     */
    public function editableRequest(): ?CommodityRequest
    {
        $cycle = $this->openCycle;

        if (! $cycle) {
            return null;
        }

        return CommodityRequest::with('lines.commodityItem')
            ->where('commodity_cycle_id', $cycle->id)
            ->where('member_id', $this->member->id)
            ->where('status', CommodityRequest::STATUS_SUBMITTED)
            ->first();
    }

    /**
     * The member's most recent commodity request of any kind, regardless of
     * what has happened to its cycle since — this is what keeps their
     * priced totals, item list, and (once released) loan link visible after
     * the request window closes.
     */
    public function latestRequest(): ?CommodityRequest
    {
        return CommodityRequest::with(['lines.commodityItem', 'cycle', 'loan'])
            ->where('member_id', $this->member->id)
            ->latest('id')
            ->first();
    }

    public function addLine(): void
    {
        $this->lines[] = ['key' => (string) Str::uuid(), 'price_id' => '', 'custom_item_text' => '', 'quantity' => '', 'unit_basis' => ''];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);

        if (empty($this->lines)) {
            $this->addLine();
        }
    }

    protected function rules(): array
    {
        $rules = [
            'salary_deduction_authorized' => ['accepted'],
        ];

        foreach ($this->lines as $i => $line) {
            $rules["lines.{$i}.quantity"] = ['required', 'numeric', 'min:0.01', 'max:100000'];

            if (($line['price_id'] ?? '') !== '') {
                $rules["lines.{$i}.price_id"] = [Rule::in($this->pricedItems->keys()->map(fn ($id) => (string) $id)->all())];
            } else {
                $rules["lines.{$i}.custom_item_text"] = ['required', 'string', 'max:255'];
                $rules["lines.{$i}.unit_basis"] = ['required', 'string', 'max:100'];
            }
        }

        return $rules;
    }

    protected function messages(): array
    {
        return [
            'lines.*.price_id.in' => 'That item is no longer offered in this cycle. Please choose again.',
            'lines.*.custom_item_text.required' => 'Describe the item you need.',
            'lines.*.unit_basis.required' => 'Say what unit (e.g. carton, bag, 4 litres).',
        ];
    }

    public function submit(): void
    {
        $cycle = $this->openCycle;
        abort_unless($cycle, 400, 'There is no open commodity cycle to request against right now.');
        abort_if($this->member->hasActiveCommodityLoan(), 400, 'You must fully repay your existing commodity loan before requesting again.');

        $cleanLines = collect($this->lines)->filter(fn ($l) => trim((string) ($l['price_id'] ?? '')) !== '' || trim((string) ($l['custom_item_text'] ?? '')) !== '')->values()->all();

        if (empty($cleanLines)) {
            $this->addError('lines', 'Add at least one item to your request.');

            return;
        }

        $this->lines = $cleanLines;
        $validated = $this->validate();

        $editable = $this->editableRequest();

        DB::transaction(function () use ($cycle, $validated, $editable) {
            $request = $editable ?: CommodityRequest::create([
                'commodity_cycle_id' => $cycle->id,
                'member_id' => $this->member->id,
                'status' => CommodityRequest::STATUS_SUBMITTED,
            ]);

            $request->update(['salary_deduction_authorized' => $validated['salary_deduction_authorized']]);
            $request->lines()->delete();

            foreach ($this->lines as $line) {
                $price = $this->priceForLine($line);
                $quantity = round((float) $line['quantity'], 2);

                $request->lines()->create($price ? [
                    'commodity_item_id' => $price->commodity_item_id,
                    'quantity' => $quantity,
                    'unit_basis' => $price->unit,
                    'fixed_unit_price' => $price->unit_price,
                    'line_total' => round($quantity * (float) $price->unit_price, 2),
                ] : [
                    // "Other" item: priced by the Store Officer after requests close.
                    'custom_item_text' => trim($line['custom_item_text']),
                    'quantity' => $quantity,
                    'unit_basis' => trim($line['unit_basis']),
                ]);
            }

            $request->refreshTotals();
        });

        session()->flash('status', 'Your commodity request has been submitted.');
        $this->redirectRoute('commodities.request', navigate: true);
    }

    public function cancel(): void
    {
        $editable = $this->editableRequest();

        if ($editable) {
            $editable->lines()->delete();
            $editable->delete();
        }

        $this->reset(['lines', 'salary_deduction_authorized']);
        $this->addLine();
        session()->flash('status', 'Your commodity request has been withdrawn.');
        $this->redirectRoute('commodities.request', navigate: true);
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $editable = $this->editableRequest();
        $latest = $this->latestRequest();

        // Offer a fresh apply form only when there's nothing to edit and the
        // member's latest request (if any) doesn't already belong to the
        // currently open cycle — otherwise fall through to showing it.
        $offerFreshApply = ! $editable
            && $this->openCycle
            && ! $this->member->hasActiveCommodityLoan()
            && (! $latest || $latest->commodity_cycle_id !== $this->openCycle->id);

        return view('livewire.commodities.request-commodity', [
            'editable' => $editable,
            'latest' => $latest,
            'offerFreshApply' => $offerFreshApply,
            'quote' => ($editable || $offerFreshApply) ? $this->quote() : null,
        ]);
    }
}
