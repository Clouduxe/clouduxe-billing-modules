<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * The Idempotency-Key for one action on one panel service, derived from the panel's service id and the action:
 *
 *     cxm1.<panel>.<install>.<service id>.<action>.g<generation>
 *
 * The same logical request always gets the same key, so when its answer is lost (a timeout, a panel that crashed) and
 * the panel runs it again, the API answers the first outcome instead of ordering or charging twice.
 *
 * The generation is what makes the next request a new one. The API keeps a key for 48 hours and replays its stored
 * answer, so without it a suspend, unsuspend, suspend within two days would replay the first suspend and do nothing,
 * and a service terminated and created again would get the old order back. The generation of an action moves on only
 * once that action got a definite answer (LinkState::advance); a request whose outcome is unknown keeps its key.
 *
 * Keys fit the API's rule: 1 to 128 of A-Z a-z 0-9 _ . : -. A longer one is shortened with a hash of the whole key.
 */
final class IdempotencyKey
{
    public const PREFIX = 'cxm1';

    private const MAX = 128;

    public static function derive(PanelRef $ref, string $action, int $generation): string
    {
        if ($generation < 0) {
            throw new \InvalidArgumentException('A generation is never negative.');
        }
        $action = self::clean($action);
        if ($action === '') {
            throw new \InvalidArgumentException('An action name is required.');
        }
        $key = self::PREFIX . '.' . $ref->panel . '.' . $ref->installId . '.' . $ref->serviceId . '.' . $action . '.g' . $generation;
        if (strlen($key) <= self::MAX) {
            return $key;
        }
        // Keep a readable head, and a hash of the whole key so two long keys never collide.
        return substr($key, 0, self::MAX - 41) . '.' . hash('sha1', $key);
    }

    /** Keeps the characters the API allows in a key; anything else becomes a hyphen. */
    public static function clean(string $part): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9_:-]+/', '-', $part), '-');
    }

    public static function isValid(string $key): bool
    {
        return preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $key) === 1;
    }
}
