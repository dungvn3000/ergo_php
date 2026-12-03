# ergo_php examples

Each file shows one part of the library, in plain PHP with comments. `bootstrap.php` sets up the wallet from the env.

| File | What |
|---|---|
| `01-wallet.php` | New wallet, addresses by index, offline address checks (`isValidAddress`, `addressInfo`, `addressFromTree`), ERG ↔ nanoERG, `blake2b256` |
| `02-send.php` | Balance, send ERG, several outputs in one tx, send a token, tx status, dry run |
| `03-timelock.php` | Compile a contract with named constants, deposit, withdraw a contract box (`inputs:`) |
| `04-pinlock.php` | Registers: lock with `R4 = blake2b256(pin)`, read and decode R4 (`Register`), spend by revealing the pin |
| `05-tokens.php` | Mint an EIP-4 token, burn part of it |
| `06-multiparty.php` | Two parties pay into one tx, each signs only its own inputs (`build(sign: true)`), merge the proofs, submit |
| `07-messages.php` | Sign a login challenge, verify it against the address |
| `08-node.php` | `Node`: height, newest boxes, tx status constants, any API call, `InvalidArgumentException` / `NodeError` |
| `09-context.php` | Contracts reading a context variable (`getVar`, `extension:`) and a data input (`dataInputs:`) |
| `HeadsOrTails.php` | A 2-player coin flip game on top of `Ergo\Wallet` (see the main README); `test-headsortails.*` play every branch |

## Run them all, safely

```bash
npm install && composer install
node example/run-examples.mjs            # VERBOSE=1 prints each example's output
```

This starts the fake node (`fake-node.mjs`): no network, no real ERG, a fresh wallet with 10 ERG and a token, and every
submitted transaction is verified with the sigmastate interpreter, as a real node would. `npm test` runs it too.

## Run one against a real node

```bash
ERGO_MNEMONIC="15 words ..." ERGO_NETWORK=testnet ERGO_NODE_URL=http://127.0.0.1:9052 php example/02-send.php
```

`ERGO_NETWORK` defaults to `mainnet` and `ERGO_NODE_URL` to `https://sv1.erg.vn`: **on mainnet the examples that
send move real ERG** (small amounts, mostly back to your own addresses #1 and #2, but fees are paid and `05-tokens.php`
creates a token for good). `01-wallet.php` only needs the CLI, `07-messages.php` and `08-node.php` send nothing.
Some examples build on the previous ones: `06-multiparty.php` needs a box on address #1 (`02-send.php` makes some).
