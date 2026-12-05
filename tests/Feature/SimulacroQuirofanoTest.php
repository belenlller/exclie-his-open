<?php

namespace Tests\Feature;

use App\Support\Clinical\NursingIntraop;
use Tests\TestCase;

/**
 * Simulacro del 13-nov-2026, Quirófano / Recuperación / CEYE (lo que no cubre NursingAndClinicalFormsTest).
 */
class SimulacroQuirofanoTest extends TestCase
{
    public function test_la_cuenta_acepta_sumatorias_y_rechaza_lo_que_no_es_numero(): void
    {
        $this->assertSame(30, NursingIntraop::num('10+10+10'));
        $this->assertSame(20, NursingIntraop::num(' 10 + 10 '));
        $this->assertSame(3, NursingIntraop::num('3'));
        $this->assertNull(NursingIntraop::num(''));
        $this->assertNull(NursingIntraop::num('diez'));
        $this->assertNull(NursingIntraop::num('10-2'));
    }

    public function test_la_hoja_de_recuperacion_tambien_esta_en_enfermeria(): void
    {
        $pagina = file_get_contents(resource_path('js/Pages/Interpretations.vue'));
        $this->assertSame(2, substr_count($pagina, '<RecoveryPanel :study="selectedStudy"'), 'Debe estar en Anestesia y en Enfermería.');
    }

    public function test_ceye_lista_las_charolas_por_esterilizar_con_boton_para_agregarlas(): void
    {
        $inv = file_get_contents(resource_path('js/Pages/Inventory.vue'));
        $this->assertStringContainsString("t.status === 'por_esterilizar'", $inv);
        $this->assertStringContainsString('@click="addTrayToLoad(t)"', $inv);
        $this->assertStringContainsString("router.post(`/ceye/loads/\${this.trayTargetLoad}/link-tray`, { code: t.code }", $inv);
    }
}
