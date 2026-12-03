// Runs every example (example/NN-*.php, in order) against fake-node.mjs: no network, no real ERG, and every submitted
// tx is verified with the sigmastate interpreter. A fresh wallet gets 10 ERG and a token on address #0.
// Run: node example/run-examples.mjs   (ERGO_CLI=dist/ergo-wallet runs them against the compiled binary)
import { execFile } from "node:child_process";
import { readdirSync } from "node:fs";
import { ErgoHDKey, generateMnemonic } from "@fleet-sdk/wallet";
import { startFakeNode } from "../fake-node.mjs";

process.chdir(new URL("..", import.meta.url).pathname);
const mnemonic = generateMnemonic(160);
const key = ErgoHDKey.fromMnemonicSync(mnemonic, { passphrase: "" }).deriveChild(0);
const node = await startFakeNode();
node.fund(key.address.ergoTree, 10_000_000_000, [{ tokenId: "c".repeat(64), amount: 500 }]);
const env = { ...process.env, ERGO_MNEMONIC: mnemonic, ERGO_NODE_URL: node.url, ERGO_NETWORK: "mainnet" };
if (process.env.ERGO_CLI) env.ERGO_CLI = new URL(process.env.ERGO_CLI, `file://${process.cwd()}/`).pathname;

let failed = 0;
for (const file of readdirSync("example").filter((f) => /^\d\d-.+\.php$/.test(f)).sort()) {
  // async execFile, not execFileSync: the fake node runs in this process and must keep answering
  const { code, out } = await new Promise((ok) => execFile("php", [`example/${file}`], { env }, (err, stdout, stderr) => ok({ code: err ? err.code ?? 1 : 0, out: stdout + stderr })));
  if (code !== 0 || /Warning|Notice|Deprecated|Fatal/.test(out)) {
    failed++;
    console.log(`FAIL ${file}\n${out}`);
  } else {
    console.log(`ok ${file}`);
    if (process.env.VERBOSE) console.log(out.replace(/^/gm, "    "));
  }
  node.mine(); // next example starts on a block with the previous one's txs in it
}
node.close();
if (failed) process.exit(1);
console.log("ok examples");
