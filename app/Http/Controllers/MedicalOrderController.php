<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\MedicalOrder;
use App\Models\Study;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Hoja de Indicaciones médicas intrahospitalarias (formato de la clínica p. 25).
 *
 * Ciclo de vida de una indicación, cada paso con autor y hora en el renglón Y en audit_log:
 *   1. El MÉDICO la registra (`escribir-nota-clinica`): fecha/hora, texto, su nombre y cédula.
 *      Registrada = firmada: el texto ya no se edita (el modelo lo impide).
 *   2. ENFERMERÍA se da por enterada y, cuando la cumple, la marca aplicada.
 *   3. El médico puede SUSPENDERLA con motivo. No se borra: sigue en la hoja, tachada.
 */
class MedicalOrderController extends Controller
{
    /** Renglones que se aceptan de una vez en «varias indicaciones». */
    private const MAX_POR_ENVIO = 60;

    public function index(Study $study): JsonResponse
    {
        Gate::authorize('view', $study);

        return response()->json([
            'orders' => MedicalOrder::with(['acknowledger:id,name', 'applier:id,name', 'suspender:id,name'])
                ->where('study_id', $study->id)->orderBy('ordered_at')->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $data = $request->validate([
            'ordered_at' => 'required|date',
            'body' => 'required|string|max:5000',
            // Recorrido del 30-nov-2026: varias indicaciones en un solo campo, una por renglón.
            'varias' => 'nullable|boolean',
        ]);
        $user = $request->user();

        // Con «varias», cada renglón no vacío es una indicación (los renglones en blanco se
        // ignoran); sin ella, el texto completo es una sola, como siempre.
        $bodies = ! empty($data['varias'])
            ? collect(preg_split('/\R/u', $data['body']))->map(fn ($l) => trim($l))->filter(fn ($l) => $l !== '')->values()->all()
            : [trim($data['body'])];
        if (! count($bodies) || $bodies === ['']) {
            throw ValidationException::withMessages(['body' => 'Escribe al menos una indicación.']);
        }
        if (count($bodies) > self::MAX_POR_ENVIO) {
            throw ValidationException::withMessages(['body' => 'Son '.count($bodies).' renglones: el máximo por envío es '.self::MAX_POR_ENVIO.'.']);
        }

        DB::transaction(function () use ($bodies, $study, $data, $user, $request) {
            foreach ($bodies as $body) {
                $order = MedicalOrder::create([
                    'study_id' => $study->id,
                    // El paciente sale del procedimiento, nunca del request.
                    'patient_id' => $study->patient_id,
                    'ordered_at' => $data['ordered_at'],
                    'body' => $body,
                    'ordered_by' => $user->id,
                    'doctor_name' => $user->name,
                    'doctor_license' => $user->professional_id,
                ]);
                $this->audit($request, $study, 'MEDICAL_ORDER_CREATE', "Indicación médica #{$order->id} registrada");
            }
        });

        return back()->with('success', count($bodies) === 1 ? 'Indicación registrada.' : count($bodies).' indicaciones registradas.');
    }

    public function acknowledge(Request $request, MedicalOrder $order)
    {
        $study = $this->authorizeOrder($order);
        if ($order->isSuspended() || $order->acknowledged_at) {
            return back()->withErrors(['order' => 'La indicación ya estaba enterada o está suspendida.']);
        }

        $order->update(['acknowledged_at' => now(), 'acknowledged_by' => Auth::id()]);
        $this->audit($request, $study, 'MEDICAL_ORDER_ACK', "Enfermería enterada de la indicación #{$order->id}");

        return back()->with('success', 'Indicación marcada como enterada.');
    }

    public function apply(Request $request, MedicalOrder $order)
    {
        $study = $this->authorizeOrder($order);
        $data = $request->validate(['note' => 'nullable|string|max:255']);
        if ($order->isSuspended() || $order->applied_at) {
            return back()->withErrors(['order' => 'La indicación ya estaba aplicada o está suspendida.']);
        }

        $order->update([
            // Aplicar implica estar enterado; si se brincó el paso, se asienta junto.
            'acknowledged_at' => $order->acknowledged_at ?? now(),
            'acknowledged_by' => $order->acknowledged_by ?? Auth::id(),
            'applied_at' => now(),
            'applied_by' => Auth::id(),
            'application_note' => $data['note'] ?? null,
        ]);
        $this->audit($request, $study, 'MEDICAL_ORDER_APPLY', "Indicación médica #{$order->id} aplicada");

        return back()->with('success', 'Indicación marcada como aplicada.');
    }

    public function suspend(Request $request, MedicalOrder $order)
    {
        $study = $this->authorizeOrder($order);
        $data = $request->validate(['reason' => 'required|string|min:3|max:255']);
        if ($order->isSuspended()) {
            return back()->withErrors(['reason' => 'La indicación ya estaba suspendida.']);
        }

        $order->update(['suspended_at' => now(), 'suspended_by' => Auth::id(), 'suspension_reason' => $data['reason']]);
        $this->audit($request, $study, 'MEDICAL_ORDER_SUSPEND', "Indicación médica #{$order->id} suspendida: {$data['reason']}");

        return back()->with('success', 'Indicación suspendida (sigue en la hoja con su motivo).');
    }

    private function authorizeOrder(MedicalOrder $order): Study
    {
        $study = Study::findOrFail($order->study_id);
        Gate::authorize('view', $study);

        return $study;
    }

    private function audit(Request $request, Study $study, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => $description." — estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
