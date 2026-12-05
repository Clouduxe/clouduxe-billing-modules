<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/** Maps a panel's billing cycle name to Clouduxe's cycle in months. */
final class BillingCycle
{
    private const NAMES = [
        'monthly' => 1,
        'month' => 1,
        'quarterly' => 3,
        'semiannually' => 6,
        'semi-annually' => 6,
        'semi_annually' => 6,
        'semiannual' => 6,
        'annually' => 12,
        'annual' => 12,
        'yearly' => 12,
        'year' => 12,
        'biennially' => 24,
        'biennial' => 24,
        'triennially' => 36,
        'triennial' => 36,
    ];

    /** The months for a cycle name ("Monthly", "Semi-Annually", ...), or null when Clouduxe has no such cycle. */
    public static function months(?string $name): ?int
    {
        $key = strtolower(trim((string) $name));
        return self::NAMES[$key] ?? null;
    }

    /**
     * The cycle to order: a fixed setting ("1".."36"), or "match" to follow the panel service's own cycle.
     *
     * @throws ModuleException when the setting is unknown or the panel's cycle has no Clouduxe match
     */
    public static function resolve(?string $setting, ?string $panelCycle): int
    {
        $setting = strtolower(trim((string) $setting));
        if ($setting === '' || $setting === 'match') {
            $months = self::months($panelCycle);
            if ($months === null) {
                throw ModuleException::refused(
                    'This service\'s billing cycle (' . preg_replace('/[^A-Za-z -]/', '', (string) $panelCycle) . ') has no Clouduxe match. Set a fixed Clouduxe billing cycle in the product\'s module settings.',
                    ErrorCatalog::CUSTOMER_GENERIC,
                    'cycle_unavailable',
                );
            }
            return $months;
        }
        if (ctype_digit($setting) && in_array((int) $setting, OrderSpec::CYCLES, true)) {
            return (int) $setting;
        }
        $months = self::months($setting);
        if ($months !== null) {
            return $months;
        }
        throw ModuleException::refused('The Clouduxe billing cycle setting is not valid: use match, or 1, 3, 6, 12, 24 or 36 months.', ErrorCatalog::CUSTOMER_GENERIC, 'cycle_unavailable');
    }
}
