<?php
namespace App\Services\SupplierImporter;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

class ImageDownloader
{
    private const MAX_DOWNLOAD_BYTES = 12 * 1024 * 1024;
    private const MAX_SOURCE_PIXELS = 4_000_000;
    private const IMAGE_PATHS = ['data.Image.HighPic', 'data.Image.Pic', 'data.Image.Pic500x500'];

    public function sourceUrl(array $details): ?string
    {
        return $this->imageSource($details)['url'] ?? null;
    }

    /**
     * @return array{url: string, path: string}|null
     */
    private function imageSource(array $details): ?array
    {
        foreach (self::IMAGE_PATHS as $path) {
            $url = Arr::get($details, $path);
            if (is_string($url) && trim($url) !== '') {
                return ['url' => trim($url), 'path' => $path];
            }
        }

        return null;
    }

    /**
     * Fetch, validate and resize the Icecat image for a datasheet.
     *
     * Returns the path to a temporary JPEG file on success, or null when no
     * usable image could be obtained. The caller is responsible for moving the
     * temp file into its final location and deleting it on failure.
     */
    public function fetch(array $details): ?string
    {
        $imageSource = $this->imageSource($details);
        if ($imageSource === null) {
            return null;
        }

        if ($imageSource['path'] !== self::IMAGE_PATHS[0]) {
            Log::warning('Using lower-resolution Icecat image fallback.', [
                'preferred_path' => self::IMAGE_PATHS[0],
                'fallback_path' => $imageSource['path'],
            ]);
        }

        $body = $this->httpGet($imageSource['url']);
        if ($body === null || $body === '') {
            return null;
        }

        $info = @getimagesizefromstring($body);
        if ($info === false || empty($info['mime']) || ! str_starts_with($info['mime'], 'image/')) {
            return null;
        }

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_SOURCE_PIXELS) {
            return null;
        }

        $src = @imagecreatefromstring($body);
        unset($body);
        if ($src === false) {
            return null;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $max = 1000;
        if ($w <= 0 || $h <= 0) {
            imagedestroy($src);
            return null;
        }

        if ($w > $max || $h > $max) {
            $ratio = min($max / $w, $max / $h);
            $nw = (int) round($w * $ratio);
            $nh = (int) round($h * $ratio);
        } else {
            $nw = $w;
            $nh = $h;
        }
        if ($nw < 1) $nw = 1;
        if ($nh < 1) $nh = 1;

        $dst = imagecreatetruecolor($nw, $nh);
        // preserve transparency as white background
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        $tmp = tempnam(sys_get_temp_dir(), 'img_');
        if ($tmp === false) {
            imagedestroy($src);
            imagedestroy($dst);
            return null;
        }
        $tmp .= '.jpg';
        $ok = imagejpeg($dst, $tmp, 85);
        imagedestroy($src);
        imagedestroy($dst);

        if (! $ok || ! is_file($tmp) || filesize($tmp) < 100) {
            @unlink($tmp);
            return null;
        }
        return $tmp;
    }

    protected function httpGet(string $url): ?string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        $body = '';
        $bytes = 0;
        $maxBytes = self::MAX_DOWNLOAD_BYTES;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'pc-builder-importer/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$bytes, $maxBytes): int {
                $length = strlen($chunk);
                if ($bytes + $length > $maxBytes) {
                    return 0;
                }
                $body .= $chunk;
                $bytes += $length;
                return $length;
            },
        ]);
        $result = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($result === false || $bytes === 0 || $code < 200 || $code >= 300) {
            return null;
        }
        return $body;
    }
}
