<?php

namespace Ergo;

/** An error from the Ergo node API (Node). $reason is a stable code to branch on, null for any other node answer. */
class NodeError extends \RuntimeException
{
    public const UNAVAILABLE = 'node_unavailable'; // no node answered: down, timed out or 5xx (same code as WalletError's)
    public const NO_INDEX = 'no_index';            // the node lacks the extra index (isExplorer = true)

    public function __construct(string $message, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}
