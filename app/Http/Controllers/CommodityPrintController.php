<?php

namespace App\Http\Controllers;

use App\Livewire\Commodities\Inventory;
use App\Models\CommodityCycle;
use App\Models\CommodityRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Printable pages for the commodity module: a cycle's request list (the
 * market sheet plus each member's request) and the store's stock sheet.
 */
class CommodityPrintController extends Controller
{
    public function cycleRequests(CommodityCycle $cycle)
    {
        abort_unless(
            Auth::user()->canAny(['manage_commodity_cycles', 'price_commodity_cycle', 'verify_commodity_cycle', 'approve_commodity_cycle', 'authorize_commodity_cycle', 'release_commodity_goods', 'set_loan_interest_rates']),
            403
        );

        $requests = $cycle->requests()
            ->with(['member', 'lines.commodityItem'])
            ->where('status', '!=', CommodityRequest::STATUS_CANCELLED)
            ->get()
            ->sortBy(fn ($request) => mb_strtolower((string) $request->member?->full_name), SORT_NATURAL)
            ->values()
            ->each(fn ($request) => $request->setRelation(
                'lines',
                $request->lines->sortBy(fn ($line) => mb_strtolower($line->label()), SORT_NATURAL)->values()
            ));

        return view('print.commodity-cycle-requests', [
            'cycle' => $cycle,
            'demand' => $cycle->demandSummary(),
            'requests' => $requests,
        ]);
    }

    public function inventory(Request $request)
    {
        abort_unless(Auth::user()->canAny(['manage_commodity_inventory', 'view_commodity_inventory']), 403);

        $cycle = CommodityCycle::where('uses_inventory', true)->findOrFail((int) $request->query('cycle'));
        $inventory = app(Inventory::class);
        $status = $inventory->stockStatus($cycle, $inventory->skus($cycle));

        return view('print.commodity-inventory', [
            'cycle' => $cycle,
            'status' => $status,
        ]);
    }
}
