<?php
// Tokens: mint a new one (EIP-4: name, decimals, description), then burn part of it.
require __DIR__ . '/bootstrap.php';

$w = wallet();

// The token id is the id of the tx's first input box; the amount is raw (with 2 decimals, 1000 = 10.00)
$mint = $w->mint('1000', 'Example token', decimals: 2, description: 'minted by an ergo_php example');
show('minted token', $mint['mintedTokenId']);
show('in tx', $mint['txId']);

// Burning destroys tokens on purpose (a send never burns by accident: missing tokens come back as change)
$burn = $w->burn([$mint['mintedTokenId'] => '100']);
show('burned 100 in tx', $burn['txId']);
