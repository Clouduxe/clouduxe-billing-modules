<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core\Tests;

use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\Tests\Support\FakeGateway;
use Clouduxe\BillingModules\Core\Tests\Support\Fixtures;
use Clouduxe\BillingModules\Core\Tests\Support\MemoryLinkStore;
use PHPUnit\Framework\TestCase;

/** A proxy origin typed in by a customer is accepted only when it is that customer's own active server. */
final class OriginTest extends TestCase
{
    private const OWN_SERVICE = '11111111-1111-4111-8111-111111111111';
    private const OTHER_SERVICE = '22222222-2222-4222-8222-222222222222';

    private MemoryLinkStore $store;
    private PanelRef $own;
    private PanelRef $other;

    protected function setUp(): void
    {
        $this->store = new MemoryLinkStore();
        $this->own = new PanelRef('whmcs', 'a1b2c3d4', 500, 77);
        $this->other = new PanelRef('whmcs', 'a1b2c3d4', 600, 88);
        $this->store->put($this->own, new LinkState(null, self::OWN_SERVICE));
        $this->store->put($this->other, new LinkState(null, self::OTHER_SERVICE));
    }

    private function gateway(array $ownOver = []): FakeGateway
    {
        $services = [
            self::OWN_SERVICE => Fixtures::service(['id' => self::OWN_SERVICE, 'server' => ['ipv4' => ['203.0.113.10']] + Fixtures::service()['server']] + $ownOver, $this->own),
            self::OTHER_SERVICE => Fixtures::service(['id' => self::OTHER_SERVICE, 'server' => ['ipv4' => ['198.51.100.99']] + Fixtures::service()['server']], $this->other),
        ];
        return new FakeGateway(['getService' => fn (string $id): array => $services[$id]]);
    }

    public function testTheCustomersOwnServerIsAccepted(): void
    {
        $m = new ServiceManager($this->gateway(), $this->store);
        $this->assertSame(['ip' => '203.0.113.10', 'port' => 25565], $m->ownOrigin([$this->own], '203.0.113.10', '25565'));
    }

    public function testAnotherCustomersServerIsRefused(): void
    {
        $api = $this->gateway();
        $m = new ServiceManager($api, $this->store);
        try {
            // The customer's own services are passed in; the other customer's address is not among them.
            $m->ownOrigin([$this->own], '198.51.100.99', 25565);
            $this->fail('expected a refusal');
        } catch (ModuleException $e) {
            $this->assertSame('origin_not_yours', $e->errorCode);
            $this->assertStringNotContainsString('198.51.100.99', $e->customerMessage);
        }
        $this->assertSame([self::OWN_SERVICE], array_map(static fn (array $c): string => $c['args'][0], $api->callsTo('getService')), 'only the customer\'s own services are read');
    }

    public function testAnOutsideAddressIsRefused(): void
    {
        $this->expectException(ModuleException::class);
        (new ServiceManager($this->gateway(), $this->store))->ownOrigin([$this->own], '8.8.8.8', 53);
    }

    public function testAnInactiveOwnServerIsRefused(): void
    {
        $this->expectException(ModuleException::class);
        (new ServiceManager($this->gateway(['status' => 'suspended']), $this->store))->ownOrigin([$this->own], '203.0.113.10', 25565);
    }

    public function testAServiceWhoseMetadataNamesAnotherPanelServiceIsRefused(): void
    {
        // The link row says service 500, but Clouduxe says that service belongs to panel service 600: not trusted.
        $this->store->put($this->own, new LinkState(null, self::OTHER_SERVICE));
        $this->expectException(ModuleException::class);
        (new ServiceManager($this->gateway(), $this->store))->ownOrigin([$this->own], '198.51.100.99', 25565);
    }

    public function testBadAddressesAndPortsAreRefusedBeforeAnyRead(): void
    {
        $api = $this->gateway();
        $m = new ServiceManager($api, $this->store);
        foreach ([['', 80], ['203.0.113', 80], ['2001:db8::1', 80], ['203.0.113.10', ''], ['203.0.113.10', '70000'], ['203.0.113.10', 'abc']] as [$ip, $port]) {
            try {
                $m->ownOrigin([$this->own], $ip, $port);
                $this->fail('expected a refusal for ' . $ip . ' ' . $port);
            } catch (ModuleException $e) {
                $this->assertSame('origin_invalid', $e->errorCode);
            }
        }
        $this->assertSame([], $api->callsTo('getService'));
    }
}
