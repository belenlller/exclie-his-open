<?php

namespace App\Http\Controllers;

use App\Models\FormDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Autoguardado transversal de formularios (healthcare: nunca perder captura).
 * El front (composable useAutosave) hace upsert silencioso del estado del form;
 * al enviar con éxito, lo descarta. Un borrador por (usuario, form_key).
 */
class FormDraftController extends Controller
{
    /** Recuperar el borrador del usuario para un formulario (o null). */
    public function show(string $formKey)
    {
        $draft = FormDraft::where('user_id', Auth::id())
            ->where('form_key', $formKey)
            ->first();

        return response()->json([
            'payload' => $draft?->payload,
            'updated_at' => $draft?->updated_at?->toIso8601String(),
        ]);
    }

    /** Guardar/actualizar el borrador (upsert idempotente). */
    public function store(Request $request, string $formKey)
    {
        $validated = $request->validate([
            'payload' => 'required|array',
        ]);

        FormDraft::updateOrCreate(
            ['user_id' => Auth::id(), 'form_key' => $formKey],
            ['payload' => $validated['payload']],
        );

        return response()->json(['saved' => true]);
    }

    /** Descartar el borrador (tras envío exitoso o por decisión del usuario). */
    public function destroy(string $formKey)
    {
        FormDraft::where('user_id', Auth::id())
            ->where('form_key', $formKey)
            ->delete();

        return response()->json(['deleted' => true]);
    }
}
