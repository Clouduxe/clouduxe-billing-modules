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
