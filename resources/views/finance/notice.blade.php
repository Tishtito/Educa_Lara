{{-- One family's balance (FamilyBalances), amounts in cents. --}}
@php
    $money = fn (int $cents) => \App\Domain\Finance\Ledger\Money::format($cents);
@endphp
<p>Dear {{ $page['guardian']->name }},</p>
<p>This is the school fee balance on {{ \Illuminate\Support\Carbon::parse($page['as_of'])->format('j M Y') }}.</p>
<table class="fp-lines">
<thead><tr><th>Pupil</th><th>Number</th><th>Class</th><th class="fp-num">Overdue</th><th class="fp-num">Balance</th></tr></thead>
<tbody>
@foreach ($page['students'] as $student)
<tr>
<td>{{ $student['full_name'] }}</td>
<td>{{ $student['assessment_no'] }}</td>
<td>{{ $student['class_name'] }}</td>
<td class="fp-num">{{ $student['overdue'] > 0 ? $money($student['overdue']) : '' }}</td>
<td class="fp-num">{{ $student['balance'] < 0 ? $money(-$student['balance']).' paid ahead' : $money($student['balance']) }}</td>
</tr>
@endforeach
<tr class="fp-total"><td colspan="4">Total to pay</td><td class="fp-num">{{ $money($page['balance']) }}</td></tr>
</tbody>
</table>
@if ($page['payment_instructions'])
<div class="fp-note"><strong>How to pay</strong><br>
@foreach (preg_split('/\R/u', $page['payment_instructions']) as $line)
{{ $line }}<br>
@endforeach
</div>
@endif
<p class="fp-note">If you have already paid, please ignore this notice or bring your receipt to the school.</p>
