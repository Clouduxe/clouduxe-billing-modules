<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\WhmcsCatalog\Builder;
use Clouduxe\BillingModules\WhmcsCatalog\Catalog;
use Clouduxe\BillingModules\WhmcsCatalog\CatalogReader;
use Clouduxe\BillingModules\WhmcsCatalog\Selection;
use Clouduxe\BillingModules\WhmcsCatalog\Sync;
use PHPUnit\Framework\TestCase;

final class SyncTest extends TestCase
{
    private MemoryCatalogStore $store;
    private int $pid;

    /** Creates VPS NVMe 4 (Mumbai and Singapore) at 20% markup, as the admin page would. */
    protected function setUp(): void
    {
        $this->store = new MemoryCatalogStore();
        $api = new FakeGateway(['getPlan' => static fn (string $id): array => CatalogFixtures::planDetail($id)]);
        $builder = new Builder($this->store, new CatalogReader($api, $this->store, 1), 1);
        $s = Selection::fromInput([
            'cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai', 'vps-nvme-4-singapore']],
            'cx_group' => '2', 'cx_server_group' => '4', 'cx_images' => ['ubuntu-24.04'], 'cx_cycles' => ['1', '12'],
            'cx_currency' => '1', 'cx_mode' => 'markup', 'cx_markup' => '20',
        ]);
        $builder->apply($builder->prepare($s, new Catalog(CatalogFixtures::plans())), $s, $this->store->now);
        $this->pid = (int) array_key_first($this->store->products);
    }

    private function catalog(array $over = []): Catalog
    {
        return new Catalog(CatalogFixtures::plans($over));
    }

    private function line(array $entry, string $planId, int $months): array
    {
        foreach ($entry['lines'] as $l) {
            if ($l['planId'] === $planId && $l['months'] === $months) {
                return $l;
            }
        }
        $this->fail('no line for ' . $planId . ' ' . $months);
    }

    public function testMarginsComeFromTheLiveWhmcsPrices(): void
    {
        $e = (new Sync($this->store))->report($this->catalog(), 1)[0];
        $this->assertSame($this->pid, $e['productId']);
        $this->assertFalse($e['below']);
        $sg = $this->line($e, 'vps-nvme-4-singapore', 1);
        $this->assertSame(144000, $sg['sell'], 'base 1,200 plus Singapore\'s 240');
        $this->assertSame(2000, $sg['marginBp']);

        // The host lowers the price by hand in WHMCS: Sync reads that, not what was recorded.
        $this->store->setProductPricing($this->pid, 1, [1 => '1100.00', 12 => '13200.00']);
        $e = (new Sync($this->store))->report($this->catalog(), 1)[0];
        $this->assertSame(1000, $this->line($e, 'vps-nvme-4-mumbai', 1)['marginBp']);
    }

    public function testACostRiseShowsBelowCostAndNeverChangesPrices(): void
    {
        $before = $this->store->pricing;
        $dearer = $this->catalog(['vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 130000, 12 => 1100000])]);
        $e = (new Sync($this->store))->report($dearer, 1)[0];
        $this->assertTrue($e['below']);
        $this->assertTrue($e['costChanged']);
        $l = $this->line($e, 'vps-nvme-4-mumbai', 1);
        $this->assertTrue($l['below']);
        $this->assertSame(100000, $l['costThen']);
        $this->assertSame(130000, $l['cost']);
        $this->assertSame(['products' => 1, 'below' => 1, 'soldOut' => 0, 'gone' => 0], Sync::summary([$e]));
        $this->assertSame($before, $this->store->pricing, 'the check alone changes nothing');
    }

    public function testSoldOutAndDelistedPlansAreFlagged(): void
    {
        $soldOut = $this->catalog(['vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => 1300000], false)]);
        $e = (new Sync($this->store))->report($soldOut, 1)[0];
        $this->assertTrue($e['soldOut']);
        $this->assertTrue($this->line($e, 'vps-nvme-4-singapore', 1)['soldOut']);
        $gone = (new Sync($this->store))->report($this->catalog(['vps-nvme-4-singapore' => null]), 1)[0];
        $this->assertTrue($gone['gone']);
        $this->assertSame([], (new Sync($this->store))->report($this->catalog(), 2), 'another server\'s products are not listed');
    }

    public function testApplyMyMarkupAgainPreviewsThenWrites(): void
    {
        $dearer = $this->catalog(['vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 130000, 12 => 1100000])]);
        $sync = new Sync($this->store);
        $before = $this->store->pricing;
        $preview = $sync->repricePreview($dearer, 1, [$this->pid]);
        $this->assertSame($before, $this->store->pricing, 'a preview writes nothing');
        $this->assertNull($preview[0]['skip']);
        // Mumbai now costs 1,300: 20% is 1,560; Singapore 1,200 is 1,440 and becomes the cheaper base.
        $this->assertSame([1 => 144000, 12 => 1320000], $preview[0]['base']);
        $this->assertSame(12000, $preview[0]['delta']['vps-nvme-4-mumbai'][1]);
        $messages = $sync->applyReprice($preview, 1, $this->store->now + 60);
        $this->assertSame('success', $messages[0]['level']);
        $this->assertSame('1440.00', $this->store->productPricing($this->pid, 1)[1]);
        $this->assertSame('120.00', $this->store->subOptionPricing($this->store->subId($this->pid, 'vps-nvme-4-mumbai'), 1)[1]);
        $this->assertSame('0.00', $this->store->subOptionPricing($this->store->subId($this->pid, 'vps-nvme-4-singapore'), 1)[1]);
        $this->assertNull($this->store->productPricing($this->pid, 2)[1], 'other currencies untouched');
        $after = (new Sync($this->store))->report($dearer, 1)[0];
        $this->assertFalse($after['below']);
        $this->assertSame(130000, $this->store->mapping(1, 'vps-nvme-4')['cost']['vps-nvme-4-mumbai'][1], 'today\'s cost is recorded');
    }

    public function testARepriceThatStopsPartWayChangesNoPriceOfThatProduct(): void
    {
        $dearer = $this->catalog(['vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 130000, 12 => 1100000])]);
        $sync = new Sync($this->store);
        $preview = $sync->repricePreview($dearer, 1, [$this->pid]);
        $before = $this->store->pricing;
        $row = $this->store->mapping(1, 'vps-nvme-4');
        // The product's own price is written, then the second region's extra fails.
        $this->store->calls = [];
        $this->store->failAt = ['setSubOptionPricing' => 2];
        $messages = $sync->applyReprice($preview, 1, $this->store->now + 60);
        $this->assertSame(1, $this->store->calls['setProductPricing'], 'the product price had been written');
        $this->assertSame('danger', $messages[0]['level']);
        $this->assertStringContainsString('were not saved', $messages[0]['text']);
        $this->assertSame($before, $this->store->pricing, 'every price of the product is as it was');
        $this->assertSame($row, $this->store->mapping(1, 'vps-nvme-4'), 'the recorded cost is as it was');
        $this->assertSame(1, $this->store->rollbacks);

        $this->store->failAt = [];
        $this->assertSame('success', $sync->applyReprice($preview, 1, $this->store->now + 60)[0]['level'], 'a second try writes it all');
        $this->assertSame('1440.00', $this->store->productPricing($this->pid, 1)[1]);
    }

    public function testTypedProductsAreNotRepriced(): void
    {
        $this->store->saveMapping(1, 'vps-nvme-4', ['rule' => ['mode' => 'typed']]);
        $preview = (new Sync($this->store))->repricePreview($this->catalog(), 1, [$this->pid]);
        $this->assertStringContainsString('typed by hand', (string) $preview[0]['skip']);
        $before = $this->store->pricing;
        $msg = (new Sync($this->store))->applyReprice($preview, 1, $this->store->now);
        $this->assertSame('info', $msg[0]['level']);
        $this->assertSame($before, $this->store->pricing);
    }

    public function testHideSoldOutHidesTheRegionThenTheProduct(): void
    {
        $sgOut = $this->catalog(['vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => 1300000], false)]);
        $sync = new Sync($this->store);
        $preview = $sync->hidePreview($sgOut, 1, [$this->pid]);
        $sg = $this->store->subId($this->pid, 'vps-nvme-4-singapore');
        $this->assertSame([$sg => 'Singapore'], $preview[0]['hideSubs']);
        $this->assertFalse($preview[0]['hideProduct']);
        $this->assertFalse($this->store->subs[$sg]['hidden'], 'a preview hides nothing');
        $sync->applyHide($preview);
        $this->assertTrue($this->store->subs[$sg]['hidden']);
        $this->assertFalse($this->store->products[$this->pid]['hidden']);
        $this->assertSame([], $sync->hidePreview($sgOut, 1, [$this->pid]), 'nothing left to hide');

        $allOut = $this->catalog([
            'vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000], false),
            'vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100000], false),
        ]);
        $sync->applyHide($sync->hidePreview($allOut, 1, [$this->pid]));
        $this->assertTrue($this->store->products[$this->pid]['hidden']);
        $this->assertSame([], $sync->hidePreview($allOut, 1, [999]), 'only ticked products');
    }
}
