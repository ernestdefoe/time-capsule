<?php

namespace ErnestDefoe\TimeCapsule;

use Illuminate\Support\Collection;
use Intervention\Image\Exceptions\RuntimeException as ImageException;
use Intervention\Image\ImageManager;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

/**
 * Photos are re-encoded on the server (orientation applied, scaled down,
 * metadata such as GPS dropped by the re-encode), encrypted like the letter,
 * and kept on the extension's private disk (storage/time-capsule/photos by
 * default), where no URL reaches them. PhotoController serves
 * one only to a viewer who may read its letter.
 */
class Photos
{
    private const MAX_SIDE = 1600;
    /**
     * Checked from the header before decoding: a small file can declare a huge image, and GD
     * running out of memory is a fatal error no catch stops. Browsers shrink photos to 2000 px
     * before upload, so real ones are far below this.
     */
    private const MAX_PIXELS = 16_000_000;
    /** GD holds about 4 bytes a pixel, the WebP encode and a scaled copy need more: leave room. */
    private const BYTES_PER_PIXEL = 12;

    public function __construct(private readonly Vault $vault, private readonly ImageManager $images)
    {
    }

    /**
     * Stores a letter's photos: every one is checked (fits()) before any is stored, and if one
     * still can't be read, those already stored go again.
     *
     * @param list<UploadedFileInterface> $uploads
     * @return list<array{file: string, width: int, height: int}>|null null when one isn't an image we can read
     */
    public function storeAll(array $uploads, int $userId): ?array
    {
        foreach ($uploads as $upload) {
            if (! $this->fits($upload)) {
                return null;
            }
        }

        $stored = [];
        foreach ($uploads as $upload) {
            $photo = $this->store($upload, $userId);
            if (! $photo) {
                $this->forget(array_column($stored, 'file'));

                return null;
            }
            $stored[] = $photo;
        }

        return $stored;
    }

    /**
     * One photo that fits(): re-encoded, encrypted, stored.
     *
     * @return array{file: string, width: int, height: int}|null null when it isn't an image we can read
     */
    private function store(UploadedFileInterface $upload, int $userId): ?array
    {
        $bytes = (string) $upload->getStream();

        try {
            $image = $this->images->read($bytes);
            if ($image->isAnimated()) {
                $image->removeAnimation();
            }
            $image->scaleDown(self::MAX_SIDE, self::MAX_SIDE);
            $bytes = (string) $image->toWebp(82);
        } catch (ImageException) {
            // Not an image GD can decode (the browser checked the type; this is a damaged or disguised file).
            return null;
        }

        $file = bin2hex(random_bytes(16)).'.bin';
        // A disk that couldn't write says so with false: stop here, before a row points at nothing.
        if ($this->vault->disk()->put($this->path($file), $this->vault->sealBytes($bytes, self::context($userId))) !== true) {
            throw new RuntimeException('Time Capsule could not write a photo to the '.Vault::DISK.' disk.');
        }

        return ['file' => $file, 'width' => $image->width(), 'height' => $image->height()];
    }

    /**
     * Whether an upload is an image this server can decode without running out of memory:
     * asked of every photo before any is stored, so a refusal never leaves files behind.
     */
    public function fits(UploadedFileInterface $upload): bool
    {
        if ($upload->getError() !== UPLOAD_ERR_OK || $upload->getSize() > Settings::MAX_PHOTO_BYTES) {
            return false;
        }
        // Reads the header only. Bytes that aren't an image give false (handled below) plus a PHP
        // notice, which @ keeps out of the log: a stranger's bad upload isn't the forum's error.
        $size = @getimagesizefromstring((string) $upload->getStream());
        if (! $size || $size[0] < 1 || $size[1] < 1) {
            return false;
        }

        return $size[0] * $size[1] <= min(self::MAX_PIXELS, self::memoryPixels());
    }

    /** How many pixels fit in the memory PHP has left. */
    private static function memoryPixels(): int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return PHP_INT_MAX;
        }
        $bytes = (int) $limit;
        $unit = strtolower(substr($limit, -1));
        $bytes *= match ($unit) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1
        };

        return max(0, intdiv($bytes - memory_get_usage(), self::BYTES_PER_PIXEL));
    }

    /** The decrypted WebP, or null. */
    public function read(Photo $photo, int $userId): ?string
    {
        $bytes = $this->vault->disk()->get($this->path($photo->file));

        return $bytes === null ? null : $this->vault->openBytes($bytes, self::context($userId));
    }

    /** @param iterable<string> $files */
    public function forget(iterable $files): void
    {
        $paths = [];
        foreach ($files as $file) {
            $paths[] = $this->path($file);
        }
        if ($paths !== []) {
            $this->vault->disk()->delete($paths);
        }
    }

    /**
     * Deletes letters and their photo files. Rows go by their foreign keys too,
     * but the files only ever go here.
     *
     * @param Collection<int, int>|array<int> $capsuleIds
     */
    public function deleteCapsules(Collection|array $capsuleIds): void
    {
        $ids = collect($capsuleIds)->all();
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->forget(Photo::query()->whereIn('capsule_id', $chunk)->pluck('file'));
            Photo::query()->whereIn('capsule_id', $chunk)->delete();
            Capsule::query()->whereIn('id', $chunk)->delete();
        }
    }

    private function path(string $file): string
    {
        // Names are ours (hex + .bin); basename() keeps a damaged row from reaching outside.
        return 'photos/'.basename($file);
    }

    private static function context(int $userId): string
    {
        return 'photo:'.$userId;
    }
}
