<?php

namespace App\Livewire\Treasurer;

use App\Livewire\Concerns\ChangesMonthlyContribution;
use App\Models\Member;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The Treasurer changes an active member's monthly contribution directly,
 * without waiting for the member to request it. Each change is kept as an
 * approved change record, so it appears in the member's contribution
 * history alongside the member's own requests.
 */
class MemberContributions extends Component
{
    use ChangesMonthlyContribution;
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public ?int $editingId = null;

    public function mount(): void
    {
        abort_unless(Auth::user()->can('adjust_contribution'), 403);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function edit(int $memberId): void
    {
        $member = Member::findOrFail($memberId);
        $this->startContributionChange($member);
        $this->editingId = $member->id;
    }

    public function closeModal(): void
    {
        $this->reset(['editingId', 'new_amount', 'reason']);
        $this->resetErrorBag();
    }

    public function save(): void
    {
        if ($this->applyContributionChange(Member::findOrFail((int) $this->editingId))) {
            $this->closeModal();
        }
    }

    protected function withPendingCount()
    {
        return Member::query()->withCount(['contributionChangeRequests as pending_requests_count' => fn ($q) => $q->where('status', 'pending')]);
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $term = trim($this->search);

        $members = $this->withPendingCount()
            ->where('status', 'active')
            ->when($term !== '', function ($query) use ($term) {
                $like = '%'.$term.'%';
                $query->where(fn ($q) => $q->where('full_name', 'like', $like)
                    ->orWhere('staff_id', 'like', $like)
                    ->orWhere('ippis_number', 'like', $like)
                    ->orWhere('membership_no', 'like', $like));
            })
            ->orderBy('full_name')
            ->paginate(20);

        return view('livewire.treasurer.member-contributions', [
            'members' => $members,
            'editing' => $this->editingId ? $this->withPendingCount()->find($this->editingId) : null,
            'minimum' => $this->minimumMonthlyContribution(),
            'totalMonthly' => (float) Member::where('status', 'active')->sum('approved_monthly_contribution'),
        ]);
    }
}
