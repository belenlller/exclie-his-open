{{--
    BITÁCORA DE CHAROLAS (CEYE, simulacro 2, 18-nov-2026): movimientos de una charola o de todas en
    un periodo. Los procedimientos van por FOLIO (#id), sin nombre de la paciente.
    Con $tray es la bitácora de esa charola; sin $tray, la general del periodo $start–$end.
--}}
@extends('print.layout')

@section('doc_type', $tray ? 'Bitácora de charola' : 'Bitácora de charolas')
@section('doc_folio_label', $tray ? 'Charola' : 'Alcance')
@section('doc_folio', $tray ? $tray->code : 'Todas las charolas')
@if ($start)
    @section('doc_date', 'Periodo: ' . $start->format('d/m/Y') . ' — ' . $end->format('d/m/Y'))
@else
    @section('doc_date', 'Impresa el ' . now()->format('d/m/Y H:i'))
@endif
@section('foot_note')
    <div class="legal">Bitácora de CEYE generada electrónicamente. Registro append-only: los movimientos no se editan ni se borran.</div>
@endsection

@section('content')
    <h2 class="doc-title">{{ $tray ? 'Bitácora de la charola ' . $tray->code : 'Bitácora de movimientos de charolas' }}</h2>
    <div class="doc-title-underline"></div>

    @if ($tray)
        <table class="patient-card">
            <tr>
                <td><span class="label">Charola</span><br><strong>{{ $tray->code }}</strong> · {{ $tray->name }}</td>
                <td><span class="label">Estado actual</span><br>
                    @if ($tray->isExpired())
                        <strong style="color:#b42318">Caducada · esterilizar de nuevo</strong>
                    @else
                        {{ \App\Models\SurgicalTray::STATUSES[$tray->status] ?? $tray->status }}{{ $tray->active ? '' : ' (dada de baja)' }}
                    @endif
                </td>
                <td><span class="label">Estéril hasta</span><br>
                    @if ($tray->sterile_until)
                        {{ $tray->sterile_until->format('d/m/Y H:i') }} ({{ \App\Models\SterilizationLoad::METHODS[$tray->sterilization_method] ?? '—' }})
                    @elseif ($tray->status === 'disponible')
                        Sin fecha de esterilización registrada
                    @else
                        —
                    @endif
                </td>
            </tr>
        </table>
    @endif

    <table style="width:100%; border-collapse:collapse; font-size:9.5px;">
        <thead>
            <tr style="background:#f1f7f6;">
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Fecha y hora</th>
                @unless ($tray)<th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Charola</th>@endunless
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Evento</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Estado</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Carga</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Procedimiento</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Usuario</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Notas</th>
            </tr>
        </thead>
        <tbody>
            @php $st = \App\Models\SurgicalTray::STATUSES; @endphp
            @forelse ($movements as $m)
                <tr>
                    <td style="padding:3px 6px; border:1px solid #d7deea; white-space:nowrap; font-variant-numeric:tabular-nums;">{{ $m->occurred_at->format('d/m/Y H:i') }}</td>
                    @unless ($tray)<td style="padding:3px 6px; border:1px solid #d7deea; font-family:monospace;">{{ $m->tray_code }}</td>@endunless
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $m->eventLabel() }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">
                        @if ($m->from_status !== $m->to_status)
                            {{ $m->from_status ? ($st[$m->from_status] ?? $m->from_status) . ' → ' : '' }}{{ $st[$m->to_status] ?? $m->to_status }}
                        @else
                            {{ $st[$m->to_status] ?? ($m->to_status ?? '—') }}
                        @endif
                    </td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">
                        {{ $m->sterilization_load_id ? '#' . $m->sterilization_load_id : '—' }}
                        @if ($m->method) · {{ \App\Models\SterilizationLoad::METHODS[$m->method] ?? $m->method }}@endif
                        @if ($m->sterile_until)<br><span style="color:#5b6472">estéril hasta {{ $m->sterile_until->format('d/m/Y H:i') }}</span>@endif
                    </td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $m->study_id ? '#' . $m->study_id : '—' }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $m->user?->name ?? ($m->user_id ? '—' : 'Sistema') }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $m->notes ?: '' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $tray ? 7 : 8 }}" style="padding:10px; border:1px solid #d7deea; text-align:center; color:#8a93a3;">Sin movimientos registrados{{ $start ? ' en el periodo' : '' }}. La bitácora empieza el 18-nov-2026.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
