<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * Ties a module install to the panel's own address. A copy of a panel (a staging site, a restored backup) carries the
 * same install id, the same service ids and the same API token, so its cron would suspend and terminate live
 * customers' servers. The module records the address it first ran at; when the panel later runs at another address,
 * every change on Clouduxe is refused until an admin confirms that this panel moved (and is not a copy).
 * Reading is never refused.
 */
final class PanelAddress
{
    /** The address as compared: host and path, lower case, without scheme, "www." or a trailing slash. */
    public static function normalize(?string $url): string
    {
        $url = strtolower(trim((string) $url));
        $url = (string) preg_replace('#\A[a-z][a-z0-9+.-]*://#', '', $url);
        $url = (string) preg_replace('#[?\#].*\z#', '', $url);
        $url = (string) preg_replace('#\Awww\.#', '', $url);
        return rtrim($url, '/');
    }

    /**
     * Where this copy of the module runs, from facts a copy of the panel's database cannot carry: the machine's host
     * name, the module's own folder, and, where the system has one, a short hash of /etc/machine-id (most cloud
     * images make a new one for every new machine). A module adds it to the panel's own address.
     *
     * Empty when the machine gives no host name: the module then cannot tell itself from a copy, and pauses changes.
     *
     * @param ?string $host the host name; null reads the machine's (tests pass one)
     */
    public static function local(string $moduleDir, ?string $host = null): string
    {
        $host = strtolower(trim($host ?? (string) php_uname('n')));
        if ($host === '' || trim($moduleDir) === '') {
            return '';
        }
        $out = $host . ':' . $moduleDir;
        $machine = @file_get_contents('/etc/machine-id');
        if (is_string($machine) && trim($machine) !== '') {
            // "+", not "#": normalize() drops everything after a "#" or "?".
            $out .= '+' . substr(hash('sha256', trim($machine)), 0, 8);
        }
        return $out;
    }

    /**
     * Checks the current address against the recorded one, recording it the first time.
     *
     * @param string|null             $recorded the address recorded earlier, or null
     * @param string                  $current  the panel's address now; empty when the panel does not know it
     * @param \Closure(string): void  $record   records an address
     * @throws ModuleException when the address changed and has not been confirmed
     */
    public static function guard(?string $recorded, string $current, \Closure $record, string $confirmHow): void
    {
        $now = self::normalize($current);
        if ($now === '') {
            return;
        }
        $was = self::normalize($recorded);
        if ($was === '') {
            $record($now);
            return;
        }
        if ($was === $now) {
            return;
        }
        throw new ModuleException(
            'Clouduxe: changes are paused because this panel now runs at ' . $now . ', not at ' . $was . ' where the module was set up. A copy of a panel (staging, a restored backup) shares the API token and would change your live customers\' servers. If this is a copy, do not confirm: give it a test token instead. If this panel really moved, confirm it: ' . $confirmHow,
            ErrorCatalog::CUSTOMER_GENERIC,
            'cx_panel_moved',
        );
    }
}
