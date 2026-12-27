{{-- One payment receipt. $page is built by App\Domain\Finance\Payments\ReceiptPage. --}}
@php($payment = $page['payment'])
@if ($page['reversed'])
<div style="border: 2pt solid #b91c1c; color: #b91c1c; padding: 3mm; margin-bottom: 5mm; text-align: center;">
<div style="font-size: 18pt; font-weight: bold;">REVERSED</div>
<div>This receipt is no longer valid. Reversed on {{ $payment->reversed_on->format('j M Y') }}@if ($payment->reversal_reason): {{ $payment->reversal_reason }}@endif</div>
</div>
@endif
<table class="fp-meta">
<tr><td>Receipt no.</td><td><strong>{{ $payment->number }}</strong></td><td>Date received</td><td>{{ $payment->received_on->format('j M Y') }}</td></tr>
<tr><td>Received from</td><td>{{ $payment->payer_name ?? 'Not known' }}@if ($payment->payer_phone) ({{ $payment->payer_phone }})@endif</td><td>Method</td><td>{{ $page['method'] }}</td></tr>
<tr><td>Amount</td><td><strong>{{ $page['amount'] }}</strong></td><td>Reference</td><td>{{ $payment->reference ?? '-' }}</td></tr>
</table>
@foreach ($page['shares'] as $share)
<table class="fp-lines">
<tr><th colspan="2">{{ $share['name'] }}@if ($share['detail'] !== '') <span class="fp-small">{{ $share['detail'] }}</span>@endif</th><th class="fp-num">{{ $share['amount'] }}</th></tr>
@foreach ($share['lines'] as $line)
<tr><td>{{ $line['number'] }}</td><td>{{ $line['description'] }}</td><td class="fp-num">{{ $line['amount'] }}</td></tr>
@endforeach
@if ($share['held'])
<tr><td></td><td>Held in advance</td><td class="fp-num">{{ $share['held'] }}</td></tr>
@endif
@if ($share['balance'] !== null)
<tr class="fp-total"><td colspan="2">Balance on {{ \Illuminate\Support\Carbon::parse($page['as_of'])->format('j M Y') }}</td><td class="fp-num">{{ $share['balance'] }}</td></tr>
@endif
</table>
@endforeach
@if ($page['unidentified'])
<div class="fp-note">Not yet matched to a pupil: {{ $page['unidentified'] }}</div>
@endif
@if ($payment->recorder)
<div class="fp-note">Received by {{ $payment->recorder->name }}</div>
@endif
