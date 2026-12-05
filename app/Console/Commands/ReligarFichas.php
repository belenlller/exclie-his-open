<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Study;
use App\Models\Surgeon;
use App\Models\User;
use App\Support\LigaFichaCuenta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * RELIGA POR CÉDULA LAS FICHAS DE CIRUJANO Y ANESTESIÓLOGO (1-dic-2026).
 *
 * Nació con el recorrido de pruebas del 30-nov: una cirugía programada con un médico no le
 * aparecía a él. Su ficha de cirujano estaba ligada a la cuenta de un administrador (la
 * solicitud de registro llegó con el correo de esa cuenta), así que AgendaQX escribió al
 * administrador como médico responsable. Desde hoy la liga sale de la cédula
 * (`LigaFichaCuenta`); este comando pone al día lo que ya estaba mal:
 *
 *  (a) Fichas cuya cuenta ligada tiene OTRA cédula o ninguna, y fichas sin cuenta: si existe
 *      EXACTAMENTE UNA cuenta activa con la cédula de la ficha, se ligan a ella. Lo que no tiene
 *      correspondencia única (sin cédula, ninguna cuenta, varias) solo se reporta: no se desliga
 *      ni se adivina.
 *  (b) Procedimientos cuya cirugía tiene como CIRUJANO una ficha religada o recién ligada (en
 *      esta corrida, o antes por la regla del modelo: lo dice `audit_log`): su médico
 *      responsable (`studies.radiologist_id`) pasa a la cuenta nueva SOLO si está vacío o es una
 *      cuenta que antes tuvo esa ficha. Si alguien lo asignó a otra cuenta por otra vía, no se
 *      toca.
 *
 * Por omisión es SIMULACRO: imprime el plan (solo ids, ningún nombre) y no escribe. Con
 * `--de-verdad` aplica todo en UNA transacción, con un asiento de `audit_log` por ficha
 * (`STAFF_ACCOUNT_LINK`, lo escribe el modelo) y por procedimiento
 * (`STUDY_RESPONSIBLE_RELINKED`). Idempotente: una segunda corrida no encuentra nada.
 */
class ReligarFichas extends Command
{
    protected $signature = 'his:religar-fichas
        {--de-verdad : Escribe los cambios (sin esta bandera solo imprime el plan)}';

    protected $description = 'Liga por cédula las fichas de cirujano y anestesiólogo a su cuenta y corrige el médico responsable de sus procedimientos';

    private const MOTIVO = 'corrección con his:religar-fichas';

    public function handle(): int
    {
        [$fichas, $reporte, $revisadas] = $this->planFichas();
        $procedimientos = $this->planProcedimientos($fichas);

        $this->imprime($fichas, $reporte, $procedimientos, $revisadas);

        if (! $fichas && ! $procedimientos) {
            $this->info('Nada que cambiar.');

            return self::SUCCESS;
        }
        if (! $this->option('de-verdad')) {
            $this->newLine();
            $this->warn('SIMULACRO: no se escribió nada. Repite con --de-verdad para aplicarlo.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(fn () => LigaFichaCuenta::conMotivo(self::MOTIVO, fn () => $this->aplica($fichas, $procedimientos)));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage().' No se escribió nada.');

            return self::FAILURE;
        }

        $this->info(sprintf('Hecho: %d fichas ligadas y %d procedimientos con médico responsable corregido. Todo quedó en la bitácora.',
            count($fichas), count($procedimientos)));

        return self::SUCCESS;
    }

    /**
     * (a) Qué fichas cambian de cuenta y cuáles solo se reportan.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: int}
     */
    private function planFichas(): array
    {
        $cuentas = LigaFichaCuenta::cuentasActivas();
        // Cédula de TODAS las cuentas (activas o no): para saber si la liga actual cuadra.
        $cedulaDe = User::query()->get(['id', 'professional_id'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => LigaFichaCuenta::normalizar($u->professional_id)]);

        $cambios = [];
        $reporte = [];
        $revisadas = 0;
        foreach (LigaFichaCuenta::CATALOGOS as $clase) {
            foreach ($clase::query()->orderBy('id')->get(['id', 'user_id', 'professional_id']) as $ficha) {
                $revisadas++;
                $actual = $ficha->user_id !== null ? (int) $ficha->user_id : null;
                $clave = LigaFichaCuenta::normalizar($ficha->professional_id);
                if ($actual !== null && $clave !== '' && ($cedulaDe[$actual] ?? '') === $clave) {
                    continue; // la cuenta ligada tiene la cédula de la ficha: está bien
                }

                $r = LigaFichaCuenta::resolver($ficha->professional_id, $cuentas);
                $renglon = ['clase' => $clase, 'id' => (int) $ficha->id, 'anterior' => $actual];
                if ($r['estado'] === LigaFichaCuenta::UNICA) {
                    $cambios[] = $renglon + ['nueva' => $r['user_id']];
                } else {
                    $reporte[] = $renglon + ['estado' => $r['estado'], 'candidatas' => count($r['candidatas'])];
                }
            }
        }

        return [$cambios, $reporte, $revisadas];
    }

    /**
     * (b) Procedimientos cuyo médico responsable cambia.
     *
     * Fichas de cirujano a considerar: las que religa (a) y las que la regla del modelo ya
     * religó antes (asiento `STAFF_ACCOUNT_LINK` cuya cuenta nueva es la que tienen hoy). Cuentas
     * «equivocadas» de una ficha: la que tenía antes de (a) y todas las que tuvo según la
     * bitácora, menos la de hoy.
     *
     * @param  list<array<string, mixed>>  $fichas
     * @return list<array{study_id: int, patient_id: ?int, anterior: ?int, nueva: int, ficha: int}>
     */
    private function planProcedimientos(array $fichas): array
    {
        /** @var array<int, array{nueva: int, equivocadas: array<int, true>}> $porFicha */
        $porFicha = [];
        foreach ($fichas as $f) {
            if ($f['clase'] === Surgeon::class) {
                $porFicha[$f['id']] = ['nueva' => $f['nueva'], 'equivocadas' => $f['anterior'] !== null ? [$f['anterior'] => true] : []];
            }
        }

        $actuales = Surgeon::query()->whereNotNull('user_id')->pluck('user_id', 'id')->map(fn ($v) => (int) $v);
        $asientos = AuditLog::query()
            ->where('action', 'STAFF_ACCOUNT_LINK')
            ->where('model_type', Surgeon::class)
            ->orderBy('id')
            ->get(['model_id', 'old_values', 'new_values']);
        foreach ($asientos->groupBy('model_id') as $fichaId => $filas) {
            $fichaId = (int) $fichaId;
            $hoy = $actuales[$fichaId] ?? null;
            if ($hoy === null || isset($porFicha[$fichaId])) {
                continue;
            }
            $llegoPorLaRegla = $filas->contains(fn ($a) => (int) ($a->new_values['user_id'] ?? 0) === $hoy);
            if (! $llegoPorLaRegla) {
                continue;
            }
            $equivocadas = [];
            foreach ($filas as $a) {
                $antes = $a->old_values['user_id'] ?? null;
                if ($antes !== null && (int) $antes !== $hoy) {
                    $equivocadas[(int) $antes] = true;
                }
            }
            $porFicha[$fichaId] = ['nueva' => $hoy, 'equivocadas' => $equivocadas];
        }

        $plan = [];
        foreach ($porFicha as $fichaId => $p) {
            $equivocadas = array_keys($p['equivocadas']);
            $estudios = Study::query()
                ->whereHas('surgery', fn ($q) => $q->where('surgeon_id', $fichaId))
                ->where(fn ($q) => $q->whereNull('radiologist_id')
                    ->when($equivocadas, fn ($w) => $w->orWhereIn('radiologist_id', $equivocadas)))
                ->orderBy('id')
                ->get(['id', 'patient_id', 'radiologist_id']);
            foreach ($estudios as $s) {
                $plan[] = [
                    'study_id' => (int) $s->id,
                    'patient_id' => $s->patient_id !== null ? (int) $s->patient_id : null,
                    'anterior' => $s->radiologist_id !== null ? (int) $s->radiologist_id : null,
                    'nueva' => $p['nueva'],
                    'ficha' => $fichaId,
                ];
            }
        }

        return $plan;
    }

    /** El plan, sin nombres de personas: fichas, cuentas y procedimientos por id. */
    private function imprime(array $fichas, array $reporte, array $procedimientos, int $revisadas): void
    {
        $cuenta = fn (?int $id) => $id ? "cuenta #{$id}" : 'sin cuenta';
        $ficha = fn (array $f) => ($f['clase'] === Surgeon::class ? 'cirujano' : 'anestesiólogo')." #{$f['id']}";
        $porFicha = collect($procedimientos)->groupBy('ficha');

        $this->line("Fichas de cirujano y anestesiólogo revisadas: {$revisadas}.");
        $this->newLine();
        $this->line('(a) Fichas que se ligan a la única cuenta activa con su cédula: '.count($fichas));
        foreach ($fichas as $f) {
            $n = $f['clase'] === Surgeon::class ? $porFicha->get($f['id'], collect())->count() : 0;
            $this->line("  · {$ficha($f)}: {$cuenta($f['anterior'])} → cuenta #{$f['nueva']}"
                .($f['clase'] === Surgeon::class ? " · {$n} procedimiento(s) cambian de médico responsable" : ''));
        }

        $this->newLine();
        $this->line('Sin correspondencia única (solo se reporta; no se desliga ni se toca): '.count($reporte));
        foreach (collect($reporte)->groupBy(fn ($r) => $r['estado'].'|'.($r['anterior'] !== null ? 'ligada' : 'libre')) as $grupo) {
            $r = $grupo->first();
            $motivo = LigaFichaCuenta::explica($r['estado'], $r['candidatas']);
            $estado = $r['anterior'] !== null ? 'ligada a una cuenta que no tiene la cédula de la ficha' : 'sin cuenta';
            $this->line("  · {$estado}; {$motivo}: ".$grupo->map(fn ($x) => $ficha($x)
                .($x['anterior'] !== null ? " ({$cuenta($x['anterior'])})" : ''))->join(', '));
        }

        $this->newLine();
        $this->line('(b) Procedimientos cuyo médico responsable cambia: '.count($procedimientos));
        foreach ($procedimientos as $p) {
            $this->line("  · procedimiento #{$p['study_id']}: {$cuenta($p['anterior'])} → cuenta #{$p['nueva']} (cirujano #{$p['ficha']})");
        }
    }

    /** Escribe el plan. Si algo cambió desde que se calculó, se detiene y la transacción se deshace. */
    private function aplica(array $fichas, array $procedimientos): void
    {
        foreach ($fichas as $f) {
            $modelo = $f['clase']::query()->lockForUpdate()->find($f['id']);
            $actual = $modelo?->user_id !== null ? (int) $modelo->user_id : null;
            if (! $modelo || $actual !== $f['anterior']) {
                throw new \RuntimeException("La ficha #{$f['id']} cambió mientras corría el comando.");
            }
            $modelo->user_id = $f['nueva'];
            $modelo->save(); // el modelo vuelve a aplicar la regla y deja el asiento STAFF_ACCOUNT_LINK
            if ((int) $modelo->user_id !== $f['nueva']) {
                throw new \RuntimeException("La ficha #{$f['id']} no quedó en la cuenta #{$f['nueva']}.");
            }
        }

        foreach ($procedimientos as $p) {
            $hechos = Study::query()->whereKey($p['study_id'])
                ->where(fn ($q) => $p['anterior'] === null
                    ? $q->whereNull('radiologist_id')
                    : $q->where('radiologist_id', $p['anterior']))
                ->update(['radiologist_id' => $p['nueva']]);
            if ($hechos !== 1) {
                throw new \RuntimeException("El procedimiento #{$p['study_id']} cambió de médico responsable mientras corría el comando.");
            }
            $antes = $p['anterior'] ? "cuenta #{$p['anterior']}" : 'sin médico responsable';
            AuditLog::create([
                'action' => 'STUDY_RESPONSIBLE_RELINKED',
                'patient_id' => $p['patient_id'],
                'study_id' => $p['study_id'],
                'model_type' => Study::class,
                'model_id' => $p['study_id'],
                'description' => "Procedimiento #{$p['study_id']}: médico responsable {$antes} → cuenta #{$p['nueva']}, "
                    ."porque su cirujano (ficha #{$p['ficha']}) quedó ligado por cédula a esa cuenta · ".self::MOTIVO.'.',
                'old_values' => ['radiologist_id' => $p['anterior']],
                'new_values' => ['radiologist_id' => $p['nueva'], 'surgeon_id' => $p['ficha']],
            ]);
        }
    }
}
