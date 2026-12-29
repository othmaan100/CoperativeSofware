<?php

namespace Tests\Feature;

use App\Livewire\Commodities\CatalogueManager;
use App\Livewire\Commodities\CycleShow;
use App\Livewire\Commodities\RequestCommodity;
use App\Livewire\Treasurer\LoanRepaymentBatchShow;
use App\Livewire\Treasurer\LoanRepaymentBatches;
use App\Models\CommodityCycle;
use App\Models\CommodityItem;
use App\Models\CommodityRequest;
use App\Models\Loan;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\CommodityCatalogueSeeder;
use Database\Seeders\LoanSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SavingsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

class CommodityLoanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seed(SavingsSeeder::class);
        $this->seed(LoanSeeder::class);
        $this->seed(CommodityCatalogueSeeder::class);
    }

    protected function makeActiveMember(array $overrides = []): Member
    {
        $user = User::factory()->create();
        $user->assignRole('member');

        return Member::factory()->create(array_merge([
            'user_id' => $user->id,
            'status' => 'active',
            'applied_at' => now()->subYear(),
        ], $overrides));
    }

    protected function openCycle(User $secretary, int $deadlineDays = 14): CommodityCycle
    {
        return CommodityCycle::create([
            'name' => 'Test Cycle',
            'request_deadline' => now()->addDays($deadlineDays)->toDateString(),
            'status' => CommodityCycle::STATUS_OPEN,
            'opened_by' => $secretary->id,
        ]);
    }

    /**
     * A cycle already through pricing and the approval chain, with one member's
     * priced request: 2 bags of sugar @ ₦60,000 and 3 cartons of spaghetti @ ₦10,000
     * (₦150,000 requested), 10% markup, 3-month tenure.
     */
    protected function authorizedCycleWithRequest(): array
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        $storeOfficer = User::factory()->create();
        $storeOfficer->assignRole('store_officer');

        $cycle = $this->openCycle($secretary);
        $cycle->update([
            'status' => CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED,
            'markup_admin_pct' => 2, 'markup_profit_pct' => 8,
            'tenure_months' => 3, 'moratorium_months' => 1,
        ]);

        $member = $this->makeActiveMember(['staff_id' => 'FCET-8101']);
        $request = CommodityRequest::create([
            'commodity_cycle_id' => $cycle->id, 'member_id' => $member->id,
            'commodity_subtotal' => 150000, 'markup_amount' => 15000, 'total_repayable' => 165000, 'monthly_installment' => 55000,
            'salary_deduction_authorized' => true, 'status' => CommodityRequest::STATUS_PRICED,
        ]);
        $sugar = $request->lines()->create(['commodity_item_id' => CommodityItem::where('description', 'BUA Sugar')->value('id'), 'quantity' => 2, 'unit_basis' => 'bag', 'fixed_unit_price' => 60000, 'line_total' => 120000]);
        $spaghetti = $request->lines()->create(['custom_item_text' => 'Spaghetti', 'quantity' => 3, 'unit_basis' => 'carton', 'fixed_unit_price' => 10000, 'line_total' => 30000]);

        return [$cycle, $request, $storeOfficer, $sugar, $spaghetti];
    }

    public function test_only_items_in_stock_are_released_and_charged(): void
    {
        [$cycle, $request, $storeOfficer, $sugar, $spaghetti] = $this->authorizedCycleWithRequest();

        // Sugar is not on ground; only 2 of the 3 cartons of spaghetti are.
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->call('openRelease', $request->id)
            ->assertSet("releaseQuantities.{$sugar->id}", '2')
            ->call('markNotInStock', $sugar->id)
            ->set("releaseQuantities.{$spaghetti->id}", '2')
            ->assertSee('₦22,000.00') // 20,000 released + 10% markup, previewed before confirming
            ->call('confirmRelease')
            ->assertHasErrors("releaseReasons.{$spaghetti->id}") // a shortfall needs a reason
            ->set("releaseReasons.{$spaghetti->id}", 'damaged')
            ->call('confirmRelease')
            ->assertHasNoErrors();

        $this->assertSame('not_in_stock', $sugar->fresh()->shortfall_reason);
        $this->assertSame('damaged', $spaghetti->fresh()->shortfall_reason);

        $request->refresh();
        $this->assertSame('active', $request->status);
        $this->assertEquals(20000, (float) $request->commodity_subtotal);
        $this->assertEquals(2000, (float) $request->markup_amount);
        $this->assertEquals(22000, (float) $request->total_repayable);
        $this->assertEquals(150000, $request->requestedSubtotal(), 'What was requested is still on record.');

        $this->assertEquals(0, (float) $sugar->fresh()->quantity_released);
        $this->assertEquals(2, (float) $spaghetti->fresh()->quantity_released);
        $this->assertEquals(20000, (float) $spaghetti->fresh()->released_line_total);

        $loan = Loan::findOrFail($request->loan_id);
        $this->assertEquals(20000, (float) $loan->principal_amount);
        $this->assertEquals(22000, (float) $loan->outstanding_balance);
        $this->assertEquals(round(22000 / 3, 2), (float) $loan->monthly_installment);
    }

    public function test_nothing_in_stock_closes_the_request_without_a_loan(): void
    {
        [$cycle, $request, $storeOfficer, $sugar, $spaghetti] = $this->authorizedCycleWithRequest();

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->call('openRelease', $request->id)
            ->call('markNotInStock', $sugar->id)
            ->call('markNotInStock', $spaghetti->id)
            ->assertSee('Close as Not Supplied')
            ->call('confirmRelease');

        $request->refresh();
        $this->assertSame(CommodityRequest::STATUS_NOT_SUPPLIED, $request->status);
        $this->assertNull($request->loan_id);
        $this->assertSame(0, Loan::count());
    }

    public function test_cannot_release_more_than_was_requested(): void
    {
        [$cycle, $request, $storeOfficer, $sugar] = $this->authorizedCycleWithRequest();

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->call('openRelease', $request->id)
            ->set("releaseQuantities.{$sugar->id}", '5')
            ->call('confirmRelease')
            ->assertHasErrors("releaseQuantities.{$sugar->id}");

        $this->assertSame('priced', $request->fresh()->status);
        $this->assertSame(0, Loan::count());
    }

    public function test_member_sees_what_was_released_and_charged(): void
    {
        [$cycle, $request, $storeOfficer, $sugar, $spaghetti] = $this->authorizedCycleWithRequest();
        $request->releaseGoods($storeOfficer->id, [$sugar->id => 0, $spaghetti->id => 3]);

        Livewire::actingAs($request->member->user)->test(RequestCommodity::class)
            ->assertSee('Not in stock')
            ->assertSee('of ₦150,000.00 requested')
            ->assertSee('only charged for what you received');
    }

    /** A priced cycle (awaiting the Auditor) with price rows, and two members' requests. */
    protected function pricedCycleWithTwoMembers(): array
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        $cycle = $this->openCycle($secretary);
        $cycle->update(['status' => CommodityCycle::STATUS_PRICED, 'markup_admin_pct' => 2, 'markup_profit_pct' => 8, 'tenure_months' => 2, 'moratorium_months' => 0]);

        $sugarId = CommodityItem::where('description', 'BUA Sugar')->value('id');
        $cycle->prices()->create(['commodity_item_id' => $sugarId, 'unit_price' => 60000, 'set_by' => $secretary->id, 'set_at' => now()]);

        $requests = [];
        foreach (['FCET-8201' => 3, 'FCET-8202' => 2] as $staffId => $bags) {
            $member = $this->makeActiveMember(['staff_id' => $staffId]);
            $request = CommodityRequest::create(['commodity_cycle_id' => $cycle->id, 'member_id' => $member->id, 'salary_deduction_authorized' => true, 'status' => CommodityRequest::STATUS_PRICED]);
            $request->lines()->create(['commodity_item_id' => $sugarId, 'quantity' => $bags, 'unit_basis' => 'bag', 'fixed_unit_price' => 60000, 'line_total' => $bags * 60000]);
            $requests[] = $request;
        }
        $cycle->recalculateRequestTotals();

        return [$cycle->fresh(), $requests, $cycle->prices()->first()];
    }

    public function test_auditor_can_correct_a_price_before_verifying(): void
    {
        [$cycle, [$first, $second], $price] = $this->pricedCycleWithTwoMembers();
        $auditor = User::factory()->create();
        $auditor->assignRole('auditor');

        Livewire::actingAs($auditor)->test(CycleShow::class, ['cycle' => $cycle])
            ->assertSee('Auditor: Verify Prices')
            ->assertSet("auditPrices.{$price->id}", '60000')
            ->set("auditPrices.{$price->id}", '55000')
            ->call('verify')
            ->assertHasNoErrors();

        $price->refresh();
        $this->assertSame('auditor_verified', $cycle->fresh()->status);
        $this->assertEquals(55000, (float) $price->unit_price);
        $this->assertEquals(60000, (float) $price->original_unit_price, "The Secretary's price is kept.");
        $this->assertSame($auditor->id, $price->revised_by);

        // 3 bags @ 55,000 = 165,000 + 10% = 181,500.
        $this->assertEquals(165000, (float) $first->fresh()->commodity_subtotal);
        $this->assertEquals(181500, (float) $first->fresh()->total_repayable);
        $this->assertEquals(55000, (float) $first->lines()->first()->fixed_unit_price);
    }

    public function test_store_officer_records_stock_and_release_is_capped_at_good_stock(): void
    {
        [$cycle, [$first, $second], $price] = $this->pricedCycleWithTwoMembers();
        $cycle->update(['status' => CommodityCycle::STATUS_AUDITOR_VERIFIED]);

        $storeOfficer = User::factory()->create();
        $storeOfficer->assignRole('store_officer');

        // 5 bags requested; only 4 in store, of which 1 is damaged → 3 good.
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->assertSee('Store Officer: Verify Stock in Store')
            ->assertSet("stockGood.{$price->id}", '5')
            ->set("stockGood.{$price->id}", '3')
            ->set("stockDamaged.{$price->id}", '1')
            ->call('approve')
            ->assertHasNoErrors();

        $price->refresh();
        $this->assertSame('store_approved', $cycle->fresh()->status);
        $this->assertEquals(3, (float) $price->quantity_in_store);
        $this->assertEquals(1, (float) $price->quantity_damaged);

        $cycle->update(['status' => CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED]);

        // First member takes all 3 good bags.
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->call('openRelease', $first->id)
            ->call('confirmRelease')
            ->assertHasNoErrors();
        $this->assertEquals(3, (float) $first->lines()->first()->quantity_released);

        // Second member: nothing left — pre-filled to 0 and can't be overridden.
        $secondLine = $second->lines()->first();
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->call('openRelease', $second->id)
            ->assertSet("releaseQuantities.{$secondLine->id}", '0')
            ->assertSet("releaseReasons.{$secondLine->id}", 'not_in_stock')
            ->set("releaseQuantities.{$secondLine->id}", '1')
            ->call('confirmRelease')
            ->assertHasErrors("releaseQuantities.{$secondLine->id}")
            ->set("releaseQuantities.{$secondLine->id}", '0')
            ->call('confirmRelease')
            ->assertHasNoErrors();

        $this->assertSame(CommodityRequest::STATUS_NOT_SUPPLIED, $second->fresh()->status);
        $this->assertEquals(0, $price->fresh()->quantityAvailable());
    }

    public function test_items_found_damaged_at_release_are_moved_out_of_good_stock(): void
    {
        [$cycle, [$first], $price] = $this->pricedCycleWithTwoMembers();
        $price->update(['quantity_in_store' => 5, 'quantity_damaged' => 0]);
        $cycle->update(['status' => CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED]);
        $storeOfficer = User::factory()->create();
        $storeOfficer->assignRole('store_officer');

        $line = $first->lines()->first();

        // 3 requested, but 1 bag turns out torn — release 2.
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->call('openRelease', $first->id)
            ->set("releaseQuantities.{$line->id}", '2')
            ->set("releaseReasons.{$line->id}", 'damaged')
            ->call('confirmRelease')
            ->assertHasNoErrors();

        $price->refresh();
        $this->assertEquals(4, (float) $price->quantity_in_store, 'The torn bag is no longer counted as good stock.');
        $this->assertEquals(1, (float) $price->quantity_damaged);
        $this->assertEquals(2, $price->quantityAvailable(), '4 good − 2 released.');
        $this->assertEquals(120000, (float) $first->fresh()->commodity_subtotal, 'Charged for 2 bags only.');
    }

    public function test_member_cannot_request_again_while_a_previous_commodity_loan_is_still_active(): void
    {
        $member = $this->makeActiveMember(['staff_id' => 'FCET-8101']);
        $product = \App\Models\LoanProduct::where('code', 'commodity')->first();

        Loan::create([
            'member_id' => $member->id,
            'loan_product_id' => $product->id,
            'loan_no' => Loan::generateLoanNo(),
            'principal_amount' => 50000,
            'interest_admin_pct' => 2,
            'interest_profit_pct' => 8,
            'total_interest' => 5000,
            'interest_admin_amount' => 1000,
            'interest_profit_amount' => 4000,
            'total_repayable' => 55000,
            'tenure_months' => 3,
            'monthly_installment' => 18333.33,
            'outstanding_balance' => 55000,
            'status' => 'active',
            'applied_at' => now(),
            'disbursed_at' => now(),
            'disbursement_method' => 'goods',
        ]);

        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        $this->openCycle($secretary);

        $this->assertTrue($member->hasActiveCommodityLoan());

        Livewire::actingAs($member->user)->test(RequestCommodity::class);
        // The view itself blocks submission; verify no request row gets created via a direct submit attempt.
        try {
            Livewire::actingAs($member->user)->test(RequestCommodity::class)
                ->set('lines.0.custom_item_text', 'Rice')
                ->set('lines.0.quantity', '1')
                ->set('lines.0.unit_basis', 'bag')
                ->set('salary_deduction_authorized', true)
                ->call('submit');
            $this->fail('Expected submission to be blocked while a previous commodity loan is active.');
        } catch (\Throwable $e) {
            // Expected: abort_if() in submit() refuses the request.
        }

        $this->assertSame(0, CommodityRequest::count());
    }

    /** An authorized cycle with sugar priced at ₦60,000 a bag, requested by two members. */
    protected function authorizedSugarCycle(): array
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        $storeOfficer = User::factory()->create();
        $storeOfficer->assignRole('store_officer');

        $cycle = $this->openCycle($secretary);
        $cycle->update([
            'status' => CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED,
            'chairman_authorized_at' => now(),
            'markup_admin_pct' => 2, 'markup_profit_pct' => 8,
            'tenure_months' => 3, 'moratorium_months' => 1,
        ]);
        $sugarId = CommodityItem::where('description', 'BUA Sugar')->value('id');
        $price = $cycle->prices()->create(['commodity_item_id' => $sugarId, 'unit' => 'bag', 'unit_price' => 60000, 'set_by' => $secretary->id, 'set_at' => now()]);

        $requests = [];
        foreach ([['Aisha Released', 'FCET-8201', 2], ['Bello Waiting', 'FCET-8202', 1]] as [$name, $staffId, $bags]) {
            $member = $this->makeActiveMember(['full_name' => $name, 'staff_id' => $staffId]);
            $subtotal = 60000 * $bags;
            $request = CommodityRequest::create([
                'commodity_cycle_id' => $cycle->id, 'member_id' => $member->id,
                'commodity_subtotal' => $subtotal, 'markup_amount' => $subtotal * 0.1, 'total_repayable' => $subtotal * 1.1, 'monthly_installment' => round($subtotal * 1.1 / 3, 2),
                'salary_deduction_authorized' => true, 'status' => CommodityRequest::STATUS_PRICED,
            ]);
            $request->lines()->create(['commodity_item_id' => $sugarId, 'quantity' => $bags, 'unit_basis' => 'bag', 'fixed_unit_price' => 60000, 'line_total' => $subtotal]);
            $requests[] = $request;
        }

        return [$cycle, $price, $storeOfficer, $requests[0], $requests[1]];
    }

    public function test_store_officer_corrects_several_prices_at_once_for_members_not_yet_released(): void
    {
        [$cycle, $sugar, $storeOfficer, $released, $waiting] = $this->authorizedSugarCycle();

        // Bello also asked for 4 units of a second item, priced at 5,000.
        $item = CommodityItem::where('description', '!=', 'BUA Sugar')->orderBy('id')->firstOrFail();
        $second = $cycle->prices()->create(['commodity_item_id' => $item->id, 'unit' => $item->pack_unit, 'unit_price' => 5000, 'set_by' => $storeOfficer->id, 'set_at' => now()]);
        $waiting->lines()->create(['commodity_item_id' => $item->id, 'quantity' => 4, 'unit_basis' => $item->pack_unit, 'fixed_unit_price' => 5000, 'line_total' => 20000]);
        $waiting->update(['commodity_subtotal' => 80000, 'markup_amount' => 8000, 'total_repayable' => 88000, 'monthly_installment' => 29333.33]);

        // Aisha collects her sugar at the wrong price before the errors are found.
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->call('openRelease', $released->id)
            ->call('confirmRelease')
            ->assertHasNoErrors();
        $releasedLoan = $released->fresh()->loan;
        $this->assertEquals(120000, (float) $releasedLoan->principal_amount);

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->assertSee('Correct Prices')
            ->call('startPriceCorrections')
            ->assertSet("correctedPrices.{$sugar->id}", '60000')
            ->assertSet("correctedPrices.{$second->id}", '5000')
            ->call('savePriceCorrections')
            ->assertHasErrors(['correction_reason'])
            ->set('correction_reason', 'Prices came from the old market list; corrected from the supplier invoice.')
            ->call('savePriceCorrections')
            ->assertHasErrors(['correctedPrices'])
            ->set("correctedPrices.{$sugar->id}", '50000')
            ->set("correctedPrices.{$second->id}", '4000')
            ->assertSee('Save 2 Correction(s)')
            ->call('savePriceCorrections')
            ->assertHasNoErrors()
            ->assertSet('correctingPrices', false)
            ->assertSee('2 price(s) corrected and 1 member(s) not yet released re-priced')
            ->assertSee('Releases are paused until the Chairman re-authorizes')
            ->assertSee('corrected from the supplier invoice');

        // Bello is re-priced for both items: 50,000 + 16,000 = 66,000, + 10% markup over 3 months.
        $waiting->refresh();
        $this->assertEquals(66000, (float) $waiting->commodity_subtotal);
        $this->assertEquals(72600, (float) $waiting->total_repayable);
        $this->assertEquals(24200, (float) $waiting->monthly_installment);

        // Aisha's loan and request keep the price she was released at.
        $this->assertEquals(120000, (float) $releasedLoan->fresh()->principal_amount);
        $this->assertEquals(120000, (float) $released->fresh()->commodity_subtotal);
        $this->assertEquals(60000, (float) $released->lines()->first()->fixed_unit_price);

        // One log entry per item, sharing a batch; the cycle goes back to the Chairman.
        $logs = \App\Models\ActivityLog::where('action', 'commodity.price_corrected')->get();
        $this->assertCount(2, $logs);
        $this->assertCount(1, $logs->pluck('properties.batch')->unique());
        $cycle->refresh();
        $this->assertSame(CommodityCycle::STATUS_STORE_APPROVED, $cycle->status);
        $this->assertNull($cycle->chairman_authorized_at);

        // Release is blocked until the Chairman re-authorizes.
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])->call('openRelease', $waiting->id)->assertStatus(400);
        $this->assertNull($waiting->fresh()->loan_id);

        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');
        Livewire::actingAs($chairman)->test(CycleShow::class, ['cycle' => $cycle])->call('authorize_');

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->call('openRelease', $waiting->id)
            ->call('confirmRelease')
            ->assertHasNoErrors();
        $this->assertEquals(66000, (float) $waiting->fresh()->loan->principal_amount);
        $this->assertEquals(72600, (float) $waiting->fresh()->loan->total_repayable);
    }

    public function test_items_everyone_has_collected_cannot_be_corrected(): void
    {
        [$cycle, $sugar, $storeOfficer, $released, $waiting] = $this->authorizedSugarCycle();
        $waiting->update(['status' => CommodityRequest::STATUS_CANCELLED]);

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->call('openRelease', $released->id)
            ->call('confirmRelease');

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->call('startPriceCorrections')
            ->assertSee('All released')
            ->set("correctedPrices.{$sugar->id}", '50000')
            ->set('correction_reason', 'Trying to change a collected item')
            ->call('savePriceCorrections')
            ->assertHasErrors(['correctedPrices']);

        $this->assertEquals(60000, (float) $sugar->fresh()->unit_price);
    }

    public function test_item_prices_and_stock_list_can_be_searched(): void
    {
        [$cycle, $price, $storeOfficer] = $this->authorizedSugarCycle();
        $item = CommodityItem::where('description', '!=', 'BUA Sugar')->orderBy('id')->firstOrFail();
        $other = $cycle->prices()->create(['commodity_item_id' => $item->id, 'unit' => $item->pack_unit, 'unit_price' => 4500, 'set_by' => $storeOfficer->id, 'set_at' => now()]);

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->assertViewHas('shownItems', fn ($items) => $items->count() === 2)
            ->set('itemSearch', 'bua sugar')
            ->assertViewHas('shownItems', fn ($items) => $items->pluck('id')->all() === [$price->id])
            ->assertSee('Showing 1 of 2 item(s)')
            ->set('itemSearch', '4,500')
            ->assertViewHas('shownItems', fn ($items) => $items->pluck('id')->all() === [$other->id])
            ->set('itemSearch', '60000')
            ->assertViewHas('shownItems', fn ($items) => $items->pluck('id')->all() === [$price->id])
            ->set('itemSearch', 'no such thing')
            ->assertViewHas('shownItems', fn ($items) => $items->isEmpty())
            ->assertSee('No items match')
            ->set('itemSearch', '')
            ->assertViewHas('shownItems', fn ($items) => $items->count() === 2);
    }

    public function test_price_correction_is_only_for_the_store_officer_after_authorization(): void
    {
        [$cycle, $price, $storeOfficer] = $this->authorizedSugarCycle();

        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        Livewire::actingAs($secretary)->test(CycleShow::class, ['cycle' => $cycle])
            ->assertDontSee('Correct Prices')
            ->call('startPriceCorrections')
            ->assertForbidden();

        $cycle->update(['status' => CommodityCycle::STATUS_STORE_APPROVED]);
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->assertDontSee('Correct Prices')
            ->call('startPriceCorrections')
            ->assertStatus(400);

        $this->assertEquals(60000, (float) $price->fresh()->unit_price);
    }

    public function test_secretary_can_extend_the_deadline_of_an_open_cycle(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        $cycle = $this->openCycle($secretary, 3);
        $newDeadline = now()->addDays(10)->toDateString();

        Livewire::actingAs($secretary)->test(\App\Livewire\Commodities\CycleShow::class, ['cycle' => $cycle])
            ->assertSee('Extend / Change')
            ->call('editDeadline')
            ->assertSet('new_deadline', now()->addDays(3)->toDateString())
            ->set('new_deadline', $newDeadline)
            ->call('saveDeadline')
            ->assertHasNoErrors()
            ->assertSee('Request deadline extended');

        $this->assertSame($newDeadline, $cycle->fresh()->request_deadline->toDateString());
        $this->assertDatabaseHas('activity_logs', ['action' => 'commodity.deadline_changed']);
    }

    public function test_deadline_cannot_be_moved_into_the_past(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        $cycle = $this->openCycle($secretary, 3);

        Livewire::actingAs($secretary)->test(\App\Livewire\Commodities\CycleShow::class, ['cycle' => $cycle])
            ->call('editDeadline')
            ->set('new_deadline', now()->subDay()->toDateString())
            ->call('saveDeadline')
            ->assertHasErrors(['new_deadline']);

        $this->assertSame(now()->addDays(3)->toDateString(), $cycle->fresh()->request_deadline->toDateString());
    }

    public function test_deadline_can_only_be_changed_while_the_cycle_is_open(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        $cycle = $this->openCycle($secretary, 3);
        $cycle->update(['status' => CommodityCycle::STATUS_REQUESTS_CLOSED]);

        Livewire::actingAs($secretary)->test(\App\Livewire\Commodities\CycleShow::class, ['cycle' => $cycle])
            ->assertDontSee('Extend / Change')
            ->set('new_deadline', now()->addDays(20)->toDateString())
            ->call('saveDeadline')
            ->assertSee('only be changed while the cycle is open');

        $this->assertSame(now()->addDays(3)->toDateString(), $cycle->fresh()->request_deadline->toDateString());

        $member = $this->makeActiveMember();
        $open = $this->openCycle($secretary, 3);
        Livewire::actingAs($member->user)->test(\App\Livewire\Commodities\CycleShow::class, ['cycle' => $open])->assertForbidden();
    }

    public function test_expired_cycle_deadline_auto_closes_the_request_window(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');

        $cycle = CommodityCycle::create([
            'name' => 'Expired Cycle',
            'request_deadline' => now()->subDay()->toDateString(),
            'status' => CommodityCycle::STATUS_OPEN,
            'opened_by' => $secretary->id,
        ]);

        Artisan::call('commodities:close-expired-cycles');

        $this->assertSame('requests_closed', $cycle->fresh()->status);
    }

    public function test_catalogue_search_filters_by_description_type_brand_and_pack_unit(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');

        CommodityItem::create(['description' => 'Rice', 'type_brand' => 'Mama Gold', 'pack_unit' => '50kg bag', 'is_active' => true]);
        CommodityItem::create(['description' => 'Vegetable Oil', 'type_brand' => 'Power Oil', 'pack_unit' => '4 litres', 'is_active' => true]);
        CommodityItem::create(['description' => 'Spaghetti', 'type_brand' => 'Golden Penny', 'pack_unit' => 'carton', 'is_active' => true]);

        // Search by description.
        Livewire::actingAs($secretary)
            ->test(CatalogueManager::class)
            ->set('search', 'rice')
            ->assertSee('Rice')
            ->assertDontSee('Vegetable Oil')
            ->assertDontSee('Spaghetti');

        // Search by type/brand.
        Livewire::actingAs($secretary)
            ->test(CatalogueManager::class)
            ->set('search', 'Golden Penny')
            ->assertSee('Spaghetti')
            ->assertDontSee('Rice');

        // Search by pack/unit.
        Livewire::actingAs($secretary)
            ->test(CatalogueManager::class)
            ->set('search', 'litres')
            ->assertSee('Vegetable Oil')
            ->assertDontSee('Rice')
            ->assertDontSee('Spaghetti');

        // No match.
        Livewire::actingAs($secretary)
            ->test(CatalogueManager::class)
            ->set('search', 'nonexistent-item-xyz')
            ->assertSee('No catalogue items match your search.');
    }

    public function test_catalogue_displays_pack_unit_for_every_item(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');

        CommodityItem::create(['description' => 'Rice', 'type_brand' => 'Mama Gold', 'pack_unit' => '50kg bag', 'is_active' => true]);

        Livewire::actingAs($secretary)
            ->test(CatalogueManager::class)
            ->assertSee('50kg bag');
    }

    public function test_catalogue_action_buttons_are_large_and_status_changes_ask_first(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');

        $active = CommodityItem::create(['description' => 'Zebra Rice', 'pack_unit' => '50kg bag', 'is_active' => true]);
        $inactive = CommodityItem::create(['description' => 'Zebra Beans', 'pack_unit' => 'bag', 'is_active' => false]);

        $html = Livewire::actingAs($secretary)->test(CatalogueManager::class)->set('search', 'Zebra')->html();

        // Buttons are a comfortable tap size and stack on small screens.
        $this->assertStringContainsString('flex flex-col sm:flex-row', $html);
        $this->assertSame(2 * substr_count($html, 'wire:click="openEdit('), substr_count($html, 'min-height: 40px'), 'Both buttons on every row are tap-sized.');

        // Deactivating or reactivating asks for confirmation; editing just opens the form.
        $this->assertMatchesRegularExpression('/wire:click="toggleActive\('.$active->id.'\)"\s+wire:confirm="Deactivate &quot;Zebra Rice&quot;/', $html);
        $this->assertMatchesRegularExpression('/wire:click="toggleActive\('.$inactive->id.'\)"\s+wire:confirm="Activate &quot;Zebra Beans&quot;/', $html);
        $this->assertDoesNotMatchRegularExpression('/wire:click="openEdit\(\d+\)"\s+wire:confirm/', $html);
    }

    public function test_request_form_shows_unit_placeholder_examples_after_the_quantity_field(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');
        $this->openCycle($secretary);

        $member = $this->makeActiveMember(['staff_id' => 'FCET-7601']);

        Livewire::actingAs($member->user)
            ->test(RequestCommodity::class)
            ->assertSee('e.g. carton, half bag, 2 litres');
    }

    public function test_secretary_can_define_unit_options_for_a_catalogue_item(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');

        Livewire::actingAs($secretary)
            ->test(CatalogueManager::class)
            ->call('openCreate')
            ->set('description', 'Rice')
            ->set('type_brand', 'Mama Gold')
            ->set('pack_unit', '50kg Bag')
            ->set('unit_options', 'Full bag,  Half bag ,Quarter bag')
            ->call('save');

        $item = CommodityItem::where('description', 'Rice')->firstOrFail();
        $this->assertSame(['Full bag', 'Half bag', 'Quarter bag'], $item->unit_options);

        // Re-opening for edit must show the options back as a clean comma-separated string.
        $component = Livewire::actingAs($secretary)
            ->test(CatalogueManager::class)
            ->call('openEdit', $item->id);

        $this->assertSame('Full bag, Half bag, Quarter bag', $component->get('unit_options'));
    }

    public function test_leaving_unit_options_blank_keeps_the_item_on_free_text_entry(): void
    {
        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');

        Livewire::actingAs($secretary)
            ->test(CatalogueManager::class)
            ->call('openCreate')
            ->set('description', 'Assorted Item')
            ->set('pack_unit', 'Carton')
            ->set('unit_options', '')
            ->call('save');

        $item = CommodityItem::where('description', 'Assorted Item')->firstOrFail();
        $this->assertNull($item->unit_options);
        $this->assertFalse($item->hasUnitOptions());
    }

    // ---------------------------------------------------------------------
    // Cycles priced up front by the Store Officer, with a store inventory.
    // ---------------------------------------------------------------------

    protected function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** A new-style cycle: 3-month tenure, 1 month before deductions, 10% markup. */
    protected function inventoryCycle(User $secretary, array $overrides = []): CommodityCycle
    {
        return CommodityCycle::create(array_merge([
            'name' => 'Inventory Cycle',
            'request_deadline' => now()->addDays(14)->toDateString(),
            'status' => CommodityCycle::STATUS_OPEN,
            'uses_inventory' => true,
            'tenure_months' => 3,
            'moratorium_months' => 1,
            'markup_admin_pct' => 2,
            'markup_profit_pct' => 8,
            'opened_by' => $secretary->id,
        ], $overrides));
    }

    protected function riceWithUnits(): CommodityItem
    {
        return CommodityItem::create([
            'description' => 'Rice', 'type_brand' => 'Mama Gold', 'pack_unit' => '50kg Bag',
            'unit_options' => ['Full bag', 'Half bag'], 'is_active' => true,
        ]);
    }

    protected function price(CommodityCycle $cycle, CommodityItem $item, string $unit, float $price, User $by): \App\Models\CommodityCyclePrice
    {
        return $cycle->prices()->create(['commodity_item_id' => $item->id, 'unit' => $unit, 'unit_price' => $price, 'set_by' => $by->id, 'set_at' => now()]);
    }

    protected function sku(CommodityItem $item, string $unit): string
    {
        return CommodityCycle::demandKey($item->id, null, $unit);
    }

    public function test_secretary_opens_a_cycle_with_repayment_terms(): void
    {
        $secretary = $this->userWithRole('secretary');

        Livewire::actingAs($secretary)->test(\App\Livewire\Commodities\CyclesIndex::class)
            ->call('openCreate')
            ->set('name', 'December Cycle')
            ->set('tenure_months', '4')
            ->set('moratorium_months', '2')
            ->call('create')
            ->assertHasNoErrors();

        $cycle = CommodityCycle::where('name', 'December Cycle')->firstOrFail();
        $this->assertTrue($cycle->uses_inventory);
        $this->assertSame(4, $cycle->tenure_months);
        $this->assertSame(2, $cycle->moratorium_months);
    }

    public function test_store_officer_prices_items_per_unit_and_the_secretary_no_longer_can(): void
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $cycle = $this->inventoryCycle($secretary);
        $rice = $this->riceWithUnits();

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->assertSee('Item Prices for this Cycle')
            ->set('storePrices.'.$this->sku($rice, 'Full bag'), '80000')
            ->set('storePrices.'.$this->sku($rice, 'Half bag'), '42000')
            ->call('saveCyclePrices')
            ->assertHasNoErrors();

        $prices = $cycle->prices()->where('commodity_item_id', $rice->id)->pluck('unit_price', 'unit');
        $this->assertEquals(80000, (float) $prices['Full bag']);
        $this->assertEquals(42000, (float) $prices['Half bag']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'commodity.prices_set']);

        $this->assertFalse($secretary->can('price_commodity_cycle'));
        Livewire::actingAs($secretary)->test(CycleShow::class, ['cycle' => $cycle])
            ->call('saveCyclePrices')
            ->assertForbidden();
    }

    public function test_member_sees_amount_interest_total_and_monthly_deduction_while_applying(): void
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $cycle = $this->inventoryCycle($secretary);
        $sugar = CommodityItem::where('description', 'BUA Sugar')->firstOrFail();
        $rice = $this->riceWithUnits();
        $sugarPrice = $this->price($cycle, $sugar, '50Kg Bag', 60000, $storeOfficer);
        $halfBag = $this->price($cycle, $rice, 'Half bag', 42000, $storeOfficer);
        $member = $this->makeActiveMember(['staff_id' => 'FCET-9001']);

        // 2 × 60,000 + 1 × 42,000 = 162,000; 10% interest = 16,200; total 178,200; over 3 months = 59,400.
        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->set('lines.0.price_id', (string) $sugarPrice->id)
            ->set('lines.0.quantity', '2')
            ->call('addLine')
            ->set('lines.1.price_id', (string) $halfBag->id)
            ->set('lines.1.quantity', '1')
            ->assertSeeText('₦120,000.00')
            ->assertSeeText('₦162,000.00')
            ->assertSeeText('₦16,200.00')
            ->assertSeeText('₦178,200.00')
            ->assertSeeText('₦59,400.00')
            ->call('addLine')
            ->set('lines.2.custom_item_text', 'Groundnut Oil')
            ->set('lines.2.unit_basis', '4 litres')
            ->set('lines.2.quantity', '1')
            ->assertSeeText('not included yet')
            ->set('salary_deduction_authorized', true)
            ->call('submit')
            ->assertHasNoErrors();

        $request = CommodityRequest::with('lines')->firstOrFail();
        $this->assertSame('submitted', $request->status);
        $this->assertEquals(162000, (float) $request->commodity_subtotal);
        $this->assertEquals(16200, (float) $request->markup_amount);
        $this->assertEquals(178200, (float) $request->total_repayable);
        $this->assertEquals(59400, (float) $request->monthly_installment);

        $riceLine = $request->lines->firstWhere('commodity_item_id', $rice->id);
        $this->assertSame('Half bag', $riceLine->unit_basis);
        $this->assertEquals(42000, (float) $riceLine->fixed_unit_price);
        $other = $request->lines->firstWhere('custom_item_text', 'Groundnut Oil');
        $this->assertNull($other->fixed_unit_price, '"Other" items are priced after requests close.');

        // Editing again shows the same priced lines.
        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->assertSet('lines.0.price_id', (string) $sugarPrice->id)
            ->assertSeeText('₦178,200.00');
    }

    public function test_member_cannot_pick_an_item_that_is_not_priced_in_this_cycle(): void
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $cycle = $this->inventoryCycle($secretary);
        $older = $this->inventoryCycle($secretary, ['name' => 'Old', 'status' => CommodityCycle::STATUS_ACTIVE]);
        $sugar = CommodityItem::where('description', 'BUA Sugar')->firstOrFail();
        $this->price($cycle, $sugar, '50Kg Bag', 60000, $storeOfficer);
        $stale = $this->price($older, $sugar, '50Kg Bag', 50000, $storeOfficer);
        $member = $this->makeActiveMember(['staff_id' => 'FCET-9002']);

        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->set('lines.0.price_id', (string) $stale->id)
            ->set('lines.0.quantity', '1')
            ->set('salary_deduction_authorized', true)
            ->call('submit')
            ->assertHasErrors(['lines.0.price_id']);

        $this->assertSame(0, CommodityRequest::count());
    }

    public function test_changing_a_price_while_open_reprices_submitted_requests(): void
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $cycle = $this->inventoryCycle($secretary);
        $sugar = CommodityItem::where('description', 'BUA Sugar')->firstOrFail();
        $sugarPrice = $this->price($cycle, $sugar, '50Kg Bag', 60000, $storeOfficer);
        $member = $this->makeActiveMember(['staff_id' => 'FCET-9003']);

        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->set('lines.0.price_id', (string) $sugarPrice->id)
            ->set('lines.0.quantity', '2')
            ->set('salary_deduction_authorized', true)
            ->call('submit');

        $key = $this->sku($sugar, '50Kg Bag');
        $component = Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->assertSet("storePrices.{$key}", '60000')
            ->set("storePrices.{$key}", '')
            ->call('saveCyclePrices')
            ->assertHasErrors("storePrices.{$key}"); // already requested — must keep a price

        $component->set("storePrices.{$key}", '65000')->call('saveCyclePrices')->assertHasNoErrors();

        $request = CommodityRequest::firstOrFail();
        $this->assertEquals(130000, (float) $request->commodity_subtotal);
        $this->assertEquals(143000, (float) $request->total_repayable);
        $this->assertEquals(65000, (float) $request->lines()->first()->fixed_unit_price);
    }

    public function test_full_inventory_cycle_from_pricing_to_release(): void
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $auditor = $this->userWithRole('auditor');
        $chairman = $this->userWithRole('chairman');

        $cycle = $this->inventoryCycle($secretary);
        $sugar = CommodityItem::where('description', 'BUA Sugar')->firstOrFail();
        $sugarPrice = $this->price($cycle, $sugar, '50Kg Bag', 60000, $storeOfficer);
        $member = $this->makeActiveMember(['staff_id' => 'FCET-9004']);

        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->set('lines.0.price_id', (string) $sugarPrice->id)
            ->set('lines.0.quantity', '2')
            ->call('addLine')
            ->set('lines.1.custom_item_text', 'Groundnut Oil 4 Litres')
            ->set('lines.1.unit_basis', 'gallon')
            ->set('lines.1.quantity', '1')
            ->set('salary_deduction_authorized', true)
            ->call('submit');
        $request = CommodityRequest::firstOrFail();

        Livewire::actingAs($secretary)->test(CycleShow::class, ['cycle' => $cycle])->call('closeRequestsNow');

        // Store Officer prices only the "Other" item; sugar keeps its price.
        $demand = $cycle->fresh()->demandSummary();
        $oilRow = $demand->first(fn ($row) => ! $row->commodity_item_id);
        $this->assertNotNull($demand->first(fn ($row) => $row->commodity_item_id === $sugar->id)->price);

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->call('finalizePricing')
            ->assertHasErrors("prices.{$oilRow->key}")
            ->set("prices.{$oilRow->key}", '8000')
            ->call('finalizePricing')
            ->assertHasNoErrors();

        $cycle->refresh();
        $this->assertSame('priced', $cycle->status);
        $oil = CommodityItem::where('description', 'Groundnut Oil 4 Litres')->firstOrFail();
        $this->assertNotNull($oil->created_from_request_line_id, 'The "Other" item is added to the catalogue.');

        $request->refresh();
        $this->assertEquals(128000, (float) $request->commodity_subtotal);
        $this->assertEquals(140800, (float) $request->total_repayable);
        $this->assertSame('priced', $request->status);

        // Auditor, then straight to the Chairman — no separate stock count.
        Livewire::actingAs($auditor)->test(CycleShow::class, ['cycle' => $cycle])->call('verify');
        $this->assertSame('auditor_verified', $cycle->fresh()->status);
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->assertDontSee('Store Officer: Verify Stock in Store');
        Livewire::actingAs($chairman)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->assertSee('Chairman: Authorize Cycle')
            ->call('authorize_');
        $this->assertSame('chairman_authorized', $cycle->fresh()->status);

        // Goods arrive in the store.
        Livewire::actingAs($storeOfficer)->test(\App\Livewire\Commodities\Inventory::class)
            ->assertSet('cycleId', $cycle->id)
            ->call('openForm', 'received')
            ->assertSee('Search and choose an item...')
            ->assertSee('BUA Sugar')
            ->set('sku', $this->sku($sugar, '50Kg Bag'))
            ->set('quantity', '2')
            ->set('unit_cost', '55000')
            ->set('reference', 'Delivery note 114')
            ->call('record')
            ->assertHasNoErrors()
            ->call('openForm', 'received')
            ->set('sku', $this->sku($oil, 'gallon'))
            ->set('quantity', '1')
            ->call('record')
            ->assertHasNoErrors()
            ->assertSeeText('₦110,000.00');

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->call('openRelease', $request->id)
            ->call('confirmRelease')
            ->assertHasNoErrors();

        $request->refresh();
        $this->assertSame('active', $request->status);
        $loan = Loan::findOrFail($request->loan_id);
        $this->assertEquals(140800, (float) $loan->outstanding_balance);
        $this->assertSame(3, $loan->schedules()->count());

        $this->assertEquals(0, \App\Models\CommodityStockMovement::balance($cycle->id, $sugar->id, '50Kg Bag'));
        $this->assertDatabaseHas('commodity_stock_movements', [
            'commodity_cycle_id' => $cycle->id, 'commodity_item_id' => $sugar->id, 'type' => 'released',
            'quantity' => -2, 'commodity_request_id' => $request->id,
        ]);
    }

    /** Authorized inventory cycle: two members want 3 and 2 bags of sugar. */
    protected function authorizedInventoryCycleWithTwoMembers(): array
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $cycle = $this->inventoryCycle($secretary, ['status' => CommodityCycle::STATUS_CHAIRMAN_AUTHORIZED]);
        $sugar = CommodityItem::where('description', 'BUA Sugar')->firstOrFail();
        $this->price($cycle, $sugar, '50Kg Bag', 60000, $storeOfficer);

        $requests = [];
        foreach (['FCET-9101' => 3, 'FCET-9102' => 2] as $staffId => $bags) {
            $member = $this->makeActiveMember(['staff_id' => $staffId]);
            $request = CommodityRequest::create(['commodity_cycle_id' => $cycle->id, 'member_id' => $member->id, 'salary_deduction_authorized' => true, 'status' => CommodityRequest::STATUS_PRICED]);
            $request->lines()->create(['commodity_item_id' => $sugar->id, 'quantity' => $bags, 'unit_basis' => '50Kg Bag', 'fixed_unit_price' => 60000, 'line_total' => $bags * 60000]);
            $request->refreshTotals();
            $requests[] = $request;
        }

        return [$cycle, $requests, $storeOfficer, $sugar];
    }

    public function test_release_is_capped_by_good_stock_in_the_inventory(): void
    {
        [$cycle, [$first, $second], $storeOfficer, $sugar] = $this->authorizedInventoryCycleWithTwoMembers();
        $key = $this->sku($sugar, '50Kg Bag');

        // 4 bags received, 1 found spoilt → 3 good. Cannot write off more than is there.
        Livewire::actingAs($storeOfficer)->test(\App\Livewire\Commodities\Inventory::class)
            ->call('openForm', 'received')->set('sku', $key)->set('quantity', '4')->call('record')
            ->call('openForm', 'damaged')->set('sku', $key)->set('quantity', '1')->call('record')
            ->assertHasErrors('note') // damage needs an explanation
            ->set('note', 'Bag torn, sugar wet')->call('record')->assertHasNoErrors()
            ->call('openForm', 'written_off')->set('sku', $key)->set('quantity', '10')->set('note', 'Returned')->call('record')
            ->assertHasErrors('quantity');

        $this->assertEquals(3, \App\Models\CommodityStockMovement::balance($cycle->id, $sugar->id, '50Kg Bag'));

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->assertSee('Staff No.')
            ->assertSeeInOrder([$first->member->full_name, 'FCET-9101'])
            ->assertSee('FCET-9102')
            ->call('openRelease', $first->id)
            ->assertSee('(Staff No. FCET-9101)')
            ->call('confirmRelease')
            ->assertHasNoErrors();
        $this->assertEquals(3, (float) $first->lines()->first()->quantity_released);

        $line = $second->lines()->first();
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->call('openRelease', $second->id)
            ->assertSet("releaseQuantities.{$line->id}", '0')
            ->assertSet("releaseReasons.{$line->id}", 'not_in_stock')
            ->set("releaseQuantities.{$line->id}", '1')
            ->call('confirmRelease')
            ->assertHasErrors("releaseQuantities.{$line->id}")
            ->set("releaseQuantities.{$line->id}", '0')
            ->call('confirmRelease')
            ->assertHasNoErrors();

        $this->assertSame(CommodityRequest::STATUS_NOT_SUPPLIED, $second->fresh()->status);
        $this->assertEquals(0, \App\Models\CommodityStockMovement::balance($cycle->id, $sugar->id, '50Kg Bag'));
    }

    public function test_items_found_damaged_at_release_are_recorded_in_the_inventory(): void
    {
        [$cycle, [$first], $storeOfficer, $sugar] = $this->authorizedInventoryCycleWithTwoMembers();
        \App\Models\CommodityStockMovement::create([
            'commodity_cycle_id' => $cycle->id, 'commodity_item_id' => $sugar->id, 'unit' => '50Kg Bag',
            'type' => 'received', 'quantity' => 5, 'occurred_on' => now()->toDateString(), 'recorded_by' => $storeOfficer->id,
        ]);
        $line = $first->lines()->first();

        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle])
            ->call('openRelease', $first->id)
            ->set("releaseQuantities.{$line->id}", '2')
            ->set("releaseReasons.{$line->id}", 'damaged')
            ->call('confirmRelease')
            ->assertHasNoErrors();

        // 5 − 2 released − 1 damaged = 2 good left.
        $this->assertEquals(2, \App\Models\CommodityStockMovement::balance($cycle->id, $sugar->id, '50Kg Bag'));
        $this->assertDatabaseHas('commodity_stock_movements', ['commodity_cycle_id' => $cycle->id, 'type' => 'damaged', 'quantity' => -1]);
        $this->assertEquals(120000, (float) $first->fresh()->commodity_subtotal, 'Charged for 2 bags only.');
    }

    public function test_leftover_stock_carries_over_to_the_next_cycle(): void
    {
        [$cycle, $requests, $storeOfficer, $sugar] = $this->authorizedInventoryCycleWithTwoMembers();
        \App\Models\CommodityStockMovement::create([
            'commodity_cycle_id' => $cycle->id, 'commodity_item_id' => $sugar->id, 'unit' => '50Kg Bag',
            'type' => 'received', 'quantity' => 5, 'occurred_on' => now()->toDateString(), 'recorded_by' => $storeOfficer->id,
        ]);
        $key = $this->sku($sugar, '50Kg Bag');

        // No later cycle yet.
        Livewire::actingAs($storeOfficer)->test(\App\Livewire\Commodities\Inventory::class, ['cycleId' => $cycle->id])
            ->call('openCarryOver')
            ->assertSet('mode', '');

        $next = $this->inventoryCycle(User::find($cycle->opened_by), ['name' => 'Next Cycle']);

        Livewire::actingAs($storeOfficer)->test(\App\Livewire\Commodities\Inventory::class)
            ->set('cycleId', $cycle->id)
            ->call('openCarryOver')
            ->assertSet('carryTargetId', $next->id)
            ->assertSet("carryQuantities.{$key}", '5')
            ->set("carryQuantities.{$key}", '6')
            ->call('carryOver')
            ->assertHasErrors("carryQuantities.{$key}")
            ->set("carryQuantities.{$key}", '3')
            ->call('carryOver')
            ->assertHasNoErrors();

        $this->assertEquals(2, \App\Models\CommodityStockMovement::balance($cycle->id, $sugar->id, '50Kg Bag'));
        $this->assertEquals(3, \App\Models\CommodityStockMovement::balance($next->id, $sugar->id, '50Kg Bag'));
        $this->assertDatabaseHas('commodity_stock_movements', ['commodity_cycle_id' => $next->id, 'type' => 'carried_in', 'related_cycle_id' => $cycle->id]);
    }

    public function test_chairman_and_secretary_can_monitor_inventory_but_not_change_it(): void
    {
        [$cycle, $requests, $storeOfficer, $sugar] = $this->authorizedInventoryCycleWithTwoMembers();
        \App\Models\CommodityStockMovement::create([
            'commodity_cycle_id' => $cycle->id, 'commodity_item_id' => $sugar->id, 'unit' => '50Kg Bag',
            'type' => 'received', 'quantity' => 4, 'reference' => 'Invoice 88', 'occurred_on' => now()->toDateString(), 'recorded_by' => $storeOfficer->id,
        ]);

        foreach (['chairman', 'secretary'] as $role) {
            $viewer = $this->userWithRole($role);
            Livewire::actingAs($viewer)->test(\App\Livewire\Commodities\Inventory::class)
                ->assertOk()
                ->assertSee('Stock Status')
                ->assertSee('Invoice 88')
                ->assertSeeText('Short by 1') // 5 bags requested, 4 on hand
                ->assertDontSee('Receive Goods');

            Livewire::actingAs($viewer)->test(\App\Livewire\Commodities\Inventory::class)
                ->call('openForm', 'received')
                ->assertForbidden();
        }

        $member = $this->makeActiveMember(['staff_id' => 'FCET-9199']);
        Livewire::actingAs($member->user)->test(\App\Livewire\Commodities\Inventory::class)->assertForbidden();
    }

    public function test_member_sees_final_totals_after_other_items_are_priced(): void
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $cycle = $this->inventoryCycle($secretary, ['tenure_months' => 2]);
        $member = $this->makeActiveMember(['staff_id' => 'FCET-9201']);

        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->set('lines.0.custom_item_text', 'Semovita')
            ->set('lines.0.unit_basis', 'bag')
            ->set('lines.0.quantity', '1')
            ->set('salary_deduction_authorized', true)
            ->call('submit')
            ->assertHasNoErrors();

        Livewire::actingAs($secretary)->test(CycleShow::class, ['cycle' => $cycle])->call('closeRequestsNow');

        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->assertSee($cycle->name)
            ->assertSee('Semovita')
            ->assertDontSee('There is no commodity cycle currently open');

        $row = $cycle->fresh()->demandSummary()->first();
        Livewire::actingAs($storeOfficer)->test(CycleShow::class, ['cycle' => $cycle->fresh()])
            ->set("prices.{$row->key}", '60000')
            ->call('finalizePricing')
            ->assertHasNoErrors();

        // Subtotal, then interest, then total repayable, then monthly installment.
        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->assertSeeInOrder(['Subtotal', '₦60,000.00', 'Interest (10%)', '₦6,000.00', 'Total Repayable', '₦66,000.00', 'Monthly Installment', '₦33,000.00'], false);
    }

    public function test_item_units_show_in_the_member_dropdown_with_their_prices(): void
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $cycle = $this->inventoryCycle($secretary);
        $rice = $this->riceWithUnits();
        $this->price($cycle, $rice, 'Full bag', 80000, $storeOfficer);
        $this->price($cycle, $rice, 'Half bag', 42000, $storeOfficer);
        $member = $this->makeActiveMember(['staff_id' => 'FCET-9301']);

        Livewire::actingAs($member->user)->test(RequestCommodity::class)
            ->assertSee('Full bag')
            ->assertSee('Half bag')
            ->assertSee('80,000.00')
            ->assertSee('42,000.00')
            ->assertDontSee('Quarter bag');
    }

    /** An inventory cycle with items and members deliberately created out of name order. */
    protected function cycleWithUnsortedRequests(): array
    {
        $secretary = $this->userWithRole('secretary');
        $storeOfficer = $this->userWithRole('store_officer');
        $cycle = $this->inventoryCycle($secretary, ['status' => CommodityCycle::STATUS_REQUESTS_CLOSED]);

        $zobo = CommodityItem::create(['description' => 'Zobo Leaves', 'pack_unit' => 'Bag', 'is_active' => true]);
        $apple = CommodityItem::create(['description' => 'apple Juice', 'pack_unit' => 'Carton', 'is_active' => true]);
        $mango = CommodityItem::create(['description' => 'Mango Drink', 'pack_unit' => 'Carton', 'is_active' => true]);
        $this->price($cycle, $zobo, 'Bag', 5000, $storeOfficer);
        $this->price($cycle, $apple, 'Carton', 7000, $storeOfficer);
        $this->price($cycle, $mango, 'Carton', 6000, $storeOfficer);

        foreach (['Yakubu Zanna' => 'FCET-7701', 'Aisha Bello' => 'FCET-7702', 'musa garba' => 'FCET-7703'] as $name => $staffId) {
            $member = $this->makeActiveMember(['full_name' => $name, 'staff_id' => $staffId]);
            $request = CommodityRequest::create(['commodity_cycle_id' => $cycle->id, 'member_id' => $member->id, 'salary_deduction_authorized' => true, 'status' => CommodityRequest::STATUS_SUBMITTED]);
            foreach ([[$zobo, 'Bag', 5000], [$apple, 'Carton', 7000], [$mango, 'Carton', 6000]] as [$item, $unit, $unitPrice]) {
                $request->lines()->create(['commodity_item_id' => $item->id, 'quantity' => 1, 'unit_basis' => $unit, 'fixed_unit_price' => $unitPrice, 'line_total' => $unitPrice]);
            }
            $request->refreshTotals();
        }

        return [$cycle, $secretary, $storeOfficer];
    }

    public function test_cycle_and_inventory_pages_list_items_and_members_by_name(): void
    {
        [$cycle, $secretary] = $this->cycleWithUnsortedRequests();

        $this->assertSame(['apple Juice — Carton', 'Mango Drink — Carton', 'Zobo Leaves — Bag'],
            $cycle->demandSummary()->pluck('label')->map(fn ($l) => preg_replace('/ \(.*?\)/', '', $l))->all());

        Livewire::actingAs($secretary)
            ->test(CycleShow::class, ['cycle' => $cycle])
            ->assertViewHas('requests', fn ($requests) => $requests->pluck('member.full_name')->all() === ['Aisha Bello', 'musa garba', 'Yakubu Zanna'])
            ->assertViewHas('cycleItems', fn ($items) => str_starts_with($items->first()->label(), 'apple Juice') && str_starts_with($items->last()->label(), 'Zobo Leaves'))
            ->assertSeeInOrder(['Aisha Bello', 'musa garba', 'Yakubu Zanna']);

        Livewire::actingAs($secretary)
            ->test(\App\Livewire\Commodities\Inventory::class, ['cycle' => $cycle->id])
            ->set('cycleId', $cycle->id)
            ->assertViewHas('status', function ($rows) {
                $labels = $rows->pluck('label')->values();
                $apple = $labels->search(fn ($l) => str_starts_with($l, 'apple Juice'));
                $zobo = $labels->search(fn ($l) => str_starts_with($l, 'Zobo Leaves'));

                return $apple !== false && $zobo !== false && $apple < $zobo;
            });
    }

    public function test_the_request_list_and_stock_sheet_are_printable(): void
    {
        [$cycle, $secretary, $storeOfficer] = $this->cycleWithUnsortedRequests();

        Livewire::actingAs($secretary)
            ->test(CycleShow::class, ['cycle' => $cycle])
            ->assertSee(route('commodities.cycles.print', $cycle))
            ->assertSee('Print Request List');

        $this->actingAs($secretary)
            ->get(route('commodities.cycles.print', $cycle))
            ->assertOk()
            ->assertSee('window.print()', false)
            ->assertSeeInOrder(['Items Requested', 'apple Juice', 'Mango Drink', 'Zobo Leaves', '₦18,000.00'])
            ->assertSeeInOrder(['Member Requests', 'Aisha Bello', 'FCET-7702', 'musa garba', 'Yakubu Zanna'])
            ->assertSee('Signature');

        $this->actingAs($storeOfficer)
            ->get(route('commodities.inventory.print', ['cycle' => $cycle->id]))
            ->assertOk()
            ->assertSeeInOrder(['Stock Status', 'apple Juice', 'Mango Drink', 'Zobo Leaves'])
            ->assertSee('Store Officer');

        // Members can't open either sheet.
        $member = $this->makeActiveMember();
        $this->actingAs($member->user)->get(route('commodities.cycles.print', $cycle))->assertForbidden();
        $this->actingAs($member->user)->get(route('commodities.inventory.print', ['cycle' => $cycle->id]))->assertForbidden();
    }
}
