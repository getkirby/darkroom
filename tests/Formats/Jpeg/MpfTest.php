<?php

namespace Darkroom\Tests\Formats\Jpeg;

use Darkroom\Formats\Jpeg\Mpf;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(Mpf::class)]
class MpfTest extends JpegTestCase
{
	public function testData(): void
	{
		$images = [[5000, 0], [300, 4900], [200, 5200]];

		$data  = Mpf::data($images);
		$index = Mpf::from($data);

		$this->assertSame($images, $index?->images);
		$this->assertSame(strlen(self::index($images)), strlen($data));
	}

	public static function fromProvider(): array
	{
		return [
			'big endian'    => [false],
			'little endian' => [true],
		];
	}

	#[DataProvider('fromProvider')]
	public function testFrom(bool $little): void
	{
		$images = [[5000, 0], [300, 4900], [200, 5200]];
		$data   = self::index($images, $little);

		$index = Mpf::from($data);

		$this->assertSame($images, $index?->images);
	}

	public static function fromInvalidProvider(): array
	{
		$valid = self::index([[5000, 0], [300, 4900]]);

		return [
			'icc'         => ["ICC_PROFILE\0" . substr($valid, 4)],
			'byte order'  => ["MPF\0XX" . substr($valid, 6)],
			'no list'     => [self::index([[5000, 0], [300, 4900]], tag: 0xB001)],
			'empty list'  => [self::index([])],
			'cut entries' => [substr($valid, 0, 30)],
			'overlapping' => [self::index([[5000, 0], [300, 4900], [200, 5100]])],
		];
	}

	#[DataProvider('fromInvalidProvider')]
	public function testFromInvalid(string $data): void
	{
		$index = Mpf::from($data);

		$this->assertNull($index);
	}

	public function testWrite(): void
	{
		$data   = self::index([[5000, 0], [300, 4900]], true);
		$index  = Mpf::from($data);
		$images = [[4000, 0], [300, 3950]];
		$out    = fopen('php://memory', 'w+b');

		fwrite($out, 'prefix' . $data . 'suffix');

		// the TIFF header follows the prefix and the signature
		$index->write($out, 10, $images);

		$end = ftell($out);

		rewind($out);

		$written = stream_get_contents($out);
		$again   = Mpf::from(substr($written, 6));

		$this->assertSame($images, $again->images);
		$this->assertSame(strlen($written), $end);
		$this->assertStringEndsWith('suffix', $written);
	}
}
