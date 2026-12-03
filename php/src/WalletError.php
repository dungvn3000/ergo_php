<?php

namespace Ergo;

/** An error reported by the CLI. $reason is a stable code to branch on (the message text may change), null otherwise. */
class WalletError extends \RuntimeException
{
    public const INSUFFICIENT_INPUTS = 'insufficient_inputs'; // the inputs do not cover the outputs + fee
    public const BOX_PENDING = 'box_pending';                 // a --box is being spent by a pending tx
    public const NODE_UNAVAILABLE = 'node_unavailable';       // no Ergo node answered (down, timed out, 5xx)

    public function __construct(string $message, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}
