<?php

namespace App\Livewire\Treasurer;

use App\Livewire\Concerns\FiltersByDateRange;
use App\Models\ActivityLog;
use App\Models\WithdrawalCondition;
use App\Models\WithdrawalRequest;
use App\Notifications\SavingsWithdrawalDisbursedNotification;
use App\Support\WithdrawalsCsv;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WithdrawalsReview extends Component
{
    use FiltersByDateRange;
    use WithPagination;

    public string $tab = 'pending';

    public ?int $activeId = null;

    public string $mode = '';

    public string $approved_amount = '';

    public string $treasurer_note = '';

    /** Ticked request ids on the Awaiting Disbursement tab. */
    public array $selected = [];

    public bool $confirmingBatch = false;

    public function mount(): void
    {
        abort_unless(Auth::user()->can('treasurer_review_withdrawal'), 403);
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
        $this->selected = [];
        $this->confirmingBatch = false;
        $this->resetPage();
    }

    public function openReview(int $id): void
    {
        $request = WithdrawalRequest::findOrFail($id);
        $this->activeId = $id;
        $this->mode = 'review';
        $this->approved_amount = (string) $request->requested_amount;
        $this->treasurer_note = '';
    }

    public function openReject(int $id): void
    {
        $this->activeId = $id;
        $this->mode = 'reject';
        $this->treasurer_note = '';
    }

    public function closeModal(): void
    {
        $this->reset(['activeId', 'mode', 'approved_amount', 'treasurer_note']);
    }

    public function warningsFor(WithdrawalRequest $request, float $amount): array
    {
        return collect(WithdrawalCondition::evaluate($request->account, $amount, $request->id))
            ->filter(fn ($r) => ! $r['passed'])
            ->all();
    }

    public function approve(): void
    {
        $request = WithdrawalRequest::with(['account', 'member'])->findOrFail($this->activeId);

        $validated = $this->validate([
            'approved_amount' => ['required', 'numeric', 'min:1'],
            'treasurer_note' => ['nullable', 'string'],
        ]);

        $amount = (float) $validated['approved_amount'];
        $violations = $this->warningsFor($request, $amount);
        $minBalanceViolation = collect($violations)->firstWhere('rule_type', 'minimum_balance');

        if ($minBalanceViolation && ! Auth::user()->hasRole('super_admin')) {
            $this->addError('approved_amount', $minBalanceViolation['message'].' Reduce the amount to proceed.');

            return;
        }

        if (! empty($violations) && blank($validated['treasurer_note'])) {
            $this->addError('treasurer_note', 'Please note why this request is being approved despite a rule warning.');

            return;
        }

        $request->update([
            'approved_amount' => $amount,
            'status' => 'treasurer_approved',
            'treasurer_reviewed_by' => Auth::id(),
            'treasurer_reviewed_at' => now(),
            'treasurer_note' => $validated['treasurer_note'] ?: null,
        ]);

        ActivityLog::record(
            action: 'savings.withdrawal_endorsed',
            description: "Endorsed withdrawal of ₦{$amount} for {$request->member->full_name}.",
            subject: $request->member,
            properties: ['withdrawal_request_id' => $request->id, 'amount' => $amount],
        );

        session()->flash('status', 'Withdrawal endorsed and sent to Chairman for authorization.');
        $this->closeModal();
    }

    public function reject(): void
    {
        $this->validate(['treasurer_note' => ['required', 'string']]);

        $request = WithdrawalRequest::with('member')->findOrFail($this->activeId);
        $request->update([
            'status' => 'treasurer_rejected',
            'treasurer_reviewed_by' => Auth::id(),
            'treasurer_reviewed_at' => now(),
            'treasurer_note' => $this->treasurer_note,
        ]);

        ActivityLog::record(
            action: 'savings.withdrawal_rejected',
            description: "Rejected withdrawal request for {$request->member->full_name}.",
            subject: $request->member,
            properties: ['withdrawal_request_id' => $request->id, 'reason' => $this->treasurer_note],
        );

        session()->flash('status', 'Withdrawal request rejected.');
        $this->closeModal();
    }

    public function disburse(int $id): void
    {
        abort_unless(Auth::user()->can('disburse_withdrawal'), 403);

        $result = $this->disburseOne($id);

        if ($result !== null) {
            $this->selected = array_values(array_diff($this->selected, [(string) $id]));
            session()->flash('status', $result['message']);
        }
    }

    /** Tick or untick every request on the current page. */
    public function togglePage(array $ids): void
    {
        $ids = array_map('strval', $ids);

        $this->selected = count(array_diff($ids, $this->selected)) === 0
            ? array_values(array_diff($this->selected, $ids))
            : array_values(array_unique(array_merge($this->selected, $ids)));
    }

    /** Tick every request awaiting disbursement, on every page. */
    public function selectAllAwaiting(): void
    {
        $this->selected = WithdrawalRequest::where('status', 'chairman_authorized')->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->confirmingBatch = false;
    }

    public function openBatchDisburse(): void
    {
        abort_unless(Auth::user()->can('disburse_withdrawal'), 403);

        if ($this->selectedAwaiting()->isEmpty()) {
            $this->selected = [];
            session()->flash('status', 'Select at least one request awaiting disbursement.');

            return;
        }

        $this->confirmingBatch = true;
    }

    public function closeBatchDisburse(): void
    {
        $this->confirmingBatch = false;
    }

    /**
     * Disburse every ticked request, one at a time with the same rules as a
     * single disbursement. A request already paid (or no longer authorized)
     * is skipped, never paid twice.
     */
    public function disburseSelected(): void
    {
        abort_unless(Auth::user()->can('disburse_withdrawal'), 403);

        $done = 0;
        $total = 0.0;
        $suspended = 0;
        $skipped = 0;

        foreach ($this->selectedAwaiting() as $request) {
            $result = $this->disburseOne($request->id);
            if ($result === null) {
                $skipped++;

                continue;
            }
            $done++;
            $total += $result['amount'];
            $suspended += $result['suspended'] ? 1 : 0;
        }
        // Ticked ids that were no longer awaiting disbursement.
        $skipped += max(0, count($this->selected) - $done - $skipped);

        $message = $done === 0
            ? 'No withdrawals were disbursed; the selected requests are no longer awaiting disbursement.'
            : "{$done} ".str('withdrawal')->plural($done).' disbursed (₦'.number_format($total, 2).') and posted to the ledger.';
        if ($suspended > 0) {
            $message .= " {$suspended} ".str('member')->plural($suspended).' suspended after a complete withdrawal.';
        }
        if ($skipped > 0 && $done > 0) {
            $message .= " {$skipped} skipped because ".($skipped === 1 ? 'it was' : 'they were').' no longer awaiting disbursement.';
        }

        if ($done > 0) {
            ActivityLog::record(
                action: 'savings.withdrawals_batch_disbursed',
                description: "Batch disbursed {$done} withdrawals totalling ₦".number_format($total, 2).'.',
                properties: ['count' => $done, 'total' => $total, 'skipped' => $skipped],
            );
        }

        $this->selected = [];
        $this->confirmingBatch = false;
        session()->flash('status', $message);
    }

    /** The ticked requests that are still awaiting disbursement. */
    protected function selectedAwaiting()
    {
        $ids = array_filter(array_map('intval', $this->selected));

        return $ids === []
            ? collect()
            : WithdrawalRequest::with(['member', 'account.product'])
                ->whereIn('id', $ids)
                ->where('status', 'chairman_authorized')
                ->orderBy('id')
                ->get();
    }

    /**
     * Pay out one authorized request: post it to the ledger, mark it
     * disbursed, notify the member and, for a complete withdrawal, suspend
     * the membership. The request row is locked first, so it can never be
     * paid twice. Returns null if it was not awaiting disbursement.
     *
     * @return array{message: string, amount: float, suspended: bool}|null
     */
    protected function disburseOne(int $id): ?array
    {
        $request = DB::transaction(function () use ($id) {
            $request = WithdrawalRequest::with(['account', 'member'])->lockForUpdate()->find($id);

            if (! $request || $request->status !== 'chairman_authorized') {
                return null;
            }

            $description = $request->isComplete()
                ? ($request->isForNextOfKin() ? 'Complete withdrawal disbursement to next of kin' : 'Complete withdrawal disbursement')
                : 'Withdrawal disbursement';

            $request->account->recordTransaction(
                type: 'withdrawal',
                amount: (float) $request->approved_amount,
                description: $description,
                postedBy: Auth::id(),
                reference: "WD-{$request->id}",
                withdrawalRequestId: $request->id,
            );

            $request->update([
                'status' => 'disbursed',
                'disbursed_by' => Auth::id(),
                'disbursed_at' => now(),
            ]);

            return $request;
        });

        if (! $request) {
            return null;
        }

        ActivityLog::record(
            action: 'savings.withdrawal_disbursed',
            description: "Disbursed withdrawal of ₦{$request->approved_amount} for {$request->member->full_name}.",
            subject: $request->member,
            properties: ['withdrawal_request_id' => $request->id, 'amount' => (float) $request->approved_amount],
        );

        if (! $request->isForNextOfKin()) {
            $request->member->user?->notify(new SavingsWithdrawalDisbursedNotification((float) $request->approved_amount));
        }

        $message = 'Withdrawal marked as disbursed and posted to the ledger.';
        $suspended = false;

        if ($request->isComplete() && ! $request->isForNextOfKin() && $request->member->status !== 'suspended') {
            $request->member->transitionTo('suspended', Auth::id(), 'Automatically suspended after complete withdrawal disbursement.');
            $request->member->logEvent('complete_withdrawal_disbursed', ['withdrawal_request_id' => $request->id], Auth::id());
            $message = 'Complete withdrawal disbursed. The member\'s account has been suspended.';
            $suspended = true;
        } elseif ($request->isComplete() && $request->isForNextOfKin()) {
            $request->member->logEvent('deceased_disbursement_completed', ['withdrawal_request_id' => $request->id], Auth::id());
            $message = 'Disbursement to next of kin completed.';
        }

        return ['message' => $message, 'amount' => (float) $request->approved_amount, 'suspended' => $suspended];
    }

    /** The requests in the current tab (and date range), newest first. */
    protected function filteredQuery()
    {
        $query = WithdrawalRequest::with(['member', 'account.product', 'initiatedBy', 'treasurerReviewedBy', 'chairmanReviewedBy', 'disbursedBy']);

        match ($this->tab) {
            'disbursement' => $query->where('status', 'chairman_authorized'),
            'history' => $query->whereIn('status', ['disbursed', 'treasurer_rejected', 'chairman_declined', 'cancelled']),
            default => $query->where('status', 'pending'),
        };

        // History is ordered by when each request was finished (disbursed or
        // decided), so imported legacy withdrawals fall into their real place
        // in time rather than all bunching at the date of the import.
        if ($this->tab === 'history') {
            $completedAt = 'COALESCE(disbursed_at, chairman_reviewed_at, treasurer_reviewed_at, requested_at)';
            if ($from = $this->validDate($this->dateFrom)) {
                $query->whereRaw("DATE({$completedAt}) >= ?", [$from]);
            }
            if ($to = $this->validDate($this->dateTo)) {
                $query->whereRaw("DATE({$completedAt}) <= ?", [$to]);
            }
            $query->orderByRaw("{$completedAt} DESC");
        } else {
            $query->latest('requested_at');
        }

        return $query->latest('id');
    }

    /**
     * Download the requests in the current tab (and date range) as CSV,
     * with the bank details each member gave, for payment or records.
     */
    public function export(): StreamedResponse
    {
        abort_unless(Auth::user()->can('treasurer_review_withdrawal'), 403);

        $requests = $this->filteredQuery()->get();
        $label = ['pending' => 'pending-review', 'disbursement' => 'awaiting-disbursement', 'history' => 'history'][$this->tab] ?? 'pending-review';
        $filename = "withdrawals-{$label}-".now()->format('Y-m-d_His').'.csv';

        return WithdrawalsCsv::download($requests, $filename);
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $requests = $this->filteredQuery()->paginate(15);
        $batch = $this->tab === 'disbursement' && $this->selected !== [] ? $this->selectedAwaiting() : collect();

        return view('livewire.treasurer.withdrawals-review', [
            'requests' => $requests,
            'canDisburse' => Auth::user()->can('disburse_withdrawal'),
            'pageIds' => $requests->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'batch' => $batch,
            'batchTotal' => (float) $batch->sum('approved_amount'),
            'awaitingCount' => $this->tab === 'disbursement' ? $requests->total() : 0,
            'activeRequest' => $this->activeId ? WithdrawalRequest::with('account')->find($this->activeId) : null,
        ]);
    }
}
