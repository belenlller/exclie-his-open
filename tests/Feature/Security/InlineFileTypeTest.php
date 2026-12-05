<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\ClinicalPhoto;
use App\Models\Patient;
use App\Models\PatientRegistration;
use App\Models\PatientRegistrationFile;
use App\Models\Study;
use App\Models\User;
use App\Support\Subidas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov-2026: los archivos que se MUESTRAN en el navegador llevan el
 * tipo que decide el servidor, no el que declaró quien los subió.
 *
 * El portal del paciente acepta cuentas de cualquiera en internet. Un PDF válido subido con
 * `Content-Type: text/html` pasaba la validación (`mimes:pdf` mira el contenido) y se guardaba
 * con el tipo declarado; Admisión lo abría en línea desde el pre-registro y, con `nosniff`, el
 * navegador lo pintaba como página dentro del HIS.
 *
 * Datos ficticios.
 */
class InlineFileTypeTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.uploads_disk', 'local'));
        config(['subidas.min_libre_gb' => 0]);
        $this->tmp = tempnam(sys_get_temp_dir(), 'his-pdf-');
        file_put_contents($this->tmp, "%PDF-1.4\n<html><body><script>alert(document.cookie)</script></body></html>\n%%EOF\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
        parent::tearDown();
    }

    /** Un PDF de verdad (para finfo) que el navegador declara como página HTML. */
    private function pdfDeclaradoComoHtml(): UploadedFile
    {
        return new UploadedFile($this->tmp, 'estudio.pdf', 'text/html', null, true);
    }

    public function test_el_tipo_en_linea_sale_de_la_extension_en_disco(): void
    {
        $this->assertSame('application/pdf', Subidas::tipoEnLinea('portal/1/abc.PDF'));
        $this->assertSame('image/jpeg', Subidas::tipoEnLinea('photos/1/abc.jpg'));
        $this->assertSame('image/webp', Subidas::tipoEnLinea('photos/1/abc.webp'));
        $this->assertNull(Subidas::tipoEnLinea('portal/1/abc.html'));
        $this->assertNull(Subidas::tipoEnLinea('portal/1/abc.svg'));
        $this->assertNull(Subidas::tipoEnLinea('portal/1/abc'));
    }

    public function test_admision_no_recibe_como_pagina_lo_que_subio_alguien_desde_el_portal(): void
    {
        $this->post('/portal/registro', [
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticia', 'birth_date' => '1990-05-10',
            'phone_primary' => '6140000003', 'email' => 'portal-ficticio@example.com',
            'password' => 'secreta123', 'password_confirmation' => 'secreta123',
            'acepta_aviso' => true, 'acepta_datos_sensibles' => true,
        ])->assertRedirect(route('portal.home'));

        $subido = $this->post('/portal/estudios', [
            'kind' => array_key_first(PatientRegistrationFile::KINDS), 'title' => 'Estudio ficticio',
            'file' => $this->pdfDeclaradoComoHtml(),
        ])->assertCreated()->json();

        $file = PatientRegistrationFile::findOrFail($subido['id']);
        $this->assertSame('text/html', $file->mime, 'La premisa: se guardó el tipo que declaró el navegador.');
        $this->assertStringEndsWith('.pdf', $file->file_path, 'El nombre en disco sale del contenido.');

        // El propio paciente.
        $propio = $this->get("/portal/estudios/{$file->id}")->assertOk();
        $this->assertSame('application/pdf', $propio->headers->get('Content-Type'));

        // Admisión, desde el pre-registro.
        $admin = User::forceCreate([
            'name' => 'Admisión ficticia', 'email' => 'admision-ficticia@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::ADMIN, 'active' => true,
        ]);
        $registro = PatientRegistration::findOrFail($file->patient_registration_id);
        $resp = $this->actingAs($admin)->get("/pre-registros/{$registro->id}/archivos/{$file->id}")->assertOk();

        $this->assertSame('application/pdf', $resp->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $resp->headers->get('Content-Disposition'));
    }

    public function test_un_archivo_sin_tipo_mostrable_se_descarga(): void
    {
        $disk = Storage::disk((string) config('filesystems.uploads_disk', 'local'));
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad Tipos', 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular Tipos', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Elena', 'paternal_last_name' => 'Ficticia', 'gender' => 'F',
            'birth_date' => '1988-01-01', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000004',
        ]);
        $study = Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
        $admin = User::forceCreate([
            'name' => 'Admin tipos', 'email' => 'admin-tipos@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::ADMIN, 'branch_id' => $branchId, 'active' => true,
        ]);

        $disk->put("photos/{$study->id}/buena.jpg", 'jpeg-ficticio');
        $disk->put("photos/{$study->id}/rara", '<html>ficticio</html>');
        $buena = ClinicalPhoto::forceCreate([
            'study_id' => $study->id, 'patient_id' => $patient->id, 'category' => 'pre_qx', 'purpose' => 'expediente',
            'path' => "photos/{$study->id}/buena.jpg", 'mime' => 'text/html',
        ]);
        $rara = ClinicalPhoto::forceCreate([
            'study_id' => $study->id, 'patient_id' => $patient->id, 'category' => 'pre_qx', 'purpose' => 'expediente',
            'path' => "photos/{$study->id}/rara", 'mime' => 'text/html',
        ]);

        $r1 = $this->actingAs($admin)->get("/photos/{$buena->id}/file")->assertOk();
        $this->assertSame('image/jpeg', $r1->headers->get('Content-Type'));

        $r2 = $this->actingAs($admin)->get("/photos/{$rara->id}/file")->assertOk();
        $this->assertSame('application/octet-stream', $r2->headers->get('Content-Type'));
        $this->assertSame('attachment', $r2->headers->get('Content-Disposition'));
    }
}
