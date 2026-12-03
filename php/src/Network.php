<?php

namespace Ergo;

/** The two Ergo networks. Anything else is refused (a typo must not quietly mean mainnet). */
final class Network
{
    public const MAINNET = 'mainnet';
    public const TESTNET = 'testnet';

    public static function check(string $network): string
    {
        if ($network !== self::MAINNET && $network !== self::TESTNET) {
            throw new \InvalidArgumentException("network must be 'mainnet' or 'testnet', got: $network");
        }
        return $network;
    }
}
