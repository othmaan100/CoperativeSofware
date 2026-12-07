<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">Withdrawal Requests</h2>
    </x-slot>

    <div class="py-8 max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-4">
        @if (session('status'))
            <div class="bg-green-100 border border-green-300 text-green-800 rounded-md px-4 py-3 text-sm">{{ session('status') }}</div>
        @endif

        <div class="flex flex-wrap items-center gap-2 text-sm">
            @foreach (['pending' => 'Pending Review', 'disbursement' => 'Awaiting Disbursement', 'history' => 'History'] as $key => $label)
                <button wire:click="setTab('{{ $key }}')" class="px-3 py-1.5 rounded-full border {{ $tab === $key ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white dark:bg-gray-800 text-gray-600 border-gray-300' }}">{{ $label }}</button>
            @endforeach
            <x-secondary-button wire:click="export" class="ml-auto">Export CSV</x-secondary-button>
        </div>

        @if ($tab === 'history')
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-4 flex items-end gap-4 flex-wrap">
                <div>
                    <x-input-label for="dateFrom" value="From" />
                    <x-text-input id="dateFrom" wire:model.live="dateFrom" type="date" class="mt-1 block" />
                </div>
                <div>
                    <x-input-label for="dateTo" value="To" />
                    <x-text-input id="dateTo" wire:model.live="dateTo" type="date" class="mt-1 block" />
                </div>
                @if ($dateFrom !== '' || $dateTo !== '')
                    <x-secondary-button wire:click="clearDates">Clear dates</x-secondary-button>
                @endif
                <p class="text-xs text-gray-500 w-full">Filters by the date each request was finished — disbursed, rejected or declined.</p>
            </div>
        @endif

        @php($selecting = ($tab === 'disbursement' && $canDisburse) || $tab === 'pending')

        @if ($selecting && $awaitingCount > 0)
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-4 flex flex-wrap items-center gap-3 text-sm">
                @if ($batch->isNotEmpty())
                    <p><span class="font-semibold">{{ $batch->count() }}</span> selected — total <span class="font-semibold">₦{{ number_format($batchTotal, 2) }}</span></p>
                    <button type="button" wire:click="clearSelection" class="text-gray-600 hover:underline">Clear selection</button>
                @else
                    @if ($tab === 'pending')
                        <p class="text-gray-500">Tick requests to reject several at once with one reason. Review each request on its own to endorse it.</p>
                    @else
                        <p class="text-gray-500">Tick requests to disburse several at once, or use <span class="font-medium">Mark Disbursed</span> on a single row.</p>
                    @endif
                @endif
                @if ($batch->count() < $awaitingCount)
                    <button type="button" wire:click="selectAllAwaiting" class="text-emerald-700 hover:underline">Select all {{ $awaitingCount }} {{ $tab === 'pending' ? 'pending review' : 'awaiting disbursement' }}</button>
                @endif
                @if ($tab === 'pending')
                    <x-danger-button wire:click="openBatchReject" class="ml-auto" :disabled="$batch->isEmpty()">Reject Selected ({{ $batch->count() }})</x-danger-button>
                @else
                    <x-primary-button wire:click="openBatchDisburse" class="ml-auto" :disabled="$batch->isEmpty()">Disburse Selected ({{ $batch->count() }})</x-primary-button>
                @endif
            </div>
        @endif

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-700 text-left text-xs uppercase text-gray-500">
                    <tr>
                        @if ($selecting)
                            <th class="px-4 py-3">
                                <input type="checkbox" aria-label="Select all on this page" class="rounded border-gray-300 text-emerald-600" style="width: 20px; height: 20px"
                                    wire:click="togglePage(@js($pageIds))" @checked($pageIds !== [] && count(array_diff($pageIds, $selected)) === 0)>
                            </th>
                        @endif
                        <th class="px-4 py-3">S/N</th>
                        <th class="px-4 py-3">Member</th>
                        <th class="px-4 py-3">Staff No.</th>
                        <th class="px-4 py-3">Type</th>
                        <th class="px-4 py-3">Savings Account</th>
                        <th class="px-4 py-3">Bank Details</th>
                        <th class="px-4 py-3 text-right">Requested</th>
                        <th class="px-4 py-3 text-right">Approved</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Dates</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($requests as $req)
                        <tr wire:key="wd-{{ $req->id }}" class="{{ in_array((string) $req->id, $selected, true) ? 'bg-emerald-50 dark:bg-gray-700' : '' }}">
                            @if ($selecting)
                                <td class="px-4 py-3">
                                    <input type="checkbox" value="{{ $req->id }}" wire:model.live="selected" aria-label="Select {{ $req->member->full_name }}"
                                        class="rounded border-gray-300 text-emerald-600" style="width: 20px; height: 20px">
                                </td>
                            @endif
                            <td class="px-4 py-3 text-gray-500">@serial($requests)</td>
                            <td class="px-4 py-3">
                                {{ $req->member->full_name }}
                                @if ($req->isForNextOfKin())
                                    <div class="text-xs text-gray-500">Paid to NOK: {{ $req->account_name }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-mono whitespace-nowrap">{{ $req->member->staff_id }}</td>
                            <td class="px-4 py-3">
                                @if ($req->isComplete())
                                    <span class="text-red-600 font-medium">Complete{{ $req->isForNextOfKin() ? ' — Next of Kin' : '' }}</span>
                                @else
                                    Partial
                                @endif
                            </td>
                            <td class="px-4 py-3">{{ $req->account->product->name }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <div class="font-medium">{{ $req->bank_name ?: '—' }}</div>
                                <div class="font-mono">{{ $req->account_number ?: '—' }}</div>
                                <div class="text-xs text-gray-500">{{ $req->account_name }}</div>
                            </td>
                            <td class="px-4 py-3 text-right">₦{{ number_format((float) $req->requested_amount, 2) }}</td>
                            <td class="px-4 py-3 text-right">{{ $req->approved_amount ? '₦'.number_format((float) $req->approved_amount, 2) : '—' }}</td>
                            <td class="px-4 py-3">
                                {{ ucwords(str_replace('_', ' ', $req->status)) }}
                                @if ($req->is_legacy_import)
                                    <div class="text-xs text-gray-500">Imported record</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">
                                @include('livewire.partials.withdrawal-dates', ['req' => $req])
                            </td>
                            <td class="px-4 py-3 text-right space-x-2">
                                @if ($tab === 'pending')
                                    <button wire:click="openReview({{ $req->id }})" class="text-emerald-600 hover:underline">Review</button>
                                    <button wire:click="openReject({{ $req->id }})" class="text-red-700 hover:underline">Reject</button>
                                @elseif ($tab === 'disbursement')
                                    <button wire:click="disburse({{ $req->id }})" wire:confirm="Confirm funds have been disbursed?" class="text-green-700 hover:underline">Mark Disbursed</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $selecting ? 12 : 11 }}" class="px-4 py-6 text-center text-gray-500">No requests in this view.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $requests->links() }}
    </div>

    @if ($confirmingBatch && $batch->isNotEmpty())
        @php($rejecting = $batchAction === 'reject')
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 px-4">
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-2xl w-full p-6">
                <h3 class="font-semibold text-lg mb-1">{{ $rejecting ? 'Reject' : 'Disburse' }} {{ $batch->count() }} {{ \Illuminate\Support\Str::plural('Withdrawal', $batch->count()) }}</h3>
                <p class="text-sm text-gray-500 mb-4">
                    @if ($rejecting)
                        Each request below will be rejected with the reason you give, which the member will see. Nothing is paid out.
                    @else
                        Confirm the funds below have been paid. Each request is posted to the member's savings ledger and the member is notified. Complete withdrawals suspend the membership, as with a single disbursement.
                    @endif
                </p>

                <div class="overflow-x-auto overflow-y-auto border border-gray-200 dark:border-gray-700 rounded-md" style="max-height: 50vh">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 dark:bg-gray-700 text-left text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-3 py-2">S/N</th>
                                <th class="px-3 py-2">Member</th>
                                <th class="px-3 py-2">Bank Details</th>
                                <th class="px-3 py-2 text-right">Amount</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($batch as $item)
                                <tr wire:key="batch-{{ $item->id }}">
                                    <td class="px-3 py-2 text-gray-500">{{ $loop->iteration }}</td>
                                    <td class="px-3 py-2">
                                        {{ $item->member->full_name }} <span class="font-mono text-xs text-gray-500">{{ $item->member->staff_id }}</span>
                                        @if ($item->isComplete())
                                            <span class="block text-xs text-red-600">Complete withdrawal{{ $item->isForNextOfKin() ? ' — Next of Kin' : '' }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 whitespace-nowrap">{{ $item->bank_name }} · <span class="font-mono">{{ $item->account_number }}</span><span class="block text-xs text-gray-500">{{ $item->account_name }}</span></td>
                                    <td class="px-3 py-2 text-right whitespace-nowrap">₦{{ number_format((float) ($item->approved_amount ?? $item->requested_amount), 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="font-semibold border-t-2 border-gray-200 dark:border-gray-700">
                                <td colspan="3" class="px-3 py-2">Total</td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">₦{{ number_format($batchTotal, 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                @if ($rejecting)
                    <div class="mt-4">
                        <x-input-label for="batch_note" value="Reason for rejecting (required)" />
                        <textarea id="batch_note" wire:model="batch_note" rows="2" class="mt-1 block w-full border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm"></textarea>
                        <x-input-error :messages="$errors->get('batch_note')" class="mt-1" />
                    </div>
                @endif

                <div class="flex justify-end gap-2 mt-6">
                    <x-secondary-button wire:click="closeBatchDisburse">Cancel</x-secondary-button>
                    @if ($rejecting)
                        <x-danger-button wire:click="rejectSelected" wire:loading.attr="disabled">Reject {{ $batch->count() }} {{ \Illuminate\Support\Str::plural('Request', $batch->count()) }}</x-danger-button>
                    @else
                        <x-primary-button wire:click="disburseSelected" wire:loading.attr="disabled">Confirm Disbursement of ₦{{ number_format($batchTotal, 2) }}</x-primary-button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    @if ($activeRequest && $mode === 'review')
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 px-4">
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 class="font-semibold text-lg mb-1">Review Withdrawal</h3>
                <p class="text-sm text-gray-500 mb-4">
                    {{ $activeRequest->member->full_name }} (Staff No. {{ $activeRequest->member->staff_id }}) — Available ₦{{ number_format($activeRequest->account->availableBalance($activeRequest->id), 2) }}
                    (of ₦{{ number_format((float) $activeRequest->account->balance, 2) }} balance)
                    @if ($activeRequest->requested_at)
                        <span class="block">Requested on {{ $activeRequest->requested_at->format('d M Y, g:i a') }}</span>
                    @endif
                </p>

                <div class="space-y-4">
                    <div>
                        <x-input-label for="approved_amount" value="Approved Amount (₦)" />
                        <x-text-input id="approved_amount" wire:model="approved_amount" type="number" step="0.01" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('approved_amount')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="treasurer_note" value="Note" />
                        <textarea id="treasurer_note" wire:model="treasurer_note" rows="2" class="mt-1 block w-full border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm"></textarea>
                        <x-input-error :messages="$errors->get('treasurer_note')" class="mt-1" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 mt-6">
                    <x-secondary-button wire:click="closeModal">Cancel</x-secondary-button>
                    <x-primary-button wire:click="approve" wire:loading.attr="disabled">Endorse to Chairman</x-primary-button>
                </div>
            </div>
        </div>
    @endif

    @if ($activeId && $mode === 'reject')
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 px-4">
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 class="font-semibold text-lg mb-4">Reject Withdrawal</h3>
                <x-input-label for="treasurer_note" value="Reason" />
                <textarea id="treasurer_note" wire:model="treasurer_note" rows="3" class="mt-1 block w-full border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm"></textarea>
                <x-input-error :messages="$errors->get('treasurer_note')" class="mt-1" />
                <div class="flex justify-end gap-2 mt-6">
                    <x-secondary-button wire:click="closeModal">Cancel</x-secondary-button>
                    <x-danger-button wire:click="reject" wire:loading.attr="disabled">Confirm Rejection</x-danger-button>
                </div>
            </div>
        </div>
    @endif
</div>
