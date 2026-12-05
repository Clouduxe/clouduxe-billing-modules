<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * One service in a billing panel: which panel, which install of it, and the panel's own service id. It is what ties a
 * Clouduxe service to the panel's service:
 *  - reference(): "<panel>:<install>:<service id>", set on the order and the service, and used to find them again;
 *  - metadata(): the same facts as separate keys, plus the panel's client id.
 *
 * The install id keeps two panels that share one Clouduxe account apart: both can have a service 42.
 */
final class PanelRef
{
    public readonly string $panel;
    public readonly string $installId;
    public readonly string $serviceId;
    public readonly ?string $clientId;

    public function __construct(string $panel, string $installId, string|int $serviceId, string|int|null $clientId = null)
    {
        $this->panel = self::token('panel', $panel, 20);
        $this->installId = self::token('install id', $installId, 32);
        $this->serviceId = self::token('service id', (string) $serviceId, 40);
        $this->clientId = $clientId === null || $clientId === '' ? null : self::token('client id', (string) $clientId, 40);
    }

    /** At most 100 characters: the API's limit for reference. */
    public function reference(): string
    {
        return $this->panel . ':' . $this->installId . ':' . $this->serviceId;
    }

    /** @return array<string, string> at most 4 keys, each value a short string (the API allows 20 keys of 500). */
    public function metadata(): array
    {
        $m = [
            'panel' => $this->panel,
            'panelInstall' => $this->installId,
            'panelServiceId' => $this->serviceId,
        ];
        if ($this->clientId !== null) {
            $m['panelClientId'] = $this->clientId;
        }
        return $m;
    }

    /** Whether a Clouduxe object's metadata names this exact panel service. */
    public function matches(array $metadata): bool
    {
        return ($metadata['panel'] ?? null) === $this->panel
            && ($metadata['panelInstall'] ?? null) === $this->installId
            && ($metadata['panelServiceId'] ?? null) === $this->serviceId;
    }

    private static function token(string $what, string $value, int $max): string
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,' . $max . '}\z/', $value) !== 1) {
            throw new \InvalidArgumentException('The ' . $what . ' must be 1 to ' . $max . ' letters, digits, underscores or hyphens.');
        }
        return $value;
    }
}
