<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
<meta charset="utf-8">
<title>{{ $preview['itr_form'] }} — {{ $filing->personal['name'] ?? ($filing->business['profile']['name'] ?? '') }}</title>
<style>
    @page { margin: 28px 32px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; }
    h1 { font-size: 17px; margin: 0 0 2px; color: #0f3d6e; }
    .muted { color: #6b7280; }
    .head { border-bottom: 2px solid #0f3d6e; padding-bottom: 8px; margin-bottom: 10px; }
    .kpis { width: 100%; border-collapse: collapse; margin: 8px 0 14px; }
    .kpis td { border: 1px solid #d1d5db; padding: 6px 8px; width: 25%; }
    .kpis b { display: block; font-size: 13px; color: #0f3d6e; }
    h2 { font-size: 12px; background: #eef4fb; color: #0f3d6e; padding: 5px 8px; margin: 14px 0 0; }
    table.s { width: 100%; border-collapse: collapse; }
    table.s td { border-bottom: 1px solid #e5e7eb; padding: 4px 8px; vertical-align: top; }
    table.s td.v { text-align: right; white-space: nowrap; width: 30%; }
    .warn { margin-top: 12px; padding: 8px; border: 1px solid #f59e0b; background: #fffbeb; }
    .foot { margin-top: 16px; font-size: 9px; color: #6b7280; }
</style>
</head>
<body>
@php
    $t = fn ($v) => is_array($v) ? ($v[$lang] ?? $v['en'] ?? '') : $v;
    $money = fn ($v) => is_numeric($v) ? \App\Tax\Num::inr($v) : $t($v);
@endphp
<div class="head">
    <h1>{{ $lang === 'hi' ? 'आयकर रिटर्न का पूर्वावलोकन' : 'Income Tax Return — Preview' }} · {{ $preview['itr_form'] }}</h1>
    <div class="muted">{{ $t($year['label']) }} · {{ $filing->personal['name'] ?? ($filing->business['profile']['name'] ?? '') }} · PAN {{ strtoupper($filing->personal['pan'] ?? ($filing->business['profile']['pan'] ?? '')) }} · {{ $lang === 'hi' ? 'तैयार' : 'Generated' }} {{ now()->format('d M Y, H:i') }}</div>
</div>
<table class="kpis"><tr>
    <td>{{ $lang === 'hi' ? 'कुल आय' : 'Total income' }}<b>{{ \App\Tax\Num::inr($preview['headline']['total_income']) }}</b></td>
    <td>{{ $lang === 'hi' ? 'टैक्स' : 'Tax' }}<b>{{ \App\Tax\Num::inr($preview['headline']['tax']) }}</b></td>
    <td>{{ $lang === 'hi' ? 'देय' : 'Payable' }}<b>{{ \App\Tax\Num::inr($preview['headline']['payable']) }}</b></td>
    <td>{{ $lang === 'hi' ? 'रिफंड' : 'Refund' }}<b>{{ \App\Tax\Num::inr($preview['headline']['refund']) }}</b></td>
</tr></table>
@foreach ($preview['sections'] as $sec)
    <h2>{{ $t($sec['title']) }}</h2>
    <table class="s">
        @foreach ($sec['rows'] as $row)
            <tr><td>{{ $t($row['label']) }}</td><td class="v">{{ $row['value'] === null ? '' : $money($row['value']) }}</td></tr>
        @endforeach
    </table>
@endforeach
@if (!empty($warnings))
    <div class="warn"><b>{{ $lang === 'hi' ? 'ध्यान दें' : 'Please note' }}:</b>
        <ul>@foreach ($warnings as $w)<li>{{ $t($w['title']) }} — {{ $t($w['detail']) }}</li>@endforeach</ul>
    </div>
@endif
<div class="foot">{{ $lang === 'hi' ? 'यह पूर्वावलोकन है, फाइल किया गया रिटर्न नहीं। JSON को incometax.gov.in पर अपलोड करके ई-वेरिफ़ाई करें।' : 'This is a preview, not a filed return. Upload the JSON on incometax.gov.in and e-verify it.' }}</div>
</body>
</html>
