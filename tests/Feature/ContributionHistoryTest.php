<?php

namespace Tests\Feature;

use App\Livewire\Members\ContributionHistory;
use App\Livewire\Members\MemberShow;
use App\Livewire\Savings\MySavings;
use App\Models\ContributionChangeRequest;
use App\Models\Member;
use App\Models\ReversalRequest;
use App\Models\SavingsAccount;
use App\Models\SavingsProduct;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SavingsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ContributionHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seed(SavingsSeeder::class);
    }

    /**
     * A member approved at ₦5,000 in Jan 2026, raised to ₦8,000 in March,
     * with contributions posted for January to April (April short-paid) and
     * one contribution reversed.
     */
    protected function memberWithHistory(): array
    {
        $treasurer = User::factory()->create(['name' => 'Tunde Treasurer']);
        $treasurer->assignRole('treasurer');

        $user = User::factory()->create();
        $user->assignRole('member');

        $member = Member::factory()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'membership_no' => 'FCE/0001',
            'preferred_monthly_contribution' => 5000,
            'approved_monthly_contribution' => 8000,
            'approved_at' => Carbon::parse('2026-01-05'),
        ]);
        $member->logEvent('application_approved', ['approved_monthly_contribution' => 5000, 'adjusted' => false], $treasurer->id);

        ContributionChangeRequest::create([
            'member_id' => $member->id,
            'current_amount' => 5000,
            'requested_amount' => 10000,
            'approved_amount' => 8000,
            'reason' => 'Saving for a house',
            'status' => 'approved',
            'reviewed_by' => $treasurer->id,
            'reviewed_at' => Carbon::parse('2026-03-10'),
            'review_note' => 'Capped by policy',
            'requested_at' => Carbon::parse('2026-03-01'),
        ]);
        ContributionChangeRequest::create([
            'member_id' => $member->id,
            'current_amount' => 8000,
            'requested_amount' => 12000,
            'status' => 'pending',
            'requested_at' => Carbon::parse('2026-05-02'),
        ]);

        $account = SavingsAccount::openFor($member, SavingsProduct::where('code', SavingsProduct::REGULAR)->firstOrFail());

        $post = fn (string $period, float $amount) => $account->recordTransaction(
            type: 'contribution_deduction',
            amount: $amount,
            description: "Monthly contribution for {$period}",
            postedBy: $treasurer->id,
            reference: "BATCH-{$period}",
            postedAt: Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->startOfDay(),
        );

        $post('2026-01', 5000);
        $duplicate = $post('2026-02', 5000);
        $post('2026-02', 5000);
        $post('2026-03', 8000);
        $post('2026-04', 7000);

        ReversalRequest::create([
            'original_transaction_id' => $duplicate->id,
            'reason' => 'Posted twice',
            'initiated_by' => $treasurer->id,
            'status' => 'applied',
            'requested_at' => now(),
        ]);

        return [$member, $user, $treasurer];
    }

    public function test_history_shows_amount_changes_and_a_running_total_of_contributions(): void
    {
        [$member, $user, $treasurer] = $this->memberWithHistory();

        Livewire::actingAs($treasurer)
            ->test(ContributionHistory::class, ['member' => $member])
            // 5,000 + 5,000 + 8,000 + 7,000; the reversed duplicate is not counted.
            ->assertViewHas('totalContributed', 25000.0)
            ->assertViewHas('monthsContributed', 4)
            ->assertSee('₦25,000.00')
            // Amount changes, newest first: pending request, approved change, starting amount.
            ->assertSeeInOrder(['₦12,000.00', 'Awaiting Treasurer', '₦10,000.00', '₦8,000.00', 'Approved', 'Membership approved', '₦5,000.00'])
            ->assertSee('Reason: Saving for a house')
            ->assertSee('Treasurer: Capped by policy')
            ->assertSee('Tunde Treasurer')
            // The reversed contribution is listed but marked, and April's short payment is flagged.
            ->assertSee('Reversed — not counted')
            ->assertSee('Differs from rate')
            ->assertViewHas('postings', function ($rows) {
                $byMonth = $rows->reverse()->values();

                return $byMonth[0]['running'] === 5000.0
                    && $byMonth[1]['reversed'] === true
                    && $byMonth[2]['running'] === 10000.0
                    && $byMonth[3]['expected'] === 8000.0 && ! $byMonth[3]['differs']
                    && $byMonth[4]['expected'] === 8000.0 && $byMonth[4]['differs']
                    && $byMonth[4]['running'] === 25000.0
                    && ! $byMonth[0]['differs'];
            });
    }

    public function test_the_member_sees_their_own_history_and_officials_see_it_on_the_member_page(): void
    {
        [$member, $user, $treasurer] = $this->memberWithHistory();

        Livewire::actingAs($user)
            ->test(MySavings::class)
            ->assertSeeLivewire(ContributionHistory::class);

        Livewire::actingAs($treasurer)
            ->test(MemberShow::class, ['member' => $member])
            ->assertSeeLivewire(ContributionHistory::class);
    }

    public function test_another_member_cannot_view_someone_elses_history(): void
    {
        [$member] = $this->memberWithHistory();

        $other = User::factory()->create();
        $other->assignRole('member');

        Livewire::actingAs($other)
            ->test(ContributionHistory::class, ['member' => $member])
            ->assertForbidden();
    }
}
