<?php

namespace App\Livewire\Members;

use App\Models\Member;
use App\Models\ReversalRequest;
use App\Models\SavingsTransaction;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * A member's contribution history, shown to the member and to officials who
 * can view the member: every change to the monthly contribution amount, and
 * every monthly contribution posted, with a running total so the summed
 * figure can be traced line by line.
 */
class ContributionHistory extends Component
{
    public Member $member;

    public string $year = '';

    public function mount(Member $member): void
    {
        abort_unless(Auth::user()->can('view', $member), 403);
        $this->member = $member;
    }

    /**
     * The monthly contribution amount over time, oldest first: the amount the
     * membership started with, then each request to change it and what was
     * decided. Each row carries the amount in effect after it.
     */
    protected function amountChanges(): Collection
    {
        $requests = $this->member->contributionChangeRequests()
            ->with('reviewedBy')
            ->orderBy('requested_at')
            ->orderBy('id')
            ->get();

        $approvalEvent = $this->member->events()
            ->reorder()
            ->where('event_type', 'application_approved')
            ->with('causedBy')
            ->oldest('created_at')
            ->first();

        // Changes the Treasurer made directly (not requested by the member).
        $treasurerChangeIds = $this->member->events()
            ->reorder()
            ->where('event_type', 'contribution_changed_by_treasurer')
            ->get()
            ->map(fn ($event) => $event->payload['change_request_id'] ?? null)
            ->filter()
            ->all();

        $firstApproved = $requests->firstWhere('status', 'approved');
        $startingAmount = $approvalEvent?->payload['approved_monthly_contribution']
            ?? $firstApproved?->current_amount
            ?? $this->member->approved_monthly_contribution;

        $rows = collect();

        if ($startingAmount !== null) {
            $rows->push([
                'date' => $this->member->approved_at ?? $this->member->membership_date ?? $approvalEvent?->created_at,
                'event' => 'Membership approved',
                'from' => null,
                'requested' => (float) $this->member->preferred_monthly_contribution ?: null,
                'to' => (float) $startingAmount,
                'status' => 'effective',
                'by' => $approvalEvent?->causedBy?->name,
                'note' => ($approvalEvent?->payload['adjusted'] ?? false) ? 'Approved at a different amount from the one applied for.' : null,
            ]);
        }

        $current = $startingAmount !== null ? (float) $startingAmount : null;

        foreach ($requests as $request) {
            $approved = $request->status === 'approved';
            $byTreasurer = in_array($request->id, $treasurerChangeIds);

            $rows->push([
                'date' => $approved || $request->status === 'rejected' ? ($request->reviewed_at ?? $request->requested_at) : $request->requested_at,
                'requested_on' => $request->requested_at,
                'event' => $byTreasurer ? 'Changed by Treasurer' : 'Change requested by member',
                'from' => (float) $request->current_amount,
                'requested' => $byTreasurer ? null : (float) $request->requested_amount,
                'to' => $approved ? (float) $request->approved_amount : null,
                'status' => $request->status,
                'by' => $request->reviewedBy?->name,
                'note' => trim(collect([$request->reason ? 'Reason: '.$request->reason : null, $request->review_note ? 'Treasurer: '.$request->review_note : null])->filter()->implode(' · ')) ?: null,
            ]);

            if ($approved) {
                $current = (float) $request->approved_amount;
            }
        }

        // An amount changed some other way (e.g. a data import) still shows,
        // so the current figure is never unexplained.
        $actual = $this->member->approved_monthly_contribution;
        if ($actual !== null && ($current === null || bccomp((string) $current, (string) $actual, 2) !== 0)) {
            $rows->push([
                'date' => $this->member->updated_at,
                'event' => 'Amount set by records update',
                'from' => $current,
                'requested' => null,
                'to' => (float) $actual,
                'status' => 'effective',
                'by' => null,
                'note' => 'Recorded outside a change request (for example, a member data import).',
            ]);
        }

        return $rows;
    }

    /**
     * The amount that was in effect on a given date, from the change rows.
     */
    protected function amountOn(Collection $changes, ?Carbon $date): ?float
    {
        $amount = null;

        foreach ($changes as $change) {
            if ($change['to'] === null) {
                continue;
            }
            if ($amount === null || ! $change['date'] || ! $date || $change['date'] <= $date) {
                $amount = $change['to'];
            }
        }

        return $amount;
    }

    /**
     * Every monthly contribution posted, oldest first, with a running total.
     * Reversed contributions are listed but left out of the total.
     */
    protected function postings(Collection $changes): Collection
    {
        $transactions = SavingsTransaction::query()
            ->whereIn('savings_account_id', $this->member->savingsAccounts()->pluck('id'))
            ->where('type', 'contribution_deduction')
            ->with(['sourceBatch', 'account.product', 'postedBy'])
            ->orderBy('posted_at')
            ->orderBy('id')
            ->get();

        $reversedIds = ReversalRequest::query()
            ->whereIn('original_transaction_id', $transactions->pluck('id'))
            ->where('status', 'applied')
            ->pluck('original_transaction_id')
            ->all();

        $running = 0.0;

        return $transactions->map(function (SavingsTransaction $transaction) use (&$running, $reversedIds, $changes) {
            $reversed = in_array($transaction->id, $reversedIds, true);
            $amount = (float) $transaction->amount;

            if (! $reversed) {
                $running += $amount;
            }

            $period = $transaction->sourceBatch?->period
                ? Carbon::createFromFormat('!Y-m', $transaction->sourceBatch->period)
                : $transaction->posted_at?->copy()->startOfMonth();

            $expected = $this->amountOn($changes, $transaction->posted_at);

            return [
                'id' => $transaction->id,
                'period' => $period,
                'posted_at' => $transaction->posted_at,
                'account' => $transaction->account?->product?->name ?? $transaction->account?->account_no,
                'reference' => $transaction->reference,
                'amount' => $amount,
                'expected' => $expected,
                'differs' => $expected !== null && ! $reversed && bccomp((string) $amount, (string) $expected, 2) !== 0,
                'reversed' => $reversed,
                'running' => $running,
                'posted_by' => $transaction->postedBy?->name,
            ];
        });
    }

    public function render()
    {
        $changes = $this->amountChanges();
        $postings = $this->postings($changes);

        $years = $postings->map(fn ($row) => $row['period']?->format('Y'))->filter()->unique()->sortDesc()->values();
        if ($this->year !== '' && ! $years->contains($this->year)) {
            $this->year = '';
        }

        $shown = $this->year === ''
            ? $postings
            : $postings->filter(fn ($row) => $row['period']?->format('Y') === $this->year);

        $counted = $postings->where('reversed', false);

        return view('livewire.members.contribution-history', [
            'changes' => $changes->reverse()->values(),
            'postings' => $shown->reverse()->values(),
            'years' => $years,
            'totalContributed' => $counted->sum('amount'),
            'monthsContributed' => $counted->count(),
            'lastPeriod' => $counted->last()['period'] ?? null,
            'shownTotal' => $shown->where('reversed', false)->sum('amount'),
            'shownCount' => $shown->where('reversed', false)->count(),
        ]);
    }
}
