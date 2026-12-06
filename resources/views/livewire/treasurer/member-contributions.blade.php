<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">Member Monthly Contributions</h2>
    </x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
        @if (session('status'))
            <div class="bg-green-100 border border-green-300 text-green-800 rounded-md px-4 py-3 text-sm">{{ session('status') }}</div>
        @endif

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg p-4 flex flex-wrap items-end justify-between gap-4">
            <div class="flex-1" style="min-width: 16rem">
                <x-input-label for="search" value="Find a member" />
                <x-text-input id="search" wire:model.live.debounce.300ms="search" type="search" placeholder="Name, Staff No., IPPIS No. or Membership No." class="mt-1 block w-full" />
            </div>
            <div class="text-sm text-right">
                <p class="text-gray-500">Total expected each month (active members)</p>
                <p class="font-semibold text-lg">₦{{ number_format($totalMonthly, 2) }}</p>
            </div>
            <p class="text-xs text-gray-500 w-full">Change an active member's monthly contribution directly. The member is notified, and the change appears in their Contribution History. Member requests are still reviewed under <a href="{{ route('treasurer.contribution-change-requests') }}" wire:navigate class="text-emerald-600 hover:underline">Contribution Change Requests</a>.</p>
        </div>

        <div class="bg-white dark:bg-gray-800 shadow rounded-lg overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-700 text-left text-xs uppercase text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Member</th>
                        <th class="px-4 py-3">Staff No.</th>
                        <th class="px-4 py-3">IPPIS No.</th>
                        <th class="px-4 py-3 text-right">Monthly Contribution</th>
                        <th class="px-4 py-3 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($members as $member)
                        <tr wire:key="mc-{{ $member->id }}">
                            <td class="px-4 py-3">
                                <a href="{{ route('members.show', $member) }}" wire:navigate class="text-emerald-600 hover:underline">{{ $member->full_name }}</a>
                                @if ($member->pending_requests_count > 0)
                                    <span class="block text-xs text-amber-700">Has a change request awaiting review</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-mono whitespace-nowrap">{{ $member->staff_id }}</td>
                            <td class="px-4 py-3 font-mono whitespace-nowrap">{{ $member->ippis_number ?? '—' }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap font-medium">₦{{ number_format((float) $member->approved_monthly_contribution, 2) }}</td>
                            <td class="px-4 py-3 text-right">
                                <button wire:click="edit({{ $member->id }})" class="text-emerald-600 hover:underline">Change</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-gray-500">No active members found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $members->links() }}
    </div>

    @if ($editing)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 px-4">
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-md w-full p-6">
                <h3 class="font-semibold text-lg mb-1">Change Monthly Contribution</h3>
                <p class="text-sm text-gray-500 mb-4">
                    {{ $editing->full_name }} <span class="font-mono">(Staff No. {{ $editing->staff_id }})</span>
                    <span class="block">Current: <strong>₦{{ number_format((float) $editing->approved_monthly_contribution, 2) }}</strong></span>
                </p>

                @if ($editing->pending_requests_count > 0)
                    <div class="bg-amber-100 text-amber-800 rounded-md px-3 py-2 text-xs mb-4">
                        This member has a change request awaiting review. Saving here settles it: the request is closed as replaced by this change.
                    </div>
                @endif

                <div class="space-y-4">
                    <div>
                        <x-input-label for="new_amount" value="New Monthly Contribution (₦)" />
                        <x-text-input id="new_amount" wire:model="new_amount" type="number" step="0.01" min="{{ $minimum }}" class="mt-1 block w-full" />
                        <p class="text-xs text-gray-500 mt-1">Minimum: ₦{{ number_format($minimum, 2) }}. Applies from the next contribution schedule.</p>
                        <x-input-error :messages="$errors->get('new_amount')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="reason" value="Reason (the member will see this)" />
                        <textarea id="reason" wire:model="reason" rows="2" class="mt-1 block w-full border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300 rounded-md shadow-sm" placeholder="e.g. Member's written request dated 2 Dec 2026"></textarea>
                        <x-input-error :messages="$errors->get('reason')" class="mt-1" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 mt-6">
                    <x-secondary-button wire:click="closeModal">Cancel</x-secondary-button>
                    <x-primary-button wire:click="save" wire:loading.attr="disabled">Save Change</x-primary-button>
                </div>
            </div>
        </div>
    @endif
</div>
