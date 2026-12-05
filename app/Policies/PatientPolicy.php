<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;

/**
 * Autorización A NIVEL DE OBJETO para el expediente del paciente (cierre de auditoría IDOR).
 *
 *  - Roles con la pantalla Pacientes (recepción/admin/quirúrgicos/técnico) acceden al
 *    expediente: son quienes lo operan. (Los pacientes no tienen unidad en el esquema
 *    actual; si se agrega, este es el punto único donde encajar ese candado.)
 *  - Médicos sin esa pantalla: solo pacientes donde tienen un procedimiento asignado
 *    —como responsable o en el equipo quirúrgico— (o todos, si tienen "ver-todos-estudios",
 *    como los docentes).
 *  - Cualquier otro rol autenticado (p. ej. DEPENDENCIA, que sí pasa el gate de lectura
 *    ver-interpretaciones) queda FUERA del expediente.
 */
class PatientPolicy
{
    public function view(User $user, Patient $patient): bool
    {
        if ($user->can('ver-pacientes')) {
            return true;
        }

        if ($user->can('ver-interpretaciones') && $user->role !== \App\Enums\UserRole::DEPENDENCIA) {
            // «Asignado» = médico responsable o equipo quirúrgico ligado a su cuenta; la misma
            // definición que la bandeja y StudyPolicy (`Study::scopeAssignedTo`).
            return $user->seesAllStudies()
                || $patient->studies()->assignedTo($user)->exists();
        }

        return false;
    }

    /**
     * ESCRITURA en el expediente (revisión 28-nov-2026). Para quien está limitado a «solo mis
     * asignados» (`User::limitedToAssignedStudies`), abrir el expediente no basta: además debe
     * tener un procedimiento de ESTE paciente que su bandeja de Procedimientos le muestre —de su
     * unidad y asignado a él con la definición de `Study::scopeAssignedTo`—, que es lo mismo que
     * un procedimiento que `StudyPolicy::view` le deja abrir.
     *
     * Por qué hace falta: el perfil «Médico especialista» trae la pantalla Pacientes, así que
     * `view()` le contesta que sí con cualquier paciente y los candados de escritura que solo
     * preguntaban `view` no detenían a nadie. La LECTURA se queda como está (si el médico
     * conserva la pantalla Pacientes es decisión pendiente); lo que cambia es que ya
     * no escribe ni sella en el expediente de un paciente que no atiende.
     *
     * Quien no está limitado (administración, admisión, enfermería, docentes, «Ver todos los
     * procedimientos») escribe con la misma regla con la que abre.
     */
    public function write(User $user, Patient $patient): bool
    {
        if (! $this->view($user, $patient)) {
            return false;
        }

        if (! $user->limitedToAssignedStudies()) {
            return true;
        }

        $studies = $patient->studies();
        $branchId = $user->scopedBranch();
        if ($branchId !== null) {
            $studies->where($studies->getModel()->qualifyColumn('branch_id'), $branchId);
        }

        return $studies->assignedTo($user)->exists();
    }
}
