<?php

namespace App\Services\Ftth;

use App\Models\FtthRecord;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class FtthRecordPhotoService
{
    public const DISK = 'local';

    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    public const MAX_KILOBYTES = 12288;

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'photo' => [
                'nullable',
                'image',
                'mimes:'.implode(',', self::ALLOWED_EXTENSIONS),
                'max:'.self::MAX_KILOBYTES,
            ],
        ];
    }

    public function store(FtthRecord $record, UploadedFile $file): string
    {
        $old = $record->photo_path;

        $converted = $this->toWebp($file->getRealPath());
        $extension = $converted !== null ? 'webp' : $this->extensionOf($file);
        $path = "ftth-records/{$record->id}/".Str::random(24).'.'.$extension;

        $disk = Storage::disk(self::DISK);
        $disk->put($path, file_get_contents($converted ?? $file->getRealPath()));

        if ($converted !== null) {
            @unlink($converted);
        }

        $record->forceFill(['photo_path' => $path])->save();

        if ($old !== null && $old !== $path) {
            $disk->delete($old);
        }

        return $path;
    }

    public function delete(FtthRecord $record): void
    {
        if ($record->photo_path === null) {
            return;
        }

        Storage::disk(self::DISK)->delete($record->photo_path);
        $record->forceFill(['photo_path' => null])->save();
    }

    public function absolutePath(FtthRecord $record): ?string
    {
        $path = $record->photo_path;
        if ($path === null) {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        return $disk->exists($path) ? $disk->path($path) : null;
    }

    public function cacheToken(FtthRecord $record): ?string
    {
        return $record->photo_path === null ? null : substr(md5($record->photo_path), 0, 8);
    }

    public function url(FtthRecord $record, bool $api = false): ?string
    {
        $token = $this->cacheToken($record);
        if ($token === null) {
            return null;
        }

        return route($api ? 'api.ftth-records.photo' : 'ftth-records.photo', ['record' => $record->id, 'v' => $token]);
    }

    private function toWebp(string $source): ?string
    {
        $cwebp = (new ExecutableFinder)->find('cwebp');
        if ($cwebp === null) {
            return null;
        }

        $target = tempnam(sys_get_temp_dir(), 'ftth_webp_');
        if ($target === false) {
            return null;
        }

        $process = new Process([$cwebp, '-q', '80', '-m', '4', $source, '-o', $target]);
        $process->setTimeout(15.0);

        try {
            $process->run();
        } catch (ProcessException $e) {
            Log::warning('Konversi cwebp catatan FTTH gagal dieksekusi: '.$e->getMessage());
            @unlink($target);

            return null;
        }

        if (! $process->isSuccessful() || ! file_exists($target) || filesize($target) === 0) {
            @unlink($target);

            return null;
        }

        return $target;
    }

    private function extensionOf(UploadedFile $file): string
    {
        $ext = strtolower((string) $file->guessExtension());

        return in_array($ext, self::ALLOWED_EXTENSIONS, true) ? $ext : 'jpg';
    }
}
