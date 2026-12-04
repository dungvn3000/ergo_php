// CLI self-check against fake-node.mjs (node API + mempool + sigmastate verification). Run: node test.mjs
import assert from "node:assert";
import { execFile } from "node:child_process";
import { createServer } from "node:http";
import { ErgoHDKey, generateMnemonic } from "@fleet-sdk/wallet";
import { compile } from "@fleet-sdk/compiler";
import { SInt, SLong, SShort, SByte, SBool, SColl, SSigmaProp, SGroupElement } from "@fleet-sdk/serializer";
import { blake2b256, hex } from "@fleet-sdk/crypto";
import { startFakeNode } from "./fake-node.mjs";
// ERGO_CLI=dist/ergo-wallet runs the tests against the compiled single-file binary
const [BIN, ...PRE] = process.env.ERGO_CLI ? [process.env.ERGO_CLI] : ["node", "ergo-wallet.mjs"];

const mnemonic = generateMnemonic(160);
const root = ErgoHDKey.fromMnemonicSync(mnemonic, { passphrase: "" });
const key = root.deriveChild(0);
const me = key.address.encode();
const to = "9hY16vzHmmfyVBwKeFGHvb2bMFsG94A1u7To1QWtUokACyFVENQ";
const TOKEN = "c".repeat(64);

const node = await startFakeNode();
const wallet = node.fund(key.address.ergoTree, 10_000_000_000, [{ tokenId: TOKEN, amount: 500 }]);
// time-lock contract box, same as ergo-fleet-sdk-example/TimeLockContract (deadline already passed)
const lockTree = compile("ownerPK && HEIGHT > deadline", { map: { ownerPK: SSigmaProp(SGroupElement(key.publicKey)), deadline: SInt(1400000) } }).toHex();
const lockBox = node.fund(lockTree, 10_000_000);
const spentBox = node.fund(lockTree, 10_000_000);
node.spend(spentBox.boxId);
// pin-lock contract box, same as ergo-fleet-sdk-example/PinLockContract (pin "1234" = bytes 0x1234)
const PIN = "1234", PIN_HASH = hex.encode(blake2b256(hex.decode(PIN)));
const pinTree = compile("sigmaProp(SELF.R4[Coll[Byte]].get == blake2b256(OUTPUTS(0).R4[Coll[Byte]].get))").toHex();
const pinBox = node.addBox({ transactionId: "a".repeat(64), index: 0, value: 3_000_000, ergoTree: pinTree, creationHeight: 1300000, additionalRegisters: { R4: `0e20${PIN_HASH}` } });

const env = { ...process.env, ERGO_MNEMONIC: mnemonic, ERGO_NODE_URL: node.url };
const cli = (...args) => new Promise((ok) => execFile(BIN, [...PRE, ...args], { env }, (err, out) => ok({ code: err?.code ?? 0, out, r: JSON.parse(out) })));
const dry = (...args) => cli("send", "--dry-run", ...args);
const sum = (tx, f) => tx.outputs.reduce((s, o) => s + f(o), 0n);
const tokenSum = (o) => o.assets.filter((a) => a.tokenId === TOKEN).reduce((s, a) => s + BigInt(a.amount), 0n);
const valid = (tx) => node.verify(tx).every(Boolean);
function checkTx({ tx }) {
  assert.ok(valid(tx), "every input must verify");
  assert.equal(sum(tx, (o) => BigInt(o.value)), 10_000_000_000n, "ERG must balance");
  assert.equal(sum(tx, tokenSum), 500n, "tokens must balance (not burned)");
}

// ---- ERG / tokens
let { out, r } = await dry("--to", to, "--amount", "1000000000");
checkTx(r);
assert.equal(r.tx.outputs[0].value, 1000000000);
assert.match(out, /"value":\d+/, "values must be JSON numbers");
assert.equal(r.outputBoxIds[0], r.tx.outputs[0].boxId);
assert.equal(r.toBoxId, r.tx.outputs[0].boxId, "toBoxId is the --to output");

({ r } = await dry("--to", to, "--token", `${TOKEN}:120`)); // token only: recipient gets 120 tokens + min box value
checkTx(r);
assert.equal(r.tx.outputs[0].value, 1000000);
assert.equal(tokenSum(r.tx.outputs[0]), 120n);

// --all: every own box in, everything but the fee (ERG + all tokens) to --to
({ r } = await dry("--to", to, "--all"));
checkTx(r);
assert.deepEqual(r.tx.inputs.map((i) => i.boxId), [wallet.boxId], "all own boxes are inputs");
const toTree = r.tx.outputs.find((o) => o.boxId === r.toBoxId).ergoTree;
assert.equal(r.tx.outputs.filter((o) => o.ergoTree !== toTree).length, 1, "only --to boxes + one fee box (no change to me)");
assert.equal(r.amount, 10_000_000_000 - 1_100_000);
assert.equal(tokenSum(r.tx.outputs.find((o) => o.boxId === r.toBoxId)), 500n);
assert.match((await dry("--all")).r.error, /--all needs --to/);
assert.match((await dry("--to", to, "--all", "--amount", "1")).r.error, /--all needs --to/);

// --out <address>:<nanoERG>, repeatable: extra plain-ERG outputs, e.g. split the wallet into equal boxes (no --to needed)
({ r } = await dry("--out", `${me}:1000000000`, "--out", `${me}:1000000000`, "--out", `${to}:2000000`));
checkTx(r);
const outBox = (id) => r.tx.outputs.find((o) => o.boxId === id);
assert.equal(r.outBoxIds.length, 3);
assert.equal(new Set(r.outBoxIds).size, 3, "same address twice: two distinct boxes");
assert.deepEqual(r.outBoxIds.map((id) => outBox(id).value), [1000000000, 1000000000, 2000000], "outBoxIds in --out order");
assert.deepEqual(r.outBoxIds.map((id) => outBox(id).ergoTree === key.address.ergoTree), [true, true, false]);
assert.equal(r.toBoxId, null, "no --to");
// with --to: the --to output stays OUTPUTS(0) (contracts rely on it), --out boxes come after it
({ r } = await dry("--to", to, "--amount", "5000000", "--out", `${me}:1000000000`));
checkTx(r);
assert.equal(r.toBoxId, r.tx.outputs[0].boxId, "--to stays OUTPUTS(0) with --out");
assert.equal(r.tx.outputs.find((o) => o.boxId === r.outBoxIds[0]).value, 1000000000);
assert.match((await dry("--out", "nope")).r.error, /--out must be <address>:<nanoERG>/);
assert.match((await dry("--out", `${me}:1.5`)).r.error, /--out amount must be an integer/);
assert.match((await dry("--to", to, "--all", "--out", `${me}:1000000`)).r.error, /--all/);

// several --index (same mnemonic): boxes of both addresses spent in one tx, each signed with its own key
const box1 = node.fund(root.deriveChild(1).address.ergoTree, 1_000_000_000);
({ r } = await dry("--index", "0", "--index", "1", "--to", to, "--amount", "10500000000"));
assert.deepEqual(r.tx.inputs.map((i) => i.boxId).sort(), [wallet.boxId, box1.boxId].sort(), "boxes of index 0 and 1");
assert.ok(valid(r.tx), "both inputs verify");
assert.equal(r.from, me, "change goes to the first index");
({ r } = await dry("--index", "0", "--index", "1", "--to", to, "--all"));
assert.equal(r.amount, 11_000_000_000 - 1_100_000, "--all sweeps every index");
({ r } = await dry("--to", to, "--amount", "1000000000"));
assert.ok(!r.tx.inputs.some((i) => i.boxId === box1.boxId), "default index 0 only");
assert.match((await dry("--index", "x", "--to", to, "--amount", "1")).r.error, /invalid --index/);
assert.match((await cli("address", "--index", "0", "--index", "1")).r.error, /one --index/);
assert.equal((await cli("address", "--index", "2", "--count", "3")).r.addresses.map((a) => a.index).join(), "2,3,4");
for (const [opt, v] of [["--count", "0"], ["--count", "abc"], ["--count", "1001"], ["--index", "-1"], ["--index", "2147483648"]]) {
  assert.match((await cli("address", `${opt}=${v}`)).r.error ?? "", /--(count|index) must be/, `address ${opt}=${v}`);
}

let bad = await dry("--to", to, "--token", `${TOKEN}:501`);
assert.equal(bad.code, 1);
assert.match(bad.r.error, /Insufficient/);
assert.equal(bad.r.reason, "insufficient_inputs");
bad = await dry("--index", "7", "--to", to, "--amount", "1000000"); // an index that never received anything
assert.match(bad.r.error, /no unspent boxes/);
assert.equal(bad.r.reason, "insufficient_inputs", "an empty wallet is insufficient_inputs too");
bad = await dry("--to", to, "--token", "xyz:1");
assert.match(bad.r.error, /--token must be/);

// ---- boxes
({ r } = await cli("boxes", me));
assert.deepEqual(r.boxes.map((b) => b.boxId), [wallet.boxId]);
assert.match((await cli("boxes", "nope")).r.error, /invalid address/);

// ---- compile
const c = await cli("compile", "--script", "ownerPK && HEIGHT > deadline", "--const", `ownerPK=pk:${me}`, "--const", "deadline=int:1400000");
assert.equal(c.r.ergoTree, lockTree);
// pk: as a pubkey hex too (02/03 prefix); long: int64 range only
const pkHex = hex.encode(key.publicKey);
assert.equal((await cli("compile", "--script", "ownerPK && HEIGHT > deadline", "--const", `ownerPK=pk:${pkHex}`, "--const", "deadline=int:1400000")).r.ergoTree, lockTree);
assert.match((await cli("compile", "--script", "ownerPK", "--const", `ownerPK=pk:04${pkHex.slice(2)}`)).r.error, /invalid address/, "not a compressed pubkey");
for (const v of ["9223372036854775807", "-9223372036854775808"]) assert.ok((await dry("--to", to, "--amount", "1000000", "--reg", `R4=long:${v}`)).r.tx, `long ${v}`);
for (const v of ["9223372036854775808", "-9223372036854775809"]) assert.match((await dry("--to", to, "--amount", "1000000", "--reg", `R4=long:${v}`)).r.error, /expected name=/, `long ${v} out of range`);

// ---- contracts via --box
({ r } = await dry("--box", lockBox.boxId)); // no --to: sweep to own address
assert.equal(r.to, r.from);
assert.ok(r.tx.inputs.some((i) => i.boxId === lockBox.boxId), "contract box must be an input");
assert.ok(valid(r.tx), "time-lock input must verify after deadline");

({ r } = await dry("--box", lockBox.boxId, "--to", to, "--amount", "5000000"));
assert.equal(r.to, to);
assert.equal(r.tx.outputs[0].value, 5000000);

bad = await dry("--box", spentBox.boxId);
assert.match(bad.r.error, /not found or already spent/);
bad = await dry("--box", "../../x");
assert.match(bad.r.error, /invalid --box/);

({ r } = await dry("--to", to, "--amount", "3000000", "--reg", `R4=bytes:${PIN_HASH}`)); // pin-lock deposit
assert.equal(r.tx.outputs[0].additionalRegisters.R4, `0e20${PIN_HASH}`);
({ r } = await dry("--box", pinBox.boxId, "--to", me, "--amount", "1900000", "--reg", `R4=bytes:${PIN}`)); // pin-lock withdraw
assert.ok(valid(r.tx), "pin-lock withdraw must verify");
assert.equal(r.tx.outputs[0].additionalRegisters.R4, "0e021234");

bad = await dry("--to", to, "--amount", "1000000", "--reg", "R3=bytes:00");
assert.match(bad.r.error, /--reg must be R4..R9/);
bad = await dry("--to", to, "--amount", "1000000", "--reg", "R5=bytes:00");
assert.equal(bad.code, 1, "R5 without R4 must fail (registers densely packed)");
bad = await dry("--box", pinBox.boxId, "--reg", "R4=bytes:00");
assert.match(bad.r.error, /--reg needs --to/);

// ---- input order: picked boxes first by default, last with --box-last (pin box 3M < 5M + fee, so a wallet box is added)
({ r } = await dry("--box", pinBox.boxId, "--to", me, "--amount", "5000000", "--reg", `R4=bytes:${PIN}`));
assert.equal(r.tx.inputs[0].boxId, pinBox.boxId);
({ r } = await dry("--box", pinBox.boxId, "--to", me, "--amount", "5000000", "--reg", `R4=bytes:${PIN}`, "--box-last"));
assert.equal(r.tx.inputs.length, 2);
assert.equal(r.tx.inputs.at(-1).boxId, pinBox.boxId);
assert.ok(valid(r.tx), "reordered tx must still verify");

// ---- mempool: send twice without waiting for a block; the 2nd spends the 1st one's change
const s1 = await cli("send", "--to", to, "--amount", "1000000000");
assert.ok(s1.r.txId, s1.out);
assert.equal((await cli("status", s1.r.txId)).r.status, "pending");
const s2 = await cli("send", "--to", to, "--amount", "1000000000");
assert.ok(s2.r.txId, `2nd send must not double spend: ${s2.out}`);
assert.equal(node.mempool.length, 2);
const s1Change = s1.r.outputBoxIds.at(-1);
assert.ok(node.mempool[1].inputs.some((i) => i.boxId === s1Change), "2nd tx chains on the 1st one's unconfirmed change");
assert.ok(!node.mempool[1].inputs.some((i) => i.boxId === wallet.boxId), "2nd tx must not reuse the box the 1st is spending");
const bal = await cli("balance", me);
assert.equal(bal.r.unconfirmed.nanoErgs > 0, true);

// --box on a box a pending tx is spending -> clear error; on an unconfirmed output -> usable
bad = await dry("--box", wallet.boxId);
assert.match(bad.r.error, /being spent by a pending tx/);
assert.equal(bad.r.reason, "box_pending");
// fake node answers like the real one: the mempool input endpoint gives the input (box + spendingProof), no tx id
const pendingInput = await (await fetch(`${node.url}/transactions/unconfirmed/inputs/byBoxId/${wallet.boxId}`)).json();
assert.equal(pendingInput.boxId, wallet.boxId);
assert.ok(pendingInput.spendingProof?.proofBytes, "input carries its spendingProof");
assert.equal(pendingInput.id, undefined, "no spending tx id, as on the real node");
const deposit = await cli("send", "--to", c.r.address, "--amount", "10000000"); // into the time-lock, still pending
const pendingLock = deposit.r.outputBoxIds[0];
({ r } = await dry("--box", pendingLock));
assert.ok(r.tx.inputs.some((i) => i.boxId === pendingLock), "unconfirmed contract box usable via --box");

// status after mining
node.mine();
const st = (await cli("status", s1.r.txId)).r;
assert.deepEqual([st.status, st.height, st.confirmations], ["confirmed", node.height, 1]);
assert.equal((await cli("status", "a".repeat(64))).r.status, "not_found");
assert.match((await cli("status", "xyz")).r.error, /invalid tx id/);

// ---- amounts above 2^53 survive the node's JSON (raw numbers) exactly
const BIG = "9000000000000000001", BIGTOKEN = "d".repeat(64);
node.fund(key.address.ergoTree, 5_000_000, [{ tokenId: BIGTOKEN, amount: BIG }]);
({ r } = await dry("--to", to, "--token", `${BIGTOKEN}:1`));
assert.ok(r.tx, r.error);
assert.ok(valid(r.tx), "box ids recomputed from exact amounts must match");
assert.equal(r.tx.outputs.flatMap((o) => o.assets).filter((a) => a.tokenId === BIGTOKEN).map((a) => String(a.amount)).sort().join(), ["1", "9000000000000000000"].sort().join());

// ---- build --sign: multi-party tx, only our inputs signed, the other party completes it
{
  const otherKey = ErgoHDKey.fromMnemonicSync(generateMnemonic(160), { passphrase: "" }).deriveChild(0);
  const other = otherKey.address.encode();
  const mineBox = node.fund(key.address.ergoTree, 2_000_000_000), theirBox = node.fund(otherKey.address.ergoTree, 1_500_000_000);
  const build = (stdin, ...args) => new Promise((ok) => {
    const p = execFile(BIN, [...PRE, "build", ...args], { env }, (err, out) => ok({ code: err?.code ?? 0, out, r: JSON.parse(out) }));
    p.stdin.end(typeof stdin === "string" ? stdin : JSON.stringify(stdin));
  });
  const spec = (R4) => ({ inputs: [theirBox, mineBox], outputs: [{ address: to, value: "3000000000", registers: { R4, R5: `pk:${other}` } }], fee: 1_100_000, changeAddress: other });
  let b = await build([spec("hex:0201"), spec("hex:0200")], "--sign");
  assert.equal(b.code, 0, b.out);
  assert.equal(b.r.txs.length, 2, "an array builds every spec in one call");
  const [head, tail] = b.r.txs;
  assert.deepEqual(head.unsigned.inputs.map((i) => i.boxId), [theirBox.boxId, mineBox.boxId], "inputs keep the given order");
  assert.deepEqual([head.signedInputs, head.otherInputs], [[1], [0]]);
  assert.equal(head.signed.inputs[0].spendingProof.proofBytes, "", "the other party's input is left unsigned");
  assert.equal(head.unsigned.outputs[0].additionalRegisters.R4, "0201");
  assert.equal(tail.unsigned.outputs[0].additionalRegisters.R4, "0200");
  assert.equal(head.outputBoxIds[0], head.signed.outputs[0].boxId);
  assert.match(b.out, /"value":"\d+"/, "EIP-12 values stay strings");
  assert.doesNotMatch(b.out, /"(additionalRegisters|extension)":\[\]/, "empty maps stay {}");
  // the other party signs its input (Nautilus sign_tx_inputs stand-in) and the tx verifies
  const { Prover } = await import("@fleet-sdk/wallet");
  const theirs = new Prover().signTransaction(head.unsigned, [otherKey]);
  const full = { ...head.signed, inputs: head.signed.inputs.map((inp, n) => (n === 0 ? theirs.inputs[0] : inp)) };
  assert.ok(valid(full), "completed multi-party tx verifies");
  assert.equal(theirs.id, head.txId, "tx id does not depend on proofs");

  b = await build(spec("hex:0201")); // no --sign: unsigned only
  assert.ok(b.r.unsigned && !b.r.signed, b.out);
  assert.equal(b.r.unsigned.outputs[0].creationHeight, node.height, "height from the node when the spec has none");
  b = await build({ ...spec("hex:0201"), inputs: [theirBox], outputs: [{ address: to, value: "1000000000" }] }, "--sign");
  assert.match(b.r.error, /no input belongs to this wallet/);
  b = await build({ ...spec("hex:0201"), outputs: [{ address: to, value: "9000000000" }] }, "--sign");
  assert.match(b.r.error ?? "", /Insufficient inputs/i);
  assert.equal(b.r.reason, "insufficient_inputs", "build: stable reason code");
  assert.match((await build("")).r.error, /JSON tx spec on stdin/);
  // a token amount above 2^53 sent as a JSON number (as PHP encodes ints) keeps its exact value
  const BIGAMT = "9007199254740993", bigBox = node.fund(key.address.ergoTree, 1_000_000_000, [{ tokenId: "e".repeat(64), amount: BIGAMT }]);
  b = await build(JSON.stringify({ inputs: [bigBox], outputs: [{ address: to, value: "100000000" }], changeAddress: me }).replace(`"amount":"${BIGAMT}"`, `"amount":${BIGAMT}`), "--sign");
  assert.deepEqual(b.r.unsigned?.outputs.flatMap((x) => x.assets).map((a) => a.amount), [BIGAMT], b.out);
}

// ---- a runtime without JSON.parse source text (Node < 21) is refused instead of rounding big integers silently
if (!process.env.ERGO_CLI) { // simulated by hiding the reviver's context: only possible when running the .mjs through node
  const noSource = "data:text/javascript,const p=JSON.parse;JSON.parse=(t,r)=>p(t,r&&((k,v)=>r(k,v)));";
  const old = await new Promise((ok) => execFile("node", ["--import", noSource, "ergo-wallet.mjs", "new"], (err, o) => ok({ code: err?.code, r: JSON.parse(o) })));
  assert.equal(old.code, 1);
  assert.match(old.r.error, /Node 22\+ is required/);
}

// ---- new: word count by strength, clear error on bad strength
assert.equal((await cli("new")).r.mnemonic.split(" ").length, 15);
assert.equal((await cli("new", "--strength", "256")).r.mnemonic.split(" ").length, 24);
for (const bad of ["64", "100", "abc"]) assert.match((await cli("new", "--strength", bad)).r.error, /--strength must be 128, 160, 192, 224 or 256/);

// ---- testnet needs an explicit node
bad = await new Promise((ok) => execFile(BIN, [...PRE, "balance", "3WxvLFyU1FHLCq1eEtanUZ666bTqQsX3NX4pfto2gQbpLPj7YC83"], { env: { ...process.env, ERGO_NETWORK: "testnet", ERGO_NODE_URL: "" } }, (_, o) => ok(JSON.parse(o))));
assert.match(bad.error, /ERGO_NODE_URL/);

// extra index: a box spent in a block reports its spending tx
node.mine();
const spentInfo = await (await fetch(`${node.url}/blockchain/box/byId/${wallet.boxId}`)).json();
assert.match(spentInfo.spentTransactionId ?? "", /^[0-9a-f]{64}$/, "spentTransactionId of a box spent on chain");

// ---- Ergo\Node (PHP, no CLI process): same answers as the CLI; dead or failing nodes skipped (PHP and CLI)
{
  const DEAD = "http://127.0.0.1:9";
  // async: the fake node runs in this process and must keep answering
  const php = (code, urls = node.url) => new Promise((ok) => execFile("php", ["-r", `require "php/autoload.php"; $n = new Ergo\\Node(${JSON.stringify(urls)}); try { echo json_encode(${code}); } catch (Throwable $e) { echo json_encode(["error" => $e->getMessage(), "class" => get_class($e), "reason" => property_exists($e, "reason") ? $e->reason : null]); }`], (_, o) => ok(JSON.parse(o))));
  const ids = (bs) => (Array.isArray(bs) ? bs.map((b) => b.boxId).sort() : assert.fail(JSON.stringify(bs)));
  assert.deepEqual(ids(await php(`$n->boxes("${me}")`)), ids((await cli("boxes", me)).r.boxes), "boxes as the CLI");
  assert.equal((await php(`$n->boxes("${me}", 1, true)`)).length, 1, "limit");
  assert.deepEqual(await php(`$n->status("${s1.r.txId}")`), (await cli("status", s1.r.txId)).r, "status as the CLI");
  assert.equal((await php(`$n->status("${"a".repeat(64)}")`)).status, "not_found");
  assert.equal(String((await php(`$n->balance("${me}")`)).nanoErgs), String((await cli("balance", me)).r.nanoErgs), "balance as the CLI");
  // amounts come out as strings (not compared through String() above: an int would slip through)
  const b = `$n->balance("${me}")`;
  assert.deepEqual(await php(`[gettype(${b}["nanoErgs"]), gettype(${b}["unconfirmed"]["nanoErgs"]), gettype(${b}["tokens"][0]["amount"])]`), ["string", "string", "string"]);
  const bad = await php(`$n->boxes("xyz")`);
  assert.deepEqual([bad.class, bad.reason], ["InvalidArgumentException", null]);
  assert.match(bad.error, /invalid address/);
  assert.match((await php(`$n->boxes("${me}", 0)`)).error ?? "", /limit must be at least 1/);
  assert.equal(await php(`$n->height()`, `${DEAD}, ${node.url}`), node.height, "a dead node is skipped");
  const dead = await php(`$n->height()`, DEAD);
  assert.match(dead.error, /no Ergo node answered/);
  assert.deepEqual([dead.class, dead.reason], ["Ergo\\NodeError", "node_unavailable"]);
  // a node without the extra index answers 404 on /blockchain: an error, not an empty wallet
  const noIndex = createServer((_, res) => { res.statusCode = 404; res.end("{}"); });
  await new Promise((ok) => noIndex.listen(0, "127.0.0.1", ok));
  const noIndexUrl = `http://127.0.0.1:${noIndex.address().port}`;
  for (const call of [`$n->boxes("${me}")`, `$n->boxes("${me}", 5, true)`, `$n->balance("${me}")`]) {
    const e = await php(call, noIndexUrl);
    assert.match(e.error ?? "", /extra index/, call);
    assert.deepEqual([e.class, e.reason], ["Ergo\\NodeError", "no_index"], call);
  }
  noIndex.close();
  const viaCli = await new Promise((ok) => execFile(BIN, [...PRE, "status", s1.r.txId], { env: { ...env, ERGO_NODE_URL: `${DEAD},${node.url}` } }, (_, o) => ok(JSON.parse(o))));
  assert.equal(viaCli.status, "confirmed", "CLI skips a dead node too");
}

// ---- status with the tx's inputs: a not_found tx is dropped (inputs untouched: re-send) or in conflict (spent elsewhere)
{
  const box = node.fund(key.address.ergoTree, 50_000_000);
  const a = (await dry("--box", box.boxId)).r; // signed, never submitted: as if dropped from the mempool
  const both = async () => [(await cli("status", a.txId, "--box", box.boxId)).r, await (async () => {
    return new Promise((ok) => execFile("php", ["-r", `require "php/autoload.php"; echo json_encode((new Ergo\\Node("${node.url}"))->status("${a.txId}", ["${box.boxId}"]));`], (_, o) => ok(JSON.parse(o))));
  })()];
  for (const r of await both()) assert.deepEqual(r, { txId: a.txId, status: "dropped" }, "inputs untouched: dropped");
  assert.equal((await cli("status", a.txId)).r.status, "not_found", "without inputs: not_found as before");
  const b = (await cli("send", "--box", box.boxId, "--to", to, "--amount", "20000000")).r; // another tx spends the box
  for (const r of await both()) assert.deepEqual(r, { txId: a.txId, status: "conflict", spentBy: null }, "spent by a pending tx");
  node.mine();
  for (const r of await both()) assert.deepEqual(r, { txId: a.txId, status: "conflict", spentBy: b.txId }, "spent in a block");
  // every input is checked: an unseen one first does not hide a conflict on the next
  const unseenBox = "f".repeat(64);
  assert.deepEqual((await cli("status", a.txId, "--box", unseenBox, "--box", box.boxId)).r, { txId: a.txId, status: "conflict", spentBy: b.txId });
  const phpStatus = (inputs) => new Promise((ok) => execFile("php", ["-r", `require "php/autoload.php"; echo json_encode((new Ergo\\Node("${node.url}"))->status("${a.txId}", ${JSON.stringify(inputs)}));`], (_, o) => ok(JSON.parse(o))));
  assert.deepEqual(await phpStatus([unseenBox, box.boxId]), { txId: a.txId, status: "conflict", spentBy: b.txId });
  assert.equal((await phpStatus([unseenBox])).status, "not_found", "only unseen inputs: not provably dropped");
  assert.equal((await cli("status", b.txId, "--box", box.boxId)).r.status, "confirmed");
  assert.match((await cli("status", a.txId, "--box", "xyz")).r.error, /invalid --box id/);
}

// ---- Ergo\Register (PHP): same bytes as Fleet's serializer, and decode() reads them back
{
  const cases = [
    ["byte(1)", SByte(1)], ["byte(0)", SByte(0)], ["byte(-128)", SByte(-128)], ["byte(127)", SByte(127)],
    ["short(-300)", SShort(-300)], ["int(0)", SInt(0)], ["int(-1)", SInt(-1)], ["int(2147483647)", SInt(2147483647)], ["int(-2147483648)", SInt(-2147483648)],
    ["long(1929142)", SLong(1929142n)], ["long(-5)", SLong(-5n)], ["long(PHP_INT_MAX)", SLong(9223372036854775807n)], ["long(PHP_INT_MIN)", SLong(-9223372036854775808n)],
    ["bool(true)", SBool(true)], ["bool(false)", SBool(false)],
    ['bytes("")', SColl(SByte, new Uint8Array())], [`bytes("${"ab".repeat(200)}")`, SColl(SByte, "ab".repeat(200))],
    [`sigmaProp("${me}")`, SSigmaProp(SGroupElement(key.publicKey))], [`groupElement("${hex.encode(key.publicKey)}")`, SGroupElement(key.publicKey)],
  ];
  const code = `require "php/autoload.php"; $out = []; foreach ([${cases.map(([c]) => `fn () => Ergo\\Register::${c}`).join(",")}] as $f) { $h = $f(); $out[] = [$h, Ergo\\Register::decode($h)]; }
    foreach (["", "zz", "0201ff", "0a00", "0e05ab", "0802", "0480808080808001", "0effffffffffffffffff01"] as $bad) { try { Ergo\\Register::decode($bad); $out[] = "decoded $bad"; } catch (InvalidArgumentException) { $out[] = "refused"; } }
    try { Ergo\\Register::byte(128); $out[] = "no range check"; } catch (InvalidArgumentException) { $out[] = "refused"; }
    $out[] = Ergo\\Register::decode(["serializedValue" => "0201"]); $out[] = Ergo\\Register::decode(Ergo\\Register::long(PHP_INT_MAX))["value"] === PHP_INT_MAX && Ergo\\Register::decode(Ergo\\Register::long(PHP_INT_MIN))["value"] === PHP_INT_MIN; $out[] = Ergo\\Wallet::publicKey("${me}"); $out[] = Ergo\\Wallet::publicKey("${c.r.address}");
    echo json_encode($out);`;
  const res = await new Promise((ok) => execFile("php", ["-r", code], (_, o, e) => ok(o ? JSON.parse(o) : assert.fail(e))));
  cases.forEach(([c, k], i) => assert.equal(res[i][0], k.toHex(), `Ergo\\Register::${c.slice(0, 40)}`));
  assert.deepEqual(res.slice(0, 4).map((r) => r[1]), [{ type: "Byte", value: 1 }, { type: "Byte", value: 0 }, { type: "Byte", value: -128 }, { type: "Byte", value: 127 }]);
  assert.deepEqual([res[4][1], res[6][1].value, res[8][1].value], [{ type: "Short", value: -300 }, -1, -2147483648]);
  // Long extremes: JSON numbers past 2^53 lose precision in JS, so round-trip them in PHP
  assert.equal(res[9][1].value, 1929142);
  assert.equal(res[10][1].value, -5);
  assert.deepEqual([res[13][1], res[15][1], res[16][1].value.length], [{ type: "Boolean", value: true }, { type: "Coll[Byte]", value: "" }, 400]);
  assert.deepEqual(res[17][1], { type: "SigmaProp", value: hex.encode(key.publicKey) });
  const n = cases.length;
  assert.deepEqual(res.slice(n, n + 9), Array(9).fill("refused"), "bad hex, unknown type, trailing/short bytes, multi-key SigmaProp, Int VLQ over 32 bits, negative Coll length, out of range");
  assert.deepEqual(res[n + 9], { type: "Byte", value: 1 }, "node register object");
  assert.equal(res[n + 10], true, "Long extremes round-trip");
  assert.equal(res[n + 11], hex.encode(key.publicKey), "publicKey of a P2PK address");
  assert.equal(res[n + 12], null, "no public key in a P2S address");
  // the 5-byte Int form (naive encoders) reads the same as the 10-byte sign-extended form sigmastate writes
  assert.deepEqual(await new Promise((ok) => execFile("php", ["-r", `require "php/autoload.php"; echo json_encode([Ergo\\Register::decode("04feffffff0f")["value"], Ergo\\Register::decode("04ffffffff0f")["value"]]);`], (_, o) => ok(JSON.parse(o)))), [2147483647, -2147483648]);
}

// ---- mint / burn (EIP-4), context variables (getVar), data inputs, messages, address utilities
{
  node.mine(); // earlier sends left the wallet's box in the mempool: verify() reads boxes from blocks
  const nodeBox = async (id) => (await fetch(`${node.url}/utxo/withPool/byId/${id}`)).json();
  const inTokens = async (tx) => (await Promise.all(tx.inputs.map((i) => nodeBox(i.boxId)))).reduce((s, b) => s + tokenSum(b), 0n);
  const buildCli = (spec, ...args) => new Promise((ok) => execFile(BIN, [...PRE, "build", ...args], { env }, (err, out) => ok({ out, r: JSON.parse(out) })).stdin.end(JSON.stringify(spec)));
  const coll = (s) => `0e${s.length.toString(16).padStart(2, "0")}${hex.encode(new TextEncoder().encode(s))}`; // short Coll[Byte] of UTF-8

  // mint: on the --to output (own address without --to), id = the first input's box id, EIP-4 R4 name / R5 description / R6 decimals
  let { r } = await dry("--mint", "1000", "--name", "Flip", "--decimals", "2", "--description", "test token");
  assert.ok(valid(r.tx), JSON.stringify(r));
  assert.equal(r.mintedTokenId, r.tx.inputs[0].boxId);
  assert.equal(r.tx.outputs[0].ergoTree, key.address.ergoTree, "own address without --to");
  assert.equal(String(r.tx.outputs[0].assets.find((a) => a.tokenId === r.mintedTokenId).amount), "1000");
  assert.deepEqual([r.tx.outputs[0].additionalRegisters.R4, r.tx.outputs[0].additionalRegisters.R5, r.tx.outputs[0].additionalRegisters.R6], [coll("Flip"), coll("test token"), coll("2")]);
  assert.match((await dry("--mint", "0")).r.error, /mint amount/);
  assert.match((await dry("--mint", "1", "--box-last")).r.error, /--box-last/);
  assert.match((await dry("--mint", "1", "--to", to, "--reg", "R4=int:1")).r.error, /--reg/);
  assert.match((await dry("--to", to, "--name", "x")).r.error, /go with --mint/);

  // burn: those tokens leave, nothing else
  ({ r } = await dry("--burn", `${TOKEN}:100`));
  assert.ok(valid(r.tx));
  assert.equal(sum(r.tx, tokenSum), (await inTokens(r.tx)) - 100n, "exactly 100 burned");
  assert.deepEqual(r.burned.map((t) => [t.tokenId, String(t.amount)]), [[TOKEN, "100"]]);

  // context variable read by getVar: right value passes, wrong or missing value fails the script
  const varTree = compile("sigmaProp(getVar[Int](0).get == 7)").toHex();
  const varBox = node.fund(varTree, 5_000_000);
  ({ r } = await dry("--box", varBox.boxId, "--ext", "0=int:7"));
  assert.ok(valid(r.tx), "getVar sees the context variable");
  assert.equal(r.tx.inputs.find((i) => i.boxId === varBox.boxId).spendingProof.extension["0"], SInt(7).toHex());
  assert.ok(!valid((await dry("--box", varBox.boxId, "--ext", "0=int:8")).r.tx), "wrong value fails");
  assert.ok(!valid((await dry("--box", varBox.boxId)).r.tx), "missing variable fails");
  assert.match((await dry("--to", to, "--amount", "1000000", "--ext", "0=int:7")).r.error, /--ext needs --box/);
  assert.match((await dry("--box", varBox.boxId, "--ext", "256=int:7")).r.error, /context variable/);

  // build: input extension + mint in the spec
  const own = (await cli("boxes", me)).r.boxes[0];
  const b = await buildCli({ inputs: [{ ...varBox, extension: { 0: "int:7" } }, own], outputs: [{ address: to, value: "1000000", mint: { amount: "5", name: "B" } }], changeAddress: me }, "--sign");
  assert.ok(b.r.signed, b.out);
  assert.ok(valid(b.r.signed), "build: extension signed and seen");
  assert.equal(b.r.signed.outputs[0].assets[0].tokenId, varBox.boxId, "build: minted id = first input");
  const burnt = await buildCli({ inputs: [own], outputs: [{ address: to, value: "1000000" }], burn: [{ tokenId: TOKEN, amount: "1" }], changeAddress: me }, "--sign");
  assert.equal(sum(burnt.r.signed, tokenSum), tokenSum(own) - 1n, "build: burn");

  // build: a contract input that reduces to this wallet's key is signed only when marked "sign": true
  const locked = node.fund(lockTree, 10_000_000); // ownerPK && HEIGHT > deadline, deadline passed
  const lockSpec = (mark) => ({ inputs: [{ ...locked, ...(mark && { sign: true }) }, own], outputs: [{ address: to, value: "5000000" }], changeAddress: me });
  let lb = await buildCli(lockSpec(true), "--sign");
  assert.deepEqual(lb.r.signedInputs, [0, 1], lb.out);
  assert.ok(valid(lb.r.signed), "contract input signed with the wallet key");
  lb = await buildCli(lockSpec(false), "--sign");
  assert.deepEqual([lb.r.signedInputs, lb.r.otherInputs], [[1], [0]], "unmarked: left for its owner, as before");
  assert.ok(!valid(lb.r.signed));
  assert.match((await buildCli({ ...lockSpec(false), inputs: [{ ...locked, sign: "yes" }, own] }, "--sign")).r.error, /sign must be true/);
  const foreign = node.fund(compile("ownerPK && HEIGHT > 1", { map: { ownerPK: SSigmaProp(SGroupElement(root.deriveChild(5).publicKey)) } }).toHex(), 10_000_000);
  assert.match((await buildCli({ ...lockSpec(false), inputs: [{ ...foreign, sign: true }, own] }, "--sign")).r.error, /holds none of this wallet's keys/, "someone else's box");
  lb = await buildCli({ ...lockSpec(false), inputs: [{ ...foreign, sign: true }, own] }, "--sign", "--index", "0", "--index", "5");
  assert.ok(valid(lb.r.signed), "signed once that key (--index 5) is given");

  // data input: read by the script, not spent
  const dataTree = compile("sigmaProp(CONTEXT.dataInputs(0).R4[Int].get == 42)").toHex();
  const dataLocked = node.fund(dataTree, 5_000_000);
  const oracle = node.addBox({ transactionId: "d".repeat(64), index: 0, value: 1_000_000, ergoTree: lockTree, creationHeight: 1300000, additionalRegisters: { R4: SInt(42).toHex() } });
  ({ r } = await dry("--box", dataLocked.boxId, "--data-box", oracle.boxId));
  assert.ok(valid(r.tx), "the script reads the data input");
  assert.deepEqual(r.tx.dataInputs.map((d) => d.boxId), [oracle.boxId]);
  assert.ok(!valid((await dry("--box", dataLocked.boxId)).r.tx), "no data input: fails");
  assert.match((await dry("--box", dataLocked.boxId, "--data-box", "e".repeat(64))).r.error, /data box not found/);

  const plain0 = BigInt((await cli("min-value", "--to", me)).r.nanoErgs);
  // messages: signed with the wallet key, verified against the address
  ({ r } = await cli("sign-message", "--message", "hello ergo"));
  assert.equal(r.address, me);
  const verify = async (address, message, signature) => (await cli("verify-message", "--address", address, "--message", message, "--signature", signature)).r;
  assert.equal((await verify(me, "hello ergo", r.signature)).valid, true);
  assert.equal((await verify(me, "hello ergO", r.signature)).valid, false, "other message");
  assert.equal((await verify(to, "hello ergo", r.signature)).valid, false, "other address");
  assert.equal((await verify(me, "hello ergo", "00")).valid, false, "malformed signature");
  assert.match((await verify(me, "hello ergo", "zz")).error, /hex/);
  assert.match((await verify((await cli("address-info", "--tree", lockTree)).r.address, "x", r.signature)).error, /P2PK/);
  assert.equal((await cli("sign-message", "--message", "hello ergo", "--index", "1")).r.address, root.deriveChild(1).address.encode());

  // the same through PHP: a message starting with "-" survives the argv (--message=...)
  const phpCode = `require "php/autoload.php"; $w = new Ergo\\Wallet("ergo-wallet.mjs"); $s = $w->signMessage("-x y")["signature"];
    echo json_encode([$w->verifyMessage("${me}", "-x y", $s), $w->verifyMessage("${me}", "-x z", $s), $w->addressInfo("${me}")["type"], $w->minBoxValue("${me}")]);`;
  assert.deepEqual(await new Promise((ok) => execFile("php", ["-r", phpCode], { env }, (_, o) => ok(JSON.parse(o)))), [true, false, "P2PK", String(plain0)]);

  // the PHP-only addressInfo()/addressFromTree() agree with Fleet's (CLI address-info) for P2PK, P2S and P2SH
  const p2shTree = `00ea02d193b4cbe4e3010e040004300e18${"ab".repeat(24)}d40801`;
  const fleet = await Promise.all([["address-info", me], ["address-info", "--tree", lockTree], ["address-info", "--tree", p2shTree]].map(async (a) => (await cli(...a)).r));
  const phpInfo = await new Promise((ok) => execFile("php", ["-r", `require "php/autoload.php"; echo json_encode([Ergo\\Wallet::addressInfo("${me}"), Ergo\\Wallet::addressFromTree("${lockTree}"), Ergo\\Wallet::addressFromTree("${p2shTree}")]);`], (_, o, e) => ok(o ? JSON.parse(o) : assert.fail(e))));
  assert.deepEqual(phpInfo, fleet);
  // no node answering: a stable reason code, for PHP's WalletError
  const down = await new Promise((ok) => execFile(BIN, [...PRE, "send", "--to", to, "--amount", "1000000"], { env: { ...env, ERGO_NODE_URL: "http://127.0.0.1:1" } }, (_, o) => ok(JSON.parse(o))));
  assert.equal(down.reason, "node_unavailable", JSON.stringify(down));

  // --reg bool: / byte: / short: give the same bytes as Fleet's serializer (and PHP's Register); out of range is refused
  ({ r } = await dry("--to", to, "--amount", "1000000", "--reg", "R4=bool:true", "--reg", "R5=byte:-128", "--reg", "R6=short:32767", "--reg", "R7=short:-300"));
  assert.ok(valid(r.tx));
  assert.deepEqual(["R4", "R5", "R6", "R7"].map((k) => r.tx.outputs[0].additionalRegisters[k]), [SBool(true).toHex(), SByte(-128).toHex(), SShort(32767).toHex(), SShort(-300).toHex()]);
  const regPhp = await new Promise((ok) => execFile("php", ["-r", `require "php/autoload.php"; echo json_encode([Ergo\\Register::bool(true), Ergo\\Register::byte(-128), Ergo\\Register::short(32767), Ergo\\Register::short(-300)]);`], (_, o) => ok(JSON.parse(o))));
  assert.deepEqual(regPhp, ["R4", "R5", "R6", "R7"].map((k) => r.tx.outputs[0].additionalRegisters[k]), "PHP Register = CLI");
  for (const bad of ["bool:yes", "bool:1", "byte:128", "byte:-129", "byte:1.5", "short:32768", "short:-32769", "short:"]) {
    assert.match((await dry("--to", to, "--amount", "1000000", "--reg", `R4=${bad}`)).r.error ?? "", /expected name=/, bad);
  }

  // --fee: a custom fee is the fee output, and ERG still balances
  ({ r } = await dry("--to", to, "--amount", "1000000", "--fee", "2000000"));
  assert.ok(valid(r.tx));
  assert.equal(String(r.fee), "2000000");
  const FEE_TREE = "1005040004000e36100204a00b08cd0279be667ef9dcbbac55a06295ce870b07029bfcdb2dce28d959f2815b16f81798ea02d192a39a8cc7a701730073011001020402d19683030193a38cc7b2a57300000193c2b2a57301007473027303830108cdeeac93b1a57304";
  assert.deepEqual(r.tx.outputs.filter((o) => o.ergoTree === FEE_TREE).map((o) => String(o.value)), ["2000000"], "one fee output of 2000000");
  assert.equal(sum(r.tx, (o) => BigInt(o.value)), await (async () => (await Promise.all(r.tx.inputs.map((i) => nodeBox(i.boxId)))).reduce((s, b) => s + BigInt(b.value), 0n))(), "ERG balances");
  assert.match((await dry("--to", to, "--amount", "1000000", "--fee", "abc")).r.error, /--fee must be/);

  // option combinations: --all takes no --mint/--burn; --mint to another address is fine
  assert.match((await dry("--to", to, "--all", "--mint", "5")).r.error, /--all/);
  assert.match((await dry("--to", to, "--all", "--burn", `${TOKEN}:1`)).r.error, /--all/);
  ({ r } = await dry("--to", to, "--mint", "5", "--name", "Gift"));
  assert.ok(valid(r.tx));
  assert.equal(r.tx.outputs[0].ergoTree, (await cli("address-info", to)).r.ergoTree, "minted on the --to output");
  assert.equal(r.tx.outputs[0].assets[0].tokenId, r.mintedTokenId);

  // address-info / min-value (offline)
  ({ r } = await cli("address-info", me));
  assert.deepEqual([r.type, r.ergoTree, r.publicKey, r.network], ["P2PK", key.address.ergoTree, hex.encode(key.publicKey), "mainnet"]);
  ({ r } = await cli("address-info", "--tree", lockTree));
  assert.deepEqual([r.type, r.publicKey, (await cli("address-info", r.address)).r.ergoTree], ["P2S", null, lockTree]);
  assert.match((await cli("address-info", "xyz")).r.error, /invalid address/);
  assert.match((await cli("address-info", "--tree", "zz")).r.error, /--tree must be ergoTree hex/);
  const plain = BigInt((await cli("min-value", "--to", me)).r.nanoErgs), withToken = BigInt((await cli("min-value", "--to", me, "--token", `${TOKEN}:1`)).r.nanoErgs);
  assert.ok(plain > 0n && withToken > plain, `a token makes the box bigger: ${plain} ${withToken}`);
  const withReg = BigInt((await cli("min-value", "--to", me, "--reg", "R4=bytes:" + "ab".repeat(100))).r.nanoErgs);
  assert.equal(withReg - plain, 360n * 102n, "a 102-byte register adds 102 x 360 nanoERG");
  assert.match((await cli("min-value", "--to", me, "--reg", "R4=nope:1")).r.error, /expected name=/);
  assert.match((await cli("min-value", "--to", "xyz")).r.error, /invalid address/);
}

node.close();
console.log("ok");
