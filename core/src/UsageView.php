<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/** A service's traffic in its current traffic period (the server's own monthly cycle). Bytes; null when not known. */
final class UsageView
{
    public function __construct(
        public readonly ?int $inboundBytes,
        public readonly ?int $outboundBytes,
        public readonly ?int $allowanceBytes,
        public readonly ?string $periodStart,
        public readonly ?string $periodEnd,
        public readonly ?string $updatedAt,
    ) {
    }

    public static function fromUsage(array $u): self
    {
        return new self(
            self::int($u['inboundBytes'] ?? null),
            self::int($u['outboundBytes'] ?? null),
            self::int($u['allowanceBytes'] ?? null),
            is_string($u['periodStart'] ?? null) ? $u['periodStart'] : null,
            is_string($u['periodEnd'] ?? null) ? $u['periodEnd'] : null,
            is_string($u['updatedAt'] ?? null) ? $u['updatedAt'] : null,
        );
    }

    /** In and out together, or null when neither is known. */
    public function totalBytes(): ?int
    {
        if ($this->inboundBytes === null && $this->outboundBytes === null) {
            return null;
        }
        return ($this->inboundBytes ?? 0) + ($this->outboundBytes ?? 0);
    }

    /** Bytes to whole megabytes (1 MB = 1,048,576 bytes, as billing panels count bandwidth), rounded up. */
    public static function toMegabytes(?int $bytes): ?int
    {
        return $bytes === null ? null : (int) ceil($bytes / 1048576);
    }

    /** "12.4 GB" style text for a client area. */
    public static function human(?int $bytes): string
    {
        if ($bytes === null) {
            return 'Unknown';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $v = (float) $bytes;
        $i = 0;
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }
        return ($i === 0 ? (string) (int) $v : number_format($v, 1)) . ' ' . $units[$i];
    }

    private static function int(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        // JSON_BIGINT_AS_STRING keeps a huge count as a string.
        if (is_string($v) && ctype_digit($v)) {
            return (int) $v;
        }
        return null;
    }
}
