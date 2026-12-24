<?php

namespace App\Services;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Rules for the store reviewer login: when it is available, which code opens it,
 * and which tokens the reviewer account may use.
 */
class ReviewerAccess
{
    public const TOKEN_ABILITY = 'reviewer';

    /**
     * An enabled flag without a code counts as off, so a half-finished setup never opens the login.
     */
    public static function enabled(): bool
    {
        return config('reviewer.enabled') && trim((string) config('reviewer.code')) !== '';
    }

    public static function codeMatches(mixed $code): bool
    {
        if (!self::enabled() || !is_string($code)) {
            return false;
        }

        // Hash both sides so the comparison time does not depend on the code's length either.
        return hash_equals(
            hash('sha256', trim((string) config('reviewer.code'))),
            hash('sha256', trim($code))
        );
    }

    public static function issueToken(User $reviewer): string
    {
        return $reviewer->createToken(
            'reviewer',
            [self::TOKEN_ABILITY],
            now()->addDays((int) config('reviewer.token_days'))
        )->plainTextToken;
    }

    /**
     * The reviewer account may only use tokens from the reviewer login, and only while it is enabled.
     * The ability is matched exactly because can() would also accept a wildcard token.
     */
    public static function allowsToken(PersonalAccessToken $token): bool
    {
        $owner = $token->tokenable;

        if (!$owner instanceof User || !$owner->isReviewer()) {
            return true;
        }

        return self::enabled() && in_array(self::TOKEN_ABILITY, $token->abilities ?? [], true);
    }
}
