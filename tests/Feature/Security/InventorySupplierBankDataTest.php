<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ViewAccess;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Datos bancarios de proveedores en Inventarios (revisión 2026-11-25 y
 * comprobada aquí).
 *
 * `/proveedores` omite los campos bancarios a quien no pasa `gestionar-proveedores`
 * (`SupplierController`), pero la pestaña de proveedores de `/inventory` recibía la fila entera
 * del modelo. El perfil «Jefa de enfermería» abre Inventarios (`menu.inventarios|ver`) y solo
 * ve proveedores (`menu.proveedores|ver`): le llegaban banco, titular, cuenta y CLABE. Ahora
 * viajan solo los campos que la pestaña pinta y edita.
 *
 * Los «datos bancarios» de la prueba son marcadores de texto, no números de cuenta.
 */
class InventorySupplierBankDataTest extends TestCase
{
    use RefreshDatabase;

    private const MARCADORES = [
        'bank_name' => 'BANCO-FICTICIO',
        'bank_account_holder' => 'TITULAR-FICTICIO',
        'bank_account' => 'CUENTA-FICTICIA',
        'bank_clabe' => 'CLABE-FICTICIA',
        'bank_reference' => 'REFERENCIA-FICTICIA',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->seed(AccessProfileSeeder::class);
        ViewAccess::flush();
        Setting::set('inventario_avanzado_enabled', true);
    }

    private function cuenta(UserRole $role, string $perfil): User
    {
        return User::forceCreate([
            'name' => 'Cuenta ficticia '.$perfil,
            'email' => "inv-{$perfil}@test.local",
            'password' => bcrypt('x'),
            'role' => $role,
            'branch_id' => Branch::firstOrCreate(['name' => 'Unidad ficticia'])->id,
            'access_profile_id' => AccessProfile::where('slug', $perfil)->firstOrFail()->id,
            'active' => true,
        ]);
    }

    private function proveedoresDeInventarios(User $u): array
    {
        return $this->actingAs($u)->get('/inventory')->assertOk()->viewData('page')['props']['suppliers'];
    }

    public function test_inventarios_no_manda_los_datos_bancarios_a_quien_no_gestiona_proveedores(): void
    {
        Supplier::create(['name' => 'Proveedor ficticio', 'phone' => '6140000000', 'active' => true] + self::MARCADORES);
        $jefa = $this->cuenta(UserRole::ENFERMERIA, 'jefa-enfermeria');
        $this->assertTrue($jefa->can('gestionar-inventario'), 'la jefa abre Inventarios');
        $this->assertFalse($jefa->can('gestionar-proveedores'), 'la jefa no gestiona proveedores');

        $proveedores = $this->proveedoresDeInventarios($jefa);

        $this->assertCount(1, $proveedores);
        $this->assertSame('Proveedor ficticio', $proveedores[0]['name']);
        $this->assertSame('6140000000', $proveedores[0]['phone']);
        foreach (array_keys(self::MARCADORES) as $campo) {
            $this->assertArrayNotHasKey($campo, $proveedores[0], "Inventarios manda {$campo}");
        }
        $json = json_encode($proveedores);
        foreach (self::MARCADORES as $valor) {
            $this->assertStringNotContainsString($valor, $json);
        }
    }

    public function test_la_pestana_conserva_lo_que_pinta_y_edita(): void
    {
        Supplier::create([
            'name' => 'Proveedor ficticio', 'contact_name' => 'Contacto ficticio', 'phone' => '6140000000',
            'email' => 'proveedor@ejemplo.test', 'rfc' => 'XAXX010101000', 'address' => 'Calle ficticia 1',
            'notes' => 'Nota ficticia', 'active' => false,
        ] + self::MARCADORES);

        $fila = $this->proveedoresDeInventarios($this->cuenta(UserRole::ADMIN, 'admin'))[0];

        $this->assertSame(
            ['id', 'name', 'contact_name', 'phone', 'email', 'rfc', 'address', 'notes', 'active'],
            array_keys($fila),
        );
        $this->assertFalse($fila['active']);
        $this->assertSame('Contacto ficticio', $fila['contact_name']);
    }
}
