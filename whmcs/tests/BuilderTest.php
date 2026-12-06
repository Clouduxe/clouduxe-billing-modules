<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\WhmcsCatalog\Builder;
use Clouduxe\BillingModules\WhmcsCatalog\Catalog;
use Clouduxe\BillingModules\WhmcsCatalog\CatalogReader;
use Clouduxe\BillingModules\WhmcsCatalog\PricingError;
use Clouduxe\BillingModules\WhmcsCatalog\Selection;
use PHPUnit\Framework\TestCase;

final class BuilderTest extends TestCase
{
    private MemoryCatalogStore $store;
    private FakeGateway $api;

    protected function setUp(): void
    {
        $this->store = new MemoryCatalogStore();
        $this->api = new FakeGateway([
            'listPlans' => CatalogFixtures::plans(),
            'getPlan' => static fn (string $id): array => CatalogFixtures::planDetail($id),
        ]);
    }

    private function builder(): Builder
    {
        return new Builder($this->store, new CatalogReader($this->api, $this->store, 1), 1);
    }

    private function catalog(array $over = []): Catalog
    {
        return new Catalog(CatalogFixtures::plans($over));
    }

    private function selection(array $over = []): Selection
    {
        return Selection::fromInput(array_replace([
            'cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai', 'vps-nvme-4-singapore']],
            'cx_group' => '2',
            'cx_server_group' => '4',
            'cx_images' => ['ubuntu-24.04', 'debian-12', 'windows-2022'],
            'cx_cycles' => ['1', '12'],
            'cx_currency' => '1',
            'cx_mode' => 'markup',
            'cx_markup' => '20',
            'cx_rounding' => 'none',
        ], $over));
    }

    /** @return list<array{level: string, text: string}> */
    private function build(?Selection $s = null, ?Catalog $c = null): array
    {
        $s ??= $this->selection();
        $prepared = $this->builder()->prepare($s, $c ?? $this->catalog());
        $this->assertTrue(Builder::ready($prepared), json_encode(array_map(static fn ($p) => $p['problems'], $prepared['products'])));
        return $this->builder()->apply($prepared, $s, $this->store->now);
    }

    public function testCreatesAProductLikeOneSetUpByHand(): void
    {
        $messages = $this->build();
        $this->assertSame('success', $messages[0]['level'], $messages[0]['text']);
        $this->assertCount(1, $this->store->products);
        $pid = array_key_first($this->store->products);
        $p = $this->store->products[$pid];
        $this->assertSame('VPS NVMe 4', $p['name']);
        $this->assertSame('server', $p['type']);
        $this->assertSame(2, $p['groupId']);
        $this->assertSame(4, $p['serverGroupId']);
        $this->assertSame('vps-nvme-4-mumbai', $p['settings'][1], 'the Plan setting: the default region');
        $this->assertSame('ubuntu-24.04', $p['settings'][2], 'the Operating system setting: the first chosen image');
        $this->assertSame('match', $p['settings'][3], 'billing cycle: match the service');
        $this->assertSame(['vps-nvme-4-mumbai|Mumbai', 'vps-nvme-4-singapore|Singapore'], $this->store->optionEntries($pid, 'Plan'));
        $this->assertSame(['ubuntu-24.04|Ubuntu 24.04', 'debian-12|Debian 12'], $this->store->optionEntries($pid, 'Operating System'), 'Windows is offered in Mumbai only, so it is left out');
    }

    public function testPricesGoInTheChosenCurrencyAndOtherCurrenciesAreOffNeverFree(): void
    {
        $this->build();
        $pid = array_key_first($this->store->products);
        // 20% on INR 1,000.00 (Mumbai) and INR 1,200.00 (Singapore) a month; 11,000 and 13,000 a year.
        $this->assertSame([1 => '1200.00', 3 => null, 6 => null, 12 => '13200.00', 24 => null, 36 => null], $this->store->productPricing($pid, 1));
        $this->assertSame([1 => null, 3 => null, 6 => null, 12 => null, 24 => null, 36 => null], $this->store->productPricing($pid, 2), 'USD: off until the host prices it');
        $sg = $this->store->subId($pid, 'vps-nvme-4-singapore');
        $mum = $this->store->subId($pid, 'vps-nvme-4-mumbai');
        $this->assertSame('240.00', $this->store->subOptionPricing($sg, 1)[1], 'Singapore adds its difference on its Plan entry');
        $this->assertSame('2400.00', $this->store->subOptionPricing($sg, 1)[12]);
        $this->assertSame('0.00', $this->store->subOptionPricing($mum, 1)[1]);
        foreach ($this->store->pricing as $key => $prices) {
            if (str_starts_with($key, 'product:')) {
                foreach ($prices as $v) {
                    $this->assertNotSame('0.00', $v, 'a product cycle is never priced at zero');
                }
            }
        }
    }

    public function testTheMappingRecordsPlansAndCostAtCreation(): void
    {
        $this->build();
        $row = $this->store->mapping(1, 'vps-nvme-4');
        $this->assertSame(array_key_first($this->store->products), $row['productId']);
        $this->assertSame(['mumbai' => 'vps-nvme-4-mumbai', 'singapore' => 'vps-nvme-4-singapore'], $row['planIds']);
        $this->assertSame(100000, $row['cost']['vps-nvme-4-mumbai'][1]);
        $this->assertSame('INR', $row['currency']);
        $this->assertSame(['mode' => 'markup', 'percentBp' => 2000, 'fixedPerMonth' => 0, 'rounding' => 'none'], $row['rule']);
    }

    public function testRunningAgainNeverDuplicates(): void
    {
        $this->build();
        $again = $this->build();
        $this->assertCount(1, $this->store->products, 'still one product');
        $this->assertSame('info', $again[0]['level']);
        $this->assertStringContainsString('is already product #', $again[0]['text']);
        $this->assertStringContainsString('prices left as they are', $again[0]['text']);
        $pid = array_key_first($this->store->products);
        $this->assertCount(2, $this->store->optionEntries($pid, 'Plan'), 'no entry added twice');
        $this->assertCount(2, $this->store->optionEntries($pid, 'Operating System'));
    }

    public function testRunningAgainAddsANewRegionAndKeepsPricesUnlessAsked(): void
    {
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]));
        $pid = array_key_first($this->store->products);
        $this->store->setProductPricing($pid, 1, [1 => '1500.00', 12 => '15000.00']);
        $msg = $this->build();
        $this->assertStringContainsString('added Singapore', $msg[0]['text']);
        $this->assertSame(['vps-nvme-4-mumbai|Mumbai', 'vps-nvme-4-singapore|Singapore'], $this->store->optionEntries($pid, 'Plan'));
        $this->assertSame('1500.00', $this->store->productPricing($pid, 1)[1], 'the host\'s own price is kept');
        $this->assertArrayHasKey('vps-nvme-4-singapore', $this->store->mapping(1, 'vps-nvme-4')['cost']);

        $msg = $this->build($this->selection(['cx_update_prices' => '1']));
        $this->assertStringContainsString('prices updated', $msg[0]['text']);
        $this->assertSame('1200.00', $this->store->productPricing($pid, 1)[1]);
        $this->assertCount(1, $this->store->products);
    }

    public function testAProductDeletedInWhmcsIsMadeAgain(): void
    {
        $this->build();
        $old = array_key_first($this->store->products);
        unset($this->store->products[$old]);
        $msg = $this->build();
        $this->assertSame('success', $msg[0]['level']);
        $this->assertStringContainsString('earlier product #' . $old . ' was deleted', $msg[0]['text']);
        $this->assertNotSame($old, $this->store->mapping(1, 'vps-nvme-4')['productId']);
    }

    public function testASizeClaimedByAnotherRequestIsSkipped(): void
    {
        $this->assertTrue($this->store->claim(1, 'vps-nvme-4', 'vps', $this->store->now - 30));
        $msg = $this->build();
        $this->assertSame('warning', $msg[0]['level']);
        $this->assertStringContainsString('being set up by another request', $msg[0]['text']);
        $this->assertSame([], $this->store->products);
        $this->assertFalse($this->store->claim(1, 'vps-nvme-4', 'vps', $this->store->now), 'the server and size key are unique');
        $this->assertTrue($this->store->claim(2, 'vps-nvme-4', 'vps', $this->store->now), 'another server may claim the same size');

        $this->store->catalog['1:vps-nvme-4']['claimedAt'] = $this->store->now - Builder::CLAIM_SECONDS - 1;
        $this->assertSame('success', $this->build()[0]['level'], 'a stale claim is taken over');
    }

    public function testAFailureBeforeTheProductLeavesNothingBehind(): void
    {
        $this->store->failAt = ['addProduct' => 1];
        $msg = $this->build();
        $this->assertSame('danger', $msg[0]['level']);
        $this->assertStringContainsString('was not created', $msg[0]['text']);
        $this->assertNull($this->store->mapping(1, 'vps-nvme-4'), 'the claim is released');
        $this->assertSame('success', $this->build()[0]['level']);
        $this->assertCount(1, $this->store->products);
    }

    public function testAFailureAfterTheProductIsFinishedByRunningAgain(): void
    {
        $this->store->failAt = ['setProductPricing' => 1];
        $msg = $this->build();
        $this->assertStringContainsString('Run Create again to finish it', $msg[0]['text']);
        $this->assertCount(1, $this->store->products);
        $pid = array_key_first($this->store->products);
        $this->assertTrue($this->store->products[$pid]['hidden'], 'a half-made product is never on the order form');
        $this->assertFalse($this->store->orderable($pid), 'nor can it be ordered by its link');
        $this->assertFalse($this->store->mapping(1, 'vps-nvme-4')['complete']);

        // Run again without "update prices": the product is still finished in full.
        $retry = $this->build();
        $this->assertSame('success', $retry[0]['level'], $retry[0]['text']);
        $this->assertStringContainsString('Finished setting up', $retry[0]['text']);
        $this->assertCount(1, $this->store->products, 'no second product');
        $this->assertSame('1200.00', $this->store->productPricing($pid, 1)[1]);
        $this->assertNull($this->store->productPricing($pid, 2)[1], 'other currencies are off');
        $this->assertCount(2, $this->store->optionEntries($pid, 'Plan'));
        $this->assertFalse($this->store->products[$pid]['hidden'], 'shown once complete');
        $this->assertTrue($this->store->mapping(1, 'vps-nvme-4')['complete']);
    }

    public function testAProductIsShownOnlyOnceCompleteAndNeverUnhiddenByAnUpdate(): void
    {
        $this->build();
        $pid = array_key_first($this->store->products);
        $this->assertFalse($this->store->products[$pid]['hidden']);
        $this->store->setProductHidden($pid, true);
        $this->build($this->selection(['cx_update_prices' => '1']));
        $this->assertTrue($this->store->products[$pid]['hidden'], 'a product the host or Sync hid stays hidden');
    }

    public function testANewRegionIsPricedFromTheLiveProductPrice(): void
    {
        $this->build($this->selection(['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]));
        $pid = array_key_first($this->store->products);
        // The host lowers the price by hand to INR 1,050.00 a month (still above the Mumbai cost of 1,000.00).
        $this->store->setProductPricing($pid, 1, [1 => '1050.00', 12 => '13200.00']);
        $this->build();
        $sg = $this->store->subId($pid, 'vps-nvme-4-singapore');
        // Singapore sells at 1,440.00 (20% on 1,200.00): its extra is measured from the live 1,050.00, not from 1,200.00.
        $this->assertSame('390.00', $this->store->subOptionPricing($sg, 1)[1]);
        $this->assertSame('2400.00', $this->store->subOptionPricing($sg, 1)[12]);
        $this->assertSame('1050.00', $this->store->productPricing($pid, 1)[1], 'the host\'s price is kept');
        $e = (new \Clouduxe\BillingModules\WhmcsCatalog\Sync($this->store))->report($this->catalog(), 1)[0];
        $this->assertFalse($e['below'], 'no region ends up below cost');
    }

    public function testANewGroupAndServerGroupAreMadeOnce(): void
    {
        $this->store->serverGroupsByServer = [];
        $s = $this->selection([
            'cx_group' => '0', 'cx_group_name' => 'Clouduxe VPS', 'cx_server_group' => '0',
            'cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai'], 'vps-nvme-2' => ['vps-nvme-2-mumbai']],
        ]);
        $this->build($s);
        $this->assertCount(2, $this->store->products);
        $this->assertCount(2, $this->store->productGroups);
        $this->assertCount(1, $this->store->serverGroupsByServer[1]);
        $groups = array_unique(array_column($this->store->products, 'groupId'));
        $this->assertCount(1, $groups);
    }

    public function testTwoCreatesRacingForANewGroupShareOneGroupAndOneServerGroup(): void
    {
        $this->store->serverGroupsByServer = [];
        $new = ['cx_group' => '0', 'cx_group_name' => 'Clouduxe VPS', 'cx_server_group' => '0'];
        $sa = $this->selection($new + ['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai']]]);
        $sb = $this->selection(['cx_group_name' => ' clouduxe   vps '] + $new + ['cx_regions' => ['vps-nvme-2' => ['vps-nvme-2-mumbai']], 'cx_images' => ['ubuntu-24.04']]);
        // Both requests prepare while neither group exists, then A runs to the end before B applies.
        $a = $this->builder()->prepare($sa, $this->catalog());
        $b = $this->builder()->prepare($sb, $this->catalog());
        $this->assertSame([0, 0, 0, 0], [$a['group']['id'], $a['serverGroup']['id'], $b['group']['id'], $b['serverGroup']['id']]);
        $this->assertSame('success', $this->builder()->apply($a, $sa, $this->store->now)[0]['level']);
        $msg = $this->builder()->apply($b, $sb, $this->store->now + 1);
        $this->assertSame('success', $msg[0]['level'], $msg[0]['text']);

        $this->assertCount(2, $this->store->productGroups, 'one new product group, not two');
        $this->assertCount(1, $this->store->serverGroupsByServer[1], 'one new server group, not two');
        $this->assertCount(2, $this->store->products);
        $this->assertCount(1, array_unique(array_column($this->store->products, 'groupId')), 'B used the group A made');
        $this->assertCount(1, array_unique(array_column($this->store->products, 'serverGroupId')));
        $this->assertNull($this->store->mapping(0, Builder::groupClaimKey('Clouduxe VPS')), 'the group claim is freed');
        $this->assertNull($this->store->mapping(0, Builder::serverGroupClaimKey(1)));
        $this->assertSame(Builder::groupClaimKey('Clouduxe VPS'), Builder::groupClaimKey(' clouduxe   VPS '), 'one claim for one name');
        $this->assertSame(Builder::groupClaimKey('R&D'), Builder::groupClaimKey('r&amp;d'));
        $this->assertLessThanOrEqual(100, strlen(Builder::groupClaimKey(str_repeat('x', 100))), 'fits size_key');
    }

    public function testACreateThatFindsTheGroupClaimHeldRefusesAndMakesNothing(): void
    {
        $this->store->serverGroupsByServer = [];
        $s = $this->selection(['cx_group' => '0', 'cx_group_name' => 'Clouduxe VPS', 'cx_server_group' => '0']);
        $prepared = $this->builder()->prepare($s, $this->catalog());
        // Another request is making this group right now.
        $this->assertTrue($this->store->claim(0, Builder::groupClaimKey('clouduxe vps'), 'group', $this->store->now - 5));
        $msg = $this->builder()->apply($prepared, $s, $this->store->now);
        $this->assertSame('warning', $msg[0]['level']);
        $this->assertStringContainsString('another Create is making the product group "Clouduxe VPS" right now', $msg[0]['text']);
        $this->assertCount(1, $this->store->productGroups, 'no group made');
        $this->assertSame([], $this->store->serverGroupsByServer, 'no server group made');
        $this->assertSame([], $this->store->products);
        $this->assertNull($this->store->mapping(1, 'vps-nvme-4'), 'no size was claimed');

        // The same for the server group.
        $this->store->catalog = [];
        $this->assertTrue($this->store->claim(0, Builder::serverGroupClaimKey(1), 'group', $this->store->now - 5));
        $msg = $this->builder()->apply($prepared, $s, $this->store->now);
        $this->assertStringContainsString('another Create is making the server group', $msg[0]['text']);
        $this->assertSame([], $this->store->serverGroupsByServer);
        $this->assertSame([], $this->store->products);

        // A claim left by a request that stopped is taken over.
        $this->store->catalog[array_key_first($this->store->catalog)]['claimedAt'] = $this->store->now - Builder::CLAIM_SECONDS - 1;
        $msg = $this->builder()->apply($prepared, $s, $this->store->now);
        $this->assertSame('success', $msg[0]['level'], $msg[0]['text']);
        $this->assertCount(1, $this->store->serverGroupsByServer[1]);
        $this->assertSame([], array_filter($this->store->catalog, static fn (array $r): bool => $r['serverId'] === 0), 'every group claim is freed');
    }

    public function testAGroupMadeByAStoppedRequestIsFoundNotMadeAgain(): void
    {
        $s = $this->selection(['cx_group' => '0', 'cx_group_name' => 'Clouduxe VPS']);
        $prepared = $this->builder()->prepare($s, $this->catalog());
        // A request made the group, then stopped before freeing its claim.
        $this->store->productGroups[] = ['id' => 60, 'name' => 'Clouduxe VPS'];
        $this->store->claim(0, Builder::groupClaimKey('Clouduxe VPS'), 'group', $this->store->now - Builder::CLAIM_SECONDS - 1);
        $msg = $this->builder()->apply($prepared, $s, $this->store->now);
        $this->assertSame('success', $msg[0]['level'], $msg[0]['text']);
        $this->assertCount(2, $this->store->productGroups);
        $this->assertSame(60, $this->store->products[array_key_first($this->store->products)]['groupId']);
    }

    public function testASizeMadeByAnotherRequestSinceThePreviewIsLeftAlone(): void
    {
        $s = $this->selection();
        $stale = $this->builder()->prepare($s, $this->catalog());
        $this->build();
        $pid = (int) array_key_first($this->store->products);
        $msg = $this->builder()->apply($stale, $s, $this->store->now + 1);
        $this->assertSame('warning', $msg[0]['level']);
        $this->assertStringContainsString('by another request since the preview', $msg[0]['text']);
        $this->assertCount(1, $this->store->products, 'no second product');
        $this->assertSame($pid, $this->store->mapping(1, 'vps-nvme-4')['productId'], 'the first product stays recorded');
    }

    public function testAProxyGetsItsProfilePortsAndOriginFields(): void
    {
        $s = $this->selection(['cx_regions' => ['proxy-game' => ['proxy-game']], 'cx_cycles' => ['1'], 'cx_profile' => ['proxy-game' => 'game'], 'cx_ports' => ['proxy-game' => 'udp:27015-27030']]);
        $this->build($s);
        $pid = array_key_first($this->store->products);
        $p = $this->store->products[$pid];
        $this->assertSame('other', $p['type']);
        $this->assertSame(['proxy-game', '', 'match', 'game', 'udp:27015-27030'], [$p['settings'][1], $p['settings'][2], $p['settings'][3], $p['settings'][5], $p['settings'][6]]);
        $this->assertSame(['Origin IP', 'Origin Port'], array_keys($this->store->customFields[$pid]));
        $this->assertSame([], $this->store->optionEntries($pid, 'Plan'));

        $bad = $this->builder()->prepare($this->selection(['cx_regions' => ['proxy-game' => ['proxy-game']], 'cx_profile' => ['proxy-game' => 'nope'], 'cx_ports' => ['proxy-game' => 'http:80']]), $this->catalog());
        $this->assertFalse(Builder::ready($bad));
        $this->assertCount(2, $bad['products'][0]['problems']);
    }

    public function testOnlyIdsFromTheCatalogAreAccepted(): void
    {
        foreach ([
            ['cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai', 'vps-nvme-4-mars']]],
            ['cx_regions' => ['free-text' => ['free-text']]],
            ['cx_regions' => ['vps-nvme-4' => ['vps-nvme-2-mumbai']]],
            ['cx_images' => ['ubuntu-24.04', 'my-own-image']],
            ['cx_group' => '999'],
            ['cx_server_group' => '999'],
            ['cx_currency' => '9'],
            ['cx_cycles' => ['2']],
            ['cx_group' => '0', 'cx_group_name' => ''],
        ] as $over) {
            try {
                $this->builder()->prepare($this->selection($over), $this->catalog());
                $this->fail('accepted ' . json_encode($over));
            } catch (PricingError $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame([], $this->api->callsTo('createOrder'));
    }

    public function testBelowCostAndCurrencyMismatchBlockCreation(): void
    {
        $typedLow = $this->selection(['cx_mode' => 'typed', 'cx_typed' => ['vps-nvme-4' => [1 => '1100', 12 => '20000']]]);
        $prepared = $this->builder()->prepare($typedLow, $this->catalog());
        $this->assertFalse(Builder::ready($prepared), 'INR 1,100.00 is below the Singapore cost of INR 1,200.00');

        $this->expectException(PricingError::class);
        $this->builder()->prepare($this->selection(['cx_currency' => '2']), $this->catalog());
    }

    public function testTheFingerprintChangesWhenACostChanges(): void
    {
        $a = $this->builder()->prepare($this->selection(), $this->catalog());
        $b = $this->builder()->prepare($this->selection(), $this->catalog());
        $this->assertSame($a['fingerprint'], $b['fingerprint']);
        $dearer = $this->catalog(['vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100100, 12 => 1100000])]);
        $c = $this->builder()->prepare($this->selection(), $dearer);
        $this->assertNotSame($a['fingerprint'], $c['fingerprint']);
    }

    public function testSoldOutRegionsAreWarnedAndNotTheDefault(): void
    {
        $catalog = $this->catalog(['vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 100000, 12 => 1100000], false)]);
        $prepared = $this->builder()->prepare($this->selection(), $catalog);
        $this->assertStringContainsString('sold out', $prepared['products'][0]['warnings'][0]);
        $this->assertSame('vps-nvme-4-singapore', $prepared['products'][0]['defaultPlan']);
    }
}
