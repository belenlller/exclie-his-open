<?php

namespace Database\Seeders;

use App\Models\Emisor;
use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * IDENTIDAD DE LA INSTALACIÓN — las DOS del mismo negocio, sembradas como DATO.
 *
 *  · COMERCIAL (`Setting::company_*`): la que va en los membretes de todos los impresos.
 *  · FISCAL (`Emisor` madre): la que ve el SAT en el CFDI, tomada de la Constancia de
 *    Situación Fiscal.
 *
 * Pueden ser el MISMO contribuyente con DOS domicilios y DOS nombres distintos, y por eso
 * viven en dos lugares: la marca comercial no es la razón social, y el domicilio donde se
 * atiende no tiene por qué ser el domicilio fiscal declarado ante el SAT.
 *
 * DATOS DE DEMOSTRACIÓN. Todo lo de abajo es ficticio y se nota a propósito: «Clínica de
 * Demostración», calles y colonias de ejemplo, teléfono 555 000 0000 y el RFC de pruebas que
 * publica el SAT (EKU9003173C9). Cada instalación captura los suyos en Configuración → Datos
 * de la empresa y en Config. Facturación; este seeder nunca los pisa.
 *
 * 🔴 POR QUÉ ES UN SEEDER Y NO CÓDIGO. La marca de cada instalación entra por datos y sale
 * por datos: ningún impreso lleva un nombre escrito en el código.
 *
 * IDEMPOTENTE POR LÍNEA. Cada ajuste se escribe SOLO si está vacío, y cada columna del
 * emisor SOLO si está vacía o si todavía trae el valor de relleno de la migración.
 * Re-ejecutarlo nunca pisa lo que la clínica haya corregido a mano en Configuración.
 *
 * ⚠️ EL CSD NO SE INVENTA. `.cer`/`.key` y su contraseña no están aquí ni en ningún commit:
 * se suben en Config. Facturación cuando el contador los entregue.
 */
class ClinicIdentitySeeder extends Seeder
{
    /** Nombre comercial de demostración (también lo usa la migración que siembra el emisor). */
    public const NOMBRE_DEMO = 'Clínica de Demostración';

    /**
     * Valores del emisor que este seeder PUEDE reemplazar: los de relleno que deja la migración
     * `2026_07_01_000000_seed_demo_emisor` (domicilio comercial puesto en el registro FISCAL).
     * Cualquier otro valor lo capturó alguien y no se toca.
     */
    private const PLACEHOLDERS = [
        'Av. Ficticia', '100', 'Centro', '00000', '555 000 0000', 'contacto@clinica-demo.test',
    ];

    public function run(): void
    {
        $this->seedComercial();
        $this->seedFiscal();
    }

    /** Membrete de TODOS los impresos (Configuración → Datos de la empresa). */
    private function seedComercial(): void
    {
        $this->setIfBlank('company_name', self::NOMBRE_DEMO);
        $this->setIfBlank('company_address_ref', 'Plaza Ejemplo');
        $this->setIfBlank('company_street', 'Av. Ficticia #100, local 1');
        $this->setIfBlank('company_colonia', 'Centro');
        $this->setIfBlank('company_zip', '00000');
        $this->setIfBlank('company_city', 'Ciudad Ejemplo');
        $this->setIfBlank('company_state', 'Estado Ejemplo');
        $this->setIfBlank('company_phone', '555 000 0000');
        // Licencia sanitaria del establecimiento: va al pie de TODO impreso clínico. Es dato
        // del establecimiento (identidad comercial), no del contribuyente.
        $this->setIfBlank('company_license', 'LICENCIA-DEMO-0000');
        // Correo de salida de facturación. Configurable, no quemado: lo lee
        // `InvoiceController` al reenviar un CFDI.
        $this->setIfBlank('billing_from_email', 'facturacion@clinica-demo.test');
        // Correo de salida de almacén (órdenes de compra al proveedor). La CLAVE es la del
        // módulo de compras (`correo_almacen`, que ya tiene su propia pantalla en
        // Inventarios): aquí solo se SIEMBRA el valor, no se inventa una segunda clave.
        $this->setIfBlank('correo_almacen', 'almacen@clinica-demo.test');
        // RFC en Configuración: es el MISMO del emisor fiscal; se copia para que la
        // pantalla de empresa lo muestre sin depender de la de facturación.
        $this->setIfBlank('company_rfc', 'EKU9003173C9');
    }

    /**
     * Emisor MADRE = la persona moral que timbra. Datos de demostración; cada instalación
     * los sustituye por los de su Constancia de Situación Fiscal. Sin CSD: eso llega aparte.
     */
    private function seedFiscal(): void
    {
        $csf = [
            'name' => 'Clínica de Demostración, S.A. de C.V.',
            'rfc' => 'EKU9003173C9',
            'razon_social' => 'CLINICA DE DEMOSTRACION',
            'regimen_fiscal' => '601',   // General de Ley Personas Morales
            'calle' => 'Calle Fiscal de Ejemplo',
            'num_ext' => '200',
            'colonia' => 'Colonia Fiscal',
            'municipio' => 'Ciudad Ejemplo',
            'estado' => 'Estado Ejemplo',
            'codigo_postal' => '00001',
            'pais' => 'MEX',
            'email' => 'facturacion@clinica-demo.test',
            'telefono' => '555 000 0000',
        ];

        // El emisor madre ya existe en toda instalación (lo crea la migración del emisor de
        // demostración). Se busca primero por RFC y si no, la raíz más antigua.
        $emisor = Emisor::query()->where('rfc', $csf['rfc'])->first()
            ?: Emisor::query()->roots()->orderBy('id')->first();

        if (! $emisor) {
            Emisor::create($csf + [
                'default_sat_product_key' => '85121800',  // Servicios de diagnóstico/salud
                'default_sat_unit_key' => 'E48',          // Unidad de servicio
                'default_cfdi_use' => 'G03',              // Gastos en general
                'series' => 'DEMO',
                'active' => true,
            ]);

            return;
        }

        // Idempotente por COLUMNA: solo se llena lo vacío o lo que aún es el valor de relleno.
        $updates = [];
        foreach ($csf as $column => $value) {
            $current = trim((string) ($emisor->{$column} ?? ''));
            if ($current === '' || in_array($current, self::PLACEHOLDERS, true)) {
                $updates[$column] = $value;
            }
        }

        // El nombre del emisor es el de la persona MORAL, no el de la marca comercial. Solo se
        // reemplaza mientras siga siendo el rótulo comercial que dejó la migración.
        if (trim((string) $emisor->name) === self::NOMBRE_DEMO) {
            $updates['name'] = $csf['name'];
        }

        if ($updates) {
            $emisor->update($updates);
        }
    }

    /** Escribe el ajuste solo si hoy está vacío (idempotencia línea a línea). */
    private function setIfBlank(string $key, string $value): void
    {
        if (trim((string) Setting::get($key, '')) === '') {
            Setting::set($key, $value);
        }
    }
}
