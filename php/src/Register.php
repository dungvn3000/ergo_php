<?php

namespace Ergo;

use InvalidArgumentException;

/**
 * Box register values <-> serialized constants (hex), as a box's additionalRegisters hold them. Offline, no CLI.
 * Encoders give what send()/build() take as 'hex:<...>' and what node boxes show; decode() reads a node box register.
 * Types: Boolean, Byte, Short, Int, Long, Coll[Byte], GroupElement, SigmaProp (a single public key).
 */
final class Register
{
    public static function bool(bool $v): string { return '01' . ($v ? '01' : '00'); }

    public static function byte(int $v): string { return '02' . sprintf('%02x', self::range($v, 8) & 0xff); }

    public static function short(int $v): string { return '03' . self::vlq(self::zigzag32(self::range($v, 16))); }

    public static function int(int $v): string { return '04' . self::vlq(self::zigzag32(self::range($v, 32))); }

    public static function long(int $v): string { return '05' . self::vlq(($v << 1) ^ ($v >> 63)); }

    /** Coll[Byte] from hex ('' = empty). For text: bytes(bin2hex($text)). */
    public static function bytes(string $hex): string
    {
        if (strlen($hex) % 2 || !ctype_xdigit($hex) && $hex !== '') throw new InvalidArgumentException("bytes expects hex, got: $hex");
        return '0e' . self::vlq(strlen($hex) / 2) . strtolower($hex);
    }

    public static function groupElement(string $pubKeyHex): string { return '07' . self::pubKey($pubKeyHex); }

    /** SigmaProp of one key: a P2PK address of $network, or a 33-byte compressed public key (hex). */
    public static function sigmaProp(string $addressOrPubKey, string $network = Network::MAINNET): string
    {
        $pk = Wallet::publicKey($addressOrPubKey, $network) ?? $addressOrPubKey;
        return '08cd' . self::pubKey($pk);
    }

    /**
     * Serialized register -> ['type' => 'Byte'|..., 'value' => int|bool|string]: Coll[Byte] as hex, GroupElement and
     * SigmaProp as the public key hex. Takes a node register either as hex or as {serializedValue, ...}.
     * Throws InvalidArgumentException on bad hex, an unsupported type or trailing bytes (e.g. a box someone crafted).
     */
    public static function decode(string|array $register): array
    {
        $hex = is_array($register) ? (string) ($register['serializedValue'] ?? '') : $register;
        if ($hex === '' || strlen($hex) % 2 || !ctype_xdigit($hex)) throw new InvalidArgumentException("not a serialized register: $hex");
        $bin = hex2bin($hex);
        $pos = 1;
        $take = function (int $n) use ($bin, &$pos): string {
            if ($n < 0 || $pos + $n > strlen($bin)) throw new InvalidArgumentException('register too short'); // n < 0: a VLQ length with the sign bit
            $s = substr($bin, $pos, $n);
            $pos += $n;
            return $s;
        };
        $vlq = function () use ($take): int {
            for ($v = 0, $shift = 0; ; $shift += 7) {
                if ($shift > 63) throw new InvalidArgumentException('VLQ too long');
                $b = ord($take(1));
                $v |= ($b & 0x7f) << $shift;
                if (!($b & 0x80)) return $v;
            }
        };
        $unzig = fn (int $z) => (($z >> 1) & PHP_INT_MAX) ^ -($z & 1);
        // zigzag32 as sigmastate writes it: 32 bits, or their sign extension to 64 (10-byte form); anything else is not an Int
        $unzig32 = function (int $z): int {
            $hi = $z >> 32;
            if (!($hi === 0 || ($hi === -1 && ($z & 0x80000000)))) throw new InvalidArgumentException('VLQ too long for a 32-bit value');
            return (($z & 0xffffffff) >> 1) ^ -($z & 1);
        };
        [$type, $value] = match (ord($bin[0])) {
            0x01 => ['Boolean', match (ord($take(1))) { 0 => false, 1 => true, default => throw new InvalidArgumentException('bad Boolean') }],
            0x02 => ['Byte', (ord($take(1)) ^ 0x80) - 0x80],
            0x03 => ['Short', $unzig32($vlq())],
            0x04 => ['Int', $unzig32($vlq())],
            0x05 => ['Long', $unzig($vlq())],
            0x0e => ['Coll[Byte]', bin2hex($take($vlq()))],
            0x07 => ['GroupElement', bin2hex($take(33))],
            0x08 => ord($take(1)) === 0xcd ? ['SigmaProp', bin2hex($take(33))] : throw new InvalidArgumentException('only single-key SigmaProp is supported'),
            default => throw new InvalidArgumentException(sprintf('unsupported register type 0x%02x', ord($bin[0]))),
        };
        if ($pos !== strlen($bin)) throw new InvalidArgumentException('trailing bytes in register');
        return ['type' => $type, 'value' => $value];
    }

    private static function range(int $v, int $bits): int
    {
        $max = (1 << ($bits - 1)) - 1;
        if ($v < -$max - 1 || $v > $max) throw new InvalidArgumentException("$v does not fit in $bits bits");
        return $v;
    }

    private static function pubKey(string $hex): string
    {
        if (!preg_match('/^0[23][0-9a-fA-F]{64}$/', $hex)) throw new InvalidArgumentException("expected a P2PK address or a 33-byte public key, got: $hex");
        return strtolower($hex);
    }

    /** ZigZag in 32 bits, sign-extended to 64 like sigmastate (encodeZigZagInt returns an Int widened to Long). */
    private static function zigzag32(int $v): int
    {
        $z = (($v << 1) ^ ($v >> 31)) & 0xffffffff;
        return $z & 0x80000000 ? $z - 0x100000000 : $z;
    }

    /** Unsigned LEB128 of a 64-bit pattern (PHP ints are signed: shift logically). */
    private static function vlq(int $v): string
    {
        $out = '';
        do {
            $b = $v & 0x7f;
            $v = ($v >> 7) & (PHP_INT_MAX >> 6);
            $out .= sprintf('%02x', $v ? $b | 0x80 : $b);
        } while ($v);
        return $out;
    }
}
