<?php
// Stand-in for ergo-wallet.mjs in test-ergowallet.php: reports what it received. Behaviour picked by env FAKE.
$mode = getenv('FAKE') ?: 'echo';
if ($mode === 'error') { echo json_encode(['error' => 'boom']), "\n"; exit(1); }
if ($mode === 'reason') { echo json_encode(['error' => 'box is being spent by a pending tx: ab', 'reason' => 'box_pending']), "\n"; exit(1); }
if ($mode === 'garbage') { echo "not json\n"; exit(0); }
if ($mode === 'stderr') { fwrite(STDERR, str_repeat('warning ', 50000)); echo json_encode(['ok' => true]), "\n"; exit(0); } // 400 KB before stdout
if ($mode === 'garbage-stderr') { fwrite(STDERR, "node: boom\n"); echo "not json\n"; exit(1); }
if ($mode === 'exit2') { echo json_encode(['ok' => true]), "\n"; exit(2); }
if (($argv[1] ?? '') === 'new') { echo json_encode(['mnemonic' => implode(' ', array_slice($argv, 1)), 'address' => '9new']), "\n"; exit(0); }
if ($mode === 'bigint') { echo '{"nanoErgs":92233720368547758071}', "\n"; exit(0); }
echo json_encode([
    'args' => array_slice($argv, 1),
    'network' => getenv('ERGO_NETWORK'),
    'mnemonic' => getenv('ERGO_MNEMONIC'),
    'nodeUrl' => getenv('ERGO_NODE_URL'),
    'addresses' => [['index' => 0, 'address' => '9fake']],
    'boxes' => [array_slice($argv, 1)],
    'stdin' => stream_get_contents(STDIN),
    'empty' => new stdClass(),
    'valid' => true,        // verify-message
    'amount' => 1000, 'fee' => 1100000, 'outs' => [['to' => '9a', 'amount' => 5]], // send: amounts as JSON numbers
    'nanoErgs' => '28440',  // min-value
]), "\n";
