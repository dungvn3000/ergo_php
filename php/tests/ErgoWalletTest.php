<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ErgoWallet: unit conversion, offline checks, and the CLI wrapper against fake-cli.php (no node, no network). */
final class ErgoWalletTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('FAKE');
        putenv('ERGO_NETWORK');
    }

    /** A wallet whose "CLI" is fake-cli.php run by this PHP binary; $mode picks its behaviour (env FAKE). */
    private static function fake(?string $mnemonic = null, string $network = 'mainnet', string $mode = 'echo'): ErgoWallet
    {
        putenv("FAKE=$mode");
        return new ErgoWallet(__DIR__ . '/fake-cli.php', $mnemonic, $network, PHP_BINARY);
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
        $this->assertSame($nano, ErgoWallet::toNano($erg));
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
        $this->assertSame($erg, ErgoWallet::fromNano($nano));
    }

    public function testOtherDecimalsAndRoundTrip(): void
    {
        $this->assertSame('150', ErgoWallet::toNano('1.5', 2));
        $this->assertSame('1.5', ErgoWallet::fromNano('150', 2));
        $this->assertSame('7', ErgoWallet::toNano('7', 0));
        $this->assertSame('7', ErgoWallet::fromNano('7', 0));
        foreach (['0.000000001', '12.345', '1000000'] as $erg) $this->assertSame($erg, ErgoWallet::fromNano(ErgoWallet::toNano($erg)));
    }

    public static function badAmounts(): array
    {
        return [
            'too many decimals' => [fn () => ErgoWallet::toNano('0.0000000001')],
            'decimals on 0-decimal token' => [fn () => ErgoWallet::toNano('1.5', 0)],
            ...array_combine(array_map(fn ($b) => "toNano('$b')", ['-1', '1,5', '1e9', '', '.5', 'abc']),
                array_map(fn ($b) => [fn () => ErgoWallet::toNano($b)], ['-1', '1,5', '1e9', '', '.5', 'abc'])),
            ...array_combine(array_map(fn ($b) => "fromNano('$b')", ['-1', '1.5', '']),
                array_map(fn ($b) => [fn () => ErgoWallet::fromNano($b)], ['-1', '1.5', ''])),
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
        $this->assertSame('0e5751c026e543b2e8ab2eb06099daa1d1e5df47778f7787faab45cdf12fe3a8', ErgoWallet::blake2b256(''));
        $this->assertSame('bddd813c634239723171ef3fee98579b94964e3bb1cb3e427262c8c068d52319', ErgoWallet::blake2b256('abc'));
        // same as Fleet's blake2b256 (checked in node: pin bytes 0x1234)
        $this->assertSame('35826d51e070a6d9ac7e69df455191dc02f66678879a12511f5a91d8befacb11', ErgoWallet::blake2b256(hex2bin('1234')));
    }

    public function testIsValidAddress(): void
    {
        $main = '9f3ahQbB73sh7UE9S8pSKPhzw2rze7wBuM6vG4RdjdPUcooigPp';
        $testnet = '3Ww8jHAyyZi5HPgWzeT7B6uVytFJMLTZnyKBsXbwVPgmyv1ZeBN3';
        $this->assertTrue(ErgoWallet::isValidAddress($main), 'mainnet P2PK');
        $this->assertTrue(ErgoWallet::isValidAddress('NUtTcFoGpPj3UA4bVnbUr2n1N4rdfHhUfa6bktBatSX1ryJGzGKdvPXf11RXzocNwCKoZhXnfxzGB'), 'mainnet P2S');
        $this->assertTrue(ErgoWallet::isValidAddress($testnet, 'testnet'));
        $this->assertFalse(ErgoWallet::isValidAddress($testnet), 'testnet address on mainnet');
        $this->assertFalse(ErgoWallet::isValidAddress($main, 'testnet'), 'mainnet address on testnet');
        $this->assertFalse(ErgoWallet::isValidAddress(substr($main, 0, -1) . 'q'), 'bad checksum');
        $this->assertFalse(ErgoWallet::isValidAddress('9f3ahQbB73sh7UE9S8pSKPhzw2rze7wBuM6vG4RdjdPUcooigP0'), 'non-base58 char');
        $this->assertFalse(ErgoWallet::isValidAddress(''));
        $this->assertFalse(ErgoWallet::isValidAddress('9f'));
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
        $this->assertSame(['send', '--index', '0', '--box', 'b'], self::fake()->send(null, null, boxes: ['b'])['args'], 'sweep');
    }

    public function testMintBurnExtDataBoxesArgs(): void
    {
        $r = self::fake()->send('9to', null, mint: ['amount' => '1000', 'name' => '-Flip', 'decimals' => 2, 'description' => 'a b'],
            burn: ['tid' => '3'], ext: [0 => 'int:7'], dataBoxes: ['d1'], boxes: ['b1']);
        $this->assertSame(['send', '--index', '0', '--mint=1000', '--name=-Flip', '--decimals=2', '--description=a b', '--burn', 'tid:3',
            '--ext', '0=int:7', '--data-box', 'd1', '--to', '9to', '--box', 'b1'], $r['args']);
        $this->assertSame(['send', '--index', '1', '--mint=5', '--dry-run'], self::fake()->mint('5', index: 1, dryRun: true)['args'], 'mint: only what is given');
        $this->assertSame(['send', '--index', '0', '--burn', 'tid:9'], self::fake()->burn(['tid' => '9'])['args']);
    }

    public function testMessagesAndOfflineHelpersArgs(): void
    {
        $this->assertSame(['sign-message', '--index', '2', '--message=--hi there'], self::fake()->signMessage('--hi there', 2)['args'], '= form: a message may start with -');
        $this->assertTrue(self::fake()->verifyMessage('9a', 'hi', 'ab'));
        $this->assertSame(['address-info', '9a'], self::fake()->addressInfo('9a')['args']);
        $this->assertSame(['address-info', '--tree=0008cd'], self::fake()->addressFromTree('0008cd')['args']);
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

    public function testNewWalletSwitchesMnemonic(): void
    {
        $w = self::fake('old words');
        $this->assertSame($w, $w->newWallet());
        $this->assertSame('new --strength 160', $w->mnemonic());
        $this->assertSame('new --strength 160', $w->compile('x')['mnemonic'], 'used for later calls');
        $this->assertSame('new --strength 256', $w->newWallet(24)->mnemonic());
        $this->assertSame('new --strength 128', $w->newWallet(12)->mnemonic());
        $this->expectExceptionMessage('words must be');
        $w->newWallet(13);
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
        $w = new ErgoWallet(__DIR__ . '/fake-cli.php', node: PHP_BINARY, nodeUrl: 'http://n:9053');
        $this->assertSame('http://n:9053', $w->compile('x')['nodeUrl']);
    }

    public function testCompiledBinaryRunsDirectly(): void
    {
        $r = (new ErgoWallet(__DIR__ . '/fake-bin', node: '/nonexistent-node'))->compile('x');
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
        foreach (['error' => null, 'reason' => ErgoWalletError::BOX_PENDING] as $mode => $reason) {
            try {
                self::fake(mode: $mode)->compile('x');
                $this->fail("$mode: not thrown");
            } catch (ErgoWalletError $e) {
                $this->assertSame($reason, $e->reason, $mode);
            }
        }
    }

    public function testMissingScript(): void
    {
        $this->expectException(RuntimeException::class);
        (new ErgoWallet('/nonexistent.mjs', node: PHP_BINARY))->compile('x');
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
