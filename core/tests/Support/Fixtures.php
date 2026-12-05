<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests\Support;

use Clouduxe\BillingModules\Core\PanelRef;

/** API objects shaped as the contract answers them, with ids from its examples. */
final class Fixtures
{
    public const SERVICE_ID = 'c3a1f6d2-8b4e-4a9c-b7d5-2e1f0a3c6b8d';
    public const ORDER_ID = 'e1b6a3f9-5d2c-4e7b-8a1f-9c4d0b2e6a5f';
    public const ACTION_ID = '7d2a9f4c-1b8e-4c5a-a3f6-9e0b2d7c4a1f';

    public static function ref(string|int $serviceId = 18342, string $install = 'a1b2c3d4'): PanelRef
    {
        return new PanelRef('whmcs', $install, $serviceId, 77);
    }

    public static function service(array $over = [], ?PanelRef $ref = null): array
    {
        $ref ??= self::ref();
        $base = [
            'object' => 'service',
            'id' => self::SERVICE_ID,
            'type' => 'vps',
            'status' => 'active',
            'suspensionReason' => null,
            'deletesAt' => null,
            'planId' => 'vps-nvme-4-mumbai',
            'planName' => 'VPS NVMe 4',
            'region' => 'mumbai',
            'label' => 'node1',
            'reference' => $ref->reference(),
            'metadata' => $ref->metadata(),
            'firewallAvailable' => true,
            'billing' => ['cycleMonths' => 1, 'price' => ['amount' => 129900, 'currency' => 'INR'], 'currentPeriodStart' => '2026-12-01', 'paidThrough' => '2026-12-31', 'cancelAtPeriodEnd' => false, 'endsOn' => null],
            'server' => [
                'powerState' => 'running',
                'hostname' => 'node1.acme.example',
                'ipv4' => ['203.0.113.10'],
                'ipv6' => ['2001:db8::10'],
                'image' => ['object' => 'image', 'id' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04', 'family' => 'linux'],
                'resources' => null,
                'statusUpdatedAt' => '2026-12-05T10:00:00Z',
                'stale' => false,
            ],
            'proxy' => null,
            'createdAt' => '2026-12-01T09:00:00Z',
            'livemode' => true,
        ];
        return array_replace($base, $over);
    }

    public static function order(string $status = 'paid', ?string $serviceId = self::SERVICE_ID, ?PanelRef $ref = null): array
    {
        $ref ??= self::ref();
        return [
            'object' => 'order',
            'id' => self::ORDER_ID,
            'status' => $status,
            'items' => [[
                'id' => '2b8e4f1a-7c3d-4a6e-9b2f-5d1c8a0e3f7b',
                'planId' => 'vps-nvme-4-mumbai',
                'billingCycleMonths' => 1,
                'hostname' => 'node1.acme.example',
                'label' => null,
                'price' => ['amount' => 129900, 'currency' => 'INR'],
                'serviceId' => $serviceId,
                'actionId' => self::ACTION_ID,
                'reference' => $ref->reference(),
                'metadata' => $ref->metadata(),
            ]],
            'reference' => $ref->reference(),
            'metadata' => $ref->metadata(),
            'livemode' => true,
        ];
    }

    public static function action(string $type, string $status = 'running', string $id = 'f5c8b2a1-6e3d-4c9f-b1a7-3d2e9c0f4b6a'): array
    {
        return ['object' => 'action', 'id' => $id, 'type' => $type, 'status' => $status, 'serviceId' => self::SERVICE_ID, 'secretAvailable' => false];
    }
}
