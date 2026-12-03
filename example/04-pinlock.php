<?php
// Registers: a box that opens for whoever reveals a pin. R4 holds blake2b256(pin); the spender puts the pin in OUTPUTS(0).R4.
require __DIR__ . '/bootstrap.php';

use Ergo\Register;
use Ergo\Wallet;

$w = wallet();
$me = address(0);
$pin = bin2hex('1234'); // Coll[Byte] values are hex

$contract = $w->compile('sigmaProp(SELF.R4[Coll[Byte]].get == blake2b256(OUTPUTS(0).R4[Coll[Byte]].get))');
$box = $w->send($contract['address'], '3000000', registers: ['R4' => 'bytes:' . Wallet::blake2b256(hex2bin($pin))])['toBoxId'];
show('locked box', $box);

// Read the register back from the node and decode it
$r4 = $w->node()->get("/utxo/withPool/byId/$box")['additionalRegisters']['R4'];
show('R4 on chain', Register::decode($r4));

// Register values: 'type:value' strings, or serialized hex from Register (same bytes)
show('byte:1 = ', Register::byte(1));
show('int:7 = ', Register::int(7));
show('pk = ', Register::sigmaProp($me, network()));

// Spend it: the pin goes in R4 of the first output (3 ERG-cents minus the fee)
$tx = $w->send($me, '1900000', inputs: [$box], registers: ['R4' => "bytes:$pin"]);
show('opened in tx', $tx['txId']);
