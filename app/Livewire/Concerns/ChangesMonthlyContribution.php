<?php

namespace App\Livewire\Concerns;

use App\Models\Member;
use App\Models\Setting;
use Illuminate\Support\Facades\Auth;

/**
 * The Treasurer's "change monthly contribution" form, shared by the Member
 * Contributions page and the member page.
 */
trait ChangesMonthlyContribution
{
    public string $new_amount = '';

    public string $reason = '';

    protected function minimumMonthlyContribution(): float
    {
        return (float) Setting::get('minimum_monthly_contribution', 5000);
    }

    protected function canChangeContribution(Member $member): bool
    {
        return Auth::user()->can('adjust_contribution') && $member->status === 'active';
    }

    protected function startContributionChange(Member $member): void
    {
        abort_unless(Auth::user()->can('adjust_contribution'), 403);
        abort_unless($member->status === 'active', 403, 'Only an active member\'s contribution can be changed.');

        $this->new_amount = number_format((float) $member->approved_monthly_contribution, 2, '.', '');
        $this->reason = '';
        $this->resetErrorBag();
    }

    /**
     * Validate the form and apply the change. Returns false (with errors on
     * the form) if nothing was changed.
     */
    protected function applyContributionChange(Member $member): bool
    {
        abort_unless(Auth::user()->can('adjust_contribution'), 403);
        abort_unless($member->status === 'active', 403, 'Only an active member\'s contribution can be changed.');

        $minimum = $this->minimumMonthlyContribution();

        $validated = $this->validate([
            'new_amount' => ['required', 'numeric', "min:{$minimum}", 'max:100000000'],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'new_amount.min' => 'The monthly contribution cannot be less than ₦'.number_format($minimum, 2).'.',
            'reason.required' => 'Please give the reason for the change; the member will see it.',
        ]);

        $to = round((float) $validated['new_amount'], 2);

        if (bccomp((string) $member->approved_monthly_contribution, (string) $to, 2) === 0) {
            $this->addError('new_amount', 'This is already the member\'s monthly contribution.');

            return false;
        }

        $member->changeMonthlyContributionByTreasurer($to, $validated['reason'], Auth::id());

        session()->flash('status', "Monthly contribution for {$member->full_name} changed to ₦".number_format($to, 2).'.');

        return true;
    }
}
