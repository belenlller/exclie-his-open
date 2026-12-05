<?php

namespace App\Policies;

use App\Models\Study;
use App\Models\User;

/**
 * Autorización A NIVEL DE OBJETO para el procedimiento troncal (cierre de auditoría IDOR:
 * impresos/PDF/informes eran accesibles por ID con solo un gate de rol). Espeja el scoping
 * que ya aplican las bandejas (worklist/procedimientos):
 *
 *  - Sucursal: sin el permiso "ver todas las unidades", el usuario solo alcanza estudios
 *    de SU unidad (User::scopedBranch endurece igual: sin unidad asignada → sin alcance).
 *    Este candado va PRIMERO y no lo abre ser del equipo quirúrgico.
 *  - Médico asignado: un médico sin "ver-todos-estudios" solo alcanza los procedimientos
 *    donde está asignado — médico responsable (radiologist_id) o equipo quirúrgico con su
 *    cuenta ligada —, con la MISMA definición que su bandeja (`Study::scopeAssignedTo`).
 */
class StudyPolicy
{
    public function view(User $user, Study $study): bool
    {
        // Candado por unidad (mismo criterio que User::scopedBranch()).
        if (! $user->seesAllBranches() && $study->branch_id !== ($user->branch_id ?? -1)) {
            return false;
        }

        // Candado "solo mis asignados" de los médicos (paridad con la bandeja de Procedimientos).
        if ($user->limitedToAssignedStudies()) {
            return $study->isAssignedTo($user);
        }

        return true;
    }
}
