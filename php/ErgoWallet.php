<?php
require_once __DIR__ . '/ErgoNode.php';

/** An error reported by the CLI. $reason is a stable code to branch on (the message text may change), null otherwise. */
class ErgoWalletError extends RuntimeException
{
    public const INSUFFICIENT_INPUTS = 'insufficient_inputs'; // the inputs do not cover the outputs + fee
    public const BOX_PENDING = 'box_pending';                 // a --box is being spent by a pending tx

    public function __construct(string $message, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}

// Thin wrapper around ergo-wallet.mjs. Mnemonic goes via env (not argv) so it never shows in `ps`.
final class ErgoWallet
{
    public function __construct(
        private string $script,              // absolute path to ergo-wallet.mjs, or the compiled binary (dist/ergo-wallet)
        private ?string $mnemonic = null,    // null = ERGO_MNEMONIC of this process's env, if set (a wallet meant to only read should run where it is not)
        private string $network = 'mainnet', // or 'testnet'
        private string $node = 'node',
        private ?string $nodeUrl = null,     // Ergo node API (isExplorer=true), comma-separated for failover; null = ERGO_NODE_URL env, else mainnet https://sv1.erg.vn
    ) {}

    private ?ErgoNode $client = null;

    /** Read-only node client (plain PHP, no CLI process) on this wallet's node URL(s) and network. */
    public function node(): ErgoNode { return $this->client ??= new ErgoNode($this->nodeUrl, $this->network); }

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
    public static function isValidAddress(string $address, string $network = 'mainnet'): bool
    {
        return self::addressBytes($address, $network) !== null;
    }

    /** Public key (33-byte compressed, hex) of a valid P2PK address of $network; null for anything else. Offline. */
    public static function publicKey(string $address, string $network = 'mainnet'): ?string
    {
        $bin = self::addressBytes($address, $network);
        return $bin !== null && (ord($bin[0]) & 0x0f) === 1 && strlen($bin) === 38 ? bin2hex(substr($bin, 1, 33)) : null;
    }

    /** Raw bytes of a valid address (head byte + content + 4-byte checksum), or null. */
    private static function addressBytes(string $address, string $network): ?string
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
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
        if (($head & 0xf0) !== ($network === 'testnet' ? 0x10 : 0x00) || !in_array($head & 0x0f, [1, 2, 3], true)) return null;
        return substr(hex2bin(self::blake2b256(substr($bin, 0, -4))), 0, 4) === substr($bin, -4) ? $bin : null;
    }

    /** Generate a fresh mnemonic and switch this wallet to it (replaces any current one). Save ->mnemonic() somewhere safe.
     *  $words: 12, 15, 18, 21 or 24. */
    public function newWallet(int $words = 15): static
    {
        if (!in_array($words, [12, 15, 18, 21, 24], true)) throw new InvalidArgumentException("words must be 12, 15, 18, 21 or 24, got: $words");
        $this->mnemonic = $this->run(['new', '--strength', (string)($words / 3 * 32)])['mnemonic']; // CLI takes entropy bits
        return $this;
    }

    public function mnemonic(): ?string { return $this->mnemonic; }
    
    public function addresses(int $index = 0, int $count = 1): array { return $this->run(['address', '--index', (string)$index, '--count', (string)$count])['addresses']; }
    
    // reads go straight to the node (ErgoNode), no CLI process
    public function balance(string $address): array { return $this->node()->balance($address); }
    /** Unspent boxes of $address (mempool-aware): [['boxId'=>.., 'value'=>.., 'assets'=>[..], 'additionalRegisters'=>[..], ..], ..] */
    public function boxes(string $address): array { return $this->node()->boxes($address); }

    /**
     * ['status' => 'confirmed'|'pending'|'not_found', 'height' => .., 'confirmations' => ..] (height/confirmations only when confirmed).
     * $inputs = the tx's input box ids: not_found becomes 'dropped' (safe to re-send) or 'conflict' (+ 'spentBy'), see ErgoNode::status().
     */
    public function status(string $txId, array $inputs = []): array { return $this->node()->status($txId, $inputs); }

    /**
     * Compile ErgoScript to ergoTree + P2S address.
     * $consts: [name => 'int:123' | 'long:123' | 'pk:<address or pubkey hex>' | 'bytes:<hex>' | 'hex:<serialized constant>']
     */
    public function compile(string $script, array $consts = []): array
    {
        $args = ['compile', '--script', $script];
        foreach ($consts as $name => $v) array_push($args, '--const', "$name=$v");
        return $this->run($args);
    }

    /**
     * Multi-party tx, never submitted. $spec: ['inputs' => [box, ...], 'outputs' => [['address' => ..., 'value' => nanoERG,
     * 'registers' => ['R4' => 'hex:0201', ...] (same types as compile()), 'assets' => [['tokenId' => ..., 'amount' => ...]]]],
     * 'changeAddress' => ..., 'fee' => nanoERG (optional), 'height' => n (optional, else the node's), 'dataInputs' => [box]].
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
    public function sendAll(string $to, ?string $fee = null, int|array $index = 0, bool $dryRun = false): array
    {
        $args = ['send', ...self::indexArgs($index), '--to', $to, '--all'];
        if ($fee !== null) array_push($args, '--fee', $fee);
        if ($dryRun) $args[] = '--dry-run';
        return $this->run($args);
    }

    /**
     * $amount/$fee in nanoERG as numeric strings (1 ERG = 1000000000); null $amount with tokens = min box value.
     * $tokens: [tokenId => amount (raw units, no decimals)]
     * $boxes: box ids to spend (e.g. contract boxes); with $to = null they are swept back to own address.
     * $regs: registers on the $to output (OUTPUTS(0)), e.g. ['R4' => 'bytes:<hex>'], same types as compile().
     * $boxLast: put $boxes after the wallet's own inputs (for contracts reading INPUTS(INPUTS.size-1)); default first.
     * $outs: extra plain-ERG outputs after the $to one, as [[address, nanoERG], ...]; addresses may repeat, and $to may be
     *        null when there are $outs (e.g. split a wallet: send(null, null, outs: [[$me, '1000000000'], [$me, '1000000000']])).
     *        Result 'outBoxIds' lists their box ids in the same order.
     * $mint: a new EIP-4 token on the $to output (own address when $to is null): ['amount' => raw units, 'name' => .., 'decimals' => ..,
     *        'description' => ..]; result 'mintedTokenId' (= the tx's first input box id). See mint().
     * $burn: [tokenId => amount] destroyed on purpose. $ext: context variables on the $boxes inputs, [n => 'type:value']
     *        (read by getVar[T](n)). $dataBoxes: box ids read by the contracts (CONTEXT.dataInputs), not spent.
     */
    public function send(?string $to, ?string $amount, array $tokens = [], ?string $fee = null, int|array $index = 0, bool $dryRun = false, array $boxes = [], array $regs = [], bool $boxLast = false, array $outs = [], ?array $mint = null, array $burn = [], array $ext = [], array $dataBoxes = []): array
    {
        $args = ['send', ...self::indexArgs($index)];
        if ($mint !== null) {
            $args[] = '--mint=' . ($mint['amount'] ?? throw new InvalidArgumentException('mint needs an amount'));
            foreach (['name', 'decimals', 'description'] as $k) if (isset($mint[$k])) $args[] = "--$k=" . $mint[$k]; // = form: a value may start with -
        }
        foreach ($burn as $id => $n) array_push($args, '--burn', "$id:$n");
        foreach ($ext as $n => $v) array_push($args, '--ext', "$n=$v");
        foreach ($dataBoxes as $id) array_push($args, '--data-box', $id);
        if ($to !== null) array_push($args, '--to', $to);
        foreach ($outs as [$addr, $nano]) array_push($args, '--out', "$addr:$nano");
        foreach ($boxes as $id) array_push($args, '--box', $id);
        foreach ($regs as $r => $v) array_push($args, '--reg', "$r=$v");
        if ($amount !== null) array_push($args, '--amount', $amount);
        foreach ($tokens as $id => $n) array_push($args, '--token', "$id:$n");
        if ($fee !== null) array_push($args, '--fee', $fee);
        if ($dryRun) $args[] = '--dry-run';
        if ($boxLast) $args[] = '--box-last';
        return $this->run($args);
    }

    /** Mint a new EIP-4 token (raw $amount, no decimals applied) to $to, or to own address. Result 'mintedTokenId'. */
    public function mint(string $amount, ?string $name = null, ?int $decimals = null, ?string $description = null, ?string $to = null, int|array $index = 0, bool $dryRun = false): array
    {
        $mint = array_filter(['amount' => $amount, 'name' => $name, 'decimals' => $decimals, 'description' => $description], fn ($v) => $v !== null);
        return $this->send($to, null, index: $index, dryRun: $dryRun, mint: $mint);
    }

    /** Destroy tokens on purpose: [tokenId => raw amount]. */
    public function burn(array $tokens, ?string $fee = null, int|array $index = 0, bool $dryRun = false): array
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

    /** ['address', 'network', 'type' => 'P2PK'|'P2SH'|'P2S', 'ergoTree', 'publicKey' (hex, P2PK only, else null)]. Offline. */
    public function addressInfo(string $address): array
    {
        return $this->run(['address-info', $address]);
    }

    /** addressInfo() of the address an ergoTree (hex) has. Offline. */
    public function addressFromTree(string $ergoTree): array
    {
        return $this->run(['address-info', "--tree=$ergoTree"]);
    }

    /**
     * Smallest value (nanoERG, string) a box to $address with $tokens [tokenId => amount] and $regs may hold: the protocol's
     * 360 nanoERG per byte. Wallets usually send at least 1000000 (0.001 ERG). Offline.
     */
    public function minBoxValue(string $address, array $tokens = [], array $regs = []): string
    {
        $args = ['min-value', "--to=$address"];
        foreach ($tokens as $id => $n) array_push($args, '--token', "$id:$n");
        foreach ($regs as $r => $v) array_push($args, '--reg', "$r=$v");
        return (string) $this->run($args)['nanoErgs'];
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
        $cmd = in_array(pathinfo($this->script, PATHINFO_EXTENSION), ['', 'exe'], true) ? [$this->script] : [$this->node, $this->script];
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
        if ($error !== null) throw new ErgoWalletError((string) $error, (is_array($data) ? $data['reason'] ?? null : $data->reason ?? null) ?: null);
        if ($code !== 0) throw new RuntimeException("exit $code");
        return $data;
    }
}
