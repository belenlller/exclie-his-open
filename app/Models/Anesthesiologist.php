<?php

namespace App\Models;

use App\Models\Concerns\IsSurgicalStaff;
use App\Models\Concerns\LigaCuentaPorCedula;
use Illuminate\Database\Eloquent\Model;

/** Catálogo de anestesiólogos (personal quirúrgico). La cuenta ligada sale de la cédula. */
class Anesthesiologist extends Model
{
    use IsSurgicalStaff;
    use LigaCuentaPorCedula;
}
