{{-- One statement (StatementService): a pupil's, or a guardian's whole family. --}}
@php
    $money = fn (float $amount) => $amount == 0 ? '' : number_format($amount, 2);
    $day = fn (string $date) => \Illuminate\Support\Carbon::parse($date)->format('j M Y');
    $period = $page['period'];
@endphp
<table class="fp-meta"><tr>
<td>
@isset($page['guardian'])
<strong>{{ $page['guardian']['name'] }}</strong><br>
{{ $page['guardian']['phone'] }}
@foreach ($page['students'] as $student)
<br>{{ $student['full_name'] }}, {{ $student['assessment_no'] }}{{ $student['class_name'] ? ', '.$student['class_name'] : '' }}
@endforeach
@else
<strong>{{ $page['student']['full_name'] }}</strong><br>
{{ $page['student']['assessment_no'] }}<br>
{{ $page['student']['class_name'] }}
@endisset
</td>
<td style="text-align: right">
{{ $period['term_name'] ? $period['term_name'].', ' : '' }}{{ $period['academic_year'] }}<br>
{{ $day($period['from']) }} to {{ $day($period['to']) }}
</td>
</tr></table>
<table class="fp-lines">
<thead><tr><th>Date</th><th>Reference</th><th>Description</th><th class="fp-num">Charged</th><th class="fp-num">Paid or credited</th><th class="fp-num">Balance</th></tr></thead>
<tbody>
<tr><td>{{ $day($period['from']) }}</td><td></td><td>Opening balance</td><td></td><td></td><td class="fp-num">{{ number_format($page['opening'], 2) }}</td></tr>
@foreach ($page['entries'] as $entry)
<tr>
<td style="white-space: nowrap">{{ $day($entry['date']) }}</td>
<td>{{ $entry['reference'] }}</td>
<td>{{ $entry['description'] }}</td>
<td class="fp-num">{{ $money($entry['debit']) }}</td>
<td class="fp-num">{{ $money($entry['credit']) }}</td>
<td class="fp-num">{{ number_format($entry['balance'], 2) }}</td>
</tr>
@endforeach
<tr class="fp-total"><td colspan="5">{{ $page['closing'] < 0 ? 'Closing balance (paid ahead)' : 'Closing balance' }}, KES</td><td class="fp-num">{{ number_format($page['closing'], 2) }}</td></tr>
</tbody>
</table>
