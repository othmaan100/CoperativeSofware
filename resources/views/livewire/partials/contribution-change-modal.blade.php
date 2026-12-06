{{-- The Treasurer's "change monthly contribution" pop-up. Expects:
     $changeMember, $minimum, $pendingCount, $cancelAction, $saveAction. --}}
<div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 px-4">
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-md w-full p-6">
        <h3 class="font-semibold text-lg mb-1">Change Monthly Contribution</h3>
        <p class="text-sm text-gray-500 mb-4">
            {{ $changeMember->full_name }} <span class="font-mono">(Staff No. {{ $changeMember->staff_id }})</span>
            <span class="block">Current: <strong>₦{{ number_format((float) $changeMember->approved_monthly_contribution, 2) }}</strong></span>
        </p>

        @if ($pendingCount > 0)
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
            <x-secondary-button wire:click="{{ $cancelAction }}">Cancel</x-secondary-button>
            <x-primary-button wire:click="{{ $saveAction }}" wire:loading.attr="disabled">Save Change</x-primary-button>
        </div>
    </div>
</div>
