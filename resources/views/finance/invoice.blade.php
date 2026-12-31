@php($money = fn (int $cents) => number_format($cents / 100, 2))
<table class="fp-meta">
<tr>
<td><strong>{{ $page['student'] }}</strong><br>
{{ $page['class_name'] ?? '' }}@if ($page['assessment_no']) · {{ $page['assessment_no'] }}@endif
@if ($page['guardian'])<br>Parent or guardian: {{ $page['guardian'] }}@endif</td>
<td style="text-align: right">
@if ($page['number'])<strong>{{ $page['number'] }}</strong><br>@endif
{{ $page['term'] }}
@if ($page['issued_on'])<br>Issued {{ $page['issued_on']->format('j M Y') }}@endif
@if ($page['related'])<br>For {{ $page['related'] }}@endif
</td>
</tr>
</table>
@if ($page['reason'])<p class="fp-note">{{ $page['reason'] }}</p>@endif
<table class="fp-lines">
<tr><th>Description</th>@if ($page['is_charge'])<th>Due</th>@endif<th class="fp-num">Amount (KES)</th></tr>
@foreach ($page['lines'] as $line)
<tr>
<td>{{ $line['description'] }}@if ($line['category'] && $line['category'] !== $line['description'])<br><span class="fp-small">{{ $line['category'] }}</span>@endif</td>
@if ($page['is_charge'])<td>{{ $line['due_on']?->format('j M Y') }}</td>@endif
<td class="fp-num">{{ $money($line['amount']) }}</td>
</tr>
@endforeach
@if ($page['is_charge'])
<tr class="fp-total"><td colspan="2">Total</td><td class="fp-num">{{ $money($page['total']) }}</td></tr>
@if ($page['number'])
@include('finance.partials.invoice-balance', ['body' => $page])
<tr class="fp-total"><td colspan="2">Balance due</td><td class="fp-num">{{ $money($page['due']) }}</td></tr>
@endif
@else
<tr class="fp-total"><td>Total credited</td><td class="fp-num">{{ $money($page['total']) }}</td></tr>
@endif
</table>
@if ($page['instructions'])
<div class="fp-note"><strong>How to pay</strong><div style="white-space: pre-line">{{ $page['instructions'] }}</div></div>
@endif
