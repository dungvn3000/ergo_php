<?php
// Self-check for HeadsOrTails.php. Run via `node example/test-headsortails.mjs` (it starts a fake node that verifies
// every submitted tx with sigmastate and sets ERGO_MNEMONIC / ERGO_NODE_URL). Not for a real network.
require_once __DIR__ . '/HeadsOrTails.php';

$node = getenv('ERGO_NODE_URL') ?: exit("needs ERGO_NODE_URL from test-headsortails.mjs\n");
$height = fn () => json_decode(file_get_contents("$node/info"), true)['fullHeight'];
$setHeight = fn (int $h) => file_get_contents("$node/test/height?h=$h");
$fails = function (callable $f, string $what) {
    try { $f(); } catch (RuntimeException) { return; }
    throw new LogicException("expected failure: $what");
};

// both players from the test mnemonic: p1 = index 0, p2 = index 1 (a real app has one wallet per player)
$w = new Ergo\Wallet(getenv('ERGO_CLI') ? realpath(getenv('ERGO_CLI')) : dirname(__DIR__) . '/ergo-wallet.mjs');
[$a1, $a2] = array_column($w->addresses(0, 2), 'address');
$price = 2000000;

// A. player 2 picks the same side and wins
$game = new HeadsOrTails($w, $a1, $a2, $price, $height() + 10);
$secret = bin2hex(random_bytes(16));
$create = $game->create($w, $secret, HeadsOrTails::HEAD, index: 0);
$join = $game->join($w, $create['outputBoxIds'][0], HeadsOrTails::answerHash($secret, HeadsOrTails::HEAD), HeadsOrTails::HEAD, index: 1);
$gameBox = $join['outputBoxIds'][0];
assert(HeadsOrTails::winner(HeadsOrTails::HEAD, HeadsOrTails::HEAD) === 2);
$fails(fn () => $game->withdraw($w, 1, $gameBox, HeadsOrTails::HEAD, $secret, index: 0), 'loser p1 withdraw');
$fails(fn () => $game->withdraw($w, 2, $gameBox, HeadsOrTails::TAIL, $secret, index: 1), 'wrong reveal');
$win = $game->withdraw($w, 2, $gameBox, HeadsOrTails::HEAD, $secret, index: 1);
echo "php A: p2 won, tx {$win['txId']}\n";

// B. different sides, player 1 wins
$game = new HeadsOrTails($w, $a1, $a2, $price, $height() + 10);
$create = $game->create($w, $secret, HeadsOrTails::TAIL, index: 0);
$join = $game->join($w, $create['outputBoxIds'][0], HeadsOrTails::answerHash($secret, HeadsOrTails::TAIL), HeadsOrTails::HEAD, index: 1);
$win = $game->withdraw($w, HeadsOrTails::winner(HeadsOrTails::TAIL, HeadsOrTails::HEAD), $join['outputBoxIds'][0], HeadsOrTails::TAIL, $secret, index: 0);
echo "php B: p1 won, tx {$win['txId']}\n";

// C. nobody joins: refund only after gameEnd
$end = $height() + 10;
$game = new HeadsOrTails($w, $a1, $a2, $price, $end);
$createBox = $game->create($w, $secret, HeadsOrTails::HEAD, index: 0)['outputBoxIds'][0];
$fails(fn () => $game->refund($w, $createBox, index: 0), 'refund before gameEnd');
$setHeight($end);
$game->refund($w, $createBox, index: 0);
echo "php C: refund after gameEnd ok\n";

// D. player 1 never reveals: player 2 claims after gameEnd
$end = $height() + 10;
$game = new HeadsOrTails($w, $a1, $a2, $price, $end);
$createBox = $game->create($w, $secret, HeadsOrTails::TAIL, index: 0)['outputBoxIds'][0];
$gameBox = $game->join($w, $createBox, HeadsOrTails::answerHash($secret, HeadsOrTails::TAIL), HeadsOrTails::HEAD, index: 1)['outputBoxIds'][0];
$fails(fn () => $game->claimTimeout($w, $gameBox, index: 1), 'timeout claim before gameEnd');
$setHeight($end);
$game->claimTimeout($w, $gameBox, index: 1);
echo "php D: p2 timeout claim ok\n";
