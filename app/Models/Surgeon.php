<?php

namespace App\Models;

use App\Models\Concerns\IsSurgicalStaff;
use App\Models\Concerns\LigaCuentaPorCedula;
use Illuminate\Database\Eloquent\Model;

/** Catálogo de cirujanos (personal quirúrgico). La cuenta ligada sale de la cédula. */
class Surgeon extends Model
{
    use IsSurgicalStaff;
    use LigaCuentaPorCedula;
}
