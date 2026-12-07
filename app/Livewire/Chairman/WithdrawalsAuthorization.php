<?php

namespace App\Livewire\Chairman;

use App\Livewire\Concerns\FiltersByDateRange;
use App\Models\ActivityLog;
use App\Models\WithdrawalCondition;
use App\Models\WithdrawalRequest;
use App\Support\WithdrawalsCsv;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WithdrawalsAuthorization extends Component
{
    use FiltersByDateRange;
    use WithPagination;

    public string $tab = 'pending';

    public ?int $activeId = null;

    public string $mode = '';

    public string $chairman_note = '';

    /** Ticked request ids on the Awaiting Authorization tab. */
    public array $selected = [];

    public bool $confirmingBatch = false;

    /** What the batch window does: 'authorize' or 'decline'. */
    public string $batchAction = 'authorize';

    public string $batch_note = '';

    public function mount(): void
    {
        abort_unless(Auth::user()->can('chairman_authorize_withdrawal'), 403);
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
        $this->selected = [];
        $this->confirmingBatch = false;
        $this->resetPage();
    }

    public function openAuthorize(int $id): void
    {
        $this->activeId = $id;
        $this->mode = 'authorize';
        $this->chairman_note = '';
    }

    public function openDecline(int $id): void
    {
        $this->activeId = $id;
        $this->mode = 'decline';
        $this->chairman_note = '';
    }

    public function closeModal(): void
    {
        $this->reset(['activeId', 'mode', 'chairman_note']);
    }

    public function authorize_(): void
    {
        abort_unless(Auth::user()->can('chairman_authorize_withdrawal'), 403);

        $result = $this->authorizeOne((int) $this->activeId, $this->chairman_note);

        if ($result['outcome'] === 'blocked') {
            $this->addError('chairman_note', $result['reason'].' This cannot be authorized as-is.');

            return;
        }
        if ($result['outcome'] === 'needs_note') {
            $this->addError('chairman_note', 'Please note why this is authorized despite a rule warning.');

            return;
        }

        $this->selected = array_values(array_diff($this->selected, [(string) $this->activeId]));
        session()->flash('status', $result['outcome'] === 'authorized'
            ? 'Withdrawal authorized. Awaiting disbursement.'
            : 'This request is no longer awaiting authorization.');
        $this->closeModal();
    }

    /** Tick or untick every request on the current page. */
    public function togglePage(array $ids): void
    {
        $ids = array_map('strval', $ids);

        $this->selected = count(array_diff($ids, $this->selected)) === 0
            ? array_values(array_diff($this->selected, $ids))
            : array_values(array_unique(array_merge($this->selected, $ids)));
    }

    /** Tick every request awaiting authorization, on every page. */
    public function selectAllAwaiting(): void
    {
        $this->selected = WithdrawalRequest::where('status', 'treasurer_approved')->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->confirmingBatch = false;
    }

    public function openBatchAuthorize(): void
    {
        abort_unless(Auth::user()->can('chairman_authorize_withdrawal'), 403);

        if ($this->selectedAwaiting()->isEmpty()) {
            $this->selected = [];
            session()->flash('status', 'Select at least one request awaiting authorization.');

            return;
        }

        $this->batch_note = '';
        $this->batchAction = 'authorize';
        $this->resetErrorBag();
        $this->confirmingBatch = true;
    }

    public function openBatchDecline(): void
    {
        $this->openBatchAuthorize();
        $this->batchAction = 'decline';
    }

    /**
     * Decline every ticked request with one reason, which each member sees on
     * their request. A request no longer awaiting authorization is skipped.
     */
    public function declineSelected(): void
    {
        abort_unless(Auth::user()->can('chairman_authorize_withdrawal'), 403);
        $this->validate(
            ['batch_note' => ['required', 'string', 'max:1000']],
            ['batch_note.required' => 'Give the reason for declining these requests.'],
        );

        $done = 0;
        $total = 0.0;
        foreach ($this->selectedAwaiting() as $request) {
            if ($amount = $this->declineOne($request->id, $this->batch_note)) {
                $done++;
                $total += $amount;
            }
        }

        if ($done > 0) {
            ActivityLog::record(
                action: 'savings.withdrawals_batch_declined',
                description: "Batch declined {$done} withdrawals totalling ₦".number_format($total, 2).'.',
                properties: ['count' => $done, 'total' => $total, 'reason' => $this->batch_note],
            );
        }

        $this->selected = [];
        $this->confirmingBatch = false;
        $this->batch_note = '';
        session()->flash('status', $done === 0
            ? 'No withdrawals were declined.'
            : "{$done} ".str('withdrawal')->plural($done).' declined (₦'.number_format($total, 2).').');
    }

    /**
     * Decline one request, locking it first so it can't be declined after it
     * was authorized elsewhere. Returns the amount declined, or null.
     */
    protected function declineOne(int $id, string $reason): ?float
    {
        $request = DB::transaction(function () use ($id, $reason) {
            $request = WithdrawalRequest::with('member')->lockForUpdate()->find($id);
            if (! $request || $request->status !== 'treasurer_approved') {
                return null;
            }

            $request->update([
                'status' => 'chairman_declined',
                'chairman_reviewed_by' => Auth::id(),
                'chairman_reviewed_at' => now(),
                'chairman_note' => trim($reason),
            ]);

            return $request;
        });

        if (! $request) {
            return null;
        }

        ActivityLog::record(
            action: 'savings.withdrawal_declined',
            description: "Declined withdrawal request for {$request->member->full_name}.",
            subject: $request->member,
            properties: ['withdrawal_request_id' => $request->id, 'reason' => trim($reason)],
        );

        return (float) ($request->approved_amount ?? $request->requested_amount);
    }

    public function closeBatchAuthorize(): void
    {
        $this->confirmingBatch = false;
    }

    /**
     * Authorize every ticked request with the same checks as one at a time.
     * A request that breaks the minimum balance is held back; one with a rule
     * warning is authorized only if a note is given. Anything held back stays
     * ticked so it can be looked at on its own.
     */
    public function authorizeSelected(): void
    {
        abort_unless(Auth::user()->can('chairman_authorize_withdrawal'), 403);
        $this->validate(['batch_note' => ['nullable', 'string', 'max:1000']]);

        $done = 0;
        $total = 0.0;
        $heldBack = [];

        foreach ($this->selectedAwaiting() as $request) {
            $result = $this->authorizeOne($request->id, $this->batch_note);
            if ($result['outcome'] === 'authorized') {
                $done++;
                $total += $result['amount'];
            } elseif (in_array($result['outcome'], ['blocked', 'needs_note'], true)) {
                $heldBack[] = (string) $request->id;
            }
        }

        $message = $done === 0
            ? 'No withdrawals were authorized.'
            : "{$done} ".str('withdrawal')->plural($done).' authorized (₦'.number_format($total, 2).') and sent to the Treasurer for disbursement.';
        if ($heldBack !== []) {
            $message .= ' '.count($heldBack).' held back because of a withdrawal rule — '.(count($heldBack) === 1 ? 'it is' : 'they are').' still ticked; authorize individually or add a note.';
        }

        if ($done > 0) {
            ActivityLog::record(
                action: 'savings.withdrawals_batch_authorized',
                description: "Batch authorized {$done} withdrawals totalling ₦".number_format($total, 2).'.',
                properties: ['count' => $done, 'total' => $total, 'held_back' => count($heldBack), 'note' => $this->batch_note ?: null],
            );
        }

        $this->selected = $heldBack;
        $this->confirmingBatch = false;
        $this->batch_note = '';
        session()->flash('status', $message);
    }

    /** The ticked requests that are still awaiting authorization. */
    protected function selectedAwaiting()
    {
        $ids = array_filter(array_map('intval', $this->selected));

        return $ids === []
            ? collect()
            : WithdrawalRequest::with(['member', 'account.product'])
                ->whereIn('id', $ids)
                ->where('status', 'treasurer_approved')
                ->orderBy('id')
                ->get();
    }

    /**
     * The withdrawal rules a request breaks: 'blocked' (minimum balance, which
     * only a Super Admin may override) and any other warnings.
     *
     * @return array{blocked: ?string, warnings: array<int, string>}
     */
    public function ruleCheck(WithdrawalRequest $request): array
    {
        $violations = collect(WithdrawalCondition::evaluate($request->account, (float) $request->approved_amount, $request->id))
            ->filter(fn ($r) => ! $r['passed']);

        $minBalance = $violations->firstWhere('rule_type', 'minimum_balance');

        return [
            'blocked' => $minBalance && ! Auth::user()->hasRole('super_admin') ? $minBalance['message'] : null,
            'warnings' => $violations->pluck('message')->values()->all(),
        ];
    }

    /**
     * Authorize one request. The row is locked first, so it can't be
     * authorized twice or after someone else declined it.
     *
     * @return array{outcome: string, reason: ?string, amount: float}
     */
    protected function authorizeOne(int $id, string $note): array
    {
        $note = trim($note);

        $result = DB::transaction(function () use ($id, $note) {
            $request = WithdrawalRequest::with(['account', 'member'])->lockForUpdate()->find($id);

            if (! $request || $request->status !== 'treasurer_approved') {
                return ['outcome' => 'not_awaiting', 'reason' => null, 'amount' => 0.0, 'request' => null];
            }

            $check = $this->ruleCheck($request);
            if ($check['blocked']) {
                return ['outcome' => 'blocked', 'reason' => $check['blocked'], 'amount' => 0.0, 'request' => null];
            }
            if ($check['warnings'] !== [] && $note === '') {
                return ['outcome' => 'needs_note', 'reason' => null, 'amount' => 0.0, 'request' => null];
            }

            $request->update([
                'status' => 'chairman_authorized',
                'chairman_reviewed_by' => Auth::id(),
                'chairman_reviewed_at' => now(),
                'chairman_note' => $note !== '' ? $note : null,
            ]);

            return ['outcome' => 'authorized', 'reason' => null, 'amount' => (float) $request->approved_amount, 'request' => $request];
        });

        if ($result['request']) {
            $request = $result['request'];
            ActivityLog::record(
                action: 'savings.withdrawal_authorized',
                description: "Authorized withdrawal of ₦{$request->approved_amount} for {$request->member->full_name}.",
                subject: $request->member,
                properties: ['withdrawal_request_id' => $request->id, 'amount' => (float) $request->approved_amount],
            );
        }

        unset($result['request']);

        return $result;
    }

    public function decline(): void
    {
        $this->validate(['chairman_note' => ['required', 'string']]);

        $declined = $this->declineOne((int) $this->activeId, $this->chairman_note) !== null;

        $this->selected = array_values(array_diff($this->selected, [(string) $this->activeId]));
        session()->flash('status', $declined ? 'Withdrawal declined.' : 'This request is no longer awaiting authorization.');
        $this->closeModal();
    }

    /** The requests in the current tab (and date range), newest first. */
    protected function filteredQuery()
    {
        $query = WithdrawalRequest::with(['member', 'account.product', 'treasurerReviewedBy', 'chairmanReviewedBy', 'disbursedBy']);

        if ($this->tab === 'history') {
            // Ordered and filtered by when each request was finished, so imported
            // legacy withdrawals fall into their real place in time.
            $completedAt = 'COALESCE(disbursed_at, chairman_reviewed_at, treasurer_reviewed_at, requested_at)';
            $query->whereIn('status', ['disbursed', 'chairman_authorized', 'chairman_declined']);
            if ($from = $this->validDate($this->dateFrom)) {
                $query->whereRaw("DATE({$completedAt}) >= ?", [$from]);
            }
            if ($to = $this->validDate($this->dateTo)) {
                $query->whereRaw("DATE({$completedAt}) <= ?", [$to]);
            }
            $query->orderByRaw("{$completedAt} DESC");
        } else {
            $query->where('status', 'treasurer_approved')->latest('treasurer_reviewed_at');
        }

        return $query->latest('id');
    }

    /**
     * Download the requests in the current tab (and date range) as CSV,
     * with the bank details each member gave.
     */
    public function export(): StreamedResponse
    {
        abort_unless(Auth::user()->can('chairman_authorize_withdrawal'), 403);

        $label = $this->tab === 'history' ? 'history' : 'awaiting-authorization';

        return WithdrawalsCsv::download($this->filteredQuery()->get(), "withdrawals-{$label}-".now()->format('Y-m-d_His').'.csv');
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $query = $this->filteredQuery();

        // Totals over every request in this tab (and date range), not just this page.
        $summary = (clone $query)->reorder()->toBase()->selectRaw("
            COUNT(*) as count,
            COALESCE(SUM(requested_amount), 0) as requested,
            COALESCE(SUM(COALESCE(approved_amount, requested_amount)), 0) as approved,
            COALESCE(SUM(CASE WHEN status IN ('chairman_authorized', 'disbursed') THEN COALESCE(approved_amount, requested_amount) ELSE 0 END), 0) as authorized,
            COALESCE(SUM(CASE WHEN status = 'chairman_authorized' THEN COALESCE(approved_amount, requested_amount) ELSE 0 END), 0) as awaiting_payment,
            SUM(CASE WHEN status IN ('chairman_authorized', 'disbursed') THEN 1 ELSE 0 END) as authorized_count,
            COALESCE(SUM(CASE WHEN status = 'chairman_declined' THEN requested_amount ELSE 0 END), 0) as declined,
            SUM(CASE WHEN status = 'chairman_declined' THEN 1 ELSE 0 END) as declined_count
        ")->first();

        $requests = $query->paginate(15);
        $batch = $this->tab === 'pending' && $this->selected !== [] ? $this->selectedAwaiting() : collect();

        return view('livewire.chairman.withdrawals-authorization', [
            'summary' => $summary,
            'requests' => $requests,
            'pageIds' => $requests->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'batch' => $batch,
            'batchTotal' => (float) $batch->sum('approved_amount'),
            'batchChecks' => $this->confirmingBatch && $this->batchAction === 'authorize' ? $batch->mapWithKeys(fn ($r) => [$r->id => $this->ruleCheck($r)]) : collect(),
            'activeRequest' => $this->activeId ? WithdrawalRequest::with('account')->find($this->activeId) : null,
        ]);
    }
}
