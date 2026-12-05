<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\MaterialPiece;
use App\Models\SterilizationLoad;
use App\Models\Study;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * CEYE: cargas de esterilización con indicadores y trazabilidad carga→estudio
 * y carga→pieza de instrumental.
 */
class CeyeController extends Controller
{
    public function storeLoad(Request $request)
    {
        $validated = $request->validate([
            'warehouse_id' => 'required|exists:warehouses,id',
            'autoclave' => 'nullable|string|max:100',
            'cycle_number' => 'nullable|string|max:50',
            // Vapor o plasma: de él sale la vigencia de lo que se esterilice (18-nov-2026).
            'method' => ['required', Rule::in(array_keys(SterilizationLoad::METHODS))],
            'load_date' => 'required|date',
            'notes' => 'nullable|string',
            // Instrumental suelto por piezas (Kelly, Allis…) y material extra en texto libre: lo
            // pidió CEYE en su listado de charolas (29-oct-2026).
            'extra_instruments' => 'nullable|array|max:50',
            'extra_instruments.*.name' => 'required|string|max:80',
            'extra_instruments.*.pieces' => 'required|integer|min:1|max:999',
            'extra_material' => 'nullable|string|max:2000',
        ], ['method.required' => 'Elige el método de esterilización (vapor o plasma).'],
            ['extra_instruments.*.name' => 'instrumento', 'extra_instruments.*.pieces' => 'piezas', 'method' => 'método de esterilización']);

        $validated['extra_instruments'] = collect($validated['extra_instruments'] ?? [])
            ->map(fn ($i) => ['name' => trim($i['name']), 'pieces' => (int) $i['pieces']])
            ->filter(fn ($i) => $i['name'] !== '')->values()->all() ?: null;
        $validated['extra_material'] = trim((string) ($validated['extra_material'] ?? '')) ?: null;

        SterilizationLoad::create([
            ...$validated,
            'load_date' => Carbon::parse($validated['load_date']),
            'status' => 'pendiente',
            'created_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Carga de esterilización registrada.');
    }

    /** Resultado de los indicadores → estado de la carga. */
    public function setStatus(Request $request, int $id)
    {
        $load = SterilizationLoad::findOrFail($id);

        $validated = $request->validate([
            'chemical_indicator' => 'required|boolean',
            'biological_indicator' => 'required|boolean',
        ]);

        $status = ($validated['chemical_indicator'] && $validated['biological_indicator'])
            ? 'conforme' : 'no_conforme';

        // Charolas de la carga (19-oct): conforme → estériles y disponibles (recuerdan con qué
        // carga salieron y, desde el 18-nov, hasta cuándo valen según el método); no conforme →
        // regresan a «por esterilizar». Cada una deja su movimiento en la bitácora.
        $charolas = DB::transaction(function () use ($load, $validated, $status) {
            $load->update([...$validated, 'status' => $status]);
            $hasta = $load->sterileUntil();
            $charolas = $load->trays()->get();
            foreach ($charolas as $tray) {
                $status === 'conforme'
                    ? $tray->changeStatus('disponible', 'esterilizada', [
                        'sterilization_load_id' => $load->id, 'method' => $load->method, 'sterile_until' => $hasta,
                        'attributes' => [
                            'last_sterilization_load_id' => $load->id, 'sterilized_at' => $load->load_date,
                            'sterile_until' => $hasta, 'sterilization_method' => $load->method,
                        ],
                    ])
                    : $tray->changeStatus('por_esterilizar', 'carga_no_conforme', [
                        'sterilization_load_id' => $load->id, 'method' => $load->method,
                        'notes' => 'Indicador químico '.($validated['chemical_indicator'] ? 'pasó' : 'falló')
                            .' · biológico '.($validated['biological_indicator'] ? 'pasó' : 'falló'),
                    ]);
            }

            return $charolas;
        });
        $codigos = trim($load->pieces()->pluck('code')->merge($charolas->pluck('code'))->implode(', '));

        // Una carga NO CONFORME tiene que decir QUÉ instrumental reprocesar, no
        // solo a qué pacientes contactar: las piezas y charolas ligadas quedan en la bitácora.

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_STATUS',
            'description' => "Carga de esterilización #{$load->id} → {$status}"
                . ($status === 'no_conforme' ? ' (REVISAR procedimientos ligados)' : '')
                . ($status === 'no_conforme' && $codigos !== '' ? " · REPROCESAR piezas: {$codigos}" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', $status === 'conforme'
            ? 'Carga marcada como conforme.'
            : 'Carga NO conforme: revisa los procedimientos ligados a esta carga'
                . ($codigos !== '' ? " y reprocesa las piezas {$codigos}." : '.'));
    }

    /**
     * Registrar qué pieza de instrumental iba dentro de la carga. Sin esto, una
     * carga NO CONFORME no dice qué reprocesar. No cuenta el ciclo: el ciclo se
     * cuenta cuando la pieza regresa del CEYE (MaterialPieceController::move),
     * para no contarlo dos veces.
     */
    public function linkPiece(Request $request, int $id)
    {
        $load = SterilizationLoad::findOrFail($id);
        $validated = $request->validate(['code' => 'required|string|max:60']);

        $piece = MaterialPiece::where('code', trim($validated['code']))->first();

        if (! $piece) {
            return redirect()->back()->withErrors(['code' => "No existe una pieza con el código {$validated['code']}."]);
        }
        if ($piece->estaRetirada()) {
            return redirect()->back()->withErrors(['code' => "La pieza {$piece->code} está retirada: no entra a esterilizar."]);
        }

        $load->pieces()->syncWithoutDetaching([$piece->id]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_PIECE',
            'description' => "Pieza {$piece->code} registrada en la carga de esterilización #{$load->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Pieza {$piece->code} registrada en la carga #{$load->id}.");
    }

    /** Meter una CHAROLA completa a la carga (19-oct): un código en vez de pieza por pieza. */
    public function linkTray(Request $request, int $id)
    {
        $load = SterilizationLoad::findOrFail($id);
        $validated = $request->validate(['code' => 'required|string|max:40']);
        $tray = \App\Models\SurgicalTray::where('code', strtoupper(trim($validated['code'])))->first();

        if (! $tray) {
            return redirect()->back()->withErrors(['code' => "No existe una charola con el código {$validated['code']}."]);
        }
        if (! $tray->active) {
            return redirect()->back()->withErrors(['code' => "La charola {$tray->code} está dada de baja."]);
        }
        if ($tray->status === 'en_uso') {
            return redirect()->back()->withErrors(['code' => "La charola {$tray->code} sigue en uso en una cirugía: se esteriliza cuando terminen el procedimiento."]);
        }
        if ($load->status !== 'pendiente') {
            return redirect()->back()->withErrors(['code' => 'Esa carga ya tiene resultado: registra la charola en una carga nueva.']);
        }

        if ($tray->status === 'en_esterilizacion' && $load->trays()->whereKey($tray->id)->exists()) {
            // Doble clic o código repetido: ya está en esta carga; no se duplica el movimiento.
            return redirect()->back()->with('success', "La charola {$tray->code} ya está en la carga #{$load->id}.");
        }

        DB::transaction(function () use ($load, $tray) {
            $load->trays()->syncWithoutDetaching([$tray->id]);
            $tray->changeStatus('en_esterilizacion', 'enviada_esterilizar', [
                'sterilization_load_id' => $load->id, 'method' => $load->method,
            ]);
        });

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_TRAY',
            'description' => "Charola {$tray->code} registrada en la carga de esterilización #{$load->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Charola {$tray->code} en la carga #{$load->id}.");
    }

    /** Ligar la carga a un procedimiento (trazabilidad instrumental→paciente). */
    public function linkStudy(Request $request, int $id)
    {
        $load = SterilizationLoad::findOrFail($id);
        $validated = $request->validate(['study_id' => 'required|integer|exists:studies,id']);

        $study = Study::findOrFail($validated['study_id']);
        $load->studies()->syncWithoutDetaching([$study->id]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_LINK',
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'description' => "Carga de esterilización #{$load->id} ligada al procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Carga ligada al procedimiento #{$study->id}.");
    }
}
