<?php
// HeadsOrTails game (ergo-fleet-sdk-example/HeadsOrTails) on top of Ergo\Wallet: an example, not part of the library.
// Choices are the raw strings "HEAD"/"TAIL"; secrets are raw strings. Hex conversion happens here.
// The app must store per game: gameEnd, player 1's secret + choice (until reveal), createBox, gameBox.
require_once __DIR__ . '/../php/autoload.php';

use Ergo\Wallet;

final class HeadsOrTails
{
    public const HEAD = 'HEAD';
    public const TAIL = 'TAIL';
    public const FEE = 1100000;

    public const GAME_SCRIPT = <<<'ES'
    {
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
    }
    ES;

    public const CREATE_SCRIPT = <<<'ES'
    {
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
    }
    ES;

    private ?array $contracts = null;

    /** $price in nanoERG; $gameEnd = block height after which timeouts apply (e.g. current height + 30). */
    public function __construct(
        private Wallet $compiler,   // any wallet instance, only used to compile
        private string $p1Address,
        private string $p2Address,
        private int $price,
        private int $gameEnd,
    ) {}

    /** blake2b256(secret ++ choice), what player 1 commits to. */
    public static function answerHash(string $secret, string $choice): string
    {
        return Wallet::blake2b256($secret . $choice);
    }

    /** 1 or 2: player 1 wins when the choices differ. */
    public static function winner(string $p1Choice, string $p2Choice): int
    {
        return $p1Choice !== $p2Choice ? 1 : 2;
    }

    /** ['game' => [ergoTree, address], 'create' => [ergoTree, address]] */
    public function contracts(): array
    {
        return $this->contracts ??= [
            'game' => $this->compiler->compile(self::GAME_SCRIPT, ['player2Pk' => "pk:$this->p2Address"]),
            'create' => $this->compiler->compile(self::CREATE_SCRIPT, [
                'player1Pk' => "pk:$this->p1Address",
                'player2Pk' => "pk:$this->p2Address",
                'partyPrice' => "long:$this->price",
                'gameEnd' => "int:$this->gameEnd",
            ]),
        ];
    }

    /** Player 1 opens the game. Keep $secret and $choice private until withdraw. Returns send result; createBox = outputBoxIds[0]. */
    public function create(Wallet $p1, string $secret, string $choice, int $index = 0): array
    {
        $c = $this->contracts();
        $gameHash = Wallet::blake2b256(hex2bin($c['game']['ergoTree']));
        return $p1->send($c['create']['address'], (string)$this->price, index: $index, registers: [
            'R4' => "bytes:$gameHash",
            'R5' => 'bytes:' . self::answerHash($secret, $choice),
        ]);
    }

    /** Player 2 joins by spending the create box. Returns send result; gameBox = outputBoxIds[0]. */
    public function join(Wallet $p2, string $createBox, string $answerHash, string $p2Choice, int $index = 0): array
    {
        return $p2->send($this->contracts()['game']['address'], (string)(2 * $this->price), index: $index, inputs: [$createBox], registers: [
            'R4' => 'bytes:' . bin2hex($p2Choice),
            'R5' => "bytes:$answerHash",
            'R6' => "pk:$this->p1Address",
            'R7' => "long:$this->price",
            'R8' => "int:$this->gameEnd",
        ]);
    }

    /**
     * Player 1 reveals; the winner takes the pot. Must happen BEFORE gameEnd: after it the contract reduces to an OR
     * of two keys, which the CLI's single-key signer cannot prove.
     */
    public function withdraw(Wallet $winner, int $winnerNo, string $gameBox, string $p1Choice, string $secret, int $index = 0): array
    {
        $to = $winnerNo === 1 ? $this->p1Address : $this->p2Address;
        // inputsLast: the game script reads INPUTS(INPUTS.size-1), so the game box must stay last if a wallet box is added
        return $winner->send($to, (string)(2 * $this->price - self::FEE), index: $index, inputs: [$gameBox], inputsLast: true, registers: [
            'R4' => 'bytes:' . bin2hex($p1Choice),
            'R5' => 'bytes:' . bin2hex($secret),
        ]);
    }

    /** After gameEnd, nobody joined: player 1 takes the stake back. Dummy R4..R8: the contract reads them in every branch. */
    public function refund(Wallet $p1, string $createBox, int $index = 0): array
    {
        return $p1->send($this->p1Address, (string)($this->price - self::FEE), index: $index, inputs: [$createBox], registers: [
            'R4' => 'bytes:', 'R5' => 'bytes:', 'R6' => "pk:$this->p1Address", 'R7' => 'long:0', 'R8' => 'int:0',
        ]);
    }

    /** After gameEnd, player 1 never revealed: player 2 takes the pot. */
    public function claimTimeout(Wallet $p2, string $gameBox, int $index = 0): array
    {
        return $p2->send($this->p2Address, (string)(2 * $this->price - self::FEE), index: $index, inputs: [$gameBox], inputsLast: true, registers: [
            'R4' => 'bytes:', 'R5' => 'bytes:',
        ]);
    }
}
