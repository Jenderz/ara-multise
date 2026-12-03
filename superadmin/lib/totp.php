<?php

/**
 * ARA SUPER-ADMIN — TOTP 2FA NATIVO (RFC 6238, SIN DEPENDENCIAS)
 */

function saTotpGenerateSecret($length = 20)
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bytes = random_bytes($length);
    $secret = '';
    for ($i = 0; $i < $length; $i++) {
        $secret .= $alphabet[ord($bytes[$i]) & 31];
    }
    return $secret;
}

function saTotpBase32Decode($secret)
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', (string)$secret));
    $buffer = 0;
    $bitsLeft = 0;
    $output = '';

    for ($i = 0, $len = strlen($secret); $i < $len; $i++) {
        $val = strpos($alphabet, $secret[$i]);
        if ($val === false) continue;
        $buffer = ($buffer << 5) | $val;
        $bitsLeft += 5;
        if ($bitsLeft >= 8) {
            $bitsLeft -= 8;
            $output .= chr(($buffer >> $bitsLeft) & 0xFF);
        }
    }
    return $output;
}

function saTotpCodeForSlice($secret, $timeSlice)
{
    $key = saTotpBase32Decode($secret);
    $time = pack('N*', 0) . pack('N*', $timeSlice);
    $hash = hash_hmac('sha1', $time, $key, true);
    $offset = ord(substr($hash, -1)) & 0x0F;
    $part = substr($hash, $offset, 4);
    $value = unpack('N', $part)[1] & 0x7FFFFFFF;
    return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
}

function saTotpVerify($secret, $code, $window = 1)
{
    $cleanCode = preg_replace('/\D/', '', (string)$code);
    if (strlen($cleanCode) !== 6) return false;
    $currentSlice = intval(floor(time() / 30));
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(saTotpCodeForSlice($secret, $currentSlice + $i), $cleanCode)) {
            return true;
        }
    }
    return false;
}

function saTotpBuildUri($username, $secret, $issuer = 'ARA Master')
{
    $label = rawurlencode($issuer . ':' . $username);
    return "otpauth://totp/{$label}?secret=" . rawurlencode($secret) . "&issuer=" . rawurlencode($issuer) . "&digits=6&period=30";
}
