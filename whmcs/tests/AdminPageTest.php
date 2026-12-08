<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Whmcs\Tests;

use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\WhmcsCatalog\AdminPage;
use PHPUnit\Framework\TestCase;

final class AdminPageTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const SESSION = 'sess-admin';
    private const TOKEN = 'cxk_live_secretvalue0123456789';

    private MemoryCatalogStore $store;
    private FakeGateway $api;
    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->store = new MemoryCatalogStore();
        $this->api = new FakeGateway([
            'currentToken' => ['scopes' => ServiceManager::REQUIRED_SCOPES, 'livemode' => true],
            'getAccount' => ['billingCurrency' => 'INR', 'apiOrdering' => true],
            'getWallet' => ['balances' => [['amount' => 250000, 'currency' => 'INR']]],
            'listPlans' => CatalogFixtures::plans(),
            'getPlan' => static fn (string $id): array => CatalogFixtures::planDetail($id),
        ]);
    }

    private function page(int $adminId = 1): AdminPage
    {
        return new AdminPage(
            $this->store,
            fn (int $serverId) => $this->api,
            self::SECRET,
            self::SESSION,
            $adminId,
            'addonmodules.php?module=clouduxecatalog',
            '',
            function (string $line): void {
                $this->logged[] = $line;
            },
            fn (): int => $this->store->now,
        );
    }

    private function token(int $adminId = 1): string
    {
        return FormToken::make(self::SECRET, self::SESSION, 'whmcs-addon:' . $adminId);
    }

    private function selection(): array
    {
        return [
            'cx_regions' => ['vps-nvme-4' => ['vps-nvme-4-mumbai', 'vps-nvme-4-singapore']],
            'cx_group' => '2', 'cx_server_group' => '4', 'cx_images' => ['ubuntu-24.04'], 'cx_cycles' => ['1', '12'],
            'cx_currency' => '1', 'cx_mode' => 'markup', 'cx_markup' => '20', 'cx_rounding' => '99',
        ];
    }

    /** The value of a hidden input in the page. */
    private function hiddenValue(string $html, string $name): string
    {
        $this->assertSame(1, preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $html, $m), 'no ' . $name . ' in the page');
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }

    public function testTheOverviewShowsConnectionCurrencyWalletAndCatalog(): void
    {
        $html = $this->page()->handle('GET', [], []);
        $this->assertStringContainsString('Connected', $html);
        $this->assertStringContainsString('INR 2,500.00', $html, 'wallet credit');
        $this->assertStringContainsString('VPS NVMe 4', $html);
        $this->assertStringContainsString('Sold out', $html);
        $this->assertStringContainsString('INR 1,000.00', $html, 'the cost per cycle');
        $this->assertStringContainsString('name="cx_token" value="' . $this->token() . '"', $html);
        $this->assertStringNotContainsString('secretvalue', $html, 'the token is never shown');
    }

    public function testAPostWithoutTheFormTokenDoesNothing(): void
    {
        $page = $this->page();
        foreach ([[], ['cx_token' => 'forged'], ['cx_token' => $this->token(2)]] as $tokens) {
            $html = $page->handle('POST', ['action' => 'create'], $tokens + ['cx_selection' => json_encode($this->selection()), 'cx_fingerprint' => 'x']);
            $this->assertStringContainsString('This form has expired', $html);
        }
        $this->assertSame([], $this->api->calls, 'not even the API is called');
        $this->assertSame([], $this->store->products);
    }

    public function testAGetNeverChangesAnything(): void
    {
        $this->page()->handle('GET', ['action' => 'create'], ['cx_selection' => json_encode($this->selection())]);
        $this->page()->handle('GET', ['action' => 'sync_apply', 'cx_op' => 'hide'], []);
        $this->assertSame([], $this->store->products);
        $this->assertSame([], $this->store->catalog);
    }

    public function testChooseThenPreviewThenCreate(): void
    {
        $page = $this->page();
        $form = $page->handle('POST', ['action' => 'configure'], ['cx_token' => $this->token(), 'cx_pick' => ['size:vps-nvme-4']]);
        $this->assertStringContainsString('name="cx_regions[vps-nvme-4][]" value="vps-nvme-4-mumbai" checked', $form);
        $this->assertStringContainsString('Ubuntu 24.04', $form);

        $preview = $page->handle('POST', ['action' => 'preview'], ['cx_token' => $this->token()] + $this->selection());
        $this->assertStringContainsString('Create these products', $preview);
        $this->assertStringContainsString('INR 1,200.99', $preview, '20% on 1,000.00 is 1,200.00, rounded up to .99');
        $this->assertSame([], $this->store->products, 'a preview creates nothing');

        $post = ['cx_token' => $this->token(), 'cx_selection' => $this->hiddenValue($preview, 'cx_selection'), 'cx_fingerprint' => $this->hiddenValue($preview, 'cx_fingerprint')];
        $done = $page->handle('POST', ['action' => 'create'], $post);
        $this->assertStringContainsString('Created VPS NVMe 4 as product #', $done);
        $this->assertCount(1, $this->store->products);
        $this->assertNotEmpty($this->logged);

        // The same confirm again (a second click): the product now exists, so the preview no longer holds.
        $again = $page->handle('POST', ['action' => 'create'], $post);
        $this->assertStringContainsString('nothing was created', $again);
        $this->assertStringContainsString('Already product #', $again);
        $this->assertCount(1, $this->store->products, 'confirming twice never makes a second product');
    }

    public function testADatabaseErrorOnOneProductKeepsEveryOtherProductsMessage(): void
    {
        $extra = [];
        foreach ([8, 16, 32] as $n) {
            $extra['vps-nvme-' . $n . '-mumbai'] = CatalogFixtures::plan('vps-nvme-' . $n . '-mumbai', 'vps', 'VPS NVMe ' . $n, 'mumbai', [1 => 50000 * $n, 12 => 550000 * $n]);
        }
        $this->api->answers['listPlans'] = CatalogFixtures::plans($extra);
        $choices = ['cx_regions' => [
            'vps-nvme-4' => ['vps-nvme-4-mumbai'], 'vps-nvme-2' => ['vps-nvme-2-mumbai'], 'vps-nvme-8' => ['vps-nvme-8-mumbai'],
            'vps-nvme-16' => ['vps-nvme-16-mumbai'], 'vps-nvme-32' => ['vps-nvme-32-mumbai'],
        ]] + $this->selection();
        $page = $this->page();
        $preview = $page->handle('POST', ['action' => 'preview'], ['cx_token' => $this->token()] + $choices);
        $this->assertStringContainsString('Create these products', $preview);

        // The database refuses the third product's first write, as a dropped connection would.
        $this->store->failAt = ['claim' => 3];
        $this->store->failWith = ['claim' => new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')];
        $done = $page->handle('POST', ['action' => 'create'], ['cx_token' => $this->token(), 'cx_selection' => $this->hiddenValue($preview, 'cx_selection'), 'cx_fingerprint' => $this->hiddenValue($preview, 'cx_fingerprint')]);

        $this->assertCount(4, $this->store->products, 'the products before and after the failure are made');
        foreach (['VPS NVMe 4', 'VPS NVMe 2', 'VPS NVMe 16', 'VPS NVMe 32'] as $name) {
            $this->assertStringContainsString('Created ' . $name . ' as product #', $done);
        }
        $this->assertStringContainsString('VPS NVMe 8 stopped with an unexpected error (PDOException)', $done);
        $this->assertStringNotContainsString('SQLSTATE', $done, 'the database\'s own words are never shown');
        $this->assertStringNotContainsString('Nothing more was changed', $done);
        $this->assertStringNotContainsString('nothing was changed', strtolower($done));
        $this->assertCount(5, $this->logged, 'every product\'s message is logged');
        $this->assertStringContainsString('VPS NVMe 8 stopped', $this->logged[2]);
    }

    public function testEveryPageWarnsWhenTheTablesCannotRollBack(): void
    {
        $this->assertStringNotContainsString('InnoDB', $this->page()->handle('GET', [], []));
        $this->store->nonTransactional = ['tblpricing', 'tblproductconfigoptionssub'];
        $html = $this->page()->handle('GET', ['action' => 'sync'], []);
        $this->assertStringContainsString('These WHMCS tables do not use InnoDB: tblpricing, tblproductconfigoptionssub', $html);
        $this->assertStringContainsString('may be saved in part', $html);
        $this->store->nonTransactional = null;
        $this->assertStringContainsString('could not be read', $this->page()->handle('GET', [], []));
    }

    public function testCreateRefusesWhenCostsChangedSinceThePreview(): void
    {
        $page = $this->page();
        $preview = $page->handle('POST', ['action' => 'preview'], ['cx_token' => $this->token()] + $this->selection());
        $this->api->answers['listPlans'] = CatalogFixtures::plans(['vps-nvme-4-mumbai' => CatalogFixtures::plan('vps-nvme-4-mumbai', 'vps', 'VPS NVMe 4', 'mumbai', [1 => 105000, 12 => 1100000])]);
        $html = $page->handle('POST', ['action' => 'create'], ['cx_token' => $this->token(), 'cx_selection' => $this->hiddenValue($preview, 'cx_selection'), 'cx_fingerprint' => $this->hiddenValue($preview, 'cx_fingerprint')]);
        $this->assertStringContainsString('changed since the preview', $html);
        $this->assertSame([], $this->store->products);
    }

    public function testEverythingFromClouduxeIsPlainTextAndEscaped(): void
    {
        $this->api->answers['listPlans'] = [CatalogFixtures::plan('vps-x-mumbai', 'vps', '<img src=x onerror=alert(1)>Fast & "cheap" <b>VPS</b>', 'mumbai', [1 => 100])];
        $html = $this->page()->handle('GET', [], []);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b>VPS', $html);
        $this->assertStringContainsString('Fast &amp; &quot;cheap&quot; VPS', $html, 'tags are stripped, the rest escaped');
    }

    public function testABadTokenIsReportedWithoutEchoingIt(): void
    {
        $page = new AdminPage($this->store, static function (int $id): never {
            throw ModuleException::configuration('The Clouduxe API token is not valid: it starts with cxk_live_ or cxk_test_. Copy it again from the Clouduxe panel.');
        }, self::SECRET, self::SESSION, 1, 'addonmodules.php?module=clouduxecatalog');
        $html = $page->handle('GET', [], []);
        $this->assertStringContainsString('not valid', $html);
        $this->assertStringContainsString('Password field', $html);
    }

    public function testEachServerShowsItsOwnProductsAndDailyCheck(): void
    {
        $page = $this->page();
        $preview = $page->handle('POST', ['action' => 'preview'], ['cx_token' => $this->token()] + $this->selection());
        $page->handle('POST', ['action' => 'create'], ['cx_token' => $this->token(), 'cx_selection' => $this->hiddenValue($preview, 'cx_selection'), 'cx_fingerprint' => $this->hiddenValue($preview, 'cx_fingerprint')]);
        $pid = (int) array_key_first($this->store->products);
        $this->store->cachePut('sync:2', (string) json_encode(['at' => $this->store->now, 'products' => 3, 'below' => 7, 'soldOut' => 0, 'gone' => 0, 'failed' => 0]), 600);

        $one = $page->handle('GET', ['server' => '1'], []);
        $this->assertStringContainsString('Product #' . $pid, $one);
        $two = $page->handle('GET', ['server' => '2'], []);
        $this->assertStringNotContainsString('Product #' . $pid, $two, 'server 2 has no product for this size yet');
        $this->assertStringContainsString('<option value="2" selected>', $two);

        $this->assertStringNotContainsString('7 below cost', $page->handle('GET', ['action' => 'sync', 'server' => '1'], []));
        $this->assertStringContainsString('7 below cost', $page->handle('GET', ['action' => 'sync', 'server' => '2'], []));
    }

    public function testNoServerYetExplainsHowToConnect(): void
    {
        $this->store->servers = [];
        $this->assertStringContainsString('Connect Clouduxe first', $this->page()->handle('GET', [], []));
    }

    public function testSyncPreviewsBeforeHiding(): void
    {
        $page = $this->page();
        $preview = $page->handle('POST', ['action' => 'preview'], ['cx_token' => $this->token()] + $this->selection());
        $page->handle('POST', ['action' => 'create'], ['cx_token' => $this->token(), 'cx_selection' => $this->hiddenValue($preview, 'cx_selection'), 'cx_fingerprint' => $this->hiddenValue($preview, 'cx_fingerprint')]);
        $pid = (int) array_key_first($this->store->products);
        $this->api->answers['listPlans'] = CatalogFixtures::plans(['vps-nvme-4-singapore' => CatalogFixtures::plan('vps-nvme-4-singapore', 'vps', 'VPS NVMe 4', 'singapore', [1 => 120000, 12 => 1300000], false)]);
        $this->store->cacheForget('api:1:');

        $sync = $page->handle('GET', ['action' => 'sync'], []);
        $this->assertStringContainsString('Sold out', $sync);
        $hidePreview = $page->handle('POST', ['action' => 'sync_preview'], ['cx_token' => $this->token(), 'cx_op' => 'hide', 'cx_products' => [(string) $pid]]);
        $this->assertStringContainsString('hide Singapore in its Plan option', $hidePreview);
        $sg = $this->store->subId($pid, 'vps-nvme-4-singapore');
        $this->assertFalse($this->store->subs[$sg]['hidden']);
        $page->handle('POST', ['action' => 'sync_apply'], ['cx_token' => $this->token(), 'cx_op' => 'hide', 'cx_products' => [(string) $pid], 'cx_fingerprint' => $this->hiddenValue($hidePreview, 'cx_fingerprint')]);
        $this->assertTrue($this->store->subs[$sg]['hidden']);
        $this->assertStringContainsString('Hidden by Sync', $page->handle('GET', ['action' => 'sync'], []));

        // Singapore is back in stock: showing it again is previewed, then applied.
        $this->api->answers['listPlans'] = CatalogFixtures::plans();
        $this->store->cacheForget('api:1:');
        $restore = $page->handle('POST', ['action' => 'sync_preview'], ['cx_token' => $this->token(), 'cx_op' => 'restore', 'cx_products' => [(string) $pid]]);
        $this->assertStringContainsString('show Singapore in its Plan option again', $restore);
        $this->assertTrue($this->store->subs[$sg]['hidden']);
        $page->handle('POST', ['action' => 'sync_apply'], ['cx_token' => $this->token(), 'cx_op' => 'restore', 'cx_products' => [(string) $pid], 'cx_fingerprint' => $this->hiddenValue($restore, 'cx_fingerprint')]);
        $this->assertFalse($this->store->subs[$sg]['hidden']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testTheAddonAnswersWhmcsUpgradeCallForEveryEarlierVersion(): void
    {
        define('WHMCS', true);
        require_once __DIR__ . '/../modules/addons/clouduxecatalog/clouduxecatalog.php';
        $this->assertTrue(function_exists('clouduxecatalog_upgrade'));
        $this->assertSame('1.0.0', clouduxecatalog_config()['version']);
        foreach ([[], ['version' => '0.9.0'], ['version' => '1.0.0'], ['version' => 7]] as $vars) {
            $this->assertNull(clouduxecatalog_upgrade($vars), json_encode($vars));
        }
    }

    /** Every posted value HTML-encoded, as WHMCS may do to request variables before a module sees them. */
    private static function encoded(array $post): array
    {
        $out = [];
        foreach ($post as $k => $v) {
            $out[$k] = is_array($v) ? self::encoded($v) : htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        }
        return $out;
    }

    /** @return list<string> */
    private function previewThenCreateEncoded(string $groupName): array
    {
        $page = $this->page();
        $choices = ['cx_group' => '0', 'cx_group_name' => $groupName] + $this->selection();
        $preview = $page->handle('POST', ['action' => 'preview'], self::encoded(['cx_token' => $this->token()] + $choices));
        $this->assertStringContainsString('Create these products', $preview);
        $packed = $this->hiddenValue($preview, 'cx_selection');
        $this->assertSame($packed, htmlspecialchars($packed, ENT_QUOTES, 'UTF-8'), 'the carried selection is untouched by HTML encoding');
        $done = $page->handle('POST', ['action' => 'create'], self::encoded(['cx_token' => $this->token(), 'cx_selection' => $packed, 'cx_fingerprint' => $this->hiddenValue($preview, 'cx_fingerprint')]));
        return [$preview, $done];
    }

    public function testAnHtmlEncodedPostStillCreatesAndMatchesTheExistingGroupByName(): void
    {
        // Once with the group stored as typed, once stored HTML-encoded, as WHMCS's own admin pages may save it.
        foreach (["Tom & Jerry's", 'Tom &amp; Jerry&#039;s'] as $stored) {
            $this->setUp();
            $this->store->productGroups[] = ['id' => 7, 'name' => $stored];
            [, $done] = $this->previewThenCreateEncoded("tom & jerry's");
            $this->assertStringContainsString('Created VPS NVMe 4 as product #', $done, $stored);
            $this->assertCount(2, $this->store->productGroups, 'no second group: ' . $stored);
            $pid = (int) array_key_first($this->store->products);
            $this->assertSame(7, $this->store->products[$pid]['groupId'], 'the product went into the existing group: ' . $stored);
        }
    }

    public function testANewGroupNameIsStoredAsTypedNeverDoubleEncoded(): void
    {
        [$preview, $done] = $this->previewThenCreateEncoded("R&D's <servers>");
        $this->assertStringContainsString('Created VPS NVMe 4 as product #', $done);
        $this->assertCount(2, $this->store->productGroups);
        $this->assertSame("R&D's", end($this->store->productGroups)['name'], 'decoded once, then tags dropped');
        $this->assertStringNotContainsString('&amp;amp;', $preview . $done);
    }

    public function testACarriedSelectionThatDoesNotDecodeIsRefusedWhole(): void
    {
        $page = $this->page();
        $preview = $page->handle('POST', ['action' => 'preview'], ['cx_token' => $this->token()] + $this->selection());
        $packed = $this->hiddenValue($preview, 'cx_selection');
        $fingerprint = $this->hiddenValue($preview, 'cx_fingerprint');
        foreach ([(string) json_encode($this->selection()), $packed . '!', substr($packed, 0, -1), 'a b', '', base64_encode('not json')] as $bad) {
            $html = $page->handle('POST', ['action' => 'create'], ['cx_token' => $this->token(), 'cx_selection' => $bad, 'cx_fingerprint' => $fingerprint]);
            $this->assertStringContainsString('came back from the browser changed', $html, $bad);
        }
        $this->assertSame([], $this->store->products);
        $this->assertSame([], $this->store->catalog);
        // Padded or standard base64 of the same choices still reads.
        $standard = strtr($packed, '-_', '+/') . str_repeat('=', (4 - strlen($packed) % 4) % 4);
        $done = $page->handle('POST', ['action' => 'create'], ['cx_token' => $this->token(), 'cx_selection' => $standard, 'cx_fingerprint' => $fingerprint]);
        $this->assertStringContainsString('Created VPS NVMe 4 as product #', $done);
    }
}
