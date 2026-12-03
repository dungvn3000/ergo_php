<?php
// A transaction two parties pay into, each signing only its own inputs (as ErgoFlip's house + player do).
// For the demo both parties are addresses of the same wallet (#0 and #1); in real life each runs build() with its own
// wallet, or one side signs in Nautilus (sign_tx_inputs) on the half-signed tx.
require __DIR__ . '/bootstrap.php';

$w = wallet();
[$a, $b, $target] = [address(0), address(1), address(2)];

// Inputs: a box of each party (node boxes, as boxes() returns them). B puts in its whole box, A adds 0.01 ERG + the fee.
$biggest = function (string $address) use ($w): ?array {
    $boxes = $w->boxes($address);
    usort($boxes, fn ($x, $y) => $y['value'] <=> $x['value']);
    return $boxes[0] ?? null;
};
$boxA = $biggest($a) ?? exit("address #0 needs ERG\n");
$boxB = $biggest($b) ?? exit("address #1 needs a box: run 02-send.php first\n");
$spec = [
    'height' => $w->node()->height(), // fixed: both parties must build the very same tx
    'inputs' => [$boxA, $boxB],       // spent in this order
    'outputs' => [['address' => $target, 'value' => (string) ($boxB['value'] + 10000000)]],
    'changeAddress' => $a,
];

$byA = $w->build($spec, sign: true, index: 0); // A's proof only; B's input left empty
$byB = $w->build($spec, sign: true, index: 1); // B's proof only
show('tx id (A / B)', "{$byA['txId']} / {$byB['txId']}"); // the id does not depend on proofs: the same
show('A signed inputs', $byA['signedInputs']);
show('B signed inputs', $byB['signedInputs']);

// Put B's proofs into A's tx, and submit. EIP-12 values are strings, the node wants numbers.
$tx = $byA['signed'];
foreach ($byB['signedInputs'] as $n) $tx['inputs'][$n] = $byB['signed']['inputs'][$n];
array_walk_recursive($tx, function (&$v, $k) { if ($k === 'value' || $k === 'amount') $v = (int) $v; }); // shortcut: amounts above PHP_INT_MAX would overflow
show('submitted', $w->node()->post('/transactions', $tx));
