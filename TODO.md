# TODO

Cập nhật: 2026-12-02

## Nên làm

- [ ] **Git**: `git init`, `.gitignore` (`node_modules`, `dist`, `.wallet-*`), commit đầu tiên. Hiện chưa có lịch sử thay đổi.
- [ ] **Chạy thử bản Linux**: `dist/ergo-wallet-linux-x64` / `-linux-arm64` chưa từng chạy (Docker daemon tắt). Bật Docker hoặc copy lên server rồi `./ergo-wallet-linux-x64 status <txId>`.
- [ ] **Mnemonic trong app PHP**: mã hoá khi lưu DB (phía app, không thuộc CLI).

## Tuỳ nhu cầu

- [ ] **Ký contract OR/AND, multisig**: Fleet `Prover` chỉ ký một khoá đơn. Cần khi contract rút gọn thành nhiều key (vd. người thắng HeadsOrTails rút sau `gameEnd`, xem test F trong `test-headsortails.mjs`). Hướng: prover của sigmastate-js (đã có trong project), cần 10 block header thật từ node.
- [ ] **Gửi token trên mainnet**: đã có test offline, chưa thử thật (ví test không có token).

## Dọn dẹp

- [ ] **Ví test mainnet** (`.wallet-mainnet-test.json`) còn ~0.0107 ERG (index 0 + index 1): rút về ví thật rồi xoá file.

## Đã xong

- [x] CLI Fleet SDK: `new`, `address`, `balance`, `status`, `compile`, `send` (ERG, token, `--box`, `--reg`, `--box-last`, `--dry-run`)
- [x] Backend node `sv1.erg.vn` thay explorer: mempool-aware (gửi liên tiếp không chờ block, box chưa xác nhận dùng được), phân trang box
- [x] Số > 2^53 (token amount) giữ nguyên khi parse JSON từ node
- [x] PHP: `Ergo\Wallet` (wrapper, `toNano`/`fromNano`, `blake2b256`), `example/HeadsOrTails.php`
- [x] Contract đã chạy trên mainnet: TimeLock, PinLock, HeadsOrTails (một ván đầy đủ), gửi nối tiếp qua mempool
- [x] Test (không cần mạng): `test.mjs`, PHPUnit (`php/tests`), `test-headsortails.mjs` với `fake-node.mjs` (mempool + xác minh sigmastate)
- [x] `status` kèm input của tx (`--box` / `$inputs`): `dropped` (gửi lại an toàn) / `conflict` (+ `spentBy`)
- [x] `Ergo\Register` (PHP): mã hoá/giải mã register (Boolean, Byte, Short, Int, Long, Coll[Byte], GroupElement, SigmaProp 1 khoá), khớp Fleet; `Ergo\Wallet::publicKey()`
- [x] **Node dự phòng**: `ERGO_NODE_URL` nhận nhiều URL (dấu phẩy), node chết / timeout / 5xx thì chuyển node kế (CLI + PHP)
- [x] `Ergo\Node` (PHP, curl): đọc node không cần CLI; `Ergo\Wallet::boxes/balance/status` dùng nó
- [x] `build --sign`: tx nhiều bên (spec JSON qua stdin, chỉ ký input P2PK của ví mình), PHP `Ergo\Wallet::build()`; ErgoFlip dùng thay `bin/house-offer.mjs`
- [x] Build 1 file bằng Bun: `npm run build`, `npm run build:linux`, `npm run test:bin`
- [x] API v2: namespace `Ergo\` (bỏ tên cũ), HeadsOrTails chuyển sang `example/`, exception thống nhất (`InvalidArgumentException` / `WalletError` / `NodeError` + `$reason`), số tiền trả ra là string, kiểm tra network, `Wallet::create()`, `addressInfo()` PHP thuần, hằng số `Node::*`, register `bool:`/`byte:`/`short:`
- [x] Mint/burn token (EIP-4), `--ext` (context variable, getVar), `--data-box`, `sign-message`/`verify-message`, `address-info`, `min-value` (CLI + PHP)
- [x] `new` dùng CSPRNG (`crypto.getRandomValues`), tối thiểu 128 bit; `--strength` sai báo lỗi rõ ràng
