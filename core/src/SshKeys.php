<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * The SSH key ids a product installs for root on reinstall: ids from your Clouduxe SSH key library, set by you in the
 * product settings (never by your customer). A reinstall with a key sets no root password on Linux, so nothing is left
 * that only the API could read; without a key the module offers no reinstall at all.
 */
final class SshKeys
{
    public const MAX = 10;

    /**
     * Reads a product setting: ids separated by commas, spaces or new lines. Empty means no keys.
     *
     * @return list<string>
     * @throws ModuleException when an entry is not a key id, or there are more than MAX
     */
    public static function parse(?string $setting): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim((string) $setting)) ?: [] as $id) {
            if ($id === '') {
                continue;
            }
            $id = strtolower($id);
            if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $id) !== 1) {
                throw ModuleException::configuration('The SSH key setting holds "' . substr($id, 0, 40) . '", which is not a key id. Copy the key ids from your Clouduxe SSH key library, separated by commas.');
            }
            $out[$id] = true;
        }
        if (count($out) > self::MAX) {
            throw ModuleException::configuration('The SSH key setting holds more than ' . self::MAX . ' key ids. Keep at most ' . self::MAX . '.');
        }
        return array_keys($out);
    }

    /** Whether a product setting holds at least one key id, and nothing that is not one. */
    public static function isSet(?string $setting): bool
    {
        try {
            return self::parse($setting) !== [];
        } catch (ModuleException) {
            return false;
        }
    }
}
