<?php

declare(strict_types=1);

namespace XPayEG\Payment\XPay;

/**
 * Redacts secrets and PII from log context before it is written. Redaction happens once, at
 * write time, never per call site and never at display time — anything that lands on disk is
 * already safe to paste into a support ticket. Two tiers, plus a value-shape scrub so a secret
 * under an unexpected key name is still caught. Conservative on purpose: a false positive is
 * acceptable, a false negative is not. Never mutates its input.
 */
class Redactor
{
    /**
     * Recursion cap so a pathological payload cannot make redaction run away.
     */
    public const MAX_DEPTH = 10;

    /**
     * Keys whose value is fully masked wherever they appear, compared case-insensitively. Exact
     * match on the key name, not a pattern. Includes this module's own configuration field
     * names, both the bare form and the form its storage prefixes them with.
     *
     * @var string[]
     */
    private const SECRET_KEYS = [
        'api_key',
        'test_api_key',
        'live_api_key',
        'restricted_key',
        'publishable_key',
        'test_webhook_secret',
        'live_webhook_secret',
        'webhook_secret',
        'x-api-key',
        'apikey',
        'secret',
        'secret_key',
        'clientsecret',
        'client_secret',
        'authorization',
        'cookie',
        'set-cookie',
        'password',
        'pass',
        'token',
        'access_token',
        'refresh_token',
        'code_verifier',
        // The Connect token response's own names for the keys it mints.
        'xpay_restricted_key',
        'xpay_publishable_key',
        'card_number',
        'cardnumber',
        'pan',
        'cvv',
        'cvc',
        'card_cvv',
        'security_code',
        'xpayeg_restricted_key',
        'xpayeg_publishable_key',
        'xpayeg_webhook_secret',
        'xpayeg_test_restricted_key',
        'xpayeg_live_restricted_key',
        'xpayeg_test_publishable_key',
        'xpayeg_live_publishable_key',
    ];

    /**
     * Keys whose value keeps its last four characters for traceability.
     *
     * @var string[]
     */
    private const PII_KEYS = [
        'email',
        'billing_email',
        'phone',
        'phone_number',
        'billing_phone',
        'name',
        'first_name',
        'last_name',
        'billing_first_name',
        'billing_last_name',
        'billing_data',
        'customerdetails',
        'address',
        'billing_address',
        'shipping_address',
        'order_key',
        // The address fields of a customer, as the session body names them.
        'line1',
        'line2',
        'city',
        'state',
        'postalcode',
        'country',
        // The addresses a receipt or a refund notice is sent to, and the network address and
        // place a charge was made from, as the response bodies name them.
        'receiptemail',
        'instructionsemail',
        'emailsentto',
        'ipaddress',
        'cityname',
        'regionname',
        'regioncode',
        'countryname',
        'countrycode',
    ];

    /**
     * Recursively redact a context value. Returns a new value; never mutates the input.
     *
     * @param mixed $value Log context.
     * @param int   $depth Internal recursion counter.
     *
     * @return mixed
     */
    public static function redact($value, int $depth = 0)
    {
        if ($depth > self::MAX_DEPTH) {
            return '[TRUNCATED:depth]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $lower = is_string($k) ? strtolower($k) : $k;
                if (is_string($lower) && in_array($lower, self::SECRET_KEYS, true)) {
                    $out[$k] = self::maskSecret($v);
                } elseif (is_string($lower) && in_array($lower, self::PII_KEYS, true)) {
                    $out[$k] = self::maskPii($v, $depth + 1);
                } else {
                    $out[$k] = self::redact($v, $depth + 1);
                }
            }
            return $out;
        }
        if (is_string($value)) {
            return self::scrubString($value);
        }
        return $value;
    }

    /**
     * A fixed marker plus a length hint: confirms "the field was set" without leaking it.
     *
     * @param mixed $value
     */
    public static function maskSecret($value): string
    {
        if (!is_scalar($value)) {
            return '[REDACTED]';
        }
        $len = strlen((string) $value);
        return 0 === $len ? '[empty]' : '[REDACTED:' . $len . 'b]';
    }

    /**
     * Last-four mask, so one customer stays traceable through a flow.
     *
     * @param mixed $value PII value (arrays recurse through redact()).
     * @param int   $depth Recursion depth carried from redact().
     *
     * @return mixed
     */
    public static function maskPii($value, int $depth = 0)
    {
        if (is_array($value)) {
            return self::redact($value, $depth);
        }
        if (!is_scalar($value)) {
            return '[REDACTED]';
        }
        $str = (string) $value;
        $len = strlen($str);
        if (0 === $len) {
            return '';
        }
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        return str_repeat('*', $len - 4) . substr($str, -4);
    }

    /**
     * Scrubs free-form strings for embedded secrets.
     *
     * PAN-shaped digit runs (the value-shape backstop), bearer tokens, and `api_key=`
     * fragments.
     *
     * @param string $str Free-form log text.
     */
    public static function scrubString(string $str): string
    {
        $str = (string) preg_replace_callback(
            '/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/',
            static function (array $m): string {
                $digits = (string) preg_replace('/\D/', '', $m[0]);
                if (strlen($digits) < 13) {
                    return $m[0];
                }
                return '****-****-****-' . substr($digits, -4);
            },
            $str
        );

        $str = (string) preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1[REDACTED]', $str);
        $str = (string) preg_replace('/(x-api-key["\']?\s*[:=]\s*["\']?)[^"\'\s,&}]+/i', '$1[REDACTED]', $str);
        $str = (string) preg_replace('/(api_key["\']?\s*[:=]\s*["\']?)[^"\'\s,&}]+/i', '$1[REDACTED]', $str);
        $str = (string) preg_replace('/((?:sk|rk|pk)_(?:live|test)_)[A-Za-z0-9]+/', '$1[REDACTED]', $str);
        $str = (string) preg_replace('/(whsec_)[A-Za-z0-9_\-]+/', '$1[REDACTED]', $str);

        return $str;
    }
}
