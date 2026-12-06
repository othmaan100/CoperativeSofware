<?php

namespace Tests\Feature;

use App\Livewire\Members\ContributionHistory;
use App\Livewire\Treasurer\ContributionChangeRequests;
use App\Livewire\Treasurer\MemberContributions;
use App\Models\ActivityLog;
use App\Models\ContributionChangeRequest;
use App\Models\Member;
use App\Models\User;
use App\Notifications\ContributionAmountChangedNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class MemberContributionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(SettingsSeeder::class);
    }

    protected function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    protected function activeMember(array $attributes = []): Member
    {
        return Member::factory()->create(array_merge([
            'user_id' => $this->user('member')->id,
            'status' => 'active',
            'membership_no' => 'FCE/'.fake()->unique()->numerify('####'),
            'approved_monthly_contribution' => 10000,
        ], $attributes));
    }

    public function test_treasurer_finds_a_member_and_changes_their_monthly_contribution(): void
    {
        Notification::fake();
        $treasurer = $this->user('treasurer');
        $member = $this->activeMember(['full_name' => 'Aisha Bello', 'staff_id' => 'FCE101082']);
        $this->activeMember(['full_name' => 'Musa Garba', 'staff_id' => 'FCE100200']);
        Member::factory()->create(['user_id' => $this->user('applicant')->id, 'status' => 'pending', 'full_name' => 'Pending Person']);

        $component = Livewire::actingAs($treasurer)
            ->test(MemberContributions::class)
            ->assertSee('Aisha Bello')
            ->assertSee('Musa Garba')
            ->assertDontSee('Pending Person')
            ->set('search', 'FCE101082')
            ->assertSee('Aisha Bello')
            ->assertDontSee('Musa Garba')
            ->call('edit', $member->id)
            ->assertSee('Current: <strong>₦10,000.00</strong>', false)
            // A reason is required, and the minimum applies.
            ->set('new_amount', '15000')
            ->call('save')
            ->assertHasErrors('reason')
            ->set('new_amount', '100')
            ->set('reason', 'Written request')
            ->call('save')
            ->assertHasErrors('new_amount')
            ->set('new_amount', '15000')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('editingId', null);

        $this->assertEquals(15000, (float) $member->fresh()->approved_monthly_contribution);

        $change = ContributionChangeRequest::where('member_id', $member->id)->sole();
        $this->assertSame('approved', $change->status);
        $this->assertEquals(10000, (float) $change->current_amount);
        $this->assertEquals(15000, (float) $change->approved_amount);
        $this->assertSame($treasurer->id, $change->reviewed_by);
        $this->assertSame('Written request', $change->review_note);

        $this->assertTrue(ActivityLog::where('action', 'member.contribution_changed')->exists());
        Notification::assertSentTo($member->user, ContributionAmountChangedNotification::class,
            fn ($n) => str_contains($n->body(), '₦15,000.00') && str_contains($n->body(), 'Written request'));

        // The member's history shows it as the Treasurer's change.
        Livewire::actingAs($member->user)
            ->test(ContributionHistory::class, ['member' => $member])
            ->assertSee('Changed by Treasurer')
            ->assertSee('Treasurer: Written request')
            ->assertSee('₦15,000.00');
    }

    public function test_a_pending_member_request_is_closed_by_the_treasurers_change(): void
    {
        $treasurer = $this->user('treasurer');
        $member = $this->activeMember();
        $pending = ContributionChangeRequest::create([
            'member_id' => $member->id,
            'current_amount' => 10000,
            'requested_amount' => 20000,
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        Livewire::actingAs($treasurer)
            ->test(MemberContributions::class)
            ->assertSee('Has a change request awaiting review')
            ->call('edit', $member->id)
            ->set('new_amount', '12000')
            ->set('reason', 'Agreed with member')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('rejected', $pending->fresh()->status);
        $this->assertStringContainsString('Replaced by the Treasurer', $pending->fresh()->review_note);
        $this->assertEquals(12000, (float) $member->fresh()->approved_monthly_contribution);

        // It no longer waits on the review page, so it can't overwrite the new amount.
        Livewire::actingAs($treasurer)
            ->test(ContributionChangeRequests::class)
            ->assertViewHas('requests', fn ($r) => $r->total() === 0);
    }

    public function test_unchanged_amount_is_rejected_and_inactive_members_cannot_be_changed(): void
    {
        $treasurer = $this->user('treasurer');
        $member = $this->activeMember();

        Livewire::actingAs($treasurer)
            ->test(MemberContributions::class)
            ->call('edit', $member->id)
            ->set('new_amount', '10000')
            ->set('reason', 'No change')
            ->call('save')
            ->assertHasErrors('new_amount');

        $this->assertSame(0, ContributionChangeRequest::count());

        $suspended = $this->activeMember(['status' => 'suspended']);
        Livewire::actingAs($treasurer)
            ->test(MemberContributions::class)
            ->call('edit', $suspended->id)
            ->assertForbidden();
    }

    public function test_only_staff_who_can_adjust_contributions_see_the_page_and_dashboard_card(): void
    {
        $this->actingAs($this->user('treasurer'))
            ->get(route('dashboard'))
            ->assertSee('Member Monthly Contributions')
            ->assertSee(route('treasurer.member-contributions'));

        $this->actingAs($this->user('treasurer'))
            ->get(route('treasurer.member-contributions'))
            ->assertOk();

        $member = $this->activeMember();
        $this->actingAs($member->user)
            ->get(route('treasurer.member-contributions'))
            ->assertForbidden();

        $this->actingAs($member->user)
            ->get(route('dashboard'))
            ->assertDontSee('Member Monthly Contributions');
    }
}
