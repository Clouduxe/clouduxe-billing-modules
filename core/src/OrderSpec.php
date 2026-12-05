<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * What to order for one panel service: the plan, the cycle, and what the plan's order form needs. A module builds it
 * from its product settings and the customer's choices; toOrderItem() checks it and gives the API's order item.
 */
final class OrderSpec
{
    public const CYCLES = [1, 3, 6, 12, 24, 36];

    /**
     * @param array<string, string>                                              $options   option values by group code
     * @param list<array{protocol: string, portStart: int, portEnd: int}>|null   $ports     proxy only
     * @param array{serviceId?: string, ip?: string, port?: int}|null            $origin    proxy only
     */
    public function __construct(
        public readonly string $planId,
        public readonly int $billingCycleMonths,
        public readonly ?string $hostname = null,
        public readonly ?string $imageId = null,
        public readonly ?string $label = null,
        public readonly array $options = [],
        public readonly ?string $profile = null,
        public readonly ?array $ports = null,
        public readonly ?array $origin = null,
        public readonly ?string $couponCode = null,
    ) {
    }

    /**
     * The order item, with the panel's reference and metadata.
     *
     * @throws ModuleException when the spec cannot be ordered as it is
     */
    public function toOrderItem(PanelRef $ref): array
    {
        $planId = trim($this->planId);
        if ($planId === '' || preg_match('/\A[A-Za-z0-9_.:-]{1,100}\z/', $planId) !== 1) {
            throw ModuleException::refused('No Clouduxe plan is set for this product. Pick one in the product\'s module settings.', ErrorCatalog::CUSTOMER_GENERIC, 'cx_plan_missing');
        }
        if (!in_array($this->billingCycleMonths, self::CYCLES, true)) {
            throw ModuleException::refused('Clouduxe bills in cycles of 1, 3, 6, 12, 24 or 36 months. This service\'s billing cycle has no Clouduxe match: set a fixed Clouduxe cycle in the product settings.', ErrorCatalog::CUSTOMER_GENERIC, 'cycle_unavailable');
        }
        $item = ['planId' => $planId, 'billingCycleMonths' => $this->billingCycleMonths];
        if ($this->hostname !== null) {
            if (!Hostname::isValid($this->hostname)) {
                throw ModuleException::refused('The hostname is not valid: use a full name such as server1.example.com.', 'The hostname is not valid. Use a name such as server1.example.com.', 'hostname_invalid');
            }
            $item['hostname'] = strtolower($this->hostname);
        }
        if ($this->imageId !== null && trim($this->imageId) !== '') {
            $item['imageId'] = trim($this->imageId);
        }
        if ($this->options !== []) {
            $item['options'] = array_map('strval', $this->options);
        }
        if ($this->profile !== null && trim($this->profile) !== '') {
            $item['profile'] = trim($this->profile);
        }
        if ($this->ports !== null && $this->ports !== []) {
            $item['ports'] = $this->ports;
        }
        if ($this->origin !== null && $this->origin !== []) {
            $item['origin'] = $this->origin;
        }
        $label = $this->label !== null ? trim($this->label) : '';
        if ($label !== '') {
            $item['label'] = function_exists('mb_substr') ? mb_substr($label, 0, 253) : substr($label, 0, 253);
        }
        $item['reference'] = $ref->reference();
        $item['metadata'] = $ref->metadata();
        return $item;
    }

    /**
     * Parses proxy port ranges written as "tcp:25565, udp:27015-27030": 1 to 15 ranges of tcp or udp.
     *
     * @return list<array{protocol: string, portStart: int, portEnd: int}>
     */
    public static function parsePorts(string $text): array
    {
        $ports = [];
        foreach (preg_split('/[\s,;]+/', trim($text)) ?: [] as $part) {
            if ($part === '') {
                continue;
            }
            if (preg_match('/\A(tcp|udp):(\d{1,5})(?:-(\d{1,5}))?\z/i', $part, $m) !== 1) {
                throw ModuleException::refused('Proxy ports are written as protocol:port or protocol:first-last, such as tcp:25565 or udp:27015-27030.', ErrorCatalog::CUSTOMER_GENERIC, 'cx_ports_invalid');
            }
            $start = (int) $m[2];
            $end = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : $start;
            if ($start < 1 || $end > 65535 || $end < $start) {
                throw ModuleException::refused('A proxy port range is out of order or outside 1 to 65535.', ErrorCatalog::CUSTOMER_GENERIC, 'cx_ports_invalid');
            }
            $ports[] = ['protocol' => strtolower($m[1]), 'portStart' => $start, 'portEnd' => $end];
        }
        if (count($ports) > 15) {
            throw ModuleException::refused('A proxy protects at most 15 port ranges.', ErrorCatalog::CUSTOMER_GENERIC, 'cx_ports_invalid');
        }
        return $ports;
    }
}
