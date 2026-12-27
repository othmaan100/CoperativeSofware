<?php

namespace App\Livewire\Members;

use App\Models\Member;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * A member's withdrawal history on their member record: every savings
 * withdrawal request with its amounts, bank details, outcome and the date of
 * each stage, plus any share withdrawals.
 */
class WithdrawalHistory extends Component
{
    public const IN_PROGRESS = ['pending', 'treasurer_approved', 'chairman_authorized'];

    public Member $member;

    public function mount(Member $member): void
    {
        abort_unless(Auth::user()->can('view', $member), 403);
        $this->member = $member;
    }

    public function render()
    {
        $requests = $this->member->withdrawalRequests()
            ->with(['account.product', 'treasurerReviewedBy', 'chairmanReviewedBy', 'disbursedBy'])
            ->reorder()
            ->latest('requested_at')
            ->latest('id')
            ->get();

        $disbursed = $requests->where('status', 'disbursed');
        $inProgress = $requests->whereIn('status', self::IN_PROGRESS);
        $amount = fn ($r) => (float) ($r->approved_amount ?? $r->requested_amount);

        return view('livewire.members.withdrawal-history', [
            'requests' => $requests,
            'totalDisbursed' => (float) $disbursed->sum($amount),
            'disbursedCount' => $disbursed->count(),
            'inProgressTotal' => (float) $inProgress->sum($amount),
            'inProgressCount' => $inProgress->count(),
            'unsuccessfulCount' => $requests->whereIn('status', ['treasurer_rejected', 'chairman_declined', 'cancelled'])->count(),
            'lastDisbursed' => $disbursed->max('disbursed_at'),
            'shareRequests' => $this->member->shareWithdrawalRequests()->reorder()->latest('requested_at')->latest('id')->get(),
        ]);
    }
}
