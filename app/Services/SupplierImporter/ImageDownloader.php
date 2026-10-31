<?php
namespace App\Services\SupplierImporter;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageDownloader
{
    public function download(array $details): ?string
    {
        $general = \Illuminate\Support\Arr::get($details, 'data.GeneralInfo', []);
        $image   = \Illuminate\Support\Arr::get($general, 'Image', '');

        if (!$image) {
            return null;
        }

        $response = file_get_contents($image);
        if ($response === false) {
            return null;
        }

        $temp = tmpfile();
        fwrite($temp, $response);
        $mime = mime_content_type($temp);
        if (!Str::startsWith($mime, 'image/')) {
            fclose($temp);
            return null;
        }

        $ext = strtolower(pathinfo($image, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif'])) {
            $ext = 'jpg';
        }

        $filename = 'components/' . Str::slug($details['gtin']) . '.' . $ext;
        Storage::disk('public')->put($filename, stream_get_contents($temp));
        fclose($temp);

        return Storage::disk('public')->url($filename);
    }
}
