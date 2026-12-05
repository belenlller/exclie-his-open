<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Simulacro del 13-nov-2026: en AgendaQX las listas de instrumentista y circulante salían
 * vacías porque el catálogo de enfermería no tenía a nadie activo. La agenda ahora avisa y
 * enlaza a Catálogos › Enfermería con `?tab=nurses`; solo se aceptan las pestañas del equipo.
 */
class CatalogTabFromAgendaTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $branch = Branch::create(['name' => 'Unidad de prueba']);

        return User::forceCreate([
            'name' => 'Admin de prueba',
            'email' => 'tab-admin@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN->value,
            'branch_id' => $branch->id,
            'active' => true,
        ]);
    }

    public function test_el_enlace_de_la_agenda_abre_la_pestana_de_enfermeria(): void
    {
        $this->actingAs($this->admin())->get('/catalogs?tab=nurses')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('initialTab', 'nurses'));
    }

    public function test_una_pestana_fuera_de_la_lista_cae_en_servicios(): void
    {
        $this->actingAs($this->admin())->get('/catalogs?tab=users')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('initialTab', 'services'));
    }
}
