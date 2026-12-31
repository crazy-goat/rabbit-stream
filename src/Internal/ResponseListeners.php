<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use Closure;
use WeakMap;

/**
 * Tells the sender of a request the moment StreamConnection::request() reads the
 * reply from the socket (#1270). request() itself can return much later: a nested
 * request() parks the reply, and server-push frames that follow it on the wire are
 * dispatched before the outer call gets it back.
 *
 * The listener is bound to the request object, so the public signature of
 * request() does not change. It is called at most once, before any later frame is
 * read, with the response or the exception it stands for. A reply that is
 * discarded as late is not reported. A listener must not read from or write to the
 * connection.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class ResponseListeners
{
    /** @var WeakMap<object, Closure(object): void>|null */
    private static ?WeakMap $listeners = null;

    /** @param Closure(object): void $listener */
    public static function listen(object $request, Closure $listener): void
    {
        self::$listeners ??= new WeakMap();
        self::$listeners[$request] = $listener;
    }

    /** @return (Closure(object): void)|null */
    public static function of(object $request): ?Closure
    {
        return self::$listeners[$request] ?? null;
    }
}
