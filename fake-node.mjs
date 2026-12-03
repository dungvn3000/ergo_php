// Fake Ergo node for tests: the node API subset ergo-wallet.mjs uses, with a mempool. Submitted txs are checked like a
// node would (double spends, then each input's script reduced by sigmastate and the proof verified) and wait in the
// mempool until mine(). Amounts are emitted as raw JSON numbers, like the real node (also > 2^53).
import http from "node:http";
import { serializeBox, serializeTransaction } from "@fleet-sdk/serializer";
import { blake2b256, hex } from "@fleet-sdk/crypto";
import { ErgoAddress } from "@fleet-sdk/core";
import { mockBlockchainStateContext, BLOCKCHAIN_PARAMETERS } from "@fleet-sdk/mock-chain";
import { ProverBuilder$, SigmaPropVerifier$ } from "sigmastate-js/main";

const norm = (b) => ({ ...b, value: String(b.value), assets: (b.assets ?? []).map((t) => ({ tokenId: t.tokenId, amount: String(t.amount) })), additionalRegisters: b.additionalRegisters ?? {} });
const emit = (o) => JSON.stringify(o).replace(/"(value|amount|nanoErgs)":"(\d+)"/g, '"$1":$2');

export async function startFakeNode({ height = 1_500_000 } = {}) {
  const boxes = new Map(); // boxId -> box, confirmed
  const spent = new Set(); // boxIds spent on chain
  const spentBy = new Map(); // boxId -> id of the confirmed tx that spent it (extra index: /blockchain/box/byId)
  let mempool = []; // pending signed txs
  const included = new Map(); // txId -> inclusion height
  const poolSpent = () => new Set(mempool.flatMap((t) => t.inputs.map((i) => i.boxId)));
  const poolOutputs = () => mempool.flatMap((t) => t.outputs.map((o, index) => norm({ ...o, transactionId: t.id, index })));
  const findBox = (id) => (boxes.has(id) && !spent.has(id) ? boxes.get(id) : poolOutputs().find((b) => b.boxId === id));

  const node = {
    get height() { return height; },
    set height(h) { height = h; },
    get mempool() { return mempool; },
    /** confirmed unspent box; boxId computed when missing */
    addBox(b) {
      const box = norm(b);
      box.boxId ??= hex.encode(blake2b256(serializeBox(box).toBytes()));
      boxes.set(box.boxId, box);
      return box;
    },
    fund(ergoTree, value, assets = []) {
      return node.addBox({ transactionId: hex.encode(blake2b256(new TextEncoder().encode(String(Math.random())))), index: 0, value, ergoTree, creationHeight: height - 100, assets });
    },
    spend(id) { spent.add(id); },
    /** confirm all pending txs in one new block */
    mine() {
      height++;
      for (const tx of mempool) {
        tx.inputs.forEach((i) => { spent.add(i.boxId); spentBy.set(i.boxId, tx.id); });
        tx.outputs.forEach((o, index) => node.addBox({ ...o, transactionId: tx.id, index }));
        included.set(tx.id, height);
      }
      mempool = [];
    },
    /** per input: true if its script reduces to a proposition the proof satisfies, at HEIGHT = height + 1 */
    verify(tx) {
      // context variables (getVar) are signed with the tx and seen by the script; data inputs are read-only boxes
      const inputs = tx.inputs.map((i) => ({ ...findBox(i.boxId), extension: i.spendingProof?.extension ?? i.extension ?? {} }));
      const dataInputs = (tx.dataInputs ?? []).map((d) => findBox(d.boxId));
      const outputs = tx.outputs.map(norm);
      // tokens in the inputs but not the outputs are burned: sigmastate wants them listed, like a wallet declares them
      const tokenSums = (bs) => bs.flatMap((b) => b.assets ?? []).reduce((m, t) => m.set(t.tokenId, (m.get(t.tokenId) ?? 0n) + BigInt(t.amount)), new Map());
      const outSums = tokenSums(outputs);
      const burned = [...tokenSums(inputs)].filter(([id, n]) => n > (outSums.get(id) ?? 0n)).map(([tokenId, n]) => ({ tokenId, amount: String(n - (outSums.get(tokenId) ?? 0n)) }));
      const msg = serializeTransaction({ inputs: inputs.map((i) => ({ boxId: i.boxId, extension: i.extension })), dataInputs: dataInputs.map((d) => ({ boxId: d.boxId })), outputs }).toBytes();
      if (hex.encode(blake2b256(msg)) !== tx.id) return tx.inputs.map(() => false);
      const ctx = mockBlockchainStateContext({ headers: { fromHeight: height } }); // preHeader = fromHeight + 1
      const prover = ProverBuilder$.create(BLOCKCHAIN_PARAMETERS, 0).build();
      const verifier = SigmaPropVerifier$.create();
      return tx.inputs.map((inp, idx) => {
        try {
          const prop = prover.reduceTransactionInput(ctx, { inputs, dataInputs: dataInputs.map((d) => ({ boxId: d.boxId })), outputs }, inputs, dataInputs, burned, idx).reductionResult.value;
          // like the node: a trivially true/false script needs no proof check (verifySignature can't take trivial props)
          const trivial = String(prop.sigmaBoolean);
          if (trivial === "TrueProp" || trivial === "FalseProp") return trivial === "TrueProp";
          return verifier.verifySignature(prop, Int8Array.from(msg), Int8Array.from(hex.decode(inp.spendingProof.proofBytes)));
        } catch {
          return false; // script error, e.g. reading a missing register
        }
      });
    },
    url: "",
    close: () => server.close(),
  };

  const routes = {
    "GET /info": () => ({ fullHeight: height }),
    "POST /blockchain/box/unspent/byAddress": (_, q, body) => {
      const tree = ErgoAddress.decode(JSON.parse(body)).ergoTree;
      const pool = q.get("includeUnconfirmed") === "true" ? poolOutputs() : [];
      const skip = q.get("excludeMempoolSpent") === "true" ? poolSpent() : new Set();
      const all = [...boxes.values()].filter((b) => !spent.has(b.boxId)).concat(pool).filter((b) => b.ergoTree === tree && !skip.has(b.boxId));
      if (q.get("sortDirection") === "desc") all.reverse(); // like the node: newest first on request
      const offset = Number(q.get("offset") ?? 0);
      return all.slice(offset, offset + Number(q.get("limit") ?? 5));
    },
    "GET /utxo/withPool/byId": (id) => findBox(id),
    // like the real node: the INPUT being spent (the box + its spendingProof), not the spending tx: no tx id in it
    "GET /transactions/unconfirmed/inputs/byBoxId": (id) => {
      const input = mempool.flatMap((t) => t.inputs).find((i) => i.boxId === id);
      return input && { ...findBox(id), spendingProof: input.spendingProof };
    },
    // extra index: a confirmed box (spent or not) with spentTransactionId; mempool-only boxes are unknown here
    "GET /blockchain/box/byId": (id) => boxes.has(id) && { ...boxes.get(id), spentTransactionId: spentBy.get(id) ?? null },
    "GET /blockchain/transaction/byId": (id) => included.has(id) && { id, inclusionHeight: included.get(id), numConfirmations: height - included.get(id) + 1 },
    "GET /transactions/unconfirmed/byTransactionId": (id) => mempool.find((t) => t.id === id),
    "POST /blockchain/balance": (_, q, body) => {
      const tree = ErgoAddress.decode(JSON.parse(body)).ergoTree;
      const sum = (bs) => String(bs.filter((b) => b.ergoTree === tree).reduce((s, b) => s + BigInt(b.value), 0n));
      const tokens = (bs) => [...bs.filter((b) => b.ergoTree === tree).flatMap((b) => b.assets ?? []).reduce((m, t) => m.set(t.tokenId, (m.get(t.tokenId) ?? 0n) + BigInt(t.amount)), new Map())]
        .map(([tokenId, amount]) => ({ tokenId, amount: String(amount), name: null, decimals: null }));
      const confirmed = [...boxes.values()].filter((b) => !spent.has(b.boxId));
      return { confirmed: { nanoErgs: sum(confirmed), tokens: tokens(confirmed) }, unconfirmed: { nanoErgs: sum(poolOutputs()), tokens: tokens(poolOutputs()) } };
    },
    "GET /test/height": (_, q) => ((height = Number(q.get("h"))), {}), // test-only: move the chain (PHP tests)
    "POST /transactions": (_, q, body) => {
      const tx = JSON.parse(body);
      const taken = poolSpent();
      const double = tx.inputs.find((i) => !findBox(i.boxId) || taken.has(i.boxId));
      if (double) return { status: 400, body: { error: 400, reason: `input ${double.boxId} missing or already spent` } };
      const ok = node.verify(tx);
      if (!ok.every(Boolean)) return { status: 400, body: { error: 400, reason: `script/proof failed for inputs: ${ok}` } };
      mempool.push(tx);
      return tx.id;
    },
  };

  const server = http.createServer((req, res) => {
    let body = "";
    req.on("data", (c) => (body += c));
    req.on("end", () => {
      const url = new URL(req.url, "http://x");
      // "/utxo/withPool/byId/<id>" -> route "GET /utxo/withPool/byId" with param <id>
      const m = url.pathname.match(/^(.*?)(?:\/([0-9a-f]{64}))?$/);
      const route = routes[`${req.method} ${m[1]}`];
      const r = route?.(m[2], url.searchParams, body);
      res.setHeader("content-type", "application/json");
      if (r?.status) { res.statusCode = r.status; return res.end(emit(r.body)); }
      if (r === undefined || r === false) { res.statusCode = 404; return res.end(emit({ error: 404, reason: "not-found" })); }
      res.end(emit(r));
    });
  });
  await new Promise((ok) => server.listen(0, ok));
  node.url = `http://127.0.0.1:${server.address().port}`;
  return node;
}
