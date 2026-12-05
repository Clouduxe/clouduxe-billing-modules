<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * Server hostnames as the API takes them: RFC 1123 labels of 1 to 63 letters, digits and hyphens, no label starting or
 * ending with a hyphen, at least two labels, 253 characters in all, no trailing dot, and a last label holding a letter
 * (so it never looks like an IP address).
 */
final class Hostname
{
    private const PATTERN = '/\A(?=.{1,253}\z)(?=.*[A-Za-z][A-Za-z0-9-]*\z)[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+\z/';

    public static function isValid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }

    /**
     * The hostname for a new server: the name the customer entered when it is a valid hostname, else
     * "<prefix><panel service id>.<fallback domain>" (for example srv1042.servers.example.com).
     *
     * @throws ModuleException when neither gives a valid hostname
     */
    public static function choose(?string $entered, string $panelServiceId, ?string $fallbackDomain, string $prefix = 'srv'): string
    {
        $entered = strtolower(rtrim(trim((string) $entered), '.'));
        if ($entered !== '' && self::isValid($entered)) {
            return $entered;
        }
        $domain = strtolower(rtrim(trim((string) $fallbackDomain), '.'));
        $label = strtolower(IdempotencyKey::clean($prefix . $panelServiceId));
        $label = trim(str_replace(['_', ':'], '-', $label), '-');
        if ($domain !== '' && $label !== '') {
            $candidate = substr($label, 0, 63) . '.' . $domain;
            if (self::isValid($candidate)) {
                return $candidate;
            }
        }
        throw ModuleException::refused(
            'Clouduxe needs a full hostname such as server1.example.com. The customer entered none that is valid, and no valid hostname domain is set in the product settings.',
            'The hostname is not valid. Use a name such as server1.example.com.',
            'hostname_invalid',
        );
    }
}
