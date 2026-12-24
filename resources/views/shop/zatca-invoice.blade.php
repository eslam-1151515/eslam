<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>فاتورة ضريبية مبسطة - {{ $order->reference_number }}</title>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;800&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Cairo', sans-serif; background: #f8fafc; color: #0f172a; padding: 24px; direction: rtl; }
        .invoice-box { max-width: 720px; margin: 0 auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 28px; box-shadow: 0 10px 30px rgba(0,0,0,0.05); }
        .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f172a; padding-bottom: 16px; margin-bottom: 20px; gap: 16px; }
        .badge { display: inline-block; background: #0f172a; color: #fff; font-size: 12px; font-weight: 700; padding: 4px 10px; border-radius: 6px; margin-bottom: 6px; }
        .meta-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 20px; font-size: 13px; background: #f8fafc; padding: 14px; border-radius: 10px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 20px; font-size: 13px; }
        th { background: #f1f5f9; text-align: right; padding: 10px 12px; border-bottom: 1px solid #cbd5e1; font-weight: 800; }
        td { padding: 10px 12px; border-bottom: 1px solid #e2e8f0; }
        .totals { width: 100%; max-width: 320px; margin-right: auto; font-size: 14px; }
        .totals-row { display: flex; justify-content: space-between; padding: 6px 0; }
        .totals-row.grand { border-top: 2px solid #0f172a; margin-top: 8px; padding-top: 10px; font-weight: 800; font-size: 16px; }
        .qr-section { margin-top: 24px; padding-top: 20px; border-top: 1px dashed #cbd5e1; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
        .print-btn { background: #0f172a; color: #fff; border: none; padding: 10px 20px; border-radius: 10px; font-family: inherit; font-weight: 700; cursor: pointer; }
        @media print {
            body { background: #fff; padding: 0; }
            .invoice-box { box-shadow: none; border: none; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
@php
    $currSvc = app(\App\Services\CurrencyService::class);
    $zatcaSvc = app(\App\Services\ZatcaQrService::class);
    $tenantModel = $tenant ?? ($order->tenant_id ? \App\Models\Tenant::find($order->tenant_id) : null);
    $ordCurr = $order->currency ?? ($tenantModel?->base_currency ?? 'SAR');
    $fmt = fn($amt) => $currSvc->format((float) $amt, $ordCurr, true);
    $qrPayload = $zatcaQr ?? $zatcaSvc->generateForOrder($order, $tenantModel);
    $items = is_array($order->items) ? $order->items : json_decode($order->items ?? '[]', true);
@endphp
<div class="invoice-box">
    <div class="header">
        <div>
            <span class="badge">فاتورة ضريبية مبسطة (ZATCA)</span>
            <h1 style="font-size:20px;font-weight:800;">{{ $tenantModel?->name ?? config('app.name') }}</h1>
            @if(!empty($tenantModel?->vat_number))
                <p style="font-size:13px;color:#475569;margin-top:4px;">الرقم الضريبي: <strong dir="ltr">{{ $tenantModel->vat_number }}</strong></p>
            @endif
        </div>
        <div style="text-align:left;">
            <div style="font-size:13px;color:#475569;">رقم الفاتورة</div>
            <div style="font-size:16px;font-weight:800;" dir="ltr">#{{ $order->reference_number }}</div>
            <div style="font-size:12px;color:#64748b;margin-top:4px;" dir="ltr">{{ $order->created_at?->format('Y-m-d H:i') }}</div>
        </div>
    </div>

    <div class="meta-grid">
        <div><strong>العميل:</strong> {{ $order->customer_name }}</div>
        <div><strong>الهاتف:</strong> <span dir="ltr">{{ $order->customer_phone }}</span></div>
        <div><strong>المنطقة / المدينة:</strong> {{ $order->governorate ?: '-' }}</div>
        <div><strong>العنوان:</strong> {{ $order->customer_address }}</div>
        <div><strong>العملة:</strong> {{ $ordCurr }}</div>
    </div>

    <table>
        <thead>
            <tr>
                <th>المنتج</th>
                <th>الكمية</th>
                <th>سعر الوحدة</th>
                <th>الإجمالي</th>
            </tr>
        </thead>
        <tbody>
            @foreach($items as $item)
                @php
                    $qty = (int) ($item['quantity'] ?? $item['qty'] ?? 1);
                    $price = (float) ($item['price'] ?? 0);
                    $itemSize = $item['selectedSize'] ?? $item['size'] ?? null;
                    $itemColor = $item['selectedColor'] ?? $item['color'] ?? null;
                    $itemOptions = is_array($item['options'] ?? null) ? $item['options'] : [];
                @endphp
                <tr>
                    <td>
                        <strong>{{ $item['name'] ?? 'منتج' }}</strong>
                        @if($itemSize || $itemColor || !empty($itemOptions))
                            <br><small style="color:#475569;">
                                @if($itemSize) المقاس: {{ $itemSize }} @endif
                                @if($itemColor) {{ $itemSize ? ' | ' : '' }}اللون: {{ $itemColor }} @endif
                                @foreach($itemOptions as $optK => $optV)
                                    @if($optV) {{ ($itemSize || $itemColor || !$loop->first) ? ' | ' : '' }}{{ $optK }}: {{ $optV }} @endif
                                @endforeach
                            </small>
                        @endif
                    </td>
                    <td>{{ $qty }}</td>
                    <td>{!! $fmt($price) !!}</td>
                    <td>{!! $fmt($item['total'] ?? ($price * $qty)) !!}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="totals">
        <div class="totals-row">
            <span>المجموع الفرعي:</span>
            <span>{!! $fmt($order->subtotal ?? 0) !!}</span>
        </div>
        @if((float)($order->discount ?? 0) > 0)
        <div class="totals-row" style="color:#16a34a;">
            <span>الخصم:</span>
            <span>-{!! $fmt($order->discount) !!}</span>
        </div>
        @endif
        @if((float)($order->shipping_cost ?? 0) > 0)
        <div class="totals-row">
            <span>الشحن:</span>
            <span>{!! $fmt($order->shipping_cost) !!}</span>
        </div>
        @endif
        <div class="totals-row">
            <span>ضريبة القيمة المضافة ({{ number_format((float)($order->vat_rate ?? 15), 0) }}%):</span>
            <span>{!! $fmt($order->vat_amount ?? 0) !!}</span>
        </div>
        <div class="totals-row grand">
            <span>الإجمالي شامل الضريبة:</span>
            <span>{!! $fmt($order->total ?? 0) !!}</span>
        </div>
    </div>

    <div class="qr-section">
        <div>
            <div style="font-size:13px;font-weight:700;margin-bottom:4px;">رمز الاستجابة السريعة (ZATCA Phase 1)</div>
            <div style="font-size:11px;color:#64748b;max-width:340px;">متوافق مع متطلبات هيئة الزكاة والضريبة والجمارك للفوترة الإلكترونية المبسطة.</div>
            <button type="button" class="print-btn no-print" onclick="window.print()" style="margin-top:12px;">🖨️ طباعة الفاتورة</button>
        </div>
        <div id="zatca-invoice-qr" style="padding:8px;border:1px solid #e2e8f0;border-radius:10px;background:#fff;"></div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        var el = document.getElementById('zatca-invoice-qr');
        if (el && typeof QRCode !== 'undefined') {
            new QRCode(el, { text: @json($qrPayload), width: 136, height: 136, correctLevel: QRCode.CorrectLevel.M });
        }
    });
</script>
</body>
</html>
