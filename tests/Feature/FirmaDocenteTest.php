<?php

use App\Models\School;
use App\Models\User;
use App\Services\FirmaDocenteService;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Generate a sample transparent PNG data URL containing a drawn stroke.
 */
function sampleSignatureDataUrl(bool $empty = false): string
{
    $img = imagecreatetruecolor(300, 140);
    imagealphablending($img, false);
    imagesavealpha($img, true);

    $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
    imagefilledrectangle($img, 0, 0, 300, 140, $transparent);

    if (! $empty) {
        $ink = imagecolorallocatealpha($img, 15, 23, 42, 0);
        imagesetthickness($img, 4);
        imageline($img, 30, 90, 150, 40, $ink);
        imageline($img, 150, 40, 260, 100, $ink);
    }

    ob_start();
    imagepng($img);
    $bytes = ob_get_clean();
    imagedestroy($img);

    return 'data:image/png;base64,'.base64_encode($bytes);
}

/**
 * Helper to create a school and a user with a given role.
 */
function createSchoolWithUser(string $role, ?School $school = null): array
{
    $school ??= School::create([
        'name' => 'Colegio Test '.uniqid(),
        'domain' => 'test-'.uniqid().'.cl',
    ]);

    $user = User::factory()->create([
        'current_school_id' => $school->id,
    ]);
    $user->syncRolesForSchool($school->id, [$role]);

    return [$school, $user];
}

test('teacher signature module is disabled by default and respects optional end date', function () {
    $school = School::create([
        'name' => 'Colegio Temporal',
        'domain' => 'temporal.cl',
    ]);

    expect($school->firmaDocentesHabilitada())->toBeFalse();

    $school->actualizarConfigFirmaDocentes(true, null);
    expect($school->fresh()->firmaDocentesHabilitada())->toBeTrue();

    $school->actualizarConfigFirmaDocentes(true, now('America/Santiago')->addDays(3)->toDateString());
    expect($school->fresh()->firmaDocentesHabilitada())->toBeTrue();

    $school->actualizarConfigFirmaDocentes(true, now('America/Santiago')->subDay()->toDateString());
    expect($school->fresh()->firmaDocentesHabilitada())->toBeFalse();
});

test('teacher cannot save a signature while the module is disabled', function () {
    Storage::fake('local');
    [$school, $docente] = createSchoolWithUser('docente');

    $this->actingAs($docente);

    $this->get(route('docentes.mi_firma'))
        ->assertOk()
        ->assertSee('Período de registro no disponible');

    Livewire::test('pages::docentes.mi_firma')
        ->call('guardarFirma', sampleSignatureDataUrl());

    $docente->refresh();
    expect($docente->firma_path)->toBeNull();
});

test('teacher can save a drawn signature normalized to a 500x400 transparent png', function () {
    Storage::fake('local');
    [$school, $docente] = createSchoolWithUser('docente');
    $school->actualizarConfigFirmaDocentes(true, now('America/Santiago')->addDays(5)->toDateString());

    $this->actingAs($docente);

    Livewire::test('pages::docentes.mi_firma')
        ->call('guardarFirma', sampleSignatureDataUrl());

    $docente->refresh();

    expect($docente->firma_path)->toBe('firmas/docentes/'.$docente->firmaFilename());
    expect($docente->firmaFilename())->toEndWith('_firma.png');
    expect($docente->firma_actualizada_at)->not->toBeNull();
    expect($docente->tieneFirma())->toBeTrue();

    $bytes = Storage::disk('local')->get($docente->firma_path);
    $image = imagecreatefromstring($bytes);

    expect($image)->not->toBeFalse();
    expect(imagesx($image))->toBe(FirmaDocenteService::CANVAS_WIDTH);
    expect(imagesy($image))->toBe(FirmaDocenteService::CANVAS_HEIGHT);

    // Top-left corner must be fully transparent (alpha = 127 in GD)
    $cornerRgba = imagecolorat($image, 0, 0);
    $cornerAlpha = ($cornerRgba & 0x7F000000) >> 24;
    expect($cornerAlpha)->toBe(127);

    imagedestroy($image);

    $this->get(route('docentes.mi_firma.ver'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
});

test('empty transparent canvas is rejected and not saved', function () {
    Storage::fake('local');
    [$school, $docente] = createSchoolWithUser('docente');
    $school->actualizarConfigFirmaDocentes(true);

    $this->actingAs($docente);

    Livewire::test('pages::docentes.mi_firma')
        ->call('guardarFirma', sampleSignatureDataUrl(empty: true));

    $docente->refresh();
    expect($docente->firma_path)->toBeNull();
});

test('only docentes, directivos and admins can access mi firma and docentes cannot view or download others', function () {
    Storage::fake('local');
    [$school, $estudiante] = createSchoolWithUser('estudiante');
    [, $docente] = createSchoolWithUser('docente', $school);
    [, $otroDocente] = createSchoolWithUser('docente', $school);

    app(FirmaDocenteService::class)->guardarDesdeDataUrl($otroDocente, sampleSignatureDataUrl());

    $this->actingAs($estudiante)
        ->get(route('docentes.mi_firma'))
        ->assertForbidden();

    $this->actingAs($estudiante)
        ->get(route('admin.firmas_docentes'))
        ->assertForbidden();

    $this->actingAs($docente)
        ->get(route('admin.firmas_docentes'))
        ->assertForbidden();

    $this->actingAs($docente)
        ->get(route('admin.firmas_docentes.ver', $otroDocente))
        ->assertForbidden();

    $this->actingAs($docente)
        ->get(route('admin.firmas_docentes.descargar', $otroDocente))
        ->assertForbidden();

    $this->actingAs($docente)
        ->get(route('admin.firmas_docentes.descargar_zip'))
        ->assertForbidden();
});

test('directivo can register own signature and view or download signatures of docentes and directivos without deleting or toggling config', function () {
    Storage::fake('local');
    [$school, $directivo] = createSchoolWithUser('directivo');
    [, $docente] = createSchoolWithUser('docente', $school);

    $school->actualizarConfigFirmaDocentes(true);

    // Directivo registers own signature
    $this->actingAs($directivo);
    $this->get(route('docentes.mi_firma'))->assertOk();

    Livewire::test('pages::docentes.mi_firma')
        ->call('guardarFirma', sampleSignatureDataUrl());

    $directivo->refresh();
    expect($directivo->tieneFirma())->toBeTrue();

    // Docente registers signature
    app(FirmaDocenteService::class)->guardarDesdeDataUrl($docente, sampleSignatureDataUrl());
    $docente->refresh();

    // Directivo can view panel, inline preview and download others' PNG and ZIP
    $this->actingAs($directivo)
        ->get(route('admin.firmas_docentes'))
        ->assertOk()
        ->assertSee($docente->nombreCompleto())
        ->assertSee($directivo->nombreCompleto())
        ->assertSee('data:image/png;base64,');

    $this->actingAs($directivo)
        ->get(route('admin.firmas_docentes.ver', $docente))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    $this->actingAs($directivo)
        ->get(route('admin.firmas_docentes.descargar', $docente))
        ->assertOk()
        ->assertDownload($docente->firmaFilename());

    $zipResponse = $this->actingAs($directivo)
        ->get(route('admin.firmas_docentes.descargar_zip'))
        ->assertOk();

    expect($zipResponse->headers->get('content-type'))->toContain('application/zip');

    // Directivo cannot toggle visibility or delete another user's signature
    Livewire::actingAs($directivo)
        ->test('pages::admin.firmas_docentes')
        ->call('guardarConfiguracion')
        ->assertForbidden();

    Livewire::actingAs($directivo)
        ->test('pages::admin.firmas_docentes')
        ->call('eliminarFirma', $docente->id)
        ->assertForbidden();

    expect($docente->fresh()->tieneFirma())->toBeTrue();
});

test('admin can toggle visibility, download png and zip even after disabling module, and delete signature', function () {
    Storage::fake('local');
    [$school, $admin] = createSchoolWithUser('administrador');
    [, $docente] = createSchoolWithUser('docente', $school);

    // Admin enables module from admin panel
    $this->actingAs($admin);
    $hasta = now('America/Santiago')->addDays(4)->toDateString();

    Livewire::test('pages::admin.firmas_docentes')
        ->set('moduloHabilitado', true)
        ->set('visibleHasta', $hasta)
        ->call('guardarConfiguracion')
        ->assertHasNoErrors();

    expect($school->fresh()->firmaDocentesHabilitada())->toBeTrue();
    expect($school->fresh()->firmaDocentesHasta())->toBe($hasta);

    // Teacher saves signature
    app(FirmaDocenteService::class)->guardarDesdeDataUrl($docente, sampleSignatureDataUrl());
    $docente->refresh();

    // Admin disables module again
    $school->actualizarConfigFirmaDocentes(false, null);
    expect($school->fresh()->firmaDocentesHabilitada())->toBeFalse();

    // Admin can still preview and download individual 500x500 PNG
    $this->actingAs($admin)
        ->get(route('admin.firmas_docentes.ver', $docente))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    $this->actingAs($admin)
        ->get(route('admin.firmas_docentes.descargar', $docente))
        ->assertOk()
        ->assertDownload($docente->firmaFilename());

    // Admin can download all signatures as ZIP
    $zipResponse = $this->actingAs($admin)
        ->get(route('admin.firmas_docentes.descargar_zip'))
        ->assertOk();

    expect($zipResponse->headers->get('content-type'))->toContain('application/zip');

    // Admin cannot download a teacher from a different school
    [$otherSchool, $otherDocente] = createSchoolWithUser('docente');
    app(FirmaDocenteService::class)->guardarDesdeDataUrl($otherDocente, sampleSignatureDataUrl());

    $this->actingAs($admin)
        ->get(route('admin.firmas_docentes.descargar', $otherDocente))
        ->assertNotFound();

    // Admin can delete teacher signature
    Livewire::test('pages::admin.firmas_docentes')
        ->call('eliminarFirma', $docente->id);

    $docente->refresh();
    expect($docente->firma_path)->toBeNull();
    expect($docente->tieneFirma())->toBeFalse();
});
