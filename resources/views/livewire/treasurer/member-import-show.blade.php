<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">Member Import — Batch #{{ $batch->id }}</h2>
    </x-slot>

    <div class="py-8 max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('status'))
            <div class="bg-green-100 border border-green-300 text-green-800 rounded-md px-4 py-3 text-sm">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="bg-red-100 border border-red-300 text-red-800 rounded-md px-4 py-3 text-sm">{{ session('error') }}</div>
        @endif

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-6 flex flex-wrap gap-6 items-center">
            <div><p class="text-sm text-gray-500">Status</p><p class="font-semibold">{{ ucfirst($batch->status) }}</p></div>
            <div><p class="text-sm text-gray-500">Records</p><p class="font-semibold">{{ $batch->total_records }}</p></div>
            <div><p class="text-sm text-gray-500">Ready to Import</p><p class="font-semibold">{{ count($batch->matchedRows()) }}</p></div>
            <div><p class="text-sm text-gray-500">Flagged Rows</p><p class="font-semibold">{{ count($batch->flaggedRows()) }}</p></div>
            @if ($batch->imported_count !== null)
                <div><p class="text-sm text-gray-500">Imported</p><p class="font-semibold">{{ $batch->imported_count }}</p></div>
            @endif

            @if ($batch->status === 'validated')
                <x-primary-button wire:click="import" wire:confirm="Import {{ count($batch->matchedRows()) }} member(s)? Each will get a login account and, if given, an opening savings balance. This cannot be undone." class="ml-auto">
                    Import {{ count($batch->matchedRows()) }} Member(s)
                </x-primary-button>
            @endif
        </div>

        @if ($batch->status !== 'imported')
            <form wire:submit="reupload" class="bg-white dark:bg-gray-800 shadow rounded-lg p-6 space-y-3">
                <h3 class="font-semibold">Re-upload Corrected File</h3>
                <p class="text-xs text-gray-500">Fix the flagged rows (or any wrong dates) in your spreadsheet and re-upload the whole file — it replaces this batch's data and is checked again.</p>
                <input wire:model="replacementFile" type="file" accept=".csv,text/csv" class="block w-full text-sm" />
                <x-input-error :messages="$errors->get('replacementFile')" class="mt-1" />
                <x-secondary-button wire:loading.attr="disabled">Replace &amp; Re-validate</x-secondary-button>
            </form>
        @endif

        @php
            $dateOrder = collect($batch->rows ?? [])->pluck('date_order')->filter()->first();
            $hasDates = collect($batch->rows ?? [])->contains(fn ($r) => ($r['membership_date'] ?? null) || ($r['date_of_birth'] ?? null) || ($r['date_of_first_appointment'] ?? null)
                || collect($r['raw_dates'] ?? [])->filter()->isNotEmpty());
        @endphp
        @if ($hasDates)
            <div class="rounded-md px-4 py-3 text-sm {{ in_array($dateOrder, ['dmy', 'mdy'], true) || $dateOrder === null ? 'bg-blue-50 border border-blue-200 text-blue-800' : 'bg-amber-50 border border-amber-200 text-amber-800' }}">
                @switch($dateOrder)
                    @case('mdy')
                        Dates in this file are written <strong>month first</strong> (MM/DD/YYYY), as Excel saves them on a computer set to US format, and were read that way.
                        @break
                    @case('dmy')
                        Dates in this file are written <strong>day first</strong> (DD/MM/YYYY) and were read that way.
                        @break
                    @case('mixed')
                        This file has dates written <strong>both day first and month first</strong>. They were read as DD/MM/YYYY; the month-first ones are flagged — correct them and re-upload.
                        @break
                    @case('ambiguous')
                        Every slashed date in this file could be read either way (no day above 12), so they were read as <strong>DD/MM/YYYY</strong>. Check the dates below before importing; if they are wrong, save the dates as YYYY-MM-DD and re-upload.
                        @break
                    @default
                        Check the dates below before importing. They are shown as read from the file.
                @endswitch
            </div>
        @endif

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-700 text-left text-xs uppercase text-gray-500">
                    <tr>
                        <th class="px-4 py-3">S/N</th>
                        <th class="px-4 py-3">Staff ID</th>
                        <th class="px-4 py-3">Name</th>
                        <th class="px-4 py-3">Department</th>
                        <th class="px-4 py-3">Membership Date</th>
                        <th class="px-4 py-3">Date of Birth</th>
                        <th class="px-4 py-3">First Appointment</th>
                        <th class="px-4 py-3 text-right">Preferred Contribution</th>
                        <th class="px-4 py-3 text-right">Opening Balance</th>
                        <th class="px-4 py-3">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($batch->rows ?? [] as $row)
                        <tr>
                            <td class="px-4 py-3 text-gray-500">@serial()</td>
                            <td class="px-4 py-3">{{ $row['staff_id'] }}</td>
                            <td class="px-4 py-3">{{ $row['full_name'] }}</td>
                            <td class="px-4 py-3">{{ $row['department'] }}</td>
                            @foreach (['membership_date', 'date_of_birth', 'date_of_first_appointment'] as $dateColumn)
                                @php($raw = $row['raw_dates'][$dateColumn] ?? null)
                                <td class="px-4 py-3 whitespace-nowrap">
                                    @if ($row[$dateColumn] ?? null)
                                        {{ \Illuminate\Support\Carbon::parse($row[$dateColumn])->format('d M Y') }}
                                        @if ($raw)
                                            <div class="text-xs text-gray-500">in file: {{ $raw }}</div>
                                        @endif
                                    @elseif ($raw)
                                        <span class="text-red-700">{{ $raw }}</span>
                                    @else
                                        —
                                    @endif
                                </td>
                            @endforeach                            <td class="px-4 py-3 text-right">{{ is_numeric($row['preferred_monthly_contribution'] ?? null) ? '₦'.number_format((float) $row['preferred_monthly_contribution'], 2) : '—' }}</td>
                            <td class="px-4 py-3 text-right">{{ is_numeric($row['current_savings_balance'] ?? null) ? '₦'.number_format((float) $row['current_savings_balance'], 2) : '—' }}</td>
                            <td class="px-4 py-3">
                                @if ($row['matched'])
                                    <span class="text-green-700">{{ isset($row['member_id']) ? 'Imported' : 'Ready' }}</span>
                                @else
                                    <span class="text-red-700">{{ $row['error'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="px-4 py-6 text-center text-gray-500">No rows.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
