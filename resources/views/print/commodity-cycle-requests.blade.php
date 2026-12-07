@extends('print.layout')

@section('title', 'Commodity Requests — '.$cycle->name)
@section('subtitle', 'Commodity Loan Request List — '.$cycle->name)

@section('content')
    <div class="meta">
        <span>Cycle: <b>{{ $cycle->name }}</b></span>
        <span>Status: <b>{{ ucwords(str_replace('_', ' ', $cycle->status)) }}</b></span>
        <span>Request deadline: <b>{{ $cycle->request_deadline?->format('d M Y') ?? '—' }}</b></span>
        @if ($cycle->tenure_months)
            <span>Tenure: <b>{{ $cycle->tenure_months }} months</b></span>
        @endif
        <span>Interest: <b>{{ rtrim(rtrim(number_format($cycle->markupPctTotal(), 2), '0'), '.') }}%</b></span>
        <span>Members: <b>{{ $requests->count() }}</b></span>
    </div>

    <h2>Items Requested</h2>
    <table>
        <thead>
            <tr>
                <th>S/N</th>
                <th>Item</th>
                <th class="num">Total Quantity</th>
                <th class="num">Members</th>
                <th class="num">Unit Price</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($demand as $row)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $row->label }}</td>
                    <td class="num">{{ rtrim(rtrim(number_format((float) $row->total_quantity, 2), '0'), '.') }}</td>
                    <td class="num">{{ $row->request_count }}</td>
                    <td class="num">{{ $row->price ? '₦'.number_format((float) $row->price->unit_price, 2) : 'Not priced' }}</td>
                    <td class="num">{{ $row->price ? '₦'.number_format((float) $row->price->unit_price * (float) $row->total_quantity, 2) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">No items requested yet.</td></tr>
            @endforelse
        </tbody>
        @if ($demand->isNotEmpty())
            <tfoot>
                <tr>
                    <td colspan="5">Total</td>
                    <td class="num">₦{{ number_format($demand->sum(fn ($row) => $row->price ? (float) $row->price->unit_price * (float) $row->total_quantity : 0), 2) }}</td>
                </tr>
            </tfoot>
        @endif
    </table>

    <h2>Member Requests</h2>
    <table>
        <thead>
            <tr>
                <th>S/N</th>
                <th>Member</th>
                <th>Staff No.</th>
                <th>Items</th>
                <th class="num">Amount</th>
                <th class="num">Interest</th>
                <th class="num">Total Payable</th>
                <th class="num">Monthly</th>
                <th>Status</th>
                <th style="width: 110px">Signature</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($requests as $request)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $request->member->full_name }}</td>
                    <td style="white-space: nowrap">{{ $request->member->staff_id }}</td>
                    <td>
                        <ul class="lines">
                            @foreach ($request->lines as $line)
                                <li>
                                    {{ rtrim(rtrim(number_format((float) $line->quantity, 2), '0'), '.') }} × {{ $line->commodityItem ? \App\Models\CommodityItem::skuLabel($line->commodityItem, $line->unit_basis) : $line->custom_item_text.' — '.$line->unit_basis }}
                                    @if ($line->fixed_unit_price !== null)
                                        <span class="muted">@ ₦{{ number_format((float) $line->fixed_unit_price, 2) }}</span>
                                    @else
                                        <span class="muted">(not priced)</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </td>
                    <td class="num">₦{{ number_format((float) $request->commodity_subtotal, 2) }}</td>
                    <td class="num">₦{{ number_format((float) $request->markup_amount, 2) }}</td>
                    <td class="num">₦{{ number_format((float) $request->total_repayable, 2) }}</td>
                    <td class="num">{{ $request->monthly_installment ? '₦'.number_format((float) $request->monthly_installment, 2) : '—' }}</td>
                    <td>{{ ucwords(str_replace('_', ' ', $request->status)) }}</td>
                    <td></td>
                </tr>
            @empty
                <tr><td colspan="10" class="muted">No member requests yet.</td></tr>
            @endforelse
        </tbody>
        @if ($requests->isNotEmpty())
            <tfoot>
                <tr>
                    <td colspan="4">Total ({{ $requests->count() }} {{ \Illuminate\Support\Str::plural('member', $requests->count()) }})</td>
                    <td class="num">₦{{ number_format((float) $requests->sum('commodity_subtotal'), 2) }}</td>
                    <td class="num">₦{{ number_format((float) $requests->sum('markup_amount'), 2) }}</td>
                    <td class="num">₦{{ number_format((float) $requests->sum('total_repayable'), 2) }}</td>
                    <td class="num">₦{{ number_format((float) $requests->sum('monthly_installment'), 2) }}</td>
                    <td colspan="2"></td>
                </tr>
            </tfoot>
        @endif
    </table>

    <div class="signatures">
        <div>Store Officer</div>
        <div>Secretary</div>
        <div>Chairman</div>
    </div>
@endsection
