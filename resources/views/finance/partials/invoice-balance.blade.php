@if ($body['credited'] > 0)
<tr><td colspan="2">Less credit notes</td><td class="fp-num">-{{ number_format($body['credited'] / 100, 2) }}</td></tr>
@endif
@foreach ($body['aid'] as $scheme => $cents)
<tr><td colspan="2">Less {{ $scheme }}</td><td class="fp-num">-{{ number_format($cents / 100, 2) }}</td></tr>
@endforeach
@if ($body['paid'] > 0)
<tr><td colspan="2">Less paid so far</td><td class="fp-num">-{{ number_format($body['paid'] / 100, 2) }}</td></tr>
@endif
