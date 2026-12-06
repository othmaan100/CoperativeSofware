<?php

namespace App\Livewire\Treasurer;

use App\Models\ActivityLog;
use App\Models\ContributionChangeRequest;
use App\Models\Member;
use App\Models\Setting;
use App\Notifications\ContributionAmountChangedNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public ?int $editingId = null;

    public string $new_amount = '';

    public string $reason = '';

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
        $member = $this->activeMember($memberId);

        $this->editingId = $member->id;
        $this->new_amount = number_format((float) $member->approved_monthly_contribution, 2, '.', '');
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function closeModal(): void
    {
        $this->reset(['editingId', 'new_amount', 'reason']);
        $this->resetErrorBag();
    }

    protected function activeMember(int $memberId): Member
    {
        $member = Member::findOrFail($memberId);
        abort_unless($member->status === 'active', 403, 'Only an active member\'s contribution can be changed.');

        return $member;
    }

    public function save(): void
    {
        abort_unless(Auth::user()->can('adjust_contribution'), 403);

        $member = $this->activeMember((int) $this->editingId);
        $minimum = (float) Setting::get('minimum_monthly_contribution', 5000);

        $validated = $this->validate([
            'new_amount' => ['required', 'numeric', "min:{$minimum}", 'max:100000000'],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'new_amount.min' => 'The monthly contribution cannot be less than ₦'.number_format($minimum, 2).'.',
            'reason.required' => 'Please give the reason for the change; the member will see it.',
        ]);

        $from = (float) $member->approved_monthly_contribution;
        $to = round((float) $validated['new_amount'], 2);

        if (bccomp((string) $from, (string) $to, 2) === 0) {
            $this->addError('new_amount', 'This is already the member\'s monthly contribution.');

            return;
        }

        $userId = Auth::id();

        DB::transaction(function () use ($member, $from, $to, $validated, $userId) {
            // A request the member is still waiting on is settled by this
            // change, so it can't later be approved over the new amount.
            $superseded = $member->contributionChangeRequests()->where('status', 'pending')->get();
            foreach ($superseded as $pending) {
                $pending->update([
                    'status' => 'rejected',
                    'reviewed_by' => $userId,
                    'reviewed_at' => now(),
                    'review_note' => 'Replaced by the Treasurer\'s change to ₦'.number_format($to, 2).'.',
                ]);
            }

            $change = ContributionChangeRequest::create([
                'member_id' => $member->id,
                'current_amount' => $from,
                'requested_amount' => $to,
                'approved_amount' => $to,
                'reason' => null,
                'status' => 'approved',
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
                'review_note' => $validated['reason'],
                'requested_at' => now(),
            ]);

            $member->update(['approved_monthly_contribution' => $to]);

            $member->logEvent('contribution_changed_by_treasurer', [
                'change_request_id' => $change->id,
                'from' => $from,
                'to' => $to,
                'reason' => $validated['reason'],
                'superseded_request_ids' => $superseded->pluck('id')->all(),
            ], $userId);
        });

        ActivityLog::record(
            action: 'member.contribution_changed',
            description: "Changed monthly contribution for {$member->full_name} ({$member->staff_id}) from ₦".number_format($from, 2).' to ₦'.number_format($to, 2).'.',
            subject: $member,
            properties: ['from' => $from, 'to' => $to, 'reason' => $validated['reason']],
        );

        $member->user?->notify(new ContributionAmountChangedNotification($from, $to, $validated['reason']));

        session()->flash('status', "Monthly contribution for {$member->full_name} changed to ₦".number_format($to, 2).'.');
        $this->closeModal();
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $term = trim($this->search);

        $members = Member::query()
            ->where('status', 'active')
            ->when($term !== '', function ($query) use ($term) {
                $like = '%'.$term.'%';
                $query->where(fn ($q) => $q->where('full_name', 'like', $like)
                    ->orWhere('staff_id', 'like', $like)
                    ->orWhere('ippis_number', 'like', $like)
                    ->orWhere('membership_no', 'like', $like));
            })
            ->withCount(['contributionChangeRequests as pending_requests_count' => fn ($q) => $q->where('status', 'pending')])
            ->orderBy('full_name')
            ->paginate(20);

        return view('livewire.treasurer.member-contributions', [
            'members' => $members,
            'editing' => $this->editingId ? Member::withCount(['contributionChangeRequests as pending_requests_count' => fn ($q) => $q->where('status', 'pending')])->find($this->editingId) : null,
            'minimum' => (float) Setting::get('minimum_monthly_contribution', 5000),
            'totalMonthly' => (float) Member::where('status', 'active')->sum('approved_monthly_contribution'),
        ]);
    }
}
