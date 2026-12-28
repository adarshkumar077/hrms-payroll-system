<?php

namespace App\Services\Auth;

use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use PragmaRX\Google2FA\Google2FA;

/**
 * RFC 6238 TOTP compatible with otplib's defaults used by Node (SHA-1, 6 digits, 30 s step,
 * base32 secret, epochTolerance 0 = current step only). Secrets created by either backend verify
 * on the other.
 */
final class Totp
{
    public const ISSUER = 'EITF HRMS';

    private static function engine(): Google2FA
    {
        $g = new Google2FA;
        $g->setWindow(0);

        return $g;
    }

    /** 20 random bytes as base32 (32 chars), the otplib v13 default. */
    public static function generateSecret(): string
    {
        return self::engine()->generateSecretKey(32);
    }

    public static function generate(string $secret, ?int $timestamp = null): string
    {
        $g = self::engine();

        return $timestamp === null ? $g->getCurrentOtp($secret) : $g->oathTotp($secret, intdiv($timestamp, 30));
    }

    public static function verify(string $token, string $secret): bool
    {
        try {
            if (! preg_match('/^\d{6}$/', $token)) {
                return false;
            }

            return self::engine()->verifyKey($secret, $token, 0) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function uri(string $label, string $secret): string
    {
        return 'otpauth://totp/'.rawurlencode(self::ISSUER).':'.rawurlencode($label)
            .'?secret='.$secret.'&issuer='.rawurlencode(self::ISSUER).'&algorithm=SHA1&digits=6&period=30';
    }

    /** PNG data URL like qrcode's toDataURL (GD, no Imagick needed). */
    public static function qrDataUrl(string $data): string
    {
        $options = new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => true,
            'scale' => 4,
        ]);

        return (new QRCode($options))->render($data);
    }
}
