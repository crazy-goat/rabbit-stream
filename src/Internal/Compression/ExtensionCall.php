<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal\Compression;

use Closure;
use CrazyGoat\RabbitStream\Exception\DeserializationException;

/**
 * Access to the functions of the optional compression extensions.
 *
 * @internal
 */
final class ExtensionCall
{
    public static function find(string $function): ?Closure
    {
        return function_exists($function) ? Closure::fromCallable($function) : null;
    }

    /**
     * @throws DeserializationException If $function is null.
     */
    public static function require(?Closure $function, string $codec, string $extension): Closure
    {
        if (!$function instanceof Closure) {
            throw new DeserializationException(sprintf(
                'Reading %s sub-batch needs the %s PHP extension (ext-%s), which is not loaded',
                $codec,
                $extension,
                $extension
            ));
        }

        return $function;
    }

    /**
     * Calls a decompression function. These report corrupt data with a PHP warning and a
     * non-string result. The warning is suppressed, so that a user error handler cannot
     * turn it into an unrelated exception.
     *
     * @throws DeserializationException If the result is not a string.
     */
    public static function string(string $codec, Closure $function, mixed ...$arguments): string
    {
        set_error_handler(static fn (): bool => true);
        try {
            $result = $function(...$arguments);
        } finally {
            restore_error_handler();
        }

        if (!is_string($result)) {
            throw new DeserializationException(sprintf('%s sub-batch is corrupt', $codec));
        }

        return $result;
    }
}
