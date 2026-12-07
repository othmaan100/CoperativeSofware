<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">Commodity Store Inventory</h2>
    </x-slot>

    <div class="py-8 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('status'))
            <div class="bg-green-100 border border-green-300 text-green-800 rounded-md px-4 py-3 text-sm">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="bg-red-100 border border-red-300 text-red-800 rounded-md px-4 py-3 text-sm">{{ session('error') }}</div>
        @endif

        @if (! $cycle)
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6 text-sm text-gray-500">
                No commodity cycle uses the store inventory yet. Inventory starts with the next cycle the Secretary opens.
            </div>
        @else
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6 flex flex-wrap gap-6 items-end">
                <div>
                    <x-input-label for="cycleId" value="Cycle" />
                    <select id="cycleId" wire:model.live="cycleId" class="mt-1 block border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm text-sm">
                        @foreach ($cycles as $option)
                            <option value="{{ $option->id }}">{{ $option->name }} — {{ ucwords(str_replace('_', ' ', $option->status)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div><p class="text-sm text-gray-500">Good stock on hand</p><p class="font-semibold text-lg">{{ $totals->on_hand + 0 }} units</p></div>
                <div><p class="text-sm text-gray-500">Value of goods received</p><p class="font-semibold text-lg">₦{{ number_format($totals->received_value, 2) }}</p></div>
                <div><p class="text-sm text-gray-500">Damaged / spoilt</p><p class="font-semibold text-lg {{ $totals->damaged > 0 ? 'text-red-700' : '' }}">{{ $totals->damaged + 0 }} units</p></div>
                <div><p class="text-sm text-gray-500">Items short for requests</p><p class="font-semibold text-lg {{ $totals->short_items > 0 ? 'text-amber-700' : '' }}">{{ $totals->short_items }}</p></div>
                <a href="{{ route('commodities.cycles.show', $cycle) }}" wire:navigate class="ml-auto text-sm text-emerald-700 hover:underline">Open cycle &rarr;</a>
            </div>

            @if ($canManage)
                <div class="flex flex-wrap gap-2">
                    <x-primary-button wire:click="openForm('received')">Receive Goods</x-primary-button>
                    <x-secondary-button wire:click="openForm('damaged')">Record Damage</x-secondary-button>
                    <x-secondary-button wire:click="openForm('written_off')">Write Off / Return</x-secondary-button>
                    <x-secondary-button wire:click="openForm('adjustment')">Stock Count Adjustment</x-secondary-button>
                    <x-secondary-button wire:click="openCarryOver">Carry Leftovers to Next Cycle</x-secondary-button>
                </div>
            @else
                <p class="text-xs text-gray-500">You are viewing the store records. Only the Store Officer can record stock.</p>
            @endif

            <div class="bg-white dark:bg-gray-800 shadow rounded-lg overflow-x-auto">
                <div class="px-4 pt-4">
                    <a href="{{ route('commodities.inventory.print', ['cycle' => $cycle->id]) }}" target="_blank" class="inline-flex items-center px-3 py-2 rounded-md border border-gray-300 text-sm font-medium text-gray-700 hover:bg-gray-50" style="float: right">Print Stock Sheet</a>
                    <h3 class="font-semibold">Stock Status</h3>
                    <p class="text-xs text-gray-500">Good stock on hand = carried in + received ± adjustments − damaged − released − written off − carried out.</p>
                </div>
                <table class="min-w-full text-sm mt-3">
                    <thead class="bg-gray-50 dark:bg-gray-700 text-left text-xs uppercase text-gray-500">
                        <tr>
                            <th class="px-4 py-3">S/N</th>
                            <th class="px-4 py-3">Item</th>
                            <th class="px-3 py-3 text-right">Carried In</th>
                            <th class="px-3 py-3 text-right">Received</th>
                            <th class="px-3 py-3 text-right">Adjusted</th>
                            <th class="px-3 py-3 text-right">Damaged</th>
                            <th class="px-3 py-3 text-right">Released</th>
                            <th class="px-3 py-3 text-right">Written Off</th>
                            <th class="px-3 py-3 text-right">Carried Out</th>
                            <th class="px-3 py-3 text-right">On Hand</th>
                            <th class="px-3 py-3 text-right">Requested</th>
                            <th class="px-4 py-3 text-right">Still to Release</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                        @forelse ($status as $row)
                            <tr wire:key="status-{{ $row->key }}" class="{{ $row->shortfall > 0 ? 'bg-amber-50 dark:bg-amber-900/20' : '' }}">
                                <td class="px-4 py-2 text-gray-500">@serial($status)</td>
                                <td class="px-4 py-2">{{ $row->label }}</td>
                                <td class="px-3 py-2 text-right">{{ $row->carried_in + 0 }}</td>
                                <td class="px-3 py-2 text-right">{{ $row->received + 0 }}</td>
                                <td class="px-3 py-2 text-right">{{ $row->adjusted > 0 ? '+' : '' }}{{ $row->adjusted + 0 }}</td>
                                <td class="px-3 py-2 text-right {{ $row->damaged > 0 ? 'text-red-700' : '' }}">{{ $row->damaged + 0 }}</td>
                                <td class="px-3 py-2 text-right">{{ $row->released + 0 }}</td>
                                <td class="px-3 py-2 text-right">{{ $row->written_off + 0 }}</td>
                                <td class="px-3 py-2 text-right">{{ $row->carried_out + 0 }}</td>
                                <td class="px-3 py-2 text-right font-semibold">{{ $row->on_hand + 0 }}</td>
                                <td class="px-3 py-2 text-right">{{ $row->requested + 0 }}</td>
                                <td class="px-4 py-2 text-right">
                                    {{ $row->to_release + 0 }}
                                    @if ($row->shortfall > 0)
                                        <span class="block text-xs text-amber-700">Short by {{ $row->shortfall + 0 }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="12" class="px-4 py-6 text-center text-gray-500">No stock or requests in this cycle yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="bg-white dark:bg-gray-800 shadow rounded-lg overflow-x-auto">
                <div class="px-4 pt-4 flex flex-wrap items-end justify-between gap-3">
                    <h3 class="font-semibold">Inventory Activity</h3>
                    <div>
                        <x-input-label for="typeFilter" value="Show" />
                        <select id="typeFilter" wire:model.live="typeFilter" class="mt-1 block border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm text-sm">
                            <option value="">All activity</option>
                            @foreach (\App\Models\CommodityStockMovement::TYPES as $typeKey => $typeLabel)
                                <option value="{{ $typeKey }}">{{ $typeLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <table class="min-w-full text-sm mt-3">
                    <thead class="bg-gray-50 dark:bg-gray-700 text-left text-xs uppercase text-gray-500">
                        <tr>
                            <th class="px-4 py-3">S/N</th>
                            <th class="px-4 py-3">Date</th>
                            <th class="px-3 py-3">Activity</th>
                            <th class="px-3 py-3">Item</th>
                            <th class="px-3 py-3 text-right">Qty</th>
                            <th class="px-3 py-3">Details</th>
                            <th class="px-4 py-3">Recorded By</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                        @forelse ($movements as $movement)
                            <tr wire:key="move-{{ $movement->id }}">
                                <td class="px-4 py-2 text-gray-500">@serial($movements)</td>
                                <td class="px-4 py-2 whitespace-nowrap">{{ $movement->occurred_on->format('d M Y') }}</td>
                                <td class="px-3 py-2">{{ $movement->typeLabel() }}</td>
                                <td class="px-3 py-2">{{ $movement->itemLabel() }}</td>
                                <td class="px-3 py-2 text-right font-semibold {{ (float) $movement->quantity < 0 ? 'text-red-700' : 'text-green-700' }}">{{ (float) $movement->quantity > 0 ? '+' : '' }}{{ (float) $movement->quantity }}</td>
                                <td class="px-3 py-2 text-xs text-gray-600 dark:text-gray-400">
                                    @if ($movement->unit_cost !== null)
                                        <span class="block">₦{{ number_format((float) $movement->unit_cost, 2) }} per unit · ₦{{ number_format((float) $movement->unit_cost * abs((float) $movement->quantity), 2) }}</span>
                                    @endif
                                    @if ($movement->reference)
                                        <span class="block">Ref: {{ $movement->reference }}</span>
                                    @endif
                                    @if ($movement->request?->member)
                                        <span class="block">Member: {{ $movement->request->member->full_name }}</span>
                                    @endif
                                    @if ($movement->relatedCycle)
                                        <span class="block">{{ $movement->type === 'carried_out' ? 'To' : 'From' }}: {{ $movement->relatedCycle->name }}</span>
                                    @endif
                                    @if ($movement->note)
                                        <span class="block">{{ $movement->note }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-xs whitespace-nowrap">{{ $movement->recordedBy?->name }}<span class="block text-gray-500">{{ $movement->created_at->format('d M Y, g:i a') }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-6 text-center text-gray-500">No inventory activity recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="p-4">{{ $movements->links() }}</div>
            </div>
        @endif
    </div>

    @if ($cycle && in_array($mode, ['received', 'damaged', 'written_off', 'adjustment']))
        @php
            $titles = ['received' => 'Receive Goods into Store', 'damaged' => 'Record Damaged / Spoilt Goods', 'written_off' => 'Write Off / Return Goods', 'adjustment' => 'Stock Count Adjustment'];
            $hints = [
                'received' => 'Record goods delivered to the store for this cycle.',
                'damaged' => 'Good stock found damaged, spoilt or expired. It is taken out of good stock and kept on record.',
                'written_off' => 'Leftover goods returned to the supplier, sold off or otherwise leaving the store.',
                'adjustment' => 'Correct the stock after a physical count — add or remove units, and say why.',
            ];
        @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 px-4">
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 class="font-semibold text-lg mb-1">{{ $titles[$mode] }}</h3>
                <p class="text-xs text-gray-500 mb-4">{{ $hints[$mode] }} Cycle: {{ $cycle->name }}.</p>

                <div class="space-y-4">
                    @php
                        $onHandByKey = $status->pluck('on_hand', 'key');
                        $itemOptions = $skus->map(fn ($option, $key) => [
                            'id' => $key,
                            'label' => $option->label,
                            'stock' => (float) ($onHandByKey[$key] ?? 0),
                        ])->values();
                    @endphp
                    {{-- Searchable item picker: type to filter, ↑/↓ to move, Enter to choose, Esc to close. --}}
                    <div x-data="{
                            open: false,
                            search: '',
                            active: 0,
                            items: @js($itemOptions),
                            selected: $wire.entangle('sku'),
                            get filtered() {
                                const terms = this.search.toLowerCase().trim().split(/\s+/).filter(Boolean);
                                return terms.length ? this.items.filter(i => terms.every(t => i.label.toLowerCase().includes(t))) : this.items;
                            },
                            get selectedLabel() { return this.items.find(i => i.id === this.selected)?.label ?? ''; },
                            toggle() {
                                this.open = ! this.open;
                                if (this.open) { this.search = ''; this.active = 0; this.$nextTick(() => this.$refs.search.focus()); }
                            },
                            choose(item) { this.selected = item.id; this.open = false; this.$refs.button.focus(); },
                            moveActive(step) {
                                const max = this.filtered.length - 1;
                                this.active = Math.max(0, Math.min(max, this.active + step));
                                this.$nextTick(() => this.$refs.list.querySelector('[data-active=true]')?.scrollIntoView({ block: 'nearest' }));
                            },
                         }"
                         x-on:click.outside="open = false"
                         x-on:keydown.escape.stop="open = false"
                         class="relative">
                        <x-input-label value="Item" />
                        <button type="button" x-ref="button" x-on:click="toggle()"
                                class="mt-1 flex items-center justify-between w-full text-sm text-left border border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm px-3 py-2 bg-white">
                            <span x-text="selectedLabel || 'Search and choose an item...'" :class="{ 'text-gray-400': ! selectedLabel }"></span>
                            <svg class="w-4 h-4 text-gray-400 shrink-0 ml-2" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" /></svg>
                        </button>
                        <div x-show="open" x-transition.opacity class="absolute z-20 mt-1 w-full bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 rounded-md shadow-lg" style="display: none;">
                            <input type="text" x-ref="search" x-model="search" x-on:input="active = 0"
                                   x-on:keydown.arrow-down.prevent="moveActive(1)"
                                   x-on:keydown.arrow-up.prevent="moveActive(-1)"
                                   x-on:keydown.enter.prevent="filtered[active] && choose(filtered[active])"
                                   placeholder="Type to search — e.g. rice, kings oil, carton"
                                   class="block w-full text-sm border-0 border-b border-gray-200 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 rounded-t-md focus:ring-0">
                            <div x-ref="list" class="max-h-60 overflow-y-auto">
                                <template x-for="(item, index) in filtered" :key="item.id">
                                    <div x-on:click="choose(item)" x-on:mouseenter="active = index"
                                         :data-active="index === active"
                                         :class="index === active ? 'bg-emerald-50 dark:bg-gray-700' : ''"
                                         class="px-3 py-2 text-sm cursor-pointer flex justify-between gap-3">
                                        <span x-text="item.label"></span>
                                        <span class="text-xs text-gray-500 whitespace-nowrap" x-text="item.stock ? item.stock + ' in store' : ''"></span>
                                    </div>
                                </template>
                                <div x-show="filtered.length === 0" class="px-3 py-2 text-sm text-gray-500">No items match your search.</div>
                            </div>
                        </div>
                        <x-input-error :messages="$errors->get('sku')" class="mt-1" />
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        @if ($mode === 'adjustment')
                            <div>
                                <x-input-label for="direction" value="Adjustment" />
                                <select id="direction" wire:model="direction" class="mt-1 block w-full border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm text-sm">
                                    <option value="add">Add units (more found)</option>
                                    <option value="remove">Remove units (fewer found)</option>
                                </select>
                            </div>
                        @endif
                        <div>
                            <x-input-label for="quantity" value="Quantity" />
                            <x-text-input id="quantity" wire:model="quantity" type="number" step="0.01" min="0" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('quantity')" class="mt-1" />
                        </div>
                        @if ($mode === 'received')
                            <div>
                                <x-input-label for="unit_cost" value="Cost per unit (₦, optional)" />
                                <x-text-input id="unit_cost" wire:model="unit_cost" type="number" step="0.01" min="0" class="mt-1 block w-full" />
                                <x-input-error :messages="$errors->get('unit_cost')" class="mt-1" />
                            </div>
                        @endif
                        <div>
                            <x-input-label for="occurred_on" value="Date" />
                            <x-text-input id="occurred_on" wire:model="occurred_on" type="date" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('occurred_on')" class="mt-1" />
                        </div>
                    </div>

                    @if ($mode === 'received')
                        <div>
                            <x-input-label for="reference" value="Supplier / delivery note / invoice no. (optional)" />
                            <x-text-input id="reference" wire:model="reference" type="text" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('reference')" class="mt-1" />
                        </div>
                    @endif

                    <div>
                        <x-input-label for="note" :value="$mode === 'received' ? 'Note (optional)' : 'What happened?'" />
                        <textarea id="note" wire:model="note" rows="2" class="mt-1 block w-full border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm text-sm"></textarea>
                        <x-input-error :messages="$errors->get('note')" class="mt-1" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 mt-6">
                    <x-secondary-button wire:click="closeForm">Cancel</x-secondary-button>
                    <x-primary-button wire:click="record" wire:loading.attr="disabled">Save</x-primary-button>
                </div>
            </div>
        </div>
    @endif

    @if ($cycle && $mode === 'carry')
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 px-4">
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-2xl w-full p-6 max-h-[90vh] overflow-y-auto">
                <h3 class="font-semibold text-lg mb-1">Carry Leftovers to Next Cycle</h3>
                <p class="text-xs text-gray-500 mb-4">
                    Move good stock left in "{{ $cycle->name }}" into a later cycle, so it can be priced and released there.
                    Only carry what is truly left over — members in this cycle still waiting for goods can no longer be served from it.
                </p>

                <div class="space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="carryTargetId" value="Carry into" />
                            <select id="carryTargetId" wire:model="carryTargetId" class="mt-1 block w-full border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm text-sm">
                                @foreach ($carryTargets as $target)
                                    <option value="{{ $target->id }}">{{ $target->name }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('carryTargetId')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="carry_date" value="Date" />
                            <x-text-input id="carry_date" wire:model="occurred_on" type="date" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('occurred_on')" class="mt-1" />
                        </div>
                    </div>

                    <x-input-error :messages="$errors->get('carryQuantities')" class="mt-1" />
                    <table class="min-w-full text-sm">
                        <thead class="text-left text-xs uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-3">S/N</th><th class="py-2 pr-3">Item</th><th class="py-2 pr-3 text-right">On Hand</th><th class="py-2 pr-3 text-right">Still to Release</th><th class="py-2">Carry Over</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($status->filter(fn ($row) => $row->on_hand > 0) as $row)
                                <tr wire:key="carry-{{ $row->key }}">
                                    <td class="py-2 pr-3 text-gray-500">@serial()</td>
                                    <td class="py-2 pr-3">{{ $row->label }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $row->on_hand + 0 }}</td>
                                    <td class="py-2 pr-3 text-right {{ $row->to_release > 0 ? 'text-amber-700' : '' }}">{{ $row->to_release + 0 }}</td>
                                    <td class="py-2">
                                        <input type="number" step="0.01" min="0" wire:model="carryQuantities.{{ $row->key }}" class="w-28 text-right text-sm border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm">
                                        <x-input-error :messages="$errors->get('carryQuantities.'.$row->key)" class="mt-1" />
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-2 text-gray-500">No good stock left in this cycle.</td></tr>
                            @endforelse
                        </tbody>
                    </table>

                    <div>
                        <x-input-label for="carry_note" value="Note (optional)" />
                        <x-text-input id="carry_note" wire:model="note" type="text" class="mt-1 block w-full" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 mt-6">
                    <x-secondary-button wire:click="closeForm">Cancel</x-secondary-button>
                    <x-primary-button wire:click="carryOver" wire:loading.attr="disabled" wire:confirm="Carry these quantities into the selected cycle?">Carry Over</x-primary-button>
                </div>
            </div>
        </div>
    @endif
</div>
