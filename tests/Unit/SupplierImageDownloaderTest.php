<?php

namespace Tests\Unit;

use App\Services\SupplierImporter\ImageDownloader;
use Tests\TestCase;

class SupplierImageDownloaderTest extends TestCase
{
    public function test_prefers_the_high_resolution_icecat_image_url(): void
    {
        $downloader = new ImageDownloader();

        $this->assertSame(
            'https://images.example.test/high.jpg',
            $downloader->sourceUrl([
                'data' => [
                    'Image' => [
                        'HighPic' => 'https://images.example.test/high.jpg',
                        'Pic' => 'https://images.example.test/standard.jpg',
                    ],
                ],
            ])
        );
    }

    public function test_rejects_images_over_the_source_pixel_limit_before_decoding(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/r9sAAAAASUVORK5CYII=', true);
        $largePng = substr_replace($png, pack('N2', 4001, 1000), 16, 8);

        $downloader = new class($largePng) extends ImageDownloader {
            public function __construct(private string $body) {}

            protected function httpGet(string $url): ?string
            {
                return $this->body;
            }
        };

        $this->assertNull($downloader->fetch([
            'data' => ['Image' => ['HighPic' => 'https://example.test/large.png']],
        ]));
    }
}
