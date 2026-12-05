<?php

namespace App\Http\Controllers;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\FormDictationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Dictado inteligente genérico disponible en CUALQUIER formulario del sistema. El front manda el
 * audio + el esquema de campos de la sección; la IA reparte el contenido dictado entre esos campos.
 * Devuelve JSON (lo consume el componente SmartDictateButton por fetch). Saldo por 'ai.balance'.
 */
class AiDictationController extends Controller
{
    public function dictateForm(Request $request, FormDictationService $service): JsonResponse
    {
        $data = $request->validate([
            'audio' => ['required', 'file', 'max:25600'], // 25 MB ~ 10 min webm/opus
            'fields' => ['required', 'array', 'min:1'],
            'fields.*.key' => ['required', 'string', 'max:100'],
            'fields.*.label' => ['required', 'string', 'max:200'],
            'fields.*.type' => ['nullable', 'string', 'in:text,textarea,number,date'],
            'fields.*.hint' => ['nullable', 'string', 'max:300'],
            'context' => ['nullable', 'string', 'max:500'],
        ]);

        $audio = $request->file('audio');
        $user = Auth::user();

        try {
            $result = $service->dictateForm(
                audioBinary: (string) file_get_contents($audio->getRealPath()),
                mime: $audio->getMimeType() ?: 'audio/webm',
                fields: $data['fields'],
                context: $data['context'] ?? null,
                userId: $user?->id,
                branchId: $user?->branch_id,
            );
        } catch (AiProviderException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getCode() ?: 502);
        }

        return response()->json($result);
    }
}
