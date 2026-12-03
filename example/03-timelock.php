<?php
// A contract: ERG locked until a block height, then only the owner may take it. Deposit, then withdraw.
require __DIR__ . '/bootstrap.php';

$w = wallet();
$me = address(0);
$height = $w->node()->height();

// Named constants get their value at compile time. A real lock would use $height + 720 (about a day of blocks);
// here the deadline is already past so the withdraw works right away.
$contract = $w->compile('ownerPK && HEIGHT > deadline', ['ownerPK' => "pk:$me", 'deadline' => 'int:' . ($height - 1)]);
show('contract address', $contract['address']);

// Deposit = an ordinary send to the contract address; toBoxId is the box to remember
$deposit = $w->send($contract['address'], '10000000');
show('deposit box', $deposit['toBoxId']);

// Withdraw: spend that box (inputs:), no $to = everything back to my own address
$withdraw = $w->send(null, null, inputs: [$deposit['toBoxId']]);
show('withdrawn in tx', $withdraw['txId']);
