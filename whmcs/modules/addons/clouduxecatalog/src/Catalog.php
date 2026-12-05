<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * What Clouduxe sells to this account, from listPlans: each plan with its availability and the cost of each billing
 * cycle (what this account pays, in its billing currency, excluding tax).
 *
 * Plans are grouped by type (VPS, Dedicated, Proxy), then by size. A size is the same plan in several regions: its key
 * is the plan id without the trailing "-<region>" (vps-nvme-4-mumbai and vps-nvme-4-singapore are size vps-nvme-4). A
 * plan whose id does not end in its region, or that has no region (a proxy), is a size of its own.
 *
 * Only ids this class read from Clouduxe are ever offered or sent back to the API: anything posted is looked up here.
 */
final class Catalog
{
    /** The product types in the order the page shows them. */
    public const TYPES = ['vps' => 'VPS', 'dedicated' => 'Dedicated', 'proxy' => 'Proxy'];

    /** A plan id or image id: letters, digits, dots, underscores and hyphens. It goes into WHMCS's "value|Name" options, so never a "|". */
    public const ID_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/';

    /**
     * @var array<string, array{id: string, type: string, name: string, description: string, region: ?string, available: bool, currency: ?string, cycles: array<int, ?int>}>
     */
    private array $plans = [];

    /** @param list<array<string, mixed>> $plans plans as normalize() makes them */
    public function __construct(array $plans)
    {
        foreach ($plans as $p) {
            $n = self::normalize($p);
            if ($n !== null) {
                $this->plans[$n['id']] = $n;
            }
        }
    }

    /**
     * One plan from the API (or the cache) in the shape this class keeps, or null when it cannot be offered safely
     * (an id that does not fit ID_PATTERN, a missing type).
     */
    public static function normalize(mixed $p): ?array
    {
        if (!is_array($p) || !is_string($p['id'] ?? null) || preg_match(self::ID_PATTERN, $p['id']) !== 1 || !is_string($p['type'] ?? null) || $p['type'] === '') {
            return null;
        }
        $region = null;
        if (is_string($p['region'] ?? null) && $p['region'] !== '') {
            if (preg_match('/\A[a-z0-9-]{1,40}\z/', $p['region']) !== 1) {
                // A region this page cannot name safely: the plan is left out, never sold as if it had no region.
                return null;
            }
            $region = $p['region'];
        }
        $cycles = [];
        foreach ((is_array($p['cycles'] ?? null) ? $p['cycles'] : []) as $months => $c) {
            if (is_array($c)) {
                // From the API: {months, price: {amount, currency} | null}.
                $m = $c['months'] ?? null;
                $amount = is_array($c['price'] ?? null) ? ($c['price']['amount'] ?? null) : null;
            } else {
                // From the cache: months => amount | null.
                $m = $months;
                $amount = $c;
            }
            if (is_int($m) && in_array($m, \Clouduxe\BillingModules\Core\OrderSpec::CYCLES, true)) {
                // Zero is not a price Clouduxe sells at: kept as "no price", so it is never sold for nothing.
                $cycles[$m] = is_int($amount) && $amount > 0 ? $amount : null;
            }
        }
        ksort($cycles);
        $name = self::plainText($p['name'] ?? null);
        return [
            'id' => $p['id'],
            'type' => strtolower($p['type']),
            'name' => $name !== '' ? $name : $p['id'],
            'description' => self::plainText($p['description'] ?? null),
            'region' => $region,
            'available' => ($p['available'] ?? true) !== false,
            'currency' => is_string($p['currency'] ?? null) && preg_match('/\A[A-Z]{3}\z/', $p['currency']) === 1 ? $p['currency'] : null,
            'cycles' => $cycles,
        ];
    }

    /**
     * Text from Clouduxe as plain text, for WHMCS fields that show it as HTML (product names and descriptions, option
     * entries): tags stripped, whitespace collapsed, at most 250 characters.
     */
    public static function plainText(mixed $v): string
    {
        if (!is_string($v)) {
            return '';
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($v)));
        return preg_match('/\A.{0,250}/su', $text, $m) === 1 ? $m[0] : '';
    }

    /** @return array<string, array{id: string, type: string, name: string, description: string, region: ?string, available: bool, currency: ?string, cycles: array<int, ?int>}> */
    public function plans(): array
    {
        return $this->plans;
    }

    public function plan(string $id): ?array
    {
        return $this->plans[$id] ?? null;
    }

    public function isEmpty(): bool
    {
        return $this->plans === [];
    }

    /** The Clouduxe billing currency every price is in, or null when Clouduxe does not know it yet. */
    public function currency(): ?string
    {
        foreach ($this->plans as $p) {
            if ($p['currency'] !== null) {
                return $p['currency'];
            }
        }
        return null;
    }

    /** The size a plan belongs to: its id without a trailing "-<region>". */
    public static function sizeKey(array $plan): string
    {
        $region = $plan['region'] ?? null;
        $id = (string) $plan['id'];
        if (is_string($region) && $region !== '' && str_ends_with($id, '-' . $region) && strlen($id) > strlen($region) + 1) {
            return substr($id, 0, -strlen($region) - 1);
        }
        return $id;
    }

    /**
     * Every size: its type, a name and description (from its first plan), and its plans by region ('' for none).
     *
     * @return array<string, array{key: string, type: string, name: string, description: string, plans: array<string, array>}>
     */
    public function sizes(): array
    {
        $out = [];
        foreach ($this->plans as $p) {
            $key = self::sizeKey($p);
            $out[$key] ??= ['key' => $key, 'type' => $p['type'], 'name' => $p['name'], 'description' => $p['description'], 'plans' => []];
            $out[$key]['plans'][$p['region'] ?? ''] = $p;
        }
        foreach ($out as &$size) {
            ksort($size['plans']);
        }
        unset($size);
        return $out;
    }

    public function size(string $key): ?array
    {
        return $this->sizes()[$key] ?? null;
    }

    /**
     * Sizes grouped by type, VPS first, then Dedicated, then Proxy, then any other type Clouduxe adds. Within a type,
     * the smallest first: by the lowest monthly cost of any region, then by name.
     *
     * @return array<string, array<string, array>>
     */
    public function grouped(): array
    {
        $byType = [];
        foreach ($this->sizes() as $key => $size) {
            $byType[$size['type']][$key] = $size;
        }
        $order = array_keys(self::TYPES);
        uksort($byType, static function (string $a, string $b) use ($order): int {
            $ia = array_search($a, $order, true);
            $ib = array_search($b, $order, true);
            return [$ia === false ? 99 : $ia, $a] <=> [$ib === false ? 99 : $ib, $b];
        });
        foreach ($byType as &$sizes) {
            uasort($sizes, static fn (array $a, array $b): int => [self::lowest($a), $a['name'], $a['key']] <=> [self::lowest($b), $b['name'], $b['key']]);
        }
        unset($sizes);
        return $byType;
    }

    /** The regions plans of this type run in, in a stable order ('' for plans with no region). @return list<string> */
    public function regions(string $type): array
    {
        $out = [];
        foreach ($this->plans as $p) {
            if ($p['type'] === $type) {
                $out[$p['region'] ?? ''] = true;
            }
        }
        $regions = array_keys($out);
        sort($regions);
        return array_map('strval', $regions);
    }

    public static function typeLabel(string $type): string
    {
        return self::TYPES[$type] ?? ucfirst($type);
    }

    public static function regionLabel(?string $region): string
    {
        return $region === null || $region === '' ? 'Any' : ucwords(str_replace('-', ' ', $region));
    }

    /** The cycles of all the given plans that have a cost in every one of them. @return list<int> */
    public static function commonCycles(array $plans): array
    {
        $common = null;
        foreach ($plans as $p) {
            $priced = array_keys(array_filter($p['cycles'], static fn (?int $c): bool => $c !== null));
            $common = $common === null ? $priced : array_values(array_intersect($common, $priced));
        }
        $common ??= [];
        sort($common);
        return $common;
    }

    /** For the cache: every plan in the kept shape. */
    public function toArray(): array
    {
        return array_values($this->plans);
    }

    private static function lowest(array $size): int
    {
        $low = PHP_INT_MAX;
        foreach ($size['plans'] as $p) {
            foreach ($p['cycles'] as $months => $cost) {
                if ($cost !== null && $months > 0) {
                    $low = min($low, intdiv($cost, $months));
                }
            }
        }
        return $low;
    }
}
