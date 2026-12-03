<?php
// Shared setup of the examples. The wallet is ERGO_MNEMONIC; also read: ERGO_NODE_URL, ERGO_NETWORK (default mainnet),
// ERGO_CLI (default ../ergo-wallet.mjs). Examples that send move REAL ERG on mainnet: try them on testnet, or all at
// once against a fake node with `node example/run-examples.mjs` (no network, every tx checked by sigmastate).
require_once __DIR__ . '/../php/autoload.php';

use Ergo\Wallet;

function cli(): string { return getenv('ERGO_CLI') ?: dirname(__DIR__) . '/ergo-wallet.mjs'; }

function network(): string { return getenv('ERGO_NETWORK') ?: 'mainnet'; }

/** The wallet of ERGO_MNEMONIC (null mnemonic = taken from the env, never passed on argv). */
function wallet(): Wallet
{
    static $w;
    return $w ??= new Wallet(cli(), network: network());
}

/** Address $index of that wallet (m/44'/429'/0'/0/$index, as Nautilus). */
function address(int $index = 0): string { return wallet()->addresses($index)[0]['address']; }

function show(string $label, mixed $value): void
{
    echo str_pad($label, 24), is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES), "\n";
}
