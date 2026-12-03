<?php
// Sending ERG and tokens from address #0. Needs a funded wallet and a node.
require __DIR__ . '/bootstrap.php';

use Ergo\Node;
use Ergo\Wallet;

$w = wallet();
$me = address(0);
$friend = address(1); // any address; #1 of the same wallet keeps the ERG in the family

$balance = $w->balance($me);
show('balance', Wallet::fromNano($balance['nanoErgs']) . ' ERG, ' . count($balance['tokens']) . ' token(s)');

// Plain send; the fee defaults to 0.0011 ERG and change comes back to $me
$tx = $w->send($friend, Wallet::toNano('0.01'));
show('sent 0.01 ERG', $tx['txId']);
show('its box', $tx['toBoxId']);
// Sends see the mempool: no need to wait for a block before the next one
$status = $w->status($tx['txId'])['status'];
show('status', $status === Node::PENDING ? 'pending (in the mempool)' : $status);

// Several outputs, one fee: e.g. split into two boxes of 0.002 ERG
$tx = $w->send(null, null, outs: [[$friend, '2000000'], [$friend, '2000000']]);
show('split into', $tx['outBoxIds']);

// Tokens: [tokenId => raw amount]; without an ERG amount the box carries 0.001 ERG
if ($balance['tokens']) {
    $token = $balance['tokens'][0]['tokenId'];
    $tx = $w->send($friend, null, [$token => '1']);
    show('sent 1 token', $tx['txId']);
}

// A dry run builds and signs without submitting: check the fee, outputs, ids first
$dry = $w->send($friend, Wallet::toNano('0.5'), dryRun: true);
show('dry run fee', Wallet::fromNano($dry['fee']) . ' ERG, ' . count($dry['tx']['outputs']) . ' outputs, not sent');
