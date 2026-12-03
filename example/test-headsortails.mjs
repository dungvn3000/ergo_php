// HeadsOrTails flow (ergo-fleet-sdk-example/HeadsOrTails) through the CLI and through example/HeadsOrTails.php, against
// fake-node.mjs: every submitted tx has each input's script reduced by sigmastate and its proof verified.
// Run: node example/test-headsortails.mjs
import assert from "node:assert";
import { execFile } from "node:child_process";
import { ErgoHDKey, generateMnemonic } from "@fleet-sdk/wallet";
import { RECOMMENDED_MIN_FEE_VALUE as FEE } from "@fleet-sdk/core";
import { blake2b256, hex, utf8 } from "@fleet-sdk/crypto";
import { startFakeNode } from "../fake-node.mjs";
process.chdir(new URL("..", import.meta.url).pathname); // repo root: ergo-wallet.mjs and example/ paths below are relative to it
// ERGO_CLI=dist/ergo-wallet runs the tests against the compiled single-file binary
const [BIN, ...PRE] = process.env.ERGO_CLI ? [process.env.ERGO_CLI] : ["node", "ergo-wallet.mjs"];

const gameScript = `{
  val p2Choice = INPUTS(INPUTS.size-1).R4[Coll[Byte]].get
  val p1AnswerHash = INPUTS(INPUTS.size-1).R5[Coll[Byte]].get
  val player1Pk = INPUTS(INPUTS.size-1).R6[SigmaProp].get
  val partyPrice = INPUTS(INPUTS.size-1).R7[Long].get
  val gameEnd = INPUTS(INPUTS.size-1).R8[Int].get
  val p1Choice = OUTPUTS(0).R4[Coll[Byte]].get
  val p1Secret = OUTPUTS(0).R5[Coll[Byte]].get
  val p1win = ( p2Choice != p1Choice )
  sigmaProp (
    (player2Pk && HEIGHT > gameEnd) ||
      allOf(Coll(
        blake2b256(p1Secret ++ p1Choice) == p1AnswerHash,
        (player1Pk && p1win) || (player2Pk && (p1win == false))
      ))
  )
}`;
const createGameScript = `{
  val gameScriptHash = SELF.R4[Coll[Byte]].get
  val p1AnswerHash = SELF.R5[Coll[Byte]].get
  sigmaProp (
    (player1Pk && HEIGHT > gameEnd) ||
      allOf(Coll(
        player2Pk,
        blake2b256(OUTPUTS(0).propositionBytes) == gameScriptHash,
        OUTPUTS(0).value >= 2 * partyPrice,
        OUTPUTS(0).R5[Coll[Byte]].get == p1AnswerHash,
        OUTPUTS(0).R6[SigmaProp].get == player1Pk,
        OUTPUTS(0).R7[Long].get == partyPrice,
        OUTPUTS(0).R8[Int].get == gameEnd
      ))
  )
}`;

const mnemonic = generateMnemonic(160);
const root = ErgoHDKey.fromMnemonicSync(mnemonic, { passphrase: "" });
const [p1, p2] = [root.deriveChild(0), root.deriveChild(1)];
const [addr1, addr2] = [p1.address.encode(), p2.address.encode()];

const node = await startFakeNode();
node.fund(p1.address.ergoTree, 100_000_000);
node.fund(p2.address.ergoTree, 100_000_000);
const env = { ...process.env, ERGO_MNEMONIC: mnemonic, ERGO_NODE_URL: node.url };
const cli = (...args) => new Promise((ok) => execFile(BIN, [...PRE, ...args], { env }, (_, out) => ok(JSON.parse(out))));

// submit for real; accepted -> mine a block. ok=false only when the node rejected it (not on CLI errors)
async function step(args) {
  const r = await cli("send", ...args);
  if (r.error) {
    assert.match(r.error, /^node 400/, `expected a node rejection, got: ${r.error}`);
    return { ok: false, error: r.error };
  }
  node.mine();
  return { ok: true, ...r };
}

const price = 2_000_000n;
const HEAD = hex.encode(utf8.decode("HEAD")), TAIL = hex.encode(utf8.decode("TAIL"));
const secret = hex.encode(utf8.decode("s3cr3t-0123456789abcdefghijklmno"));

async function newGame(p1Choice) {
  const gameEnd = node.height + 10;
  const game = await cli("compile", "--script", gameScript, "--const", `player2Pk=pk:${addr2}`);
  const create = await cli("compile", "--script", createGameScript, "--const", `player1Pk=pk:${addr1}`, "--const", `player2Pk=pk:${addr2}`, "--const", `partyPrice=long:${price}`, "--const", `gameEnd=int:${gameEnd}`);
  const answerHash = hex.encode(blake2b256(hex.decode(secret + p1Choice)));
  const gameHash = hex.encode(blake2b256(hex.decode(game.ergoTree)));
  const s1 = await step(["--index", "0", "--to", create.address, "--amount", String(price), "--reg", `R4=bytes:${gameHash}`, "--reg", `R5=bytes:${answerHash}`]);
  assert.ok(s1.ok, `create game: ${s1.error}`);
  return { game, gameEnd, answerHash, createBox: s1.outputBoxIds[0] };
}
const join = (g, p2Choice, amount = 2n * price) =>
  step(["--index", "1", "--box", g.createBox, "--to", g.game.address, "--amount", String(amount),
    "--reg", `R4=bytes:${p2Choice}`, "--reg", `R5=bytes:${g.answerHash}`, "--reg", `R6=pk:${addr1}`, "--reg", `R7=long:${price}`, "--reg", `R8=int:${g.gameEnd}`]);
const withdraw = (index, gameBox, to, r4, r5) =>
  step(["--index", String(index), "--box", gameBox, "--to", to, "--amount", String(2n * price - FEE), "--reg", `R4=bytes:${r4}`, "--reg", `R5=bytes:${r5}`]);

// A. same side -> player 2 wins; player 1 cannot take it, player 2 can
{
  const g = await newGame(HEAD);
  const j = await join(g, HEAD);
  assert.ok(j.ok, j.error);
  const gameBox = j.outputBoxIds[0];
  assert.ok(!(await withdraw(0, gameBox, addr1, HEAD, secret)).ok, "loser (p1) must fail");
  const w = await withdraw(1, gameBox, addr2, HEAD, secret);
  assert.ok(w.ok, `winner (p2): ${w.error}`);
}
// B. different side -> player 1 wins
{
  const g = await newGame(TAIL);
  const j = await join(g, HEAD);
  assert.ok(j.ok, j.error);
  const gameBox = j.outputBoxIds[0];
  assert.ok(!(await withdraw(1, gameBox, addr2, TAIL, secret)).ok, "loser (p2) must fail");
  assert.ok(!(await withdraw(0, gameBox, addr1, HEAD, secret)).ok, "p1 lying about choice must fail");
  const w = await withdraw(0, gameBox, addr1, TAIL, secret);
  assert.ok(w.ok, `winner (p1): ${w.error}`);
}
// C. underpaid join fails. D. nobody joins: player 1 refunds after gameEnd, not before
{
  const g = await newGame(HEAD);
  assert.ok(!(await join(g, HEAD, price + 100_000n)).ok, "underpaid join must fail");
  // the contract's allOf branch still reads OUTPUTS(0).R5..R8 (no short-circuit): dummy registers needed, as in the example
  const refund = () => step(["--index", "0", "--box", g.createBox, "--to", addr1, "--amount", String(price - FEE),
    "--reg", "R4=bytes:", "--reg", "R5=bytes:", "--reg", `R6=pk:${addr1}`, "--reg", "R7=long:0", "--reg", "R8=int:0"]);
  assert.ok(!(await refund()).ok, "refund before gameEnd must fail");
  node.height = g.gameEnd;
  const r = await refund();
  assert.ok(r.ok, `refund after gameEnd: ${r.error}`);
}
// E. player 1 never reveals: player 2 takes all after gameEnd (empty R4/R5 so the script can read them)
{
  const g = await newGame(TAIL);
  const j = await join(g, HEAD);
  assert.ok(j.ok, j.error);
  const gameBox = j.outputBoxIds[0];
  assert.ok(!(await withdraw(1, gameBox, addr2, "", "")).ok, "p2 timeout claim before gameEnd must fail");
  node.height = g.gameEnd;
  const w = await withdraw(1, gameBox, addr2, "", "");
  assert.ok(w.ok, `p2 timeout claim: ${w.error}`);
}
// F. winner withdraws AFTER gameEnd: both branches true, the prop reduces to an OR (player2Pk || winnerPk), which needs
// a real OR proof. Fleet's Prover only makes single-key proofs -> rejected.
// shortcut: winners must withdraw before gameEnd; signing OR/AND trees needs the sigmastate-js / ergo-lib-wasm prover.
for (const [p1Choice, winner, to] of [[HEAD, 1, addr2], [TAIL, 0, addr1]]) {
  const g = await newGame(p1Choice);
  const j = await join(g, HEAD);
  assert.ok(j.ok, j.error);
  node.height = g.gameEnd;
  assert.ok(!(await withdraw(winner, j.outputBoxIds[0], to, p1Choice, secret)).ok, `winner ${winner} after gameEnd: expected rejection`);
}

// G. the PHP class plays against the same fake node through the real CLI; steps chain through the mempool (no mining)
await new Promise((ok, fail) => execFile("php", ["example/test-headsortails.php"], { env }, (err, out, errOut) => {
  process.stdout.write(out);
  err ? fail(new Error(`php failed:\n${out}${errOut}`)) : ok();
}));

node.close();
console.log("ok headsortails");
