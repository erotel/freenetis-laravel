@extends('layouts.app')
@section('title', 'Mapa adres')
@section('menu') <x-freenetis-menu /> @endsection
@section('breadcrumbs')
<div id="breadcrumbs"><a href="{{ route('subnets.index') }}">Subnety</a> &raquo; Mapa adres</div>
@endsection
@section('content')
<style>
    .am-range { margin-bottom: 22px; padding: 14px 1.25rem; }
    .am-head, .am-row { display: flex; align-items: center; gap: 8px; }
    .am-label { width: 92px; flex: none; font-family: monospace; font-size: 12px; color: var(--fn-text-muted); text-align: right; }
    .am-scale { position: relative; flex: 1; height: 16px; font-family: monospace; font-size: 11px; color: var(--fn-text-muted); }
    .am-scale span { position: absolute; transform: translateX(-1px); }
    .am-bar { position: relative; flex: 1; height: 24px; margin: 1px 0; border: 1px solid var(--fn-border); border-radius: 3px;
              background: repeating-linear-gradient(90deg, var(--fn-quote-bg) 0 calc(12.5% - 1px), var(--fn-border) calc(12.5% - 1px) 12.5%); }
    .am-block { position: absolute; top: 0; bottom: 0; min-width: 3px; box-sizing: border-box; border-right: 1px solid rgba(0,0,0,.35);
                overflow: hidden; white-space: nowrap; font-size: 11px; line-height: 22px; padding: 0 3px; color: #1a1a1a; text-decoration: none; }
    /* text vždy tmavý — pozadí bloků je světlé i v tmavém režimu (globální barvy odkazů by byly nečitelné) */
    .am-block, .am-block:link, .am-block:visited, .am-block:hover { color: #1a1a1a !important; }
    .am-block:hover { outline: 2px solid #2563eb; z-index: 2; }
    .am-gap { margin: 3px 0 3px 100px; font-size: 12px; color: var(--fn-text-muted); font-style: italic; }
    .am-legend { display: flex; flex-wrap: wrap; gap: 14px; align-items: center; font-size: 13px; }
    .am-sw { display: inline-block; width: 18px; height: 12px; border: 1px solid var(--fn-border); vertical-align: middle; margin-right: 4px; }
</style>
@php
    // obsazenost podsítě → barva (zelená = volná … červená = plná)
    $color = function (array $b): string {
        $usable = $b['size'] > 2 ? $b['size'] - 2 : $b['size'];
        $ratio  = $usable > 0 ? min(1, $b['used'] / $usable) : 0;
        return 'hsl(' . round(120 * (1 - $ratio)) . ',65%,' . ($b['used'] ? 62 : 82) . '%)';
    };
@endphp
<div class="m-page">
<div class="m-title-row"><h2>Mapa adres</h2></div>
<div class="m-subtitle">Každý řádek je jeden blok /24 (256 adres). Kliknutím na podsíť otevřete její detail.</div>

<div class="m-card am-range">
    <div class="am-legend">
        <span><span class="am-sw" style="background:var(--fn-quote-bg)"></span>volné (bez podsítě)</span>
        <span><span class="am-sw" style="background:hsl(120,65%,82%)"></span>podsíť bez IP</span>
        <span><span class="am-sw" style="background:hsl(120,65%,62%)"></span>málo obsazená</span>
        <span><span class="am-sw" style="background:hsl(60,65%,62%)"></span>z poloviny</span>
        <span><span class="am-sw" style="background:hsl(0,65%,62%)"></span>plná</span>
    </div>
</div>

@foreach($ranges as $r)
<div class="m-card am-range">
    <h3 style="margin:0 0 4px;font-family:monospace">{{ $r['cidr'] }}</h3>
    <div style="font-size:13px;color:var(--fn-text-muted);margin-bottom:10px">
        {{ $r['subnets'] }} podsítí · v podsítích {{ number_format($r['covered'], 0, ',', ' ') }} z {{ number_format($r['total'], 0, ',', ' ') }} adres
        ({{ $r['total'] ? round(100 * $r['covered'] / $r['total']) : 0 }} %) · volných {{ number_format($r['total'] - $r['covered'], 0, ',', ' ') }}
    </div>
    <div class="am-head">
        <div class="am-label"></div>
        <div class="am-scale">
            @for($i = 0; $i < 256; $i += 32)<span style="left:{{ $i / 2.56 }}%">.{{ $i }}</span>@endfor
        </div>
    </div>
    @foreach($r['rows'] as $row)
        @if($row['type'] === 'gap')
            <div class="am-gap">
                {{ $row['count'] > 1 ? $row['from'] . '.0 – ' . $row['to'] . '.255' : $row['from'] . '.0/24' }}
                — volné ({{ $row['count'] }}× /24, {{ number_format($row['count'] * 256, 0, ',', ' ') }} adres)
            </div>
        @else
            <div class="am-row">
                <div class="am-label">{{ $row['prefix'] }}.x</div>
                <div class="am-bar">
                    @foreach($row['blocks'] as $b)
                    <a class="am-block" href="{{ route('subnets.show', $b['id']) }}"
                       style="left:{{ $b['start'] / 2.56 }}%;width:{{ $b['len'] / 2.56 }}%;background:{{ $color($b) }}"
                       title="{{ $b['name'] }} ({{ $b['cidr'] }}) — IP adres: {{ $b['used'] }} / {{ $b['size'] }}">@if($b['len'] >= 16){{ $b['first'] ? $b['name'] : '…' }}@endif</a>
                    @endforeach
                </div>
            </div>
        @endif
    @endforeach
</div>
@endforeach
</div>
@endsection
