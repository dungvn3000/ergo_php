<?php
require_once __DIR__ . '/ErgoWallet.php';
// Read-only Ergo node client in plain PHP (ext-curl): no CLI process per call. Node needs the extra index (isExplorer=true).
// Several node URLs = failover: a node that is down, times out or answers 5xx is skipped for the next one.
final class ErgoNode
{
    private const MAINNET_DEFAULT = 'https://sv1.erg.vn';
    private array $urls;
    private ?CurlHandle $curl = null; // reused: keeps the connection alive across calls

    /**
     * $urls: one URL, several (array, or comma-separated like ERGO_NODE_URL), or null = ERGO_NODE_URL env, else
     * https://sv1.erg.vn on mainnet (testnet must set one).
     */
    public function __construct(string|array|null $urls = null, private string $network = 'mainnet', private int $timeout = 15)
    {
        $urls ??= getenv('ERGO_NODE_URL') ?: ($network === 'testnet' ? '' : self::MAINNET_DEFAULT);
        $this->urls = array_values(array_filter(array_map(fn ($u) => rtrim(trim($u), '/'), is_array($urls) ? $urls : explode(',', $urls))));
        if (!$this->urls) throw new InvalidArgumentException('no Ergo node URL (ERGO_NODE_URL is required on testnet)');
    }

    /** GET $path; decoded JSON (int64 beyond PHP_INT_MAX as strings), null on 404. */
    public function get(string $path): mixed { return $this->request($path, null); }

    /** POST $body (encoded as JSON) to $path; null on 404. */
    public function post(string $path, mixed $body): mixed { return $this->request($path, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)); }

    public function height(): int { return (int) $this->get('/info')['fullHeight']; }

    /**
     * Unspent boxes of $address as the mempool sees them: unconfirmed outputs included, boxes spent by pending txs left
     * out. Same as the CLI's `boxes`. $limit: at most that many (one request); $newestFirst: newest boxes first.
     */
    public function boxes(string $address, ?int $limit = null, bool $newestFirst = false): array
    {
        $this->checkAddress($address);
        if ($limit !== null && $limit < 1) throw new InvalidArgumentException("limit must be at least 1, got: $limit");
        $order = $newestFirst ? 'desc' : 'asc';
        $boxes = [];
        for ($offset = 0; ; $offset += $page) {
            $page = min(500, $limit === null ? 500 : $limit - count($boxes));
            $got = $this->post("/blockchain/box/unspent/byAddress?offset=$offset&limit=$page&sortDirection=$order&includeUnconfirmed=true&excludeMempoolSpent=true", $address)
                ?? throw self::noIndex(); // a 404 here is a node without the index, not an empty address
            array_push($boxes, ...$got);
            if (count($got) < $page || ($limit !== null && count($boxes) >= $limit)) return $boxes;
        }
    }

    /** Same as the CLI's `balance`: confirmed nanoErgs + tokens, and the pending part under 'unconfirmed'. */
    public function balance(string $address): array
    {
        $this->checkAddress($address);
        $b = $this->post('/blockchain/balance', $address) ?? throw self::noIndex();
        $tokens = fn (array $ts) => array_map(fn ($t) => ['tokenId' => $t['tokenId'], 'amount' => $t['amount'], 'name' => $t['name'] ?? null, 'decimals' => $t['decimals'] ?? null], $ts);
        return ['address' => $address, 'nanoErgs' => $b['confirmed']['nanoErgs'], 'tokens' => $tokens($b['confirmed']['tokens']),
            'unconfirmed' => ['nanoErgs' => $b['unconfirmed']['nanoErgs'], 'tokens' => $tokens($b['unconfirmed']['tokens'])]];
    }

    /**
     * Same as the CLI's `status`: confirmed (+ height, confirmations) | pending (in the mempool) | not_found.
     * With $inputs (the tx's input box ids) a not_found tx is told apart: dropped (every input unspent and nothing
     * spending them: safe to re-send) | conflict (another tx spent or is spending an input; 'spentBy' once in a block).
     */
    public function status(string $txId, array $inputs = []): array
    {
        if (!preg_match('/^[0-9a-fA-F]{64}$/', $txId)) throw new RuntimeException("invalid tx id: $txId");
        if ($tx = $this->get("/blockchain/transaction/byId/$txId")) {
            return ['txId' => $txId, 'status' => 'confirmed', 'height' => $tx['inclusionHeight'], 'confirmations' => $tx['numConfirmations']];
        }
        if ($this->get("/transactions/unconfirmed/byTransactionId/$txId")) return ['txId' => $txId, 'status' => 'pending'];
        $unseen = false; // an input the node does not show (yet): no conflict found, but not provably dropped either
        foreach ($inputs as $box) {
            if (!preg_match('/^[0-9a-fA-F]{64}$/', $box)) throw new RuntimeException("invalid input box id: $box");
            if ($this->get("/utxo/withPool/byId/$box") !== null) {
                // our tx is in no mempool, so a pending spender is someone else's tx
                if ($this->get("/transactions/unconfirmed/inputs/byBoxId/$box") !== null) return ['txId' => $txId, 'status' => 'conflict', 'spentBy' => null];
                continue;
            }
            $spentBy = $this->get("/blockchain/box/byId/$box")['spentTransactionId'] ?? null;
            if ($spentBy === $txId) return $this->status($txId); // our tx got into a block meanwhile
            if ($spentBy !== null) return ['txId' => $txId, 'status' => 'conflict', 'spentBy' => $spentBy];
            $unseen = true;
        }
        return ['txId' => $txId, 'status' => $inputs && !$unseen ? 'dropped' : 'not_found'];
    }

    private static function noIndex(): RuntimeException
    {
        return new RuntimeException('node 404 on /blockchain: the node needs the extra index (isExplorer = true)');
    }

    private function checkAddress(string $address): void
    {
        if (!ErgoWallet::isValidAddress($address, $this->network)) throw new RuntimeException("invalid address: $address");
    }

    private function request(string $path, ?string $post): mixed
    {
        $this->curl ??= curl_init();
        $errors = [];
        foreach ($this->urls as $url) {
            curl_reset($this->curl);
            curl_setopt_array($this->curl, [
                CURLOPT_URL => $url . $path, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => min(5, $this->timeout), CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            ] + ($post === null ? [] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post])); // + not ...: keeps the int option keys
            $body = curl_exec($this->curl);
            $status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
            // down, timed out or failing: try the next node. A 4xx is the request's fault, the same on every node.
            if ($body === false || $status >= 500 || $status === 0) { $errors[] = "$url: " . ($body === false ? curl_error($this->curl) : "HTTP $status"); continue; }
            if ($status === 404) return null;
            if ($status !== 200) throw new RuntimeException("node $status: $path: " . substr($body, 0, 300));
            $data = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
            if ($data === null && trim($body) !== 'null') throw new RuntimeException("node bad JSON: $path");
            return $data;
        }
        throw new RuntimeException('no Ergo node answered: ' . implode('; ', $errors));
    }
}
