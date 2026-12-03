<?php
// Pre-namespace class names (ergo_php < 2), kept as aliases of the Ergo\ classes: same classes, type hints still match.
foreach (['ErgoWallet' => Ergo\Wallet::class, 'ErgoNode' => Ergo\Node::class, 'ErgoRegister' => Ergo\Register::class, 'ErgoWalletError' => Ergo\WalletError::class] as $old => $new) {
    if (!class_exists($old, false)) class_alias($new, $old);
}
