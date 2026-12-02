#!/usr/bin/env node
// Ergo wallet CLI for wrapping from PHP. Every command prints one JSON object to stdout.
// Errors: {"error": "..."} on stdout, exit code 1. Secrets come from env, never argv (argv shows in `ps`).
import { parseArgs } from "node:util";
import { ErgoHDKey, Prover, generateMnemonic, validateMnemonic } from "@fleet-sdk/wallet";
import { TransactionBuilder, OutputBuilder, InsufficientInputs, ErgoAddress, Network, RECOMMENDED_MIN_FEE_VALUE, SAFE_MIN_BOX_VALUE } from "@fleet-sdk/core";
import { SInt, SLong, SSigmaProp, SGroupElement, SColl, SByte } from "@fleet-sdk/serializer";

const env = process.env;
const testnet = env.ERGO_NETWORK === "testnet";
// Ergo node(s) with extra index (isExplorer=true): gives mempool-aware box queries. Comma-separated = failover. Testnet has no default.
const NODES = (env.ERGO_NODE_URL ?? (testnet ? "" : "https://sv1.erg.vn")).split(",").map((u) => u.trim().replace(/\/$/, "")).filter(Boolean);
const network = testnet ? Network.Testnet : Network.Mainnet;

// bigints and Fleet's string "value"/"amount" -> raw JSON numbers (node API wants int64 numbers; JS numbers would lose precision)
const toJson = (o) =>
  JSON.stringify(o, (_, v) => (typeof v === "bigint" ? `__BIG__${v}` : v))
    .replace(/"__BIG__(\d+)"/g, "$1")
    .replace(/"(value|amount)":"(\d+)"/g, '"$1":$2');
const out = (o) => process.stdout.write(toJson(o) + "\n");

// Node JSON has int64 values as plain numbers: keep unsafe integers as their source text (token amounts exceed 2^53)
const parseJson = (text) => JSON.parse(text, (_, v, ctx) => (typeof v === "number" && !Number.isSafeInteger(v) && ctx?.source ? ctx.source : v));
// parseJson needs JSON.parse source text (Node 21+, Bun): without it integers above 2^53 would be rounded silently
if (JSON.parse("1", (_, v, ctx) => ctx?.source) !== "1") {
  out({ error: `Node ${process.version} lacks JSON.parse source text: Node 22+ is required (token amounts above 2^53 would be rounded)` });
  process.exit(1);
}

async function api(path, { body, ...init } = {}) {
  if (!NODES.length) throw new Error("ERGO_NODE_URL env is required on testnet");
  const errors = [];
  for (const node of NODES) {
    let res;
    try {
      res = await fetch(node + path, { ...init, ...(body !== undefined && { method: "POST", body }), headers: { "content-type": "application/json" }, signal: AbortSignal.timeout(15000) });
    } catch (e) { errors.push(`${node}: ${e.cause?.code ?? e.message}`); continue; } // down or timed out: next node
    const text = await res.text();
    if (res.status >= 500) { errors.push(`${node}: HTTP ${res.status}`); continue; } // failing node: next one; a 4xx is the request's fault
    if (!res.ok) throw Object.assign(new Error(`node ${res.status}: ${text}`), { status: res.status });
    return parseJson(text);
  }
  throw new Error(`no Ergo node answered: ${errors.join("; ")}`);
}
const notFound = (e) => (e.status === 404 ? null : Promise.reject(e));

// Unspent boxes of an address as the mempool sees them: unconfirmed outputs included, inputs of pending txs excluded.
async function unspentBoxes(address) {
  const boxes = [];
  for (let offset = 0, page; offset === 0 || page.length === 500; offset += 500) {
    page = await api(`/blockchain/box/unspent/byAddress?offset=${offset}&limit=500&sortDirection=asc&includeUnconfirmed=true&excludeMempoolSpent=true`, { body: JSON.stringify(address) });
    boxes.push(...page);
  }
  return boxes;
}

// A box picked with --box: may still be in the mempool, must not be spent (on chain or by a pending tx).
async function pickBox(id) {
  const box = await api(`/utxo/withPool/byId/${id}`).catch(notFound);
  if (!box) throw new Error(`box not found or already spent: ${id}`);
  const pending = await api(`/transactions/unconfirmed/inputs/byBoxId/${id}`).catch(notFound);
  // the node answers with the input (box + spendingProof), not the tx: it carries no id of the spending tx
  if (pending) throw Object.assign(new Error(`box is being spent by a pending tx: ${id}`), { reason: "box_pending" });
  return box;
}

function rootKey() {
  const mnemonic = env.ERGO_MNEMONIC?.trim();
  if (!mnemonic) throw new Error("ERGO_MNEMONIC env is required");
  if (!validateMnemonic(mnemonic)) throw new Error("invalid mnemonic");
  return ErgoHDKey.fromMnemonicSync(mnemonic, { passphrase: env.ERGO_PASSPHRASE ?? "" }); // m/44'/429'/0'/0
}

const addr = (key) => key.address.encode(network);

function checkAddress(a) {
  let ok = false;
  try { ok = ErgoAddress.validate(a); } catch {} // Fleet throws on non-base58 letters instead of returning false
  if (!ok) throw new Error(`invalid address: ${a}`);
  if (ErgoAddress.getNetworkType(a) !== network) throw new Error(`address is not ${testnet ? "testnet" : "mainnet"}: ${a}`);
  return a;
}

// "tokenId:amount" -> { tokenId, amount }
const parseToken = (t) => {
  const m = /^([0-9a-fA-F]{64}):(\d+)$/.exec(t);
  if (!m || BigInt(m[2]) === 0n) throw new Error(`--token must be <64-hex tokenId>:<amount > 0>, got: ${t}`);
  return { tokenId: m[1].toLowerCase(), amount: BigInt(m[2]) };
};

const fail = (msg) => { throw new Error(msg); };
const isHex = (v, bytes) => /^([0-9a-fA-F]{2})+$/.test(v) && (!bytes || v.length === bytes * 2);

// "name=type:value" -> [name, constant], for compile's named constants and --reg
function parseConst(c) {
  const m = /^(\w+)=(int|long|pk|bytes|hex):(.*)$/.exec(c);
  const fail = () => { throw new Error(`expected name=<int|long|pk|bytes|hex>:value, got: ${c}`); };
  if (!m) fail();
  const [, name, type, v] = m;
  if (type === "int") return /^-?\d+$/.test(v) && (Number(v) | 0) === Number(v) ? [name, SInt(Number(v))] : fail();
  if (type === "long") return /^-?\d+$/.test(v) && BigInt.asIntN(64, BigInt(v)) === BigInt(v) ? [name, SLong(BigInt(v))] : fail(); // int64 only
  if (type === "pk") {
    // address or 33-byte compressed pubkey hex (02/03 prefix); anything else is read as an address and refused if it is not one
    const pk = /^0[23][0-9a-fA-F]{64}$/.test(v) ? v : ErgoAddress.decode(checkAddress(v)).getPublicKeys()[0];
    if (!pk) throw new Error(`no public key in address: ${v}`);
    return [name, SSigmaProp(SGroupElement(pk))];
  }
  if (!isHex(v) && !(type === "bytes" && v === "")) fail(); // "bytes:" = empty Coll[Byte]
  // SColl(SByte, "") returns a type, not a constant: pass empty bytes explicitly
  return [name, type === "bytes" ? SColl(SByte, v ? v : new Uint8Array()) : v]; // hex = already-serialized constant
}

const nano = (s, name) => {
  if (!/^\d+$/.test(s ?? "")) throw new Error(`--${name} must be an integer nanoERG amount`);
  return BigInt(s);
};

// Node box -> Fleet box (registers as plain hex)
const toBox = (b) => ({
  boxId: b.boxId,
  transactionId: b.transactionId,
  index: b.index,
  value: String(b.value),
  ergoTree: b.ergoTree,
  creationHeight: b.creationHeight,
  assets: b.assets.map((t) => ({ tokenId: t.tokenId, amount: String(t.amount) })),
  additionalRegisters: Object.fromEntries(Object.entries(b.additionalRegisters ?? {}).map(([k, r]) => [k, r.serializedValue ?? r])),
});

const commands = {
  new(o) {
    const strength = Number(o.strength ?? 160); // 160 = 15 words, Ergo default
    if (![128, 160, 192, 224, 256].includes(strength)) throw new Error(`--strength must be 128, 160, 192, 224 or 256 (12/15/18/21/24 words), got: ${o.strength}`);
    const mnemonic = generateMnemonic(strength);
    const key = ErgoHDKey.fromMnemonicSync(mnemonic, { passphrase: env.ERGO_PASSPHRASE ?? "" });
    return { mnemonic, address: addr(key.deriveChild(0)) };
  },

  address(o) {
    const root = rootKey();
    if (o.index?.length > 1) throw new Error("address takes one --index (use --count)");
    const int = (v, name, max) => (/^\d+$/.test(v) && Number(v) <= max ? Number(v) : fail(`--${name} must be an integer 0..${max}, got: ${v}`));
    const from = int(o.index?.[0] ?? "0", "index", 2 ** 31 - 1), count = int(o.count ?? "1", "count", 1000); // non-hardened BIP32 index
    if (count < 1) throw new Error("--count must be at least 1");
    return { addresses: Array.from({ length: count }, (_, i) => ({ index: from + i, address: addr(root.deriveChild(from + i)) })) };
  },

  async balance(o, [a]) {
    checkAddress(a ?? "");
    const { confirmed: c, unconfirmed: u } = await api(`/blockchain/balance`, { body: JSON.stringify(a) });
    const tokens = (ts) => ts.map((t) => ({ tokenId: t.tokenId, amount: BigInt(t.amount), name: t.name, decimals: t.decimals }));
    return { address: a, nanoErgs: BigInt(c.nanoErgs), tokens: tokens(c.tokens), unconfirmed: { nanoErgs: BigInt(u.nanoErgs), tokens: tokens(u.tokens) } };
  },

  // unspent boxes as the mempool sees them (unconfirmed outputs in, boxes spent by pending txs out); works for contract addresses too
  async boxes(o, [a]) {
    checkAddress(a ?? "");
    return { address: a, boxes: await unspentBoxes(a) };
  },

  // confirmed (in a block) | pending (in mempool) | not_found (never sent, or dropped from mempool).
  // With --box <input id> (the tx's inputs, repeatable) a not_found tx is told apart: dropped (every input unspent, nothing
  // spending them: safe to re-send) | conflict (another tx spent or is spending an input; spentBy once in a block).
  async status(o, [id]) {
    if (!isHex(id ?? "", 32)) throw new Error(`invalid tx id: ${id}`);
    const inputs = (o.box ?? []).map((b) => (isHex(b, 32) ? b.toLowerCase() : fail(`invalid --box id: ${b}`)));
    const tx = await api(`/blockchain/transaction/byId/${id}`).catch(notFound);
    if (tx) return { txId: id, status: "confirmed", height: tx.inclusionHeight, confirmations: tx.numConfirmations };
    const pending = await api(`/transactions/unconfirmed/byTransactionId/${id}`).catch(notFound);
    if (pending) return { txId: id, status: "pending" };
    let unseen = false; // an input the node does not show (yet): no conflict found, but not provably dropped either
    for (const box of inputs) {
      if (await api(`/utxo/withPool/byId/${box}`).catch(notFound)) {
        // our tx is in no mempool, so a pending spender is someone else's tx
        if (await api(`/transactions/unconfirmed/inputs/byBoxId/${box}`).catch(notFound)) return { txId: id, status: "conflict", spentBy: null };
        continue;
      }
      const spentBy = (await api(`/blockchain/box/byId/${box}`).catch(notFound))?.spentTransactionId ?? null;
      if (spentBy === id) return commands.status({}, [id]); // our tx got into a block meanwhile
      if (spentBy) return { txId: id, status: "conflict", spentBy };
      unseen = true;
    }
    return { txId: id, status: inputs.length && !unseen ? "dropped" : "not_found" };
  },

  async compile(o) {
    if (!o.script) throw new Error("--script is required");
    const { compile } = await import("@fleet-sdk/compiler"); // ~14MB sigmastate-js, load only when needed
    const map = Object.fromEntries((o.const ?? []).map(parseConst));
    const tree = compile(o.script, { map, network: testnet ? "testnet" : "mainnet" });
    return { ergoTree: tree.toHex(), address: tree.encode(network) };
  },

  async send(o) {
    const boxIds = (o.box ?? []).map((id) => (isHex(id, 32) ? id.toLowerCase() : fail(`invalid --box id: ${id}`)));
    // --all: every own box goes in, everything minus fee (all ERG + all tokens) goes to --to as change
    const all = !!o.all;
    if (all && (o.to === undefined || o.amount !== undefined || o.token || o.box || o.reg)) throw new Error("--all needs --to and takes no --amount/--token/--box/--reg");
    // --out <address>:<nanoERG>, repeatable: extra plain-ERG outputs after the --to one (e.g. split a wallet into equal boxes)
    const outs = (o.out ?? []).map((v) => {
      const i = v.lastIndexOf(":");
      if (i < 1) fail(`--out must be <address>:<nanoERG>, got: ${v}`);
      return { to: checkAddress(v.slice(0, i)), amount: nano(v.slice(i + 1), "out amount") };
    });
    if (all && outs.length) throw new Error("--all takes no --out");
    // --box without --to: sweep those boxes to own address (e.g. withdraw from a contract); --out alone needs no --to
    const to = o.to === undefined && (boxIds.length || outs.length) ? undefined : checkAddress(o.to ?? "");
    const tokens = (o.token ?? []).map(parseToken);
    // token-only send: box still must carry min ERG
    const regs = (o.reg ?? []).map((c) => (/^R[4-9]=/.test(c) ? parseConst(c) : fail(`--reg must be R4..R9=<type>:<value>, got: ${c}`)));
    if (regs.length && !to) throw new Error("--reg needs --to (registers go on the --to output)");
    const amount = !to || all ? undefined : o.amount === undefined && tokens.length ? SAFE_MIN_BOX_VALUE : nano(o.amount, "amount");
    const fee = o.fee ? nano(o.fee, "fee") : RECOMMENDED_MIN_FEE_VALUE;
    // --index repeatable: boxes of all those addresses (same mnemonic) can be spent; change goes to the first
    const indexes = [...new Set(o.index ?? ["0"])].map((i) => (/^\d+$/.test(i) ? Number(i) : fail(`invalid --index: ${i}`)));
    const root = rootKey();
    const keys = indexes.map((i) => root.deriveChild(i));
    const from = addr(keys[0]);

    const [info, picked, ...owned] = await Promise.all([api(`/info`), Promise.all(boxIds.map(pickBox)), ...keys.map((k) => unspentBoxes(addr(k)))]);
    // own boxes cover the rest (fee, shortfall)
    const inputs = [...picked, ...owned.flat().filter((b) => !boxIds.includes(b.boxId))].map(toBox);
    if (!inputs.length) throw new Error(`no unspent boxes for ${keys.map(addr).join(", ")}`);

    // Prover picks, per input, the key whose pubkey is in its ergoTree: works for P2PK and contracts that reduce to this key's signature (e.g. `pk && HEIGHT > deadline` after the deadline); node rejects otherwise.
    const builder = new TransactionBuilder(info.fullHeight).from(inputs, { ensureInclusion: all }).sendChangeTo(all ? to : from).payFee(fee);
    // --to output is always OUTPUTS(0): contracts like PinLock check OUTPUTS(0).R4
    if (to && !all) builder.to(new OutputBuilder(amount, to).addTokens(tokens).setAdditionalRegisters(Object.fromEntries(regs)));
    for (const x of outs) builder.to(new OutputBuilder(x.amount, x.to));
    if (boxIds.length) builder.configureSelector((s) => s.ensureInclusion(boxIds));
    const unsigned = builder.build().toEIP12Object();
    // picked boxes come first (contracts often check INPUTS(0)); --box-last puts them last for contracts reading INPUTS(INPUTS.size-1)
    if (o["box-last"]) unsigned.inputs.sort((a, b) => boxIds.includes(a.boxId) - boxIds.includes(b.boxId));
    const signed = new Prover().signTransaction(unsigned, keys);

    // toBoxId = the --to output, found by its ergoTree rather than trusting Fleet's output order (first match: change to the same address comes later); null on a sweep
    const toTree = to && ErgoAddress.fromBase58(to).ergoTree;
    const toBoxId = to ? signed.outputs.find((b) => b.ergoTree === toTree).boxId : null;
    const sent = all ? signed.outputs.filter((b) => b.ergoTree === toTree).reduce((s, b) => s + BigInt(b.value), 0n) : amount;
    // outBoxIds: the --out outputs in --out order, matched by ergoTree + value (several may go to the same address), not by position
    const used = new Set([toBoxId]);
    const outBoxIds = outs.map((x) => {
      const tree = ErgoAddress.fromBase58(x.to).ergoTree;
      const b = signed.outputs.find((b) => !used.has(b.boxId) && b.ergoTree === tree && BigInt(b.value) === x.amount);
      used.add(b.boxId);
      return b.boxId;
    });
    const result = { from, to: to ?? from, amount: sent, tokens, boxes: boxIds, outs, fee, toBoxId, outBoxIds, outputBoxIds: signed.outputs.map((b) => b.boxId) };
    if (o["dry-run"]) return { ...result, txId: signed.id, tx: signed };
    const res = await api(`/transactions`, { body: toJson(signed) }); // node answers with the tx id as a JSON string
    return { ...result, txId: typeof res === "string" ? res : signed.id };
  },

  // Multi-party tx from a JSON spec on stdin (one object, or an array to build several in one call), never submitted:
  // {height?, inputs: [box], dataInputs?: [box], outputs: [{address, value, registers?: {R4: "type:value"}, assets?: [{tokenId, amount}]}], fee?, changeAddress}
  // Every input is spent, in the given order. --sign signs the inputs locked by this wallet's P2PK addresses (--index)
  // and leaves the others with an empty proof, for their owner to sign (e.g. Nautilus sign_tx_inputs).
  async build(o) {
    let text = "";
    for await (const chunk of process.stdin) text += chunk;
    // parseJson: a PHP int above 2^53 (token amounts) arrives as a JSON number, plain JSON.parse would round it
    const parsed = text.trim() ? parseJson(text) : fail("build needs a JSON tx spec on stdin");
    const specs = [parsed].flat();
    const keys = o.sign ? [...new Set(o.index ?? ["0"])].map((i) => (/^\d+$/.test(i) ? rootKey().deriveChild(Number(i)) : fail(`invalid --index: ${i}`))) : [];
    const mine = new Set(keys.map((k) => k.address.ergoTree));
    const height = specs.some((s) => s.height === undefined) ? (await api(`/info`)).fullHeight : undefined;
    const box = (b) => toBox({ ...b, assets: b.assets ?? [] });
    const txs = specs.map((s) => {
      if (!s.inputs?.length) throw new Error("spec needs inputs");
      if (!s.outputs?.length) throw new Error("spec needs outputs");
      const inputs = s.inputs.map(box);
      const outputs = s.outputs.map((x) => {
        const regs = Object.entries(x.registers ?? {}).map(([r, v]) => (/^R[4-9]$/.test(r) ? parseConst(`${r}=${v}`) : fail(`bad register name: ${r}`)));
        return new OutputBuilder(nano(String(x.value), "value"), checkAddress(x.address ?? ""))
          .addTokens((x.assets ?? []).map((t) => parseToken(`${t.tokenId}:${t.amount}`)))
          .setAdditionalRegisters(Object.fromEntries(regs));
      });
      const unsigned = new TransactionBuilder(s.height ?? height)
        .from(inputs, { ensureInclusion: true })
        .withDataFrom((s.dataInputs ?? []).map(box))
        .to(outputs)
        .sendChangeTo(checkAddress(s.changeAddress ?? ""))
        .payFee(s.fee === undefined ? RECOMMENDED_MIN_FEE_VALUE : nano(String(s.fee), "fee"))
        .build()
        .toEIP12Object();
      // contracts may check INPUTS(i): the order the caller gave must hold
      if (unsigned.inputs.map((i) => i.boxId).join() !== inputs.map((i) => i.boxId).join()) throw new Error("input order changed while building");
      const signedInputs = unsigned.inputs.flatMap((i, n) => (mine.has(i.ergoTree) ? [n] : []));
      const res = { unsigned, signedInputs, otherInputs: unsigned.inputs.flatMap((_, n) => (signedInputs.includes(n) ? [] : [n])) };
      if (!o.sign) return res;
      if (!signedInputs.length) throw new Error("no input belongs to this wallet");
      // Prover signs every input with these keys; only the proofs of our own inputs are valid, the others are blanked
      const signed = new Prover().signTransaction(unsigned, keys);
      signed.inputs = signed.inputs.map((inp, n) => (signedInputs.includes(n) ? inp : { ...inp, spendingProof: { proofBytes: "", extension: {} } }));
      return { ...res, txId: signed.id, outputBoxIds: signed.outputs.map((b) => b.boxId), signed };
    });
    // EIP-12 objects keep value/amount as strings (what dApp connectors expect), unlike the node-bound txs of `send`
    process.stdout.write(JSON.stringify(Array.isArray(parsed) ? { txs } : txs[0], (_, v) => (typeof v === "bigint" ? String(v) : v)) + "\n");
    return null;
  },
};

try {
  const { values, positionals } = parseArgs({
    allowPositionals: true,
    options: { index: { type: "string", multiple: true }, count: { type: "string" }, to: { type: "string" }, amount: { type: "string" }, out: { type: "string", multiple: true }, token: { type: "string", multiple: true }, box: { type: "string", multiple: true }, reg: { type: "string", multiple: true }, script: { type: "string" }, const: { type: "string", multiple: true }, fee: { type: "string" }, strength: { type: "string" }, "dry-run": { type: "boolean" }, "box-last": { type: "boolean" }, all: { type: "boolean" }, sign: { type: "boolean" } },
  });
  const [cmd, ...rest] = positionals;
  if (!commands[cmd]) throw new Error(`usage: ergo-wallet <new|address|balance|boxes|status|compile|send|build> [options]`);
  const result = await commands[cmd](values, rest);
  if (result !== null) out(result); // build writes its own output
} catch (e) {
  // reason: a stable code for callers to branch on (the message text may change)
  const reason = e instanceof InsufficientInputs ? "insufficient_inputs" : e.reason;
  out(reason ? { error: e.message, reason } : { error: e.message });
  process.exit(1);
}
