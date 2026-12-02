<?php
// Stand-in for ergo-wallet.mjs in test-ergowallet.php: reports what it received. Behaviour picked by env FAKE.
$mode = getenv('FAKE') ?: 'echo';
if ($mode === 'error') { echo json_encode(['error' => 'boom']), "\n"; exit(1); }
if ($mode === 'garbage') { echo "not json\n"; exit(0); }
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
]), "\n";
