<?php
/**
 * en_us language for the Clouduxe module.
 */

// Basics
$lang['Clouduxe.name'] = 'Clouduxe';
$lang['Clouduxe.description'] = 'Sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers. Orders are paid from your Clouduxe wallet credit.';
$lang['Clouduxe.module_row'] = 'API token';
$lang['Clouduxe.module_row_plural'] = 'API tokens';
$lang['Clouduxe.module_group'] = 'API token group';
$lang['Clouduxe.back_to_manage'] = 'Back';
$lang['Clouduxe.tab_actions'] = 'Clouduxe';
$lang['Clouduxe.tab_client_actions'] = 'Server';

// Module rows
$lang['Clouduxe.add_module_row'] = 'Add API token';
$lang['Clouduxe.manage.heading.name'] = 'Name';
$lang['Clouduxe.manage.heading.options'] = 'Options';
$lang['Clouduxe.manage.edit'] = 'Edit';
$lang['Clouduxe.manage.delete'] = 'Delete';
$lang['Clouduxe.manage.confirm_delete'] = 'Delete this API token from Blesta? Services that use it can no longer reach Clouduxe until you set another one.';
$lang['Clouduxe.manage.no_results'] = 'No API token yet. Add one to start selling Clouduxe servers.';

$lang['Clouduxe.add_row.box_title'] = 'Add a Clouduxe API token';
$lang['Clouduxe.add_row.add_btn'] = 'Check and save';
$lang['Clouduxe.edit_row.box_title'] = 'Edit a Clouduxe API token';
$lang['Clouduxe.edit_row.edit_btn'] = 'Check and save';

$lang['Clouduxe.row_meta.account_name'] = 'Name';
$lang['Clouduxe.row_meta.account_name.help'] = 'Any name, such as Clouduxe.';
$lang['Clouduxe.row_meta.api_key'] = 'API token';
$lang['Clouduxe.row_meta.api_key.help'] = 'Starts with cxk_live_ (or cxk_test_ for the sandbox). Needs exactly these scopes: services:read, services:write, services:lifecycle, services:destructive, orders:read, orders:write. Saving checks the token with Clouduxe. Blesta stores it encrypted.';
$lang['Clouduxe.row_meta.api_key.edit_help'] = 'Leave empty to keep the saved token.';

// Packages
$lang['Clouduxe.package.plan'] = 'Plan';
$lang['Clouduxe.package.plan.tooltip'] = 'The Clouduxe plan to order. The plan sets the region. A configurable option named "plan" overrides it per order.';
$lang['Clouduxe.package.image'] = 'Operating system';
$lang['Clouduxe.package.image.tooltip'] = 'The image id for new servers, such as ubuntu-24.04. A configurable option named "os" overrides it. Leave empty for a proxy.';
$lang['Clouduxe.package.cycle'] = 'Billing cycle';
$lang['Clouduxe.package.cycle.match'] = 'Match the service\'s term';
$lang['Clouduxe.package.cycle.months'] = '%1$s month(s)';
$lang['Clouduxe.package.cycle.tooltip'] = 'How long each Clouduxe period is, paid from your wallet credit. "Match" orders the same length as your customer\'s term: 1, 3, 6, 12, 24 or 36 months.';
$lang['Clouduxe.package.hostname_domain'] = 'Hostname domain';
$lang['Clouduxe.package.hostname_domain.tooltip'] = 'Used when your customer enters no full hostname: service 123 gets srv123 followed by this domain, such as srv123.servers.example.com.';
$lang['Clouduxe.package.proxy_profile'] = 'Proxy profile';
$lang['Clouduxe.package.proxy_profile.tooltip'] = 'DDoS-protected proxy packages only: the protection profile. Leave empty for a VPS or Dedicated server.';
$lang['Clouduxe.package.proxy_ports'] = 'Proxy ports';
$lang['Clouduxe.package.proxy_ports.tooltip'] = 'Proxy packages only: the ports to protect, such as tcp:25565, udp:27015-27030 (at most 15).';
$lang['Clouduxe.package.customer_rebuild'] = 'Customer reinstall and password reset';
$lang['Clouduxe.package.customer_rebuild.tooltip'] = 'Let customers reinstall the OS and reset the root password. A reset password is emailed by Clouduxe to your Clouduxe account\'s owner address, never shown in Blesta.';

// Service fields
$lang['Clouduxe.service.hostname'] = 'Hostname';
$lang['Clouduxe.service.hostname.tooltip'] = 'A full name for the server, such as server1.example.com.';
$lang['Clouduxe.service.origin_ip'] = 'Origin IP';
$lang['Clouduxe.service.origin_ip.tooltip'] = 'The IPv4 address of your server with us that the proxy protects.';
$lang['Clouduxe.service.origin_port'] = 'Origin port';
$lang['Clouduxe.service.origin_port.tooltip'] = 'The port on that server that traffic goes to (1 to 65535).';

// Service pages
$lang['Clouduxe.service_info.status'] = 'Status';
$lang['Clouduxe.service_info.not_ready'] = 'Your server is not set up yet.';
$lang['Clouduxe.tab.details'] = 'Details';
$lang['Clouduxe.tab.actions'] = 'Actions';
$lang['Clouduxe.tab.usage'] = 'Traffic this period';
$lang['Clouduxe.tab.usage_value'] = '%1$s of %2$s, period ends %3$s';
$lang['Clouduxe.action.boot'] = 'Boot';
$lang['Clouduxe.action.restart'] = 'Restart';
$lang['Clouduxe.action.shutdown'] = 'Shut down';
$lang['Clouduxe.action.poweroff'] = 'Power off';
$lang['Clouduxe.action.reinstall'] = 'Reinstall (same OS)';
$lang['Clouduxe.action.reinstall_client'] = 'Reinstall';
$lang['Clouduxe.action.reinstall_image'] = 'Operating system';
$lang['Clouduxe.action.reinstall_warning'] = 'Reinstalling erases everything on the server.';
$lang['Clouduxe.action.reset_password'] = 'Reset root password';
$lang['Clouduxe.action.reset_password_note'] = 'The new password is sent by email. It is never shown here.';
$lang['Clouduxe.action.refresh'] = 'Refresh details';

// Errors
$lang['Clouduxe.!error.install'] = 'The Clouduxe module could not create its tables (clouduxe_services and clouduxe_settings). Check that the database user may create tables.';
$lang['Clouduxe.!error.module_row.missing'] = 'Clouduxe: no API token is set for this service. Add one under Settings, Modules, Clouduxe, and pick it on the package.';
$lang['Clouduxe.!error.account_name.empty'] = 'Enter a name for this API token.';
$lang['Clouduxe.!error.api_key.check'] = 'The API token could not be checked with Clouduxe. Try again in a minute.';
$lang['Clouduxe.!error.meta[plan].valid'] = 'Pick a Clouduxe plan.';
$lang['Clouduxe.!error.meta[image].valid'] = 'The operating system must be an image id, such as ubuntu-24.04.';
$lang['Clouduxe.!error.meta[cycle].valid'] = 'Pick a billing cycle: match, or 1, 3, 6, 12, 24 or 36 months.';
$lang['Clouduxe.!error.meta[hostname_domain].valid'] = 'The hostname domain must be a domain name, such as servers.example.com.';
$lang['Clouduxe.!error.meta[proxy_profile].valid'] = 'The proxy profile must be a profile id.';
$lang['Clouduxe.!error.origin_ip.valid'] = 'Enter the IPv4 address of your server that the proxy should protect.';
$lang['Clouduxe.!error.origin_port.valid'] = 'Enter the port of your server that the proxy should protect (1 to 65535).';
$lang['Clouduxe.!error.hostname.valid'] = 'Enter a full hostname, such as server1.example.com.';
$lang['Clouduxe.!error.action.valid'] = 'Unknown action.';
$lang['Clouduxe.!error.boot'] = 'Clouduxe: the module could not start. Check that the module files are complete.';
$lang['Clouduxe.!error.unexpected'] = 'Clouduxe: an unexpected error. See the module log.';
