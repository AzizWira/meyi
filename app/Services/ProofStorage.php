<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProofStorage
{
    public function convert(UploadedFile $file): array
    {
        $info = @getimagesize($file->getRealPath());
        if (! $info || $info[0] * $info[1] > 40000000) {
            throw ValidationException::withMessages(['proof' => 'Gambar tidak terbaca atau melebihi 40 megapiksel.']);
        }
        $image = @imagecreatefromstring(file_get_contents($file->getRealPath()));
        if (! $image) {
            throw ValidationException::withMessages(['proof' => 'Format belum terbaca. Gunakan editor bukti untuk mengubah gambar ke WebP.']);
        }
        $ratio = min(1, 2200 / max(imagesx($image), imagesy($image)));
        if ($ratio < 1) {
            $image = imagescale($image, (int) (imagesx($image) * $ratio));
        }
        ob_start();
        imagewebp($image, null, 82);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return ['path' => 'proofs/'.Str::uuid().'.webp', 'content' => $bytes, 'size' => strlen($bytes)];
    }

    public function save(array $proof): void
    {
        if (! Storage::disk('local')->put($proof['path'], $proof['content'])) {
            throw new \RuntimeException('Bukti belum berhasil disimpan. Coba lagi.');
        }
    }
}
