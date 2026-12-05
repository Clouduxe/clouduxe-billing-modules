<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * Makes data safe for a panel's module log: drops secrets by key (passwords, access hashes, tokens) and masks anything
 * that looks like a Clouduxe API token wherever it appears. Panels hand modules their server password in plain text,
 * so a module logs only what passed through here.
 */
final class Redactor
{
    public const MASK = '[redacted]';

    /** Keys whose values are never logged, compared without case, underscores or hyphens. */
    private const SECRET_KEYS = [
        'password', 'serverpassword', 'serveraccesshash', 'accesshash', 'apikey', 'apitoken', 'token', 'secret',
        'authorization', 'rootpassword', 'pass', 'passwd', 'hash', 'key', 'privatekey', 'clientsdetails',
    ];

    private const TOKEN_PATTERN = '/cxk_(?:live|test)_[A-Za-z0-9]+/';

    public static function scrub(mixed $data, int $depth = 0): mixed
    {
        if ($depth > 8) {
            return self::MASK;
        }
        if (is_string($data)) {
            return self::maskTokens($data);
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                if (is_string($k) && self::isSecretKey($k)) {
                    $out[$k] = self::MASK;
                    continue;
                }
                $out[$k] = self::scrub($v, $depth + 1);
            }
            return $out;
        }
        if (is_object($data)) {
            return '[' . get_class($data) . ']';
        }
        return $data;
    }

    public static function maskTokens(string $text): string
    {
        return (string) preg_replace(self::TOKEN_PATTERN, 'cxk_' . self::MASK, $text);
    }

    public static function isSecretKey(string $key): bool
    {
        $k = strtolower(str_replace(['_', '-'], '', $key));
        return in_array($k, self::SECRET_KEYS, true);
    }
}
