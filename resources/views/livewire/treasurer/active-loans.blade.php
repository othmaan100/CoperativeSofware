<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">Active Loans</h2>
    </x-slot>

    <div class="py-8 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <p class="text-sm text-gray-500">Every member's running loan — cash loans and commodity loans — with what is still owed. Loan applications still being processed are on <a href="{{ route('treasurer.loans') }}" wire:navigate class="text-emerald-700 hover:underline">Loan Applications</a>.</p>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            @foreach ([['Cash Loans', 'Regular, Emergency and other non-commodity loans', $cash], ['Commodity Loans', 'Goods released through commodity cycles', $commodity]] as [$title, $hint, $t])
                <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-4">
                    <p class="text-xs uppercase text-gray-500">{{ $title }}</p>
                    <p class="text-xl font-semibold">{{ number_format($t->count) }} {{ \Illuminate\Support\Str::plural('loan', $t->count) }}</p>
                    <p class="text-sm">Outstanding <span class="font-semibold text-red-700">₦{{ number_format($t->outstanding, 2) }}</span></p>
                    <p class="text-xs text-gray-500">Principal ₦{{ number_format($t->principal, 2) }} · Repaid ₦{{ number_format($t->repaid, 2) }}</p>
                    <p class="text-xs text-gray-500">{{ $hint }}</p>
                </div>
            @endforeach
            <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-4">
                <p class="text-xs uppercase text-gray-500">All Active Loans</p>
                <p class="text-xl font-semibold">{{ number_format($cash->count + $commodity->count) }} {{ \Illuminate\Support\Str::plural('loan', $cash->count + $commodity->count) }}</p>
                <p class="text-sm">Outstanding <span class="font-semibold text-red-700">₦{{ number_format($cash->outstanding + $commodity->outstanding, 2) }}</span></p>
                <p class="text-xs text-gray-500">Monthly installments due ₦{{ number_format($cash->monthly + $commodity->monthly, 2) }}</p>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2 text-sm">
            @foreach (['all' => 'All Active Loans', 'cash' => 'Cash Loans', 'commodity' => 'Commodity Loans'] as $key => $label)
                <button wire:click="setKind('{{ $key }}')" class="px-3 py-1.5 rounded-full border {{ $kind === $key ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white dark:bg-gray-800 text-gray-600 border-gray-300' }}">{{ $label }}</button>
            @endforeach
            <x-secondary-button wire:click="export" class="ml-auto">Export CSV</x-secondary-button>
        </div>

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-4 flex flex-wrap items-end gap-4">
            <div class="flex-1" style="min-width: 240px">
                <x-input-label for="search" value="Search" />
                <x-text-input id="search" wire:model.live.debounce.300ms="search" type="search" class="mt-1 block w-full" placeholder="Member name, staff no., IPPIS no., department or loan no." />
            </div>
            <div>
                <x-input-label for="status" value="Status" />
                <select id="status" wire:model.live="status" class="mt-1 block border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm text-sm">
                    <option value="">All active</option>
                    @foreach (\App\Models\Loan::ACTIVE_STATUSES as $s)
                        <option value="{{ $s }}">{{ ucfirst($s) }}</option>
                    @endforeach
                </select>
            </div>
            <p class="text-sm text-gray-500 w-full">{{ number_format($shown->count) }} {{ \Illuminate\Support\Str::plural('loan', $shown->count) }} shown — outstanding ₦{{ number_format($shown->outstanding, 2) }} of ₦{{ number_format($shown->repayable, 2) }} repayable.</p>
        </div>

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-700 text-left text-xs uppercase text-gray-500">
                    <tr>
                        <th class="px-4 py-3">S/N</th>
                        <th class="px-4 py-3">Loan No.</th>
                        <th class="px-4 py-3">Member</th>
                        <th class="px-4 py-3">Staff No.</th>
                        <th class="px-4 py-3">Loan Type</th>
                        <th class="px-4 py-3 text-right">Principal</th>
                        <th class="px-4 py-3 text-right">Repaid</th>
                        <th class="px-4 py-3 text-right">Outstanding</th>
                        <th class="px-4 py-3 text-right">Monthly</th>
                        <th class="px-4 py-3">Disbursed</th>
                        <th class="px-4 py-3">Next Due</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3 text-right"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($loans as $loan)
                        @php($isCommodity = $commodityProductId && $loan->loan_product_id === $commodityProductId)
                        <tr wire:key="al-{{ $loan->id }}">
                            <td class="px-4 py-3 text-gray-500">@serial($loans)</td>
                            <td class="px-4 py-3 font-mono whitespace-nowrap">{{ $loan->loan_no }}</td>
                            <td class="px-4 py-3">
                                <a href="{{ route('members.show', $loan->member) }}" wire:navigate class="hover:underline">{{ $loan->member->full_name }}</a>
                                @if ($loan->member->department)
                                    <div class="text-xs text-gray-500">{{ $loan->member->department }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-mono whitespace-nowrap">{{ $loan->member->staff_id }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded-full text-xs {{ $isCommodity ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800' }}">{{ $isCommodity ? 'Commodity' : 'Cash' }}</span>
                                <div class="text-xs text-gray-500 mt-0.5">{{ $loan->product?->name }}</div>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">₦{{ number_format((float) $loan->principal_amount, 2) }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">₦{{ number_format($loan->totalPaid(), 2) }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap font-semibold">₦{{ number_format((float) $loan->outstanding_balance, 2) }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">₦{{ number_format((float) $loan->monthly_installment, 2) }}<div class="text-xs text-gray-500">{{ $loan->tenure_months }} months</div></td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $loan->disbursed_at?->format('d M Y') ?? '—' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                {{ $loan->next_due_date ? \Illuminate\Support\Carbon::parse($loan->next_due_date)->format('d M Y') : '—' }}
                                @if ($loan->overdue_installments > 0)
                                    <div class="text-xs text-red-700">{{ $loan->overdue_installments }} {{ \Illuminate\Support\Str::plural('installment', $loan->overdue_installments) }} overdue</div>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <span class="{{ in_array($loan->status, ['overdue', 'defaulted'], true) ? 'text-red-700 font-medium' : '' }}">{{ ucfirst($loan->status) }}</span>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route('loans.show', $loan) }}" wire:navigate class="text-emerald-700 hover:underline">Details</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="13" class="px-4 py-6 text-center text-gray-500">No active loans in this view.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $loans->links() }}
    </div>
</div>
