<?php

namespace Tests\Feature;

use App\Livewire\Members\MemberShow;
use App\Livewire\Members\WithdrawalHistory;
use App\Models\Member;
use App\Models\SavingsAccount;
use App\Models\SavingsProduct;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SavingsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MemberWithdrawalHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seed(SavingsSeeder::class);
    }

    protected function memberWithWithdrawals(): Member
    {
        $user = User::factory()->create();
        $user->assignRole('member');
        $member = Member::factory()->create(['user_id' => $user->id, 'status' => 'active', 'membership_no' => 'FCE/'.str_pad((string) (Member::count() + 58), 4, '0', STR_PAD_LEFT)]);
        $account = SavingsAccount::openFor($member, SavingsProduct::where('code', SavingsProduct::REGULAR)->firstOrFail());

        $make = fn (string $status, float $requested, ?float $approved, string $bank, string $number, int $daysAgo, array $extra = []) => WithdrawalRequest::create(array_merge([
            'member_id' => $member->id,
            'savings_account_id' => $account->id,
            'requested_amount' => $requested,
            'approved_amount' => $approved,
            'bank_name' => $bank,
            'account_number' => $number,
            'account_name' => $member->full_name,
            'status' => $status,
            'requested_at' => now()->subDays($daysAgo),
        ], $extra));

        $make('disbursed', 20000, 15000, 'Zenith Bank', '0011223344', 60, ['disbursed_at' => now()->subDays(50)]);
        $make('disbursed', 10000, 10000, 'Access Bank', '0099887766', 30, ['disbursed_at' => now()->subDays(25)]);
        $make('chairman_declined', 50000, 50000, 'Zenith Bank', '0011223344', 20, ['chairman_note' => 'Funds are low this month']);
        $make('treasurer_approved', 8000, 7000, 'GTBank', '0123123123', 2);

        return $member;
    }

    public function test_member_record_shows_the_members_withdrawal_history(): void
    {
        $member = $this->memberWithWithdrawals();
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        Livewire::actingAs($treasurer)
            ->test(WithdrawalHistory::class, ['member' => $member])
            ->assertSee('Withdrawal History')
            ->assertViewHas('totalDisbursed', 25000.0)
            ->assertViewHas('disbursedCount', 2)
            ->assertViewHas('inProgressTotal', 7000.0)
            ->assertViewHas('unsuccessfulCount', 1)
            ->assertSee('₦25,000.00')
            ->assertSee('Access Bank')
            ->assertSee('0099887766')
            ->assertSee('Chairman Declined')
            ->assertSee('Funds are low this month')
            // Newest first.
            ->assertSeeInOrder(['GTBank', 'Chairman Declined', 'Access Bank', 'Zenith Bank']);

        $this->actingAs($treasurer)->get(route('members.show', $member))
            ->assertOk()
            ->assertSee('Withdrawal History')
            ->assertSee('0123123123');
    }

    public function test_withdrawal_history_only_shows_this_members_requests(): void
    {
        $member = $this->memberWithWithdrawals();
        $other = $this->memberWithWithdrawals();
        WithdrawalRequest::where('member_id', $other->id)->update(['bank_name' => 'Other Person Bank']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        Livewire::actingAs($treasurer)
            ->test(WithdrawalHistory::class, ['member' => $member])
            ->assertViewHas('requests', fn ($r) => $r->count() === 4)
            ->assertDontSee('Other Person Bank');
    }

    public function test_a_member_without_withdrawals_sees_an_empty_history(): void
    {
        $user = User::factory()->create();
        $user->assignRole('member');
        $member = Member::factory()->create(['user_id' => $user->id, 'status' => 'active']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        Livewire::actingAs($treasurer)
            ->test(WithdrawalHistory::class, ['member' => $member])
            ->assertSee('No withdrawal requests yet.')
            ->assertDontSee('Share Withdrawals');
    }

    public function test_someone_who_cannot_view_the_member_cannot_see_their_withdrawals(): void
    {
        $member = $this->memberWithWithdrawals();
        $stranger = User::factory()->create();
        $stranger->assignRole('member');

        Livewire::actingAs($stranger)
            ->test(WithdrawalHistory::class, ['member' => $member])
            ->assertForbidden();
    }
}
