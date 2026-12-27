<div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6 space-y-6">
    <div>
        <h3 class="font-semibold">Withdrawal History</h3>
        <p class="text-xs text-gray-500">Every withdrawal request this member has made, with the bank details given, the outcome and the date of each stage.</p>
    </div>

    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
        <div>
            <p class="text-gray-500">Total Withdrawn</p>
            <p class="font-semibold text-lg">₦{{ number_format($totalDisbursed, 2) }}</p>
            <p class="text-xs text-gray-500">{{ number_format($disbursedCount) }} {{ \Illuminate\Support\Str::plural('withdrawal', $disbursedCount) }} paid out</p>
        </div>
        <div>
            <p class="text-gray-500">In Progress</p>
            <p class="font-semibold text-lg">₦{{ number_format($inProgressTotal, 2) }}</p>
            <p class="text-xs text-gray-500">{{ number_format($inProgressCount) }} {{ \Illuminate\Support\Str::plural('request', $inProgressCount) }} not yet paid</p>
        </div>
        <div>
            <p class="text-gray-500">Rejected / Declined / Cancelled</p>
            <p class="font-semibold text-lg">{{ number_format($unsuccessfulCount) }}</p>
        </div>
        <div>
            <p class="text-gray-500">Last Withdrawal</p>
            <p class="font-semibold text-lg">{{ $lastDisbursed?->format('d M Y') ?? '—' }}</p>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-xs uppercase text-gray-500 text-left">
                <tr>
                    <th class="py-2 pr-3">S/N</th>
                    <th class="py-2 pr-3">Type</th>
                    <th class="py-2 pr-3">Savings Account</th>
                    <th class="py-2 pr-3">Bank Details</th>
                    <th class="py-2 pr-3 text-right">Requested</th>
                    <th class="py-2 pr-3 text-right">Approved</th>
                    <th class="py-2 pr-3">Status</th>
                    <th class="py-2 pr-3">Notes</th>
                    <th class="py-2">Dates</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse ($requests as $req)
                    <tr wire:key="mwh-{{ $req->id }}">
                        <td class="py-2 pr-3 text-gray-500">@serial($requests)</td>
                        <td class="py-2 pr-3">
                            @if ($req->isComplete())
                                <span class="text-red-600 font-medium">Complete{{ $req->isForNextOfKin() ? ' — Next of Kin' : '' }}</span>
                            @else
                                Partial
                            @endif
                        </td>
                        <td class="py-2 pr-3">{{ $req->account?->product?->name ?? '—' }}</td>
                        <td class="py-2 pr-3 whitespace-nowrap">
                            <div class="font-medium">{{ $req->bank_name ?: '—' }}</div>
                            <div class="font-mono">{{ $req->account_number ?: '—' }}</div>
                            <div class="text-xs text-gray-500">{{ $req->account_name }}</div>
                        </td>
                        <td class="py-2 pr-3 text-right whitespace-nowrap">₦{{ number_format((float) $req->requested_amount, 2) }}</td>
                        <td class="py-2 pr-3 text-right whitespace-nowrap">{{ $req->approved_amount !== null ? '₦'.number_format((float) $req->approved_amount, 2) : '—' }}</td>
                        <td class="py-2 pr-3">
                            <span class="{{ match ($req->status) { 'disbursed' => 'text-emerald-700', 'treasurer_rejected', 'chairman_declined' => 'text-red-700', 'cancelled' => 'text-gray-500', default => 'text-amber-700' } }} font-medium">{{ ucwords(str_replace('_', ' ', $req->status)) }}</span>
                            @if ($req->is_legacy_import)
                                <div class="text-xs text-gray-500">Imported record</div>
                            @endif
                        </td>
                        <td class="py-2 pr-3 text-gray-500">
                            @if ($req->reason)
                                <div><span class="text-xs font-medium">Reason:</span> {{ $req->reason }}</div>
                            @endif
                            @if ($req->treasurer_note)
                                <div><span class="text-xs font-medium">Treasurer:</span> {{ $req->treasurer_note }}</div>
                            @endif
                            @if ($req->chairman_note)
                                <div><span class="text-xs font-medium">Chairman:</span> {{ $req->chairman_note }}</div>
                            @endif
                        </td>
                        <td class="py-2 text-xs text-gray-600 dark:text-gray-400 whitespace-nowrap">
                            @include('livewire.partials.withdrawal-dates', ['req' => $req])
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="py-4 text-center text-gray-500">No withdrawal requests yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($shareRequests->isNotEmpty())
        <div>
            <h4 class="text-xs uppercase text-gray-500 mb-2">Share Withdrawals</h4>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-xs uppercase text-gray-500 text-left">
                        <tr>
                            <th class="py-2 pr-3">S/N</th>
                            <th class="py-2 pr-3">Requested On</th>
                            <th class="py-2 pr-3 text-right">Shares Requested</th>
                            <th class="py-2 pr-3 text-right">Shares Approved</th>
                            <th class="py-2 pr-3">Bank Details</th>
                            <th class="py-2 pr-3">Status</th>
                            <th class="py-2">Paid Out</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($shareRequests as $share)
                            <tr wire:key="mswh-{{ $share->id }}">
                                <td class="py-2 pr-3 text-gray-500">@serial($shareRequests)</td>
                                <td class="py-2 pr-3 whitespace-nowrap">{{ $share->requested_at?->format('d M Y') ?? '—' }}</td>
                                <td class="py-2 pr-3 text-right">{{ number_format((float) $share->shares_requested) }}</td>
                                <td class="py-2 pr-3 text-right">{{ $share->shares_approved !== null ? number_format((float) $share->shares_approved) : '—' }}</td>
                                <td class="py-2 pr-3 whitespace-nowrap">{{ $share->bank_name ?: '—' }} · <span class="font-mono">{{ $share->account_number ?: '—' }}</span></td>
                                <td class="py-2 pr-3">{{ ucwords(str_replace('_', ' ', $share->status)) }}</td>
                                <td class="py-2 whitespace-nowrap">{{ $share->disbursed_at?->format('d M Y') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
