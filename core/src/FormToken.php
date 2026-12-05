<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Core;

/**
 * The module's own check that a form post came from the panel's own page, on top of whatever the panel itself checks.
 * The token is an HMAC of the session id and the form's scope (the panel service), keyed by a random secret the
 * module keeps in its own settings. A page on another site cannot know it, and a token for one service or one session
 * is refused for any other.
 */
final class FormToken
{
    public const FIELD = 'cx_token';

    /** A new random secret, for a module to store once. */
    public static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function make(#[\SensitiveParameter] string $secret, string $sessionId, string $scope): string
    {
        if (strlen($secret) < 32 || $sessionId === '') {
            return '';
        }
        return hash_hmac('sha256', $sessionId . '|' . $scope, $secret);
    }

    /** Refuses when there is no session, no secret, or the token does not match. */
    public static function verify(#[\SensitiveParameter] string $secret, string $sessionId, string $scope, mixed $given): bool
    {
        $expected = self::make($secret, $sessionId, $scope);
        return $expected !== '' && is_string($given) && hash_equals($expected, $given);
    }
}
