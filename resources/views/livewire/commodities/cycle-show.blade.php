<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">{{ $cycle->name }}</h2>
    </x-slot>

    <div class="py-8 max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('status'))
            <div class="bg-green-100 border border-green-300 text-green-800 rounded-md px-4 py-3 text-sm">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="bg-red-100 border border-red-300 text-red-800 rounded-md px-4 py-3 text-sm">{{ session('error') }}</div>
        @endif

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6 flex flex-wrap gap-6 items-center">
            <div><p class="text-sm text-gray-500">Status</p><p class="font-semibold">{{ ucwords(str_replace('_', ' ', $cycle->status)) }}</p></div>
            <div>
                <p class="text-sm text-gray-500">Request Deadline</p>
                @if ($editingDeadline)
                    <form wire:submit="saveDeadline" class="mt-1 flex flex-wrap items-center gap-2">
                        <x-text-input type="date" wire:model="new_deadline" min="{{ now()->toDateString() }}" class="text-sm" />
                        <x-primary-button type="submit">Save</x-primary-button>
                        <x-secondary-button type="button" wire:click="cancelDeadline">Cancel</x-secondary-button>
                    </form>
                    <x-input-error :messages="$errors->get('new_deadline')" class="mt-1" />
                @else
                    <p class="font-semibold">
                        {{ $cycle->request_deadline->format('d M Y') }}
                        @can('manage_commodity_cycles')
                            @if ($cycle->status === 'open')
                                <button type="button" wire:click="editDeadline" class="ml-2 text-sm font-medium text-emerald-700 hover:underline">Extend / Change</button>
                            @endif
                        @endcan
                    </p>
                @endif
            </div>
            <div><p class="text-sm text-gray-500">Requests</p><p class="font-semibold">{{ $requests->count() }}</p></div>
            @if ($cycle->tenure_months)
                <div><p class="text-sm text-gray-500">Tenure / Moratorium</p><p class="font-semibold">{{ $cycle->tenure_months }} mo. / {{ $cycle->moratorium_months }} mo.</p></div>
            @endif
            <div><p class="text-sm text-gray-500">Markup</p><p class="font-semibold">{{ $cycle->markupPctTotal() }}% ({{ $cycle->markup_admin_pct }}% admin + {{ $cycle->markup_profit_pct }}% profit)</p></div>

            <a href="{{ route('commodities.cycles.print', $cycle) }}" target="_blank" class="inline-flex items-center px-3 py-2 rounded-md border border-gray-300 text-sm font-medium text-gray-700 hover:bg-gray-50">Print Request List</a>

            @if ($cycle->uses_inventory)
                @canany(['manage_commodity_inventory', 'view_commodity_inventory'])
                    <a href="{{ route('commodities.inventory', ['cycle' => $cycle->id]) }}" wire:navigate class="text-sm text-emerald-700 hover:underline">Store inventory &rarr;</a>
                @endcanany
            @endif

            @can('manage_commodity_cycles')
                @if ($cycle->status === 'open')
                    <x-danger-button wire:click="closeRequestsNow" wire:confirm="Close the request window now? Members will no longer be able to submit or edit requests." class="ml-auto">
                        Close Requests Now
                    </x-danger-button>
                @endif
            @endcan
        </div>

        @if ($cycle->uses_inventory && in_array($cycle->status, ['open', 'requests_closed']))
            @can('manage_commodity_cycles')
                <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6">
                    <h3 class="font-semibold mb-1">Repayment Terms</h3>
                    <p class="text-xs text-gray-500 mb-3">Members see their monthly deduction worked out from these when they apply.</p>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                        <div>
                            <x-input-label for="terms_tenure" value="Repayment period (months)" />
                            <x-text-input id="terms_tenure" wire:model="tenure_months" type="number" min="1" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('tenure_months')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="terms_moratorium" value="Months before deductions start" />
                            <x-text-input id="terms_moratorium" wire:model="moratorium_months" type="number" min="0" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('moratorium_months')" class="mt-1" />
                        </div>
                        <x-secondary-button wire:click="saveTerms">Save Terms</x-secondary-button>
                    </div>
                </div>
            @endcan
        @endif

        @if ($cycle->isPricingOpen())
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                    <h3 class="font-semibold">Item Prices for this Cycle</h3>
                    @can('price_commodity_cycle')
                        <x-secondary-button wire:click="copyPreviousPrices">Copy last cycle's prices</x-secondary-button>
                    @endcan
                </div>
                <p class="text-xs text-gray-500 mb-3">
                    The Store Officer fixes the price of each item per unit. Members can only pick priced items, and see their
                    total, interest and monthly deduction as they apply. Leave a price blank to not offer that item this cycle.
                    Changing a price updates requests already submitted.
                </p>

                @can('price_commodity_cycle')
                    {{-- Search, filter and keyboard navigation all run in the browser,
                         so prices typed but not yet saved are never lost while filtering. --}}
                    <div x-data="{
                            q: '',
                            show: 'all',
                            tick: 0,
                            rows() { return Array.from(this.$root.querySelectorAll('tr[data-label]')); },
                            priced(row) { return row.querySelector('input').value.trim() !== ''; },
                            visible(row) {
                                this.tick;
                                const terms = this.q.toLowerCase().trim().split(/\s+/).filter(Boolean);
                                if (terms.some(t => ! row.dataset.label.includes(t))) return false;
                                if (this.show === 'priced') return this.priced(row);
                                if (this.show === 'unpriced') return ! this.priced(row);
                                return true;
                            },
                            count(kind) {
                                this.tick; this.q; this.show;
                                const rows = this.rows();
                                if (kind === 'visible') return rows.filter(r => this.visible(r)).length;
                                if (kind === 'priced') return rows.filter(r => this.priced(r)).length;
                                return rows.length;
                            },
                            move(from, step) {
                                const inputs = this.rows().filter(r => this.visible(r)).map(r => r.querySelector('input'));
                                const next = inputs[inputs.indexOf(from) + step];
                                if (next) { next.focus(); next.select(); }
                            },
                         }"
                         x-on:input="tick++">
                        <div class="flex flex-wrap items-center gap-3 mb-3">
                            <div class="relative flex-1" style="min-width: 14rem;">
                                <input type="search" x-model="q" x-on:keydown.escape="q = ''" placeholder="Search items, brands or units — e.g. rice, kings oil, carton"
                                       class="block w-full text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm">
                            </div>
                            <div class="flex gap-1 text-xs">
                                @foreach (['all' => 'All', 'priced' => 'Priced', 'unpriced' => 'Not priced'] as $filterKey => $filterLabel)
                                    <button type="button" x-on:click="show = '{{ $filterKey }}'"
                                            :class="show === '{{ $filterKey }}' ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white dark:bg-gray-800 text-gray-600 border-gray-300'"
                                            class="px-3 py-1.5 rounded-full border">{{ $filterLabel }}</button>
                                @endforeach
                            </div>
                            <p class="text-xs text-gray-500">
                                Showing <span x-text="count('visible')"></span> of <span x-text="count('all')"></span>
                                · <span x-text="count('priced')"></span> priced
                            </p>
                        </div>

                        <div class="overflow-x-auto overflow-y-auto border border-gray-100 dark:border-gray-700 rounded-md" style="max-height: 60vh;">
                            <table class="min-w-full text-sm">
                                <thead class="text-left text-xs uppercase text-gray-500 bg-gray-50 dark:bg-gray-700 sticky top-0" style="z-index: 1;">
                                    <tr>
                                        <th class="py-2 px-3">S/N</th>
                                        <th class="py-2 px-3">Item</th>
                                        <th class="py-2 px-3">Unit</th>
                                        <th class="py-2 px-3">Price per unit (₦)</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    @forelse ($storeSkus as $key => $sku)
                                        <tr wire:key="sku-{{ $key }}" data-label="{{ mb_strtolower($sku->label) }}" x-show="visible($el)">
                                            <td class="py-2 px-3 text-gray-500">@serial($storeSkus)</td>
                                            <td class="py-2 px-3">{{ trim($sku->item->description.($sku->item->type_brand ? ' ('.$sku->item->type_brand.')' : '')) }}</td>
                                            <td class="py-2 px-3">{{ $sku->unit }}</td>
                                            <td class="py-2 px-3">
                                                <input type="number" step="0.01" min="0" wire:model="storePrices.{{ $key }}" placeholder="Not offered"
                                                       x-on:keydown.enter.prevent="move($el, 1)"
                                                       x-on:keydown.arrow-down.prevent="move($el, 1)"
                                                       x-on:keydown.arrow-up.prevent="move($el, -1)"
                                                       class="w-32 text-right text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm">
                                                <x-input-error :messages="$errors->get('storePrices.'.$key)" class="mt-1" />
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4" class="py-2 px-3 text-gray-500">No active catalogue items. Add items and their units in the Commodity Catalogue first.</td></tr>
                                    @endforelse
                                    <tr x-show="count('all') > 0 && count('visible') === 0" style="display: none;">
                                        <td colspan="4" class="py-4 px-3 text-center text-gray-500">No items match. <button type="button" x-on:click="q = ''; show = 'all'" class="text-emerald-600 hover:underline">Clear search</button></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2 mt-4">
                            <p class="text-xs text-gray-500">Tip: press <strong>Enter</strong> or <strong>↓ / ↑</strong> in a price box to move to the next or previous item.</p>
                            <x-primary-button wire:click="saveCyclePrices" wire:loading.attr="disabled">Save Prices</x-primary-button>
                        </div>
                    </div>
                @else
                    <div x-data="{ q: '', match(label) { return this.q.toLowerCase().trim().split(/\s+/).filter(Boolean).every(t => label.includes(t)); } }">
                        @if ($cycleItems->isNotEmpty())
                            <input type="search" x-model="q" placeholder="Search priced items..." class="mb-3 block w-full text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm">
                        @endif
                        <div class="overflow-x-auto overflow-y-auto" style="max-height: 60vh;">
                            <table class="w-full text-sm">
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    @forelse ($cycleItems as $item)
                                        <tr x-show="match(@js(mb_strtolower($item->label())))">
                                            <td class="py-1 text-gray-500">@serial($cycleItems)</td><td class="py-1">{{ $item->label() }}</td><td class="py-1 text-right">₦{{ number_format((float) $item->unit_price, 2) }}</td></tr>
                                    @empty
                                        <tr>
                                            <td class="py-1"></td><td class="py-1 text-gray-500">The Store Officer has not priced any items yet — members cannot request until they do.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endcan
            </div>
        @endif

        @can('set_loan_interest_rates')
            @if (in_array($cycle->status, ['open', 'requests_closed']))
                <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6">
                    <h3 class="font-semibold mb-3">Markup Rate</h3>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                        <div>
                            <x-input-label for="markup_admin_pct" value="Admin Charge (%)" />
                            <x-text-input id="markup_admin_pct" wire:model="markup_admin_pct" type="number" step="0.01" class="mt-1 block w-full" />
                        </div>
                        <div>
                            <x-input-label for="markup_profit_pct" value="Profit (%)" />
                            <x-text-input id="markup_profit_pct" wire:model="markup_profit_pct" type="number" step="0.01" class="mt-1 block w-full" />
                        </div>
                        <x-secondary-button wire:click="saveMarkup">Save Markup</x-secondary-button>
                    </div>
                </div>
            @endif
        @endcan

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6">
            <h3 class="font-semibold mb-3">Aggregated Demand {{ $cycle->status === 'requests_closed' ? '— Confirm Prices' : '(Market Sourcing Sheet)' }}</h3>

            @if ($cycle->status === 'requests_closed' && $cycle->uses_inventory)
                <p class="text-xs text-gray-500 mb-3">
                    Items priced while the cycle was open keep their price. Price any <strong>Other</strong> items members asked for
                    (they are added to the catalogue), or mark them unavailable, then send the cycle to the Auditor.
                </p>
            @endif

            @if ($cycle->status === 'requests_closed' && ! $cycle->uses_inventory)
                @can('price_commodity_cycle')
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
                        <div>
                            <x-input-label for="tenure_months" value="Tenure (months)" />
                            <x-text-input id="tenure_months" wire:model="tenure_months" type="number" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('tenure_months')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="moratorium_months" value="Moratorium (months)" />
                            <x-text-input id="moratorium_months" wire:model="moratorium_months" type="number" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('moratorium_months')" class="mt-1" />
                        </div>
                    </div>
                @endcan
            @endif

            <table class="w-full text-sm">
                <thead class="text-xs uppercase text-gray-500">
                    <tr>
                        <th class="py-1">S/N</th>
                        <th class="text-left py-1">Item</th>
                        <th class="text-right py-1">Total Qty</th>
                        <th class="text-right py-1">Requests</th>
                        @if ($cycle->status === 'requests_closed')
                            <th class="text-right py-1">Unit Price (₦)</th>
                            <th class="text-right py-1"></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($demand as $row)
                        @php $key = $row->key; @endphp
                        <tr class="border-b last:border-0" wire:key="demand-{{ $key }}">
                            <td class="py-1 text-gray-500">@serial($demand)</td>
                            <td class="py-1">{{ $row->label }}</td>
                            <td class="py-1 text-right">{{ rtrim(rtrim(number_format($row->total_quantity, 2), '0'), '.') }}</td>
                            <td class="py-1 text-right">{{ $row->request_count }}</td>
                            @if ($cycle->status === 'requests_closed')
                                @can('price_commodity_cycle')
                                    <td class="py-1 text-right">
                                        @if ($row->price)
                                            ₦{{ number_format((float) $row->price->unit_price, 2) }}
                                        @else
                                            <input type="number" step="0.01" wire:model="prices.{{ $key }}" class="w-28 text-right text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm" />
                                            <x-input-error :messages="$errors->get('prices.'.$key)" class="mt-1" />
                                        @endif
                                    </td>
                                    <td class="py-1 text-right">
                                        <button wire:click="removeDemandItem('{{ $key }}')" wire:confirm="Remove this item from the cycle for every member who requested it?" class="text-red-600 hover:underline text-xs">Unavailable</button>
                                    </td>
                                @endcan
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-2 text-gray-500">No items requested in this cycle.</td></tr>
                    @endforelse
                </tbody>
            </table>

            @if ($cycle->status === 'requests_closed')
                @can('price_commodity_cycle')
                    <div class="flex justify-end mt-4">
                        <x-primary-button wire:click="finalizePricing" wire:confirm="Finalize pricing? This locks prices and computes every member's total repayable." wire:loading.attr="disabled">
                            {{ $cycle->uses_inventory ? 'Finalize Prices & Send to Auditor' : 'Finalize Pricing' }}
                        </x-primary-button>
                    </div>
                @endcan
            @endif
        </div>

        @if ($cycle->status === 'priced')
            @can('verify_commodity_cycle')
                <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6">
                    <h3 class="font-semibold">Auditor: Verify Prices</h3>
                    <p class="text-xs text-gray-500 mb-3">
                        Check each unit price that was set. If a price is wrong, correct it here — every member's
                        totals are recalculated, and the original price is kept on record.
                    </p>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="text-left text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="py-2 pr-3">S/N</th>
                                    <th class="py-2 pr-3">Item</th>
                                    <th class="py-2 pr-3 text-right">Qty Requested</th>
                                    <th class="py-2 pr-3 text-right">Price Set</th>
                                    <th class="py-2 pl-6 pr-3">Verified Price (₦)</th>
                                    <th class="py-2 text-right">Value</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($cycleItems as $item)
                                    @php
                                        $entered = $auditPrices[$item->id] ?? '';
                                        $changed = is_numeric($entered) && abs((float) $entered - (float) $item->unit_price) >= 0.001;
                                        $qty = $item->quantityRequested();
                                    @endphp
                                    <tr wire:key="audit-{{ $item->id }}" class="{{ $changed ? 'bg-amber-50 dark:bg-amber-900/20' : '' }}">
                                        <td class="py-2 pr-3 text-gray-500">@serial($cycleItems)</td>
                                        <td class="py-2 pr-3">{{ $item->label() }}</td>
                                        <td class="py-2 pr-3 text-right">{{ $qty + 0 }}</td>
                                        <td class="py-2 pr-3 text-right">₦{{ number_format((float) $item->unit_price, 2) }}</td>
                                        <td class="py-2 pl-6 pr-3">
                                            <input type="number" step="0.01" min="0" wire:model.live.debounce.400ms="auditPrices.{{ $item->id }}"
                                                   class="w-32 text-right text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 rounded-md shadow-sm">
                                            @if ($changed)<span class="block text-xs text-amber-700">Corrected</span>@endif
                                            <x-input-error :messages="$errors->get('auditPrices.'.$item->id)" class="mt-1" />
                                        </td>
                                        <td class="py-2 text-right">₦{{ number_format($qty * (is_numeric($entered) ? (float) $entered : 0), 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="flex justify-end mt-4">
                        <x-primary-button wire:click="verify" wire:loading.attr="disabled" wire:confirm="Verify these prices? Any corrected price will update every member's totals.">Verify Prices</x-primary-button>
                    </div>
                </div>
            @endcan
        @endif

        @if ($cycle->status === 'auditor_verified' && ! $cycle->uses_inventory)
            @can('approve_commodity_cycle')
                <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6">
                    <h3 class="font-semibold">Store Officer: Verify Stock in Store</h3>
                    <p class="text-xs text-gray-500 mb-3">
                        Count what is physically in the store. Enter how many are in good condition, and how many are
                        damaged. Only good-condition items can be released, so if there are fewer than requested, members
                        are served in turn until the good stock runs out.
                    </p>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="text-left text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="py-2 pr-3">S/N</th>
                                    <th class="py-2 pr-3">Item</th>
                                    <th class="py-2 pr-3 text-right">Qty Requested</th>
                                    <th class="py-2 pr-3">Good Condition</th>
                                    <th class="py-2 pr-3">Damaged</th>
                                    <th class="py-2"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($cycleItems as $item)
                                    @php
                                        $requested = $item->quantityRequested();
                                        $good = $stockGood[$item->id] ?? '';
                                        $short = is_numeric($good) && (float) $good < $requested;
                                    @endphp
                                    <tr wire:key="stock-{{ $item->id }}" class="{{ $short ? 'bg-amber-50 dark:bg-amber-900/20' : '' }}">
                                        <td class="py-2 pr-3 text-gray-500">@serial($cycleItems)</td>
                                        <td class="py-2 pr-3">{{ $item->label() }}</td>
                                        <td class="py-2 pr-3 text-right">{{ $requested + 0 }}</td>
                                        <td class="py-2 pr-3">
                                            <input type="number" step="0.01" min="0" wire:model.live.debounce.400ms="stockGood.{{ $item->id }}"
                                                   class="w-24 text-right text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 rounded-md shadow-sm">
                                            <x-input-error :messages="$errors->get('stockGood.'.$item->id)" class="mt-1" />
                                        </td>
                                        <td class="py-2 pr-3">
                                            <input type="number" step="0.01" min="0" wire:model="stockDamaged.{{ $item->id }}"
                                                   class="w-24 text-right text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 rounded-md shadow-sm">
                                            <x-input-error :messages="$errors->get('stockDamaged.'.$item->id)" class="mt-1" />
                                        </td>
                                        <td class="py-2 text-xs text-amber-700">{{ $short ? 'Short by '.($requested - (float) $good) : '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="flex justify-end mt-4">
                        <x-primary-button wire:click="approve" wire:loading.attr="disabled" wire:confirm="Confirm these store quantities? Release will be limited to the good-condition stock.">Verify Stock</x-primary-button>
                    </div>
                </div>
            @endcan
        @endif

        @if (in_array($cycle->status, ['priced', 'auditor_verified', 'store_approved', 'chairman_authorized', 'active']) && $cycleItems->isNotEmpty())
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6">
                <h3 class="font-semibold mb-3">Item Prices &amp; Stock</h3>
                @php $canCorrectPrices = in_array($cycle->status, ['chairman_authorized', 'active']) && auth()->user()->can('price_commodity_cycle'); @endphp
                @if ($canCorrectPrices && ! $correctingPrices)
                    <div class="flex flex-wrap items-center gap-3 mb-3">
                        <x-secondary-button type="button" wire:click="startPriceCorrections">Correct Prices</x-secondary-button>
                        <p class="text-xs text-gray-500 flex-1" style="min-width: 16rem;">Store Officer: if any prices are wrong, correct them all at once. Members not yet released are re-priced; goods already released keep their loan. Releases then pause until the Chairman re-authorizes the cycle.</p>
                    </div>
                @endif
                @if ($canCorrectPrices && $correctingPrices)
                    <div class="rounded-md border border-amber-200 bg-amber-50 p-4 space-y-3 mb-3">
                        <p class="text-sm font-semibold text-amber-800">Correcting prices: enter the right unit price for every item that is wrong, then save them together.</p>
                        <p class="text-xs text-amber-700">Only members not yet released are re-priced. Items everyone has already collected cannot be changed here.</p>
                        <div>
                            <x-input-label for="correction_reason" value="Reason for the correction(s)" />
                            <x-text-input id="correction_reason" type="text" wire:model="correction_reason" class="mt-1 block w-full" placeholder="e.g. Prices were entered from the old market list; corrected from the supplier invoice" />
                            <x-input-error :messages="$errors->get('correction_reason')" class="mt-1" />
                            <x-input-error :messages="$errors->get('correctedPrices')" class="mt-1" />
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <x-primary-button type="button" wire:click="savePriceCorrections" wire:loading.attr="disabled" wire:confirm="Save these price corrections? Members not yet released will be re-priced and releases will pause until the Chairman re-authorizes the cycle.">Save {{ $changedCount }} Correction(s)</x-primary-button>
                            <x-secondary-button type="button" wire:click="cancelPriceCorrections">Cancel</x-secondary-button>
                        </div>
                    </div>
                @endif
                <div class="flex flex-wrap items-center gap-3 mb-3">
                    <x-text-input type="search" wire:model.live.debounce.300ms="itemSearch" placeholder="Search items, brand, unit or price…" class="block w-full text-sm" style="max-width: 20rem;" aria-label="Search item prices and stock" />
                    @if (trim($itemSearch) !== '')
                        <span class="text-sm text-gray-500">Showing {{ $shownItems->count() }} of {{ $cycleItems->count() }} item(s)</span>
                        <button type="button" wire:click="$set('itemSearch', '')" class="text-sm font-medium text-emerald-700 hover:underline">Clear</button>
                    @endif
                </div>                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="text-left text-xs uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-3">S/N</th>
                                <th class="py-2 pr-3">Item</th>
                                <th class="py-2 pr-3 text-right">Unit Price</th>
                                <th class="py-2 pr-3 text-right">Requested</th>
                                @if ($cycle->uses_inventory)
                                    <th class="py-2 pr-3 text-right">Released</th>
                                    <th class="py-2 pr-3 text-right">Still to Release</th>
                                    <th class="py-2 text-right">Good Stock in Store</th>
                                @else
                                    <th class="py-2 pr-3 text-right">Good in Store</th>
                                    <th class="py-2 pr-3 text-right">Damaged</th>
                                    <th class="py-2 pr-3 text-right">Released</th>
                                    <th class="py-2 text-right">Good Left</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($shownItems as $item)
                                <tr wire:key="summary-{{ $item->id }}">
                                    <td class="py-2 pr-3 text-gray-500">@serial($shownItems)</td>
                                    <td class="py-2 pr-3">{{ $item->label() }}</td>
                                    <td class="py-2 pr-3 text-right">
                                        @if ($canCorrectPrices && $correctingPrices && isset($correctable[$item->id]))
                                            @php $entered = $correctedPrices[$item->id] ?? ''; $isChanged = is_numeric($entered) && abs(round((float) $entered, 2) - (float) $item->unit_price) >= 0.005; @endphp
                                            <x-text-input type="number" step="0.01" min="0.01" wire:model.live.debounce.400ms="correctedPrices.{{ $item->id }}" class="block ml-auto text-right text-sm" style="width: 9rem;{{ $isChanged ? ' border-color: #f59e0b;' : '' }}" aria-label="Correct price of {{ $item->label() }}" />
                                            <span class="block text-xs {{ $isChanged ? 'text-amber-700 font-semibold' : 'text-gray-500' }}">{{ $isChanged ? 'was' : 'now' }} ₦{{ number_format((float) $item->unit_price, 2) }}</span>
                                            <x-input-error :messages="$errors->get('correctedPrices.'.$item->id)" class="mt-1" />
                                        @else
                                            ₦{{ number_format((float) $item->unit_price, 2) }}
                                            @if ($canCorrectPrices && $correctingPrices)
                                                <span class="block text-xs text-gray-500">All released</span>
                                            @endif
                                        @endif
                                        @if ($item->wasRevisedByAuditor())
                                            <span class="block text-xs text-amber-700">Auditor corrected from ₦{{ number_format((float) $item->original_unit_price, 2) }}</span>
                                        @endif
                                    </td>
                                    <td class="py-2 pr-3 text-right">{{ $item->quantityRequested() + 0 }}</td>
                                    @if ($cycle->uses_inventory)
                                        @php
                                            $pendingQty = (float) $item->lines()->whereHas('request', fn ($q) => $q->where('status', 'priced'))->sum('quantity');
                                            $onHand = $item->stockOnHand();
                                        @endphp
                                        <td class="py-2 pr-3 text-right">{{ $item->quantityReleased() + 0 }}</td>
                                        <td class="py-2 pr-3 text-right">{{ $pendingQty + 0 }}</td>
                                        <td class="py-2 text-right {{ $onHand < $pendingQty ? 'text-amber-700 font-semibold' : '' }}">{{ $onHand + 0 }}</td>
                                    @else
                                        <td class="py-2 pr-3 text-right">{{ $item->quantity_in_store !== null ? (float) $item->quantity_in_store : '—' }}</td>
                                        <td class="py-2 pr-3 text-right">{{ $item->quantity_damaged !== null ? (float) $item->quantity_damaged : '—' }}</td>
                                        <td class="py-2 pr-3 text-right">{{ $item->quantityReleased() + 0 }}</td>
                                        <td class="py-2 text-right">{{ $item->quantityAvailable() !== null ? $item->quantityAvailable() + 0 : '—' }}</td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="8" class="py-4 text-center text-gray-500">No items match "{{ $itemSearch }}".</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if ($priceCorrections->isNotEmpty())
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6">
                <h3 class="font-semibold mb-1">Price Corrections After Authorization</h3>
                @if (in_array($cycle->status, ['auditor_verified', 'store_approved']) && ! $cycle->chairman_authorized_at)
                    <p class="text-sm text-amber-700 mb-3">Releases are paused until the Chairman re-authorizes this cycle with the corrected prices.</p>
                @endif
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="text-left text-xs uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-3">S/N</th>
                                <th class="py-2 pr-3">Date</th>
                                <th class="py-2 pr-3">Item</th>
                                <th class="py-2 pr-3 text-right">Old Price</th>
                                <th class="py-2 pr-3 text-right">New Price</th>
                                <th class="py-2 pr-3 text-right">Members Re-priced</th>
                                <th class="py-2 pr-3">Reason</th>
                                <th class="py-2">By</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($priceCorrections as $correction)
                                @php $p = $correction->properties ?? []; @endphp
                                <tr wire:key="correction-{{ $correction->id }}">
                                    <td class="py-2 pr-3 text-gray-500">@serial($priceCorrections)</td>
                                    <td class="py-2 pr-3 whitespace-nowrap">{{ $correction->created_at?->format('d M Y H:i') }}</td>
                                    <td class="py-2 pr-3">{{ $p['item'] ?? '' }}</td>
                                    <td class="py-2 pr-3 text-right">₦{{ number_format((float) ($p['old_price'] ?? 0), 2) }}</td>
                                    <td class="py-2 pr-3 text-right font-semibold">₦{{ number_format((float) ($p['new_price'] ?? 0), 2) }}</td>
                                    <td class="py-2 pr-3 text-right">{{ count($p['members_repriced'] ?? []) }}</td>
                                    <td class="py-2 pr-3">{{ $p['reason'] ?? '' }}</td>
                                    <td class="py-2">{{ $correction->causer_name }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @php $canAuthorize = $cycle->status === ($cycle->uses_inventory ? 'auditor_verified' : 'store_approved') && auth()->user()->can('authorize_commodity_cycle'); @endphp
        @if ($canAuthorize || $cycle->auditor_verified_at || $cycle->store_approved_at || $cycle->chairman_authorized_at)
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6 flex flex-wrap gap-4 items-center">
                @if ($canAuthorize)
                    <x-primary-button wire:click="authorize_" wire:confirm="Authorize this cycle? Goods can then be released to members.">Chairman: Authorize Cycle</x-primary-button>
                @endif
                <span class="text-sm text-gray-500">
                    @if ($cycle->auditor_verified_at) Prices verified {{ $cycle->auditor_verified_at->format('d M Y') }}. @endif
                    @if ($cycle->store_approved_at) Stock verified {{ $cycle->store_approved_at->format('d M Y') }}. @endif
                    @if ($cycle->chairman_authorized_at) Authorized {{ $cycle->chairman_authorized_at->format('d M Y') }}. @endif
                </span>
            </div>
        @endif

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-700 text-left text-xs uppercase text-gray-500">
                    <tr>
                        <th class="px-4 py-3">S/N</th>
                        <th class="px-4 py-3">Member</th>
                        <th class="px-4 py-3">Staff No.</th>
                        <th class="px-4 py-3 text-right">Subtotal</th>
                        <th class="px-4 py-3 text-right">Total Repayable</th>
                        <th class="px-4 py-3 text-right">Installment</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($requests as $request)
                        <tr wire:key="req-{{ $request->id }}">
                            <td class="px-4 py-3 text-gray-500">@serial($requests)</td>
                            <td class="px-4 py-3">{{ $request->member->full_name }}</td>
                            <td class="px-4 py-3 font-mono whitespace-nowrap">{{ $request->member->staff_id }}</td>
                            <td class="px-4 py-3 text-right">
                                {{ $request->commodity_subtotal !== null ? '₦'.number_format((float) $request->commodity_subtotal, 2) : '—' }}
                                @if (in_array($request->status, ['active', 'not_supplied']) && abs($request->requestedSubtotal() - (float) $request->commodity_subtotal) > 0.001)
                                    <span class="block text-xs text-gray-500">of ₦{{ number_format($request->requestedSubtotal(), 2) }} requested</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">{{ $request->total_repayable !== null ? '₦'.number_format((float) $request->total_repayable, 2) : '—' }}</td>
                            <td class="px-4 py-3 text-right">{{ $request->monthly_installment !== null ? '₦'.number_format((float) $request->monthly_installment, 2) : '—' }}</td>
                            <td class="px-4 py-3">
                                @if ($request->status === 'active')
                                    <span class="text-green-700">Released — {{ $request->loan?->loan_no }}</span>
                                    @if ($request->lines->contains(fn ($line) => $line->wasShortSupplied()))
                                        <span class="block text-xs text-amber-700">Part-supplied</span>
                                    @endif
                                @elseif ($request->status === 'not_supplied')
                                    <span class="text-red-700">Not supplied — nothing in stock</span>
                                @else
                                    {{ ucfirst($request->status) }}
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                @can('release_commodity_goods')
                                    @if ($request->status === 'priced' && in_array($cycle->status, ['chairman_authorized', 'active']))
                                        <button wire:click="openRelease({{ $request->id }})" class="text-emerald-600 hover:underline">Release Goods</button>
                                    @endif
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="px-4 py-6 text-center text-gray-500">No requests submitted.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($releaseRequest)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 px-4">
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-3xl w-full p-6 max-h-[90vh] overflow-y-auto">
                <h3 class="font-semibold text-lg">Release Goods — {{ $releaseRequest->member->full_name }} <span class="text-sm font-normal text-gray-500">(Staff No. {{ $releaseRequest->member->staff_id }})</span></h3>
                <p class="text-xs text-gray-500 mb-4">
                    Hand over only items that are available, undamaged and in good condition. Enter the quantity you are
                    releasing; if it is less than requested, say why. Only items released are charged to the member's loan.
                </p>

                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="text-left text-xs uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-3">S/N</th>
                                <th class="py-2 pr-3">Item</th>
                                <th class="py-2 pr-3 text-right">Requested</th>
                                <th class="py-2 px-3 text-right whitespace-nowrap">Good Stock Left</th>
                                <th class="py-2 px-3 text-right whitespace-nowrap">Unit Price</th>
                                <th class="py-2 px-3">Qty Released</th>
                                <th class="py-2 pl-3 text-right">Value</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($releaseRequest->lines as $line)
                                @php
                                    $qty = $releaseQuantities[$line->id] ?? '';
                                    $value = is_numeric($qty) ? (float) $qty * (float) $line->fixed_unit_price : 0;
                                    $none = is_numeric($qty) && (float) $qty === 0.0;
                                    $short = is_numeric($qty) && (float) $qty < (float) $line->quantity;
                                    $left = $releaseAvailable[$line->id] ?? null;
                                @endphp
                                <tr wire:key="release-line-{{ $line->id }}" class="{{ $none ? 'bg-red-50 dark:bg-red-900/20' : ($short ? 'bg-amber-50 dark:bg-amber-900/20' : '') }}">
                                    <td class="py-2 pr-3 text-gray-500">@serial($releaseRequest->lines)</td>
                                    <td class="py-2 pr-3">{{ $line->label() }}<span class="block text-xs text-gray-500">{{ $line->unit_basis }}</span></td>
                                    <td class="py-2 pr-3 text-right">{{ (float) $line->quantity }}</td>
                                    <td class="py-2 px-3 text-right {{ $left !== null && $left < (float) $line->quantity ? 'text-amber-700 font-semibold' : '' }}">{{ $left === null ? '—' : $left + 0 }}</td>
                                    <td class="py-2 px-3 text-right whitespace-nowrap">₦{{ number_format((float) $line->fixed_unit_price, 2) }}</td>
                                    <td class="py-2 pr-3">
                                        <div class="flex items-center gap-2">
                                            <input type="number" step="0.01" min="0" max="{{ $left === null ? (float) $line->quantity : min((float) $line->quantity, $left) }}"
                                                   wire:model.live.debounce.300ms="releaseQuantities.{{ $line->id }}"
                                                   class="w-24 text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 rounded-md shadow-sm">
                                            <button type="button" wire:click="markNotInStock({{ $line->id }})" class="text-xs text-red-700 hover:underline whitespace-nowrap">Not in stock</button>
                                            <button type="button" wire:click="markDamaged({{ $line->id }})" class="text-xs text-red-700 hover:underline whitespace-nowrap">Damaged</button>
                                        </div>
                                        <x-input-error :messages="$errors->get('releaseQuantities.'.$line->id)" class="mt-1" />
                                        @if ($short)
                                            <select wire:model.live="releaseReasons.{{ $line->id }}" class="mt-1 text-xs border-gray-300 dark:bg-gray-700 dark:border-gray-600 rounded-md shadow-sm">
                                                <option value="">Reason for shortfall...</option>
                                                @foreach (\App\Models\CommodityRequestLine::SHORTFALL_REASONS as $reasonKey => $reasonLabel)
                                                    <option value="{{ $reasonKey }}">{{ $reasonLabel }}</option>
                                                @endforeach
                                            </select>
                                            <x-input-error :messages="$errors->get('releaseReasons.'.$line->id)" class="mt-1" />
                                        @endif
                                    </td>
                                    <td class="py-2 pl-3 text-right whitespace-nowrap">{{ $none ? 'Not released' : '₦'.number_format($value, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm border-t pt-4">
                    <div><p class="text-gray-500">Requested</p><p class="font-semibold">₦{{ number_format($releasePreview->requested, 2) }}</p></div>
                    <div><p class="text-gray-500">Released</p><p class="font-semibold">₦{{ number_format($releasePreview->subtotal, 2) }}</p></div>
                    <div><p class="text-gray-500">Loan (incl. {{ $cycle->markupPctTotal() }}% markup)</p><p class="font-semibold text-emerald-700">₦{{ number_format($releasePreview->total, 2) }}</p></div>
                    <div><p class="text-gray-500">Monthly Installment</p><p class="font-semibold">₦{{ number_format($releasePreview->installment, 2) }}</p></div>
                </div>

                @if ($releasePreview->subtotal <= 0)
                    <p class="mt-3 text-sm text-red-700">Nothing is being released. Confirming will close this request as not supplied — no loan will be created.</p>
                @endif

                <div class="flex justify-end gap-2 mt-6">
                    <x-secondary-button wire:click="closeRelease">Cancel</x-secondary-button>
                    <x-primary-button wire:click="confirmRelease" wire:loading.attr="disabled"
                        wire:confirm="{{ $releasePreview->subtotal > 0 ? 'Release these goods? This creates a loan of ₦'.number_format($releasePreview->total, 2).' and starts the repayment schedule.' : 'Close this request as not supplied? No loan will be created.' }}">
                        {{ $releasePreview->subtotal > 0 ? 'Confirm Release' : 'Close as Not Supplied' }}
                    </x-primary-button>
                </div>
            </div>
        </div>
    @endif
</div>
