<?php

namespace App\Console\Commands;

use App\Domain\Compliance\Sinba\SinbaDgisCatalogs;
use Illuminate\Console\Command;

/**
 * Regenera `resources/data/sinba/catalogos_dgis.php` desde los xlsx oficiales de la DGIS que viven como
 * evidencia en `docs/compliance/catalogos-dgis/` (corte 3). Antes de leer, comprueba que el
 * sha256 de cada xlsx sea el registrado en `SinbaDgisCatalogs::SOURCES`: si la DGIS publica una versión
 * nueva, se descarga, se actualizan README + SOURCES a mano y se vuelve a correr este comando.
 *
 * `--check` no escribe: falla si el archivo generado no coincide con lo que producen los xlsx.
 */
class SinbaCatalogosDgis extends Command
{
    protected $signature = 'sinba:catalogos-dgis {--check : Solo comprobar que el dato generado coincide con los xlsx}';

    protected $description = 'Genera el dato de ESTADO CONYUGAL, ENTIDAD y MUNICIPIO (SINBA B002) desde los xlsx oficiales de la DGIS';

    public function handle(): int
    {
        $dir = base_path(SinbaDgisCatalogs::EVIDENCE_DIR);

        foreach (SinbaDgisCatalogs::SOURCES as $src) {
            $path = $dir.'/'.$src['file'];
            $hash = is_file($path) ? hash_file('sha256', $path) : null;
            if ($hash !== $src['sha256']) {
                $this->error("{$src['file']}: sha256 ".($hash ?? 'archivo ausente')." ≠ {$src['sha256']} registrado.");

                return self::FAILURE;
            }
        }

        $data = SinbaDgisCatalogs::build($dir);
        $php = SinbaDgisCatalogs::export($data);
        $target = base_path(SinbaDgisCatalogs::DATA_FILE);

        if ($this->option('check')) {
            if (! is_file($target) || file_get_contents($target) !== $php) {
                $this->error(SinbaDgisCatalogs::DATA_FILE.' no coincide con los xlsx; corre `php artisan sinba:catalogos-dgis`.');

                return self::FAILURE;
            }
            $this->info(SinbaDgisCatalogs::DATA_FILE.' coincide con los xlsx oficiales.');

            return self::SUCCESS;
        }

        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0755, true);
        }
        file_put_contents($target, $php);

        $this->info(sprintf(
            'Escrito %s: %d estados conyugales, %d entidades, %d municipios.',
            SinbaDgisCatalogs::DATA_FILE,
            count($data['estado_conyugal']),
            count($data['entidades']),
            array_sum(array_map('count', $data['municipios'])),
        ));

        return self::SUCCESS;
    }
}
