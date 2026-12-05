<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * Turns an ApiFailure into a ModuleException: an admin message chosen by the API's stable error code (never by its
 * message text), a customer-safe message, and the retry rule.
 *
 * Retry rules. The SDK has already retried what is safe within the call (rate limits, server and edge errors, dropped
 * connections, a duplicate still running), so the core never loops or sleeps inside a panel's request. What is left:
 *  - UNKNOWN: no answer, or outcome_unknown. Run the action again: the same Idempotency-Key is reused, so the API
 *    answers what happened the first time, or does it once.
 *  - LATER: a limit or a pause. Run it again after the wait.
 *  - FINAL: something must change first (a setting, wallet credit, the plan).
 */
final class ErrorCatalog
{
    public const CUSTOMER_GENERIC = 'This action could not be completed right now. Please try again later or contact support.';

    public const CUSTOMER_LATER = 'This action is busy right now. Please try again in a few minutes.';

    public const CUSTOMER_BUILDING = 'Your server is being set up or reinstalled. Please wait until that finishes.';

    public const CUSTOMER_SUSPENDED = 'This service is suspended. Please contact support.';

    /** The scope each Gateway operation needs, for a scope_missing answer; null for the ones that need none. */
    public const SCOPES = [
        'currentToken' => null,
        'listPlans' => null,
        'getPlan' => null,
        'getAccount' => null,
        'getWallet' => null,
        'listServicesByReference' => 'services:read',
        'listOrdersByReference' => 'orders:read',
        'getOrder' => 'orders:read',
        'getService' => 'services:read',
        'getUsage' => 'services:read',
        'getAction' => 'services:read',
        'listPlanOptions' => 'services:read',
        'listImages' => 'services:read',
        'updateService' => 'services:write',
        'power' => 'services:write',
        'reinstall' => 'services:destructive',
        'resetPasswordByEmail' => 'services:destructive',
        'createOrder' => 'orders:write',
        'changePlan' => 'services:lifecycle',
        'terminate' => 'services:destructive',
    ];

    /** What each operation does, in words an admin reads in a log or an error box. */
    private const DOING = [
        'currentToken' => 'checking the API token',
        'listPlans' => 'listing plans',
        'getPlan' => 'reading the plan',
        'getAccount' => 'reading your Clouduxe account',
        'getWallet' => 'reading your wallet credit',
        'listServicesByReference' => 'looking up the service',
        'listOrdersByReference' => 'looking up the order',
        'getOrder' => 'reading the order',
        'getService' => 'reading the service',
        'getUsage' => 'reading traffic usage',
        'getAction' => 'reading the action',
        'listPlanOptions' => 'listing plan change options',
        'listImages' => 'listing operating systems',
        'updateService' => 'updating the service',
        'power' => 'running the power action',
        'reinstall' => 'starting the reinstall',
        'resetPasswordByEmail' => 'resetting the password',
        'createOrder' => 'ordering the server',
        'changePlan' => 'changing the plan',
        'terminate' => 'terminating the service',
    ];

    /**
     * code => [admin text, retry rule, customer text or null for the generic one].
     *
     * @var array<string, array{0: string, 1: string, 2: ?string}>
     */
    private const CODES = [
        // The module's own codes.
        ApiFailure::CONNECTION => ['No answer came from the Clouduxe API, so the outcome is not known. Run it again: it will not run twice.', ModuleException::UNKNOWN, null],
        ApiFailure::NOT_AVAILABLE => ['This action is not open on the Clouduxe API for this module yet. Update the module when Clouduxe announces it.', ModuleException::FINAL, null],
        ApiFailure::DEADLINE => ['Stopped before your panel\'s time limit for this job, so the outcome is not known. Run it again: it will not run twice.', ModuleException::UNKNOWN, null],
        ApiFailure::BAD_ANSWER => ['The Clouduxe API sent an answer the module could not read. Run it again; if it repeats, contact Clouduxe support.', ModuleException::UNKNOWN, null],
        ApiFailure::MODULE => ['The module sent a value the Clouduxe client refused. Check the product settings.', ModuleException::FINAL, null],

        // Authentication and access.
        'token_missing' => ['No Clouduxe API token was sent. Add it to the server settings.', ModuleException::FINAL, null],
        'token_invalid' => ['The Clouduxe API token is not valid. Make a new token in the Clouduxe panel and save it in the server settings.', ModuleException::FINAL, null],
        'token_expired' => ['The Clouduxe API token has expired. Make a new token in the Clouduxe panel and save it in the server settings.', ModuleException::FINAL, null],
        'token_revoked' => ['The Clouduxe API token was revoked. Make a new token in the Clouduxe panel and save it in the server settings.', ModuleException::FINAL, null],
        'ip_not_allowed' => ['This panel\'s IP address is not on the API token\'s IP allowlist. Add it in the Clouduxe panel, or make a token without an allowlist.', ModuleException::FINAL, null],
        'api_access_disabled' => ['API access is paused for your Clouduxe account. Contact Clouduxe support.', ModuleException::FINAL, null],
        'api_ordering_disabled' => ['Ordering through the API is switched off for your Clouduxe account. Switch it on in the Clouduxe panel under API settings.', ModuleException::FINAL, null],
        'forbidden' => ['The API token\'s role does not allow this action. Use a token made by the account owner.', ModuleException::FINAL, null],
        'second_factor_required' => ['The person who made the API token must turn on two-factor sign-in in the Clouduxe panel first.', ModuleException::FINAL, null],
        'terms_outdated' => ['Updated Clouduxe terms must be accepted first. The account owner accepts them in the Clouduxe panel.', ModuleException::FINAL, null],
        'account_closed' => ['Your Clouduxe account is closed.', ModuleException::FINAL, null],

        // Money.
        'insufficient_credit' => ['Your Clouduxe wallet credit does not cover this. Nothing was charged. Add credit in the Clouduxe panel, then run it again.', ModuleException::FINAL, null],
        'credit_currency_mismatch' => ['Your Clouduxe wallet holds no credit in this order\'s currency (credit is never converted). Add credit in that currency.', ModuleException::FINAL, null],
        'billing_currency_unknown' => ['Your Clouduxe account has no billing currency yet. Add a billing address in the Clouduxe panel.', ModuleException::FINAL, null],
        'quote_incomplete' => ['Your Clouduxe billing details are incomplete (for an Indian account, the GST state). Complete them in the Clouduxe panel.', ModuleException::FINAL, null],
        'coupon_invalid' => ['The coupon does not exist or does not apply to this order.', ModuleException::FINAL, null],
        'coupon_exhausted' => ['The coupon has no uses left.', ModuleException::FINAL, null],

        // Ordering.
        'plan_unavailable' => ['This Clouduxe plan cannot be ordered. Pick another plan in the product settings.', ModuleException::FINAL, null],
        'out_of_stock' => ['This Clouduxe plan is sold out right now. Pick another plan or region, or try again later.', ModuleException::LATER, null],
        'cycle_unavailable' => ['This Clouduxe plan has no price for that billing cycle. Pick one of the plan\'s cycles in the product settings.', ModuleException::FINAL, null],
        'option_invalid' => ['A plan option is missing, unknown or not offered on this plan. Check the product settings.', ModuleException::FINAL, null],
        'image_unavailable' => ['That operating system is not offered for this plan. Pick another one.', ModuleException::FINAL, 'That operating system is not available for this server. Please pick another one.'],
        'hostname_invalid' => ['The hostname is not valid: use DNS labels of letters, digits and hyphens joined by dots, such as server1.example.com.', ModuleException::FINAL, 'The hostname is not valid. Use a name such as server1.example.com.'],
        'origin_invalid' => ['The proxy origin must be one of your own Clouduxe servers.', ModuleException::FINAL, null],
        'order_limit_reached' => ['Your Clouduxe account has reached its hourly limit of new services. Run it again later, or ask Clouduxe support to raise the limit.', ModuleException::LATER, null],
        'orders_unavailable' => ['Ordering is paused for a moment. Nothing was ordered. Run it again shortly.', ModuleException::LATER, null],
        'ssh_key_unknown' => ['An SSH key id is not in your Clouduxe key library.', ModuleException::FINAL, null],
        'ssh_key_invalid' => ['An SSH key is not a valid OpenSSH public key.', ModuleException::FINAL, null],
        'ssh_key_stuck' => ['An SSH key could not be added to the server library. Contact Clouduxe support.', ModuleException::FINAL, null],
        'too_many_ssh_keys' => ['Too many SSH keys: send at most 10.', ModuleException::FINAL, null],
        'metadata_invalid' => ['The service metadata does not fit Clouduxe\'s limits (20 keys, short values).', ModuleException::FINAL, null],

        // Service state.
        'not_found' => ['Clouduxe has no such service for this API token. Check that the token belongs to the account that owns it.', ModuleException::FINAL, null],
        'service_locked' => ['The Clouduxe service is suspended, cancelled or terminated on your Clouduxe account. Pay any overdue Clouduxe invoice, or contact Clouduxe support.', ModuleException::FINAL, self::CUSTOMER_SUSPENDED],
        'service_not_ready' => ['The server is still being set up. Run it again once it is active.', ModuleException::LATER, self::CUSTOMER_BUILDING],
        'service_building' => ['A build or reinstall is running on this server. Run it again when it finishes.', ModuleException::LATER, self::CUSTOMER_BUILDING],
        'service_unconfirmed' => ['Actions on this server are paused while its ownership is re-checked. Run it again later.', ModuleException::LATER, null],
        'service_ended' => ['This Clouduxe service has ended.', ModuleException::FINAL, null],
        'termination_pending' => ['This Clouduxe service is already being terminated.', ModuleException::FINAL, null],
        'reinstall_in_doubt' => ['A recent reinstall\'s outcome is not known, so another is refused for up to 15 minutes. Check the server, then run it again.', ModuleException::LATER, self::CUSTOMER_LATER],
        'confirmation_mismatch' => ['The termination was not confirmed with the service\'s own id.', ModuleException::FINAL, null],

        // Plan changes.
        'plan_change_not_allowed' => ['The new plan is not an allowed change for this service. Pick one of its plan change options.', ModuleException::FINAL, null],
        'plan_change_open' => ['A plan change for this service is already paid and waiting to be applied.', ModuleException::LATER, null],
        'plan_change_too_soon' => ['This service had a plan change request in the last 10 minutes. Run it again later.', ModuleException::LATER, null],
        'plan_change_unavailable' => ['Plan changes for this service are paused for a moment. Nothing was changed.', ModuleException::LATER, null],
        'previous_change_pending' => ['An earlier plan change is waiting for the server\'s next power cycle. Restart the server, wait for it to apply, then run it again.', ModuleException::LATER, null],
        'renewal_in_progress' => ['A renewal for the next period is already paid, so the plan cannot change through the API. Open a Clouduxe support ticket.', ModuleException::FINAL, null],
        'currency_not_offered' => ['The new plan is not offered in this service\'s currency. Open a Clouduxe support ticket.', ModuleException::FINAL, null],

        // Limits and pauses.
        'rate_limited' => ['Too many requests to the Clouduxe API. Run it again in a minute.', ModuleException::LATER, self::CUSTOMER_LATER],
        'action_limit_reached' => ['This server has reached its limit for this action. Run it again later.', ModuleException::LATER, self::CUSTOMER_LATER],
        'actions_unavailable' => ['Server actions are paused for a moment. Run it again shortly.', ModuleException::LATER, self::CUSTOMER_LATER],
        'maintenance' => ['This kind of change is paused for maintenance. Run it again later.', ModuleException::LATER, self::CUSTOMER_LATER],
        'limits_unavailable' => ['Clouduxe could not check its rate limits, so the change was refused. Run it again shortly.', ModuleException::LATER, self::CUSTOMER_LATER],
        'platform_unavailable' => ['The server platform could not be reached. Nothing was changed. Run it again shortly.', ModuleException::LATER, self::CUSTOMER_LATER],
        'unavailable' => ['The Clouduxe API is briefly unavailable. Run it again shortly.', ModuleException::LATER, self::CUSTOMER_LATER],
        'internal_error' => ['The Clouduxe API had an unexpected error. Run it again once; if it repeats, contact Clouduxe support with the request id.', ModuleException::UNKNOWN, null],
        'outcome_unknown' => ['The outcome is not known. Run it again: it will not run twice.', ModuleException::UNKNOWN, null],

        // Idempotency.
        'idempotency_in_progress' => ['The same request is still running. Run it again in a few seconds: it will not run twice.', ModuleException::LATER, self::CUSTOMER_LATER],
        'idempotency_mismatch' => ['An earlier request for this service already ran with other settings. Run it again to send it as a new request.', ModuleException::FINAL, null],
        'idempotency_key_invalid' => ['The module sent an idempotency key the API refused. Contact Clouduxe support.', ModuleException::FINAL, null],
        'idempotency_key_required' => ['The module sent no idempotency key. Contact Clouduxe support.', ModuleException::FINAL, null],

        // Requests the module built wrongly.
        'parameter_invalid' => ['A value sent to the Clouduxe API is not valid. Check the product settings.', ModuleException::FINAL, null],
        'parameter_missing' => ['The request the module sent lacks a value the Clouduxe API requires. If a field is named, check the product setting that fills it; otherwise update the module.', ModuleException::FINAL, null],
        'parameter_unknown' => ['The module sent a field this API version does not take. Update the module.', ModuleException::FINAL, null],
        'version_invalid' => ['The Clouduxe API does not know this module\'s API version. Update the module.', ModuleException::FINAL, null],
    ];

    public static function fromFailure(ApiFailure $f): ModuleException
    {
        $doing = self::DOING[$f->operation] ?? 'calling the Clouduxe API';
        if ($f->errorCode === 'scope_missing') {
            $scope = self::SCOPES[$f->operation] ?? null;
            $text = 'The Clouduxe API token is missing a scope' . ($scope !== null ? ' (' . $scope . ')' : '') . '. Make a token with the scopes listed in the module\'s README and save it in the server settings.';
            return self::build($f, $doing, $text, ModuleException::FINAL, null);
        }
        if ($f->errorCode === 'parameter_missing' && $f->operation === 'reinstall' && str_starts_with((string) $f->param, 'sshKeyIds')) {
            $text = 'Clouduxe refuses a reinstall without an SSH key from this token, because the new root password would only be readable through the API, and this module never reads it. Set the SSH key ids from your Clouduxe key library in the product\'s settings, using a token made by the account owner.';
            return self::build($f, $doing, $text, ModuleException::FINAL, null);
        }
        $entry = self::CODES[$f->errorCode] ?? null;
        if ($entry === null) {
            $retry = $f->status !== null && $f->status >= 500 ? ModuleException::UNKNOWN : ModuleException::FINAL;
            if ($f->status === 429) {
                $retry = ModuleException::LATER;
            }
            return self::build($f, $doing, 'The Clouduxe API refused this.', $retry, null);
        }
        return self::build($f, $doing, $entry[0], $entry[1], $entry[2]);
    }

    private static function build(ApiFailure $f, string $doing, string $text, string $retry, ?string $customer): ModuleException
    {
        $admin = 'Clouduxe: error while ' . $doing . '. ' . $text . ' [' . $f->errorCode;
        if ($f->param !== null && preg_match('/\A[A-Za-z0-9_.\[\]]{1,80}\z/', $f->param) === 1) {
            $admin .= ', field ' . $f->param;
        }
        if ($f->requestId !== null && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $f->requestId) === 1) {
            $admin .= ', request ' . $f->requestId;
        }
        $admin .= ']';
        if ($retry === ModuleException::LATER && $f->retryAfter !== null && $f->retryAfter > 0) {
            $admin .= ' Wait about ' . (int) ceil($f->retryAfter) . ' seconds.';
        }
        $requestId = $f->requestId !== null && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $f->requestId) === 1 ? $f->requestId : null;
        return new ModuleException($admin, $customer ?? self::CUSTOMER_GENERIC, $f->errorCode, $retry, $requestId, $f->retryAfter);
    }
}
