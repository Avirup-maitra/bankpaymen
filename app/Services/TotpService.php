<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

class TotpService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const PERIOD = 30;

    public const DIGITS = 6;

    public const WINDOW = 1;

    /**
     * Generate a cryptographically random Base32-encoded TOTP secret (160 bits / 32 chars).
     */
    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes(max(20, $bytes)));
    }

    /**
     * Compute the 6-digit RFC 6238 TOTP code for a given Base32 secret and Unix timestamp.
     */
    public static function codeForTimestamp(string $base32Secret, int $timestamp): string
    {
        $key = self::base32Decode($base32Secret);
        $counter = intdiv($timestamp, self::PERIOD);
        $binaryCounter = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
        $hash = hash_hmac('sha1', $binaryCounter, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Verify a TOTP code against a secret with ±1 step drift tolerance.
     * Returns the matched time-step integer on success, or null on failure.
     */
    public static function verifyCode(string $base32Secret, string $inputCode, ?int $timestamp = null): ?int
    {
        $code = preg_replace('/\s+/', '', trim($inputCode));
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $now = $timestamp ?? time();
        $baseStep = intdiv($now, self::PERIOD);

        for ($delta = -self::WINDOW; $delta <= self::WINDOW; $delta++) {
            $step = $baseStep + $delta;
            $expected = self::codeForTimestamp($base32Secret, $step * self::PERIOD);
            if (hash_equals($expected, $code)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * Verify a TOTP code for a specific user and reject replayed codes within the same time window.
     */
    public static function verifyForUser(User $user, string $secret, string $inputCode, ?int $timestamp = null): bool
    {
        $matchedStep = self::verifyCode($secret, $inputCode, $timestamp);
        if ($matchedStep === null) {
            return false;
        }

        $replayKey = "mfa_step:{$user->id}:{$matchedStep}";
        // Cache::add returns false if this exact time-step was already accepted for this user.
        return Cache::add($replayKey, 1, now()->addSeconds(self::PERIOD * (self::WINDOW * 2 + 2)));
    }

    /**
     * Build standard otpauth:// URI compatible with Google Authenticator, Microsoft Authenticator, Aegis, etc.
     */
    public static function provisioningUri(User $user, string $secret): string
    {
        $issuer = (string) config('app.name', 'Bank Payment Portal');
        $account = $user->employee_no ?: ($user->email ?: 'user-'.$user->id);
        $label = rawurlencode($issuer.':'.$account);

        return sprintf(
            'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            $label,
            rawurlencode($secret),
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD
        );
    }

    /**
     * Generate 8 unambiguous single-use recovery codes (plaintext + hashed array for storage).
     *
     * @return array{plain: list<string>, hashed: list<string>}
     */
    public static function generateRecoveryCodes(int $count = 8): array
    {
        $plain = [];
        $hashed = [];
        $max = strlen(self::RECOVERY_ALPHABET) - 1;

        for ($i = 0; $i < $count; $i++) {
            $partA = '';
            $partB = '';
            for ($j = 0; $j < 4; $j++) {
                $partA .= self::RECOVERY_ALPHABET[random_int(0, $max)];
                $partB .= self::RECOVERY_ALPHABET[random_int(0, $max)];
            }
            $code = $partA.'-'.$partB;
            $plain[] = $code;
            $hashed[] = Hash::make($code);
        }

        return ['plain' => $plain, 'hashed' => $hashed];
    }

    /**
     * Verify and consume a single-use recovery code from the user's hashed list.
     */
    public static function consumeRecoveryCode(User $user, string $input): bool
    {
        $normalized = strtoupper(preg_replace('/\s+/', '', trim($input)));
        if (strlen($normalized) === 8 && ! str_contains($normalized, '-')) {
            $normalized = substr($normalized, 0, 4).'-'.substr($normalized, 4, 4);
        }

        $hashes = $user->mfa_recovery_codes ?? [];
        if (! is_array($hashes) || empty($hashes)) {
            return false;
        }

        foreach ($hashes as $idx => $hash) {
            if (is_string($hash) && Hash::check($normalized, $hash)) {
                unset($hashes[$idx]);
                $user->forceFill(['mfa_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    public static function base32Encode(string $binary): string
    {
        $bits = '';
        $len = strlen($binary);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($binary[$i])), 8, '0', STR_PAD_LEFT);
        }

        $output = '';
        foreach (str_split($bits, 5) as $chunk) {
            $output .= self::BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $output;
    }

    public static function base32Decode(string $encoded): string
    {
        $cleaned = strtoupper(preg_replace('/[^A-Z2-7]/', '', $encoded));
        $bits = '';
        $len = strlen($cleaned);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $cleaned[$i]);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        $binary = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $binary .= chr(bindec($byte));
            }
        }

        return $binary;
    }
}
