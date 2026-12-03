<?php
// Contracts that read more than the box itself: a context variable from the spender (getVar), and a data input
// (another box, read but not spent, e.g. an oracle's price box).
require __DIR__ . '/bootstrap.php';

$w = wallet();

// getVar: whoever passes 42 as context variable 0 may spend the box
$contract = $w->compile('sigmaProp(getVar[Int](0).get == 42)');
$box = $w->send($contract['address'], '2000000')['toBoxId'];
$tx = $w->send(null, null, inputs: [$box], extension: [0 => 'int:42']);
show('spent with getVar(0)', $tx['txId']);

// Data input: the box only opens while an "oracle" box holds R4 = 7. The oracle box is parked on address #2 so it is
// not picked to pay for anything (a data input must stay unspent).
$oracle = $w->send(address(2), '1000000', registers: ['R4' => 'int:7'])['toBoxId'];
show('oracle box', $oracle);
$contract = $w->compile('sigmaProp(CONTEXT.dataInputs(0).R4[Int].get == 7)');
$box = $w->send($contract['address'], '2000000')['toBoxId'];
$tx = $w->send(null, null, inputs: [$box], dataInputs: [$oracle]);
show('spent reading oracle', $tx['txId']);
