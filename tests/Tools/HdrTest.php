<?php

namespace Darkroom\Tests\Tools;

use Darkroom\Format;
use Darkroom\Options;
use Darkroom\Plan;
use Darkroom\Source;
use Darkroom\Tests\TestCase;
use Darkroom\Tools\Hdr;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(Hdr::class)]
class HdrTest extends TestCase
{
	protected const string FIXTURES = __DIR__ . '/../fixtures';

	public static function fromProvider(): array
	{
		return [
			'pq'          => ['png/pq.png', Hdr::PQ, 9, 1000.0],
			'hlg'         => ['png/hlg.png', Hdr::HLG, 9, 1000.0],
			'no metadata' => ['heif/hdr.avif', Hdr::PQ, 9, 1000.0],
		];
	}

	#[DataProvider('fromProvider')]
	public function testFrom(
		string $file,
		int $transfer,
		int $primaries,
		float $peak
	): void {
		$source  = new Source(static::FIXTURES . '/' . $file);
		$options = new Options(format: Format::Jpeg);
		$plan    = Plan::for($source, $options);

		$hdr = Hdr::from($plan);

		$this->assertSame($transfer, $hdr->transfer);
		$this->assertSame($primaries, $hdr->primaries);
		$this->assertSame($peak, $hdr->peak);
	}

	public function testFromKept(): void
	{
		$source  = new Source(static::FIXTURES . '/png/pq.png');
		$options = new Options(format: Format::Avif);
		$plan    = Plan::for($source, $options);

		$hdr = Hdr::from($plan);

		$this->assertNull($hdr);
	}

	public function testFromSdr(): void
	{
		$source  = new Source(static::FIXTURES . '/png/16-bit.png');
		$options = new Options(format: Format::Jpeg);
		$plan    = Plan::for($source, $options);

		$hdr = Hdr::from($plan);

		$this->assertNull($hdr);
	}

	public function testGain(): void
	{
		$hdr    = new Hdr(Hdr::PQ, 1, 1000.0);
		$matrix = $hdr->matrix();
		$factor = array_sum($matrix[0]);
		$values = [];

		foreach ([100, 203, 500, 1000, 4000] as $nits) {
			$light    = $nits / 10000;
			$gain     = $hdr->gain($light);
			$linear   = min($light * $gain * $factor, 1.0);
			$values[] = (int)round(255 * (1.055 * $linear ** (1 / 2.4) - 0.055));
		}

		// as browsers and macOS show PQ gray on SDR screens
		$this->assertSame([136, 188, 232, 255, 255], $values);
	}

	public function testGainEnds(): void
	{
		$hdr = new Hdr(Hdr::PQ, 9, 1000.0);

		$black = $hdr->gain(0.0);
		$white = $hdr->gain(0.0203);
		$peak  = $hdr->gain(0.1);
		$above = $hdr->gain(0.4);

		// none up to reference white, then the ratios
		// of the channels kept from the peak on
		$this->assertSame(1.0, $black);
		$this->assertEqualsWithDelta(1.0, $white, 1e-9);
		$this->assertEqualsWithDelta(0.1 * $peak, 0.4 * $above, 1e-12);
	}

	public static function kneeProvider(): array
	{
		return [
			'pq'               => [Hdr::PQ, null, 1000.0, 0.5],
			'pq, brighter'     => [Hdr::PQ, 4000.0, 4000.0, 0.5],
			'pq, darker'       => [Hdr::PQ, 703.0, 703.0, 0.6105],
			'pq, white'        => [Hdr::PQ, 203.0, 203.0, 1.0],
			'pq, below white'  => [Hdr::PQ, 100.0, 203.0, 1.0],
			'pq, above signal' => [Hdr::PQ, 20000.0, 10000.0, 0.5],
			'hlg'              => [Hdr::HLG, 4000.0, 1000.0, 0.5],
		];
	}

	#[DataProvider('kneeProvider')]
	public function testKnee(
		int $transfer,
		float|null $peak,
		float $clamped,
		float $knee
	): void {
		$hdr = new Hdr($transfer, 9, $peak);

		$this->assertSame($clamped, $hdr->peak);
		$this->assertEqualsWithDelta($knee, $hdr->knee, 1e-4);
	}

	public function testLight(): void
	{
		$pq  = new Hdr(Hdr::PQ, 9);
		$hlg = new Hdr(Hdr::HLG, 9);

		$pqs  = array_map($pq->light(...), [0.0, 0.58069, 1.0]);
		$hlgs = array_map($hlg->light(...), [0.0, 0.25, 0.5, 1.0]);

		// 203 cd/m² as a share of 10000 cd/m², and HLG's scene light
		$this->assertEqualsWithDelta([0.0, 0.0203, 1.0], $pqs, 1e-5);
		$this->assertEqualsWithDelta([0.0, 1 / 48, 1 / 12, 1.0], $hlgs, 1e-6);
	}

	public function testLuma(): void
	{
		$pq  = new Hdr(Hdr::PQ, 9);
		$hlg = new Hdr(Hdr::HLG, 9);
		$p3  = new Hdr(Hdr::HLG, 12);

		$none   = $pq->luma();
		$bt2020 = $hlg->luma();
		$wide   = $p3->luma();

		$this->assertNull($none);
		$this->assertEqualsWithDelta([0.2627, 0.6780, 0.0593], $bt2020, 1e-4);
		$this->assertEqualsWithDelta([0.2290, 0.6917, 0.0793], $wide, 1e-4);
	}

	public function testMatrix(): void
	{
		$bt709   = new Hdr(Hdr::PQ, 1, 1000.0);
		$bt2020  = new Hdr(Hdr::PQ, 9, 1000.0);
		$unknown = new Hdr(Hdr::PQ, 2, 1000.0);
		$factor  = 0.5 * 10000 / 203;

		$identity = [[$factor, 0.0, 0.0], [0.0, $factor, 0.0], [0.0, 0.0, $factor]];
		$expected = [
			[1.6605 * $factor, -0.5876 * $factor, -0.0728 * $factor],
			[-0.1246 * $factor, 1.1329 * $factor, -0.0083 * $factor],
			[-0.0182 * $factor, -0.1006 * $factor, 1.1187 * $factor],
		];

		$same     = $bt709->matrix();
		$wide     = $bt2020->matrix();
		$fallback = $unknown->matrix();

		$this->assertEqualsWithDelta($identity, $same, 1e-9);
		$this->assertEqualsWithDelta($expected, $wide, 1e-3 * $factor);
		$this->assertSame($wide, $fallback);
	}

	public function testMatrixGray(): void
	{
		$factor = 0.5 * 10000 / 203;

		foreach ([1, 9, 12] as $primaries) {
			$hdr    = new Hdr(Hdr::PQ, $primaries, 1000.0);
			$matrix = $hdr->matrix();
			$sums   = array_map(array_sum(...), $matrix);

			// white stays white
			$this->assertEqualsWithDelta([$factor, $factor, $factor], $sums, 1e-9);
		}
	}

	public function testTables(): void
	{
		$hdr = new Hdr(Hdr::PQ, 9, 1000.0);

		$tables = $hdr->tables();

		$this->assertCount(Hdr::STEPS, $tables['light']);
		$this->assertCount(Hdr::STEPS, $tables['gain']);
		$this->assertSame(0.0, $tables['light'][0]);
		$this->assertEqualsWithDelta(1.0, $tables['light'][Hdr::STEPS - 1], 1e-9);
		$this->assertSame(1.0, $tables['gain'][0]);
		$this->assertEqualsWithDelta(203 / 5000, $tables['gain'][Hdr::STEPS - 1], 1e-9);
	}
}
