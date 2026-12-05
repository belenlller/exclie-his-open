<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\SterilizationLoad;
use App\Models\SurgicalTray;
use App\Models\SurgicalTrayMovement;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Impresos de CEYE (simulacro 2, 18-nov-2026: «que se puedan imprimir el registro, ya sea el de
 * la orden de esterilización, y en este salga que se va a esterilizar; sirve para mantener
 * registro»). HTML con el layout común de `resources/views/print/`.
 *
 * Los procedimientos salen por FOLIO (#id), nunca con el nombre de la paciente: a CEYE le basta
 * el folio para la trazabilidad.
 */
class CeyePrintController extends Controller
{
    /** Orden de esterilización de una carga: qué se va a esterilizar, con qué método y hasta cuándo. */
    public function order(Request $request, int $id)
    {
        $load = SterilizationLoad::with([
            'warehouse.branch:id,name', 'creator:id,name',
            'trays' => fn ($q) => $q->orderBy('code')->with('items:id,surgical_tray_id,kind,quantity'),
            'pieces:material_pieces.id,material_pieces.code,material_pieces.material_id', 'pieces.material:id,name',
        ])->findOrFail($id);

        $this->audit($request, 'CEYE_ORDER_PRINT', "Impresión de la orden de esterilización de la carga #{$load->id}");

        return view('print.ceye.sterilization-order', [
            'load' => $load,
            'sterileUntil' => $load->sterileUntil(),
            'shelfLifeDays' => SterilizationLoad::shelfLifeDays($load->method),
        ]);
    }

    /** Bitácora de una charola: todos sus movimientos. */
    public function trayLog(Request $request, SurgicalTray $tray)
    {
        $movements = SurgicalTrayMovement::with(['user:id,name', 'sterilizationLoad:id,method'])
            ->where('surgical_tray_id', $tray->id)
            ->orderBy('occurred_at')->orderBy('id')->get();

        $this->audit($request, 'TRAY_LOG_PRINT', "Impresión de la bitácora de la charola {$tray->code} ({$movements->count()} movimientos)");

        return view('print.ceye.tray-log', [
            'tray' => $tray,
            'movements' => $movements,
            'start' => null,
            'end' => null,
        ]);
    }

    /** Bitácora general de charolas por rango de fechas (por omisión, el mes en curso). */
    public function generalLog(Request $request)
    {
        $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ], ['to.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.'], ['from' => 'desde', 'to' => 'hasta']);

        $start = $request->filled('from') ? Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $end = $request->filled('to') ? Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        $movements = SurgicalTrayMovement::with(['user:id,name', 'sterilizationLoad:id,method'])
            ->whereBetween('occurred_at', [$start, $end])
            ->orderBy('occurred_at')->orderBy('id')->limit(3000)->get();

        $this->audit($request, 'TRAY_LOG_PRINT', 'Impresión de la bitácora general de charolas '.$start->toDateString().' a '.$end->toDateString()." ({$movements->count()} movimientos)");

        return view('print.ceye.tray-log', [
            'tray' => null,
            'movements' => $movements,
            'start' => $start,
            'end' => $end,
        ]);
    }

    private function audit(Request $request, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(), 'action' => $action, 'description' => $description,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}
