<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class FirmaDocenteController extends Controller
{
    /**
     * Serve the authenticated user's own signature PNG inline.
     */
    public function verPropia(): Response
    {
        $user = Auth::user();

        if (! $user || ! $user->tieneFirma()) {
            abort(404);
        }

        return response(Storage::disk('local')->get($user->firma_path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    /**
     * Serve a teacher's signature PNG inline for admin preview.
     */
    public function ver(User $user): Response
    {
        $this->autorizarDocenteDeColegio($user);

        if (! $user->tieneFirma()) {
            abort(404);
        }

        return response(Storage::disk('local')->get($user->firma_path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    /**
     * Download a teacher's 500x400 transparent PNG signature.
     */
    public function descargar(User $user): StreamedResponse
    {
        $this->autorizarDocenteDeColegio($user);

        if (! $user->tieneFirma()) {
            abort(404);
        }

        return Storage::disk('local')->download(
            $user->firma_path,
            $user->firmaFilename(),
            ['Content-Type' => 'image/png']
        );
    }

    /**
     * Download all registered teacher signatures of the active school as a ZIP archive.
     */
    public function descargarZip(): BinaryFileResponse
    {
        $viewer = Auth::user();

        if (! $viewer || ! $viewer->hasRole(['directivo', 'administrador', 'superadmin'])) {
            abort(403);
        }

        $schoolId = $viewer->current_school_id;

        if (! $schoolId) {
            abort(404, 'No hay un colegio activo seleccionado.');
        }

        $usuarios = User::query()
            ->whereHas('schools', fn ($q) => $q->where('schools.id', $schoolId))
            ->whereHas('roles', fn ($q) => $q->where('roles.team_id', $schoolId)->whereIn('roles.name', ['docente', 'directivo']))
            ->whereNotNull('firma_path')
            ->orderBy('apellido_pat')
            ->orderBy('nombres')
            ->get()
            ->filter(fn (User $u) => $u->tieneFirma());

        if ($usuarios->isEmpty()) {
            abort(404, 'No hay firmas registradas para descargar.');
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'firmas_');

        if ($tmpPath === false) {
            abort(500, 'No se pudo preparar el archivo ZIP.');
        }

        $zip = new ZipArchive;

        if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);
            abort(500, 'No se pudo crear el archivo ZIP.');
        }

        $usedNames = [];

        foreach ($usuarios as $usuario) {
            $baseName = $usuario->firmaFilename();
            $entryName = $baseName;

            if (isset($usedNames[$entryName])) {
                $slug = Str::slug($usuario->nombreCompleto() ?: 'usuario', '_');
                $entryName = "{$slug}_{$usuario->id}_firma.png";
            }

            $usedNames[$entryName] = true;
            $zip->addFromString($entryName, Storage::disk('local')->get($usuario->firma_path));
        }

        $zip->close();

        $fecha = now('America/Santiago')->format('Y-m-d');

        return response()
            ->download($tmpPath, "firmas_{$fecha}.zip", [
                'Content-Type' => 'application/zip',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * Ensure the current user can view/download signatures and the target user belongs to the same school.
     */
    private function autorizarDocenteDeColegio(User $usuario): void
    {
        $viewer = Auth::user();

        if (! $viewer || ! $viewer->hasRole(['directivo', 'administrador', 'superadmin'])) {
            abort(403);
        }

        $schoolId = $viewer->current_school_id;

        if (! $schoolId || ! $usuario->schools()->where('schools.id', $schoolId)->exists()) {
            abort(404);
        }
    }
}
