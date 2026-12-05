@extends('print.layout')
{{-- CONSTANCIA DE CARGOS POR ÁREA (04-nov-2026). Pedido de la clínica: «se debe imprimir para que se pueda dejar
     constancia de los insumos requeridos fuera de paquete» y «nos deben aparecer los cargos que realizó cada
     departamento». En PAQUETE lista solo lo que se cobra aparte del precio de lista; en cuenta DESGLOSADA, todo.
     Precio y tasa son los del cargo (snapshot del momento en que se registró), no los del catálogo de hoy. --}}
@section('doc_type', $paquete ? 'Constancia de Cargos Fuera de Paquete' : 'Cargos por Área')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . now()->format('d/m/Y H:i'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">{{ $paquete ? 'Insumos, medicamentos y cargos fuera de paquete' : 'Cuenta del procedimiento por área' }}</h2>
    <div class="doc-title-underline"></div>

    @if ($paquete)
        <p style="font-size:11px; margin:0 0 8px;">
            Servicio de paquete: <strong>{{ $study->studyTypes->pluck('name')->join(', ') }}</strong>. El precio del paquete
            cubre lo previsto para el servicio. Lo que sigue se registró fuera del paquete y se cobra aparte, en la misma
            cuenta, al egreso.
        </p>
    @endif

    @php $granBase = 0; $granIva = 0; @endphp
    @forelse ($grupos as $area => $rows)
        @php $base = $rows->sum(fn ($c) => $c->amount()); $iva = $rows->sum(fn ($c) => round($c->amount() * (float) $c->iva_rate, 2)); $granBase += $base; $granIva += $iva; @endphp
        <h3 style="font-size:12px; margin:12px 0 4px; color:#1b3556;">{{ $areas[$area] ?? 'Cargos hospitalarios' }}</h3>
        <table class="grid" style="font-size:10.5px;">
            <tr style="background:#f1f7f6;">
                <th style="text-align:left; width:13%;">Fecha y hora</th>
                <th style="text-align:left;">Concepto</th>
                <th style="text-align:left; width:18%;">Indicó / registró</th>
                <th style="text-align:center; width:7%;">Cant.</th>
                <th style="text-align:right; width:11%;">P. unit. s/IVA</th>
                <th style="text-align:center; width:6%;">IVA</th>
                <th style="text-align:right; width:11%;">Importe</th>
            </tr>
            @foreach ($rows as $c)
                @php $ad = $adicionales[$c->id] ?? null; @endphp
                <tr>
                    <td class="tabular-nums">{{ optional($ad?->recorded_at ?? $c->created_at)->format('d/m/Y H:i') }}</td>
                    <td>{{ $c->description }}@if ($ad?->notes)<br><span style="color:#8a93a3;">{{ $ad->notes }}</span>@endif</td>
                    <td>@if ($ad?->ordered_by)Indicó: {{ $ad->ordered_by }}<br>@endif{{ $ad?->recorder?->name ?? $c->creator?->name ?? '—' }}</td>
                    <td style="text-align:center;" class="tabular-nums">{{ rtrim(rtrim(number_format((float) $c->quantity, 2), '0'), '.') }}</td>
                    <td style="text-align:right;" class="tabular-nums">${{ number_format((float) $c->unit_price, 2) }}</td>
                    <td style="text-align:center;">{{ \App\Support\Iva::label((float) $c->iva_rate) }}</td>
                    <td style="text-align:right;" class="tabular-nums">${{ number_format($c->amount(), 2) }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="6" style="text-align:right; font-weight:bold;">Subtotal {{ $areas[$area] ?? 'cargos hospitalarios' }} (s/IVA)</td>
                <td style="text-align:right; font-weight:bold;" class="tabular-nums">${{ number_format($base, 2) }}</td>
            </tr>
        </table>
    @empty
        <p style="font-size:11px; color:#8a93a3;">{{ $paquete ? 'Sin cargos fuera de paquete.' : 'Sin cargos registrados.' }}</p>
    @endforelse

    @if ($grupos->isNotEmpty())
        <table style="width:45%; margin:10px 0 0 auto; font-size:11px; border-collapse:collapse;">
            <tr><td style="padding:2px 4px;">Subtotal (s/IVA)</td><td style="text-align:right;" class="tabular-nums">${{ number_format($granBase, 2) }}</td></tr>
            <tr><td style="padding:2px 4px;">IVA</td><td style="text-align:right;" class="tabular-nums">${{ number_format($granIva, 2) }}</td></tr>
            <tr><td style="padding:2px 4px; font-weight:bold;">Total {{ $paquete ? 'fuera de paquete' : '' }}</td><td style="text-align:right; font-weight:bold; color:#138473;" class="tabular-nums">${{ number_format($granBase + $granIva, 2) }}</td></tr>
        </table>
        <p style="font-size:9px; color:#8a93a3; margin-top:6px;">IVA estimado por renglón; el cobro lo calcula caja sobre la cuenta completa (con descuento, si lo hay).</p>
    @endif

    <table style="width:100%; margin-top:44px; page-break-inside:avoid;"><tr>
        <td style="text-align:center; width:50%; padding:0 10px;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Enfermería (registró)</span></td>
        <td style="text-align:center; width:50%; padding:0 10px;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Paciente o familiar responsable (enterado)</span></td>
    </tr></table>
@endsection
