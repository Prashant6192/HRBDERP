<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        /* One 100 × 25 mm row of the roll per page: two 50 × 25 mm labels side by side.
           Everything sits at a fixed place on the label, so nothing can push onto another page.
           DejaVu Sans carries the rupee sign. */
        @page { margin: 0; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; color: #000; }
        .row { position: relative; width: 100mm; height: 25mm; overflow: hidden; page-break-after: always; }
        .row.last { page-break-after: auto; }
        .label { position: absolute; top: 0; width: 50mm; height: 25mm; overflow: hidden; }
        .t { position: absolute; left: 2.5mm; right: 2.5mm; white-space: nowrap; overflow: hidden; }
        .bar { position: absolute; top: 1.4mm; height: 6.6mm; background: #000; }
        .code { top: 8.2mm; font-size: 5.4pt; text-align: center; letter-spacing: 0.4pt; }
        .cond { top: 8.4mm; font-size: 4.6pt; text-align: right; }
        .name { top: 11.1mm; font-size: 5pt; font-weight: bold; line-height: 1; white-space: normal; height: 5.7mm; }
        .mrp { top: 17mm; font-size: 6.4pt; font-weight: bold; }
        .mrp span { font-size: 4.2pt; font-weight: normal; }
        .dates { top: 21.3mm; font-size: 5pt; }
    </style>
</head>
<body>
@foreach ($rows as $r => $pair)
    <div class="row{{ $r === count($rows) - 1 ? ' last' : '' }}">
        @foreach ($pair as $c => $i)
            <div class="label" style="left: {{ $c * 50 }}mm">
                @foreach ($labels[$i]['bars'] as [$x, $w])
                    <div class="bar" style="left: {{ 2.5 + $x }}mm; width: {{ $w }}mm"></div>
                @endforeach
                <div class="t code">{{ $labels[$i]['code'] }}</div>
                <div class="t cond">New</div>
                <div class="t name">{{ \Illuminate\Support\Str::limit($labels[$i]['name'], 70) }}</div>
                <div class="t mrp">MRP ₹{{ $labels[$i]['mrp'] }} <span>(incl. of all taxes)</span></div>
                <div class="t dates"><b>MFG</b> {{ $labels[$i]['made'] }} &nbsp; <b>EXP</b> {{ $labels[$i]['expiry'] }}</div>
            </div>
        @endforeach
    </div>
@endforeach
</body>
</html>
