# ergo-wallet-cli

CLI ví Ergo dựng trên [Fleet SDK](https://github.com/fleet-sdk/fleet), làm ra để app PHP gọi lại.
Mỗi lệnh in **một object JSON** ra stdout. Khi lỗi: `{"error":"..."}` và exit code `1`.

## Cài đặt

Cần Node >= 18.

```bash
npm install
npm test        # toàn bộ test (không cần mạng):
                #   test.mjs                 CLI: gửi ERG/token, contract timelock/pinlock, mempool, status (node giả: fake-node.mjs)
                #   php/test-ergowallet.php  PHP: đổi đơn vị + ErgoWallet (CLI giả, kiểm tham số/env/lỗi)
                #   test-headsortails.mjs    HeadsOrTails qua CLI và qua php/HeadsOrTails.php, xác minh bằng sigmastate
```

## Build thành 1 file chạy được (không cần Node trên server)

Cần [Bun](https://bun.sh) trên máy build. File chứa sẵn runtime + toàn bộ thư viện (cả compiler), giống fat jar.

```bash
npm run build          # dist/ergo-wallet               (máy đang dùng, ~74MB)
npm run build:linux    # dist/ergo-wallet-linux-x64 / -linux-arm64 (~93MB, build chéo từ Mac được)
npm run test:bin       # chạy toàn bộ test với file đã build
```

Copy file sang server, `chmod +x`, rồi dùng thay cho `node ergo-wallet.mjs`. Từ PHP:
`new ErgoWallet('/opt/ergo/ergo-wallet-linux-x64', ...)`: đường dẫn không có đuôi (hoặc `.exe`) được chạy trực tiếp.

Bản Linux cần glibc (Debian/Ubuntu/RHEL). Alpine (musl) phải build với `--target=bun-linux-x64-musl`.

## Biến môi trường

| Biến | Ý nghĩa | Mặc định |
|---|---|---|
| `ERGO_MNEMONIC` | Seed phrase (bắt buộc cho `address`, `send`) | — |
| `ERGO_PASSPHRASE` | Passphrase BIP39 (nếu có) | rỗng |
| `ERGO_NETWORK` | `mainnet` hoặc `testnet` | `mainnet` |
| `ERGO_NODE_URL` | URL node Ergo có bật chỉ mục (`isExplorer=true`, cần cho truy vấn box theo địa chỉ có tính mempool) | `https://sv1.erg.vn` (testnet: bắt buộc tự đặt) |

Mnemonic truyền qua env, **không** qua tham số dòng lệnh, vì tham số hiện ra trong `ps`.

## Lệnh

Mọi số tiền tính bằng **nanoERG** (1 ERG = 1 000 000 000).

```bash
# Tạo ví mới (15 từ). --strength 256 để có 24 từ
node ergo-wallet.mjs new
# {"mnemonic":"...","address":"9f..."}

# Lấy địa chỉ theo index (path m/44'/429'/0'/0/i, giống Nautilus)
ERGO_MNEMONIC="..." node ergo-wallet.mjs address --index 0 --count 3
# {"addresses":[{"index":0,"address":"9h..."}, ...]}

# Số dư đã xác nhận (+ phần đang chờ trong mempool)
node ergo-wallet.mjs balance 9hY16vzHmmfyVBwKeFGHvb2bMFsG94A1u7To1QWtUokACyFVENQ
# {"address":"9h...","nanoErgs":123,"tokens":[{"tokenId":"...","amount":1,"name":"...","decimals":0}],"unconfirmed":{"nanoErgs":0,"tokens":[]}}

# Box chưa tiêu của một địa chỉ (ví hoặc contract), theo góc nhìn mempool: có output chưa xác nhận, bỏ box đang bị tx chờ tiêu
node ergo-wallet.mjs boxes 9h...
# {"address":"9h...","boxes":[{"boxId":"...","value":1000000,"ergoTree":"...","assets":[...],"additionalRegisters":{...},...}]}

# Trạng thái tx: confirmed (kèm height, confirmations) | pending (trong mempool) | not_found (chưa gửi hoặc bị loại khỏi mempool)
node ergo-wallet.mjs status <txId>
# {"txId":"...","status":"confirmed","height":1927237,"confirmations":15}
# confirmations = số block SAU block chứa tx (0 = vừa vào block). Đã vào block hay chưa: xem status, không xem confirmations.

# Gửi ERG từ địa chỉ index 0. --fee mặc định 1100000 (0.0011 ERG)
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to 9h... --amount 1000000000 [--fee 1100000] [--index 0] [--dry-run]
# {"from":"9h...","to":"9h...","amount":1000000000,"tokens":[],"boxes":[],"fee":1100000,"toBoxId":"...","outputBoxIds":["...","...","..."],"txId":"..."}
# toBoxId là output --to (dùng để theo dõi box contract vừa tạo); null khi sweep (không có --to)
```

**Thứ tự output** (Fleet SDK 0.12): `[0]` output `--to` → `[1]` phí → `[2..]` tiền thừa về ví gửi (không có nếu vừa khít).
Đã ký thì thứ tự cố định (boxId tính từ txId + vị trí). Contract kiểu `OUTPUTS(0)` dựa vào việc `--to` luôn ở `[0]`.
Thứ tự này là của Fleet, có thể đổi khi nâng Fleet và build lại binary, nên muốn lấy box contract thì dùng `toBoxId` (tìm theo ergoTree), đừng dùng `outputBoxIds[0]`.

```bash
# Gửi hết: mọi box của địa chỉ (ERG trừ phí + toàn bộ token) sang --to. Không kèm --amount/--token/--box/--reg.
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to 9h... --all [--fee 1100000] [--index 0] [--dry-run]
# amount = tổng ERG đã chuyển tới --to

# Gửi token: --token <tokenId>:<số lượng>, lặp lại được nhiều lần.
# Không có --amount thì box nhận kèm 1000000 nanoERG (mức tối thiểu một box phải có).
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to 9h... --token 03faf2...:100 --token 0cd8c9...:5
# {"from":"9h...","to":"9h...","amount":1000000,"tokens":[{"tokenId":"03faf2...","amount":100}],"fee":1100000,"txId":"..."}
```

## Contract (ErgoScript)

```bash
# Biên dịch contract -> ergoTree + địa chỉ P2S. --const name=<kiểu>:<giá trị>, lặp lại được.
# Kiểu: int, long, pk (địa chỉ hoặc pubkey hex 33 byte), bytes (hex), hex (constant đã serialize)
node ergo-wallet.mjs compile --script "ownerPK && HEIGHT > deadline" \
  --const ownerPK=pk:9h... --const deadline=int:1500000
# {"ergoTree":"1932...","address":"NUtT..."}

# Deposit: gửi vào địa chỉ contract như gửi bình thường
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to NUtT... --amount 10000000

# Withdraw: --box <boxId> (lặp lại được) bắt buộc dùng box đó làm input.
# Không có --to: rút hết về địa chỉ của mình. Có --to + --amount: gửi đi, tiền thừa về mình.
# Box của ví được thêm vào nếu cần để trả phí.
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --box <boxId>
```

### Register (R4–R9)

`--reg R4=<kiểu>:<giá trị>` (lặp lại được, cùng kiểu với `--const`) đặt register cho output `--to`.
Output `--to` luôn là `OUTPUTS(0)`. Register phải liền nhau từ R4 (có R5 thì phải có R4).

Ví dụ contract PinLock `sigmaProp(SELF.R4[Coll[Byte]].get == blake2b256(OUTPUTS(0).R4[Coll[Byte]].get))`:

```bash
# Deposit: R4 = blake2b256(pin). PIN được hiểu là hex: "1234" = 2 byte 0x12 0x34 (giống ví dụ Fleet)
HASH=$(php -r 'echo bin2hex(sodium_crypto_generichash(hex2bin("1234")));')
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --to <P2S PinLock> --amount 3000000 --reg R4=bytes:$HASH

# Withdraw: output đầu tiên về ví mình, R4 = pin
ERGO_MNEMONIC="..." node ergo-wallet.mjs send --box <boxId> --to <địa chỉ mình> --amount 1900000 --reg R4=bytes:1234
```

PinLock **không an toàn** cho tiền thật: hash nằm công khai trên chuỗi, PIN 4 số dò lại được ngay;
và khi tx withdraw vào mempool thì ai cũng thấy PIN và có thể chen tx khác lấy box trước.

### Ví dụ HeadsOrTails (2 người chơi)

Contract trong [ergo-fleet-sdk-example/HeadsOrTails](https://github.com/dungvn3000/ergo-fleet-sdk-example/tree/main/HeadsOrTails).
`P1`, `P2` là địa chỉ hai người chơi, `CHOICE` là hex của `"HEAD"`/`"TAIL"` (`bin2hex`), `SECRET` là hex của chuỗi bí mật.

```bash
# Compile (game script chỉ cần player2Pk; createGame cần đủ 4 hằng số)
node ergo-wallet.mjs compile --script "$GAME_SCRIPT" --const player2Pk=pk:$P2
node ergo-wallet.mjs compile --script "$CREATE_SCRIPT" --const player1Pk=pk:$P1 --const player2Pk=pk:$P2 \
  --const partyPrice=long:$PRICE --const gameEnd=int:$GAME_END

# 1. P1 tạo game: R4 = blake2b256(ergoTree game), R5 = blake2b256(SECRET ++ CHOICE)
send --index <P1> --to $CREATE_ADDR --amount $PRICE --reg R4=bytes:$GAME_HASH --reg R5=bytes:$ANSWER_HASH

# 2. P2 vào game: tiêu box createGame, output 0 là box game với R4..R8
send --index <P2> --box $CREATE_BOX --to $GAME_ADDR --amount $((2*PRICE)) \
  --reg R4=bytes:$P2_CHOICE --reg R5=bytes:$ANSWER_HASH --reg R6=pk:$P1 --reg R7=long:$PRICE --reg R8=int:$GAME_END

# 3. Người thắng rút (trước gameEnd): OUTPUTS(0).R4 = lựa chọn P1, R5 = SECRET
send --index <người thắng> --box $GAME_BOX --to <địa chỉ người thắng> --amount $((2*PRICE - 1100000)) \
  --reg R4=bytes:$CHOICE --reg R5=bytes:$SECRET

# Timeout: P1 lấy lại tiền nếu không ai vào (cần R4..R8 giả vì contract vẫn đọc chúng)
send --index <P1> --box $CREATE_BOX --to $P1 --amount $((PRICE - 1100000)) \
  --reg R4=bytes: --reg R5=bytes: --reg R6=pk:$P1 --reg R7=long:0 --reg R8=int:0
# Timeout: P2 lấy hết nếu P1 không công bố đáp án
send --index <P2> --box $GAME_BOX --to $P2 --amount $((2*PRICE - 1100000)) --reg R4=bytes: --reg R5=bytes:
```

`test-headsortails.mjs` chạy toàn bộ các nhánh trên qua CLI và kiểm tra từng input bằng bộ thông dịch sigmastate.

Bản PHP: `php/HeadsOrTails.php` gói các bước trên. App cần tự lưu `gameEnd`, secret và lựa chọn của P1 (giữ bí mật đến lúc rút),
và `outputBoxIds[0]` mà mỗi lệnh `send` trả về (box createGame, box game).

```php
require 'php/HeadsOrTails.php';
$game = new HeadsOrTails($wallet, $p1Address, $p2Address, price: 2000000, gameEnd: $height + 30);

$createBox = $game->create($p1Wallet, $secret, HeadsOrTails::HEAD)['outputBoxIds'][0];          // P1
$answer    = HeadsOrTails::answerHash($secret, HeadsOrTails::HEAD);                              // công khai, nằm ở R5
$gameBox   = $game->join($p2Wallet, $createBox, $answer, HeadsOrTails::TAIL)['outputBoxIds'][0]; // P2 (chờ createBox xác nhận)
$winner    = HeadsOrTails::winner(HeadsOrTails::HEAD, HeadsOrTails::TAIL);                       // 1
$game->withdraw($winner === 1 ? $p1Wallet : $p2Wallet, $winner, $gameBox, HeadsOrTails::HEAD, $secret);
// hết giờ: $game->refund($p1Wallet, $createBox) / $game->claimTimeout($p2Wallet, $gameBox)
```

Các bước nối tiếp được qua mempool, không bắt buộc chờ block. Dùng `$wallet->status($txId)` để biết tx đã vào block chưa.

**Giới hạn:** người thắng phải rút **trước** `gameEnd`. Sau `gameEnd`, cả nhánh timeout lẫn nhánh thắng đều đúng,
contract rút gọn thành `player2Pk || người thắng` (phép OR), mà Fleet `Prover` chỉ ký được một khóa đơn. Tx sẽ bị từ chối.

`send` ký mọi input bằng **một** key (`--index`). Cách này chạy được với contract mà khi đến lúc
tiêu thì chỉ còn đòi chữ ký của key đó, ví dụ `ownerPK && HEIGHT > deadline` sau deadline.
CLI **không** chạy script để kiểm tra điều kiện: ký sớm hoặc dùng contract cần multisig / `getVar`
thì tx vẫn được tạo nhưng node sẽ từ chối.

`boxId` của box contract là `toBoxId` mà lệnh `send` deposit trả về.

Thứ tự input: mặc định box `--box` đứng **đầu** (nhiều contract kiểm tra `INPUTS(0)`).
Contract đọc `INPUTS(INPUTS.size-1)` (như HeadsOrTails) thì thêm `--box-last` để box đó đứng **cuối**
khi CLI phải thêm box ví để trả phí.

Số lượng token là đơn vị gốc, chưa chia `decimals`: token có `decimals: 2` thì gửi 1.5 token là `150`.

`--dry-run` build và ký tx nhưng không gửi lên mạng; kết quả có thêm `tx` (tx đã ký).

**Mempool:** `send` thấy box như mempool thấy: box đang bị tx chờ tiêu thì bỏ qua, output chưa xác nhận thì dùng được
(kể cả qua `--box`). Gửi liên tiếp không cần chờ block; tx sau dùng tiền thừa chưa xác nhận của tx trước.
Box truyền qua `--box` mà đang bị tx khác chờ tiêu sẽ báo lỗi `being spent by pending tx`.
Tiền thừa trả về chính địa chỉ gửi. Token trong các box đầu vào được giữ nguyên ở phần tiền thừa.

## Dùng từ PHP

```php
require 'php/ErgoWallet.php';

$w = new ErgoWallet('/path/to/ergo-wallet.mjs', mnemonic: $mnemonic, network: 'testnet', nodeUrl: 'http://127.0.0.1:9052');
// nodeUrl bỏ trống = env ERGO_NODE_URL, không có thì mainnet dùng https://sv1.erg.vn (testnet bắt buộc)

// Ví mới: sinh mnemonic và gán vào chính $w (ghi đè mnemonic cũ nếu có). Nhớ lưu $w->mnemonic().
// $w = new ErgoWallet('/path/to/ergo-wallet.mjs', network: 'testnet');
// $w->newWallet();                         // 15 chữ; newWallet(12|18|21|24) cho số chữ khác
// $w->mnemonic();                            // '15 từ ...'

$w->addresses(0, 1);                          // [['index'=>0,'address'=>'3W...']]
$w->balance('3W...');                         // ['nanoErgs'=>..., 'tokens'=>[...]]
ErgoWallet::isValidAddress('9h...');           // true/false, kiểm tra offline (checksum + mainnet); testnet: isValidAddress($a, 'testnet')
$w->boxes('3W...');                           // [['boxId'=>..., 'value'=>..., 'assets'=>[...], ...], ...] box chưa tiêu
$w->status($txId);                            // ['status'=>'confirmed'|'pending'|'not_found', 'height'=>..., 'confirmations'=>...]
$tx = $w->send('3W...', '1000000000');        // ['txId'=>...]
$w->send('3W...', null, tokens: ['03faf2...' => '100']);   // chỉ gửi token
$w->send('3W...', '1000000000', dryRun: true);
$w->sendAll('3W...');                         // gửi hết ERG (trừ phí) + mọi token của địa chỉ index 0

// Contract time-lock
$c = $w->compile('ownerPK && HEIGHT > deadline', ['ownerPK' => 'pk:3W...', 'deadline' => 'int:1500000']);
$dep = $w->send($c['address'], '10000000');   // deposit
$boxId = $dep['toBoxId'];                     // box nằm trong contract, lưu lại để withdraw
$w->send(null, null, boxes: [$boxId]);        // withdraw về ví mình (sau khi HEIGHT > deadline)

// Contract PinLock
$hash = ErgoWallet::blake2b256(hex2bin($pin));
$boxId = $w->send($pinLockAddress, '3000000', regs: ['R4' => "bytes:$hash"])['toBoxId'];  // deposit
$w->send($myAddress, '1900000', boxes: [$boxId], regs: ['R4' => "bytes:$pin"]);           // withdraw
```

Đổi đơn vị (tính trên chuỗi, không dùng float nên không sai số):

```php
ErgoWallet::toNano('1.5');          // '1500000000'
ErgoWallet::fromNano('1100000');    // '0.0011'
ErgoWallet::toNano('1.5', 2);       // '150'  (token có decimals = 2)
ErgoWallet::fromNano($b['nanoErgs']);
ErgoWallet::blake2b256('abc');      // hex, = blake2b256() trong ErgoScript; input hex thì truyền hex2bin($hex)

$w->send($to, ErgoWallet::toNano('0.5'));
```

Truyền số lẻ hơn mức cho phép (ví dụ `'0.0000000001'` ERG) sẽ ném `InvalidArgumentException`, không tự làm tròn.

Lỗi được ném ra thành `RuntimeException`. JSON được decode với `JSON_BIGINT_AS_STRING`
nên số lớn hơn `PHP_INT_MAX` trả về dạng chuỗi.

## Giới hạn hiện tại

- `send` chỉ dùng box của một địa chỉ (theo `--index`).
- Ký bằng một key: contract rút gọn thành OR/AND nhiều key (multisig, HeadsOrTails sau `gameEnd`) chưa ký được.
- `status` = `not_found` không phân biệt "chưa từng gửi" với "đã bị loại khỏi mempool".
