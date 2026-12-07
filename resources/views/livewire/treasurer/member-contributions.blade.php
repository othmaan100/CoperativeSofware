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
                        <th class="px-4 py-3">S/N</th>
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
                            <td class="px-4 py-3 text-gray-500">@serial($members)</td>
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
                        <tr><td colspan="6" class="px-4 py-6 text-center text-gray-500">No active members found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $members->links() }}
    </div>

    @if ($editing)
        @include('livewire.partials.contribution-change-modal', ['changeMember' => $editing, 'minimum' => $minimum, 'pendingCount' => $editing->pending_requests_count, 'cancelAction' => 'closeModal', 'saveAction' => 'save'])
    @endif
</div>
