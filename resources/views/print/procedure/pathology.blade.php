@extends('print.layout')
@section('doc_type', 'Solicitud de Estudio Histopatológico')
@section('doc_folio', $record->folio)
@section('doc_date', 'Fecha de toma de muestra: ' . (optional($record->sample_date)->format('d/m/Y') ?? '—'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Solicitud de Estudio Histopatológico</h2>
    <div class="doc-title-underline"></div>

    @php $types = \App\Models\PathologyStudy::TYPES; @endphp
    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:50%;"><span class="label">Médico Patólogo</span><br>{{ $record->pathologist_name ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Médico tratante</span><br>{{ $record->requestedBy->name ?? '—' }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Espécimen / Pieza</span><br>{{ $record->specimen ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Tipo</span><br>{{ $types[$record->type] ?? '—' }}</td>
        </tr>
    </table>

    @foreach (['Diagnóstico' => $record->diagnosis, 'Observaciones' => $record->observations] as $label => $val)
        @if ($val)
            <div style="margin-bottom:10px;"><span class="label">{{ $label }}</span>
                <div class="section-body">{!! nl2br(e($val)) !!}</div></div>
        @endif
    @endforeach

    <table style="width:100%; margin-top:46px;"><tr>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Nombre y firma de Médico Tratante</span></td>
    </tr></table>
@endsection
