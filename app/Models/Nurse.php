<?php

namespace App\Models;

use App\Models\Concerns\IsSurgicalStaff;
use Illuminate\Database\Eloquent\Model;

/** Catálogo de enfermeras/os (personal quirúrgico: instrumentista / circulante). */
class Nurse extends Model
{
    use IsSurgicalStaff;

    /**
     * Datos de contacto y credencial que llegan del registro público (26-oct). CURP y RFC NO:
     * se quedan en la solicitud, detrás de la vista de datos sensibles. El resto del fillable
     * lo agrega `IsSurgicalStaff`.
     */
    protected $fillable = [
        'email', 'phone', 'birth_date', 'address', 'university', 'cedula_estatal', 'credential_request_id',
    ];

    protected $casts = ['birth_date' => 'date'];
}
