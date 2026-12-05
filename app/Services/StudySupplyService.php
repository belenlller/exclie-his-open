<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Material;
use App\Models\Study;
use App\Models\StudySupplyAddition;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INSUMOS ADICIONALES de recuperación y piso (pedido de la clínica, 31-oct/03-nov-2026).
 *
 * Registrar un adicional son TRES cosas que van juntas o no van: el renglón con su área y quién lo
 * indicó, la salida del almacén de la unidad (lotes FEFO, libro de control si aplica) y el cargo en
 * la cuenta del procedimiento. Anularlo devuelve la existencia y anula el cargo, con motivo. Nada
 * se borra ni se edita. Si la cuenta ya se cobró, no se registra (avisa: hay que cobrar aparte).
 */
class StudySupplyService
{
    public function __construct(
        private readonly MaterialConsumptionService $consumo,
        private readonly StudyAccountService $cuenta,
    ) {}

    /**
     * @throws \App\Exceptions\InsufficientStockException si no alcanza la existencia
     * @throws ValidationException si la cuenta ya se cobró
     */
    public function registrar(Study $study, Material $material, float $cantidad, string $area, ?string $indico, ?string $nota, ?int $userId): StudySupplyAddition
    {
        $study->unsetRelation('payments');
        $this->cuenta->assertEditable($study, false);

        $adicional = DB::transaction(function () use ($study, $material, $cantidad, $area, $indico, $nota, $userId) {
            $this->consumo->consumirAdicional($study, (int) $material->id, $cantidad, $this->notaDe($study, $area));

            $a = StudySupplyAddition::create([
                'study_id' => $study->id,
                'material_id' => $material->id,
                'area' => $area,
                'quantity' => round($cantidad, 2),
                'ordered_by' => $indico !== null && trim($indico) !== '' ? mb_substr(trim($indico), 0, 150) : null,
                'notes' => $nota !== null && trim($nota) !== '' ? mb_substr(trim($nota), 0, 255) : null,
                'recorded_by' => $userId,
                'recorded_at' => now(),
            ]);
            $cargo = $this->cuenta->cargarAdicional($study, $a, $userId);
            if ($cargo) {
                $a->forceFill(['study_charge_id' => $cargo->id])->save();
            }

            return $a;
        });

        $this->bitacora($study, 'STUDY_SUPPLY_ADDED', sprintf(
            'Adicional en %s, estudio #%d: %s ×%s%s',
            StudySupplyAddition::areaLabel($area), $study->id, $material->name, (float) $cantidad,
            $adicional->ordered_by ? " (indicó: {$adicional->ordered_by})" : ''
        ), null, $adicional->only(['id', 'material_id', 'area', 'quantity', 'ordered_by', 'study_charge_id']), $userId);

        return $adicional;
    }

    public function anular(StudySupplyAddition $adicional, string $motivo, ?int $userId): void
    {
        if ($adicional->voided_at !== null) {
            return;
        }
        $study = $adicional->study;
        $study->unsetRelation('payments');
        $this->cuenta->assertEditable($study, false);

        DB::transaction(function () use ($adicional, $study, $motivo, $userId) {
            $this->consumo->devolverAdicional($study, (int) $adicional->material_id, (float) $adicional->quantity,
                $this->notaDe($study, $adicional->area).' (anulado)');
            if ($adicional->charge) {
                $this->cuenta->anularCargoDeAdicional($adicional->charge, 'Adicional anulado: '.$motivo, $userId);
            }
            $adicional->forceFill(['voided_at' => now(), 'voided_by' => $userId, 'void_reason' => mb_substr($motivo, 0, 255)])->save();
        });

        $this->bitacora($study, 'STUDY_SUPPLY_VOIDED', "Adicional anulado en el estudio #{$study->id}: "
            .($adicional->material?->name ?? "material #{$adicional->material_id}").' ×'.(float) $adicional->quantity." — {$motivo}",
            $adicional->only(['id', 'material_id', 'area', 'quantity']), null, $userId);
    }

    /** Nota del movimiento de almacén: distinta de la del quirófano (la reparación no la confunde). */
    private function notaDe(Study $study, string $area): string
    {
        return "Consumo en procedimiento #{$study->id} · adicional en ".StudySupplyAddition::areaLabel($area);
    }

    private function bitacora(Study $study, string $action, string $description, ?array $old, ?array $new, ?int $userId): void
    {
        AuditLog::create([
            'user_id' => $userId,
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => StudySupplyAddition::class,
            'description' => mb_substr($description, 0, 2000),
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }
}
