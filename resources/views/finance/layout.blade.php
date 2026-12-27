<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
@page { margin: 14mm 14mm 16mm; }
body { font-family: Helvetica, sans-serif; font-size: 10pt; color: #1f2937; margin: 0; }
.fp-page { page-break-after: always; }
.fp-last { page-break-after: auto; }
.fp-head { width: 100%; border-bottom: 1.5pt solid #1f2937; margin-bottom: 5mm; }
.fp-head td { vertical-align: top; padding-bottom: 3mm; }
.fp-logo { width: 22mm; }
.fp-logo img { max-width: 18mm; max-height: 18mm; }
.fp-school { font-size: 14pt; font-weight: bold; }
.fp-small { font-size: 8pt; color: #6b7280; }
.fp-title { text-align: right; font-size: 13pt; font-weight: bold; }
table.fp-meta { width: 100%; margin-bottom: 5mm; }
table.fp-meta td { padding: 0.6mm 0; vertical-align: top; }
table.fp-lines { width: 100%; border-collapse: collapse; margin-bottom: 5mm; }
table.fp-lines th { text-align: left; font-size: 8.5pt; border-bottom: 1pt solid #1f2937; padding: 1.5mm 1mm; }
table.fp-lines td { border-bottom: 0.4pt solid #d1d5db; padding: 1.5mm 1mm; vertical-align: top; }
table.fp-lines .fp-num { text-align: right; white-space: nowrap; }
table.fp-lines tr.fp-total td { font-weight: bold; border-top: 1pt solid #1f2937; border-bottom: none; }
.fp-note { font-size: 9pt; margin-top: 4mm; }
.fp-foot { font-size: 8pt; color: #6b7280; margin-top: 8mm; }
</style>
</head>
<body>
@foreach ($pages as $page)
<div class="fp-page{{ $loop->last ? ' fp-last' : '' }}">
<table class="fp-head"><tr>
@if ($logo)<td class="fp-logo"><img src="{{ $logo }}" alt=""></td>@endif
<td>
<div class="fp-school">{{ $school->name }}</div>
<div class="fp-small">{{ implode(' · ', array_filter([$school->address, $school->phone, $school->email])) }}</div>
</td>
<td class="fp-title">{{ $page['title'] ?? '' }}</td>
</tr></table>
@include($view, ['page' => $page, 'school' => $school])
<div class="fp-foot">Printed {{ \Illuminate\Support\Carbon::parse($printedOn)->format('j M Y') }}</div>
</div>
@endforeach
</body>
</html>
