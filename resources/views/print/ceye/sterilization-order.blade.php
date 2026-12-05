{{--
    ORDEN DE ESTERILIZACIÓN de una carga de CEYE (simulacro 2, 18-nov-2026): «que se pueda imprimir
    el registro de la orden de esterilización, y en este salga que se va a esterilizar; sirve para
    mantener registro». Lleva el método y la vigencia que resulta (vapor 30 días, plasma 365:
    `SterilizationLoad::SHELF_LIFE_DAYS`) y renglones de firma de quien entrega y quien recibe.
--}}
@extends('print.layout')

@section('doc_type', 'Orden de esterilización')
@section('doc_folio_label', 'Carga')
@section('doc_folio', '#' . $load->id)
@section('doc_date', optional($load->load_date)->format('d/m/Y H:i'))
@section('foot_note')
    <div class="legal">Registro de CEYE generado electrónicamente. La trazabilidad carga → procedimiento queda en el sistema.</div>
@endsection

@section('extra_styles')
<style>
    .ord-grid { width:100%; border-collapse:collapse; margin-bottom:14px; }
    .ord-grid td { border:1px solid var(--line); padding:6px 9px; vertical-align:top; width:25%; }
    .ord-grid .v { font-size:12px; font-weight:600; color:var(--navy-text); }
    .ord-list { width:100%; border-collapse:collapse; font-size:10.5px; margin-bottom:14px; }
    .ord-list th { background:var(--mint); text-align:left; border:1px solid var(--line); padding:5px 8px; font-size:9px; text-transform:uppercase; letter-spacing:.4px; color:var(--muted); }
    .ord-list td { border:1px solid var(--line); padding:5px 8px; }
    .ord-list .num { text-align:right; font-variant-numeric:tabular-nums; }
    .ord-h { font-size:11px; font-weight:700; color:var(--navy-text); text-transform:uppercase; letter-spacing:.4px; margin:16px 0 6px; }
    .ord-note { border-left:3px solid var(--aqua); background:var(--mint); padding:7px 11px; font-size:10.5px; margin-bottom:14px; }
    .ord-bad { color:#b42318; font-weight:700; }
</style>
@endsection

@section('content')
    <h2 class="doc-title">Orden de esterilización</h2>
    <div class="doc-title-underline"></div>

    <div class="ord-note">
        @if ($load->status === 'pendiente')
            <strong>Se envía a esterilizar</strong> el material listado abajo por
            <strong>{{ $load->methodLabel() }}</strong>. Si la carga resulta conforme, queda estéril
            {{ $shelfLifeDays }} días: <strong>hasta el {{ optional($sterileUntil)->format('d/m/Y H:i') }}</strong>.
        @elseif ($load->status === 'conforme')
            Carga <strong>conforme</strong> por {{ $load->methodLabel() }}: el material listado es estéril
            <strong>hasta el {{ optional($sterileUntil)->format('d/m/Y H:i') }}</strong> ({{ $shelfLifeDays }} días).
        @else
            <span class="ord-bad">Carga NO CONFORME:</span> el material listado NO es estéril y se tiene que reprocesar.
            Revisa los procedimientos ligados a esta carga.
        @endif
    </div>

    <table class="ord-grid">
        <tr>
            <td><div class="label">Carga</div><div class="v">#{{ $load->id }}</div></td>
            <td><div class="label">Fecha y hora</div><div class="v">{{ optional($load->load_date)->format('d/m/Y H:i') }}</div></td>
            <td><div class="label">Método</div><div class="v">{{ $load->methodLabel() }}</div></td>
            <td><div class="label">Vigencia</div><div class="v">{{ $shelfLifeDays }} días</div></td>
        </tr>
        <tr>
            <td><div class="label">Autoclave / equipo</div><div class="v">{{ $load->autoclave ?: '—' }}</div></td>
            <td><div class="label">Ciclo</div><div class="v">{{ $load->cycle_number ?: '—' }}</div></td>
            <td><div class="label">CEYE</div><div class="v">{{ trim(($load->warehouse?->branch?->name ?? '') . ' · ' . ($load->warehouse?->name ?? ''), ' ·') ?: '—' }}</div></td>
            <td><div class="label">Registró</div><div class="v">{{ $load->creator?->name ?? '—' }}</div></td>
        </tr>
        <tr>
            <td><div class="label">Indicador químico</div><div class="v">{{ is_null($load->chemical_indicator) ? 'Pendiente' : ($load->chemical_indicator ? 'Pasó' : 'Falló') }}</div></td>
            <td><div class="label">Indicador biológico</div><div class="v">{{ is_null($load->biological_indicator) ? 'Pendiente' : ($load->biological_indicator ? 'Pasó' : 'Falló') }}</div></td>
            <td><div class="label">Resultado</div><div class="v">{{ \App\Models\SterilizationLoad::STATUSES[$load->status] ?? $load->status }}</div></td>
            <td><div class="label">Estéril hasta</div><div class="v">{{ $load->status === 'no_conforme' ? 'No aplica' : optional($sterileUntil)->format('d/m/Y H:i') }}</div></td>
        </tr>
    </table>

    <div class="ord-h">Charolas que se van a esterilizar ({{ $load->trays->count() }})</div>
    <table class="ord-list">
        <thead><tr><th style="width:22%">Código</th><th>Charola</th><th style="width:18%" class="num">Piezas de instrumental</th></tr></thead>
        <tbody>
            @forelse ($load->trays as $t)
                <tr>
                    <td style="font-family:monospace">{{ $t->code }}</td>
                    <td>{{ $t->name }}</td>
                    <td class="num">{{ rtrim(rtrim(number_format((float) $t->items->where('kind', 'instrumental')->sum('quantity'), 2, '.', ''), '0'), '.') ?: '0' }}</td>
                </tr>
            @empty
                <tr><td colspan="3" style="text-align:center;color:var(--subtle)">Sin charolas en esta carga.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($load->pieces->count())
        <div class="ord-h">Piezas con código</div>
        <table class="ord-list">
            <thead><tr><th style="width:22%">Código</th><th>Instrumento</th></tr></thead>
            <tbody>
                @foreach ($load->pieces as $p)
                    <tr><td style="font-family:monospace">{{ $p->code }}</td><td>{{ $p->material?->name ?? '—' }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="ord-h">Instrumental suelto</div>
    <table class="ord-list">
        <thead><tr><th>Instrumento</th><th style="width:18%" class="num">Piezas</th></tr></thead>
        <tbody>
            @forelse ($load->extra_instruments ?? [] as $i)
                <tr><td>{{ $i['name'] }}</td><td class="num">{{ $i['pieces'] }}</td></tr>
            @empty
                <tr><td colspan="2" style="text-align:center;color:var(--subtle)">Sin instrumental suelto.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="ord-h">Material extra</div>
    <div class="section-body" style="font-size:11px;margin-bottom:10px">{{ $load->extra_material ?: '—' }}</div>

    @if ($load->notes)
        <div class="ord-h">Notas</div>
        <div class="section-body" style="font-size:11px;margin-bottom:10px">{{ $load->notes }}</div>
    @endif

    <table style="width:100%; margin-top:40px; font-size:11px;">
        <tr>
            <td style="width:50%; text-align:center; padding:0 14px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Entrega</p>
                <p style="color:#5b6472; margin:2px 0 0; font-size:9.5px;">Nombre, firma, fecha y hora</p>
            </td>
            <td style="width:50%; text-align:center; padding:0 14px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Recibe (CEYE)</p>
                <p style="color:#5b6472; margin:2px 0 0; font-size:9.5px;">Nombre, firma, fecha y hora</p>
            </td>
        </tr>
    </table>
@endsection
