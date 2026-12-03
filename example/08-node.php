<?php
// Reading the node in plain PHP (no CLI process): height, boxes, tx status, and the errors to expect.
require __DIR__ . '/bootstrap.php';

use Ergo\Node;
use Ergo\NodeError;

$node = wallet()->node(); // same as new Node(getenv('ERGO_NODE_URL'), network()); several URLs = failover
$me = address(0);

show('height', $node->height());
show('newest 3 boxes', array_column($node->boxes($me, 3, newestFirst: true), 'boxId'));

// status(): CONFIRMED / PENDING / NOT_FOUND; with the tx's inputs a missing tx is DROPPED (re-send) or CONFLICT
$status = $node->status(str_repeat('0', 64))['status'];
show('unknown tx', $status === Node::NOT_FOUND ? 'not found' : $status);

// Any node API call: GET / POST, null on 404
show('a box by id', $node->get('/utxo/withPool/byId/' . $node->boxes($me, 1)[0]['boxId'])['value'] . ' nanoERG');

// Errors: bad arguments throw InvalidArgumentException; node failures NodeError with a reason to branch on
try {
    $node->boxes('not-an-address');
} catch (InvalidArgumentException $e) {
    show('bad address', $e->getMessage());
}
try {
    (new Node('http://127.0.0.1:1', network(), timeout: 2))->height(); // nothing listens there
} catch (NodeError $e) {
    show('node down', $e->reason === NodeError::UNAVAILABLE ? 'NodeError::UNAVAILABLE' : $e->getMessage());
}
