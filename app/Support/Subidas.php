<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Una sola fuente de verdad para el tamaño de los documentos que se suben (config/subidas.php):
 * el tope de la regla `max:`, el texto de los avisos, las cuotas de las puertas públicas y el
 * piso de disco libre.
 */
final class Subidas
{
    /**
     * Lo único que se MUESTRA en el navegador (`inline`). Todo lo demás se descarga.
     *
     * Revisión de seguridad del 23-nov-2026: los archivos se servían en línea con el tipo que
     * DECLARÓ el navegador al subirlos (`getClientMimeType()`). Quien sube puede declarar
     * `text/html` sobre un PDF válido y, con `nosniff`, el navegador del personal lo pinta como
     * página dentro del HIS. El portal del paciente y su pre-registro reciben archivos de
     * cualquiera en internet.
     */
    private const EN_LINEA = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];

    /**
     * Tipo para mostrar en línea un archivo YA guardado, o null si no se debe mostrar.
     *
     * Sale de la extensión del nombre en disco, que `store()` pone a partir del CONTENIDO del
     * archivo (finfo), no de lo que dijo el navegador ni del nombre original.
     */
    public static function tipoEnLinea(string $rutaEnDisco): ?string
    {
        return self::EN_LINEA[strtolower(pathinfo($rutaEnDisco, PATHINFO_EXTENSION))] ?? null;
    }

    public static function maxMb(): int
    {
        return max(1, (int) config('subidas.max_mb', 1024));
    }

    /** Para la regla `max:` de Laravel, que en archivos cuenta kilobytes. */
    public static function maxKb(): int
    {
        return self::maxMb() * 1024;
    }

    /** «1 GB», «500 MB»: para los avisos y para la pantalla. */
    public static function maxTexto(): string
    {
        $mb = self::maxMb();

        return ($mb >= 1024 && $mb % 1024 === 0) ? ($mb / 1024).' GB' : $mb.' MB';
    }

    /** Mensajes de `file.required` y `file.max` con el tope real. */
    public static function mensajes(string $campo = 'file', string $consejo = 'Reduce la resolución del escaneo o divídelo.'): array
    {
        return [
            "{$campo}.required" => 'No llegó ningún archivo. Si pesa más de '.self::maxTexto().', el navegador o el servidor lo descartan.',
            "{$campo}.uploaded" => 'El archivo no terminó de subir. Si pesa más de '.self::maxTexto().', no se puede recibir; si no, vuelve a intentarlo.',
            "{$campo}.max" => 'El archivo pesa más de '.self::maxTexto().'. '.$consejo,
        ];
    }

    /**
     * ¿Se puede guardar este archivo? Devuelve el motivo del rechazo, o null si cabe.
     *
     * @param  string|null  $ip  IP de quien sube por una puerta pública; null en pantallas internas.
     * @param  int|null  $bytesPrevios  Lo que ya junta esa solicitud o pre-registro; null si no aplica.
     */
    public static function rechazo(UploadedFile $archivo, ?string $ip = null, ?int $bytesPrevios = null): ?string
    {
        $bytes = (int) $archivo->getSize();

        if ($motivo = self::sinEspacio($bytes)) {
            return $motivo;
        }

        if ($bytesPrevios !== null) {
            $tope = max(1, (int) config('subidas.mb_por_solicitud', 4096)) * 1024 * 1024;
            if ($bytesPrevios + $bytes > $tope) {
                Log::warning('Subida rechazada: cuota de la solicitud', ['ip' => $ip, 'previos_mb' => intdiv($bytesPrevios, 1048576), 'archivo_mb' => intdiv($bytes, 1048576)]);

                return 'Esta solicitud ya junta '.self::mb($bytesPrevios).' de archivos y el máximo es '.self::mb($tope).'. Reduce los escaneos o lleva el resto a la clínica.';
            }
        }

        if ($ip !== null) {
            $tope = max(1, (int) config('subidas.mb_por_ip_hora', 4096));
            $llevaMb = (int) RateLimiter::attempts(self::claveIp($ip));
            if ($llevaMb + self::mbRedondeado($bytes) > $tope) {
                Log::warning('Subida rechazada: cuota por IP', ['ip' => $ip, 'lleva_mb' => $llevaMb, 'archivo_mb' => intdiv($bytes, 1048576)]);

                return 'Se alcanzó el máximo de archivos que se pueden subir desde esta conexión en una hora. Intenta más tarde.';
            }
        }

        return null;
    }

    /**
     * Para las pantallas internas (con sesión del personal): revisa el piso de disco, guarda en el
     * disco de adjuntos y, si algo falla, lo dice como error del campo. El disco local no lanza
     * excepción al fallar (throw=false): sin esta revisión la fila quedaría con la ruta vacía.
     */
    public static function guardar(UploadedFile $archivo, string $carpeta, string $campo = 'file'): string
    {
        if ($motivo = self::rechazo($archivo)) {
            throw ValidationException::withMessages([$campo => $motivo]);
        }

        $disco = (string) config('filesystems.uploads_disk', 'local');
        $ruta = $archivo->store($carpeta, $disco);
        if (! $ruta) {
            Log::error('No se pudo guardar un archivo subido', ['disco' => $disco, 'carpeta' => $carpeta]);
            throw ValidationException::withMessages([$campo => 'No se pudo guardar el archivo en el servidor. Intenta de nuevo; si sigue, avisa a sistemas.']);
        }

        return $ruta;
    }

    /** Anota lo que subió esa IP, DESPUÉS de guardar (lo rechazado no cuenta). */
    public static function anotar(?string $ip, UploadedFile $archivo): void
    {
        if ($ip === null) {
            return;
        }
        RateLimiter::increment(self::claveIp($ip), 3600, self::mbRedondeado((int) $archivo->getSize()));
    }

    /** Solo se puede medir en un disco local; en GCS el espacio no es nuestro problema. */
    private static function sinEspacio(int $bytes): ?string
    {
        $nombre = (string) config('filesystems.uploads_disk', 'local');
        if (config("filesystems.disks.{$nombre}.driver") !== 'local') {
            return null;
        }

        try {
            $raiz = Storage::disk($nombre)->path('');
            $libre = @disk_free_space(is_dir($raiz) ? $raiz : dirname($raiz));
        } catch (\Throwable) {
            return null;
        }
        if ($libre === false) {
            return null;
        }

        $piso = max(0, (int) config('subidas.min_libre_gb', 50)) * 1024 ** 3;
        if ($libre - $bytes < $piso) {
            Log::critical('Disco de adjuntos casi lleno: se rechazó una subida', [
                'libre_gb' => round($libre / 1024 ** 3, 1),
                'piso_gb' => (int) config('subidas.min_libre_gb', 50),
                'archivo_mb' => intdiv($bytes, 1048576),
            ]);

            return 'El servidor no tiene espacio para recibir este archivo en este momento. Avisa a la clínica e intenta más tarde.';
        }

        return null;
    }

    private static function claveIp(string $ip): string
    {
        return 'subidas-mb:'.$ip;
    }

    /** Al menos 1 MB por archivo, para que mil archivos diminutos también cuenten. */
    private static function mbRedondeado(int $bytes): int
    {
        return max(1, (int) ceil($bytes / 1048576));
    }

    private static function mb(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1).' GB' : (int) ceil($bytes / 1048576).' MB';
    }
}
