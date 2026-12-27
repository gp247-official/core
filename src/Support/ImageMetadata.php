<?php

namespace GP247\Core\Support;

/**
 * Removes what a camera writes into a photo — place, device, serial number, date, embedded
 * preview — from JPEG, PNG and WebP files, and keeps how the picture must be turned.
 *
 * WHY on the bytes: the picture itself is not decoded and compressed again, so there is no loss
 * of quality and no image extension is needed. A file that cannot be read with certainty is left
 * exactly as it was.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-uploaded-image-no-location
 * @aidlc-adr compat-foundation_uploaded-image-metadata
 */
final class ImageMetadata
{
    /** Larger files are left alone: they would be read into memory whole. */
    private const MAX_BYTES = 40 * 1024 * 1024;

    /**
     * Clean a file on the local disk.
     *
     * @param string $path Absolute path.
     * @return bool Whether the file changed.
     */
    public static function strip(string $path): bool
    {
        try {
            if (!is_file($path) || filesize($path) > self::MAX_BYTES) {
                return false;
            }
            $bytes = (string) file_get_contents($path);
            $clean = self::cleaned($bytes);
            if ($clean === null || $clean === $bytes) {
                return false;
            }
            // Written beside it first, so a full disk cannot leave half a picture.
            $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($temporary, $clean) !== strlen($clean)) {
                @unlink($temporary);

                return false;
            }
            @chmod($temporary, fileperms($path) & 0777);
            if (!@rename($temporary, $path)) {
                @unlink($temporary);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            gp247_report('[gp247 image] ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param string $bytes A whole image file.
     * @return string|null The file without its metadata; null when it is not a format handled here or is damaged.
     */
    public static function cleaned(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::jpeg($bytes),
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::png($bytes),
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => self::webp($bytes),
            default => null,
        };
    }

    /**
     * @param string $bytes
     * @return string|null
     */
    private static function jpeg(string $bytes): ?string
    {
        $length = strlen($bytes);
        $head = '';
        $body = '';
        $turn = 1;
        $at = 2;
        while (true) {
            if ($at + 2 > $length || $bytes[$at] !== "\xFF") {
                return null;
            }
            $marker = ord($bytes[$at + 1]);
            if ($marker === 0xFF) {
                $at++;
                continue;
            }
            if ($marker === 0xD9) {
                break;
            }
            if ($at + 4 > $length) {
                return null;
            }
            $size = unpack('n', $bytes, $at + 2)[1];
            if ($size < 2 || $at + 2 + $size > $length) {
                return null;
            }
            $segment = substr($bytes, $at, $size + 2);
            $data = substr($segment, 4);
            $at += $size + 2;
            if ($marker === 0xE1 && str_starts_with($data, "Exif\0\0")) {
                $turn = self::orientation(substr($data, 6));
                continue;
            }
            // Kept: JFIF, colour profile, Adobe colour transform. Everything else an application
            // may write (XMP, IPTC, embedded previews, comments) goes.
            $application = ($marker >= 0xE0 && $marker <= 0xEF) || $marker === 0xFE;
            if ($application && $marker !== 0xE0 && $marker !== 0xEE && !($marker === 0xE2 && str_starts_with($data, "ICC_PROFILE\0"))) {
                continue;
            }
            if ($marker === 0xE0 && $body === '') {
                $head .= $segment;
                continue;
            }
            $body .= $segment;
            if ($marker === 0xDA) {
                // The picture data runs up to the next marker that is not a restart or an escaped FF.
                if (preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $next, PREG_OFFSET_CAPTURE, $at) !== 1) {
                    return null;
                }
                $body .= substr($bytes, $at, $next[0][1] - $at);
                $at = $next[0][1];
            }
        }
        if ($body === '') {
            return null;
        }
        $exif = '';
        if ($turn !== 1) {
            $tiff = "Exif\0\0" . self::orientationOnly($turn);
            $exif = "\xFF\xE1" . pack('n', strlen($tiff) + 2) . $tiff;
        }

        // Nothing after the end marker: phones append a second picture or a clip there.
        return "\xFF\xD8" . $head . $exif . $body . "\xFF\xD9";
    }

    /**
     * @param string $bytes
     * @return string|null
     */
    private static function png(string $bytes): ?string
    {
        $out = substr($bytes, 0, 8);
        $turn = 1;
        for ($at = 8; $at + 12 <= strlen($bytes); $at += $size + 12) {
            $size = unpack('N', $bytes, $at)[1];
            $type = substr($bytes, $at + 4, 4);
            if ($at + 12 + $size > strlen($bytes)) {
                return null;
            }
            if ($type === 'eXIf') {
                $turn = self::orientation(substr($bytes, $at + 8, $size));
            } elseif (!in_array($type, ['tEXt', 'zTXt', 'iTXt', 'tIME'], true)) {
                if ($type === 'IDAT' && $turn !== 1) {
                    $data = 'eXIf' . self::orientationOnly($turn);
                    $out .= pack('N', strlen($data) - 4) . $data . pack('N', crc32($data));
                    $turn = 1;
                }
                $out .= substr($bytes, $at, $size + 12);
            }
            if ($type === 'IEND') {
                return $out;
            }
        }

        return null;
    }

    /**
     * @param string $bytes
     * @return string|null
     */
    private static function webp(string $bytes): ?string
    {
        $end = 8 + unpack('V', $bytes, 4)[1];
        if ($end > strlen($bytes)) {
            return null;
        }
        $chunks = '';
        $turn = 1;
        for ($at = 12; $at + 8 <= $end; $at += 8 + $size + ($size % 2)) {
            $type = substr($bytes, $at, 4);
            $size = unpack('V', $bytes, $at + 4)[1];
            if ($at + 8 + $size > $end) {
                return null;
            }
            $data = substr($bytes, $at + 8, $size);
            if ($type === 'EXIF') {
                $turn = self::orientation(str_starts_with($data, "Exif\0\0") ? substr($data, 6) : $data);
            } elseif ($type !== 'XMP ') {
                $chunks .= $type . pack('V', $size) . $data . ($size % 2 ? "\0" : '');
            }
        }
        if ($turn !== 1) {
            $exif = self::orientationOnly($turn);
            $chunks .= 'EXIF' . pack('V', strlen($exif)) . $exif;
        }
        if (str_starts_with($chunks, 'VP8X')) {
            // The flags must say which of the two parts are still there.
            $chunks[8] = chr((ord($chunks[8]) & ~0x0C) | ($turn !== 1 ? 0x08 : 0));
        }

        return 'RIFF' . pack('V', strlen($chunks) + 4) . 'WEBP' . $chunks;
    }

    /**
     * How the picture must be turned (EXIF orientation, 1 = as it is).
     *
     * @param string $tiff
     * @return int 1 to 8.
     */
    private static function orientation(string $tiff): int
    {
        if (strlen($tiff) < 14) {
            return 1;
        }
        $little = str_starts_with($tiff, 'II');
        [$short, $long] = $little ? ['v', 'V'] : ['n', 'N'];
        $directory = unpack($long, $tiff, 4)[1];
        if ($directory + 2 > strlen($tiff)) {
            return 1;
        }
        $entries = unpack($short, $tiff, $directory)[1];
        for ($i = 0; $i < $entries && $directory + 14 + $i * 12 <= strlen($tiff); $i++) {
            $entry = $directory + 2 + $i * 12;
            if (unpack($short, $tiff, $entry)[1] === 0x0112) {
                $value = unpack($short, $tiff, $entry + 8)[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /**
     * An EXIF block holding the orientation and nothing else.
     *
     * @param int $turn
     * @return string
     */
    private static function orientationOnly(int $turn): string
    {
        return "MM\0\x2A" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $turn, 0) . pack('N', 0);
    }
}
