<?php

namespace GP247\Core\Tests\Unit\Compat;

use GP247\Core\Support\ImageMetadata;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * An uploaded photo loses the place, the device and embedded copies, keeps its picture byte for
 * byte and how it must be turned; a damaged file is left alone.
 *
 * @aidlc-unit compat-foundation
 */
#[RequiresPhpExtension('gd')]
class ImageMetadataTest extends TestCase
{
    /** A TIFF block with an orientation and a GPS-looking text. */
    private function tiff(int $turn): string
    {
        return "II\x2A\0" . pack('V', 8) . pack('v', 2)
            . pack('vvVvv', 0x010F, 2, 4, 0x5A5A, 0) . pack('vvVvv', 0x0112, 3, 1, $turn, 0) . pack('V', 0) . 'GPS-10.7769-106.7009';
    }

    private function picture(string $type): string
    {
        $image = imagecreatetruecolor(40, 20);
        imagefilledrectangle($image, 0, 0, 19, 19, 0xCC2200);
        ob_start();
        match ($type) {
            'jpeg' => imagejpeg($image, null, 90),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 90),
        };

        return (string) ob_get_clean();
    }

    /** @return array<int, int> Colour of a few points. */
    private function points(string $bytes): array
    {
        $image = imagecreatefromstring($bytes);
        $this->assertNotFalse($image);

        return [imagesx($image), imagesy($image), imagecolorat($image, 5, 5), imagecolorat($image, 30, 10)];
    }

    private function jpegWith(string $extra): string
    {
        return "\xFF\xD8" . $extra . substr($this->picture('jpeg'), 2);
    }

    private function segment(int $marker, string $data): string
    {
        return "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data;
    }

    public function test_a_jpeg_keeps_its_picture_and_orientation_only(): void
    {
        $plain = $this->picture('jpeg');
        $photo = $this->jpegWith(
            $this->segment(0xE1, "Exif\0\0" . $this->tiff(6)) . $this->segment(0xE1, 'http://ns.adobe.com/xap/1.0/ XMP-GPS')
            . $this->segment(0xE2, "ICC_PROFILE\0\1\1colour") . $this->segment(0xE2, "MPF\0second") . $this->segment(0xED, 'Photoshop IPTC') . $this->segment(0xFE, 'ZZ comment')
        ) . $this->jpegWith($this->segment(0xE1, "Exif\0\0" . $this->tiff(1)));

        $clean = ImageMetadata::cleaned($photo);

        foreach (['GPS', 'XMP', 'MPF', 'IPTC', 'ZZ comment'] as $gone) {
            $this->assertStringNotContainsString($gone, $clean);
        }
        $this->assertStringContainsString('ICC_PROFILE', $clean, 'the colours stay right');
        $this->assertSame($this->points($plain), $this->points($clean));
        if (function_exists('exif_read_data')) {
            $exif = exif_read_data('data://image/jpeg;base64,' . base64_encode($clean));
            $this->assertSame(6, $exif['Orientation']);
            $this->assertArrayNotHasKey('Make', $exif);
        }
        $this->assertSame($clean, ImageMetadata::cleaned($clean), 'cleaning twice changes nothing');
    }

    public function test_a_jpeg_without_metadata_stays_a_valid_picture(): void
    {
        $plain = $this->picture('jpeg');

        $this->assertSame($this->points($plain), $this->points(ImageMetadata::cleaned($plain)));
    }

    public function test_a_png_loses_texts_and_place(): void
    {
        $plain = $this->picture('png');
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $photo = substr($plain, 0, 33) . $chunk('eXIf', $this->tiff(8)) . $chunk('tEXt', "Location\0GPS-10") . substr($plain, 33) . 'GPS-trailing';

        $clean = ImageMetadata::cleaned($photo);

        $this->assertStringNotContainsString('GPS', $clean);
        $this->assertStringContainsString('eXIf', $clean, 'orientation 8 is kept');
        $this->assertSame($this->points($plain), $this->points($clean));
    }

    public function test_a_webp_loses_exif_and_xmp_and_its_flags_agree(): void
    {
        if (!function_exists('imagewebp')) {
            $this->markTestSkipped('GD without WebP.');
        }
        $plain = $this->picture('webp');
        $body = substr($plain, 12);
        $chunk = fn (string $type, string $data) => $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\0" : '');
        if (!str_starts_with($body, 'VP8X')) {
            $body = $chunk('VP8X', "\x0C\0\0\0" . "\x27\0\0" . "\x13\0\0") . $body;
        }
        $body .= $chunk('EXIF', $this->tiff(1)) . $chunk('XMP ', 'XMP-GPS');
        $photo = 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body;

        $clean = ImageMetadata::cleaned($photo);

        $this->assertStringNotContainsString('GPS', $clean);
        $this->assertSame(0, ord($clean[20]) & 0x0C);
        $this->assertSame(strlen($clean) - 8, unpack('V', $clean, 4)[1]);
        $this->assertSame($this->points($plain), $this->points($clean));
    }

    public function test_a_damaged_file_or_another_format_is_left_alone(): void
    {
        $jpeg = $this->picture('jpeg');
        foreach ([substr($jpeg, 0, 60), "\xFF\xD8\xFF", substr($this->picture('png'), 0, 50), "RIFF\xFF\xFF\xFF\x7FWEBPVP8 ", 'GIF89a...', ''] as $bytes) {
            $this->assertNull(ImageMetadata::cleaned($bytes));
        }

        $path = tempnam(sys_get_temp_dir(), 'zzimg');
        file_put_contents($path, substr($jpeg, 0, 60));
        $this->assertFalse(ImageMetadata::strip($path));
        $this->assertSame(substr($jpeg, 0, 60), file_get_contents($path));
        file_put_contents($path, $this->jpegWith($this->segment(0xE1, "Exif\0\0" . $this->tiff(3))));
        $this->assertTrue(ImageMetadata::strip($path));
        $this->assertStringNotContainsString('GPS', (string) file_get_contents($path));
        unlink($path);
    }
}
