<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; color: #111827; background: #f3f4f6; margin: 0; padding: 24px 16px; font-size: 13px; }
        .sheet { max-width: 1000px; margin: 0 auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 28px; }
        .head { display: flex; align-items: center; gap: 16px; border-bottom: 2px solid #047857; padding-bottom: 12px; margin-bottom: 16px; }
        .head img { width: 56px; height: 56px; object-fit: contain; }
        .head h1 { font-size: 17px; margin: 0; color: #065f46; }
        .head p { margin: 2px 0 0; color: #4b5563; }
        h2 { font-size: 15px; margin: 22px 0 8px; text-transform: uppercase; letter-spacing: .5px; }
        .meta { display: flex; flex-wrap: wrap; gap: 6px 24px; color: #374151; margin-bottom: 4px; }
        .meta b { color: #111827; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #d1d5db; padding: 5px 7px; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; font-size: 11px; text-transform: uppercase; }
        td.num, th.num { text-align: right; white-space: nowrap; }
        tfoot td { font-weight: bold; background: #f9fafb; }
        .muted { color: #6b7280; }
        .lines { margin: 0; padding-left: 16px; }
        .short { color: #b91c1c; font-weight: bold; }
        .signatures { display: flex; gap: 32px; margin-top: 40px; }
        .signatures div { flex: 1; border-top: 1px solid #6b7280; padding-top: 6px; text-align: center; color: #374151; }
        .foot { margin-top: 18px; font-size: 11px; color: #9ca3af; }
        .actions { max-width: 1000px; margin: 0 auto 12px; text-align: right; }
        .actions button { background: #047857; color: #fff; border: 0; border-radius: 6px; padding: 10px 18px; font-size: 14px; cursor: pointer; }
        tr { page-break-inside: avoid; }
        @media print {
            @page { margin: 12mm; }
            body { background: #fff; padding: 0; }
            .sheet { border: 0; padding: 0; max-width: none; }
            .actions { display: none; }
            thead { display: table-header-group; }
        }
    </style>
</head>
<body>
    <div class="actions"><button type="button" onclick="window.print()">Print</button></div>
    <div class="sheet">
        <div class="head">
            <img src="{{ asset('images/logo.jpg') }}" alt="">
            <div>
                <h1>FCE (T) Potiskum Staff Cooperative Society</h1>
                <p>@yield('subtitle')</p>
            </div>
        </div>

        @yield('content')

        <p class="foot">Printed {{ now()->format('d M Y, g:i a') }} by {{ auth()->user()->name }}.</p>
    </div>
</body>
</html>
