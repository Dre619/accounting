<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>Credit Note {{ $note->credit_note_number }} — {{ $company->name }}</title>
    <style>
        @page { margin: 0; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 12px; color: #1a1a1a; }
        .page { padding: 40px 44px 56px; }
        table.layout { width: 100%; border-collapse: collapse; }
        table.layout td { vertical-align: top; }
        .accent-bar { height: 4px; background: #f97316; margin-bottom: 16px; }
        .header { margin-bottom: 32px; padding-bottom: 20px; border-bottom: 3px solid #0f2044; }
        .company-name { font-size: 19px; font-weight: bold; color: #0f2044; margin-bottom: 4px; }
        .company-detail { font-size: 11px; color: #555; line-height: 1.6; }
        .header .right { text-align: right; }
        .doc-title { font-size: 30px; font-weight: bold; color: #0f2044; }
        .doc-meta { font-size: 11px; color: #555; line-height: 1.7; margin-top: 4px; }
        .doc-meta strong { color: #1a1a1a; }
        .bill-to { margin-bottom: 28px; }
        .section-label { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #888; margin-bottom: 6px; }
        .bill-to-name { font-size: 13px; font-weight: bold; }
        .bill-to-detail { font-size: 11px; color: #555; line-height: 1.6; }
        table.items { width: 100%; border-collapse: collapse; margin-bottom: 22px; }
        table.items thead th { background: #0f2044; color: #fff; padding: 9px 11px; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; text-align: left; }
        table.items thead th.r { text-align: right; }
        table.items tbody td { padding: 9px 11px; font-size: 11.5px; vertical-align: top; border-bottom: 1px solid #e5e7eb; }
        table.items tbody td.r { text-align: right; }
        .totals-table { width: 260px; border-collapse: collapse; }
        .totals-table td { padding: 5px 0; font-size: 11.5px; }
        .totals-table td.tr { text-align: right; }
        .totals-table tr.total td { border-top: 2px solid #0f2044; padding-top: 8px; font-size: 14px; font-weight: bold; color: #0f2044; }
        .zra-block { margin-top: 22px; padding: 12px 16px; border: 1px solid #e5e7eb; background: #f9fafb; font-size: 11px; color: #374151; }
        .zra-label { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #6b7280; margin-bottom: 8px; }
        .zra-block table { border-collapse: collapse; }
        .zra-block td { padding: 2px 8px 2px 0; font-size: 11px; }
        .zra-block td.key { color: #6b7280; }
        .zra-sig { margin-top: 6px; word-break: break-all; color: #374151; }
        .reason { font-size: 11px; color: #555; margin-bottom: 20px; }
    </style>
</head>
<body>
<div class="page">
    <div class="accent-bar"></div>

    <table class="layout header">
        <tr>
            <td>
                @if (!empty($logoSrc))
                    <img src="{{ $logoSrc }}" alt="{{ $company->name }}" style="max-height:60px; margin-bottom:8px;" />
                @endif
                <div class="company-name">{{ $company->name }}</div>
                <div class="company-detail">
                    @if ($company->address){{ $company->address }}@if ($company->city), {{ $company->city }}@endif<br>@endif
                    @if ($company->tpin)TPIN: {{ $company->tpin }}<br>@endif
                    @if ($company->vat_number)VAT: {{ $company->vat_number }}<br>@endif
                    @if ($company->email){{ $company->email }}@endif
                </div>
            </td>
            <td class="right">
                <div class="doc-title">CREDIT NOTE</div>
                <div class="doc-meta">
                    <strong>{{ $note->credit_note_number }}</strong><br><br>
                    Date: <strong>{{ $note->issue_date->format('d F Y') }}</strong><br>
                    Invoice: <strong>{{ $note->invoice->invoice_number }}</strong>
                    @if ($note->invoice->zra_rcpt_no)<br>Invoice ZRA receipt: <strong>{{ $note->invoice->zra_rcpt_no }}</strong>@endif
                </div>
            </td>
        </tr>
    </table>

    <div class="bill-to">
        <div class="section-label">Credit To</div>
        <div class="bill-to-name">{{ $note->contact->name }}</div>
        <div class="bill-to-detail">
            @if ($note->contact->address){{ $note->contact->address }}<br>@endif
            @if ($note->contact->tpin)TPIN: {{ $note->contact->tpin }}@endif
        </div>
    </div>

    <div class="reason">
        <strong>Reason:</strong> {{ $note->reason_label }}@if ($note->reason_note) — {{ $note->reason_note }}@endif
    </div>

    <table class="items">
        <thead>
            <tr>
                <th>Description</th>
                <th class="r" style="width:48px">Qty</th>
                <th class="r" style="width:92px">Unit Price</th>
                <th class="r" style="width:84px">VAT</th>
                <th class="r" style="width:104px">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($note->items as $item)
            <tr>
                <td>{{ $item->description }}</td>
                <td class="r">{{ (float) $item->quantity }}</td>
                <td class="r">{{ number_format($item->unit_price, 2) }}</td>
                <td class="r">{{ $item->taxRate ? $item->taxRate->name : '—' }}</td>
                <td class="r"><strong>ZMW {{ number_format($item->total, 2) }}</strong></td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <table class="layout">
        <tr>
            <td></td>
            <td style="width:260px">
                <table class="totals-table">
                    <tr><td>Subtotal</td><td class="tr">ZMW {{ number_format($note->subtotal, 2) }}</td></tr>
                    <tr><td>VAT</td><td class="tr">ZMW {{ number_format($note->tax_amount, 2) }}</td></tr>
                    <tr class="total"><td>Total Credited</td><td class="tr">ZMW {{ number_format($note->total, 2) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    @if ($note->zra_submitted_at)
    <div class="zra-block">
    @if (!empty($qrSrc))
        <img src="{{ $qrSrc }}" alt="ZRA receipt QR code" style="float:right; width:96px; height:96px; margin-left:12px;" />
    @endif
        <div class="zra-label">ZRA Smart Invoice — Credit Note</div>
        <table>
            <tr><td class="key">Receipt No.</td><td><strong>{{ $note->zra_rcpt_no }}</strong></td></tr>
            <tr><td class="key">SDC ID</td><td>{{ $note->zra_sdc_id }}</td></tr>
            <tr><td class="key">MRC No.</td><td>{{ $note->zra_mrc_no }}</td></tr>
            <tr><td class="key">Date Submitted</td><td>{{ $note->zra_submitted_at->format('d M Y H:i') }}</td></tr>
        </table>
        <div class="zra-sig"><span style="color:#6b7280;">Signature: </span>{{ $note->zra_rcpt_sign }}</div>
        @if ($note->zra_internal_data)<div class="zra-sig"><span style="color:#6b7280;">Internal data: </span>{{ $note->zra_internal_data }}</div>@endif
        <div style="clear:both;"></div>
    </div>
    @endif
</div>
</body>
</html>
