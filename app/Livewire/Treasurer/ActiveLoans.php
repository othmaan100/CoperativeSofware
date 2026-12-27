<?php

namespace App\Livewire\Treasurer;

use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\LoanRepaymentSchedule;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every member's running loan in one list — cash loans (Regular, Emergency)
 * and commodity loans — with what is still owed and when the next
 * installment is due.
 */
class ActiveLoans extends Component
{
    use WithPagination;

    /** all | cash | commodity */
    #[Url(as: 'kind', except: 'all')]
    public string $kind = 'all';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function mount(): void
    {
        abort_unless(Auth::user()->can('treasurer_review_loan'), 403);
    }

    public function updated($property): void
    {
        if (in_array($property, ['kind', 'status', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function setKind(string $kind): void
    {
        $this->kind = in_array($kind, ['all', 'cash', 'commodity'], true) ? $kind : 'all';
        $this->resetPage();
    }

    /** Running loans, optionally narrowed to one kind, without the search or status filter. */
    protected function baseQuery(?string $kind = null): Builder
    {
        $kind ??= $this->kind;
        $commodityProduct = LoanProduct::where('code', LoanProduct::COMMODITY)->value('id');

        return Loan::query()
            ->whereIn('loans.status', Loan::ACTIVE_STATUSES)
            ->when($kind === 'commodity', fn ($q) => $q->where('loan_product_id', $commodityProduct ?? 0))
            ->when($kind === 'cash', fn ($q) => $q->where('loan_product_id', '!=', $commodityProduct ?? 0));
    }

    /** The loans matching the kind, status and search, for listing. */
    protected function filteredQuery(): Builder
    {
        return $this->matching()
            ->with(['member', 'product'])
            ->withMin(['schedules as next_due_date' => fn ($q) => $q->reorder()->where('status', '!=', LoanRepaymentSchedule::STATUS_PAID)], 'due_date')
            ->withCount(['schedules as overdue_installments' => fn ($q) => $q->reorder()
                ->where('status', '!=', LoanRepaymentSchedule::STATUS_PAID)
                ->whereDate('due_date', '<', today())])
            ->orderByDesc('disbursed_at')
            ->orderByDesc('id');
    }

    /** The loans matching the kind, status and search. */
    protected function matching(): Builder
    {
        $search = trim($this->search);

        return $this->baseQuery()
            ->when(in_array($this->status, Loan::ACTIVE_STATUSES, true), fn ($q) => $q->where('loans.status', $this->status))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('loan_no', 'like', "%{$search}%")
                ->orWhereHas('member', fn ($m) => $m
                    ->where('full_name', 'like', "%{$search}%")
                    ->orWhere('staff_id', 'like', "%{$search}%")
                    ->orWhere('ippis_number', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%"))));
    }

    /** Count and money totals for a set of loans. */
    protected function totals(Builder $query): object
    {
        $row = (clone $query)->selectRaw('COUNT(*) as count, COALESCE(SUM(principal_amount), 0) as principal,
            COALESCE(SUM(total_repayable), 0) as repayable, COALESCE(SUM(outstanding_balance), 0) as outstanding,
            COALESCE(SUM(monthly_installment), 0) as monthly')->first();

        return (object) [
            'count' => (int) $row->count,
            'principal' => (float) $row->principal,
            'repayable' => (float) $row->repayable,
            'outstanding' => (float) $row->outstanding,
            'repaid' => max(0, (float) $row->repayable - (float) $row->outstanding),
            'monthly' => (float) $row->monthly,
        ];
    }

    public function export(): StreamedResponse
    {
        abort_unless(Auth::user()->can('treasurer_review_loan'), 403);
        $loans = $this->filteredQuery()->get();
        $label = ['cash' => 'cash', 'commodity' => 'commodity'][$this->kind] ?? 'all';

        return response()->streamDownload(function () use ($loans) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['S/N', 'Loan No.', 'Member', 'Staff No.', 'Department', 'Kind', 'Loan Product', 'Principal', 'Total Repayable',
                'Repaid', 'Outstanding', 'Monthly Installment', 'Tenure (months)', 'Disbursed On', 'Next Due', 'Overdue Installments', 'Status']);

            foreach ($loans->values() as $i => $loan) {
                fputcsv($handle, [
                    $i + 1,
                    $loan->loan_no,
                    $loan->member->full_name,
                    Csv::text($loan->member->staff_id),
                    $loan->member->department,
                    $loan->product?->code === LoanProduct::COMMODITY ? 'Commodity' : 'Cash',
                    $loan->product?->name,
                    number_format((float) $loan->principal_amount, 2, '.', ''),
                    number_format((float) $loan->total_repayable, 2, '.', ''),
                    number_format($loan->totalPaid(), 2, '.', ''),
                    number_format((float) $loan->outstanding_balance, 2, '.', ''),
                    number_format((float) $loan->monthly_installment, 2, '.', ''),
                    $loan->tenure_months,
                    $loan->disbursed_at?->format('Y-m-d'),
                    $loan->next_due_date ? \Illuminate\Support\Carbon::parse($loan->next_due_date)->format('Y-m-d') : '',
                    $loan->overdue_installments,
                    ucfirst($loan->status),
                ]);
            }

            fputcsv($handle, ['', 'TOTAL ('.$loans->count().')', '', '', '', '', '',
                number_format((float) $loans->sum('principal_amount'), 2, '.', ''),
                number_format((float) $loans->sum('total_repayable'), 2, '.', ''),
                number_format((float) $loans->sum(fn ($l) => $l->totalPaid()), 2, '.', ''),
                number_format((float) $loans->sum('outstanding_balance'), 2, '.', ''),
                number_format((float) $loans->sum('monthly_installment'), 2, '.', ''), '', '', '', '', '']);
            fclose($handle);
        }, "active-loans-{$label}-".now()->format('Y-m-d_His').'.csv', ['Content-Type' => 'text/csv']);
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $query = $this->filteredQuery();

        return view('livewire.treasurer.active-loans', [
            'loans' => $query->paginate(20),
            'cash' => $this->totals($this->baseQuery('cash')),
            'commodity' => $this->totals($this->baseQuery('commodity')),
            'shown' => $this->totals($this->matching()),
            'commodityProductId' => LoanProduct::where('code', LoanProduct::COMMODITY)->value('id'),
        ]);
    }
}
