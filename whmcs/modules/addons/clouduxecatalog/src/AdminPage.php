<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\Gateway;
use Clouduxe\BillingModules\Core\ModuleException;

/**
 * The Clouduxe admin page (Addons, then Clouduxe): connection, catalog, choose what to sell, preview, create, and Sync.
 *
 * Every POST is checked first against the module's own form token (an HMAC of the admin's session and id, as the
 * server module does for client-area actions); without it nothing runs. A GET never changes anything. Every id that
 * came from the browser is looked up again in the catalog Clouduxe answered and in WHMCS's own lists.
 */
final class AdminPage
{
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param \Closure(int): Gateway         $connect   the gateway for a WHMCS server's token (throws ModuleException)
     * @param \Closure(string): void         $log       writes a line to WHMCS's activity log
     */
    public function __construct(
        private readonly Store $store,
        private readonly \Closure $connect,
        #[\SensitiveParameter] private readonly string $formSecret,
        private readonly string $sessionId,
        private readonly int $adminId,
        private readonly string $moduleLink,
        private readonly string $whmcsToken = '',
        private readonly ?\Closure $log = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function formScope(): string
    {
        return 'whmcs-addon:' . $this->adminId;
    }

    public function handle(string $method, array $get, array $post): string
    {
        $view = new View($this->moduleLink, FormToken::make($this->formSecret, $this->sessionId, $this->formScope()), $this->whmcsToken, View::engineWarning($this->store->nonTransactionalTables()));
        $servers = $this->store->servers();
        if ($servers === []) {
            return $view->page('', View::noServer(), [], 0);
        }
        $wanted = self::int($method === 'POST' ? ($post['cx_server'] ?? $get['server'] ?? 0) : ($get['server'] ?? 0));
        $server = $servers[0];
        foreach ($servers as $s) {
            if ($s['id'] === $wanted) {
                $server = $s;
            }
        }
        $action = is_string($get['action'] ?? null) ? $get['action'] : '';
        if ($method === 'POST') {
            if (!FormToken::verify($this->formSecret, $this->sessionId, $this->formScope(), $post[FormToken::FIELD] ?? null)) {
                return $view->page('', View::messages([['level' => 'danger', 'text' => 'This form has expired or did not come from this page, so nothing was done. Reload the page and try again.']]), $servers, $server['id']);
            }
        } elseif (!in_array($action, ['', 'sync'], true)) {
            $action = '';
        }
        try {
            $api = ($this->connect)($server['id']);
        } catch (ModuleException $e) {
            return $view->page('', View::messages([['level' => 'danger', 'text' => $e->getMessage() . ' Open System Settings, Servers, and check this server\'s Password field.']]), $servers, $server['id']);
        }
        $reader = new CatalogReader($api, $this->store, $server['id'], fn (): int => ($this->clock)());
        try {
            return match ($action) {
                'configure' => $view->page('', $this->configure($view, $reader, $server['id'], $post), $servers, $server['id']),
                'preview' => $view->page('', $this->preview($view, $reader, $server['id'], Selection::fromInput($post)), $servers, $server['id']),
                'create' => $view->page('', $this->create($view, $reader, $server['id'], $post), $servers, $server['id']),
                'sync' => $view->page('sync', $this->sync($view, $reader, $server['id']), $servers, $server['id']),
                'sync_preview', 'sync_apply' => $view->page('sync', $this->syncAction($view, $reader, $server['id'], $post, $action === 'sync_apply'), $servers, $server['id']),
                'refresh' => $this->refreshed($view, $reader, $server, $servers),
                default => $view->page('', $this->overview($view, $reader, $server), $servers, $server['id']),
            };
        } catch (ModuleException $e) {
            return $view->page($action === 'sync' ? 'sync' : '', View::messages([['level' => 'danger', 'text' => $e->getMessage()]]), $servers, $server['id']);
        } catch (PricingError $e) {
            return $view->page('', View::messages([['level' => 'warning', 'text' => $e->getMessage()]]), $servers, $server['id']);
        } catch (\Throwable $e) {
            // Never "nothing was changed": a write before the error may have been saved.
            $text = 'The Clouduxe page stopped with an unexpected error (' . get_class($e) . '). Anything saved before it stopped is kept: open Sync to check your products before you try again.';
            $this->log('Clouduxe admin page: ' . $text);
            return $view->page($action === 'sync' ? 'sync' : '', View::messages([['level' => 'danger', 'text' => $text]]), $servers, $server['id']);
        }
    }

    private function overview(View $view, CatalogReader $reader, array $server, array $messages = []): string
    {
        $connection = $reader->connection();
        $h = View::messages($messages);
        if (!$connection['ok'] && $connection['currency'] === null) {
            return $h . $view->connection($connection, $server['name'], $server['id'], null, null);
        }
        $catalog = $reader->catalog();
        $currency = $connection['currency'] ?? $catalog->currency();
        $h .= $view->connection($connection, $server['name'], $server['id'], $currency, $reader->cachedAt());
        return $h . $view->catalog($catalog, $server['id'], $this->mapped($server['id']), $reader->cachedAt());
    }

    private function refreshed(View $view, CatalogReader $reader, array $server, array $servers): string
    {
        $reader->forget();
        return $view->page('', $this->overview($view, $reader, $server, [['level' => 'info', 'text' => 'The connection was checked and the catalog read again from Clouduxe.']]), $servers, $server['id']);
    }

    /** The "Choose what to sell" form, from the catalog's ticks or from a preview's "Change my choices". */
    private function configure(View $view, CatalogReader $reader, int $serverId, array $post): string
    {
        $catalog = $reader->catalog();
        $prefill = Selection::fromInput(self::carried($post));
        $chosen = $prefill->regions;
        foreach ((is_array($post['cx_pick'] ?? null) ? $post['cx_pick'] : []) as $pick) {
            if (!is_string($pick)) {
                continue;
            }
            if (str_starts_with($pick, 'size:')) {
                $size = $catalog->size(substr($pick, 5));
                if ($size !== null) {
                    // A whole size: every region that is not sold out (sold-out ones can still be ticked on the form).
                    foreach ($size['plans'] as $plan) {
                        if ($plan['available']) {
                            $chosen[$size['key']][] = $plan['id'];
                        }
                    }
                    $chosen[$size['key']] ??= [];
                }
            } elseif (str_starts_with($pick, 'plan:')) {
                $plan = $catalog->plan(substr($pick, 5));
                if ($plan !== null) {
                    $chosen[Catalog::sizeKey($plan)][] = $plan['id'];
                }
            }
        }
        if ($chosen === []) {
            throw new PricingError('Tick at least one size or plan in the catalog, then click "Choose what to sell".');
        }
        $sizes = [];
        $images = [];
        $profiles = [];
        foreach ($chosen as $key => $planIds) {
            $size = $catalog->size((string) $key);
            if ($size === null) {
                continue;
            }
            $sizes[$key] = ['size' => $size, 'chosen' => array_values(array_unique($planIds))];
            $forms = [];
            foreach ($size['plans'] as $plan) {
                if ($size['type'] === 'proxy') {
                    $forms[] = $reader->planForm($plan['id']);
                    break;
                }
                if (in_array($plan['id'], $planIds, true)) {
                    $forms[] = $reader->planForm($plan['id']);
                }
            }
            foreach ($forms as $form) {
                $images += $form['images'];
                if ($size['type'] === 'proxy') {
                    $profiles[$key] = $form['profiles'];
                }
            }
        }
        if ($sizes === []) {
            throw new PricingError('The plans you ticked are no longer in your Clouduxe catalog. Reload the catalog and pick again.');
        }
        $currency = $catalog->currency() ?? '';
        $existing = array_intersect_key($this->mapped($serverId), $sizes);
        return $view->configure($serverId, $sizes, $images, $profiles, $this->store->productGroups(), $this->store->serverGroups($serverId), $this->store->currencies(), $currency, $existing, $prefill);
    }

    private function preview(View $view, CatalogReader $reader, int $serverId, Selection $s, array $messages = []): string
    {
        $catalog = $reader->catalog();
        $prepared = (new Builder($this->store, $reader, $serverId))->prepare($s, $catalog);
        return View::messages($messages) . $view->preview($serverId, $prepared, $s, Builder::ready($prepared));
    }

    private function create(View $view, CatalogReader $reader, int $serverId, array $post): string
    {
        $s = Selection::fromInput(self::carried($post));
        $builder = new Builder($this->store, $reader, $serverId);
        // Read the costs live, never from the cache, right before anything is made.
        $catalog = $reader->catalog(true);
        $prepared = $builder->prepare($s, $catalog);
        $previewed = is_string($post['cx_fingerprint'] ?? null) ? $post['cx_fingerprint'] : '';
        if (!hash_equals($prepared['fingerprint'], $previewed)) {
            return View::messages([['level' => 'warning', 'text' => 'Your Clouduxe costs, your WHMCS prices or rates, or the products themselves changed since the preview (a second click on Create does this too), so nothing was created. Check the preview below and confirm again if it is still what you want.']])
                . $view->preview($serverId, $prepared, $s, Builder::ready($prepared));
        }
        if (!Builder::ready($prepared)) {
            return $view->preview($serverId, $prepared, $s, false);
        }
        $messages = $builder->apply($prepared, $s, ($this->clock)());
        foreach ($messages as $m) {
            $this->log('Clouduxe admin page: ' . $m['text']);
        }
        return View::messages($messages) . '<p><a class="btn btn-default" href="' . View::e($view->link('sync', ['server' => $serverId])) . '">Open Sync</a> <a class="btn btn-link" href="'
            . View::e($view->link('', ['server' => $serverId])) . '">Back to the catalog</a></p>';
    }

    private function sync(View $view, CatalogReader $reader, int $serverId): string
    {
        $report = (new Sync($this->store))->report($reader->catalog(), $serverId);
        $last = $this->store->cacheGet(Sync::reportKey($serverId));
        $lastRun = is_string($last) ? json_decode($last, true) : null;
        return $view->sync($serverId, $report, is_array($lastRun) ? $lastRun : null, 'configproducts.php?action=edit&id=');
    }

    private function syncAction(View $view, CatalogReader $reader, int $serverId, array $post, bool $apply): string
    {
        $op = is_string($post['cx_op'] ?? null) ? $post['cx_op'] : '';
        $ids = [];
        foreach ((is_array($post['cx_products'] ?? null) ? $post['cx_products'] : []) as $id) {
            $id = self::int($id);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        if ($ids === [] || !in_array($op, ['reprice', 'hide', 'restore'], true)) {
            return View::messages([['level' => 'warning', 'text' => 'Tick at least one product, then pick an action.']]) . $this->sync($view, $reader, $serverId);
        }
        $sync = new Sync($this->store);
        // Changes are previewed and applied on costs read live.
        $catalog = $reader->catalog(true);
        $preview = match ($op) {
            'reprice' => $sync->repricePreview($catalog, $serverId, $ids),
            'hide' => $sync->hidePreview($catalog, $serverId, $ids),
            default => $sync->restorePreview($catalog, $serverId, $ids),
        };
        $fingerprint = hash('sha256', (string) json_encode([$op, $preview]));
        $show = fn (): string => match ($op) {
            'reprice' => $view->repricePreview($serverId, $preview, $fingerprint),
            'hide' => $view->hidePreview($serverId, $preview, $ids, $fingerprint),
            default => $view->restorePreview($serverId, $preview, $ids, $fingerprint),
        };
        if ($apply) {
            $previewed = is_string($post['cx_fingerprint'] ?? null) ? $post['cx_fingerprint'] : '';
            if (!hash_equals($fingerprint, $previewed)) {
                return View::messages([['level' => 'warning', 'text' => 'Costs, stock or prices changed since the preview, so nothing was changed. Check the new preview and confirm again.']]) . $show();
            }
            $messages = match ($op) {
                'reprice' => $sync->applyReprice($preview, $serverId, ($this->clock)()),
                'hide' => $sync->applyHide($preview, $serverId),
                default => $sync->applyRestore($preview, $serverId),
            };
            foreach ($messages as $m) {
                $this->log('Clouduxe admin page: ' . $m['text']);
            }
            return View::messages($messages) . $this->sync($view, $reader, $serverId);
        }
        return $show();
    }

    /** @return array<string, int> size key => product id, for this WHMCS server only */
    private function mapped(int $serverId): array
    {
        $out = [];
        foreach ($this->store->mappings($serverId) as $row) {
            $out[(string) $row['sizeKey']] = (int) $row['productId'];
        }
        return $out;
    }

    /**
     * The selection a preview carried (base64 JSON, see Selection::pack), or the posted fields themselves. A carried
     * selection that does not decode cleanly is refused whole, never read in part.
     */
    private static function carried(array $post): array
    {
        if (array_key_exists('cx_selection', $post)) {
            $data = is_string($post['cx_selection']) ? Selection::unpack(trim($post['cx_selection'])) : null;
            if ($data === null) {
                throw new PricingError('Your choices came back from the browser changed or cut short, so nothing was done. Go back to the catalog and choose again.');
            }
            return $data;
        }
        return $post;
    }

    private function log(string $line): void
    {
        if ($this->log !== null) {
            ($this->log)($line);
        }
    }

    private static function int(mixed $v): int
    {
        if (is_int($v)) {
            return max(0, $v);
        }
        return is_string($v) && ctype_digit($v) && strlen($v) <= 9 ? (int) $v : 0;
    }
}
