<?php
// Prove you control an address without a transaction: sign a message, anyone can verify it against the address.
require __DIR__ . '/bootstrap.php';

$w = wallet();
$me = address(0);

// e.g. a login challenge from a server: include a fresh nonce so a signature cannot be replayed
$message = 'Sign in to example.com, nonce ' . bin2hex(random_bytes(8));
$signed = $w->signMessage($message, 0);
show('signature', $signed['signature']);

// Verifying needs no mnemonic: only the address, the message and the signature
show('valid?', $w->verifyMessage($me, $message, $signed['signature']) ? 'yes' : 'no');
show('other message valid?', $w->verifyMessage($me, "$message!", $signed['signature']) ? 'yes' : 'no');
show('other address valid?', $w->verifyMessage(address(1), $message, $signed['signature']) ? 'yes' : 'no');
