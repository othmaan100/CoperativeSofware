@extends('print.layout')

@section('title', 'Store Stock Sheet — '.$cycle->name)
@section('subtitle', 'Commodity Store Stock Sheet — '.$cycle->name)

@php
    $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
@endphp

@section('content')
    <div class="meta">
        <span>Cycle: <b>{{ $cycle->name }}</b></span>
        <span>Status: <b>{{ ucwords(str_replace('_', ' ', $cycle->status)) }}</b></span>
        <span>Items: <b>{{ $status->count() }}</b></span>
        <span>Items short: <b>{{ $status->filter(fn ($row) => $row->shortfall > 0)->count() }}</b></span>
    </div>

    <h2>Stock Status &amp; Requests</h2>
    <table>
        <thead>
            <tr>
                <th>S/N</th>
                <th>Item</th>
                <th class="num">Requested</th>
                <th class="num">Still to Release</th>
                <th class="num">Carried In</th>
                <th class="num">Received</th>
                <th class="num">Adjusted</th>
                <th class="num">Damaged</th>
                <th class="num">Released</th>
                <th class="num">Written Off / Carried Out</th>
                <th class="num">In Store</th>
                <th class="num">Short</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($status as $row)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $row->label }}</td>
                    <td class="num">{{ $qty($row->requested) }}</td>
                    <td class="num">{{ $qty($row->to_release) }}</td>
                    <td class="num">{{ $qty($row->carried_in) }}</td>
                    <td class="num">{{ $qty($row->received) }}</td>
                    <td class="num">{{ $row->adjusted > 0 ? '+' : '' }}{{ $qty($row->adjusted) }}</td>
                    <td class="num">{{ $qty($row->damaged) }}</td>
                    <td class="num">{{ $qty($row->released) }}</td>
                    <td class="num">{{ $qty($row->written_off + $row->carried_out) }}</td>
                    <td class="num"><b>{{ $qty($row->on_hand) }}</b></td>
                    <td class="num {{ $row->shortfall > 0 ? 'short' : '' }}">{{ $row->shortfall > 0 ? $qty($row->shortfall) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="12" class="muted">No stock or requests recorded for this cycle yet.</td></tr>
            @endforelse
        </tbody>
        @if ($status->isNotEmpty())
            <tfoot>
                <tr>
                    <td colspan="10">Value of goods received</td>
                    <td colspan="2" class="num">₦{{ number_format((float) $status->sum('received_value'), 2) }}</td>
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
