<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

/**
 * The HTML of the Clouduxe admin page, in the Bootstrap classes WHMCS's admin area already loads. Every value is
 * escaped here, at the point it is written into the page; nothing is loaded from another site.
 */
final class View
{
    /** @param string $notice plain text shown on every page, under the tabs (such as engineWarning()) */
    public function __construct(private readonly string $moduleLink, private readonly string $formToken, private readonly string $whmcsToken = '', private readonly string $notice = '')
    {
    }

    /**
     * The warning for an install whose tables cannot undo a write that stops part way, or '' when they all can.
     *
     * @param list<string>|null $tables Store::nonTransactionalTables(): null when the engines could not be read
     */
    public static function engineWarning(?array $tables): string
    {
        if ($tables === []) {
            return '';
        }
        $which = $tables === null ? 'The storage engine of your WHMCS tables could not be read' : 'These WHMCS tables do not use InnoDB: ' . implode(', ', $tables);
        return $which . '. A price change that fails part way cannot be undone, so it may be saved in part: after any error, open Sync and check the product\'s prices. Converting these tables to InnoDB makes every change all or nothing.';
    }

    public static function e(mixed $v): string
    {
        return htmlspecialchars(is_scalar($v) ? (string) $v : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function link(string $action, array $query = []): string
    {
        $q = ($action === '' ? [] : ['action' => $action]) + $query;
        return $this->moduleLink . ($q === [] ? '' : '&' . http_build_query($q));
    }

    /** A POST form to $action carrying both form tokens and the server id. */
    public function form(string $action, int $serverId, string $body, string $attrs = ''): string
    {
        $h = '<form method="post" action="' . self::e($this->link($action, ['server' => $serverId])) . '"' . $attrs . '>';
        $h .= '<input type="hidden" name="cx_token" value="' . self::e($this->formToken) . '">';
        if ($this->whmcsToken !== '') {
            $h .= '<input type="hidden" name="token" value="' . self::e($this->whmcsToken) . '">';
        }
        $h .= '<input type="hidden" name="cx_server" value="' . $serverId . '">';
        return $h . $body . '</form>';
    }

    /** Hidden inputs for a nested array of fields, such as a Selection's. */
    public static function hidden(array $fields, string $prefix = ''): string
    {
        $h = '';
        foreach ($fields as $k => $v) {
            $name = $prefix === '' ? (string) $k : $prefix . '[' . $k . ']';
            if (is_array($v)) {
                $h .= self::hidden($v, $name);
            } elseif (is_scalar($v) || $v === null) {
                $h .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e((string) $v) . '">';
            }
        }
        return $h;
    }

    /** @param list<array{level: string, text: string}> $messages */
    public static function messages(array $messages): string
    {
        $h = '';
        foreach ($messages as $m) {
            $level = in_array($m['level'], ['success', 'info', 'warning', 'danger'], true) ? $m['level'] : 'info';
            $h .= '<div class="alert alert-' . $level . '">' . self::e($m['text']) . '</div>';
        }
        return $h;
    }

    public function page(string $active, string $body, array $servers, int $serverId): string
    {
        $h = '<div class="cx-admin">';
        $h .= '<ul class="nav nav-tabs" style="margin-bottom:15px">';
        foreach (['' => 'Setup and catalog', 'sync' => 'Sync'] as $action => $label) {
            $h .= '<li' . ($active === $action ? ' class="active"' : '') . '><a href="' . self::e($this->link($action, ['server' => $serverId])) . '">' . self::e($label) . '</a></li>';
        }
        $h .= '</ul>';
        if ($this->notice !== '') {
            $h .= '<div class="alert alert-warning">' . self::e($this->notice) . '</div>';
        }
        if (count($servers) > 1) {
            // The switch keeps the query of WHMCS's own link to this page (module=...), whatever the folder is named.
            $path = (string) (parse_url($this->moduleLink, PHP_URL_PATH) ?: 'addonmodules.php');
            parse_str((string) (parse_url($this->moduleLink, PHP_URL_QUERY) ?? ''), $query);
            unset($query['server'], $query['action']);
            $h .= '<form method="get" action="' . self::e($path) . '" class="form-inline" style="margin-bottom:15px">';
            $h .= self::hidden($query);
            if ($active !== '') {
                $h .= '<input type="hidden" name="action" value="' . self::e($active) . '">';
            }
            $h .= '<label for="cx-server">Clouduxe server</label> <select id="cx-server" name="server" class="form-control input-sm">';
            foreach ($servers as $s) {
                $h .= '<option value="' . $s['id'] . '"' . ($s['id'] === $serverId ? ' selected' : '') . '>' . self::e($s['name']) . ' (#' . $s['id'] . ')</option>';
            }
            $h .= '</select> <button type="submit" class="btn btn-default btn-sm">Switch</button></form>';
        }
        return $h . $body . '</div>';
    }

    public static function noServer(): string
    {
        return '<div class="alert alert-info"><strong>Connect Clouduxe first.</strong> Add a server in System Settings, Servers, Add New Server: '
            . 'Module Clouduxe, Hostname api.clouduxe.com, and the API token as the Password. Then come back to this page.</div>';
    }

    /** @param array{ok: bool, message: string, currency: ?string, apiOrdering: ?bool, wallet: ?list<array{amount: int, currency: string}>} $c */
    public function connection(array $c, string $serverName, int $serverId, ?string $currency, ?int $cachedAt): string
    {
        $h = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">Connection</h3></div><div class="panel-body">';
        $h .= '<p>' . ($c['ok'] ? '<span class="label label-success">Connected</span>' : '<span class="label label-danger">Not connected</span>')
            . ' using the token of server <strong>' . self::e($serverName) . '</strong> (#' . $serverId . '). The token stays in that server\'s settings.</p>';
        $h .= '<p class="' . ($c['ok'] ? 'text-muted' : 'text-danger') . '">' . self::e($c['message']) . '</p>';
        $h .= '<dl class="dl-horizontal" style="margin-bottom:0">';
        $h .= '<dt>Billing currency</dt><dd>' . ($currency === null ? 'Not known yet: add a billing address in the Clouduxe panel.' : self::e($currency)) . '</dd>';
        if ($c['wallet'] !== null) {
            $balances = array_map(static fn (array $b): string => Money::show($b['amount'], $b['currency']), $c['wallet']);
            $h .= '<dt>Wallet credit</dt><dd>' . self::e($balances === [] ? 'None' : implode(', ', $balances)) . '</dd>';
        }
        if ($c['apiOrdering'] === false) {
            $h .= '<dt>Ordering</dt><dd class="text-danger">Ordering through the API is switched off. Switch it on in the Clouduxe panel under API settings, or new orders will fail.</dd>';
        }
        $h .= '</dl></div></div>';
        return $h;
    }

    /** The catalog: types, then sizes, with regions side by side, each cell a tick box and the cost per cycle. */
    public function catalog(Catalog $catalog, int $serverId, array $mapped, ?int $cachedAt): string
    {
        $currency = $catalog->currency() ?? '';
        $body = '<p class="text-muted">What Clouduxe charges you, per billing cycle, in ' . self::e($currency === '' ? 'your billing currency' : $currency)
            . ', excluding tax. Tick a size to sell it in all its regions, or tick single regions. ';
        if ($cachedAt !== null) {
            $body .= 'Read ' . self::e(gmdate('H:i', $cachedAt)) . ' UTC; kept for up to five minutes.';
        }
        $body .= '</p>';
        foreach ($catalog->grouped() as $type => $sizes) {
            $regions = $catalog->regions($type);
            $body .= '<h4>' . self::e(Catalog::typeLabel($type)) . '</h4><div class="table-responsive"><table class="table table-bordered table-condensed"><thead><tr><th style="width:28%">Size</th>';
            foreach ($regions as $r) {
                $body .= '<th>' . self::e(Catalog::regionLabel($r)) . '</th>';
            }
            $body .= '</tr></thead><tbody>';
            foreach ($sizes as $key => $size) {
                $body .= '<tr><td><label style="font-weight:600"><input type="checkbox" name="cx_pick[]" value="' . self::e('size:' . $key) . '"> ' . self::e($size['name']) . '</label>';
                if ($size['description'] !== '') {
                    $body .= '<br><small class="text-muted">' . self::e($size['description']) . '</small>';
                }
                if (isset($mapped[$key])) {
                    $body .= '<br><span class="label label-info">Product #' . (int) $mapped[$key] . '</span>';
                }
                $body .= '</td>';
                foreach ($regions as $r) {
                    $plan = $size['plans'][$r] ?? null;
                    if ($plan === null) {
                        $body .= '<td class="text-muted">Not offered</td>';
                        continue;
                    }
                    $body .= '<td><label style="font-weight:normal"><input type="checkbox" name="cx_pick[]" value="' . self::e('plan:' . $plan['id']) . '"> <code>' . self::e($plan['id']) . '</code></label>';
                    if (!$plan['available']) {
                        $body .= ' <span class="label label-warning">Sold out</span>';
                    }
                    $body .= '<br><small>' . self::costs($plan['cycles'], $currency) . '</small></td>';
                }
                $body .= '</tr>';
            }
            $body .= '</tbody></table></div>';
        }
        if ($catalog->isEmpty()) {
            $body .= '<div class="alert alert-info">Clouduxe lists no plans for this account right now.</div>';
        } else {
            $body .= '<button type="submit" class="btn btn-primary">Choose what to sell</button>';
        }
        $h = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">Catalog</h3></div><div class="panel-body">';
        $h .= $this->form('configure', $serverId, $body);
        $h .= $this->form('refresh', $serverId, '<button type="submit" class="btn btn-link btn-sm" style="padding-left:0">Check the connection and read the catalog again now</button>');
        return $h . '</div></div>';
    }

    /** @param array<int, ?int> $cycles */
    public static function costs(array $cycles, string $currency): string
    {
        $parts = [];
        foreach ($cycles as $months => $cost) {
            $parts[] = self::e(Quote::cycleName($months)) . ': ' . ($cost === null ? '<span class="text-muted">no price yet</span>' : self::e(Money::show($cost, $currency)));
        }
        return implode('<br>', $parts);
    }

    /**
     * The "Choose what to sell" form.
     *
     * @param array<string, array{size: array, chosen: list<string>}> $sizes
     * @param array<string, string> $images image id => name, offered by at least one chosen plan
     * @param array<string, list<string>> $profiles size key => proxy profiles
     */
    public function configure(int $serverId, array $sizes, array $images, array $profiles, array $groups, array $serverGroups, array $currencies, string $costCurrency, array $existing, Selection $prefill): string
    {
        $e = [self::class, 'e'];
        $b = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">1. Sizes and regions</h3></div><div class="panel-body">';
        $b .= '<p class="text-muted">One WHMCS product per size. Its "Plan" option lists the regions you tick, so your customers pick the region when they order.</p>';
        foreach ($sizes as $key => $item) {
            $size = $item['size'];
            $b .= '<div style="margin-bottom:10px"><strong>' . $e($size['name']) . '</strong>';
            if (isset($existing[$key])) {
                $b .= ' <span class="label label-info">Already product #' . (int) $existing[$key] . '</span>';
            }
            $b .= '<div>';
            foreach ($size['plans'] as $region => $plan) {
                $checked = in_array($plan['id'], $item['chosen'], true) ? ' checked' : '';
                $b .= '<label class="checkbox-inline"><input type="checkbox" name="cx_regions[' . $e($key) . '][]" value="' . $e($plan['id']) . '"' . $checked . '> '
                    . $e(Catalog::regionLabel((string) $region)) . (!$plan['available'] ? ' <span class="label label-warning">Sold out</span>' : '') . '</label>';
            }
            $b .= '</div>';
            if (isset($profiles[$key])) {
                $b .= '<div class="row" style="margin-top:6px"><div class="col-sm-4"><label>Protection profile</label><select class="form-control input-sm" name="cx_profile[' . $e($key) . ']">';
                foreach ($profiles[$key] as $p) {
                    $b .= '<option value="' . $e($p) . '"' . (($prefill->profiles[$key] ?? '') === $p ? ' selected' : '') . '>' . $e($p) . '</option>';
                }
                $b .= '</select></div><div class="col-sm-8"><label>Ports to protect</label><input class="form-control input-sm" name="cx_ports[' . $e($key) . ']" value="' . $e($prefill->ports[$key] ?? '')
                    . '" placeholder="tcp:25565, udp:27015-27030"><span class="help-block">Your customers fill in the origin IP and port at order: two custom fields are added to the product.</span></div></div>';
            }
            $b .= '</div>';
        }
        $b .= '</div></div>';

        $b .= '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">2. Where the products go</h3></div><div class="panel-body"><div class="row">';
        $b .= '<div class="col-sm-6"><label for="cx-group">Product group</label><select id="cx-group" class="form-control" name="cx_group"><option value="0">A new group, named below</option>';
        foreach ($groups as $g) {
            $b .= '<option value="' . $g['id'] . '"' . ($prefill->groupId === $g['id'] ? ' selected' : '') . '>' . $e($g['name']) . '</option>';
        }
        $b .= '</select><input class="form-control" style="margin-top:5px" name="cx_group_name" maxlength="100" placeholder="New group name, such as Cloud servers" value="' . $e($prefill->groupName) . '"></div>';
        $b .= '<div class="col-sm-6"><label for="cx-sgroup">Server group</label><select id="cx-sgroup" class="form-control" name="cx_server_group">';
        if ($serverGroups === []) {
            $b .= '<option value="0">Make a group named Clouduxe with this server</option>';
        }
        foreach ($serverGroups as $g) {
            $b .= '<option value="' . $g['id'] . '"' . ($prefill->serverGroupId === $g['id'] ? ' selected' : '') . '>' . $e($g['name']) . '</option>';
        }
        $b .= '</select></div></div></div></div>';

        $b .= '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">3. Operating systems and billing cycles</h3></div><div class="panel-body">';
        if ($images !== []) {
            $b .= '<label>Operating System option</label><p class="text-muted">The first one ticked is the product\'s default. A system goes on a product only when all its chosen regions offer it.</p><div style="margin-bottom:10px">';
            asort($images);
            foreach ($images as $id => $name) {
                $checked = $prefill->images === [] || in_array($id, $prefill->images, true) ? ' checked' : '';
                $b .= '<label class="checkbox-inline" style="margin-left:0;margin-right:12px"><input type="checkbox" name="cx_images[]" value="' . $e($id) . '"' . $checked . '> ' . $e($name) . '</label>';
            }
            $b .= '</div>';
        }
        $b .= '<label>Billing cycles to offer</label><div>';
        foreach (\Clouduxe\BillingModules\Core\OrderSpec::CYCLES as $m) {
            $checked = in_array($m, $prefill->cycles === [] ? [1, 12] : $prefill->cycles, true) ? ' checked' : '';
            $b .= '<label class="checkbox-inline"><input type="checkbox" name="cx_cycles[]" value="' . $m . '"' . $checked . '> ' . $e(Quote::cycleName($m)) . '</label>';
        }
        $b .= '</div><p class="help-block">New services order the same length on Clouduxe as your customer pays for ("match the service").</p></div></div>';

        $b .= '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">4. Your prices</h3></div><div class="panel-body">';
        $b .= '<div class="form-group"><label for="cx-currency">WHMCS currency to price in</label><select id="cx-currency" class="form-control" name="cx_currency" style="max-width:300px">';
        $pick = $prefill->currencyId;
        if ($pick === 0) {
            foreach ($currencies as $c) {
                if ($c['code'] === $costCurrency) {
                    $pick = $c['id'];
                }
            }
        }
        foreach ($currencies as $c) {
            $label = $c['code'] . ($c['code'] === $costCurrency ? ' (your Clouduxe currency)' : ' (differs from your Clouduxe currency, ' . $costCurrency . ')');
            $b .= '<option value="' . $c['id'] . '"' . ($c['id'] === $pick || ($pick === 0 && $c['default']) ? ' selected' : '') . '>' . $e($label) . '</option>';
        }
        $b .= '</select><span class="help-block">Your other WHMCS currencies get new products switched off until you set their prices on the product\'s Pricing tab (and each region\'s extra on its Plan option). '
            . 'A product that already exists stays in the currency it was made in. '
            . 'In a currency that differs from ' . $e($costCurrency) . ', nothing is converted for you: type your prices.</span></div>';
        $mode = (string) ($prefill->rule['mode'] ?? 'markup');
        $radio = static fn (string $v, string $label) => '<div class="radio"><label><input type="radio" name="cx_mode" value="' . $v . '"' . ($mode === $v ? ' checked' : '') . '> ' . $label . '</label></div>';
        $b .= $radio('markup', 'A markup on my cost: <input class="form-control input-sm" style="display:inline-block;width:90px" name="cx_markup" value="' . $e($prefill->rule['markup'] ?? '25') . '"> percent');
        $b .= $radio('fixed', 'A fixed amount on top of my cost: <input class="form-control input-sm" style="display:inline-block;width:110px" name="cx_fixed" value="' . $e($prefill->rule['fixed'] ?? '') . '"> ' . $e($costCurrency) . ' a month (times the months of each cycle)');
        $b .= $radio('typed', 'Type my prices (below, per size and cycle)');
        $round = (string) ($prefill->rule['rounding'] ?? 'none');
        $b .= '<div class="form-group" style="margin-top:10px"><label for="cx-round">Rounding (markup and fixed amount)</label><select id="cx-round" class="form-control input-sm" name="cx_rounding" style="max-width:300px">';
        foreach (['none' => 'None', 'whole' => 'Up to the next .00', '99' => 'Up to the next .99'] as $v => $label) {
            $b .= '<option value="' . $v . '"' . ($round === $v ? ' selected' : '') . '>' . $label . '</option>';
        }
        $b .= '</select>' . (Money::unit($costCurrency) === 1 ? '<span class="help-block">' . $e($costCurrency) . ' has no decimals, so rounding changes nothing.</span>' : '') . '</div>';
        $b .= '<h5>Typed prices</h5><p class="text-muted">Used with "Type my prices" only, in the WHMCS currency chosen above. One price per cycle covers every region of the size. Your cost, excluding tax, is shown for each region.</p>';
        $b .= '<div class="table-responsive"><table class="table table-condensed"><thead><tr><th>Size</th>';
        foreach (\Clouduxe\BillingModules\Core\OrderSpec::CYCLES as $m) {
            $b .= '<th>' . $e(Quote::cycleName($m)) . '</th>';
        }
        $b .= '</tr></thead><tbody>';
        foreach ($sizes as $key => $item) {
            $b .= '<tr><td>' . $e($item['size']['name']) . '</td>';
            foreach (\Clouduxe\BillingModules\Core\OrderSpec::CYCLES as $m) {
                $hint = [];
                foreach ($item['size']['plans'] as $region => $plan) {
                    if (in_array($plan['id'], $item['chosen'], true) && ($plan['cycles'][$m] ?? null) !== null) {
                        $hint[] = Catalog::regionLabel((string) $region) . ' ' . Money::show($plan['cycles'][$m], $costCurrency);
                    }
                }
                $b .= '<td><input class="form-control input-sm" style="width:100px" name="cx_typed[' . $e($key) . '][' . $m . ']" value="' . $e($prefill->typed[$key][$m] ?? '') . '">'
                    . ($hint === [] ? '' : '<small class="text-muted">Cost excluding tax: ' . $e(implode(', ', $hint)) . '</small>') . '</td>';
            }
            $b .= '</tr>';
        }
        $b .= '</tbody></table></div>';
        $b .= '<div class="checkbox"><label><input type="checkbox" name="cx_below_cost" value="1"' . (($prefill->rule['below_cost'] ?? '') === '1' ? ' checked' : '') . '> Allow prices below cost (you lose money on every such order)</label></div>';
        $b .= '<div class="checkbox"><label><input type="checkbox" name="cx_unchecked_ok" value="1"' . (($prefill->rule['unchecked_ok'] ?? '') === '1' ? ' checked' : '') . '> I checked these prices cover my cost (needed only when WHMCS has no exchange rate to compare them)</label></div>';
        if ($existing !== []) {
            $b .= '<div class="checkbox"><label><input type="checkbox" name="cx_update_prices" value="1"' . ($prefill->updatePrices ? ' checked' : '') . '> Update prices on products that already exist: every region on the product is priced again for the ticked cycles, and other cycles keep their prices (otherwise only missing regions and systems are added)</label></div>';
        }
        $b .= '</div></div>';
        $b .= '<button type="submit" class="btn btn-primary">Preview prices</button> <a class="btn btn-default" href="' . $e($this->link('', ['server' => $serverId])) . '">Back to the catalog</a>';
        return $this->form('preview', $serverId, $b);
    }

    /** The preview: per product, cost, sell price and margin per region and cycle; and the confirm button when all is well. */
    public function preview(int $serverId, array $prepared, Selection $s, bool $ready): string
    {
        $ctx = $prepared['context'];
        $h = '<p>Priced with ' . self::e($prepared['rule']->describe($ctx->costCurrency)) . ', in ' . self::e($ctx->sellCurrency) . ', into product group <strong>'
            . self::e($prepared['group']['name']) . '</strong>' . ($prepared['group']['id'] === 0 ? ' (new)' : '') . '.</p>';
        if (!$ctx->sameCurrency()) {
            $h .= '<div class="alert alert-warning">Your WHMCS prices are in ' . self::e($ctx->sellCurrency) . ' and Clouduxe bills you in ' . self::e($ctx->costCurrency) . '. Nothing is converted for you. '
                . ($ctx->comparable() ? 'The "cost in ' . self::e($ctx->sellCurrency) . '" column is only a suggestion from your WHMCS exchange rates: check it.' : 'WHMCS has no exchange rate for ' . self::e($ctx->costCurrency) . ', so the prices cannot be compared with your cost.') . '</div>';
        }
        foreach ($prepared['products'] as $p) {
            $h .= '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . self::e($p['name']);
            $h .= match ($p['mode']) {
                Builder::UPDATE => ' <span class="label label-info">Already product #' . (int) $p['existing']['productId'] . '</span>',
                Builder::FINISH => ' <span class="label label-warning">Product #' . (int) $p['existing']['productId'] . ', half made: it is finished</span>',
                default => ' <span class="label label-default">New product</span>',
            };
            $h .= '</h3></div><div class="panel-body">';
            foreach ($p['problems'] as $msg) {
                $h .= '<div class="alert alert-danger">' . self::e($msg) . '</div>';
            }
            foreach (array_merge($p['warnings'], $p['notes']) as $msg) {
                $h .= '<div class="alert alert-warning">' . self::e($msg) . '</div>';
            }
            if ($p['mode'] === Builder::UPDATE) {
                $h .= '<p class="text-muted">' . ($s->updatePrices
                    ? 'Every region of the product is priced again for ' . self::e(Builder::cycleList($p['cycles']) ?: 'no cycle') . '. Its other cycles keep their live prices.'
                    : 'Missing regions and systems are added, each priced from the product\'s live price on every cycle it is sold on; its current prices stay as they are.')
                    . ' The table shows what your customers will pay; "kept" marks a price that does not change.</p>';
            }
            if ($p['images'] !== []) {
                $h .= '<p>Operating System option: ' . self::e(implode(', ', $p['images'])) . '</p>';
            }
            $h .= self::linesTable($p['lines'], $ctx);
            $h .= '</div></div>';
        }
        if ($ready) {
            $body = self::hidden(['cx_selection' => Selection::pack($s->toInput())]) . self::hidden(['cx_fingerprint' => $prepared['fingerprint']]);
            $body .= '<button type="submit" class="btn btn-success">Create these products</button>';
            $h .= $this->form('create', $serverId, $body, ' style="display:inline-block"');
        } else {
            $h .= '<div class="alert alert-danger">Nothing is created until the problems above are fixed.</div>';
        }
        $back = self::hidden(['cx_selection' => Selection::pack($s->toInput())]) . ' <button type="submit" class="btn btn-default">Change my choices</button>';
        $h .= $this->form('configure', $serverId, $back, ' style="display:inline-block;margin-left:6px"');
        return $h;
    }

    /**
     * A cost and margin table. A line whose cost is null is a cycle sold with no Clouduxe price: shown, margin unknown.
     *
     * @param list<array{planId: string, region: string, months: int, cost: ?int, costInSell: ?int, sell: int, marginBp: ?int, below: bool, kept: bool}> $lines
     */
    public static function linesTable(array $lines, PriceContext $ctx): string
    {
        if ($lines === []) {
            return '';
        }
        $same = $ctx->sameCurrency();
        $h = '<table class="table table-condensed table-striped"><thead><tr><th>Region</th><th>Cycle</th><th>Your cost (' . self::e($ctx->costCurrency) . ', excluding tax)</th>';
        if (!$same) {
            $h .= '<th>Cost in ' . self::e($ctx->sellCurrency) . ' (suggestion, excluding tax)</th>';
        }
        $h .= '<th>Customers pay</th><th>Margin (on cost excluding tax)</th></tr></thead><tbody>';
        foreach ($lines as $l) {
            $h .= '<tr' . ($l['below'] ? ' class="danger"' : '') . '><td>' . self::e($l['region']) . (!empty($l['kept']) ? ' <span class="label label-default">kept</span>' : '') . '</td><td>' . self::e(Quote::cycleName($l['months'])) . '</td>';
            $h .= '<td>' . ($l['cost'] === null ? '<span class="text-warning">No Clouduxe price</span>' : self::e(Money::show($l['cost'], $ctx->costCurrency))) . '</td>';
            if (!$same) {
                $h .= '<td>' . ($l['costInSell'] === null ? 'n/a' : self::e(Money::show($l['costInSell'], $ctx->sellCurrency))) . '</td>';
            }
            $margin = $l['costInSell'] === null ? 'n/a' : Money::show($l['sell'] - $l['costInSell'], $ctx->sellCurrency) . ' (' . Money::showPercent($l['marginBp']) . ')';
            $h .= '<td><strong>' . self::e(Money::show($l['sell'], $ctx->sellCurrency)) . '</strong></td><td' . ($l['below'] ? ' class="text-danger"' : '') . '>' . self::e($margin) . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    /** The Sync view: every product made here, its margin today, below-cost and sold-out flags, and the two actions. */
    public function sync(int $serverId, array $report, ?array $lastRun, string $productLinkBase): string
    {
        $s = Sync::summary($report);
        $h = '<p class="text-muted">Today\'s Clouduxe cost, excluding tax, against your live WHMCS prices, in every currency a product is on. Nothing here changes a price unless you tick products, preview, and confirm.</p>';
        $h .= '<p class="text-muted">If you switch on another currency for one of these products, set each region\'s extra in that currency too (the product\'s configurable options, Plan, pricing): a region\'s extra starts at 0.00 there, so without it every region sells at the product\'s own price.</p>';
        if ($lastRun !== null) {
            // A daily check kept from an earlier version may lack the newer counts.
            $h .= '<p class="text-muted">Daily check of this server ' . self::e(gmdate('Y-m-d H:i', (int) ($lastRun['at'] ?? 0))) . ' UTC: '
                . (!empty($lastRun['failed']) ? 'Clouduxe could not be read.' : (int) ($lastRun['below'] ?? 0) . ' below cost, ' . (int) ($lastRun['soldOut'] ?? 0) . ' with sold-out plans, '
                . (int) ($lastRun['unpriced'] ?? 0) . ' with a cycle Clouduxe has no price for, ' . (int) ($lastRun['currencyMoved'] ?? 0) . ' whose Clouduxe price moved to another currency.') . '</p>';
        }
        if ($report === []) {
            return $h . '<div class="alert alert-info">No products have been made from this page yet for this server.</div>';
        }
        if ($s['below'] > 0) {
            $h .= '<div class="alert alert-danger">' . $s['below'] . ' product(s) now sell below your cost (excluding tax) in at least one region or cycle.</div>';
        }
        if ($s['currencyMoved'] > 0) {
            $h .= '<div class="alert alert-danger">' . $s['currencyMoved'] . ' product(s) were built in a currency Clouduxe no longer prices them in. Their markup cannot be applied again: rebuild them.</div>';
        }
        if ($s['unpriced'] > 0) {
            $h .= '<div class="alert alert-warning">' . $s['unpriced'] . ' product(s) sell on a cycle Clouduxe has no price for, so its margin cannot be checked.</div>';
        }
        $b = '';
        foreach ($report as $e) {
            $flags = '';
            if (!$e['exists']) {
                $flags .= ' <span class="label label-default">Deleted in WHMCS</span>';
            }
            if ($e['hidden']) {
                $flags .= ' <span class="label label-default">Hidden</span>';
            }
            if ($e['below']) {
                $flags .= ' <span class="label label-danger">Below cost</span>';
            }
            if ($e['soldOut']) {
                $flags .= ' <span class="label label-warning">Sold out</span>';
            }
            if ($e['gone']) {
                $flags .= ' <span class="label label-danger">Plan no longer listed</span>';
            }
            if ($e['costChanged']) {
                $flags .= ' <span class="label label-info">Cost changed</span>';
            }
            if ($e['currencyMoved']) {
                $flags .= ' <span class="label label-danger">Clouduxe price now in ' . self::e($e['currency']) . ', built in ' . self::e($e['builtCurrency']) . ': rebuild it</span>';
            }
            if ($e['unpriced'] !== []) {
                $flags .= ' <span class="label label-warning">No Clouduxe price for a cycle you sell</span>';
            }
            if ($e['unmanaged'] !== []) {
                $flags .= ' <span class="label label-default">Plan entries not managed by this addon</span>';
            }
            if ($e['held']) {
                $flags .= ' <span class="label label-default">Hidden by Sync</span>';
            }
            $b .= '<div class="panel panel-' . ($e['below'] || $e['currencyMoved'] ? 'danger' : 'default') . '"><div class="panel-heading"><label style="margin:0"><input type="checkbox" name="cx_products[]" value="' . (int) $e['productId'] . '"> '
                . self::e($e['name']) . '</label> <a href="' . self::e($productLinkBase . (int) $e['productId']) . '">#' . (int) $e['productId'] . '</a>' . $flags . '</div>';
            $notes = [];
            if ($e['currencyMoved']) {
                $notes[] = Sync::movedText($e['currency'], $e['builtCurrency']);
            }
            foreach ($e['unpriced'] as $u) {
                $notes[] = $u['region'] . ', ' . strtolower(Quote::cycleName($u['months'])) . ': customers pay ' . Money::show($u['sell'], $u['currency']) . ', and Clouduxe has no price for this cycle, so its margin cannot be checked. Switch the cycle off on the product, or check the plan in the Clouduxe panel.';
            }
            foreach ($e['unmanaged'] as $u) {
                $notes[] = $u['label'] . ' (' . $u['value'] . ') is in the Plan option but not managed by this addon: it is never repriced here. '
                    . ($u['listed'] ? 'Its margin is checked below.' : 'Clouduxe does not list it as a plan, so its margin cannot be checked.');
            }
            if ($notes !== []) {
                $b .= '<div class="panel-body"><ul style="margin-bottom:0">';
                foreach ($notes as $n) {
                    $b .= '<li>' . self::e($n) . '</li>';
                }
                $b .= '</ul></div>';
            }
            if ($e['lines'] !== []) {
                $converted = array_filter($e['lines'], static fn (array $l): bool => $l['currency'] !== $e['currency']) !== [];
                $b .= '<table class="table table-condensed"><thead><tr><th>Region</th><th>Cycle</th><th>Cost now (' . self::e($e['currency']) . ', excluding tax)</th><th>Cost when made (excluding tax)</th>'
                    . ($converted ? '<th>Cost in the price\'s currency (estimate, excluding tax)</th>' : '') . '<th>Customers pay</th><th>Margin (on cost excluding tax)</th></tr></thead><tbody>';
                foreach ($e['lines'] as $l) {
                    $b .= '<tr' . ($l['below'] ? ' class="danger"' : '') . '><td>' . self::e($l['region']) . ($l['soldOut'] ? ' <span class="label label-warning">Sold out</span>' : '') . ($l['subHidden'] ? ' <span class="label label-default">Hidden</span>' : '')
                        . (!empty($l['unmanaged']) ? ' <span class="label label-default">Not managed by this addon</span>' : '') . '</td>';
                    $b .= '<td>' . self::e(Quote::cycleName($l['months'])) . '</td><td>' . self::e(Money::show($l['cost'], $e['currency'])) . '</td>';
                    $b .= '<td>' . ($l['costThen'] === null ? 'n/a' : self::e(Money::show($l['costThen'], $e['currency']))) . '</td>';
                    if ($converted) {
                        $b .= '<td>' . ($l['currency'] === $e['currency'] ? '' : ($l['costInSell'] === null ? 'no exchange rate' : self::e(Money::show($l['costInSell'], $l['currency'])))) . '</td>';
                    }
                    $margin = $l['costInSell'] === null ? 'n/a' : Money::show($l['sell'] - $l['costInSell'], $l['currency']) . ' (' . Money::showPercent($l['marginBp']) . ')';
                    $b .= '<td>' . self::e(Money::show($l['sell'], $l['currency'])) . '</td><td' . ($l['below'] ? ' class="text-danger"' : '') . '><strong>' . self::e($margin) . '</strong></td></tr>';
                }
                $b .= '</tbody></table>';
            }
            $b .= '</div>';
        }
        $b .= '<button type="submit" name="cx_op" value="reprice" class="btn btn-primary">Apply my markup again</button> ';
        $b .= '<button type="submit" name="cx_op" value="hide" class="btn btn-default">Hide sold-out plans</button> ';
        $b .= '<button type="submit" name="cx_op" value="restore" class="btn btn-default">Show plans back in stock</button>';
        $b .= '<p class="help-block">Each shows a preview first. Tick the products to include. Hiding a whole product also sets its stock to none; showing it again puts back what it was before.</p>';
        return $h . $this->form('sync_preview', $serverId, $b);
    }

    public function repricePreview(int $serverId, array $preview, string $fingerprint): string
    {
        $h = '<h4>Apply my markup again: preview</h4>';
        $any = false;
        foreach ($preview as $item) {
            $h .= '<div class="panel panel-default"><div class="panel-heading">' . self::e($item['name']) . ' #' . (int) $item['productId'] . '</div><div class="panel-body">';
            if ($item['skip'] !== null) {
                $h .= '<p class="text-muted">Left as it is: ' . self::e($item['skip']) . '</p></div></div>';
                continue;
            }
            $any = true;
            $cur = $item['sellCurrency'];
            foreach ($item['notes'] ?? [] as $note) {
                $h .= '<div class="alert alert-warning">' . self::e($note) . '</div>';
            }
            $h .= '<table class="table table-condensed"><thead><tr><th>Region</th><th>Cycle</th><th>Cost now (excluding tax)</th><th>Price now</th><th>New price</th><th>New margin (on cost excluding tax)</th></tr></thead><tbody>';
            foreach ($item['lines'] as $l) {
                $h .= '<tr' . ($l['below'] ? ' class="danger"' : '') . '><td>' . self::e($l['region']) . '</td><td>' . self::e(Quote::cycleName($l['months'])) . '</td><td>' . self::e(Money::show($l['cost'], $cur)) . '</td>';
                $h .= '<td>' . ($l['sellNow'] === null ? 'n/a' : self::e(Money::show($l['sellNow'], $cur))) . '</td><td><strong>' . self::e(Money::show($l['sell'], $cur)) . '</strong></td><td>' . self::e(Money::showPercent($l['marginBp'])) . '</td></tr>';
            }
            $h .= '</tbody></table></div></div>';
        }
        $ids = array_map(static fn (array $i): int => $i['productId'], $preview);
        if ($any) {
            $body = self::hidden(['cx_op' => 'reprice', 'cx_products' => $ids, 'cx_fingerprint' => $fingerprint]) . '<button type="submit" class="btn btn-success">Save these prices</button>';
            $h .= $this->form('sync_apply', $serverId, $body, ' style="display:inline-block"');
        }
        return $h . ' <a class="btn btn-default" href="' . self::e($this->link('sync', ['server' => $serverId])) . '">Back to Sync</a>';
    }

    public function hidePreview(int $serverId, array $preview, array $productIds, string $fingerprint): string
    {
        $h = '<h4>Hide sold-out plans: preview</h4>';
        if ($preview === []) {
            return $h . '<div class="alert alert-info">Nothing to hide: the ticked products have no sold-out plan that is still shown.</div><a class="btn btn-default" href="' . self::e($this->link('sync', ['server' => $serverId])) . '">Back to Sync</a>';
        }
        $h .= '<ul>';
        foreach ($preview as $item) {
            $what = [];
            if ($item['hideSubs'] !== []) {
                $what[] = 'hide ' . implode(', ', $item['hideSubs']) . ' in its Plan option';
            }
            if ($item['hideProduct']) {
                $what[] = 'hide the product and set stock control on with none in stock (every plan is sold out)';
            }
            $h .= '<li><strong>' . self::e($item['name']) . '</strong> #' . (int) $item['productId'] . ': ' . self::e(implode(' and ', $what)) . '</li>';
        }
        $h .= '</ul>';
        $body = self::hidden(['cx_op' => 'hide', 'cx_products' => $productIds, 'cx_fingerprint' => $fingerprint]) . '<button type="submit" class="btn btn-warning">Hide them</button>';
        return $h . $this->form('sync_apply', $serverId, $body, ' style="display:inline-block"') . ' <a class="btn btn-default" href="' . self::e($this->link('sync', ['server' => $serverId])) . '">Back to Sync</a>';
    }

    public function restorePreview(int $serverId, array $preview, array $productIds, string $fingerprint): string
    {
        $h = '<h4>Show plans back in stock: preview</h4>';
        $back = ' <a class="btn btn-default" href="' . self::e($this->link('sync', ['server' => $serverId])) . '">Back to Sync</a>';
        $any = false;
        $list = '';
        foreach ($preview as $item) {
            $what = [];
            if ($item['showSubs'] !== []) {
                $what[] = 'show ' . implode(', ', $item['showSubs']) . ' in its Plan option again';
            }
            $r = $item['restoreProduct'];
            if ($r !== null) {
                $parts = [];
                if ($r['hidden'] !== null) {
                    $parts[] = $r['hidden'] ? 'keep it hidden, as it was before' : 'show the product on the order form';
                }
                if ($r['stockControl'] !== null) {
                    $parts[] = $r['stockControl'] ? 'set its stock back to ' . (int) $r['qty'] : 'switch stock control off, as it was before';
                }
                if ($parts !== []) {
                    $what[] = implode(' and ', $parts);
                }
            }
            $any = $any || $item['showSubs'] !== [] || $r !== null;
            $list .= '<li><strong>' . self::e($item['name']) . '</strong> #' . (int) $item['productId'] . ': ' . self::e($what === [] ? 'nothing to show yet' : implode('; ', $what));
            foreach ($item['notes'] as $n) {
                $list .= '<br><small class="text-muted">' . self::e($n) . '</small>';
            }
            $list .= '</li>';
        }
        if (!$any && $list === '') {
            return $h . '<div class="alert alert-info">Nothing to show again: Sync hid nothing on the ticked products that is back in stock.</div>' . $back;
        }
        $h .= '<ul>' . $list . '</ul>';
        if (!$any) {
            return $h . $back;
        }
        $body = self::hidden(['cx_op' => 'restore', 'cx_products' => $productIds, 'cx_fingerprint' => $fingerprint]) . '<button type="submit" class="btn btn-success">Show them again</button>';
        return $h . $this->form('sync_apply', $serverId, $body, ' style="display:inline-block"') . $back;
    }
}
