<?php

use Ergo\Network;
use Ergo\Node;
use Ergo\NodeError;
use Ergo\Wallet;
use Ergo\WalletError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Ergo\Wallet: unit conversion, offline checks, and the CLI wrapper against fake-cli.php (no node, no network). */
final class WalletTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('FAKE');
        putenv('ERGO_NETWORK');
    }

    /** A wallet whose "CLI" is fake-cli.php run by this PHP binary; $mode picks its behaviour (env FAKE). */
    private static function fake(?string $mnemonic = null, string $network = 'mainnet', string $mode = 'echo'): Wallet
    {
        putenv("FAKE=$mode");
        return new Wallet(__DIR__ . '/fake-cli.php', $mnemonic, $network, PHP_BINARY);
    }

    public static function toNanoCases(): array
    {
        return [
            ['1', '1000000000'], ['1.5', '1500000000'], ['0.0011', '1100000'], ['0.000000001', '1'], ['0', '0'],
            ['0.10', '100000000'], ['1.500000000000', '1500000000'], [2, '2000000000'],
            ['92233720368.547758071', '92233720368547758071'], // > PHP_INT_MAX: still exact
        ];
    }

    #[DataProvider('toNanoCases')]
    public function testToNano(string|int $erg, string $nano): void
    {
        $this->assertSame($nano, Wallet::toNano($erg));
    }

    public static function fromNanoCases(): array
    {
        return [
            ['1000000000', '1'], ['1500000000', '1.5'], ['1100000', '0.0011'], ['1', '0.000000001'], ['0', '0'], [2000000000, '2'],
            ['92233720368547758071', '92233720368.547758071'], ['000123', '0.000000123'],
        ];
    }

    #[DataProvider('fromNanoCases')]
    public function testFromNano(string|int $nano, string $erg): void
    {
        $this->assertSame($erg, Wallet::fromNano($nano));
    }

    public function testOtherDecimalsAndRoundTrip(): void
    {
        $this->assertSame('150', Wallet::toNano('1.5', 2));
        $this->assertSame('1.5', Wallet::fromNano('150', 2));
        $this->assertSame('7', Wallet::toNano('7', 0));
        $this->assertSame('7', Wallet::fromNano('7', 0));
        foreach (['0.000000001', '12.345', '1000000'] as $erg) $this->assertSame($erg, Wallet::fromNano(Wallet::toNano($erg)));
    }

    public static function badAmounts(): array
    {
        return [
            'too many decimals' => [fn () => Wallet::toNano('0.0000000001')],
            'decimals on 0-decimal token' => [fn () => Wallet::toNano('1.5', 0)],
            ...array_combine(array_map(fn ($b) => "toNano('$b')", ['-1', '1,5', '1e9', '', '.5', 'abc']),
                array_map(fn ($b) => [fn () => Wallet::toNano($b)], ['-1', '1,5', '1e9', '', '.5', 'abc'])),
            ...array_combine(array_map(fn ($b) => "fromNano('$b')", ['-1', '1.5', '']),
                array_map(fn ($b) => [fn () => Wallet::fromNano($b)], ['-1', '1.5', ''])),
        ];
    }

    #[DataProvider('badAmounts')]
    public function testBadAmountsThrow(callable $f): void
    {
        $this->expectException(InvalidArgumentException::class);
        $f();
    }

    public function testBlake2b256(): void
    {
        $this->assertSame('0e5751c026e543b2e8ab2eb06099daa1d1e5df47778f7787faab45cdf12fe3a8', Wallet::blake2b256(''));
        $this->assertSame('bddd813c634239723171ef3fee98579b94964e3bb1cb3e427262c8c068d52319', Wallet::blake2b256('abc'));
        // same as Fleet's blake2b256 (checked in node: pin bytes 0x1234)
        $this->assertSame('35826d51e070a6d9ac7e69df455191dc02f66678879a12511f5a91d8befacb11', Wallet::blake2b256(hex2bin('1234')));
    }

    public function testIsValidAddress(): void
    {
        $main = '9f3ahQbB73sh7UE9S8pSKPhzw2rze7wBuM6vG4RdjdPUcooigPp';
        $testnet = '3Ww8jHAyyZi5HPgWzeT7B6uVytFJMLTZnyKBsXbwVPgmyv1ZeBN3';
        $this->assertTrue(Wallet::isValidAddress($main), 'mainnet P2PK');
        $this->assertTrue(Wallet::isValidAddress('NUtTcFoGpPj3UA4bVnbUr2n1N4rdfHhUfa6bktBatSX1ryJGzGKdvPXf11RXzocNwCKoZhXnfxzGB'), 'mainnet P2S');
        $this->assertTrue(Wallet::isValidAddress($testnet, 'testnet'));
        $this->assertFalse(Wallet::isValidAddress($testnet), 'testnet address on mainnet');
        $this->assertFalse(Wallet::isValidAddress($main, 'testnet'), 'mainnet address on testnet');
        $this->assertFalse(Wallet::isValidAddress(substr($main, 0, -1) . 'q'), 'bad checksum');
        $this->assertFalse(Wallet::isValidAddress('9f3ahQbB73sh7UE9S8pSKPhzw2rze7wBuM6vG4RdjdPUcooigP0'), 'non-base58 char');
        $this->assertFalse(Wallet::isValidAddress(''));
        $this->assertFalse(Wallet::isValidAddress('9f'));
    }

    public function testSendArgs(): void
    {
        $r = self::fake()->send('9to', '1000', ['tid' => '5'], '2000', 3, true, ['box1', 'box2'], ['R4' => 'bytes:ab', 'R5' => 'int:7'], true);
        $this->assertSame(['send', '--index', '3', '--to', '9to', '--box', 'box1', '--box', 'box2', '--reg', 'R4=bytes:ab', '--reg', 'R5=int:7',
            '--amount', '1000', '--token', 'tid:5', '--fee', '2000', '--dry-run', '--box-last'], $r['args'], 'full argument list, in order');
        $this->assertSame(['send', '--index', '1', '--to', '9to', '--all', '--fee', '2000', '--dry-run'], self::fake()->sendAll('9to', '2000', 1, true)['args']);
        $this->assertSame(['send', '--index', '0', '--index', '2', '--to', '9to', '--amount', '1'], self::fake()->send('9to', '1', index: [0, 2])['args']);
        $this->assertSame(['send', '--index', '1', '--index', '3', '--to', '9to', '--all'], self::fake()->sendAll('9to', index: [1, 3])['args']);
        $this->assertSame(['send', '--index', '0', '--out', '9me:1000', '--out', '9me:1000'], self::fake()->send(null, null, outs: [['9me', '1000'], ['9me', '1000']])['args']);
        $this->assertSame(['send', '--index', '0', '--box', 'b'], self::fake()->send(null, null, inputs: ['b'])['args'], 'sweep');
    }

    public function testMintBurnExtDataBoxesArgs(): void
    {
        $r = self::fake()->send('9to', null, mint: ['amount' => '1000', 'name' => '-Flip', 'decimals' => 2, 'description' => 'a b'],
            burn: ['tid' => '3'], extension: [0 => 'int:7'], dataInputs: ['d1'], inputs: ['b1']);
        $this->assertSame(['send', '--index', '0', '--mint=1000', '--name=-Flip', '--decimals=2', '--description=a b', '--burn', 'tid:3',
            '--ext', '0=int:7', '--data-box', 'd1', '--to', '9to', '--box', 'b1'], $r['args']);
        $this->assertSame(['send', '--index', '1', '--mint=5', '--dry-run'], self::fake()->mint('5', index: 1, dryRun: true)['args'], 'mint: only what is given');
        $this->assertSame(['send', '--index', '0', '--burn', 'tid:9'], self::fake()->burn(['tid' => '9'])['args']);
    }

    public function testMessagesAndOfflineHelpersArgs(): void
    {
        $this->assertSame(['sign-message', '--index', '2', '--message=--hi there'], self::fake()->signMessage('--hi there', 2)['args'], '= form: a message may start with -');
        $this->assertTrue(self::fake()->verifyMessage('9a', 'hi', 'ab'));
        $this->assertSame('28440', self::fake()->minBoxValue('9a', ['tid' => '1'], ['R4' => 'int:1']));
    }

    public function testBuild(): void
    {
        $r = self::fake()->build(['inputs' => [['boxId' => 'b']], 'changeAddress' => '9me'], true, [0, 1]);
        $this->assertSame(['build', '--index', '0', '--index', '1', '--sign'], $r['args']);
        $this->assertSame('{"inputs":[{"boxId":"b"}],"changeAddress":"9me"}', $r['stdin'], 'spec on stdin');
        $this->assertSame('{}', json_encode(self::fake()->build([['inputs' => []]], objects: true)->empty), '$objects keeps {}');
        $this->assertSame(['build', '--index', '0'], self::fake()->build([])['args'], 'unsigned');
    }

    public function testCompileAndAddresses(): void
    {
        $r = self::fake()->compile('pk && HEIGHT > d', ['pk' => 'pk:9x', 'd' => 'int:5']);
        $this->assertSame(['compile', '--script', 'pk && HEIGHT > d', '--const', 'pk=pk:9x', '--const', 'd=int:5'], $r['args']);
        $this->assertSame([['index' => 0, 'address' => '9fake']], self::fake()->addresses(2, 5), 'unwraps');
    }

    public function testCreateMakesAWalletWithAFreshMnemonic(): void
    {
        putenv('FAKE=echo');
        $w = Wallet::create(__DIR__ . '/fake-cli.php', nodeBin: PHP_BINARY);
        $this->assertSame('new --strength 160', $w->mnemonic());
        $this->assertSame('new --strength 160', $w->compile('x')['mnemonic'], 'used for later calls');
        $this->assertSame('new --strength 256', Wallet::create(__DIR__ . '/fake-cli.php', 24, nodeBin: PHP_BINARY)->mnemonic());
        $this->assertSame('testnet', Wallet::create(__DIR__ . '/fake-cli.php', 12, 'testnet', PHP_BINARY)->network());
        $this->expectExceptionMessage('words must be');
        Wallet::create(__DIR__ . '/fake-cli.php', 13, nodeBin: PHP_BINARY);
    }

    public function testNewWalletIsDeprecatedButWorks(): void
    {
        $w = self::fake('old words');
        [$r, $notes] = self::deprecations(fn () => $w->newWallet(12));
        $this->assertSame([$w, 'new --strength 128'], [$r, $w->mnemonic()]);
        $this->assertStringContainsString('Wallet::create()', $notes[0]);
    }

    public function testOldParameterNamesStillWork(): void
    {
        [$r, $notes] = self::deprecations(fn () => self::fake()->send('9to', '1', boxes: ['b'], regs: ['R4' => 'int:1'], boxLast: true, ext: [0 => 'int:2'], dataBoxes: ['d']));
        $this->assertSame(self::fake()->send('9to', '1', inputs: ['b'], registers: ['R4' => 'int:1'], inputsLast: true, extension: [0 => 'int:2'], dataInputs: ['d'])['args'], $r['args']);
        $this->assertCount(5, $notes);
        $this->assertStringContainsString('$regs is deprecated, use $registers', implode("\n", $notes));
        [$w, $notes] = self::deprecations(fn () => new Wallet(script: __DIR__ . '/fake-cli.php', node: PHP_BINARY));
        $this->assertSame('mainnet', $w->compile('x')['network'], 'script: and node: map to $cli and $nodeBin');
        $this->assertCount(2, $notes);
    }

    public function testUnknownNamedArgumentIsStillAnError(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Unknown named parameter $nope');
        self::fake()->send('9to', '1', nope: 1);
    }

    public function testCliIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Wallet();
    }

    public function testNetworkIsChecked(): void
    {
        foreach ([fn () => new Wallet('x', network: 'Testnet'), fn () => new Node('http://n', 'test'), fn () => Wallet::isValidAddress('9a', 'main'),
            fn () => Wallet::publicKey('9a', ''), fn () => Ergo\Register::sigmaProp('9a', 'mainnet ')] as $i => $f) {
            try { $f(); $this->fail("case $i: no exception"); } catch (InvalidArgumentException $e) { $this->assertStringContainsString("'mainnet' or 'testnet'", $e->getMessage()); }
        }
        $this->assertSame(Network::TESTNET, (new Wallet('x', network: Network::TESTNET))->network());
    }

    public function testAddressInfoOffline(): void
    {
        $p2pk = '9f3ahQbB73sh7UE9S8pSKPhzw2rze7wBuM6vG4RdjdPUcooigPp';
        $i = Wallet::addressInfo($p2pk);
        $this->assertSame(['P2PK', '0008cd' . Wallet::publicKey($p2pk), Wallet::publicKey($p2pk), 'mainnet'], [$i['type'], $i['ergoTree'], $i['publicKey'], $i['network']]);
        $this->assertSame($p2pk, Wallet::addressFromTree($i['ergoTree'])['address'], 'round trip P2PK');
        $p2s = 'NUtTcFoGpPj3UA4bVnbUr2n1N4rdfHhUfa6bktBatSX1ryJGzGKdvPXf11RXzocNwCKoZhXnfxzGB';
        $i = Wallet::addressInfo($p2s);
        $this->assertSame(['P2S', null], [$i['type'], $i['publicKey']]);
        $this->assertSame($p2s, Wallet::addressFromTree(strtoupper($i['ergoTree']))['address'], 'round trip P2S, any hex case');
        $testnet = '3Ww8jHAyyZi5HPgWzeT7B6uVytFJMLTZnyKBsXbwVPgmyv1ZeBN3';
        $this->assertSame($testnet, Wallet::addressFromTree(Wallet::addressInfo($testnet, 'testnet')['ergoTree'], 'testnet')['address']);
        $hash = str_repeat('ab', 24);
        $p2sh = Wallet::addressFromTree('00ea02d193b4cbe4e3010e040004300e18' . $hash . 'd40801');
        $this->assertSame('P2SH', $p2sh['type']);
        $this->assertSame('00ea02d193b4cbe4e3010e040004300e18' . $hash . 'd40801', Wallet::addressInfo($p2sh['address'])['ergoTree']);
        foreach ([fn () => Wallet::addressInfo($testnet), fn () => Wallet::addressFromTree('xyz'), fn () => Wallet::addressFromTree('')] as $f) {
            try { $f(); $this->fail('no exception'); } catch (InvalidArgumentException) { $this->addToAssertionCount(1); }
        }
    }

    public function testSendAmountsComeOutAsStrings(): void
    {
        $r = self::fake()->send('9to', 1000, fee: 1100000);
        $this->assertSame(['1000', '1100000', '5'], [$r['amount'], $r['fee'], $r['outs'][0]['amount']]);
        $this->assertSame(['send', '--index', '0', '--to', '9to', '--amount', '1000', '--fee', '1100000'], $r['args'], 'int amounts accepted');
    }

    public function testNodeErrors(): void
    {
        $node = new Node('http://127.0.0.1:1', timeout: 2); // nothing listens on port 1
        try { $node->height(); $this->fail('no exception'); } catch (NodeError $e) { $this->assertSame(NodeError::UNAVAILABLE, $e->reason); }
        foreach ([fn () => $node->boxes('xyz'), fn () => $node->status('nope'), fn () => $node->status(str_repeat('a', 64), ['bad'])] as $f) {
            try { $f(); $this->fail('no exception'); } catch (InvalidArgumentException) { $this->addToAssertionCount(1); } // checked before any request
        }
        $this->assertSame(['confirmed', 'pending', 'not_found', 'dropped', 'conflict'], [Node::CONFIRMED, Node::PENDING, Node::NOT_FOUND, Node::DROPPED, Node::CONFLICT]);
    }

    public function testOldClassNamesAreAliases(): void
    {
        $this->assertInstanceOf(ErgoWallet::class, self::fake());
        $this->assertSame(Wallet::class, (new ReflectionClass('ErgoWallet'))->getName());
        $this->assertSame([Node::class, Ergo\Register::class, WalletError::class], [(new ReflectionClass('ErgoNode'))->getName(), (new ReflectionClass('ErgoRegister'))->getName(), (new ReflectionClass('ErgoWalletError'))->getName()]);
    }

    /** [result of $f, deprecation messages it raised] */
    private static function deprecations(callable $f): array
    {
        $notes = [];
        set_error_handler(function (int $no, string $msg) use (&$notes) { $notes[] = $msg; return true; }, E_USER_DEPRECATED);
        try { return [$f(), &$notes]; } finally { restore_error_handler(); }
    }

    public function testNoShell(): void
    {
        $evil = 'x"; touch /tmp/pwned_ergo; echo "$(id) `id` \\ \'';
        $this->assertSame($evil, self::fake()->compile($evil)['args'][2], 'metacharacters arrive as one literal argument');
    }

    public function testSecretsViaEnvAndNetwork(): void
    {
        $r = self::fake('word1 word2')->compile('x');
        $this->assertSame('word1 word2', $r['mnemonic']);
        $this->assertStringNotContainsString('word1', json_encode($r['args']), 'mnemonic never in argv');
        $this->assertSame('mainnet', $r['network']);
        $this->assertSame('testnet', self::fake(network: 'testnet')->compile('x')['network']);
        putenv('ERGO_NETWORK=testnet');
        $this->assertSame('mainnet', self::fake()->compile('x')['network'], 'constructor network wins over parent env');
        $w = new Wallet(__DIR__ . '/fake-cli.php', nodeBin: PHP_BINARY, nodeUrl: 'http://n:9053');
        $this->assertSame('http://n:9053', $w->compile('x')['nodeUrl']);
    }

    public function testCompiledBinaryRunsDirectly(): void
    {
        $r = (new Wallet(__DIR__ . '/fake-bin', nodeBin: '/nonexistent-node'))->compile('x');
        $this->assertSame(['compile --script x', true], [$r['args'], $r['bin']]);
    }

    public static function cliErrors(): array
    {
        return [
            'cli error' => ['error', 'boom'],
            'non-zero exit' => ['exit2', 'exit 2'],
            'bad output' => ['garbage', 'bad output'],
            'stderr in the error' => ['garbage-stderr', 'node: boom'],
        ];
    }

    #[DataProvider('cliErrors')]
    public function testCliErrors(string $mode, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        self::fake(mode: $mode)->compile('x');
    }

    public function testReasonCode(): void
    {
        foreach (['error' => null, 'reason' => WalletError::BOX_PENDING] as $mode => $reason) {
            try {
                self::fake(mode: $mode)->compile('x');
                $this->fail("$mode: not thrown");
            } catch (WalletError $e) {
                $this->assertSame($reason, $e->reason, $mode);
            }
        }
    }

    public function testMissingScript(): void
    {
        $this->expectException(RuntimeException::class);
        (new Wallet('/nonexistent.mjs', nodeBin: PHP_BINARY))->compile('x');
    }

    public function testLotsOfStderrDoesNotDeadlock(): void
    {
        $this->assertTrue(self::fake(mode: 'stderr')->compile('x')['ok']);
    }

    public function testBigIntStaysExact(): void
    {
        $this->assertSame('92233720368547758071', self::fake(mode: 'bigint')->compile('x')['nanoErgs']);
    }
}
