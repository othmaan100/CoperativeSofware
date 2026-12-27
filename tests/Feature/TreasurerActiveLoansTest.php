<?php

namespace Tests\Feature;

use App\Livewire\Treasurer\ActiveLoans;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\LoanSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SavingsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TreasurerActiveLoansTest extends TestCase
{
    use RefreshDatabase;

    protected User $treasurer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seed(SavingsSeeder::class);
        $this->seed(LoanSeeder::class);

        $this->treasurer = User::factory()->create();
        $this->treasurer->assignRole('treasurer');
    }

    protected function loan(string $memberName, string $productCode, float $principal, float $outstanding, string $status = 'active', int $monthsAgo = 3): Loan
    {
        $member = Member::factory()->create(['full_name' => $memberName, 'status' => 'active']);
        $loan = Loan::create([
            'member_id' => $member->id,
            'loan_product_id' => LoanProduct::where('code', $productCode)->firstOrFail()->id,
            'loan_no' => Loan::generateLoanNo(),
            'principal_amount' => $principal,
            'interest_admin_pct' => 0,
            'interest_profit_pct' => 0,
            'total_interest' => 0,
            'interest_admin_amount' => 0,
            'interest_profit_amount' => 0,
            'total_repayable' => $principal,
            'tenure_months' => 10,
            'monthly_installment' => $principal / 10,
            'outstanding_balance' => $outstanding,
            'status' => $status,
            'applied_at' => now()->subMonths($monthsAgo),
            'disbursed_at' => in_array($status, Loan::ACTIVE_STATUSES, true) || $status === 'closed' ? now()->subMonths($monthsAgo) : null,
        ]);
        $loan->generateSchedule(now()->subMonths($monthsAgo));

        return $loan;
    }

    public function test_treasurer_sees_all_active_cash_and_commodity_loans(): void
    {
        $cash = $this->loan('Amina Cash', LoanProduct::REGULAR, 100000, 70000);
        $emergency = $this->loan('Bala Emergency', LoanProduct::EMERGENCY, 20000, 20000, 'overdue');
        $goods = $this->loan('Chika Goods', LoanProduct::COMMODITY, 50000, 45000, 'disbursed');
        $this->loan('Dauda Pending', LoanProduct::REGULAR, 80000, 80000, 'pending');
        $this->loan('Esther Closed', LoanProduct::REGULAR, 30000, 0, 'closed');

        $page = Livewire::actingAs($this->treasurer)->test(ActiveLoans::class)
            ->assertSee('Amina Cash')
            ->assertSee('Bala Emergency')
            ->assertSee('Chika Goods')
            ->assertDontSee('Dauda Pending')
            ->assertDontSee('Esther Closed')
            ->assertSee($cash->loan_no)
            ->assertViewHas('cash', fn ($t) => $t->count === 2 && $t->outstanding === 90000.0 && $t->repaid === 30000.0)
            ->assertViewHas('commodity', fn ($t) => $t->count === 1 && $t->outstanding === 45000.0)
            ->assertSee('₦135,000.00')
            // Overdue installments are pointed out.
            ->assertSee('installments overdue');

        $page->call('setKind', 'commodity')
            ->assertSee('Chika Goods')
            ->assertDontSee('Amina Cash')
            ->assertViewHas('loans', fn ($l) => $l->total() === 1);

        $page->call('setKind', 'cash')
            ->assertSee('Amina Cash')
            ->assertSee('Bala Emergency')
            ->assertDontSee('Chika Goods');

        $page->call('setKind', 'all')->set('status', 'overdue')
            ->assertSee('Bala Emergency')
            ->assertDontSee('Amina Cash');

        $page->set('status', '')->set('search', 'chika')
            ->assertSee('Chika Goods')
            ->assertDontSee('Amina Cash')
            ->assertViewHas('shown', fn ($t) => $t->count === 1);

        $page->set('search', $emergency->loan_no)->assertSee('Bala Emergency')->assertDontSee('Chika Goods');
        $this->assertNotNull($goods);
    }

    public function test_the_page_is_linked_and_needs_the_loan_review_permission(): void
    {
        $this->actingAs($this->treasurer)->get(route('treasurer.active-loans'))->assertOk()->assertSee('Active Loans');
        $this->actingAs($this->treasurer)->get(route('dashboard'))->assertSee(route('treasurer.active-loans'));

        $member = User::factory()->create();
        $member->assignRole('member');
        $this->actingAs($member)->get(route('treasurer.active-loans'))->assertForbidden();
    }

    public function test_dashboard_shows_active_commodity_loans(): void
    {
        $this->loan('Amina Cash', LoanProduct::REGULAR, 100000, 70000);
        $this->loan('Chika Goods', LoanProduct::COMMODITY, 50000, 45000);
        $this->loan('Dauda Goods', LoanProduct::COMMODITY, 30000, 12500, 'overdue');
        $this->loan('Ese Closed', LoanProduct::COMMODITY, 20000, 0, 'closed');

        $this->actingAs($this->treasurer)->get(route('dashboard'))
            ->assertSee('Active Commodity Loans')
            ->assertSee(route('treasurer.active-loans', ['kind' => 'commodity']), false)
            ->assertSee('2 active · ₦57,500.00 outstanding');

        $member = User::factory()->create();
        $member->assignRole('member');
        $this->actingAs($member)->get(route('dashboard'))->assertDontSee('Active Commodity Loans');
    }

    public function test_active_loans_export_lists_the_loans_shown(): void
    {
        $this->loan('Amina Cash', LoanProduct::REGULAR, 100000, 70000);
        $this->loan('Chika Goods', LoanProduct::COMMODITY, 50000, 45000);

        $this->actingAs($this->treasurer);
        $component = new ActiveLoans();
        $component->kind = 'commodity';
        ob_start();
        $component->export()->sendContent();
        $csv = ob_get_clean();

        $this->assertStringContainsString('Loan No.', $csv);
        $this->assertStringContainsString('Chika Goods', $csv);
        $this->assertStringContainsString('Commodity', $csv);
        $this->assertStringNotContainsString('Amina Cash', $csv);
        $this->assertStringContainsString('45000.00', $csv);
        $this->assertStringContainsString('TOTAL (1)', $csv);
    }
}
