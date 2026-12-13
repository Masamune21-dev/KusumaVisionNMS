<?php

namespace App\Services\Ftth;

use App\Models\FtthSplice;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Foto dokumentasi titik temu fiber (satu foto per sambungan; unggahan baru menimpa yang lama).
 *
 * Sama seperti foto ODP/OTB/ODC: berkas di disk **privat** `local`
 * (`storage/app/private/splice-photos/{id}/…`), hanya keluar lewat rute ber-auth
 * (`map.splices.photo`), dan dikonversi ke WebP memakai biner `cwebp` (tanpa GD/Imagick).
 * Bila `cwebp` tak tersedia, foto tetap tersimpan apa adanya — fitur tidak mati.
 */
class FtthSplicePhotoService
{
    public const DISK = 'local';

    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    public const MAX_KILOBYTES = 12288;

    private const DIRECTORY = 'splice-photos';

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'photo' => [
                'required',
                'image',
                'mimes:'.implode(',', self::ALLOWED_EXTENSIONS),
                'max:'.self::MAX_KILOBYTES,
            ],
        ];
    }

    public function store(FtthSplice $splice, UploadedFile $file): string
    {
        $old = $splice->photo_path;

        $converted = $this->toWebp($file->getRealPath());
        $extension = $converted !== null ? 'webp' : $this->extensionOf($file);
        $path = self::DIRECTORY.'/'.$splice->id.'/'.Str::random(24).'.'.$extension;

        $disk = Storage::disk(self::DISK);
        $disk->put($path, file_get_contents($converted ?? $file->getRealPath()));

        if ($converted !== null) {
            @unlink($converted);
        }

        $splice->forceFill(['photo_path' => $path])->save();

        // Berkas lama dibuang SETELAH yang baru tersimpan.
        if ($old !== null && $old !== $path) {
            $disk->delete($old);
        }

        return $path;
    }

    public function delete(FtthSplice $splice): void
    {
        if ($splice->photo_path === null) {
            return;
        }

        Storage::disk(self::DISK)->delete($splice->photo_path);
        $splice->forceFill(['photo_path' => null])->save();
    }

    public function absolutePath(FtthSplice $splice): ?string
    {
        $path = $splice->photo_path;
        if ($path === null) {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        return $disk->exists($path) ? $disk->path($path) : null;
    }

    public function cacheToken(FtthSplice $splice): ?string
    {
        return $splice->photo_path === null ? null : substr(md5($splice->photo_path), 0, 8);
    }

    public function url(FtthSplice $splice): ?string
    {
        $token = $this->cacheToken($splice);
        if ($token === null) {
            return null;
        }

        return route('map.splices.photo', ['splice' => $splice->id, 'v' => $token]);
    }

    private function extensionOf(UploadedFile $file): string
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        return in_array($extension, self::ALLOWED_EXTENSIONS, true) ? $extension : 'jpg';
    }

    private function toWebp(string $source): ?string
    {
        $binary = $this->binary();
        if ($binary === null) {
            return null;
        }

        $target = tempnam(sys_get_temp_dir(), 'splice-photo-').'.webp';
        $command = [$binary, '-quiet', '-metadata', 'none', '-q', (string) config('services.cwebp.quality', 82)];

        $max = (int) config('services.cwebp.max_dimension', 1600);
        $size = @getimagesize($source);
        if ($max > 0 && is_array($size) && max($size[0], $size[1]) > $max) {
            $command = array_merge($command, $size[0] >= $size[1]
                ? ['-resize', (string) $max, '0']
                : ['-resize', '0', (string) $max]);
        }

        $command = array_merge($command, [$source, '-o', $target]);

        try {
            $process = new Process($command, null, null, null, (float) config('services.cwebp.process_timeout', 30));
            $process->run();

            if ($process->isSuccessful() && is_file($target) && filesize($target) > 0) {
                return $target;
            }

            Log::warning('Konversi foto titik temu ke WebP gagal, foto disimpan apa adanya.', [
                'error' => trim($process->getErrorOutput()) ?: trim($process->getOutput()),
            ]);
        } catch (ProcessException $e) {
            Log::warning('Biner cwebp tak bisa dijalankan, foto titik temu disimpan apa adanya.', [
                'error' => $e->getMessage(),
            ]);
        }

        @unlink($target);

        return null;
    }

    private function binary(): ?string
    {
        $configured = (string) config('services.cwebp.binary', 'cwebp');
        if ($configured !== '' && @is_executable($configured)) {
            return $configured;
        }

        $found = (new ExecutableFinder)->find('cwebp');

        return $found !== null && @is_executable($found) ? $found : null;
    }
}
