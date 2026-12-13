@php
    $at = fn ($iso) => $iso ? \Carbon\CarbonImmutable::parse($iso)->timezone($tz)->format('j M Y, g:i:s A') : '—';
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Packing evidence — {{ $m['order_id'] ?? $m['awb'] }}</title>
<style>
    body { font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; font-size: 13px; color: #111; margin: 24px; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    h2 { font-size: 15px; margin: 22px 0 6px; border-bottom: 1px solid #ccc; padding-bottom: 3px; }
    table { border-collapse: collapse; width: 100%; }
    th, td { text-align: left; padding: 4px 6px; border-bottom: 1px solid #eee; vertical-align: top; }
    th { width: 220px; color: #555; font-weight: 600; }
    .ok { color: #116633; font-weight: 600; }
    .bad { color: #a11; font-weight: 600; }
    code { font-size: 11px; word-break: break-all; }
    .muted { color: #666; }
</style>
</head>
<body>
<h1>Packing evidence</h1>
<p class="muted">Made {{ $at($m['generated_at']) }}. Times are {{ $tz }}. Each file's SHA-256 is listed: a copy whose checksum matches is the file recorded at the packing table.</p>

<h2>Parcel</h2>
<table>
    <tr><th>Order ID</th><td>{{ $m['order_id'] ?? '—' }}</td></tr>
    <tr><th>AWB</th><td>{{ $m['awb'] ?? '—' }}</td></tr>
    <tr><th>Sales channel</th><td>{{ $m['sales_channel'] ?? '—' }}</td></tr>
    <tr><th>Brand</th><td>{{ $m['brand'] ?? '—' }}</td></tr>
    <tr><th>Courier</th><td>{{ $m['courier'] ?? '—' }}</td></tr>
</table>

<h2>Packing</h2>
<table>
    <tr><th>Packed by</th><td>{{ $m['packer']['name'] ?? '—' }} @if(!empty($m['packer']['employee_id'])) (employee {{ $m['packer']['employee_id'] }}) @endif</td></tr>
    <tr><th>Store</th><td>{{ $m['warehouse'] ?? '—' }}</td></tr>
    <tr><th>Packing table</th><td>{{ $m['packing_station'] ? $m['packing_station']['name'].' ('.$m['packing_station']['code'].')' : 'No camera table' }}</td></tr>
    <tr><th>Cameras</th><td>{{ implode(', ', $m['cameras']) ?: '—' }}</td></tr>
    <tr><th>Label scanned (start)</th><td>{{ $at($m['started_at']) }}</td></tr>
    <tr><th>Sealed</th><td>{{ $at($m['sealed_at']) }} @if($m['packing_seconds'] !== null) ({{ $m['packing_seconds'] }} s) @endif</td></tr>
    <tr><th>Label at the seal</th><td>{{ $m['label_scanned_at_seal'] ?? '—' }} @if($m['label_matches'] === true)<span class="ok">matches</span>@elseif($m['label_matches'] === false)<span class="bad">does not match</span>@endif</td></tr>
    <tr><th>Weight</th><td>@if($m['weight_grams']['actual']) {{ $m['weight_grams']['actual'] }} g @if($m['weight_grams']['expected']) (expected {{ $m['weight_grams']['expected'] }} g) @endif @else not weighed @endif</td></tr>
    <tr><th>Verification</th><td class="{{ $m['verification'] === 'Verified' ? 'ok' : 'bad' }}">{{ $m['verification'] }}</td></tr>
    <tr><th>Record of steps</th><td class="{{ $m['event_chain_intact'] ? 'ok' : 'bad' }}">{{ $m['event_chain_intact'] ? 'Unbroken (every step\'s hash follows the one before)' : 'BROKEN — a step was changed or removed' }}</td></tr>
</table>

<h2>Products: expected and scanned</h2>
<table>
    <tr><th>Product</th><td><strong>Expected</strong> · <strong>Scanned</strong></td></tr>
    @foreach($m['expected'] as $i => $row)
        <tr><th>{{ $row['product'] }}</th><td>{{ $row['pieces'] }} · {{ $m['scanned'][$i]['pieces'] ?? 0 }} @if(!empty($m['scanned'][$i]['by_eye'])) (checked by eye) @endif</td></tr>
    @endforeach
    <tr><th>Wrong products stopped</th><td>{{ $m['wrong_product_scans_stopped'] }}</td></tr>
    <tr><th>Extra pieces stopped</th><td>{{ $m['extra_piece_scans_stopped'] }}</td></tr>
</table>

@if($m['visual_check'])
<h2>Visual check</h2>
<table>
    <tr><th>Result</th><td>{{ $m['visual_check']['status'] }} @if($m['visual_check']['confidence'] !== null) (confidence {{ round($m['visual_check']['confidence'] * 100) }}%) @endif</td></tr>
    @foreach($m['visual_check']['findings'] as $f)<tr><th></th><td>{{ $f }}</td></tr>@endforeach
</table>
@endif

@if($m['discrepancies'] || $m['reviewed'] || $m['overrides'] || $m['complaint'])
<h2>Notes</h2>
<table>
    @foreach($m['discrepancies'] as $d)<tr><th>Noted</th><td>{{ $d }}</td></tr>@endforeach
    @if($m['reviewed'])<tr><th>Reviewed</th><td>{{ $m['reviewed']['by'] }}, {{ $at($m['reviewed']['at']) }}: {{ $m['reviewed']['note'] }}</td></tr>@endif
    @foreach($m['overrides'] as $o)<tr><th>Override</th><td>{{ $o['by'] }}, {{ $at($o['at']) }}: {{ $o['reason'] }}</td></tr>@endforeach
    @if($m['complaint'])<tr><th>Complaint</th><td>{{ $at($m['complaint']['raised_at']) }}: {{ $m['complaint']['note'] }} @if($m['complaint']['resolved_at']) — settled {{ $at($m['complaint']['resolved_at']) }}: {{ $m['complaint']['resolution'] }} @endif</td></tr>@endif
</table>
@endif

<h2>Files</h2>
<table>
    @foreach($m['files'] as $f)
        <tr><th>{{ $f['kind'] }}@if(!empty($f['camera'])) · {{ $f['camera'] }}@endif</th><td>{{ $f['file'] }}@if(isset($f['status'])) — <span class="bad">{{ $f['status'] }}</span>@endif<br><code>SHA-256 {{ $f['sha256'] }}</code>@if(!empty($f['breaks_in_recording']))<br><span class="bad">Breaks in the recording: {{ count($f['breaks_in_recording']) }}</span>@endif</td></tr>
    @endforeach
</table>

<h2>Every step</h2>
<table>
    @foreach($m['events'] as $e)
        <tr><th>{{ $e['seq'] }}. {{ str_replace('_', ' ', $e['type']) }}</th><td>{{ $at($e['at']) }} @if($e['by']) · {{ $e['by'] }} @endif @if($e['code']) · <code>{{ $e['code'] }}</code> @endif</td></tr>
    @endforeach
</table>
</body>
</html>
