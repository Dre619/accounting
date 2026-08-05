<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title>{{ $docType }} {{ $payment->payment_number }} — {{ $company->name }}</title>
    <style>
        @page { margin: 0; }
        * { box-sizing: border-box; margin: 0; padding: 0; }

        body { font-family: 'DejaVu Sans', sans-serif; font-size: 12px; color: #1a1a1a; }
        .page { padding: 40px 44px 56px; }

        table.layout { width: 100%; border-collapse: collapse; }
        table.layout td { vertical-align: top; }

        .accent-bar { height: 4px; background: #16a34a; margin-bottom: 16px; }

        .header { margin-bottom: 32px; padding-bottom: 20px; border-bottom: 3px solid #0f2044; }
        .company-name { font-size: 19px; font-weight: bold; color: #0f2044; margin-bottom: 4px; }
        .company-detail { font-size: 11px; color: #555; line-height: 1.6; }
        .header .right { text-align: right; }
        .doc-title { font-size: 30px; font-weight: bold; color: #0f2044; }
        .doc-meta { font-size: 11px; color: #555; line-height: 1.7; margin-top: 4px; }
        .doc-meta strong { color: #1a1a1a; }

        .party { margin-bottom: 24px; }
        .section-label { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #888; margin-bottom: 6px; }
        .party-name { font-size: 13px; font-weight: bold; }
        .party-detail { font-size: 11px; color: #555; line-height: 1.6; }

        /* The headline amount — the point of a receipt */
        .amount-box { margin: 22px 0 26px; padding: 18px 20px; background: #f0fdf4; border: 1px solid #bbf7d0; }
        .amount-label { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #15803d; }
        .amount-value { font-size: 26px; font-weight: bold; color: #14532d; margin-top: 4px; }
        .amount-words { font-size: 10.5px; color: #166534; margin-top: 6px; font-style: italic; }

        table.items { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        table.items thead th {
            background: #0f2044; color: #fff; padding: 9px 11px; font-size: 10px; font-weight: bold;
            text-transform: uppercase; letter-spacing: 0.5px; text-align: left;
        }
        table.items thead th.r { text-align: right; }
        table.items tbody td { padding: 9px 11px; font-size: 11.5px; border-bottom: 1px solid #e5e7eb; }
        table.items tbody td.r { text-align: right; }

        .totals-table { width: 260px; border-collapse: collapse; }
        .totals-table td { padding: 5px 0; font-size: 11.5px; }
        .totals-table td.tr { text-align: right; }
        .totals-table tr.total td { border-top: 2px solid #0f2044; padding-top: 8px; font-size: 13px; font-weight: bold; color: #0f2044; }
        .totals-table tr.muted td { color: #6b7280; }

        .notes { margin-top: 20px; padding-top: 16px; border-top: 1px solid #e5e7eb; font-size: 11px; color: #555; }
        .notes strong { color: #1a1a1a; display: block; margin-bottom: 4px; }

        .sign { margin-top: 46px; }
        .sign-line { border-top: 1px solid #9ca3af; width: 220px; padding-top: 5px; font-size: 10px; color: #6b7280; }

        .doc-footer { margin-top: 30px; padding-top: 14px; border-top: 1px solid #e5e7eb; font-size: 10px; color: #aaa; }
        .doc-footer .right { text-align: right; }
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
                    @if ($company->email){{ $company->email }}<br>@endif
                    @if ($company->phone){{ $company->phone }}@endif
                </div>
            </td>
            <td class="right">
                <div class="doc-title">{{ $docType }}</div>
                <div class="doc-meta">
                    <strong>{{ $payment->payment_number }}</strong><br><br>
                    Date: <strong>{{ \Carbon\Carbon::parse($payment->payment_date)->format('d F Y') }}</strong><br>
                    Method: <strong>{{ $methodLabel }}</strong>
                    @if ($payment->reference)<br>Ref: <strong>{{ $payment->reference }}</strong>@endif
                </div>
            </td>
        </tr>
    </table>

    <div class="party">
        <div class="section-label">{{ $partyLabel }}</div>
        <div class="party-name">{{ $payment->contact->name ?? '—' }}</div>
        <div class="party-detail">
            @if ($payment->contact?->address){{ $payment->contact->address }}<br>@endif
            @if ($payment->contact?->tpin)TPIN: {{ $payment->contact->tpin }}<br>@endif
            @if ($payment->contact?->email){{ $payment->contact->email }}@endif
        </div>
    </div>

    <div class="amount-box">
        <div class="amount-label">{{ $payment->type === 'receipt' ? 'Amount Received' : 'Amount Paid' }}</div>
        <div class="amount-value">ZMW {{ number_format($payment->amount, 2) }}</div>
        @if (!empty($amountInWords))
            <div class="amount-words">{{ $amountInWords }}</div>
        @endif
    </div>

    @if ($payment->allocations->isNotEmpty())
    <div class="section-label">Applied To</div>
    <table class="items">
        <thead>
            <tr>
                <th>Document</th>
                <th>Date</th>
                <th class="r" style="width:120px">Document Total</th>
                <th class="r" style="width:120px">Applied</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($payment->allocations as $alloc)
            <tr>
                <td>{{ $alloc->document_number }}</td>
                <td>{{ $alloc->document_date }}</td>
                <td class="r">{{ $alloc->document_total !== null ? number_format($alloc->document_total, 2) : '—' }}</td>
                <td class="r"><strong>ZMW {{ number_format($alloc->amount, 2) }}</strong></td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <table class="layout" style="margin-bottom:10px;">
        <tr>
            <td></td>
            <td style="width:260px">
                <table class="totals-table">
                    <tr><td>{{ $payment->type === 'receipt' ? 'Received' : 'Paid' }}</td><td class="tr">ZMW {{ number_format($payment->amount, 2) }}</td></tr>
                    @if ($payment->withholding_tax_amount > 0)
                    <tr class="muted"><td>Withholding tax</td><td class="tr">ZMW {{ number_format($payment->withholding_tax_amount, 2) }}</td></tr>
                    <tr class="total"><td>Total settled</td><td class="tr">ZMW {{ number_format($payment->amount + $payment->withholding_tax_amount, 2) }}</td></tr>
                    @else
                    <tr class="total"><td>Total</td><td class="tr">ZMW {{ number_format($payment->amount, 2) }}</td></tr>
                    @endif
                    @if ($unallocated > 0)
                    <tr class="muted"><td>Unapplied credit</td><td class="tr">ZMW {{ number_format($unallocated, 2) }}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    @if ($payment->notes)
    <div class="notes"><strong>Notes</strong>{{ $payment->notes }}</div>
    @endif

    <div class="sign">
        <div class="sign-line">Received by / Authorised signature</div>
    </div>

    <table class="layout doc-footer">
        <tr>
            <td>{{ $company->name }} · {{ $company->city ?? 'Zambia' }}</td>
            <td class="right">Generated {{ now()->format('d M Y') }}</td>
        </tr>
    </table>
</div>
</body>
</html>
