# ergo-php

Ergo wallet CLI built on [Fleet SDK](https://github.com/fleet-sdk/fleet), made to be called from PHP apps.
Every command prints **one JSON object** to stdout. On error: `{"error":"..."}` and exit code `1`, plus a stable `"reason"` code for errors callers branch on: `insufficient_inputs` (inputs do not cover outputs + fee), `box_pending` (a `--box` is being spent by a pending tx). Match on `reason`, not on the message text.

## Install

Requires Node >= 22 (LTS). Node 21+ is the minimum: integers above 2^53 (token amounts) are kept exact by reading
JSON with `JSON.parse` source text, which older Node lacks (the CLI then refuses to run rather than round silently; Debian 13 ships Node 20: use the
NodeSource `node_22.x` repo). The PHP wrapper needs PHP 8.1+ with ext-curl (`Ergo\Node`) and ext-sodium (`blake2b256`, address checks).

```bash
npm install
composer install   # PHPUnit
npm test        # all tests (no network needed):
                #   test.mjs                 CLI: send ERG/tokens, timelock/pinlock contracts, mempool, status (fake node: fake-node.mjs)
                #   vendor/bin/phpunit       PHP: Ergo\Wallet, Node, addresses (php/tests, fake CLI, checks args/env/errors)
                #   example/test-headsortails.mjs  HeadsOrTails via the CLI and via example/HeadsOrTails.php, verified with sigmastate
                #   example/run-examples.mjs       every example/NN-*.php against the fake node
```

## Build a single executable (no Node needed on the server)

Requires [Bun](https://bun.sh) on the build machine. The file bundles the runtime + all libraries (compiler included), like a fat jar.

```bash
npm run build          # dist/ergo-wallet               (current machine, ~74MB)
npm run build:linux    # dist/ergo-wallet-linux-x64 / -linux-arm64 (~93MB, cross-builds from a Mac)
npm run test:bin       # run all tests against the built file
```

Copy the file to the server, `chmod +x`, and use it instead of `node ergo-wallet.mjs`. From PHP:
`new Ergo\Wallet('/opt/ergo/ergo-wallet-linux-x64', ...)`: a path with no extension (or `.exe`) is executed directly.

The Linux builds need glibc (Debian/Ubuntu/RHEL). For Alpine (musl) build with `--target=bun-linux-x64-musl`.

## Environment variables

| Variable | Meaning | Default |
|---|---|---|
| `ERGO_MNEMONIC` | Seed phrase (required for `address`, `send`, `build --sign`) | — |
| `ERGO_PASSPHRASE` | BIP39 passphrase (if any) | empty |
| `ERGO_NETWORK` | `mainnet` or `testnet` | `mainnet` |
| `ERGO_NODE_URL` | Ergo node URL with extra index enabled (`isExplorer=true`, needed for mempool-aware box queries by address). Several, comma-separated = failover: a node that is down, times out (15 s) or answers 5xx is skipped for the next one, in the CLI and in `Ergo\Node` | `https://sv1.erg.vn` (testnet: must be set) |

The mnemonic is passed via env, **not** as a command-line argument, because arguments show up in `ps`.

## Commands

All amounts are in **nanoERG** (1 ERG = 1 000 000 000).

```bash
# New wallet (15 words). --strength 256 for 24 words
node ergo-wallet.mjs new
# {"mnemonic":"...","address":"9f..."}

# Addresses by index (path m/44'/429'/0'/0/i, same as Nautilus)
ERGO_MNEMONIC="..." node ergo-wallet.mjs address --index 0 --count 3
# {"addresses":[{"index":0,"address":"9h..."}, ...]}

# Confirmed balance (+ pending part in the mempool)
node ergo-wallet.mjs balance 9hY16vzHmmfyVBwKeFGHvb2bMFsG94A1u7To1QWtUokACyFVENQ
# {"address":"9h...","nanoErgs":123,"tokens":[{"tokenId":"...","amount":1,"name":"...","decimals":0}],"unconfirmed":{"nanoErgs":0,"tokens":[]}}

# Unspent boxes of an address (wallet or contract), as the mempool sees them: unconfirmed outputs included, boxes spent by pending txs excluded
node ergo-wallet.mjs boxes 9h...
# {"address":"9h...","boxes":[{"boxId":"...","value":1000000,"ergoTree":"...","assets":[...],"additionalRegisters":{...},...}]}

# Tx status: confirmed (with height, confirmations) | pending (in mempool) | not_found (never sent, or dropped from mempool)
node ergo-wallet.mjs status <txId>
# {"txId":"...","status":"confirmed","height":1927237,"confirmations":15}
# confirmations = blocks AFTER the block containing the tx (0 = just included). To know if it is in a block, check status, not confirmations.
# With the tx's inputs, a not_found tx is told apart (e.g. before re-sending a withdraw):
node ergo-wallet.mjs status <txId> --box <inputBoxId> [--box ...]
# {"status":"dropped"}                     every input unspent, nothing spending them: safe to re-send
# {"status":"conflict","spentBy":"..."}    another tx spent an input (spentBy: null while that tx is still pending)
# {"status":"not_found"}                   an input is not visible on the node (yet)

# Send ERG from address index 0. --fee defaults to 1100000 (0.0011 ERG)
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to 9h... --amount 1000000000 [--fee 1100000] [--index 0] [--dry-run]
# {"from":"9h...","to":"9h...","amount":1000000000,"tokens":[],"boxes":[],"fee":1100000,"toBoxId":"...","outputBoxIds":["...","...","..."],"txId":"..."}
# toBoxId is the --to output (use it to track a contract box you just created); null on a sweep (no --to)
```

**Output order** (Fleet SDK 0.12): `[0]` the `--to` output → `[1]` fee → `[2..]` change back to the sender (none if inputs match exactly).
Once signed the order is fixed (boxId is derived from txId + position). Contracts checking `OUTPUTS(0)` rely on `--to` always being `[0]`.
This order comes from Fleet and may change after upgrading Fleet and rebuilding the binary, so to get the contract box use `toBoxId` (found by ergoTree), not `outputBoxIds[0]`.

```bash
# Several --index (addresses of the same mnemonic): boxes of all of them can be spent in one tx, each input signed
# with its own key. Change goes to the first --index. With --all: sweep all those addresses into --to.
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --index 0 --index 1 --to 9h... --amount 1000000000

# Send everything: all boxes of the address (ERG minus fee + all tokens) to --to. Not combinable with --amount/--token/--box/--reg.
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to 9h... --all [--fee 1100000] [--index 0] [--dry-run]
# amount = total ERG moved to --to

# Send tokens: --token <tokenId>:<amount>, repeatable.
# Without --amount the receiving box carries 1000000 nanoERG (the minimum a box must hold).
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to 9h... --token 03faf2...:100 --token 0cd8c9...:5
# {"from":"9h...","to":"9h...","amount":1000000,"tokens":[{"tokenId":"03faf2...","amount":100}],"fee":1100000,"txId":"..."}
```

```bash
# Several outputs in one tx: --out <address>:<nanoERG>, repeatable (plain ERG). No --to needed; an address may repeat.
# E.g. split a wallet into equal boxes (one fee for the whole tx):
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --out 9h...:1050000000 --out 9h...:1050000000 --out 9h...:1050000000
# {"from":"9h...","outs":[{"to":"9h...","amount":1050000000},...],"outBoxIds":["...","...","..."],"toBoxId":null,...}
# With --to, the --to output stays OUTPUTS(0) and the --out outputs follow it. outBoxIds are in --out order.
# Not combinable with --all.
```

### Tokens: mint and burn

```bash
# Mint a new EIP-4 token (raw amount, decimals only tell wallets how to show it) on the --to output, or on your own address.
# Its id is the tx's first input box id. R4 name / R5 description / R6 decimals are set: no --reg, no --box-last.
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --mint 1000000 --name "My token" --decimals 2 --description "..." [--to 9h...]
# {...,"mintedTokenId":"<64 hex>","txId":"..."}

# Burn tokens on purpose: --burn <tokenId>:<amount>, repeatable. No --to needed.
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --burn 03faf2...:100
# {...,"burned":[{"tokenId":"03faf2...","amount":100}]}
```

### Messages

```bash
# Sign a text with the key of --index (Fleet ErgoMessage): proves you control that address, no transaction
ERGO_MNEMONIC="..." node ergo-wallet.mjs sign-message --message "login 2026-12-03 nonce 8f1c" [--index 0]
# {"address":"9h...","message":"...","signature":"<hex>"}

# Verify against a P2PK address (offline, no mnemonic)
node ergo-wallet.mjs verify-message --address 9h... --message "login 2026-12-03 nonce 8f1c" --signature <hex>
# {"address":"9h...","message":"...","valid":true}
```

### Address and box helpers (offline)

```bash
node ergo-wallet.mjs address-info 9h...            # {"address","network","type":"P2PK"|"P2SH"|"P2S","ergoTree","publicKey"|null}
node ergo-wallet.mjs address-info --tree 0008cd... # the same, from an ergoTree
# Smallest value a box may hold (protocol: 360 nanoERG per byte; wallets usually send at least 1000000)
node ergo-wallet.mjs min-value --to 9h... [--token <tokenId>:<amount>] [--reg R4=int:1]
# {"to":"9h...","nanoErgs":28440}
```

## Contracts (ErgoScript)

```bash
# Compile a contract -> ergoTree + P2S address. --const name=<type>:<value>, repeatable.
# Types: bool (true|false), byte, short, int, long, pk (address or 33-byte pubkey hex), bytes (hex), hex (serialized constant)
node ergo-wallet.mjs compile --script "ownerPK && HEIGHT > deadline" \
  --const ownerPK=pk:9h... --const deadline=int:1500000
# {"ergoTree":"1932...","address":"NUtT..."}

# Deposit: send to the contract address like any other send
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to NUtT... --amount 10000000

# Withdraw: --box <boxId> (repeatable) forces that box as an input.
# Without --to: sweep everything back to your own address. With --to + --amount: send it on, change back to you.
# Wallet boxes are added if needed to pay the fee.
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --box <boxId>
# Context variables for the --box inputs (contracts reading getVar[T](n)): --ext <n>=<type>:<value>, repeatable
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --box <boxId> --ext 0=bytes:1234
# Data inputs (read by CONTEXT.dataInputs, not spent; anyone's box, e.g. an oracle): --data-box <boxId>, repeatable
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --box <boxId> --data-box <oracleBoxId>
```

### Registers (R4–R9)

`--reg R4=<type>:<value>` (repeatable, same types as `--const`) sets registers on the `--to` output.
The `--to` output is always `OUTPUTS(0)`. Registers must be contiguous from R4 (R5 requires R4).

Example PinLock contract `sigmaProp(SELF.R4[Coll[Byte]].get == blake2b256(OUTPUTS(0).R4[Coll[Byte]].get))`:

```bash
# Deposit: R4 = blake2b256(pin). The PIN is read as hex: "1234" = 2 bytes 0x12 0x34 (same as the Fleet example)
HASH=$(php -r 'echo bin2hex(sodium_crypto_generichash(hex2bin("1234")));')
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to <PinLock P2S> --amount 3000000 --reg R4=bytes:$HASH

# Withdraw: first output to your wallet, R4 = pin
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --box <boxId> --to <your address> --amount 1900000 --reg R4=bytes:1234
```

PinLock is **not safe** for real money: the hash is public on chain, so a 4-digit PIN is brute-forced instantly;
and once the withdraw tx hits the mempool anyone can see the PIN and front-run it to take the box.

### Multi-party transactions (`build`)

`build` makes a tx whose inputs belong to several parties, e.g. a game where the house and a player each put in a
stake. The spec comes as JSON on stdin (an array builds several txs in one call, returned as `{"txs":[...]}`);
nothing is submitted. Every input is spent, in the given order. With `--sign` the inputs of this wallet's P2PK
addresses (`--index`, default 0) are signed and the others keep an empty proof, for their owner to sign
(Nautilus `sign_tx_inputs`), so the tx is final only once every party signed.

```bash
echo '{
  "inputs": [<box>, <box>],                     # node boxes (as from `boxes`), any owner
  "outputs": [{"address": "<P2S>", "value": "20000000", "registers": {"R4": "hex:0201", "R7": "pk:9h..."}}],
  "fee": 1100000, "changeAddress": "9h...",     # change of the inputs not used by outputs + fee
  "height": 1929000                             # optional, else the node's
}' | ERGO_MNEMONIC="..." node ergo-wallet.mjs build --sign
# {"unsigned":{...EIP-12...},"signedInputs":[0],"otherInputs":[1],"txId":"...","outputBoxIds":[...],"signed":{...}}
```

Outputs keep the given order (`outputBoxIds[0]` = first output), then change and fee. Values in the result stay
strings (EIP-12), and empty maps stay `{}`. Registers take the same `type:value` as `--reg`; outputs may carry
`assets: [{tokenId, amount}]`, and `dataInputs: [box]` adds data inputs. An output may mint a token with
`mint: {amount, name?, decimals?, description?}` (its id = `inputs[0].boxId`; no `registers` on that output),
`burn: [{tokenId, amount}]` destroys tokens, and an input may carry context variables as `extension: {"0": "int:7"}`
(kept when the other party signs). A contract input that reduces to this wallet's key (e.g. `ownerPK && HEIGHT > deadline`
after the deadline) is signed too when marked `"sign": true`; it must hold one of the `--index` keys, and its script must
reduce to that key at this height, else the node rejects the proof. The tx id does not depend on proofs, so `txId` is final before the other party signs.

### HeadsOrTails example (2 players)

Contracts in [ergo-fleet-sdk-example/HeadsOrTails](https://github.com/dungvn3000/ergo-fleet-sdk-example/tree/main/HeadsOrTails).
`P1`, `P2` are the players' addresses, `CHOICE` is the hex of `"HEAD"`/`"TAIL"` (`bin2hex`), `SECRET` is the hex of the secret string.

```bash
# Compile (game script only needs player2Pk; createGame needs all 4 constants)
node ergo-wallet.mjs compile --script "$GAME_SCRIPT" --const player2Pk=pk:$P2
node ergo-wallet.mjs compile --script "$CREATE_SCRIPT" --const player1Pk=pk:$P1 --const player2Pk=pk:$P2 \
  --const partyPrice=long:$PRICE --const gameEnd=int:$GAME_END

# 1. P1 creates the game: R4 = blake2b256(game ergoTree), R5 = blake2b256(SECRET ++ CHOICE)
send --index <P1> --to $CREATE_ADDR --amount $PRICE --reg R4=bytes:$GAME_HASH --reg R5=bytes:$ANSWER_HASH

# 2. P2 joins: spends the createGame box, output 0 is the game box with R4..R8
send --index <P2> --box $CREATE_BOX --to $GAME_ADDR --amount $((2*PRICE)) \
  --reg R4=bytes:$P2_CHOICE --reg R5=bytes:$ANSWER_HASH --reg R6=pk:$P1 --reg R7=long:$PRICE --reg R8=int:$GAME_END

# 3. Winner withdraws (before gameEnd): OUTPUTS(0).R4 = P1's choice, R5 = SECRET
send --index <winner> --box $GAME_BOX --to <winner address> --amount $((2*PRICE - 1100000)) \
  --reg R4=bytes:$CHOICE --reg R5=bytes:$SECRET

# Timeout: P1 gets a refund if nobody joins (dummy R4..R8 needed because the contract still reads them)
send --index <P1> --box $CREATE_BOX --to $P1 --amount $((PRICE - 1100000)) \
  --reg R4=bytes: --reg R5=bytes: --reg R6=pk:$P1 --reg R7=long:0 --reg R8=int:0
# Timeout: P2 takes everything if P1 never reveals the answer
send --index <P2> --box $GAME_BOX --to $P2 --amount $((2*PRICE - 1100000)) --reg R4=bytes: --reg R5=bytes:
```

`example/test-headsortails.mjs` runs all of the branches above through the CLI and verifies every input with the sigmastate interpreter.

PHP version: `example/HeadsOrTails.php` (an example, not part of the library or its autoload) wraps the steps above. The app must store `gameEnd`, P1's secret and choice (keep them private until withdraw),
and the `outputBoxIds[0]` returned by each `send` (createGame box, game box).

```php
require 'example/HeadsOrTails.php';
$game = new HeadsOrTails($wallet, $p1Address, $p2Address, price: 2000000, gameEnd: $height + 30);

$createBox = $game->create($p1Wallet, $secret, HeadsOrTails::HEAD)['outputBoxIds'][0];          // P1
$answer    = HeadsOrTails::answerHash($secret, HeadsOrTails::HEAD);                              // public, stored in R5
$gameBox   = $game->join($p2Wallet, $createBox, $answer, HeadsOrTails::TAIL)['outputBoxIds'][0]; // P2 (wait for createBox to confirm)
$winner    = HeadsOrTails::winner(HeadsOrTails::HEAD, HeadsOrTails::TAIL);                       // 1
$game->withdraw($winner === 1 ? $p1Wallet : $p2Wallet, $winner, $gameBox, HeadsOrTails::HEAD, $secret);
// timeout: $game->refund($p1Wallet, $createBox) / $game->claimTimeout($p2Wallet, $gameBox)
```

Steps can be chained through the mempool, no need to wait for a block. Use `$wallet->status($txId)` to know when a tx is in a block.

**Limitation:** the winner must withdraw **before** `gameEnd`. After `gameEnd` both the timeout branch and the winner branch hold,
so the contract reduces to `player2Pk || winner` (an OR), and Fleet's `Prover` can only sign for a single key. The tx will be rejected.

`send` signs every input with **one** key (`--index`). This works for contracts that, at spend time,
only require that key's signature, e.g. `ownerPK && HEIGHT > deadline` after the deadline.
The CLI does **not** evaluate the script beforehand: signing too early, or contracts needing multisig / `getVar`,
still produce a tx, but the node will reject it.

The contract box's `boxId` is the `toBoxId` returned by the deposit `send`.

Input order: by default `--box` boxes come **first** (many contracts check `INPUTS(0)`).
For contracts reading `INPUTS(INPUTS.size-1)` (like HeadsOrTails) add `--box-last` so that box comes **last**
when the CLI has to add wallet boxes for the fee.

Token amounts are in raw units, not divided by `decimals`: for a token with `decimals: 2`, sending 1.5 tokens is `150`.

`--dry-run` builds and signs the tx without broadcasting it; the result also includes `tx` (the signed tx).

**Mempool:** `send` sees boxes as the mempool does: boxes being spent by pending txs are skipped, unconfirmed outputs are usable
(also via `--box`). Consecutive sends don't need to wait for a block; the next tx uses the previous tx's unconfirmed change.
A `--box` that is being spent by another pending tx fails with `being spent by a pending tx` (reason `box_pending`).
Change goes back to the sending address. Tokens in the inputs are kept in the change.

## Using from PHP

Runnable examples for every feature are in [`example/`](example/README.md) (`node example/run-examples.mjs` plays them all
against a fake node).

Classes (namespace `Ergo\`): `Wallet` (CLI wrapper + offline helpers), `Node` (node reads, plain PHP), `Register`
(register codec), `Network`, and the errors `WalletError` / `NodeError`. With Composer (from GitHub):

```bash
composer config repositories.ergo_php vcs https://github.com/dungvn3000/ergo_php
composer require dungvn3000/ergo_php:dev-main
npm ci --omit=dev --prefix vendor/dungvn3000/ergo_php   # the CLI's Node packages (Composer does not install them)
```

Then pass `vendor/dungvn3000/ergo_php/ergo-wallet.mjs` as the CLI path. Without Composer, `require 'php/autoload.php'`.

**Conventions.** Amounts go in as numeric strings or ints and come out as strings (raw node boxes from `boxes()` stay as
the node sends them). Bad arguments (address, tx id, network other than `'mainnet'`/`'testnet'`...) throw
`InvalidArgumentException`. The CLI's errors throw `WalletError`, the node's `NodeError`; both are `RuntimeException`s with
a `$reason` to branch on where it matters (`WalletError::INSUFFICIENT_INPUTS`, `BOX_PENDING`, `NODE_UNAVAILABLE`;
`NodeError::UNAVAILABLE`, `NO_INDEX`), never the message text. `send()` takes `$to` and `$amount` by position, the rest by name.

```php
use Ergo\Wallet;

$w = new Wallet('/path/to/ergo-wallet.mjs', mnemonic: $mnemonic, network: 'testnet', nodeUrl: 'http://127.0.0.1:9052');
// nodeUrl omitted = ERGO_NODE_URL env, else mainnet uses https://sv1.erg.vn (required on testnet)

// New wallet: a fresh mnemonic. Save $w->mnemonic().
// $w = Wallet::create('/path/to/ergo-wallet.mjs', network: 'testnet'); // 15 words; create($cli, 12|18|21|24) for other lengths
// $w->mnemonic();                            // '15 words ...'

$w->addresses(0, 1);                          // [['index'=>0,'address'=>'3W...']]
$w->balance('3W...');                         // ['nanoErgs'=>..., 'tokens'=>[...]]
Wallet::isValidAddress('9h...');              // true/false, offline check (checksum + mainnet); testnet: isValidAddress($a, 'testnet')
$w->boxes('3W...');                           // [['boxId'=>..., 'value'=>..., 'assets'=>[...], ...], ...] unspent boxes
$w->status($txId);                            // ['status'=>'confirmed'|'pending'|'not_found', 'height'=>..., 'confirmations'=>...]
$w->status($txId, [$inputBoxId]);             // not_found becomes 'dropped' (re-send) or 'conflict' (+ 'spentBy')
$tx = $w->send('3W...', '1000000000');        // ['txId'=>...]
$w->send('3W...', null, tokens: ['03faf2...' => '100']);   // tokens only
$w->send('3W...', '1000000000', dryRun: true);
$w->sendAll('3W...');                         // all ERG (minus fee) + all tokens of address index 0
$w->send('3W...', '1000000000', index: [0, 1]); // spend boxes of index 0 and 1 (same mnemonic), change to index 0
$w->sendAll('3W...', index: [0, 1, 2]);       // sweep several addresses into one
$w->send(null, null, outs: [['3W...', '1050000000'], ['3W...', '1050000000']]); // several outputs in one tx (split a wallet); ['outBoxIds' => [...]]

// Tokens
$t = $w->mint('1000000', 'My token', decimals: 2, description: '...'); // to own address; $t['mintedTokenId']
$w->burn([$tokenId => '100']);

// Messages (prove you control an address)
$sig = $w->signMessage('login nonce 8f1c')['signature'];
$w->verifyMessage('9h...', 'login nonce 8f1c', $sig);   // true/false, no mnemonic needed

// Offline helpers
Wallet::addressInfo('9h...');                // ['type' => 'P2PK', 'ergoTree' => .., 'publicKey' => .., ...] (plain PHP)
Wallet::addressFromTree($ergoTree);          // same, from an ergoTree; testnet: addressInfo($a, 'testnet')
$w->minBoxValue('9h...', [$tokenId => '1']); // '40320' (nanoERG)

// Contracts: context variables on the $boxes inputs, data inputs
$w->send(null, null, inputs: [$boxId], extension: [0 => 'bytes:1234'], dataInputs: [$oracleBoxId]);

// Multi-party tx: only our inputs signed; $objects keeps {} for a dApp connector (see `build` above)
$r = $w->build(['inputs' => [$myBox, $theirBox], 'outputs' => [['address' => $p2s, 'value' => '20000000']], 'changeAddress' => $them], sign: true, objects: true);
$r->signed;                                   // send to the other party (Nautilus sign_tx_inputs on $r->otherInputs)

// Time-lock contract
$c = $w->compile('ownerPK && HEIGHT > deadline', ['ownerPK' => 'pk:3W...', 'deadline' => 'int:1500000']);
$dep = $w->send($c['address'], '10000000');   // deposit
$boxId = $dep['toBoxId'];                     // the box in the contract, store it for withdraw
$w->send(null, null, inputs: [$boxId]);       // withdraw to your wallet (once HEIGHT > deadline)

// PinLock contract
$hash = Wallet::blake2b256(hex2bin($pin));
$boxId = $w->send($pinLockAddress, '3000000', registers: ['R4' => "bytes:$hash"])['toBoxId'];  // deposit
$w->send($myAddress, '1900000', inputs: [$boxId], registers: ['R4' => "bytes:$pin"]);           // withdraw
```

### Reading the node from PHP (`Ergo\Node`)

Reads need no CLI process: `Node` (ext-curl) talks to the node directly and keeps the connection alive, about
3–5× faster than spawning the CLI. `Wallet::boxes()`, `balance()` and `status()` use it, with the same results as
the CLI commands; `$w->node()` gives the client on the wallet's node URL(s) and network.

```php
use Ergo\Node;

$n = new Node();                                       // ERGO_NODE_URL env, else https://sv1.erg.vn (mainnet)
$n = new Node('https://sv1.erg.vn,https://node2.example', 'mainnet');    // or an array; failover in that order
$n->height();                                          // full height of the node
$n->boxes('9h...');                                    // all unspent boxes (mempool-aware), paged by 500
$n->boxes('9h...', limit: 50, newestFirst: true);      // newest 50 only (one request): for untrusted addresses
$n->balance('9h...');                                  // as the CLI's balance
$n->status($txId);                                     // as the CLI's status
$n->get('/blockchain/box/byId/' . $boxId);             // any node GET; null on 404
$n->post('/blockchain/balance', '9h...');              // any node POST, body JSON-encoded
```

Errors are `NodeError`: reason `NodeError::UNAVAILABLE` when every node failed, `NO_INDEX` for a node without the extra
index, null for a request the node refuses (`node 400: ...`, not retried elsewhere). `status()` results are the
constants `Node::CONFIRMED`, `PENDING`, `NOT_FOUND`, `DROPPED`, `CONFLICT`. JSON is decoded with `JSON_BIGINT_AS_STRING`.

### Register values in PHP (`Ergo\Register`)

Serialized register constants without the CLI: build values for `send()`/`build()` (`'hex:' . ...`) and read the
registers of node boxes. Same bytes as Fleet / sigmastate.

```php
use Ergo\Register;

Register::byte(1);                 // '0201'
Register::int(-1);                 // '0401'   (also short(), long(), bool())
Register::bytes(bin2hex('hi'));    // '0e026869'  Coll[Byte] from hex
Register::sigmaProp('9h...');      // '08cd02...' P2PK address (or 33-byte pubkey hex); testnet: sigmaProp($a, 'testnet')
Register::groupElement($pkHex);    // '0702...'
$w->send($p2s, '1000000', registers: ['R4' => 'byte:1']); // or 'hex:' . Register::byte(1)

Register::decode($box['additionalRegisters']['R4']);  // ['type' => 'Byte', 'value' => 1]
// Coll[Byte] -> hex, GroupElement / SigmaProp -> pubkey hex; takes hex or the node's {serializedValue, ...}
// throws InvalidArgumentException on bad hex, other types (tuples, nested collections...) or trailing bytes
Wallet::publicKey('9h...');        // 33-byte pubkey hex of a P2PK address, null otherwise (offline)
```

Unit conversion (string math, no floats, so no rounding errors):

```php
Wallet::toNano('1.5');          // '1500000000'
Wallet::fromNano('1100000');    // '0.0011'
Wallet::toNano('1.5', 2);       // '150'  (token with decimals = 2)
Wallet::fromNano($b['nanoErgs']);
Wallet::blake2b256('abc');      // hex, = blake2b256() in ErgoScript; for hex input pass hex2bin($hex)

$w->send($to, Wallet::toNano('0.5'));
```

Passing more decimals than allowed (e.g. `'0.0000000001'` ERG) throws `InvalidArgumentException` instead of rounding.

### Upgrading from 1.x

Breaking changes in 2.0: the classes are in the `Ergo\` namespace (`ErgoWallet` → `Ergo\Wallet`, `ErgoNode` → `Ergo\Node`,
`ErgoRegister` → `Ergo\Register`, `ErgoWalletError` → `Ergo\WalletError`); without Composer `require 'php/autoload.php'`
(the `php/Ergo*.php` files are gone). Renamed: `Wallet` constructor `script:` → `cli:`, `node:` → `nodeBin:`; `send()`
`boxes:` → `inputs:`, `regs:` → `registers:`, `boxLast:` → `inputsLast:`, `ext:` → `extension:`, `dataBoxes:` →
`dataInputs:`; `newWallet()` → `Wallet::create()`. Changed: `addressInfo()` / `addressFromTree()` are static (plain PHP);
amounts out of `balance()` and `send()` are strings; bad arguments to `Node` throw `InvalidArgumentException` (was
`RuntimeException`) and node failures `NodeError`; a network other than `'mainnet'`/`'testnet'` is refused.
HeadsOrTails moved to `example/`.

## Current limitations

- `send` only spends boxes of one mnemonic (one or more `--index`); for inputs of other parties use `build --sign`.
- Single-key signing: contracts that reduce to OR/AND of several keys (multisig, HeadsOrTails after `gameEnd`) can't be signed yet.
- `status` without the tx's inputs cannot tell "never sent" from "dropped": pass them (`--box` / `$inputs`).

## License

[MIT](LICENSE).
