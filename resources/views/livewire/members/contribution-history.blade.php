<div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6 space-y-6">
    <div>
        <h3 class="font-semibold">Contribution History</h3>
        <p class="text-xs text-gray-500">Every change to the monthly contribution amount, and every monthly contribution posted, with a running total.</p>
    </div>

    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
        <div>
            <p class="text-gray-500">Current Monthly Contribution</p>
            <p class="font-semibold text-lg">₦{{ number_format((float) $member->approved_monthly_contribution, 2) }}</p>
        </div>
        <div>
            <p class="text-gray-500">Total Contributed</p>
            <p class="font-semibold text-lg">₦{{ number_format($totalContributed, 2) }}</p>
        </div>
        <div>
            <p class="text-gray-500">Contributions Posted</p>
            <p class="font-semibold text-lg">{{ number_format($monthsContributed) }}</p>
        </div>
        <div>
            <p class="text-gray-500">Last Contribution</p>
            <p class="font-semibold text-lg">{{ $lastPeriod?->format('M Y') ?? '—' }}</p>
        </div>
    </div>

    {{-- Changes to the monthly amount --}}
    <div>
        <h4 class="text-xs uppercase text-gray-500 mb-2">Monthly Contribution Amount Changes</h4>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs uppercase text-gray-500 text-left">
                    <tr>
                        <th class="py-2 pr-3">S/N</th>
                        <th class="py-2 pr-3">Date</th>
                        <th class="py-2 pr-3">Change</th>
                        <th class="py-2 pr-3 text-right">From</th>
                        <th class="py-2 pr-3 text-right">Requested</th>
                        <th class="py-2 pr-3 text-right">New Amount</th>
                        <th class="py-2 pr-3">Outcome</th>
                        <th class="py-2">Decided By</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($changes as $change)
                        <tr class="border-t border-gray-100 dark:border-gray-700" style="vertical-align: top">
                            <td class="py-2 pr-3 text-gray-500">@serial($changes)</td>
                            <td class="py-2 pr-3 whitespace-nowrap">{{ $change['date']?->format('d M Y') ?? '—' }}</td>
                            <td class="py-2 pr-3">
                                {{ $change['event'] }}
                                @if (! empty($change['requested_on']) && $change['status'] !== 'pending')
                                    <span class="block text-xs text-gray-500">Requested {{ $change['requested_on']->format('d M Y') }}</span>
                                @endif
                                @if ($change['note'])
                                    <span class="block text-xs text-gray-500">{{ $change['note'] }}</span>
                                @endif
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ $change['from'] !== null ? '₦'.number_format($change['from'], 2) : '—' }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ $change['requested'] !== null ? '₦'.number_format($change['requested'], 2) : '—' }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap font-medium">{{ $change['to'] !== null ? '₦'.number_format($change['to'], 2) : '—' }}</td>
                            <td class="py-2 pr-3">
                                @php
                                    $badge = match ($change['status']) {
                                        'approved', 'effective' => 'bg-emerald-100 text-emerald-700',
                                        'rejected' => 'bg-red-100 text-red-700',
                                        default => 'bg-amber-100 text-amber-800',
                                    };
                                    $label = match ($change['status']) {
                                        'effective' => 'In effect',
                                        'pending' => 'Awaiting Treasurer',
                                        default => ucfirst($change['status']),
                                    };
                                @endphp
                                <span class="px-2 py-0.5 rounded-full text-xs {{ $badge }}">{{ $label }}</span>
                            </td>
                            <td class="py-2">{{ $change['by'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-3 text-gray-500">No contribution amount on record yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Contributions posted --}}
    <div>
        <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
            <h4 class="text-xs uppercase text-gray-500">Monthly Contributions Posted</h4>
            @if ($years->count() > 1)
                <select wire:model.live="year" class="text-sm rounded-md border-gray-300 dark:bg-gray-900 dark:border-gray-700">
                    <option value="">All years</option>
                    @foreach ($years as $y)
                        <option value="{{ $y }}">{{ $y }}</option>
                    @endforeach
                </select>
            @endif
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs uppercase text-gray-500 text-left">
                    <tr>
                        <th class="py-2 pr-3">S/N</th>
                        <th class="py-2 pr-3">Month</th>
                        <th class="py-2 pr-3">Posted On</th>
                        <th class="py-2 pr-3">Reference</th>
                        <th class="py-2 pr-3 text-right">Amount</th>
                        <th class="py-2 pr-3 text-right">Rate in Effect</th>
                        <th class="py-2 text-right">Running Total</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($postings as $row)
                        <tr class="border-t border-gray-100 dark:border-gray-700">
                            <td class="py-2 pr-3 text-gray-500">@serial($postings)</td>
                            <td class="py-2 pr-3 whitespace-nowrap font-medium">{{ $row['period']?->format('M Y') ?? '—' }}</td>
                            <td class="py-2 pr-3 whitespace-nowrap">{{ $row['posted_at']?->format('d M Y') ?? '—' }}</td>
                            <td class="py-2 pr-3 font-mono text-xs">{{ $row['reference'] ?? '—' }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">
                                <span class="{{ $row['reversed'] ? 'line-through text-gray-400' : '' }}">₦{{ number_format($row['amount'], 2) }}</span>
                                @if ($row['reversed'])
                                    <span class="block text-xs text-red-700">Reversed — not counted</span>
                                @elseif ($row['differs'])
                                    <span class="block text-xs text-amber-700">Differs from rate</span>
                                @endif
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap text-gray-500">{{ $row['expected'] !== null ? '₦'.number_format($row['expected'], 2) : '—' }}</td>
                            <td class="py-2 text-right whitespace-nowrap font-medium">₦{{ number_format($row['running'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-3 text-gray-500">No monthly contributions posted yet.</td></tr>
                    @endforelse
                </tbody>
                @if ($postings->isNotEmpty())
                    <tfoot>
                        <tr class="border-t-2 border-gray-200 dark:border-gray-700 font-semibold">
                            <td colspan="4" class="py-2 pr-3">{{ $year === '' ? 'Total' : "Total for {$year}" }} ({{ $shownCount }} {{ \Illuminate\Support\Str::plural('contribution', $shownCount) }})</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">₦{{ number_format($shownTotal, 2) }}</td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        <p class="text-xs text-gray-500 mt-2">Running Total is the sum of all contributions up to that month. Opening balances, voluntary deposits and withdrawals are not contributions and appear on the savings statement instead.</p>
    </div>
</div>
