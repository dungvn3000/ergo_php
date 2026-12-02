<?php
// Unit tests for ErgoWallet: unit conversion + the CLI wrapper (against tests/fake-cli.php, no node/network). Run: php php/test-ergowallet.php
require_once __DIR__ . '/ErgoWallet.php';

$eq = function ($got, $want, $what) { if ($got !== $want) throw new LogicException("$what: got '$got', want '$want'"); };
$throws = function (callable $f, $what, string $class = InvalidArgumentException::class, ?string $msg = null) {
    try { $f(); } catch (Throwable $e) {
        if (!$e instanceof $class) throw new LogicException("$what: expected $class, got " . get_class($e) . ': ' . $e->getMessage());
        if ($msg !== null && !str_contains($e->getMessage(), $msg)) throw new LogicException("$what: message '{$e->getMessage()}' lacks '$msg'");
        return;
    }
    throw new LogicException("expected exception: $what");
};

foreach ([
    ['1', '1000000000'], ['1.5', '1500000000'], ['0.0011', '1100000'], ['0.000000001', '1'], ['0', '0'],
    ['0.10', '100000000'], ['1.500000000000', '1500000000'], [2, '2000000000'],
    ['92233720368.547758071', '92233720368547758071'], // > PHP_INT_MAX: still exact
] as [$erg, $nano]) {
    $eq(ErgoWallet::toNano($erg), $nano, "toNano($erg)");
}
foreach ([
    ['1000000000', '1'], ['1500000000', '1.5'], ['1100000', '0.0011'], ['1', '0.000000001'], ['0', '0'], [2000000000, '2'],
    ['92233720368547758071', '92233720368.547758071'], ['000123', '0.000000123'],
] as [$nano, $erg]) {
    $eq(ErgoWallet::fromNano($nano), $erg, "fromNano($nano)");
}
// tokens with other decimals
$eq(ErgoWallet::toNano('1.5', 2), '150', 'toNano 2 decimals');
$eq(ErgoWallet::fromNano('150', 2), '1.5', 'fromNano 2 decimals');
$eq(ErgoWallet::toNano('7', 0), '7', 'toNano 0 decimals');
$eq(ErgoWallet::fromNano('7', 0), '7', 'fromNano 0 decimals');
// round trip
foreach (['0.000000001', '12.345', '1000000'] as $erg) $eq(ErgoWallet::fromNano(ErgoWallet::toNano($erg)), $erg, "round trip $erg");

$throws(fn () => ErgoWallet::toNano('0.0000000001'), 'too many decimals');
$throws(fn () => ErgoWallet::toNano('1.5', 0), 'decimals on 0-decimal token');
foreach (['-1', '1,5', '1e9', '', '.5', 'abc'] as $bad) $throws(fn () => ErgoWallet::toNano($bad), "toNano('$bad')");
foreach (['-1', '1.5', ''] as $bad) $throws(fn () => ErgoWallet::fromNano($bad), "fromNano('$bad')");

// ---- blake2b256: known vectors + same result as Fleet's blake2b256 (checked in node: pin bytes 0x1234)
$eq(ErgoWallet::blake2b256(''), '0e5751c026e543b2e8ab2eb06099daa1d1e5df47778f7787faab45cdf12fe3a8', 'blake2b256 empty');
$main = '9f3ahQbB73sh7UE9S8pSKPhzw2rze7wBuM6vG4RdjdPUcooigPp';
$eq(ErgoWallet::isValidAddress($main), true, 'valid mainnet P2PK');
$eq(ErgoWallet::isValidAddress('NUtTcFoGpPj3UA4bVnbUr2n1N4rdfHhUfa6bktBatSX1ryJGzGKdvPXf11RXzocNwCKoZhXnfxzGB'), true, 'valid mainnet P2S');
$eq(ErgoWallet::isValidAddress('3Ww8jHAyyZi5HPgWzeT7B6uVytFJMLTZnyKBsXbwVPgmyv1ZeBN3', 'testnet'), true, 'valid testnet');
$eq(ErgoWallet::isValidAddress('3Ww8jHAyyZi5HPgWzeT7B6uVytFJMLTZnyKBsXbwVPgmyv1ZeBN3'), false, 'testnet address on mainnet');
$eq(ErgoWallet::isValidAddress($main, 'testnet'), false, 'mainnet address on testnet');
$eq(ErgoWallet::isValidAddress(substr($main, 0, -1) . 'q'), false, 'bad checksum');
$eq(ErgoWallet::isValidAddress('9f3ahQbB73sh7UE9S8pSKPhzw2rze7wBuM6vG4RdjdPUcooigP0'), false, 'non-base58 char');
$eq(ErgoWallet::isValidAddress(''), false, 'empty');
$eq(ErgoWallet::isValidAddress('9f'), false, 'too short');
$eq(ErgoWallet::blake2b256('abc'), 'bddd813c634239723171ef3fee98579b94964e3bb1cb3e427262c8c068d52319', 'blake2b256 abc');
$eq(ErgoWallet::blake2b256(hex2bin('1234')), '35826d51e070a6d9ac7e69df455191dc02f66678879a12511f5a91d8befacb11', 'blake2b256 = Fleet');

// ---- CLI wrapper, with the fake CLI run by this same PHP binary
$fake = fn (?string $mnemonic = null, string $network = 'mainnet') => new ErgoWallet(__DIR__ . '/tests/fake-cli.php', $mnemonic, $network, PHP_BINARY);
$mode = fn (string $m) => putenv("FAKE=$m");
$mode('echo');

// send: full argument list, in order
$r = $fake()->send('9to', '1000', ['tid' => '5'], '2000', 3, true, ['box1', 'box2'], ['R4' => 'bytes:ab', 'R5' => 'int:7'], true);
$eq(json_encode($r['args']), json_encode(['send', '--index', '3', '--to', '9to', '--box', 'box1', '--box', 'box2',
    '--reg', 'R4=bytes:ab', '--reg', 'R5=int:7', '--amount', '1000', '--token', 'tid:5', '--fee', '2000', '--dry-run', '--box-last']), 'send args');
// send: optional parts left out (sweep)
$eq(json_encode($fake()->sendAll('9to', '2000', 1, true)['args']), json_encode(['send', '--index', '1', '--to', '9to', '--all', '--fee', '2000', '--dry-run']), 'sendAll args');
$eq(json_encode($fake()->send('9to', '1', index: [0, 2])['args']), json_encode(['send', '--index', '0', '--index', '2', '--to', '9to', '--amount', '1']), 'send several indexes');
$eq(json_encode($fake()->sendAll('9to', index: [1, 3])['args']), json_encode(['send', '--index', '1', '--index', '3', '--to', '9to', '--all']), 'sendAll several indexes');
$eq(json_encode($fake()->send(null, null, outs: [['9me', '1000'], ['9me', '1000']])['args']), json_encode(['send', '--index', '0', '--out', '9me:1000', '--out', '9me:1000']), 'send outs args');
$r = $fake()->send(null, null, boxes: ['b']);
$eq(json_encode($r['args']), json_encode(['send', '--index', '0', '--box', 'b']), 'send sweep args');

// build: spec on stdin, --sign + indexes in args; $objects keeps {} as stdClass
$r = $fake()->build(['inputs' => [['boxId' => 'b']], 'changeAddress' => '9me'], true, [0, 1]);
$eq(json_encode($r['args']), json_encode(['build', '--index', '0', '--index', '1', '--sign']), 'build args');
$eq($r['stdin'], '{"inputs":[{"boxId":"b"}],"changeAddress":"9me"}', 'build spec on stdin');
$eq(json_encode($fake()->build([['inputs' => []]], objects: true)->empty), '{}', 'build objects keeps {}');
$eq($fake()->build([])['args'], ['build', '--index', '0'], 'build unsigned');

// compile / addresses (balance/boxes/status go to the node: ErgoNode, tested in test.mjs)
$r = $fake()->compile('pk && HEIGHT > d', ['pk' => 'pk:9x', 'd' => 'int:5']);
$eq(json_encode($r['args']), json_encode(['compile', '--script', 'pk && HEIGHT > d', '--const', 'pk=pk:9x', '--const', 'd=int:5']), 'compile args');
$eq(json_encode($fake()->addresses(2, 5)), json_encode([['index' => 0, 'address' => '9fake']]), 'addresses unwraps');

// newWallet: generates a mnemonic and switches this wallet to it
$w = $fake('old words');
$eq($w->newWallet(), $w, 'newWallet returns same wallet');
$eq($w->mnemonic(), 'new --strength 160', 'newWallet sets mnemonic');
$eq($w->compile('x')['mnemonic'], 'new --strength 160', 'new mnemonic used for later calls');
$eq($w->newWallet(24)->mnemonic(), 'new --strength 256', 'newWallet 24 words = 256 bits');
$eq($w->newWallet(12)->mnemonic(), 'new --strength 128', 'newWallet 12 words = 128 bits');
$throws(fn () => $w->newWallet(13), 'bad word count', InvalidArgumentException::class, 'words must be');

// no shell: metacharacters arrive as one literal argument
$evil = 'x"; touch /tmp/pwned_ergo; echo "$(id) `id` \\ \'';
$eq($fake()->compile($evil)['args'][2], $evil, 'shell metacharacters passed literally');

// secrets via env, never argv; network
$r = $fake('word1 word2')->compile('x');
$eq($r['mnemonic'], 'word1 word2', 'mnemonic in env');
$eq(str_contains(json_encode($r['args']), 'word1'), false, 'mnemonic not in argv');
$eq($r['network'], 'mainnet', 'default network');
$eq($fake(network: 'testnet')->compile('x')['network'], 'testnet', 'testnet network');
putenv('ERGO_NETWORK=testnet'); // parent env must not override the constructor choice
$eq($fake()->compile('x')['network'], 'mainnet', 'constructor network wins over parent env');
putenv('ERGO_NETWORK');
$eq((new ErgoWallet(__DIR__ . '/tests/fake-cli.php', node: PHP_BINARY, nodeUrl: 'http://n:9053'))->compile('x')['nodeUrl'], 'http://n:9053', 'nodeUrl passed as env');

// compiled binary (no extension) is executed directly, not through the interpreter
$r = (new ErgoWallet(__DIR__ . '/tests/fake-bin', node: '/nonexistent-node'))->compile('x');
$eq([$r['args'], $r['bin']], ['compile --script x', true], 'binary runs directly');

// errors
$mode('error');   $throws(fn () => $fake()->compile('x'), 'cli error', RuntimeException::class, 'boom');
$eq((function () use ($fake) { try { $fake()->compile('x'); } catch (ErgoWalletError $e) { return $e->reason; } return 'not thrown'; })(), null, 'no reason: null');
$mode('reason');  $eq((function () use ($fake) { try { $fake()->compile('x'); } catch (ErgoWalletError $e) { return $e->reason; } return 'not thrown'; })(), ErgoWalletError::BOX_PENDING, 'reason code carried');
$mode('exit2');   $throws(fn () => $fake()->compile('x'), 'non-zero exit', RuntimeException::class, 'exit 2');
$mode('garbage'); $throws(fn () => $fake()->compile('x'), 'bad output', RuntimeException::class, 'bad output');
$mode('stderr');  $eq($fake()->compile('x')['ok'], true, 'lots of stderr before stdout: no deadlock');
$mode('garbage-stderr'); $throws(fn () => $fake()->compile('x'), 'stderr in the error', RuntimeException::class, 'node: boom');
$throws(fn () => (new ErgoWallet('/nonexistent.mjs', node: PHP_BINARY))->compile('x'), 'missing script', RuntimeException::class);
// big numbers stay exact
$mode('bigint');  $eq($fake()->compile('x')['nanoErgs'], '92233720368547758071', 'bigint as string');
putenv('FAKE');

echo "ok php ergowallet\n";
