<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\WhmcsCatalog\Catalog;
use Clouduxe\BillingModules\WhmcsCatalog\CatalogReader;
use PHPUnit\Framework\TestCase;

final class CatalogTest extends TestCase
{
    public function testSizeKeyDropsATrailingRegionOnly(): void
    {
        $this->assertSame('vps-nvme-4', Catalog::sizeKey(['id' => 'vps-nvme-4-mumbai', 'region' => 'mumbai']));
        $this->assertSame('vps-mumbai-4', Catalog::sizeKey(['id' => 'vps-mumbai-4', 'region' => 'mumbai']), 'the region in the middle is not a suffix');
        $this->assertSame('proxy-game', Catalog::sizeKey(['id' => 'proxy-game', 'region' => null]));
        $this->assertSame('mumbai', Catalog::sizeKey(['id' => 'mumbai', 'region' => 'mumbai']), 'never an empty key');
    }

    public function testGroupedByTypeThenSizeWithRegionsSideBySide(): void
    {
        $c = new Catalog(CatalogFixtures::plans());
        $grouped = $c->grouped();
        $this->assertSame(['vps', 'dedicated', 'proxy'], array_keys($grouped));
        $this->assertSame(['vps-nvme-2', 'vps-nvme-4'], array_keys($grouped['vps']), 'smallest first, by monthly cost');
        $this->assertSame(['mumbai', 'singapore'], array_keys($grouped['vps']['vps-nvme-4']['plans']));
        $this->assertSame(['mumbai', 'singapore'], $c->regions('vps'));
        $this->assertSame([''], $c->regions('proxy'));
        $this->assertFalse($grouped['dedicated']['dedi-e3']['plans']['mumbai']['available'], 'sold out stays listed, marked');
        $this->assertSame([1 => 100000, 12 => 1100000], $c->plan('vps-nvme-4-mumbai')['cycles']);
        $this->assertSame('INR', $c->currency());
    }

    public function testUnknownTypesComeLastAndUnsafeIdsAreNeverOffered(): void
    {
        $c = new Catalog(CatalogFixtures::plans([
            'gpu-1-mumbai' => CatalogFixtures::plan('gpu-1-mumbai', 'gpu', 'GPU 1', 'mumbai', [1 => 1]),
            'bad' => CatalogFixtures::plan('vps|evil', 'vps', 'Evil', 'mumbai', [1 => 1]),
            'bad2' => CatalogFixtures::plan('<script>', 'vps', 'Evil', 'mumbai', [1 => 1]),
        ]));
        $this->assertSame(['vps', 'dedicated', 'proxy', 'gpu'], array_keys($c->grouped()));
        $this->assertNull($c->plan('vps|evil'));
        $this->assertNull($c->plan('<script>'));
    }

    public function testCommonCyclesAreThosePricedEverywhere(): void
    {
        $a = Catalog::normalize(CatalogFixtures::plan('a', 'vps', 'A', 'mumbai', [1 => 1, 3 => 3, 12 => null]));
        $b = Catalog::normalize(CatalogFixtures::plan('b', 'vps', 'B', 'singapore', [1 => 1, 3 => 3, 12 => 12]));
        $this->assertSame([1, 3], Catalog::commonCycles([$a, $b]));
    }

    public function testThePlansAreCachedForAFewMinutesPerServer(): void
    {
        $store = new MemoryCatalogStore();
        $api = new FakeGateway(['listPlans' => CatalogFixtures::plans()]);
        $now = $store->now;
        $reader = new CatalogReader($api, $store, 1, static fn () => $now);
        $first = $reader->catalog();
        $second = $reader->catalog();
        $this->assertCount(1, $api->callsTo('listPlans'), 'a second page view reads the cache');
        $this->assertEquals($first->plans(), $second->plans(), 'the cache keeps every field');
        $this->assertSame($now, $reader->cachedAt());
        (new CatalogReader($api, $store, 2))->catalog();
        $this->assertCount(2, $api->callsTo('listPlans'), 'another server (another token) has its own cache');
        $store->now += CatalogReader::TTL + 1;
        $reader->catalog();
        $this->assertCount(3, $api->callsTo('listPlans'), 'read again once expired');
        $reader->catalog(true);
        $this->assertCount(4, $api->callsTo('listPlans'), 'fresh skips the cache');
        foreach (array_keys($store->cache) as $key) {
            $this->assertStringNotContainsString('cxk_', $key);
        }
    }

    public function testPlanFormKeepsSafeImageIdsOnly(): void
    {
        $detail = CatalogFixtures::planDetail('vps-nvme-4-mumbai');
        $detail['orderForm']['images'][] = ['object' => 'image', 'id' => 'evil|x', 'name' => 'Evil', 'family' => 'linux'];
        $api = new FakeGateway(['getPlan' => $detail]);
        $form = (new CatalogReader($api, new MemoryCatalogStore(), 1))->planForm('vps-nvme-4-mumbai');
        $this->assertSame(['ubuntu-24.04' => 'Ubuntu 24.04', 'debian-12' => 'Debian 12', 'windows-2022' => 'Windows Server 2022'], $form['images']);
    }

    public function testConnectionShowsCurrencyAndWalletAndDegradesQuietly(): void
    {
        $token = ['scopes' => ServiceManager::REQUIRED_SCOPES, 'livemode' => true];
        $account = ['billingCurrency' => 'INR', 'apiOrdering' => true];
        $full = (new CatalogReader(new FakeGateway(['currentToken' => $token, 'getAccount' => $account, 'getWallet' => ['balances' => [['amount' => 250000, 'currency' => 'INR']]]]), new MemoryCatalogStore(), 1))->connection();
        $this->assertTrue($full['ok']);
        $this->assertSame('INR', $full['currency']);
        $this->assertSame([['amount' => 250000, 'currency' => 'INR']], $full['wallet']);

        $limited = (new CatalogReader(new FakeGateway([
            'currentToken' => $token,
            'getAccount' => FakeGateway::fail('getAccount', 'forbidden', 403, 'permission_error'),
            'getWallet' => FakeGateway::fail('getWallet', 'scope_missing', 403, 'permission_error'),
        ]), new MemoryCatalogStore(), 1))->connection();
        $this->assertTrue($limited['ok']);
        $this->assertNull($limited['currency']);
        $this->assertNull($limited['wallet'], 'no wallet scope: left out, no error');
    }

    public function testMissingScopesUseTheTestConnectionWords(): void
    {
        $api = new FakeGateway(['currentToken' => ['scopes' => ['services:read']], 'getAccount' => ['billingCurrency' => 'INR'], 'getWallet' => ['balances' => []]]);
        $c = (new CatalogReader($api, new MemoryCatalogStore(), 1))->connection();
        $this->assertFalse($c['ok']);
        $this->assertStringContainsString('missing these scopes: services:write', $c['message']);
        $this->assertSame('INR', $c['currency'], 'the rest is still read');

        $revoked = new FakeGateway(['currentToken' => FakeGateway::fail('currentToken', 'token_revoked', 401, 'authentication_error')]);
        $r = (new CatalogReader($revoked, new MemoryCatalogStore(), 1))->connection();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('revoked', $r['message']);
        $this->assertSame([], $revoked->callsTo('getAccount'), 'a refused token is not used again');
    }

    public function testTheConnectionIsCachedUntilForgotten(): void
    {
        $store = new MemoryCatalogStore();
        $api = new FakeGateway(['currentToken' => ['scopes' => ServiceManager::REQUIRED_SCOPES], 'getAccount' => ['billingCurrency' => 'INR'], 'getWallet' => ['balances' => []]]);
        $reader = new CatalogReader($api, $store, 1);
        $this->assertSame($reader->connection(), $reader->connection());
        $this->assertCount(1, $api->callsTo('currentToken'));
        $reader->forget();
        $reader->connection();
        $this->assertCount(2, $api->callsTo('currentToken'));
    }
}
