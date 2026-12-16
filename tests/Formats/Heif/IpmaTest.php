<?php

namespace Darkroom\Tests\Formats\Heif;

use Darkroom\Formats\Heif\Ipma;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(Ipma::class)]
class IpmaTest extends HeifTestCase
{
	public static function fromProvider(): array
	{
		return [
			'version 0'       => [0, 0, [1 => [1, 0x82], 2 => [3]]],
			'version 1'       => [1, 0, [70_000 => [1, 2]]],
			'16-bit indexes'  => [0, 1, [1 => [1, 0x8102], 2 => []]],
			'no associations' => [0, 0, []],
		];
	}

	#[DataProvider('fromProvider')]
	public function testFrom(int $version, int $flags, array $items): void
	{
		$box = self::ipma($items, $version, $flags);

		$ipma = Ipma::from(substr($box, 8));

		$this->assertSame($version, $ipma->version);
		$this->assertSame($flags, $ipma->flags);
		$this->assertSame($items, $ipma->items);
		$this->assertSame($box, $ipma->box());
	}

	public function testFromCutOff(): void
	{
		$box = self::ipma([1 => [1, 2], 2 => [3]]);

		for ($length = 8; $length < strlen($box); $length++) {
			$data = substr($box, 8, $length - 8);

			$ipma = Ipma::from($data);

			$this->assertNull($ipma, 'Cut off at ' . $length);
		}
	}

	public function testIndexes(): void
	{
		$narrow = new Ipma(0, 0, [1 => [1, 0x82]]);
		$wide   = new Ipma(0, 1, [1 => [1, 0x8102]]);

		// without the bit that marks essential properties
		$this->assertSame([1, 2], $narrow->indexes(1));
		$this->assertSame([1, 0x102], $wide->indexes(1));
		$this->assertSame([], $narrow->indexes(2));
		$this->assertSame(0x7F, $narrow->most());
		$this->assertSame(0x7FFF, $wide->most());
	}

	public function testWith(): void
	{
		$ipma = new Ipma(0, 0, [1 => [1], 2 => [2]]);

		$added  = $ipma->with(1, 3);
		$before = $ipma->with(1, 3, 0);
		$new    = $ipma->with(3, 1);

		$this->assertSame([1 => [1, 3], 2 => [2]], $added->items);
		$this->assertSame([1 => [3, 1], 2 => [2]], $before->items);
		$this->assertSame([1 => [1], 2 => [2], 3 => [1]], $new->items);
		$this->assertSame([1 => [1], 2 => [2]], $ipma->items);
	}
}
