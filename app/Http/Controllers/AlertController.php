<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\AlertRead;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Motor de alertas: alertas manuales entre usuarios (a un usuario, a un rol o a
 * todos) y automáticas del sistema (ClinicalAlertService: laboratorio anormal, Aldrete
 * bajo al egreso, ASA alto), con registro de lectura por usuario. La campana de la
 * topbar consume index() como JSON.
 */
class AlertController extends Controller
{
    /** Alertas del usuario autenticado (últimas 50) + catálogos para crear nuevas. */
    public function index(Request $request)
    {
        $user = Auth::user();

        $readIds = AlertRead::where('user_id', $user->id)->pluck('alert_id');
        $alerts = Alert::forUser($user)->with(['creator:id,name', 'study', 'patient'])
            ->orderByDesc('created_at')->limit(50)->get()
            // Una alerta ligada a un procedimiento se muestra solo si quien lee TODAVÍA lo alcanza
            // (StudyPolicy): cambiar de unidad o de asignación también apaga sus alertas (§B-8).
            ->filter(fn ($a) => ! $a->study_id || ($a->study && Gate::forUser($user)->allows('view', $a->study)))
            ->values()
            ->map(fn ($a) => [
                'id' => $a->id,
                'title' => $a->title,
                'message' => $a->message,
                'severity' => $a->severity,
                'kind' => $a->kind,
                'creator' => $a->creator?->name,
                // El nombre se pinta al leer: no viaja guardado en el texto de la alerta.
                'patient' => $a->study_id ? $a->patient?->full_name : null,
                'url' => $a->study_id && $a->patient_id
                    ? "/interpretations?patient_id={$a->patient_id}&abrir={$a->study_id}" : null,
                'created_at' => $a->created_at->toIso8601String(),
                'read' => $readIds->contains($a->id),
            ]);

        return response()->json([
            'alerts' => $alerts,
            'unread' => $alerts->where('read', false)->count(),
            'users' => User::where('active', true)->orderBy('name')->get(['id', 'name']),
            'roles' => collect(UserRole::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label()])->values(),
            'severities' => Alert::SEVERITIES,
        ]);
    }

    /** Crear alerta manual (a un usuario, a un rol o a todos). */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'message' => 'nullable|string|max:2000',
            'severity' => 'required|in:' . implode(',', array_keys(Alert::SEVERITIES)),
            'target_user_id' => 'nullable|exists:users,id',
            'target_role' => 'nullable|integer',
            'expires_at' => 'nullable|date',
        ]);

        $alert = Alert::create([
            ...$validated,
            'created_by' => Auth::id(),
            'kind' => 'manual',
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'ALERT_CREATE',
            'description' => "Alerta '{$alert->title}' ({$alert->severity}) creada",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json(['ok' => true]);
    }

    /** Marcar una alerta (o todas) como leídas por el usuario actual. */
    public function markRead(Request $request)
    {
        $validated = $request->validate(['alert_id' => 'nullable|exists:alerts,id']);
        $user = Auth::user();

        $ids = $validated['alert_id'] ?? null
            ? [(int) $validated['alert_id']]
            : Alert::forUser($user)->pluck('id')->all();

        foreach ($ids as $id) {
            AlertRead::firstOrCreate(['alert_id' => $id, 'user_id' => $user->id], ['read_at' => Carbon::now()]);
        }

        return response()->json(['ok' => true]);
    }
}
