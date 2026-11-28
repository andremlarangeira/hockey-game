<?php

namespace App\Support;

use GdImage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final readonly class PublicShareImage
{
    /** @return array<string, string> */
    public static function headers(): array
    {
        return [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=300, s-maxage=300',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    public static function hasGd(): bool
    {
        return extension_loaded('gd');
    }

    public static function fallbackResponse(): Response
    {
        return response()->file(public_path('logo.png'), self::headers());
    }

    /**
     * @param  positive-int  $width
     * @param  positive-int  $height
     */
    public static function createCanvas(int $width = 1200, int $height = 630): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        if ($image === false)
        {
            throw new RuntimeException('Não foi possível criar a imagem de compartilhamento.');
        }

        return $image;
    }

    public static function color(string $hex, GdImage $image, string $fallback = '#166534'): int
    {
        $resolved = preg_match('/^#[0-9a-fA-F]{6}$/', $hex) === 1 ? $hex : $fallback;

        return self::allocateColor(
            $image,
            self::colorChannel((int) hexdec(substr($resolved, 1, 2))),
            self::colorChannel((int) hexdec(substr($resolved, 3, 2))),
            self::colorChannel((int) hexdec(substr($resolved, 5, 2))),
        );
    }

    /** @return int<0, 255> */
    public static function colorChannel(int $channel): int
    {
        return max(0, min(255, $channel));
    }

    /**
     * @param  int<0, 255>  $red
     * @param  int<0, 255>  $green
     * @param  int<0, 255>  $blue
     */
    public static function allocateColor(GdImage $image, int $red, int $green, int $blue): int
    {
        $color = imagecolorallocate($image, $red, $green, $blue);
        if ($color === false)
        {
            throw new RuntimeException('Não foi possível compor a imagem de compartilhamento.');
        }

        return $color;
    }

    public static function centerText(GdImage $image, string $text, int $center, int $y, int $font, int $color): void
    {
        $x = max(20, $center - intdiv(strlen($text) * imagefontwidth($font), 2));
        imagestring($image, $font, $x, $y, $text, $color);
    }

    public static function safeText(string $value, int $maxLength = 52): string
    {
        return substr(Str::ascii($value), 0, $maxLength);
    }

    public static function pngResponse(GdImage $image): Response
    {
        ob_start();
        imagepng($image);
        $contents = (string) ob_get_clean();
        imagedestroy($image);

        return response($contents, 200, self::headers());
    }
}
