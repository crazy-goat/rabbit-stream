<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Exception;

/**
 * A publish was attempted on a producer that is already closed.
 *
 * close() releases the publisher id back to the connection pool, where the
 * next producer normally reuses it. Publishing on the closed producer would
 * write a frame for a deleted publisher, and its confirmations would be
 * routed to the producer that now owns the id. The publish methods
 * (send, sendWithFilter, sendBatch, sendBatchCompressed) therefore throw
 * this exception before writing anything; create a new producer instead.
 */
class ClosedProducerException extends RabbitStreamException
{
}
