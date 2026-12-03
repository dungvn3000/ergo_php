<?php

namespace Ergo;

use InvalidArgumentException;
use RuntimeException;

/**
 * Thin wrapper around ergo-wallet.mjs (Fleet SDK). The mnemonic goes via env (not argv), so it never shows in `ps`.
 * Conventions: amounts in are numeric strings or ints, amounts out are strings; bad arguments throw
 * InvalidArgumentException; CLI errors throw WalletError (with a stable $reason where callers branch), node errors
 * NodeError. Offline helpers are static and run in plain PHP, except minBoxValue() and verifyMessage() (Fleet code).
 */
final class Wallet
{
    private const BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    // ergoTree templates (Fleet): P2PK = prefix + 33-byte key; P2SH = prefix + 24-byte hash + suffix
    private const P2PK_TREE = '0008cd';
    private const P2SH_TREE = ['00ea02d193b4cbe4e3010e040004300e18', 'd40801'];

    private ?string $cli;
    private string $network;
    private string $nodeBin;
    private ?Node $client = null;

    /**
     * $cli: path to ergo-wallet.mjs, or the compiled binary (dist/ergo-wallet).
     * $mnemonic: null = ERGO_MNEMONIC of this process's env, if set (a wallet meant to only read should run where it is not).
     * $nodeBin: the Node.js executable that runs the .mjs CLI (absolute path for cron).
     * $nodeUrl: Ergo node API (isExplorer=true), comma-separated for failover; null = ERGO_NODE_URL env, else mainnet https://sv1.erg.vn.
     * Old names still work, deprecated: script: (= $cli), node: (= $nodeBin).
     */
    public function __construct(
        ?string $cli = null,
        private ?string $mnemonic = null,
        string $network = Network::MAINNET,
        string $nodeBin = 'node',
        private ?string $nodeUrl = null,
        mixed ...$legacy,
    ) {
        $legacy = self::legacy($legacy, ['script' => 'cli', 'node' => 'nodeBin']);
        $this->cli = $legacy['cli'] ?? $cli ?? throw new InvalidArgumentException('the CLI path ($cli) is required');
        $this->nodeBin = $legacy['nodeBin'] ?? $nodeBin;
        $this->network = Network::check($network);
    }

    /** A wallet with a fresh mnemonic ($words: 12, 15, 18, 21 or 24). Save ->mnemonic() somewhere safe. */
    public static function create(string $cli, int $words = 15, string $network = Network::MAINNET, string $nodeBin = 'node', ?string $nodeUrl = null): self
    {
        $w = new self($cli, null, $network, $nodeBin, $nodeUrl);
        $w->mnemonic = $w->generateMnemonic($words);
        return $w;
    }

    /** @deprecated use Wallet::create(): this replaces the mnemonic of the wallet it is called on. */
    public function newWallet(int $words = 15): static
    {
        trigger_error('Ergo\Wallet::newWallet() is deprecated, use Wallet::create()', E_USER_DEPRECATED);
        $this->mnemonic = $this->generateMnemonic($words);
        return $this;
    }

    public function mnemonic(): ?string { return $this->mnemonic; }

    public function network(): string { return $this->network; }

    /** Read-only node client (plain PHP, no CLI process) on this wallet's node URL(s) and network. */
    public function node(): Node { return $this->client ??= new Node($this->nodeUrl, $this->network); }

    /**
     * '1.5' ERG -> '1500000000' nanoERG. String math (floats lose precision). $decimals = token decimals for tokens.
     * Throws on more decimals than allowed instead of silently rounding.
     */
    public static function toNano(string|int $amount, int $decimals = 9): string
    {
        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', (string)$amount, $m)) throw new InvalidArgumentException("invalid amount: $amount");
        $frac = $m[2] ?? '';
        if (strlen(rtrim($frac, '0')) > $decimals) throw new InvalidArgumentException("more than $decimals decimals: $amount");
        return ltrim($m[1] . str_pad(substr($frac, 0, $decimals), $decimals, '0'), '0') ?: '0';
    }

    /** '1500000000' nanoERG -> '1.5' ERG. */
    public static function fromNano(string|int $nano, int $decimals = 9): string
    {
        if (!preg_match('/^\d+$/', (string)$nano)) throw new InvalidArgumentException("invalid nano amount: $nano");
        $s = str_pad(ltrim((string)$nano, '0'), $decimals + 1, '0', STR_PAD_LEFT);
        $int = substr($s, 0, -$decimals ?: null);
        $frac = rtrim($decimals ? substr($s, -$decimals) : '', '0');
        return $frac === '' ? $int : "$int.$frac";
    }

    /**
     * BLAKE2b-256 of raw bytes, as hex: the blake2b256() of ErgoScript. For hex input pass hex2bin($hex).
     * e.g. blake2b256($secret . $choice), blake2b256(hex2bin($ergoTree)).
     */
    public static function blake2b256(string $bytes): string
    {
        if (!function_exists('sodium_crypto_generichash')) throw new RuntimeException('ext-sodium is required for blake2b256');
        return bin2hex(sodium_crypto_generichash($bytes, '', 32)); // libsodium generichash = BLAKE2b, unkeyed, 32-byte output
    }

    /**
     * Offline Ergo address check: base58, known type (P2PK/P2SH/P2S), $network prefix, blake2b checksum. No CLI call.
     */
    public static function isValidAddress(string $address, string $network = Network::MAINNET): bool
    {
        return self::addressBytes($address, Network::check($network)) !== null;
    }

    /** Public key (33-byte compressed, hex) of a valid P2PK address of $network; null for anything else. Offline. */
    public static function publicKey(string $address, string $network = Network::MAINNET): ?string
    {
        $bin = self::addressBytes($address, Network::check($network));
        return $bin !== null && (ord($bin[0]) & 0x0f) === 1 && strlen($bin) === 38 ? bin2hex(substr($bin, 1, 33)) : null;
    }

    /** Raw bytes of a valid address (head byte + content + 4-byte checksum), or null. */
    private static function addressBytes(string $address, string $network): ?string
    {
        $alphabet = self::BASE58;
        if ($address === '' || strspn($address, $alphabet) !== strlen($address)) return null;
        // base58 -> bytes, little-endian byte array (no bcmath/gmp needed)
        $bytes = [];
        foreach (str_split($address) as $ch) {
            $carry = strpos($alphabet, $ch);
            foreach ($bytes as $i => $b) { $carry += $b * 58; $bytes[$i] = $carry & 0xff; $carry >>= 8; }
            for (; $carry; $carry >>= 8) $bytes[] = $carry & 0xff;
        }
        $bin = str_repeat("\0", strspn($address, '1')) . pack('C*', ...array_reverse($bytes));
        if (strlen($bin) < 6) return null;
        $head = ord($bin[0]);
        if (($head & 0xf0) !== ($network === Network::TESTNET ? 0x10 : 0x00) || !in_array($head & 0x0f, [1, 2, 3], true)) return null;
        return substr(hex2bin(self::blake2b256(substr($bin, 0, -4))), 0, 4) === substr($bin, -4) ? $bin : null;
    }

    /**
     * What an address is, offline: ['address', 'network', 'type' => 'P2PK'|'P2SH'|'P2S', 'ergoTree', 'publicKey' (hex, P2PK
     * only, else null)]. InvalidArgumentException if it is not a valid address of $network.
     */
    public static function addressInfo(string $address, string $network = Network::MAINNET): array
    {
        $bin = self::addressBytes($address, Network::check($network)) ?? throw new InvalidArgumentException("invalid $network address: $address");
        $content = bin2hex(substr($bin, 1, -4));
        [$type, $tree, $pk] = match (ord($bin[0]) & 0x0f) {
            1 => ['P2PK', self::P2PK_TREE . $content, $content],
            2 => ['P2SH', self::P2SH_TREE[0] . $content . self::P2SH_TREE[1], null],
            3 => ['P2S', $content, null],
        };
        return ['address' => $address, 'network' => $network, 'type' => $type, 'ergoTree' => $tree, 'publicKey' => $pk];
    }

    /** addressInfo() of the address an ergoTree (hex) has, offline. */
    public static function addressFromTree(string $ergoTree, string $network = Network::MAINNET): array
    {
        Network::check($network);
        $tree = strtolower($ergoTree);
        if ($tree === '' || strlen($tree) % 2 || !ctype_xdigit($tree)) throw new InvalidArgumentException("ergoTree must be hex, got: $ergoTree");
        [$p2shPrefix, $p2shSuffix] = self::P2SH_TREE;
        [$type, $content] = match (true) {
            strlen($tree) === 72 && str_starts_with($tree, self::P2PK_TREE) => [1, substr($tree, 6)],
            strlen($tree) === 88 && str_starts_with($tree, $p2shPrefix) && str_ends_with($tree, $p2shSuffix) => [2, substr($tree, strlen($p2shPrefix), 48)],
            default => [3, $tree],
        };
        $body = chr(($network === Network::TESTNET ? 0x10 : 0x00) | $type) . hex2bin($content);
        return self::addressInfo(self::base58($body . substr(hex2bin(self::blake2b256($body)), 0, 4)), $network);
    }

    private static function base58(string $bin): string
    {
        $digits = []; // little-endian base58 digits
        foreach (str_split($bin) as $ch) {
            $carry = ord($ch);
            foreach ($digits as $i => $d) { $carry += $d << 8; $digits[$i] = $carry % 58; $carry = intdiv($carry, 58); }
            for (; $carry; $carry = intdiv($carry, 58)) $digits[] = $carry % 58;
        }
        $out = str_repeat('1', strspn($bin, "\0"));
        for ($i = count($digits) - 1; $i >= 0; $i--) $out .= self::BASE58[$digits[$i]];
        return $out;
    }

    public function addresses(int $index = 0, int $count = 1): array { return $this->run(['address', '--index', (string)$index, '--count', (string)$count])['addresses']; }

    // reads go straight to the node (Node), no CLI process
    public function balance(string $address): array { return $this->node()->balance($address); }
    /** Unspent boxes of $address (mempool-aware), raw node boxes: [['boxId'=>.., 'value'=>.., 'assets'=>[..], ..], ..] */
    public function boxes(string $address): array { return $this->node()->boxes($address); }

    /** See Node::status(): Node::CONFIRMED | PENDING | NOT_FOUND, and with $inputs DROPPED | CONFLICT. */
    public function status(string $txId, array $inputs = []): array { return $this->node()->status($txId, $inputs); }

    /**
     * Compile ErgoScript to ergoTree + P2S address.
     * $consts: [name => 'bool:true' | 'byte:1' | 'short:1' | 'int:123' | 'long:123' | 'pk:<address or pubkey hex>' | 'bytes:<hex>' | 'hex:<serialized constant>']
     */
    public function compile(string $script, array $consts = []): array
    {
        $args = ['compile', '--script', $script];
        foreach ($consts as $name => $v) array_push($args, '--const', "$name=$v");
        return $this->run($args);
    }

    /**
     * Multi-party tx, never submitted. $spec: ['inputs' => [box (+ 'extension' => [n => 'type:value']), ...],
     * 'outputs' => [['address' => .., 'value' => nanoERG, 'registers' => ['R4' => 'type:value', ..], 'assets' => [['tokenId' => .., 'amount' => ..]],
     * 'mint' => ['amount' => .., 'name' => .., 'decimals' => .., 'description' => ..]]], 'burn' => [['tokenId' => .., 'amount' => ..]],
     * 'changeAddress' => .., 'fee' => nanoERG (optional), 'height' => n (optional, else the node's), 'dataInputs' => [box]].
     * A list of specs builds them all in one call and returns ['txs' => [...]]. Every input is spent, in the given order.
     * $sign: sign the inputs of this wallet's P2PK address(es) $index; the others get an empty proof for their owner.
     * Result per tx: unsigned (EIP-12), signedInputs, otherInputs, and with $sign: txId, outputBoxIds, signed.
     * $objects: decode as stdClass, so empty maps (registers, extension) stay {} when re-encoded for a dApp connector.
     */
    public function build(array $spec, bool $sign = false, int|array $index = 0, bool $objects = false): array|object
    {
        $args = ['build', ...self::indexArgs($index)];
        if ($sign) $args[] = '--sign';
        return $this->run($args, json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), !$objects);
    }

    /** Send everything (all ERG minus fee + all tokens) of address $index (or several: [0, 1]) to $to. */
    public function sendAll(string $to, string|int|null $fee = null, int|array $index = 0, bool $dryRun = false): array
    {
        $args = ['send', ...self::indexArgs($index), '--to', $to, '--all'];
        if ($fee !== null) array_push($args, '--fee', (string) $fee);
        if ($dryRun) $args[] = '--dry-run';
        return self::amountsAsStrings($this->run($args));
    }

    /**
     * $to + $amount (nanoERG; null with tokens or a mint = 1000000): the first output, OUTPUTS(0). Pass the rest by name.
     * $tokens: [tokenId => amount (raw units, no decimals)] on the $to output.
     * $inputs: box ids to spend first (e.g. contract boxes); with $to = null they are swept back to own address.
     * $registers: on the $to output, e.g. ['R4' => 'bytes:<hex>'], same types as compile().
     * $inputsLast: put $inputs after the wallet's own inputs (for contracts reading INPUTS(INPUTS.size-1)).
     * $outs: extra plain-ERG outputs after the $to one, as [[address, nanoERG], ...]; addresses may repeat, and $to may be
     *        null when there are $outs (e.g. split a wallet). Result 'outBoxIds' lists their box ids in the same order.
     * $mint: a new EIP-4 token on the $to output (own address when $to is null): ['amount' => raw units, 'name' => ..,
     *        'decimals' => .., 'description' => ..]; result 'mintedTokenId' (= the tx's first input box id). See mint().
     * $burn: [tokenId => amount] destroyed on purpose.
     * $extension: context variables on the $inputs, [n => 'type:value'] (read by getVar[T](n)).
     * $dataInputs: box ids read by the contracts (CONTEXT.dataInputs), not spent.
     * Old names still work, deprecated: boxes: (= $inputs), regs: (= $registers), boxLast: (= $inputsLast), ext: (= $extension),
     * dataBoxes: (= $dataInputs).
     */
    public function send(
        ?string $to,
        string|int|null $amount,
        array $tokens = [],
        string|int|null $fee = null,
        int|array $index = 0,
        bool $dryRun = false,
        array $inputs = [],
        array $registers = [],
        bool $inputsLast = false,
        array $outs = [],
        ?array $mint = null,
        array $burn = [],
        array $extension = [],
        array $dataInputs = [],
        mixed ...$legacy,
    ): array {
        $legacy = self::legacy($legacy, ['boxes' => 'inputs', 'regs' => 'registers', 'boxLast' => 'inputsLast', 'ext' => 'extension', 'dataBoxes' => 'dataInputs']);
        [$inputs, $registers, $inputsLast, $extension, $dataInputs] = [$legacy['inputs'] ?? $inputs, $legacy['registers'] ?? $registers,
            $legacy['inputsLast'] ?? $inputsLast, $legacy['extension'] ?? $extension, $legacy['dataInputs'] ?? $dataInputs];
        $args = ['send', ...self::indexArgs($index)];
        if ($mint !== null) {
            $args[] = '--mint=' . ($mint['amount'] ?? throw new InvalidArgumentException('mint needs an amount'));
            foreach (['name', 'decimals', 'description'] as $k) if (isset($mint[$k])) $args[] = "--$k=" . $mint[$k]; // = form: a value may start with -
        }
        foreach ($burn as $id => $n) array_push($args, '--burn', "$id:$n");
        foreach ($extension as $n => $v) array_push($args, '--ext', "$n=$v");
        foreach ($dataInputs as $id) array_push($args, '--data-box', $id);
        if ($to !== null) array_push($args, '--to', $to);
        foreach ($outs as [$addr, $nano]) array_push($args, '--out', "$addr:$nano");
        foreach ($inputs as $id) array_push($args, '--box', $id);
        foreach ($registers as $r => $v) array_push($args, '--reg', "$r=$v");
        if ($amount !== null) array_push($args, '--amount', (string) $amount);
        foreach ($tokens as $id => $n) array_push($args, '--token', "$id:$n");
        if ($fee !== null) array_push($args, '--fee', (string) $fee);
        if ($dryRun) $args[] = '--dry-run';
        if ($inputsLast) $args[] = '--box-last';
        return self::amountsAsStrings($this->run($args));
    }

    /** Mint a new EIP-4 token (raw $amount, no decimals applied) to $to, or to own address. Result 'mintedTokenId'. */
    public function mint(string|int $amount, ?string $name = null, ?int $decimals = null, ?string $description = null, ?string $to = null, int|array $index = 0, bool $dryRun = false): array
    {
        $mint = array_filter(['amount' => $amount, 'name' => $name, 'decimals' => $decimals, 'description' => $description], fn ($v) => $v !== null);
        return $this->send($to, null, index: $index, dryRun: $dryRun, mint: $mint);
    }

    /** Destroy tokens on purpose: [tokenId => raw amount]. */
    public function burn(array $tokens, string|int|null $fee = null, int|array $index = 0, bool $dryRun = false): array
    {
        return $this->send(null, null, fee: $fee, index: $index, dryRun: $dryRun, burn: $tokens);
    }

    /** Sign a text with the key of address $index (Fleet ErgoMessage): ['address' => .., 'message' => .., 'signature' => hex]. */
    public function signMessage(string $message, int $index = 0): array
    {
        return $this->run(['sign-message', '--index', (string) $index, "--message=$message"]);
    }

    /** Whether $signature (from signMessage) is $message signed by the key of P2PK $address. No mnemonic needed. */
    public function verifyMessage(string $address, string $message, string $signature): bool
    {
        return $this->run(['verify-message', "--address=$address", "--message=$message", "--signature=$signature"])['valid'];
    }

    /**
     * Smallest value (nanoERG) a box to $address with $tokens [tokenId => amount] and $registers may hold: the protocol's
     * 360 nanoERG per byte. Wallets usually send at least 1000000 (0.001 ERG). No mnemonic or node needed.
     */
    public function minBoxValue(string $address, array $tokens = [], array $registers = []): string
    {
        $args = ['min-value', "--to=$address"];
        foreach ($tokens as $id => $n) array_push($args, '--token', "$id:$n");
        foreach ($registers as $r => $v) array_push($args, '--reg', "$r=$v");
        return (string) $this->run($args)['nanoErgs'];
    }

    private function generateMnemonic(int $words): string
    {
        if (!in_array($words, [12, 15, 18, 21, 24], true)) throw new InvalidArgumentException("words must be 12, 15, 18, 21 or 24, got: $words");
        return $this->run(['new', '--strength', (string)($words / 3 * 32)])['mnemonic']; // CLI takes entropy bits
    }

    /** send() results: the CLI writes amounts as JSON numbers; hand them out as strings, like every amount here. */
    private static function amountsAsStrings(array $r): array
    {
        foreach (['amount', 'fee'] as $k) if (isset($r[$k])) $r[$k] = (string) $r[$k];
        foreach (['tokens', 'outs', 'burned'] as $k) foreach ($r[$k] ?? [] as $i => $x) if (isset($x['amount'])) $r[$k][$i]['amount'] = (string) $x['amount'];
        return $r;
    }

    /**
     * Arguments passed under an old (renamed) parameter name: [new name => value], with a deprecation notice. Anything
     * else left over is an error, as PHP itself would raise for an unknown named argument.
     */
    private static function legacy(array $legacy, array $renamed): array
    {
        $out = [];
        foreach ($legacy as $name => $value) {
            if (!is_string($name) || !isset($renamed[$name])) throw new \Error(is_string($name) ? "Unknown named parameter \$$name" : 'Too many arguments');
            trigger_error("parameter \$$name is deprecated, use \${$renamed[$name]}", E_USER_DEPRECATED);
            $out[$renamed[$name]] = $value;
        }
        return $out;
    }

    /** $index: one address index, or several of the same mnemonic ([0, 1]): their boxes are all spendable, change goes to the first. */
    private static function indexArgs(int|array $index): array
    {
        $args = [];
        foreach ((array)$index as $i) array_push($args, '--index', (string)$i);
        return $args;
    }

    private function run(array $args, ?string $stdin = null, bool $assoc = true): array|object
    {
        $env = getenv();
        $env['ERGO_NETWORK'] = $this->network; // the constructor's network wins over the parent env
        if ($this->mnemonic !== null) $env['ERGO_MNEMONIC'] = $this->mnemonic; // else the parent's ERGO_MNEMONIC (if any) is inherited, like ERGO_NODE_URL
        if ($this->nodeUrl !== null) $env['ERGO_NODE_URL'] = $this->nodeUrl;

        // array command = no shell, no injection
        // compiled binary (no extension / .exe) runs directly; scripts run through the interpreter
        $cmd = in_array(pathinfo($this->cli, PATHINFO_EXTENSION), ['', 'exe'], true) ? [$this->cli] : [$this->nodeBin, $this->cli];
        // stderr goes to a temp file, not a pipe: a full stderr pipe (64 KB) would block the CLI while we wait on stdout
        $errFile = tmpfile() ?: throw new RuntimeException('cannot create a temp file for stderr');
        $proc = proc_open([...$cmd, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errFile], $pipes, null, $env);
        if (!is_resource($proc)) { fclose($errFile); throw new RuntimeException('cannot start node'); }
        fwrite($pipes[0], $stdin ?? ''); // the CLI reads all of stdin before writing anything
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($proc);
        rewind($errFile);
        $err = substr((string) stream_get_contents($errFile), 0, 2000); // enough for an error message
        fclose($errFile);

        // JSON_BIGINT_AS_STRING: nanoERG amounts can exceed PHP_INT_MAX for tokens
        $data = json_decode($out, $assoc, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($data) && !is_object($data)) throw new RuntimeException("ergo-wallet bad output (exit $code): $out $err");
        $error = is_array($data) ? $data['error'] ?? null : $data->error ?? null;
        if ($error !== null) throw new WalletError((string) $error, (is_array($data) ? $data['reason'] ?? null : $data->reason ?? null) ?: null);
        if ($code !== 0) throw new RuntimeException("exit $code");
        return $data;
    }
}
