<?php

namespace App\Services;

use Illuminate\Support\Facades\Session;

class LoginCaptcha
{
    public const SESSION_KEY = 'login_captcha';
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const LENGTH = 6;
    private const TTL_MINUTES = 10;

    public static function generate(): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        Session::put(self::SESSION_KEY, [
            'hash' => self::hash($code),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->timestamp,
        ]);

        return $code;
    }

    public static function verifyAndConsume(?string $input): bool
    {
        $stored = Session::pull(self::SESSION_KEY);
        if (! is_array($stored) || empty($stored['hash']) || empty($stored['expires_at'])) {
            return false;
        }
        if (now()->timestamp > (int) $stored['expires_at']) {
            return false;
        }

        $normalized = strtoupper(preg_replace('/\s+/', '', (string) $input));
        if (strlen($normalized) !== self::LENGTH) {
            return false;
        }

        return hash_equals((string) $stored['hash'], self::hash($normalized));
    }

    public static function svg(string $code): string
    {
        $width = 200;
        $height = 54;
        $colors = ['#155e53', '#1e3a5f', '#3b2f63', '#7c2d12', '#1f4e5f', '#2c3e50'];
        $noiseColors = ['#cbd5e1', '#b6d5cf', '#d1d5db', '#bfdbfe'];

        $elements = [];
        for ($i = 0; $i < 6; $i++) {
            $x1 = random_int(0, 40);
            $y1 = random_int(4, $height - 4);
            $x2 = random_int($width - 40, $width);
            $y2 = random_int(4, $height - 4);
            $c = $noiseColors[random_int(0, count($noiseColors) - 1)];
            $sw = random_int(1, 2);
            $elements[] = sprintf('<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="%d" opacity="0.8"/>', $x1, $y1, $x2, $y2, $c, $sw);
        }

        for ($i = 0; $i < 24; $i++) {
            $cx = random_int(4, $width - 4);
            $cy = random_int(4, $height - 4);
            $r = random_int(1, 2);
            $c = $noiseColors[random_int(0, count($noiseColors) - 1)];
            $elements[] = sprintf('<circle cx="%d" cy="%d" r="%d" fill="%s" opacity="0.7"/>', $cx, $cy, $r, $c);
        }

        $chars = str_split($code);
        $step = ($width - 28) / max(1, count($chars));
        foreach ($chars as $idx => $char) {
            if (! str_contains(self::ALPHABET, $char)) {
                continue;
            }
            $x = (int) round(18 + $idx * $step + random_int(-2, 2));
            $y = random_int(34, 41);
            $angle = random_int(-18, 18);
            $fontSize = random_int(24, 29);
            $color = $colors[random_int(0, count($colors) - 1)];
            $elements[] = sprintf(
                '<text x="%d" y="%d" font-family="ui-monospace, Menlo, Monaco, Consolas, monospace" font-size="%d" font-weight="800" fill="%s" transform="rotate(%d %d %d)">%s</text>',
                $x,
                $y,
                $fontSize,
                $color,
                $angle,
                $x + 7,
                $y - 8,
                $char
            );
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-label="Security captcha">'
            .'<rect width="100%%" height="100%%" rx="6" fill="#f1f5f9" stroke="#cbd5e1" stroke-width="1"/>'
            .'%s</svg>',
            $width,
            $height,
            $width,
            $height,
            implode('', $elements)
        );
    }

    private static function hash(string $normalizedCode): string
    {
        return hash_hmac('sha256', $normalizedCode, (string) config('app.key'));
    }
}
