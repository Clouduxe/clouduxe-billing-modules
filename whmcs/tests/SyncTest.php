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
        $this->assertSame(['products' => 1, 'below' => 1, 'soldOut' => 0, 'gone' => 0, 'currencyMoved' => 0, 'unpriced' => 0], Sync::summary([$e]));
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

    public function testACostNowInAnotherCurrencyIsNeverRepricedAndIsCheckedInItsOwnCurrency(): void
    {
        // Clouduxe now bills this account in USD: the same numbers are dollars, not rupees.
        $usd = $this->catalog([
            'vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100000, 12 => 1100000], true, 'USD'),
            'vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => 1300000], true, 'USD'),
        ]);
        $sync = new Sync($this->store);
        $e = $sync->report($usd, 1)[0];
        $this->assertTrue($e['currencyMoved']);
        $this->assertSame(['USD', 'INR'], [$e['currency'], $e['builtCurrency']]);
        $l = $this->line($e, 'vps-nvme-4-mumbai', 1);
        $this->assertNull($l['costThen'], 'a cost recorded in INR is never compared with one in USD');
        $this->assertFalse($e['costChanged']);
        // USD 1,000.00 at WHMCS's rate (0.012 USD to the rupee) is about INR 83,333: far above the INR 1,200 price.
        $this->assertTrue($l['below'], 'the below-cost check reads the cost in USD');
        $this->assertSame(1, Sync::summary([$e])['currencyMoved']);

        $before = $this->store->pricing;
        $preview = $sync->repricePreview($usd, 1, [$this->pid]);
        $this->assertStringContainsString('The Clouduxe price is now in USD, and this product was built in INR', (string) $preview[0]['skip']);
        $this->assertStringContainsString('Rebuild it', (string) $preview[0]['skip']);
        $this->assertSame('info', $sync->applyReprice($preview, 1, $this->store->now)[0]['level']);
        $this->assertSame($before, $this->store->pricing, 'nothing is repriced');
        $this->assertFalse($sync->report($this->catalog(), 1)[0]['currencyMoved'], 'the same currency again: no flag');

        // Rebuilt: every region priced again from today's USD costs records USD as the product's cost currency.
        $api = new FakeGateway(['getPlan' => static fn (string $id): array => CatalogFixtures::planDetail($id)]);
        $builder = new Builder($this->store, new CatalogReader($api, $this->store, 1), 1);
        $s = Selection::fromInput([
            'cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai', 'vps-nvme-4-singapore']],
            'cx_group' => '2', 'cx_server_group' => '4', 'cx_images' => ['ubuntu-24.04'], 'cx_cycles' => ['1', '12'],
            'cx_currency' => '1', 'cx_mode' => 'typed', 'cx_typed' => ['vps-nvme-4' => [1 => '120000', 12 => '1300000']], 'cx_update_prices' => '1',
        ]);
        $prepared = $builder->prepare($s, $usd);
        $this->assertTrue(Builder::ready($prepared), json_encode($prepared['products'][0]['problems']));
        $builder->apply($prepared, $s, $this->store->now + 120);
        $this->assertSame('USD', $this->store->mapping(1, 'vps-nvme-4')['currency']);
        $this->assertFalse($sync->report($usd, 1)[0]['currencyMoved']);
    }

    public function testACycleSoldWithNoClouduxePriceIsFlaggedNotDropped(): void
    {
        $noYear = $this->catalog(['vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100000, 12 => null])]);
        $sync = new Sync($this->store);
        $e = $sync->report($noYear, 1)[0];
        $this->assertCount(1, $e['unpriced']);
        $this->assertSame(['vps-nvme-4-mumbai', 12, 'INR', 1320000], [$e['unpriced'][0]['planId'], $e['unpriced'][0]['months'], $e['unpriced'][0]['currency'], $e['unpriced'][0]['sell']]);
        $this->assertSame(1, Sync::summary([$e])['unpriced']);

        $preview = $sync->repricePreview($noYear, 1, [$this->pid]);
        $this->assertNull($preview[0]['skip']);
        $this->assertStringContainsString('Clouduxe has no price for it in Mumbai', implode(' ', $preview[0]['notes']));
        $this->assertArrayNotHasKey(12, $preview[0]['base'], 'the unpriced cycle is not priced again');
        $sync->applyReprice($preview, 1, $this->store->now + 60);
        $this->assertSame('13200.00', $this->store->productPricing($this->pid, 1)[12], 'it keeps its price');

        $html = (new \Clouduxe\BillingModules\WhmcsCatalog\View('addonmodules.php?module=clouduxecatalog', 't'))->sync(1, [$e], null, 'configproducts.php?action=edit&id=');
        $this->assertStringContainsString('No Clouduxe price for a cycle you sell', $html);
        $this->assertStringContainsString('Mumbai, 12 months: customers pay', $html);
    }

    public function testPlanEntriesAddedByHandAreReportedCheckedAndNeverRepriced(): void
    {
        $option = (int) $this->store->option((int) $this->store->configGroup($this->pid), Builder::PLAN_OPTION);
        // The host adds two entries to the Plan option: a Clouduxe plan this addon never put there, and one of their own.
        $big = $this->store->createSubOption($option, 'vps-nvme-8-mumbai', 'Mumbai large', 3);
        $this->store->setSubOptionPricing($big, 1, [1 => '500.00', 12 => '5000.00']);
        $this->store->createSubOption($option, 'my-custom', 'Custom', 4);
        $catalog = $this->catalog(['vps-nvme-8-mumbai' => CatalogFixtures::plan('vps-nvme-8-mumbai', 'vps', 'VPS NVMe 8', 'mumbai', [1 => 200000, 12 => 2200000])]);
        $sync = new Sync($this->store);
        $e = $sync->report($catalog, 1)[0];
        $this->assertSame([['value' => 'vps-nvme-8-mumbai', 'label' => 'Mumbai large', 'listed' => true], ['value' => 'my-custom', 'label' => 'Custom', 'listed' => false]], $e['unmanaged']);
        $l = $this->line($e, 'vps-nvme-8-mumbai', 1);
        $this->assertTrue($l['unmanaged']);
        $this->assertSame(170000, $l['sell'], 'the product price 1,200 plus its own extra 500');
        $this->assertTrue($l['below'], 'it costs 2,000: below cost');
        $this->assertTrue($e['below'], 'a hand-added entry counts in the below-cost check');
        $this->assertFalse($e['soldOut']);

        $before = $this->store->pricing;
        $preview = $sync->repricePreview($catalog, 1, [$this->pid]);
        $this->assertStringContainsString('entries this addon did not add (Mumbai large, Custom)', (string) $preview[0]['skip']);
        $sync->applyReprice($preview, 1, $this->store->now);
        $this->assertSame($before, $this->store->pricing, 'never repriced silently');

        $html = (new \Clouduxe\BillingModules\WhmcsCatalog\View('addonmodules.php?module=clouduxecatalog', 't'))->sync(1, [$e], null, 'configproducts.php?action=edit&id=');
        $this->assertStringContainsString('not managed by this addon', $html);

        // Every plan this addon added is sold out, but a hand-added entry may not be: the product stays shown.
        $allOut = $this->catalog([
            'vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000], false),
            'vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100000], false),
        ]);
        $hide = $sync->hidePreview($allOut, 1, [$this->pid]);
        $this->assertFalse($hide[0]['hideProduct']);
        $this->assertCount(2, $hide[0]['hideSubs']);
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
        $sync->applyHide($preview, 1);
        $this->assertTrue($this->store->subs[$sg]['hidden']);
        $this->assertFalse($this->store->products[$this->pid]['hidden']);
        $this->assertFalse($this->store->products[$this->pid]['stockcontrol'], 'hiding one region leaves the product\'s stock alone');
        $this->assertSame([], $sync->hidePreview($sgOut, 1, [$this->pid]), 'nothing left to hide');

        $allOut = $this->catalog([
            'vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000], false),
            'vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100000], false),
        ]);
        $sync->applyHide($sync->hidePreview($allOut, 1, [$this->pid]), 1);
        $this->assertTrue($this->store->products[$this->pid]['hidden']);
        $this->assertSame([], $sync->hidePreview($allOut, 1, [999]), 'only ticked products');
    }

    public function testHidingAWholeProductStopsOrdersAndShowingItAgainPutsBackExactlyWhatItWas(): void
    {
        // The host keeps stock control on with 7 in stock.
        $this->store->setProductStock($this->pid, true, 7);
        $allOut = $this->catalog([
            'vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => 1300000], false),
            'vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100000, 12 => 1100000], false),
        ]);
        $sync = new Sync($this->store);
        $sync->applyHide($sync->hidePreview($allOut, 1, [$this->pid]), 1);
        $p = $this->store->products[$this->pid];
        $this->assertSame([true, true, 0], [$p['hidden'], $p['stockcontrol'], $p['qty']]);
        $this->assertFalse($this->store->orderable($this->pid), 'not even by a direct link');
        $this->assertSame(['hidden' => false, 'stockControl' => true, 'qty' => 7], $this->store->mapping(1, 'vps-nvme-4')['held']['product']);
        $this->assertTrue($sync->report($allOut, 1)[0]['held']);

        // Still sold out: nothing to show again.
        $preview = $sync->restorePreview($allOut, 1, [$this->pid]);
        $this->assertSame([], $preview[0]['showSubs']);
        $this->assertNull($preview[0]['restoreProduct']);
        $this->assertSame([], $sync->applyRestore($preview, 1));

        // Mumbai is back: Mumbai's entry and the product come back as they were; Singapore stays hidden.
        $mumbaiBack = $this->catalog(['vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => 1300000], false)]);
        $preview = $sync->restorePreview($mumbaiBack, 1, [$this->pid]);
        $mumbai = $this->store->subId($this->pid, 'vps-nvme-4-mumbai');
        $sg = $this->store->subId($this->pid, 'vps-nvme-4-singapore');
        $this->assertSame([$mumbai => 'Mumbai'], $preview[0]['showSubs']);
        $this->assertSame(['hidden' => false, 'stockControl' => true, 'qty' => 7], $preview[0]['restoreProduct']);
        $this->assertTrue($this->store->subs[$mumbai]['hidden'], 'a preview shows nothing');
        $this->assertSame('success', $sync->applyRestore($preview, 1)[0]['level']);
        $p = $this->store->products[$this->pid];
        $this->assertSame([false, true, 7], [$p['hidden'], $p['stockcontrol'], $p['qty']]);
        $this->assertFalse($this->store->subs[$mumbai]['hidden']);
        $this->assertTrue($this->store->subs[$sg]['hidden']);
        $this->assertTrue($this->store->orderable($this->pid));
        $this->assertSame(['subs' => [$sg]], $this->store->mapping(1, 'vps-nvme-4')['held']);

        // Hidden again, then the host changes its stock by hand: that is kept, only the hidden flag goes back.
        $sync->applyHide($sync->hidePreview($allOut, 1, [$this->pid]), 1);
        $this->assertSame(['hidden' => false, 'stockControl' => true, 'qty' => 7], $this->store->mapping(1, 'vps-nvme-4')['held']['product']);
        $this->store->setProductStock($this->pid, true, 3);
        $preview = $sync->restorePreview($mumbaiBack, 1, [$this->pid]);
        $this->assertSame(['hidden' => false, 'stockControl' => null, 'qty' => null], $preview[0]['restoreProduct']);
        $this->assertStringContainsString('changed in WHMCS since it was hidden', implode(' ', $preview[0]['notes']));
        $sync->applyRestore($preview, 1);
        $p = $this->store->products[$this->pid];
        $this->assertSame([false, true, 3], [$p['hidden'], $p['stockcontrol'], $p['qty']]);
    }
}
