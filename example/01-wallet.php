<?php
// Wallets, addresses and amounts. Offline except Wallet::create() / addresses(), which run the CLI (no node needed).
require __DIR__ . '/bootstrap.php';

use Ergo\Wallet;

// A brand-new wallet: keep $new->mnemonic() secret and safe, it IS the money
$new = Wallet::create(cli(), 15, network());
show('new wallet', $new->addresses()[0]['address']);

// The wallet of ERGO_MNEMONIC: one mnemonic, many addresses (index 0, 1, 2...)
foreach (wallet()->addresses(0, 3) as $a) show("address #{$a['index']}", $a['address']);

// Offline address checks: checksum, network, type, the ergoTree a box at that address has
$me = address(0);
show('valid address?', Wallet::isValidAddress($me, network()) ? 'yes' : 'no');
show('typo valid?', Wallet::isValidAddress(substr($me, 0, -1) . 'x', network()) ? 'yes' : 'no');
$info = Wallet::addressInfo($me, network());
show('type / public key', "{$info['type']} / {$info['publicKey']}");
show('back from ergoTree', Wallet::addressFromTree($info['ergoTree'], network())['address']);

// Amounts are strings of nanoERG (1 ERG = 10^9): exact, no float rounding
show('1.5 ERG', Wallet::toNano('1.5') . ' nanoERG');
show('1100000 nanoERG', Wallet::fromNano('1100000') . ' ERG');
show('12.34 (2 decimals)', Wallet::toNano('12.34', 2) . ' token units');

// blake2b256, the hash of ErgoScript (commitments, pin hashes)
show('blake2b256("abc")', Wallet::blake2b256('abc'));
