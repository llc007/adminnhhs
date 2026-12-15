<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class FirmaDocenteService
{
    public const int CANVAS_WIDTH = 500;

    public const int CANVAS_HEIGHT = 400;

    public const int PADDING = 32;

    public const int MAX_BYTES = 5 * 1024 * 1024;

    /**
     * Decode a base64 PNG data URL, auto-crop and center the strokes on a
     * transparent 500x400 PNG canvas, and store it on the private local disk.
     */
    public function guardarDesdeDataUrl(User $user, string $dataUrl): string
    {
        $rawBytes = $this->decodificarDataUrlPng($dataUrl);
        $pngNormalizado = $this->normalizarPngTransparente($rawBytes);

        $baseSlug = Str::slug($user->nombreCompleto() ?: 'docente_'.$user->id, '_');
        $path = "firmas/docentes/{$baseSlug}_firma.png";

        if (User::where('firma_path', $path)->where('id', '!=', $user->id)->exists()) {
            $path = "firmas/docentes/{$baseSlug}_{$user->id}_firma.png";
        }

        if ($user->firma_path && $user->firma_path !== $path && Storage::disk('local')->exists($user->firma_path)) {
            Storage::disk('local')->delete($user->firma_path);
        }

        Storage::disk('local')->put($path, $pngNormalizado);

        $user->update([
            'firma_path' => $path,
            'firma_actualizada_at' => now(),
        ]);

        return $path;
    }

    /**
     * Remove the stored signature file and clear user signature metadata.
     */
    public function eliminar(User $user): void
    {
        if ($user->firma_path && Storage::disk('local')->exists($user->firma_path)) {
            Storage::disk('local')->delete($user->firma_path);
        }

        $user->update([
            'firma_path' => null,
            'firma_actualizada_at' => null,
        ]);
    }

    /**
     * Decode and validate a base64 PNG data URL.
     */
    private function decodificarDataUrlPng(string $dataUrl): string
    {
        if (! preg_match('/^data:image\/png;base64,([A-Za-z0-9+\/=\r\n]+)$/', trim($dataUrl), $matches)) {
            throw new InvalidArgumentException('El formato de la firma no es válido. Debe ser una imagen PNG.');
        }

        $decoded = base64_decode($matches[1], true);

        if ($decoded === false || $decoded === '') {
            throw new InvalidArgumentException('No se pudo decodificar la imagen de la firma.');
        }

        if (strlen($decoded) > self::MAX_BYTES) {
            throw new InvalidArgumentException('La imagen de la firma supera el tamaño máximo permitido.');
        }

        return $decoded;
    }

    /**
     * Auto-crop non-transparent pixels and center them on a transparent 500x400 PNG.
     */
    private function normalizarPngTransparente(string $rawBytes): string
    {
        $source = @imagecreatefromstring($rawBytes);

        if ($source === false) {
            throw new InvalidArgumentException('La imagen enviada no es un PNG válido.');
        }

        imagealphablending($source, false);
        imagesavealpha($source, true);

        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);

        $minX = $srcWidth;
        $minY = $srcHeight;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $srcHeight; $y++) {
            for ($x = 0; $x < $srcWidth; $x++) {
                $rgba = imagecolorat($source, $x, $y);
                $alpha = ($rgba & 0x7F000000) >> 24;

                if ($alpha < 120) {
                    if ($x < $minX) {
                        $minX = $x;
                    }
                    if ($x > $maxX) {
                        $maxX = $x;
                    }
                    if ($y < $minY) {
                        $minY = $y;
                    }
                    if ($y > $maxY) {
                        $maxY = $y;
                    }
                }
            }
        }

        if ($maxX < $minX || $maxY < $minY) {
            imagedestroy($source);
            throw new InvalidArgumentException('La firma está vacía. Por favor dibuja tu firma antes de guardar.');
        }

        $cropWidth = $maxX - $minX + 1;
        $cropHeight = $maxY - $minY + 1;

        $maxInnerWidth = self::CANVAS_WIDTH - (self::PADDING * 2);
        $maxInnerHeight = self::CANVAS_HEIGHT - (self::PADDING * 2);
        $scale = min($maxInnerWidth / $cropWidth, $maxInnerHeight / $cropHeight);

        $targetWidth = max(1, (int) round($cropWidth * $scale));
        $targetHeight = max(1, (int) round($cropHeight * $scale));
        $destX = (int) floor((self::CANVAS_WIDTH - $targetWidth) / 2);
        $destY = (int) floor((self::CANVAS_HEIGHT - $targetHeight) / 2);

        $dest = imagecreatetruecolor(self::CANVAS_WIDTH, self::CANVAS_HEIGHT);

        if ($dest === false) {
            imagedestroy($source);
            throw new RuntimeException('No se pudo crear el lienzo de salida para la firma.');
        }

        imagealphablending($dest, false);
        imagesavealpha($dest, true);

        $transparent = imagecolorallocatealpha($dest, 0, 0, 0, 127);
        imagefilledrectangle($dest, 0, 0, self::CANVAS_WIDTH, self::CANVAS_HEIGHT, $transparent);

        imagecopyresampled(
            $dest,
            $source,
            $destX,
            $destY,
            $minX,
            $minY,
            $targetWidth,
            $targetHeight,
            $cropWidth,
            $cropHeight
        );

        ob_start();
        imagepng($dest, null, 6);
        $output = ob_get_clean();

        imagedestroy($source);
        imagedestroy($dest);

        if ($output === false || $output === '') {
            throw new RuntimeException('No se pudo generar el archivo PNG de la firma.');
        }

        return $output;
    }
}
