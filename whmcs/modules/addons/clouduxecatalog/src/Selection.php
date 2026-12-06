<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * What the host chose on the "Choose what to sell" form, as posted. Nothing here is trusted: Builder checks every id
 * against the catalog Clouduxe answered and against WHMCS's own lists before anything is priced or created.
 *
 * Form fields (all prefixed cx_): regions[size][] (plan ids), group (a product group id, or 0 for a new one),
 * group_name, server_group (0 to make one), images[], cycles[], currency, mode, markup, fixed, rounding, below_cost,
 * unchecked_ok, typed[size][months], profile[size], ports[size], update_prices.
 *
 * WHMCS can HTML-encode every request variable before a module sees it ("Tom & Jerry" arrives as "Tom &amp; Jerry").
 * Typed text is decoded once here, before it is cut to length or used, so a name is stored and matched as the host
 * typed it. The preview carries the whole selection to the confirm step as base64 JSON (pack and unpack), which that
 * encoding never changes.
 */
final class Selection
{
    /**
     * @param array<string, list<string>>             $regions size key => plan ids
     * @param list<string>                            $images
     * @param list<int>                               $cycles
     * @param array<string, mixed>                    $rule    mode, markup, fixed, rounding, below_cost, unchecked_ok
     * @param array<string, array<int, string>>       $typed   size key => months => typed price
     * @param array<string, string>                   $profiles size key => proxy profile
     * @param array<string, string>                   $ports   size key => proxy ports
     */
    public function __construct(
        public readonly array $regions,
        public readonly int $groupId,
        public readonly string $groupName,
        public readonly int $serverGroupId,
        public readonly array $images,
        public readonly array $cycles,
        public readonly int $currencyId,
        public readonly array $rule,
        public readonly array $typed = [],
        public readonly array $profiles = [],
        public readonly array $ports = [],
        public readonly bool $updatePrices = false,
    ) {
    }

    /** From posted fields; anything of the wrong shape is dropped, and Builder then reports what is missing. */
    public static function fromInput(array $in): self
    {
        $regions = [];
        foreach (self::arr($in['cx_regions'] ?? null) as $size => $ids) {
            if (is_string($size) && $size !== '' && strlen($size) <= 100) {
                $regions[$size] = array_values(array_unique(array_filter(self::arr($ids), static fn ($v): bool => is_string($v) && $v !== '' && strlen($v) <= 100)));
            }
        }
        $typed = [];
        foreach (self::arr($in['cx_typed'] ?? null) as $size => $byMonths) {
            if (!is_string($size)) {
                continue;
            }
            foreach (self::arr($byMonths) as $months => $price) {
                if (is_int($months) && is_string($price) && trim(self::text($price)) !== '') {
                    $typed[$size][$months] = substr(trim(self::text($price)), 0, 20);
                }
            }
        }
        $strings = static function (mixed $v): array {
            $out = [];
            foreach (self::arr($v) as $k => $s) {
                if (is_string($k) && is_string($s)) {
                    $out[$k] = substr(trim(self::text($s)), 0, 200);
                }
            }
            return $out;
        };
        $rule = [];
        foreach (['mode', 'markup', 'fixed', 'rounding', 'below_cost', 'unchecked_ok'] as $f) {
            $v = $in['cx_' . $f] ?? null;
            $rule[$f] = is_string($v) ? substr(trim(self::text($v)), 0, 20) : null;
        }
        $cycles = [];
        foreach (self::arr($in['cx_cycles'] ?? null) as $c) {
            if (is_string($c) && ctype_digit($c)) {
                $cycles[] = (int) $c;
            } elseif (is_int($c)) {
                $cycles[] = $c;
            }
        }
        return new self(
            $regions,
            self::int($in['cx_group'] ?? 0),
            is_string($in['cx_group_name'] ?? null) ? substr(trim(self::text($in['cx_group_name'])), 0, 100) : '',
            self::int($in['cx_server_group'] ?? 0),
            array_values(array_unique(array_filter(self::arr($in['cx_images'] ?? null), static fn ($v): bool => is_string($v) && $v !== '' && strlen($v) <= 100))),
            array_values(array_unique($cycles)),
            self::int($in['cx_currency'] ?? 0),
            $rule,
            $typed,
            $strings($in['cx_profile'] ?? null),
            $strings($in['cx_ports'] ?? null),
            in_array($in['cx_update_prices'] ?? null, ['1', 'on'], true),
        );
    }

    /** The same fields, to carry from the preview to the confirm step. */
    public function toInput(): array
    {
        $in = [
            'cx_regions' => $this->regions,
            'cx_group' => (string) $this->groupId,
            'cx_group_name' => $this->groupName,
            'cx_server_group' => (string) $this->serverGroupId,
            'cx_images' => $this->images,
            'cx_cycles' => array_map('strval', $this->cycles),
            'cx_currency' => (string) $this->currencyId,
            'cx_typed' => $this->typed,
            'cx_profile' => $this->profiles,
            'cx_ports' => $this->ports,
            'cx_update_prices' => $this->updatePrices ? '1' : '',
        ];
        foreach ($this->rule as $f => $v) {
            $in['cx_' . $f] = $v ?? '';
        }
        return $in;
    }

    /** The selection as the preview's hidden field carries it: JSON in URL-safe base64, without padding. */
    public static function pack(array $input): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    }

    /**
     * The fields pack() wrote, or null for anything that is not exactly that: either base64 alphabet, padded or not,
     * that decodes to a JSON object or list. Never a partial result.
     */
    public static function unpack(string $packed): ?array
    {
        if ($packed === '' || strlen($packed) > 2_000_000) {
            return null;
        }
        if (preg_match('/\A[A-Za-z0-9_-]+={0,2}\z/', $packed) !== 1 && preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/', $packed) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr(rtrim($packed, '='), '-_', '+/'), true);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true, 32);
        return is_array($data) ? $data : null;
    }

    /** Text as the host typed it: WHMCS may have HTML-encoded it on the way in. */
    public static function text(string $v): string
    {
        return html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function arr(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }

    private static function int(mixed $v): int
    {
        if (is_int($v)) {
            return max(0, $v);
        }
        return is_string($v) && ctype_digit($v) && strlen($v) <= 9 ? (int) $v : 0;
    }
}
