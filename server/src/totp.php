<?php
declare(strict_types=1);

/** RFC 6238 TOTP (SHA-1, 30s, 6 digits) for admin 2FA. No dependencies. */

function totp_base32_decode(string $secret): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
    $bits = 0; $value = 0; $out = '';
    foreach (str_split($secret) as $ch) {
        $value = ($value << 5) | strpos($alphabet, $ch);
        $bits += 5;
        if ($bits >= 8) { $out .= chr(($value >> ($bits - 8)) & 0xFF); $bits -= 8; }
    }
    return $out;
}

function totp_code_at(string $secret, int $counter): string
{
    $key = totp_base32_decode($secret);
    $bin = pack('J', $counter);
    $hash = hash_hmac('sha1', $bin, $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $code = ((ord($hash[$offset]) & 0x7F) << 24)
        | (ord($hash[$offset + 1]) << 16)
        | (ord($hash[$offset + 2]) << 8)
        | ord($hash[$offset + 3]);
    return str_pad((string)($code % 1000000), 6, '0', STR_PAD_LEFT);
}

function totp_verify(string $secret, string $code): bool
{
    return totp_verify_counter($secret, $code) !== null;
}

/** Like totp_verify but returns the matched time-step counter, so the
 *  caller can persist it and reject replays of the same code. */
function totp_verify_counter(string $secret, string $code): ?int
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== 6 || $secret === '') return null;
    $counter = intdiv(time(), 30);
    foreach ([$counter - 1, $counter, $counter + 1] as $c) {
        if (hash_equals(totp_code_at($secret, $c), $code)) return $c;
    }
    return null;
}

function totp_generate_secret(): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = '';
    foreach (str_split(random_bytes(20)) as $b) $secret .= $alphabet[ord($b) % 32];
    return $secret;
}

function totp_otpauth_uri(string $secret, string $account): string
{
    return 'otpauth://totp/' . rawurlencode('Nur al-Sadaqa:' . $account)
        . '?secret=' . $secret . '&issuer=' . rawurlencode('Nur al-Sadaqa')
        . '&algorithm=SHA1&digits=6&period=30';
}
