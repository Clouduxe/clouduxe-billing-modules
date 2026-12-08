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

/**
 * The ways a product made on the admin page could end up sold below cost, sold for nothing, made twice, or left off the
 * order form for good, each driven through Builder and checked the way the host would see it.
 */
final class CatalogSafetyTest extends TestCase
{
    private MemoryCatalogStore $store;

    protected function setUp(): void
    {
        $this->store = new MemoryCatalogStore();
    }

    private function selection(array $over = []): Selection
    {
        return Selection::fromInput(array_replace([
            'cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai', 'vps-nvme-4-singapore']],
            'cx_group' => '2', 'cx_server_group' => '4', 'cx_images' => ['ubuntu-24.04'],
            'cx_cycles' => ['1', '12'], 'cx_currency' => '1', 'cx_mode' => 'markup', 'cx_markup' => '20', 'cx_rounding' => 'none',
        ], $over));
    }

    private function builder(int $serverId = 1): Builder
    {
        $api = new FakeGateway(['listPlans' => [], 'getPlan' => static fn (string $id): array => CatalogFixtures::planDetail($id)]);
        return new Builder($this->store, new CatalogReader($api, $this->store, $serverId), $serverId);
    }

    /** @return array{prepared: array, messages: list<array{level: string, text: string}>} */
    private function build(Selection $s, Catalog $c, ?int $now = null, int $serverId = 1): array
    {
        $prepared = $this->builder($serverId)->prepare($s, $c);
        $messages = Builder::ready($prepared) ? $this->builder($serverId)->apply($prepared, $s, $now ?? $this->store->now) : [];
        return ['prepared' => $prepared, 'messages' => $messages];
    }

    private static function problems(array $prepared): string
    {
        $all = [];
        foreach ($prepared['products'] as $p) {
            $all = array_merge($all, $p['problems']);
        }
        return implode(' ', $all);
    }

    public function testANewRegionIsPricedOnEveryCycleTheProductIsSoldOn(): void
    {
        // Singapore costs INR 15,000.00 a year: far above Mumbai's yearly price.
        $cat = new Catalog(CatalogFixtures::plans(['vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => 1500000])]));
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]), $cat);
        $pid = (int) array_key_first($this->store->products);

        // Singapore is added on a run that ticks only the monthly cycle; the product is still sold yearly.
        $run = $this->build($this->selection(['cx_cycles' => ['1']]), $cat);
        $this->assertTrue(Builder::ready($run['prepared']), self::problems($run['prepared']));
        $sg = $this->store->subId($pid, 'vps-nvme-4-singapore');
        $this->assertSame('240.00', $this->store->subOptionPricing($sg, 1)[1]);
        // 20% on 15,000.00 is 18,000.00; the live yearly price is 13,200.00, so Singapore adds 4,800.00 a year.
        $this->assertSame('4800.00', $this->store->subOptionPricing($sg, 1)[12]);
        $this->assertFalse((new Sync($this->store))->report($cat, 1)[0]['below']);
    }

    public function testANewRegionWithNoCostOnACycleTheProductIsSoldOnIsRefused(): void
    {
        $cat = new Catalog(CatalogFixtures::plans(['vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => null])]));
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]), $cat);
        $pid = (int) array_key_first($this->store->products);
        $run = $this->build($this->selection(['cx_cycles' => ['1']]), $cat);
        $this->assertFalse(Builder::ready($run['prepared']));
        $this->assertStringContainsString('Singapore', self::problems($run['prepared']));
        $this->assertNull($this->store->subId($pid, 'vps-nvme-4-singapore'), 'nothing was added');
    }

    public function testUpdatingPricesCoversEveryRegionOfTheProduct(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(['cx_mode' => 'typed', 'cx_typed' => ['vps-nvme-4' => [1 => '1300', 12 => '14000']]]), $cat);
        $before = $this->store->pricing;

        // Only Mumbai is ticked, but Singapore is on the product too: its INR 1,050.00 would be below its INR 1,200.00 cost.
        $run = $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']], 'cx_mode' => 'typed', 'cx_typed' => ['vps-nvme-4' => [1 => '1050', 12 => '11500']], 'cx_update_prices' => '1']), $cat);
        $this->assertFalse(Builder::ready($run['prepared']));
        $this->assertStringContainsString('Singapore', self::problems($run['prepared']));
        $this->assertSame($before, $this->store->pricing, 'no price was written');
        $this->assertFalse((new Sync($this->store))->report($cat, 1)[0]['below']);
    }

    public function testAZeroCostIsNeverSoldForNothing(): void
    {
        $cat = new Catalog(CatalogFixtures::plans(['vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 0, 12 => 1100000])]));
        foreach ([['cx_mode' => 'markup'], ['cx_mode' => 'fixed', 'cx_fixed' => '100']] as $rule) {
            $prepared = $this->builder()->prepare($this->selection($rule), $cat);
            $this->assertNull($prepared['products'][0]['base'][1], 'the monthly cycle has no sellable cost in Mumbai: ' . json_encode($rule));
        }
        $this->build($this->selection(), $cat);
        $pid = (int) array_key_first($this->store->products);
        $this->assertNotSame('0.00', $this->store->productPricing($pid, 1)[1] ?? null);
    }

    public function testAFailureRightAfterTheProductIsMadeNeverLeadsToASecondOne(): void
    {
        $this->store->failAt = ['saveMapping' => 1];
        $cat = new Catalog(CatalogFixtures::plans());
        $first = $this->build($this->selection(), $cat);
        $this->assertSame('danger', $first['messages'][0]['level'], $first['messages'][0]['text']);
        $this->assertSame(1, $this->store->calls['saveMapping'], 'it stopped recording the new product');
        $this->assertCount(1, $this->store->products);
        $pid = (int) array_key_first($this->store->products);
        $this->assertFalse($this->store->orderable($pid), 'the product that was made cannot be ordered');
        $this->assertSame('vps-nvme-4-mumbai', $this->store->products[$pid]['settings'][1]);

        $retry = $this->build($this->selection(), $cat, $this->store->now + Builder::CLAIM_SECONDS + 1);
        $this->assertCount(1, $this->store->products, 'the product made before the failure is taken over, not made again');
        $this->assertSame('success', $retry['messages'][0]['level'], $retry['messages'][0]['text']);
        $this->assertSame($pid, $this->store->mapping(1, 'vps-nvme-4')['productId']);
        $this->assertTrue($this->store->orderable($pid));
    }

    public function testAProductMadeByHandWithTheSamePlanIsNeverTakenOver(): void
    {
        // The host's own product for the same plan, open for orders, and a stale claim with no product.
        $this->store->products[50] = ['name' => 'My VPS', 'hidden' => false, 'retired' => false, 'stockcontrol' => false, 'qty' => 0, 'type' => 'server', 'groupId' => 2, 'serverGroupId' => 4, 'settings' => [1 => 'vps-nvme-4-mumbai'], 'description' => '', 'module' => 'clouduxe'];
        $this->store->claim(1, 'vps-nvme-4', 'vps', $this->store->now - Builder::CLAIM_SECONDS - 1);
        $run = $this->build($this->selection(), new Catalog(CatalogFixtures::plans()));
        $this->assertSame('success', $run['messages'][0]['level'], $run['messages'][0]['text']);
        $this->assertNotSame(50, $this->store->mapping(1, 'vps-nvme-4')['productId']);
        $this->assertSame('My VPS', $this->store->products[50]['name']);
        $this->assertSame([], $this->store->productPricing(50, 1), 'the host\'s product is untouched');
    }

    public function testAProductTheHostPausedByHandIsNeverTakenOver(): void
    {
        // Hidden, out of stock with stock control, the same plan and server group: what a half-made product looks
        // like, but with no claim marker. Once not retired, once retired as well.
        foreach ([false, true] as $retired) {
            $this->setUp();
            $this->store->products[50] = ['name' => 'Paused VPS', 'hidden' => true, 'retired' => $retired, 'stockcontrol' => true, 'qty' => 0, 'type' => 'server', 'groupId' => 2, 'serverGroupId' => 4, 'settings' => [1 => 'vps-nvme-4-mumbai', 3 => 'match'], 'description' => '', 'module' => 'clouduxe'];
            $this->store->claim(1, 'vps-nvme-4', 'vps', $this->store->now - Builder::CLAIM_SECONDS - 1);
            $run = $this->build($this->selection(), new Catalog(CatalogFixtures::plans()));
            $this->assertSame('success', $run['messages'][0]['level'], $run['messages'][0]['text']);
            $this->assertStringStartsWith('Created ', $run['messages'][0]['text'], 'a new product is made, not the paused one finished');
            $this->assertNotSame(50, $this->store->mapping(1, 'vps-nvme-4')['productId']);
            $this->assertCount(2, $this->store->products);
            $this->assertTrue($this->store->products[50]['hidden'], 'the paused product stays hidden');
            $this->assertSame($retired, $this->store->products[50]['retired']);
            $this->assertSame([], $this->store->productPricing(50, 1), 'its prices are untouched');
            $this->assertNull($this->store->configGroup(50), 'no options were put on it');
        }
    }

    public function testAHalfMadeProductCarriesItsClaimsMarkerUntilItIsOpened(): void
    {
        $this->store->failAt = ['saveMapping' => 1];
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(), $cat);
        $pid = (int) array_key_first($this->store->products);
        $row = $this->store->mapping(1, 'vps-nvme-4');
        $this->assertSame(Builder::marker($row), $this->store->products[$pid]['settings'][Builder::MARKER_SETTING]);
        $this->assertStringStartsWith('cxcatalog:' . $row['id'] . ':', Builder::marker($row));
        $this->build($this->selection(), $cat, $this->store->now + Builder::CLAIM_SECONDS + 1);
        $this->assertSame($pid, $this->store->mapping(1, 'vps-nvme-4')['productId']);
        $this->assertSame('', $this->store->products[$pid]['settings'][Builder::MARKER_SETTING], 'cleared once open');
    }

    public function testAnotherServersHalfMadeProductIsNeverTakenOver(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->store->failAt = ['saveMapping' => 1];
        $this->build($this->selection(['cx_server_group' => '5']), $cat, null, 2);
        $other = (int) array_key_first($this->store->products);
        $this->store->claim(1, 'vps-nvme-4', 'vps', $this->store->now - Builder::CLAIM_SECONDS - 1);
        $this->build($this->selection(), $cat);
        $this->assertCount(2, $this->store->products, 'server 1 makes its own product');
        $this->assertNotSame($other, $this->store->mapping(1, 'vps-nvme-4')['productId']);
    }

    public function testADoubleClickCannotWriteAProductTwice(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]), $cat);
        $pid = (int) array_key_first($this->store->products);
        $s = $this->selection();
        $prepared = $this->builder()->prepare($s, $cat);
        // The first click holds the row while it writes; the second, a moment later, is turned away.
        $this->assertTrue($this->store->lock(1, 'vps-nvme-4', 0, $this->store->now - 5));
        $second = $this->builder()->apply($prepared, $s, $this->store->now);
        $this->assertSame('warning', $second[0]['level']);
        $this->assertStringContainsString('being changed by another request', $second[0]['text']);
        $this->assertCount(1, $this->store->optionEntries($pid, 'Plan'), 'nothing was added');
        $this->store->unlock(1, 'vps-nvme-4', $this->store->now - 5);
        $this->assertSame('success', $this->builder()->apply($prepared, $s, $this->store->now)[0]['level']);
        $this->assertCount(2, $this->store->optionEntries($pid, 'Plan'));
        $this->assertSame(0, $this->store->mapping(1, 'vps-nvme-4')['claimedAt'], 'the row is free again');
    }

    public function testAFailureWhileShowingTheProductIsFinishedOnTheNextRun(): void
    {
        $this->store->failAt = ['openProduct' => 1];
        $cat = new Catalog(CatalogFixtures::plans());
        $first = $this->build($this->selection(), $cat);
        $this->assertSame('danger', $first['messages'][0]['level'], 'the failure hit while showing the product');
        $this->assertSame(1, $this->store->calls['openProduct'], 'it stopped at the step that shows the product');
        $pid = (int) array_key_first($this->store->products);
        $this->assertFalse($this->store->mapping(1, 'vps-nvme-4')['complete'], 'not marked complete before it is shown');
        $this->assertFalse($this->store->orderable($pid));

        $retry = $this->build($this->selection(), $cat);
        $this->assertStringContainsString('Finished setting up', $retry['messages'][0]['text']);
        $this->assertFalse($this->store->products[$pid]['hidden'], 'shown by the next run');
        $this->assertTrue($this->store->orderable($pid));
        $this->assertTrue($this->store->mapping(1, 'vps-nvme-4')['complete']);
    }

    public function testAFailureAfterTheProductIsOpenSaysItIsOpen(): void
    {
        // saveMapping's first call records the new product; its second marks it complete, after it is opened.
        $this->store->failAt = ['saveMapping' => 2];
        $cat = new Catalog(CatalogFixtures::plans());
        $first = $this->build($this->selection(), $cat);
        $pid = (int) array_key_first($this->store->products);
        $this->assertSame(1, $this->store->calls['openProduct']);
        $this->assertSame('danger', $first['messages'][0]['level']);
        $this->assertStringContainsString('open for orders', $first['messages'][0]['text']);
        $this->assertStringNotContainsString('cannot be ordered', $first['messages'][0]['text']);
        $this->assertTrue($this->store->orderable($pid), 'the message matches what customers see');
        $this->assertFalse($this->store->mapping(1, 'vps-nvme-4')['complete']);

        // A retry that stops before it reaches openProduct: the product is still on sale from the first run, and its
        // live prices are not left half rewritten.
        $before = $this->store->pricing;
        $this->store->calls = [];
        $this->store->failAt = ['setSubOptionPricing' => 1];
        $stopped = $this->build($this->selection(), $cat);
        $this->assertArrayNotHasKey('openProduct', $this->store->calls);
        $this->assertSame('danger', $stopped['messages'][0]['level']);
        $this->assertStringContainsString('open for orders', $stopped['messages'][0]['text']);
        $this->assertStringNotContainsString('cannot be ordered', $stopped['messages'][0]['text']);
        $this->assertTrue($this->store->orderable($pid));
        $this->assertSame($before, $this->store->pricing, 'no price changed');

        $this->store->failAt = [];
        $retry = $this->build($this->selection(), $cat);
        $this->assertSame('success', $retry['messages'][0]['level'], $retry['messages'][0]['text']);
        $this->assertTrue($this->store->mapping(1, 'vps-nvme-4')['complete']);
        $this->assertCount(1, $this->store->products);
    }

    public function testFinishingAProductOnSaleKeepsTheCurrenciesTheHostPriced(): void
    {
        // The first run opens the product, then stops before marking it complete.
        $this->store->failAt = ['saveMapping' => 2];
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(), $cat);
        $pid = (int) array_key_first($this->store->products);
        $this->assertFalse($this->store->products[$pid]['hidden']);
        // Meanwhile the host prices it in USD, and adds EUR to WHMCS (no price row for this product yet).
        $this->store->setProductPricing($pid, 2, [1 => '15.00', 12 => '150.00']);
        $this->store->currencies[] = ['id' => 3, 'code' => 'EUR', 'rate' => '0.01100', 'default' => false];

        $this->store->failAt = [];
        $prepared = $this->builder()->prepare($this->selection(), $cat);
        $p = $prepared['products'][0];
        $this->assertSame(Builder::FINISH, $p['mode']);
        $notes = implode(' ', $p['notes']);
        $this->assertStringContainsString('already on sale: its INR prices are written as shown', $notes);
        $this->assertStringContainsString('Its prices in USD are yours and stay as they are', $notes);
        $this->assertStringContainsString('EUR has no price yet and is switched off', $notes);

        $messages = $this->builder()->apply($prepared, $this->selection(), $this->store->now + 60);
        $this->assertSame('success', $messages[0]['level'], $messages[0]['text']);
        $this->assertSame('15.00', $this->store->productPricing($pid, 2)[1], 'the host\'s USD price is never switched off');
        $this->assertSame('150.00', $this->store->productPricing($pid, 2)[12]);
        $this->assertSame(array_fill_keys([1, 3, 6, 12, 24, 36], null), $this->store->productPricing($pid, 3), 'EUR is written off, never free');
        $this->assertSame('1200.00', $this->store->productPricing($pid, 1)[1]);
        $this->assertTrue($this->store->mapping(1, 'vps-nvme-4')['complete']);
    }

    public function testEachServerGetsItsOwnProduct(): void
    {
        $this->store->servers[] = ['id' => 2, 'name' => 'Second account'];
        $this->store->serverGroupsByServer[2] = [['id' => 5, 'name' => 'Second account servers']];
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]), $cat);
        $first = (int) array_key_first($this->store->products);
        $prices = $this->store->productPricing($first, 1);

        $this->build($this->selection(['cx_server_group' => '5', 'cx_markup' => '5']), $cat, null, 2);
        $this->assertCount(2, $this->store->products, 'the second server gets a product of its own');
        $this->assertSame($prices, $this->store->productPricing($first, 1), 'the first server\'s product is untouched');
        $second = $this->store->mapping(2, 'vps-nvme-4')['productId'];
        $this->assertNotSame($first, $second);
        $this->assertSame($first, $this->store->mapping(1, 'vps-nvme-4')['productId']);
        $this->assertSame(5, $this->store->products[$second]['serverGroupId']);
        $this->assertCount(1, (new Sync($this->store))->report($cat, 1));
        $this->assertSame($second, (new Sync($this->store))->report($cat, 2)[0]['productId']);
    }

    public function testAnExistingProductKeepsItsCurrency(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]), $cat);
        $before = $this->store->pricing;
        $run = $this->build($this->selection(['cx_currency' => '2', 'cx_mode' => 'typed', 'cx_typed' => ['vps-nvme-4' => [1 => '20', 12 => '200']]]), $cat);
        $this->assertFalse(Builder::ready($run['prepared']));
        $this->assertStringContainsString('INR', self::problems($run['prepared']));
        $this->assertSame($before, $this->store->pricing);
    }

    public function testUpdatingPricesRepricesUntickedRegionsAndKeepsUntickedCycles(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(), $cat);
        $pid = (int) array_key_first($this->store->products);
        $sg = $this->store->subId($pid, 'vps-nvme-4-singapore');

        // 30% now, Mumbai ticked only, monthly cycle only: Singapore is priced again too; the yearly prices stay.
        $s = $this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']], 'cx_cycles' => ['1'], 'cx_markup' => '30', 'cx_update_prices' => '1']);
        $run = $this->build($s, $cat);
        $this->assertTrue(Builder::ready($run['prepared']), self::problems($run['prepared']));
        $this->assertSame('1300.00', $this->store->productPricing($pid, 1)[1]);
        $this->assertSame('260.00', $this->store->subOptionPricing($sg, 1)[1], '30% on 1,200.00 is 1,560.00: 260.00 over the base');
        $this->assertSame('13200.00', $this->store->productPricing($pid, 1)[12], 'an unticked cycle keeps its live price');
        $this->assertSame('2400.00', $this->store->subOptionPricing($sg, 1)[12], 'and its live extra');
        $this->assertStringContainsString('other cycles keep their prices', $run['messages'][0]['text']);
    }

    public function testThePreviewOfAnExistingProductShowsWhatCustomersPay(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]), $cat);
        $pid = (int) array_key_first($this->store->products);
        $this->store->setProductPricing($pid, 1, [1 => '1250.00', 12 => '13200.00']);
        $p = $this->builder()->prepare($this->selection(), $cat)['products'][0];
        $lines = [];
        foreach ($p['lines'] as $l) {
            $lines[$l['region'] . ' ' . $l['months']] = [$l['sell'], $l['kept']];
        }
        $this->assertSame([125000, true], $lines['Mumbai 1'], 'Mumbai keeps the host\'s live price');
        // Singapore sells at 1,440.00 (20% on 1,200.00): 1,250.00 plus an extra of 190.00.
        $this->assertSame([144000, false], $lines['Singapore 1']);
        $this->assertSame([1560000, false], $lines['Singapore 12']);
    }

    public function testTheUpdatePreviewShowsACycleSoldWithNoClouduxePrice(): void
    {
        $this->build($this->selection(), new Catalog(CatalogFixtures::plans()));
        // Singapore loses its yearly price; the product still sells yearly.
        $cat = new Catalog(CatalogFixtures::plans(['vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => null])]));
        $prepared = $this->builder()->prepare($this->selection(), $cat);
        $p = $prepared['products'][0];
        $unpriced = array_values(array_filter($p['lines'], static fn (array $l): bool => !empty($l['unpriced'])));
        $this->assertCount(1, $unpriced);
        $this->assertSame(['vps-nvme-4-singapore', 12, null, 1560000], [$unpriced[0]['planId'], $unpriced[0]['months'], $unpriced[0]['cost'], $unpriced[0]['sell']]);
        $this->assertStringContainsString('Singapore: no Clouduxe price for 12 months, which you sell', implode(' ', $p['warnings']));
        $this->assertTrue(Builder::ready($prepared), 'a warning, never a block on an unrelated update');
        $html = \Clouduxe\BillingModules\WhmcsCatalog\View::linesTable($p['lines'], $prepared['context']);
        $this->assertStringContainsString('No Clouduxe price', $html);
        $this->assertStringContainsString('excluding tax', $html);
    }

    public function testANewRegionIsRefusedWhileTheProductSellsInAnotherCurrency(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]), $cat);
        $pid = (int) array_key_first($this->store->products);
        $this->store->setProductPricing($pid, 2, [1 => '15.00']);
        $run = $this->build($this->selection(), $cat);
        $this->assertFalse(Builder::ready($run['prepared']));
        $this->assertStringContainsString('also sold in USD', self::problems($run['prepared']));
    }

    public function testSyncChecksEveryCurrencyTheProductIsOn(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(), $cat);
        $pid = (int) array_key_first($this->store->products);
        // The host switches USD on with one price for the product but leaves the regions' USD extras at 0.00.
        // Singapore costs INR 1,200.00, about USD 14.40 at WHMCS's rate: USD 13.00 is below that.
        $this->store->setProductPricing($pid, 2, [1 => '13.00']);
        $e = (new Sync($this->store))->report($cat, 1)[0];
        $this->assertTrue($e['below']);
        $this->assertSame(['INR', 'USD'], $e['currencies']);
        $usd = array_values(array_filter($e['lines'], static fn (array $l): bool => $l['currency'] === 'USD' && $l['planId'] === 'vps-nvme-4-singapore'));
        $this->assertSame(1300, $usd[0]['sell']);
        $this->assertSame(1440, $usd[0]['costInSell']);
        $this->assertTrue($usd[0]['below']);
    }

    public function testANewProductCannotBeOrderedUntilItIsCompleteAndItsPricesComeLast(): void
    {
        $this->build($this->selection(), new Catalog(CatalogFixtures::plans()));
        $pid = (int) array_key_first($this->store->products);
        $w = $this->store->writes;
        $lastSub = max(array_keys($w, 'setSubOptionPricing', true));
        $prices = array_keys($w, 'setProductPricing', true);
        $open = array_search('openProduct', $w, true);
        $this->assertLessThan(min($prices), array_search('addProduct', $w, true));
        $this->assertLessThan(min($prices), $lastSub, 'every region\'s extra is written before the product\'s price');
        $this->assertLessThan($open, max($prices), 'the prices are written before the product is opened');
        $this->assertLessThan(max(array_keys($w, 'saveMapping', true)), $open, 'it is opened before it is marked complete');
        $this->assertTrue($this->store->orderable($pid));
        $this->assertFalse($this->store->products[$pid]['retired']);
        $this->assertFalse($this->store->products[$pid]['stockcontrol']);
    }

    public function testEveryCurrencyIsOffTheMomentTheProductExists(): void
    {
        $this->store->failAt = ['createConfigGroup' => 1];
        $this->build($this->selection(), new Catalog(CatalogFixtures::plans()));
        $pid = (int) array_key_first($this->store->products);
        foreach ([1, 2] as $currency) {
            $this->assertSame(array_fill_keys([1, 3, 6, 12, 24, 36], null), $this->store->productPricing($pid, $currency));
        }
        $this->assertTrue($this->store->products[$pid]['retired']);
        $this->assertFalse($this->store->orderable($pid), 'not even through cart.php?a=add&pid=' . $pid);
    }

    public function testAPriceUpdateKeepsTheHostsSetupFees(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(), $cat);
        $pid = (int) array_key_first($this->store->products);
        $this->assertSame('0.00', $this->store->pricing['product:' . $pid . ':1']['setup'][1], 'a new pricing row has no setup fee');
        $this->store->pricing['product:' . $pid . ':1']['setup'][1] = '499.00';
        $this->build($this->selection(['cx_markup' => '25', 'cx_update_prices' => '1']), $cat);
        $this->assertSame('1250.00', $this->store->productPricing($pid, 1)[1]);
        $this->assertSame('499.00', $this->store->pricing['product:' . $pid . ':1']['setup'][1]);
    }

    public function testAPriceUpdateThatStopsPartWayChangesNoPrice(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(), $cat);
        $pid = (int) array_key_first($this->store->products);
        $before = $this->store->pricing;
        $row = $this->store->mapping(1, 'vps-nvme-4');
        // Mumbai's extra is written, then Singapore's fails, before the product's own price.
        $this->store->calls = [];
        $this->store->failAt = ['setSubOptionPricing' => 2];
        $run = $this->build($this->selection(['cx_markup' => '25', 'cx_update_prices' => '1']), $cat);
        $this->assertSame('danger', $run['messages'][0]['level']);
        $this->assertStringContainsString('Nothing was changed on it', $run['messages'][0]['text']);
        $this->assertSame($before, $this->store->pricing, 'no region and no cycle shows a new price');
        $this->assertSame($row['cost'], $this->store->mapping(1, 'vps-nvme-4')['cost']);
        $this->assertSame(0, $this->store->mapping(1, 'vps-nvme-4')['claimedAt'], 'the row is free again');
        $this->assertTrue($this->store->orderable($pid), 'still on sale at its old prices');

        // On tables that cannot roll back, the same failure never claims nothing changed.
        $this->store->nonTransactional = ['tblpricing'];
        $this->store->calls = [];
        $run = $this->build($this->selection(['cx_markup' => '25', 'cx_update_prices' => '1']), $cat);
        $this->assertStringNotContainsString('Nothing was changed', $run['messages'][0]['text']);
        $this->assertStringContainsString('cannot undo a write that stops part way', $run['messages'][0]['text']);
        $this->assertStringContainsString('Open Sync to check it', $run['messages'][0]['text']);
        $this->store->nonTransactional = null;
        $this->store->calls = [];
        $run = $this->build($this->selection(['cx_markup' => '25', 'cx_update_prices' => '1']), $cat);
        $this->assertStringNotContainsString('Nothing was changed', $run['messages'][0]['text'], 'engines unknown: not taken as safe');
    }

    public function testANewRegionIsNeverAddedWithoutItsPrice(): void
    {
        $cat = new Catalog(CatalogFixtures::plans());
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]), $cat);
        $pid = (int) array_key_first($this->store->products);
        $before = $this->store->pricing;
        // Singapore's entry is made, then writing its price fails.
        $this->store->calls = [];
        $this->store->failAt = ['setSubOptionPricing' => 1];
        $run = $this->build($this->selection(), $cat);
        $this->assertSame(1, $this->store->calls['createSubOption']);
        $this->assertSame('danger', $run['messages'][0]['level']);
        $this->assertNull($this->store->subId($pid, 'vps-nvme-4-singapore'), 'the entry is gone with its price');
        $this->assertCount(1, $this->store->optionEntries($pid, 'Plan'));
        $this->assertSame($before, $this->store->pricing);

        $this->store->failAt = [];
        $this->assertSame('success', $this->build($this->selection(), $cat)['messages'][0]['level']);
        $this->assertSame('240.00', $this->store->subOptionPricing($this->store->subId($pid, 'vps-nvme-4-singapore'), 1)[1]);
    }

    public function testAProxyNeedsAProfileFromItsOwnList(): void
    {
        $base = ['cx_regions' => ['proxy-game' => ['proxy-game']], 'cx_cycles' => ['1'], 'cx_ports' => ['proxy-game' => 'udp:27015']];
        $api = new FakeGateway(['getPlan' => static fn (string $id): array => ['orderForm' => ['images' => [], 'profiles' => []]]]);
        $builder = new Builder($this->store, new CatalogReader($api, $this->store, 1), 1);
        $prepared = $builder->prepare($this->selection($base + ['cx_profile' => ['proxy-game' => 'game']]), new Catalog(CatalogFixtures::plans()));
        $this->assertFalse(Builder::ready($prepared), 'with no profile listed, none is taken on trust');
        $this->assertStringContainsString('no protection profile', self::problems($prepared));
    }

    public function testAServerPlanWithNoUsableRegionIsRefusedNotSoldAsAProxy(): void
    {
        $cat = new Catalog(CatalogFixtures::plans([
            'vps-odd' => CatalogFixtures::plan('vps-odd', 'vps', 'VPS odd', null, [1 => 100000]),
            'vps-bad-region' => CatalogFixtures::plan('vps-bad-region', 'vps', 'VPS bad', 'Mumbai DC!', [1 => 100000]),
        ]));
        $this->assertNull($cat->plan('vps-bad-region'), 'a region this page cannot name leaves the plan out');
        $prepared = $this->builder()->prepare($this->selection(['cx_regions' => ['vps-odd' => ['vps-odd']]]), $cat);
        $this->assertFalse(Builder::ready($prepared));
        $this->assertFalse($prepared['products'][0]['proxy']);
        $this->assertStringContainsString('no region', self::problems($prepared));
    }
}
