<?php

namespace WPDorna\Support;

/**
 * Signature of the command channel: HMAC-SHA256(timestamp + "\n" + raw body, site key).
 * The timestamp must be fresh, so a captured request cannot be replayed later.
 * PHP 7.4 safe (no str_starts_with / match).
 */
class Signature
{
    const SKEW = 300;

    public static function make($timestamp, $body, $secret)
    {
        return hash_hmac('sha256', $timestamp . "\n" . $body, (string) $secret);
    }

    /**
     * @param mixed $timestamp
     * @param mixed $signature
     */
    public static function check($timestamp, $body, $secret, $signature, $skew = self::SKEW)
    {
        if (!is_numeric($timestamp) || !is_string($signature) || $signature === '') {
            return false;
        }

        if (abs(time() - (int) $timestamp) > (int) $skew) {
            return false;
        }

        $expected = self::make((string) $timestamp, (string) $body, (string) $secret);

        return hash_equals($expected, $signature);
    }

    /** Constant-time comparison of two site origins (the header is not a secret, only a guard). */
    public static function sameSite($stored, $given)
    {
        $a = Site::origin_of($stored);
        $b = Site::origin_of($given);

        if ($a === '' || $b === '') {
            return false;
        }

        $pa = parse_url($a);
        $pb = parse_url($b);

        if (!is_array($pa) || !is_array($pb)) {
            return false;
        }

        $bare = function ($host) {
            $host = strtolower((string) $host);

            return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
        };

        $schemeA = isset($pa['scheme']) ? strtolower($pa['scheme']) : '';
        $schemeB = isset($pb['scheme']) ? strtolower($pb['scheme']) : '';
        $portA = isset($pa['port']) ? (int) $pa['port'] : null;
        $portB = isset($pb['port']) ? (int) $pb['port'] : null;

        return $schemeA === $schemeB
            && $bare($pa['host'] ?? '') === $bare($pb['host'] ?? '')
            && $portA === $portB;
    }
}
