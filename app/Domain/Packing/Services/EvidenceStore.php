<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingEvidence;
use App\Domain\Packing\Models\PackingSession;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Where packing videos and photographs are kept: the object storage bucket,
 * each file under its packing, written once and checked by its SHA-256.
 */
final class EvidenceStore
{
    public function diskName(): string
    {
        return (string) config('packing.disk', 'files');
    }

    public function disk(?string $name = null): Filesystem
    {
        return Storage::disk($name ?? $this->diskName());
    }

    public function pathFor(PackingSession $session, string $filename): string
    {
        return sprintf('packing/%s/%s/%s', $session->started_at->utc()->format('Y/m'), $session->uuid, $filename);
    }

    /** Puts a local file on the evidence disk. Never over an existing file. */
    public function put(string $localPath, string $path): void
    {
        $disk = $this->disk();

        if ($disk->exists($path)) {
            throw new PackingException('Evidence is written once: a file is already kept there.');
        }

        $stream = fopen($localPath, 'rb');

        if ($stream === false) {
            throw new PackingException('The uploaded file could not be read.');
        }

        try {
            if ($disk->writeStream($path, $stream) === false) {
                throw new PackingException('The evidence could not be stored. It will be sent again.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** The file's SHA-256 as it is kept now, or null when it is gone. */
    public function checksum(PackingEvidence $evidence): ?string
    {
        try {
            $stream = $this->disk($evidence->disk)->readStream($evidence->path);
        } catch (Throwable) {
            return null;
        }

        if (! is_resource($stream)) {
            return null;
        }

        $ctx = hash_init('sha256');
        hash_update_stream($ctx, $stream);
        fclose($stream);

        return hash_final($ctx);
    }

    /** The file is there and still what was uploaded. */
    public function intact(PackingEvidence $evidence): bool
    {
        return ! $evidence->isPurged() && $this->checksum($evidence) === $evidence->sha256;
    }

    /** A copy on the server's own disk, for the evidence package. */
    public function copyToLocal(PackingEvidence $evidence, string $target): bool
    {
        try {
            $in = $this->disk($evidence->disk)->readStream($evidence->path);
        } catch (Throwable) {
            return false;
        }

        if (! is_resource($in)) {
            return false;
        }

        $out = fopen($target, 'wb');

        if ($out === false) {
            fclose($in);

            return false;
        }

        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        return true;
    }

    public function delete(PackingEvidence $evidence): void
    {
        try {
            $this->disk($evidence->disk)->delete($evidence->path);
        } catch (Throwable) {
            // Gone already, or the bucket refused: the row still says purged.
        }
    }

    /**
     * The file for the browser. From a bucket, a short-lived signed address
     * (the bucket answers range requests, so the video seeks); from a local
     * disk, streamed here with range support.
     */
    public function respond(PackingEvidence $evidence, string $range = ''): Response
    {
        $disk = $this->disk($evidence->disk);

        if ($disk instanceof FilesystemAdapter && $disk->providesTemporaryUrls()) {
            try {
                return redirect()->away($disk->temporaryUrl($evidence->path, now()->addMinutes(10), [
                    'ResponseContentType' => $evidence->mime,
                ]));
            } catch (Throwable) {
                // Fall through to streaming it ourselves.
            }
        }

        $size = $evidence->bytes;
        $start = 0;
        $end = $size - 1;
        $status = 200;

        if (preg_match('/bytes=(\d*)-(\d*)/', $range, $m) === 1 && ($m[1] !== '' || $m[2] !== '')) {
            $start = $m[1] === '' ? max(0, $size - (int) $m[2]) : (int) $m[1];
            $end = $m[1] !== '' && $m[2] !== '' ? min((int) $m[2], $size - 1) : $size - 1;

            if ($start > $end || $start >= $size) {
                return response('', 416, ['Content-Range' => "bytes */{$size}"]);
            }

            $status = 206;
        }

        $length = $end - $start + 1;
        $headers = [
            'Content-Type' => $evidence->mime,
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=600',
            'Content-Disposition' => 'inline; filename="'.$evidence->filename().'"',
        ];

        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return new StreamedResponse(function () use ($disk, $evidence, $start, $length): void {
            $stream = $disk->readStream($evidence->path);

            if (! is_resource($stream)) {
                return;
            }

            if ($start > 0) {
                fseek($stream, $start);
            }

            $left = $length;

            while ($left > 0 && ! feof($stream)) {
                $chunk = fread($stream, (int) min(1024 * 256, $left));

                if ($chunk === false) {
                    break;
                }

                echo $chunk;
                $left -= strlen($chunk);
                flush();
            }

            fclose($stream);
        }, $status, $headers);
    }
}
