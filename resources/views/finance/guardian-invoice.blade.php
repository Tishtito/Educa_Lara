@php($money = fn (int $cents) => number_format($cents / 100, 2))
<table class="fp-meta">
<tr>
<td><strong>{{ $page['guardian'] }}</strong>@if ($page['phone'])<br>{{ $page['phone'] }}@endif</td>
<td style="text-align: right">{{ $page['term'] }}</td>
</tr>
</table>
@foreach ($page['pupils'] as $pupil)
<p><strong>{{ $pupil['name'] }}</strong> <span class="fp-small">{{ implode(' · ', array_filter([$pupil['class_name'], $pupil['assessment_no']])) }}</span></p>
<table class="fp-lines">
<tr><th>Description</th><th>Due</th><th class="fp-num">Amount (KES)</th></tr>
@foreach ($pupil['documents'] as $body)
<tr><td colspan="3" class="fp-small">{{ $body['number'] }}, issued {{ $body['issued_on']->format('j M Y') }}</td></tr>
@foreach ($body['lines'] as $line)
<tr>
<td>{{ $line['description'] }}@if ($line['category'] && $line['category'] !== $line['description'])<br><span class="fp-small">{{ $line['category'] }}</span>@endif</td>
<td>{{ $line['due_on']?->format('j M Y') }}</td>
<td class="fp-num">{{ $money($line['amount']) }}</td>
</tr>
@endforeach
@include('finance.partials.invoice-balance', ['body' => $body])
@endforeach
<tr class="fp-total"><td colspan="2">Balance due for {{ $pupil['name'] }}</td><td class="fp-num">{{ $money($pupil['due']) }}</td></tr>
</table>
@endforeach
<table class="fp-lines">
<tr class="fp-total"><td>Total balance due</td><td class="fp-num">KES {{ $money($page['due']) }}</td></tr>
</table>
@if ($page['instructions'])
<div class="fp-note"><strong>How to pay</strong><div style="white-space: pre-line">{{ $page['instructions'] }}</div></div>
@endif
