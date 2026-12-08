<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\Whmcs\Tests\Fakes\FakeDb;
use Clouduxe\BillingModules\WhmcsCatalog\WhmcsCatalogStore;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fakes/FakeCapsule.php';

/**
 * WhmcsCatalogStore against WHMCS-shaped tables in memory: the module's own table and its conditional writes, and the
 * WHMCS rows it writes for a new product and for prices.
 */
final class WhmcsCatalogStoreTest extends TestCase
{
    private FakeDb $db;
    private WhmcsCatalogStore $store;

    private const PRODUCT_COLUMNS = ['id', 'name', 'type', 'gid', 'description', 'hidden', 'retired', 'stockcontrol', 'qty', 'servertype', 'servergroup', 'autosetup', 'paytype',
        'configoption1', 'configoption2', 'configoption3', 'configoption4', 'configoption5', 'configoption6', 'configoption7', 'configoption8', 'configoption24'];

    protected function setUp(): void
    {
        $this->db = new FakeDb();
        FakeDb::$current = $this->db;
        WhmcsCatalogStore::forgetTables();
        $this->db->table('tblcurrencies', ['id', 'code', 'rate', 'default']);
        $this->db->rows['tblcurrencies'] = [['id' => 1, 'code' => 'INR', 'rate' => '1.00000', 'default' => 1], ['id' => 2, 'code' => 'USD', 'rate' => '0.01200', 'default' => 0]];
        $this->db->table('tblproducts', self::PRODUCT_COLUMNS, ['hidden' => 0, 'retired' => 0, 'stockcontrol' => 0, 'qty' => 0, 'servertype' => '', 'servergroup' => 0, 'configoption1' => '']);
        $this->db->table('tblpricing', array_merge(['id', 'type', 'currency', 'relid'], WhmcsCatalogStore::SETUP_COLUMNS, array_values(WhmcsCatalogStore::CYCLE_COLUMNS)));
        // AddProduct as WHMCS answers it: a new row with the fields it was given.
        $this->db->api = function (string $command, array $params): array {
            $this->assertSame('AddProduct', $command);
            $id = (new \WHMCS\Database\Capsule())::table('tblproducts')->insertGetId([
                'name' => $params['name'], 'type' => $params['type'], 'gid' => $params['gid'], 'hidden' => $params['hidden'] ? 1 : 0,
                'stockcontrol' => $params['stockcontrol'] ? 1 : 0, 'qty' => $params['qty'], 'servertype' => $params['module'], 'servergroup' => $params['servergroupid'],
                'configoption1' => $params['configoption1'],
            ]);
            return ['result' => 'success', 'pid' => $id];
        };
        $this->store = new WhmcsCatalogStore();
    }

    private function newProduct(array $settings = [1 => 'vps-nvme-4-mumbai'], ?\Closure $created = null): int
    {
        return $this->store->addProduct(['name' => 'VPS NVMe 4', 'description' => '', 'groupId' => 2, 'type' => 'server', 'serverGroupId' => 4, 'settings' => $settings], $created ?? static function (int $id): void {
        });
    }

    public function testTheCatalogTableIsUniqueOnServerAndSize(): void
    {
        $this->assertTrue($this->store->claim(1, 'vps-nvme-4', 'vps', 1000));
        $this->assertFalse($this->store->claim(1, 'vps-nvme-4', 'vps', 1001), 'the same server and size again');
        $this->assertTrue($this->store->claim(2, 'vps-nvme-4', 'vps', 1002), 'another server, the same size');
        $this->assertSame(1000, $this->store->mapping(1, 'vps-nvme-4')['claimedAt']);
        $this->assertSame(2, $this->store->mapping(2, 'vps-nvme-4')['serverId']);
        $this->store->saveMapping(2, 'vps-nvme-4', ['productId' => 77, 'planIds' => ['mumbai' => 'vps-nvme-4-mumbai'], 'complete' => true]);
        $this->assertSame([], $this->store->mappings(1), 'server 1 has a claim, no product');
        $rows = $this->store->mappings(2);
        $this->assertCount(1, $rows);
        $this->assertSame(77, $rows[0]['productId']);
        $this->assertSame(['mumbai' => 'vps-nvme-4-mumbai'], $rows[0]['planIds']);
        $this->assertTrue($rows[0]['complete']);
        $this->assertSame(0, $this->store->mapping(1, 'vps-nvme-4')['productId'], 'server 1\'s row is untouched');
    }

    public function testConditionalWritesActOnlyOnTheValueRead(): void
    {
        $this->store->claim(1, 'vps-nvme-4', 'vps', 1000);
        $this->assertFalse($this->store->lock(1, 'vps-nvme-4', 999, 2000), 'another request changed it since');
        $this->assertTrue($this->store->lock(1, 'vps-nvme-4', 1000, 2000));
        $this->assertFalse($this->store->lock(1, 'vps-nvme-4', 1000, 2001), 'only one request wins');
        $this->assertFalse($this->store->releaseClaim(1, 'vps-nvme-4', 1000), 'the claim was taken over since it was read');
        $this->store->unlock(1, 'vps-nvme-4', 1999);
        $this->assertSame(2000, $this->store->mapping(1, 'vps-nvme-4')['claimedAt'], 'unlock frees only its own hold');
        $this->assertTrue($this->store->releaseClaim(1, 'vps-nvme-4', 2000));
        $this->assertNull($this->store->mapping(1, 'vps-nvme-4'));

        $this->store->claim(1, 'vps-nvme-4', 'vps', 3000);
        $this->store->saveMapping(1, 'vps-nvme-4', ['productId' => 5]);
        $this->assertFalse($this->store->releaseClaim(1, 'vps-nvme-4', 3000), 'a row with a product is not a claim');
        $this->assertFalse($this->store->releaseMapping(1, 'vps-nvme-4', 6));
        $this->store->unlock(1, 'vps-nvme-4', 3000);
        $this->assertSame(0, $this->store->mapping(1, 'vps-nvme-4')['claimedAt']);
        $this->assertTrue($this->store->releaseMapping(1, 'vps-nvme-4', 5));
    }

    public function testANewProductIsRecordedFirstThenBlockedFromOrdersInEveryCurrency(): void
    {
        $seen = null;
        $pid = $this->newProduct([1 => 'vps-nvme-4-mumbai', 2 => 'ubuntu-24.04', 3 => 'match'], function (int $id) use (&$seen): void {
            // The id arrives before anything else is written for it.
            $seen = ['id' => $id, 'pricing' => count($this->db->rows['tblpricing']), 'retired' => $this->db->find('tblproducts', $id)['retired']];
        });
        $this->assertSame(['id' => $pid, 'pricing' => 0, 'retired' => 0], $seen);
        $row = $this->db->find('tblproducts', $pid);
        $this->assertSame([1, 1, 1, 0], [$row['hidden'], $row['retired'], $row['stockcontrol'], $row['qty']]);
        $this->assertSame(['clouduxe', 'vps-nvme-4-mumbai', 'ubuntu-24.04', 'match'], [$row['servertype'], $row['configoption1'], $row['configoption2'], $row['configoption3']]);
        foreach ([1, 2] as $currency) {
            $this->assertSame(array_fill_keys([1, 3, 6, 12, 24, 36], null), $this->store->productPricing($pid, $currency));
        }
        $this->assertCount(2, $this->db->rows['tblpricing']);
        $this->assertSame('-1.00', $this->db->rows['tblpricing'][0]['monthly']);
        $this->assertSame('0.00', $this->db->rows['tblpricing'][0]['msetupfee']);

        $this->store->openProduct($pid);
        $row = $this->db->find('tblproducts', $pid);
        $this->assertSame([0, 0, 0], [$row['hidden'], $row['retired'], $row['stockcontrol']]);
    }

    public function testTheOrderBlockIsWrittenEvenWhenRecordingTheIdFails(): void
    {
        try {
            $this->newProduct([1 => 'vps-nvme-4-mumbai', 24 => 'cxcatalog:4:1000'], static function (int $id): void {
                throw new \RuntimeException('database went away');
            });
            $this->fail('the failure is passed on');
        } catch (\RuntimeException $e) {
            $this->assertSame('database went away', $e->getMessage());
        }
        $row = $this->db->rows['tblproducts'][0];
        $this->assertSame([1, 1, 1, 0], [$row['hidden'], $row['retired'], $row['stockcontrol'], $row['qty']]);
        $this->assertSame('-1.00', $this->db->rows['tblpricing'][0]['annually']);
        $this->assertSame('cxcatalog:4:1000', $row['configoption24'], 'the claim marker is written, so the next run can find this product');
    }

    public function testAnErrorAnswerAfterTheProductWasMadeAdoptsItInsteadOfMakingASecond(): void
    {
        WhmcsCatalogStore::ensureTables();
        // AddProduct makes the product (with the marker), then answers an error from a later step.
        $this->db->api = function (string $command, array $params): array {
            (new \WHMCS\Database\Capsule())::table('tblproducts')->insertGetId([
                'name' => $params['name'], 'hidden' => 1, 'servertype' => $params['module'], 'servergroup' => $params['servergroupid'],
                'configoption1' => $params['configoption1'], 'configoption24' => $params['configoption24'],
            ]);
            return ['result' => 'error', 'message' => 'Lock wait timeout exceeded'];
        };
        $seen = null;
        $pid = $this->newProduct([1 => 'vps-nvme-4-mumbai', 24 => 'cxcatalog:7:1000'], function (int $id) use (&$seen): void {
            $seen = $id;
        });
        $this->assertCount(1, $this->db->rows['tblproducts'], 'no second product');
        $this->assertSame((int) $this->db->rows['tblproducts'][0]['id'], $pid);
        $this->assertSame($pid, $seen, 'the caller records it as usual');
        $row = $this->db->find('tblproducts', $pid);
        $this->assertSame([1, 1, 1, 0], [$row['hidden'], $row['retired'], $row['stockcontrol'], $row['qty']], 'and it is blocked from orders');

        // An error that made nothing for this claim, or a marked product already recorded: the error is passed on.
        $this->db->api = static fn (string $command, array $params): array => ['result' => 'error', 'message' => 'Lock wait timeout exceeded'];
        foreach (['cxcatalog:8:2000' => 'another claim', 'cxcatalog:7:1000' => 'recorded'] as $marker => $why) {
            if ($why === 'recorded') {
                $this->store->claim(1, 'vps-nvme-4', 'vps', 1);
                $this->store->saveMapping(1, 'vps-nvme-4', ['productId' => $pid]);
            }
            try {
                $this->newProduct([1 => 'vps-nvme-4-mumbai', 24 => $marker]);
                $this->fail($why . ': the error is passed on');
            } catch (\Clouduxe\BillingModules\WhmcsCatalog\PricingError $e) {
                $this->assertStringContainsString('Lock wait timeout exceeded', $e->getMessage(), $why);
            }
        }
        $this->assertCount(1, $this->db->rows['tblproducts']);
    }

    public function testAPriceWriteKeepsTheSetupFeesOfAnExistingRow(): void
    {
        $this->store->setProductPricing(9, 1, [1 => '1200.00', 12 => '13200.00']);
        $this->assertSame('0.00', $this->db->rows['tblpricing'][0]['msetupfee'], 'a new row: no setup fee');
        $this->db->rows['tblpricing'][0]['msetupfee'] = '499.00';
        $this->db->rows['tblpricing'][0]['asetupfee'] = '99.00';
        $this->store->setProductPricing(9, 1, [1 => '1250.00', 12 => 'bogus']);
        $this->assertCount(1, $this->db->rows['tblpricing']);
        $this->assertSame(['499.00', '99.00'], [$this->db->rows['tblpricing'][0]['msetupfee'], $this->db->rows['tblpricing'][0]['asetupfee']]);
        $this->assertSame([1 => '1250.00', 3 => null, 6 => null, 12 => null, 24 => null, 36 => null], $this->store->productPricing(9, 1), 'every cycle is answered; a bad value is written as off');

        $this->store->setSubOptionPricing(30, 1, [1 => '240.00']);
        $this->assertSame('0.00', $this->db->rows['tblpricing'][1]['quarterly'], 'an option entry adds nothing on a cycle it has no extra for');
        $this->assertSame([], $this->store->productPricing(10, 1), 'no row: nothing');
    }

    public function testOnlyABlockedUnrecordedProductOfThisServerIsAnOrphan(): void
    {
        WhmcsCatalogStore::ensureTables();
        $m = static fn (int $id, int $at): string => 'cxcatalog:' . $id . ':' . $at;
        $ours = $this->newProduct([1 => 'vps-nvme-4-mumbai', 24 => $m(1, 100)]);
        $mine = $this->newProduct([1 => 'vps-nvme-4-singapore', 24 => $m(2, 200)]);
        $this->assertSame($m(1, 100), $this->db->find('tblproducts', $ours)['configoption24'], 'addProduct writes the marker');
        $hand = ['hidden' => 1, 'retired' => 1, 'stockcontrol' => 1, 'qty' => 0, 'servertype' => 'clouduxe', 'servergroup' => 4, 'configoption1' => 'vps-nvme-4-mumbai', 'configoption24' => ''];
        $this->db->rows['tblproducts'][] = ['id' => 90, 'name' => 'By hand', 'hidden' => 0, 'retired' => 0, 'stockcontrol' => 0] + $hand;
        $this->db->rows['tblproducts'][] = ['id' => 91, 'name' => 'Other server', 'servergroup' => 5, 'configoption24' => $m(3, 300)] + $hand;
        $this->db->rows['tblproducts'][] = ['id' => 92, 'name' => 'Paused by hand'] + $hand;
        $this->db->rows['tblproducts'][] = ['id' => 93, 'name' => 'Marker but not retired', 'retired' => 0, 'configoption24' => $m(1, 100)] + $hand;
        $plans = ['vps-nvme-4-mumbai', 'vps-nvme-4-singapore'];
        $this->assertSame($mine, $this->store->orphanProduct($m(2, 200), $plans, [4]), 'the blocked product carrying this claim\'s marker');
        $this->assertSame($ours, $this->store->orphanProduct($m(1, 100), $plans, [4]), 'a product that is not retired is never taken, even with the marker');
        $this->assertNull($this->store->orphanProduct($m(9, 900), $plans, [4]), 'another claim\'s marker matches nothing');
        $this->assertNull($this->store->orphanProduct('', $plans, [4]), 'a host\'s paused product (no marker) is never taken');
        $this->store->claim(1, 'vps-nvme-4', 'vps', 1);
        $this->store->saveMapping(1, 'vps-nvme-4', ['productId' => $mine]);
        $this->assertNull($this->store->orphanProduct($m(2, 200), $plans, [4]), 'a recorded product is never an orphan');
        $this->store->openProduct($ours);
        $this->assertSame('', $this->db->find('tblproducts', $ours)['configoption24'], 'opening a product clears its marker');
        $this->assertNull($this->store->orphanProduct($m(1, 100), $plans, [4]), 'an open product (the host\'s own) is never taken');
        $this->assertSame(91, $this->store->orphanProduct($m(3, 300), $plans, [5]));
        $this->assertNull($this->store->orphanProduct($m(3, 300), $plans, [4]), 'only this server\'s groups');
        $this->assertNull($this->store->orphanProduct($m(3, 300), ['dedi-e3-mumbai'], [4, 5]));
        $this->assertNull($this->store->orphanProduct($m(3, 300), $plans, []));
        $this->assertSame(1, $this->store->mapping(1, 'vps-nvme-4')['id'], 'a row answers its own id');

        // A WHMCS whose product table has no column for the marker: nothing is ever taken over.
        $this->db->columns['tblproducts'] = array_values(array_diff(self::PRODUCT_COLUMNS, ['configoption24']));
        $this->assertNull((new WhmcsCatalogStore())->orphanProduct($m(3, 300), $plans, [5]));
    }

    public function testATransactionLandsWholeOrNotAtAll(): void
    {
        $this->store->setProductPricing(9, 1, [1 => '1200.00']);
        $before = $this->db->rows['tblpricing'];
        try {
            $this->store->transaction(function (): void {
                $this->store->setProductPricing(9, 1, [1 => '1.00']);
                $this->store->setSubOptionPricing(30, 1, [1 => '5.00']);
                throw new \RuntimeException('database went away');
            });
            $this->fail('the failure is passed on');
        } catch (\RuntimeException $e) {
            $this->assertSame('database went away', $e->getMessage());
        }
        $this->assertSame($before, $this->db->rows['tblpricing'], 'nothing written in it stays');
        $this->assertSame('ok', $this->store->transaction(function (): string {
            $this->store->setProductPricing(9, 1, [1 => '1300.00']);
            return 'ok';
        }));
        $this->assertSame('1300.00', $this->store->productPricing(9, 1)[1]);
    }

    public function testTheModulesTablesAreInnoDbAndEveryOtherEngineIsReported(): void
    {
        WhmcsCatalogStore::ensureTables();
        $this->assertSame('InnoDB', $this->db->engines[WhmcsCatalogStore::CATALOG]);
        $this->assertSame('InnoDB', $this->db->engines[WhmcsCatalogStore::CACHE]);

        $this->assertNull((new WhmcsCatalogStore())->nonTransactionalTables(), 'no engine could be read: never taken as safe');
        $this->db->table('information_schema.TABLES', ['TABLE_SCHEMA', 'TABLE_NAME', 'ENGINE']);
        $rows = [];
        foreach (WhmcsCatalogStore::TRANSACTION_TABLES as $t) {
            $rows[] = ['TABLE_SCHEMA' => 'whmcs', 'TABLE_NAME' => $t, 'ENGINE' => 'InnoDB'];
        }
        // Another database on the same server, with the same table names, never counts.
        $rows[] = ['TABLE_SCHEMA' => 'other', 'TABLE_NAME' => 'tblpricing', 'ENGINE' => 'MyISAM'];
        $this->db->rows['information_schema.TABLES'] = $rows;
        $this->assertSame([], (new WhmcsCatalogStore())->nonTransactionalTables());

        $this->db->rows['information_schema.TABLES'][1]['ENGINE'] = 'MyISAM';
        $this->db->rows['information_schema.TABLES'][3]['ENGINE'] = 'innodb';
        $this->assertSame(['tblpricing'], (new WhmcsCatalogStore())->nonTransactionalTables(), 'compared without case');
    }

    public function testWhatHidingChangedIsKeptOnTheRowAndStockIsReadAndWritten(): void
    {
        // A table made before the held column existed gets it.
        $this->db->table(WhmcsCatalogStore::CATALOG, ['id', 'server_id', 'size_key', 'product_id', 'type', 'plan_ids', 'currency', 'currency_id', 'cost', 'rule', 'complete', 'claimed_at', 'updated_at'],
            ['server_id' => 0, 'product_id' => 0, 'type' => '', 'currency' => '', 'currency_id' => 0, 'complete' => 0, 'claimed_at' => 0, 'updated_at' => 0]);
        $this->db->table(WhmcsCatalogStore::CACHE, ['name', 'value', 'expires_at']);
        WhmcsCatalogStore::ensureTables();
        $this->assertContains('held', $this->db->columns[WhmcsCatalogStore::CATALOG]);

        $this->store->claim(1, 'vps-nvme-4', 'vps', 1000);
        $this->assertSame([], $this->store->mapping(1, 'vps-nvme-4')['held']);
        $held = ['subs' => [31, 32], 'product' => ['hidden' => false, 'stockControl' => true, 'qty' => 7]];
        $this->store->saveMapping(1, 'vps-nvme-4', ['held' => $held]);
        $this->assertSame($held, $this->store->mapping(1, 'vps-nvme-4')['held']);

        $pid = $this->newProduct();
        $this->assertSame(['stockControl' => true, 'qty' => 0], array_intersect_key($this->store->product($pid), ['stockControl' => 1, 'qty' => 1]));
        $this->store->setProductStock($pid, false, 12);
        $this->assertSame([0, 12], [$this->db->find('tblproducts', $pid)['stockcontrol'], $this->db->find('tblproducts', $pid)['qty']]);
        $this->assertFalse($this->store->product($pid)['stockControl']);
    }

    public function testForgettingACachePrefixIsExact(): void
    {
        $this->store->cachePut('api:1:plans', 'a', 300);
        $this->store->cachePut('api:10:plans', 'b', 300);
        $this->store->cachePut('api_1_plans', 'c', 300);
        $this->store->cacheForget('api:1:');
        $this->assertNull($this->store->cacheGet('api:1:plans'));
        $this->assertSame('b', $this->store->cacheGet('api:10:plans'));
        $this->assertSame('c', $this->store->cacheGet('api_1_plans'), 'an underscore is a letter here, not a wildcard');
    }

    public function testPricingColumns(): void
    {
        $new = WhmcsCatalogStore::pricingColumns([1 => '10.00'], '-1.00', true);
        $this->assertSame('0.00', $new['msetupfee']);
        $this->assertSame('10.00', $new['monthly']);
        $this->assertSame('-1.00', $new['triennially']);
        $this->assertArrayNotHasKey('msetupfee', WhmcsCatalogStore::pricingColumns([1 => '10.00'], '-1.00', false));
    }
}
