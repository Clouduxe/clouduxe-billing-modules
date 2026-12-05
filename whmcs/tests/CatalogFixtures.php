<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

/** Plans and plan details shaped as the Clouduxe API answers listPlans and getPlan. */
final class CatalogFixtures
{
    /** @param array<int, ?int> $prices months => amount in paise, null for no price */
    public static function plan(string $id, string $type, string $name, ?string $region, array $prices, bool $available = true, string $currency = 'INR'): array
    {
        $cycles = [];
        foreach ($prices as $months => $amount) {
            $cycles[] = ['months' => $months, 'price' => $amount === null ? null : ['amount' => $amount, 'currency' => $currency], 'unpricedReason' => $amount === null ? 'no-rate' : null];
        }
        return [
            'object' => 'plan', 'id' => $id, 'type' => $type, 'name' => $name, 'description' => $name . ' specs',
            'region' => $region, 'available' => $available, 'cycles' => $cycles, 'currency' => $currency, 'orderForm' => null,
        ];
    }

    /** VPS NVMe 4 in Mumbai (cheaper) and Singapore, VPS NVMe 2 in Mumbai, a sold-out Dedicated, and a proxy. */
    public static function plans(array $over = []): array
    {
        $plans = [
            'vps-nvme-4-mumbai' => self::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100000, 12 => 1100000]),
            'vps-nvme-4-singapore' => self::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => 1300000]),
            'vps-nvme-2-mumbai' => self::plan('vps-nvme-2-mumbai', 'vps', 'VPS NVMe 2', 'mumbai', [1 => 50000, 12 => 550000]),
            'dedi-e3-mumbai' => self::plan('dedi-e3-mumbai', 'dedicated', 'Dedicated E3', 'mumbai', [1 => 900000], false),
            'proxy-game' => self::plan('proxy-game', 'proxy', 'Game proxy', null, [1 => 30000]),
        ];
        foreach ($over as $id => $plan) {
            if ($plan === null) {
                unset($plans[$id]);
            } else {
                $plans[$id] = $plan;
            }
        }
        return array_values($plans);
    }

    public static function planDetail(string $id): array
    {
        $images = [
            ['object' => 'image', 'id' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04', 'family' => 'linux'],
            ['object' => 'image', 'id' => 'debian-12', 'name' => 'Debian 12', 'family' => 'linux'],
        ];
        if ($id === 'vps-nvme-4-mumbai') {
            $images[] = ['object' => 'image', 'id' => 'windows-2022', 'name' => 'Windows Server 2022', 'family' => 'windows'];
        }
        $isProxy = str_starts_with($id, 'proxy');
        return [
            'object' => 'plan', 'id' => $id,
            'orderForm' => [
                'requiredFields' => $isProxy ? ['origin', 'profile', 'ports'] : ['hostname', 'imageId'],
                'images' => $isProxy ? [] : $images,
                'profiles' => $isProxy ? ['game', 'web'] : [],
                'optionGroups' => [],
                'sshKeys' => !$isProxy,
            ],
        ];
    }
}
