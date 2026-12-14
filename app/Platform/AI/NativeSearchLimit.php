<?php

namespace App\Platform\AI;

/** Immutable native-call ceiling shared by admission, wire payload and credit reservation. */
final class NativeSearchLimit
{
    public const OPENAI_WEB = 6;

    public const LEGACY = 2;

    public static function freeze(string $provider, bool $web): int
    {
        return $provider === 'openai' && $web ? self::OPENAI_WEB : self::LEGACY;
    }

    public static function read(mixed $value): int
    {
        // Existing queued/frozen requests retain their original ceiling.
        $value ??= self::LEGACY;
        abort_unless(is_int($value) && $value >= 1 && $value <= self::OPENAI_WEB, 422, 'native_search_limit_invalid');

        return $value;
    }
}
