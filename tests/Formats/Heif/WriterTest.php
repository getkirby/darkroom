<?php

namespace Darkroom\Tests\Formats\Heif;

use Darkroom\Format;
use Darkroom\Formats\Heif\Iloc;
use Darkroom\Formats\Heif\Ipma;
use Darkroom\Formats\Heif\Items;
use Darkroom\Formats\Heif\Meta;
use Darkroom\Formats\Heif\Properties;
use Darkroom\Formats\Heif\Writer;
use Darkroom\Meta\Exif;
use Darkroom\Orientation;
use Imagick;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(Writer::class)]
#[CoversClass(Iloc::class)]
#[CoversClass(Ipma::class)]
#[CoversClass(Items::class)]
#[CoversClass(Meta::class)]
class WriterTest extends HeifTestCase
{
	/**
	 * An image whose primary item's data lies in `mdat`
	 * after the `meta` box, at its base offset or extent's
	 */
	protected static function createImage(
		array $properties,
		array $indexes = [],
		bool $base = false,
		int|null $offset = null
	): string {
		$ftyp      = self::ftyp('avif', 'mif1', 'avif');
		$pitm      = self::pitm(1);
		$iinf      = self::iinf([self::infe(1, 'av01')]);
		$ipco      = self::ipco(...$properties);
		$ipma      = self::ipma($indexes === [] ? [1 => range(1, count($properties))] : $indexes);
		$iprp      = self::iprp($ipco, $ipma);
		$sizes     = $base === true ? 0x4440 : 0x4400;
		$draft     = self::iloc([[1, 0, 6]], sizes: $sizes);
		$length    = strlen(self::meta($pitm, $iinf, $draft, $iprp));
		$offset  ??= strlen($ftyp) + $length + 8;
		$item      = $base === true ? [1, 0, 6, $offset] : [1, $offset, 6];
		$iloc      = self::iloc([$item], sizes: $sizes);

		return $ftyp . self::meta($pitm, $iinf, $iloc, $iprp) . self::box('mdat', 'pixels');
	}

	/**
	 * The data of the primary item
	 */
	protected static function pixels(string $data): string
	{
		$meta    = Meta::index(self::handle($data));
		$extents = Iloc::from($meta)->extents([1 => 'av01']);

		[[$offset, $length]] = $extents[1];

		return substr($data, $offset, $length);
	}

	protected static function profiled(int $length): string
	{
		$icc  = self::icc(max($length, 4));
		$prof = self::box('colr', 'prof' . substr($icc, 0, $length));
		$irot = self::irot(1);

		return self::primary($prof, $irot);
	}

	public function testSignal(): void
	{
		$data = self::profiled(200);
		$iprp = strpos($data, 'iprp');

		$signal = Writer::signal($data, Format::Heic, [9, 16, 9, 1], 703.0);

		// libheif's matrix; the orientation after the profile keeps its index
		$this->assertSame(strlen($data), strlen($signal));
		$this->assertSame(substr($data, 0, $iprp), substr($signal, 0, $iprp));
		$this->assertSame([9, 16, 6, 1], self::cicp($signal));
		$this->assertSame(703.0, self::peak($signal));
		$this->assertSame('', self::profile($signal));
		$this->assertSame(Orientation::Rotate270, self::read($signal)->orientation);
	}

	public function testSignalExact(): void
	{
		// a box of 32 bytes: the code points, the peak and one more index
		$data = self::profiled(20);

		$signal = Writer::signal($data, Format::Heic, [9, 16, 9, 1], 1000.0);

		$this->assertSame(strlen($data), strlen($signal));
		$this->assertSame([9, 16, 6, 1], self::cicp($signal));
		$this->assertSame(1000.0, self::peak($signal));
		$this->assertStringNotContainsString('free', $signal);
	}

	public function testSignalPeakless(): void
	{
		$data = self::profiled(200);

		$signal = Writer::signal($data, Format::Heic, [9, 18, 9, 1], null);

		$this->assertSame([9, 18, 6, 1], self::cicp($signal));
		$this->assertNull(self::peak($signal));
		$this->assertStringNotContainsString('clli', $signal);
	}

	public function testSignalTruncated(): void
	{
		$data = self::profiled(200);

		for ($length = 0; $length <= strlen($data); $length++) {
			$truncated = substr($data, 0, $length);

			$signal = Writer::signal($truncated, Format::Heic, [9, 16, 9, 1], 1000.0);

			$this->assertSame($length, strlen($signal));
		}
	}

	public static function signalUnchangedProvider(): array
	{
		$ispe  = self::ispe();
		$irot  = self::irot(1);
		$prof  = self::box('colr', 'prof' . self::icc(200));
		$ipco  = self::ipco($ispe, $prof);
		$other = self::ipma([1 => [1], 2 => [1, 2]]);
		$cut   = substr(self::ipma([1 => [1, 2]]), 0, 14);
		$pitm  = self::pitm(1);

		return [
			'no profile'   => [self::primary($irot)],
			'other item'   => [self::heif($pitm, self::iprp($ipco, $other))],
			'cut off ipma' => [self::heif($pitm, self::iprp($ipco, $cut))],
			'no room'      => [self::profiled(10)],
			'no room left' => [self::profiled(23)],
			'no iprp'      => [self::heif($pitm)],
		];
	}

	#[DataProvider('signalUnchangedProvider')]
	public function testSignalUnchanged(string $data): void
	{
		$signal = Writer::signal($data, Format::Heic, [9, 16, 9, 1], 1000.0);

		$this->assertSame($data, $signal);
	}

	public function testSignalWide(): void
	{
		$ispe = self::ispe();
		$prof = self::box('colr', 'prof' . self::icc(200));
		$irot = self::irot(3);
		$ipco = self::ipco($ispe, $prof, $irot);
		$ipma = self::ipma([1 => [1, 0x8002, 3]], version: 1, flags: 1);
		$iprp = self::iprp($ipco, $ipma);
		$pitm = self::pitm(1, version: 1);
		$data = self::heif($pitm, $iprp);

		$signal = Writer::signal($data, Format::Avif, [12, 16, 9, 1], 4000.0);

		$this->assertSame([12, 16, 6, 1], self::cicp($signal));
		$this->assertSame(4000.0, self::peak($signal));
		$this->assertSame(Orientation::Rotate90, self::read($signal)->orientation);
	}

	public function testStrip(): void
	{
		$tiff     = self::tiff(6);
		$exif     = pack('N', 0) . $tiff;
		$xmp      = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF/></x:xmpmeta>';
		$none     = self::tiff([]);
		$empty    = str_pad(pack('N', 0) . $none, strlen($exif), "\0");
		$packet   = str_pad('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>', strlen($xmp), ' ');
		$image    = self::infe(1, 'hvc1');
		$item     = self::infe(2, 'Exif');
		$mime     = self::infe(3, "mime\0application/rdf+xml\0");
		$iinf     = self::iinf([$image, $item, $mime]);
		$iloc     = self::iloc([[2, self::DATA, strlen($exif)], [3, self::DATA + strlen($exif), strlen($xmp)]]);
		$data     = self::item($exif . $xmp, $iloc, iinf: $iinf);
		$expected = self::item($empty . $packet, $iloc, iinf: $iinf);

		$stripped = self::strip($data . 'trailing');

		$this->assertSame($expected, $stripped);
		$this->assertStringStartsWith($none, self::exif($stripped));
	}

	public function testStripAuxiliary(): void
	{
		// the depth map's XMP stays, the image's goes
		$xmp      = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF/></x:xmpmeta>';
		$packet   = str_pad('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>', strlen($xmp), ' ');
		$image    = self::infe(1, 'hvc1');
		$own      = self::infe(2, "mime\0application/rdf+xml\0");
		$depth    = self::infe(3, 'hvc1');
		$map      = self::infe(4, "mime\0application/rdf+xml\0");
		$iinf     = self::iinf([$image, $own, $depth, $map]);
		$auxl     = self::reference('auxl', 3, [1]);
		$first    = self::reference('cdsc', 2, [1]);
		$second   = self::reference('cdsc', 4, [3]);
		$iref     = self::iref([$auxl, $first, $second]);
		$iloc     = self::iloc([[2, self::DATA, strlen($xmp)], [4, self::DATA + strlen($xmp), strlen($xmp)]]);
		$data     = self::item($xmp . $xmp, $iloc, $iref, $iinf);
		$expected = self::item($packet . $xmp, $iloc, $iref, $iinf);

		$stripped = self::strip($data);

		$this->assertSame($expected, $stripped);
	}

	public function testStripBoxes(): void
	{
		$ftyp     = self::ftyp('heic', 'mif1', 'heic');
		$uuid     = self::box('uuid', str_repeat("\xD8", 16) . 'manifest');
		$free     = self::box('free', str_repeat("\0", 24));
		$video    = self::large('mpvd', 'video');
		$blank    = self::large('free', str_repeat("\0", 5));
		$mdat     = self::box('mdat', 'pixels');
		$pitm     = self::pitm(1);
		$meta     = self::meta($pitm);
		$data     = $ftyp . $uuid . $video . $mdat . $meta . $video;
		$expected = $ftyp . $free . $blank . $mdat . $meta;

		$stripped = self::strip($data);

		$this->assertSame($expected, $stripped);
	}

	public function testStripExtents(): void
	{
		$exif     = pack('N', 0) . self::tiff(6);
		$none     = pack('N', 0) . self::tiff([]);
		$first    = str_pad($none, 20, "\0");
		$second   = str_repeat("\0", strlen($exif) - 20);
		$iloc     = self::box('iloc', pack('Cxxxn', 0, 0x4400) . pack('nnnn', 1, 2, 0, 2) . pack('NN', self::DATA, 20) . pack('NN', self::DATA + 20, strlen($exif) - 20));
		$data     = self::item($exif, $iloc);
		$expected = self::item($first . $second, $iloc);

		$stripped = self::strip($data);

		$this->assertSame($expected, $stripped);
	}

	public static function stripFixtureProvider(): array
	{
		return [
			'avif'    => ['heif/exif.avif'],
			'grid'    => ['heif/grid.heic'],
			'heic'    => ['heif/exif.heic'],
			'rotated' => ['heif/exif-irot-2.avif'],
		];
	}

	#[DataProvider('stripFixtureProvider')]
	public function testStripFixture(string $name): void
	{
		$data = self::fixture($name);

		$stripped = self::strip($data);
		$again    = self::strip($stripped);
		$exif     = self::exif($stripped);
		$handle   = self::handle($exif);

		$this->assertEquals(self::read($data), self::read($stripped));
		$this->assertSame(self::cicp($data), self::cicp($stripped));
		$this->assertSame(Orientation::None, Exif::orientation($handle));
		$this->assertStringStartsWith(self::tiff([]), $exif);
		$this->assertSame(strlen($data), strlen($stripped));
		$this->assertSame($stripped, $again);
	}

	public function testStripGarbage(): void
	{
		$data = self::fixture('heif/exif.heic');

		$this->assertStrips($data, 28);
	}

	public function testStripIdat(): void
	{
		$tiff     = self::tiff(6);
		$exif     = pack('N', 0) . $tiff;
		$none     = pack('N', 0) . self::tiff([]);
		$blank    = str_pad($none, strlen($exif), "\0");
		$image    = self::infe(1, 'hvc1');
		$item     = self::infe(2, 'Exif');
		$iinf     = self::iinf([$image, $item]);
		$iloc     = self::iloc([[2, 3, strlen($exif), 0, 1]], version: 1);
		$cdsc     = self::reference('cdsc', 2, [1]);
		$iref     = self::iref([$cdsc]);
		$pitm     = self::pitm(1);
		$idat     = self::box('idat', 'abc' . $exif);
		$blanked  = self::box('idat', 'abc' . $blank);
		$data     = self::heif($pitm, $iinf, $iref, $iloc, $idat);
		$expected = self::heif($pitm, $iinf, $iref, $iloc, $blanked);

		$stripped = self::strip($data);

		$this->assertSame($tiff, self::exif($data));
		$this->assertSame($expected, $stripped);
	}

	public function testStripTags(): void
	{
		$data = self::fixture('heif/exif.heic');
		$tiff = self::exif($data);
		$tags = [0x010F];
		$kept = Exif::filter($tiff, $tags);

		$stripped = self::strip($data, $tags);

		// in place, without an orientation, as a property has it
		$this->assertSame(strlen($data), strlen($stripped));
		$this->assertStringStartsWith($kept, self::exif($stripped));
		$this->assertEquals(self::read($data), self::read($stripped));
	}

	public function testStripTagsTooLong(): void
	{
		$ftyp   = self::ftyp('heic', 'mif1', 'heic');
		$pitm   = self::pitm(1);
		$image  = self::infe(1, 'hvc1');
		$exif   = self::infe(2, "Exif\0");
		$cdsc   = self::reference('cdsc', 2, [1]);
		$iref   = self::iref([$cdsc]);
		$small  = pack('N', 0) . self::tiff([[0x0100, 4, 30]]);
		$camera = self::tiff([[0x0100, 4, 30], [0x0101, 4, 20], [0x0112, 3, 6]]);
		$tags   = [0x0100, 0x0101];
		$iinf   = self::iinf([$image, $exif]);

		// the size first, as the offsets depend on it
		$length = strlen(self::meta($pitm, $iinf, self::iloc([[1, 0, 6], [2, 0, 0]]), $iref));
		$pixel  = strlen($ftyp) + $length + 8;
		$iloc   = self::iloc([[1, $pixel, 6], [2, $pixel + 6, strlen($small)]]);
		$data   = $ftyp . self::meta($pitm, $iinf, $iloc, $iref) . self::box('mdat', 'pixels' . $small);

		$stripped = self::strip($data, $tags, $camera);

		// the image's own item, too small for the tags, blanked
		$this->assertSame(strlen($data), strlen($stripped));
		$this->assertStringStartsWith(self::tiff([]), self::exif($stripped));
	}

	public static function stripUnchangedProvider(): array
	{
		return [
			['heif/animated.heic'],
			['heif/plain.avif'],
			['heif/plain.heic'],
		];
	}

	#[DataProvider('stripUnchangedProvider')]
	public function testStripUnchanged(string $name): void
	{
		$data = self::fixture($name);

		$stripped = self::strip($data);

		$this->assertSame($data, $stripped);
	}

	public function testWriteProfile(): void
	{
		$icc  = self::icc(300);
		$data = self::createImage([self::ispe(), self::irot(1)]);

		$written    = self::write($data, icc: $icc);
		$properties = Properties::of(self::handle($written), ['colr', 'irot', 'ispe']);

		// the profile describes the image, so it comes before the rotation
		$this->assertSame($icc, self::profile($written));
		$this->assertSame('pixels', self::pixels($written));
		$this->assertSame(['ispe', 'colr', 'irot'], array_column($properties, 0));
		$this->assertSame(Orientation::Rotate270, self::read($written)->orientation);
	}

	public function testWriteProfileBase(): void
	{
		$icc  = self::icc(300);
		$data = self::createImage([self::ispe()], base: true);

		$written = self::write($data, icc: $icc);

		$this->assertSame($icc, self::profile($written));
		$this->assertSame('pixels', self::pixels($written));
	}

	public static function writeProfileFixtureProvider(): array
	{
		return [
			'avif'   => ['heif/plain.avif'],
			'exif'   => ['heif/exif.avif'],
			'grid'   => ['heif/grid.heic'],
			'heic'   => ['heif/plain.heic'],
			'mirror' => ['heif/irot-2-imir-1.avif'],
		];
	}

	#[DataProvider('writeProfileFixtureProvider')]
	public function testWriteProfileFixture(string $name): void
	{
		$data = self::fixture($name);
		$icc  = file_get_contents(self::FIXTURES . '/p3.icc');

		$written = self::write($data, icc: $icc);

		$this->assertSame($icc, self::profile($written));
		$this->assertEquals(self::read($data), self::read($written));

		if (extension_loaded('imagick') === false) {
			return;
		}

		$copy  = self::write($data);
		$plain = new Imagick();
		$image = new Imagick();

		$plain->readImageBlob($copy);
		$image->readImageBlob($written);

		$this->assertSame($icc, $image->getImageProfile('icc'));
		$this->assertSame($plain->getImageSignature(), $image->getImageSignature());
	}

	public function testWriteProfileReplace(): void
	{
		$icc  = self::icc(300);
		$own  = self::box('colr', 'prof' . self::icc(100));
		$nclx = self::colr(13);
		$data = self::createImage([self::ispe(), $nclx, $own]);

		$written = self::write($data, icc: $icc);

		$this->assertSame($icc, self::profile($written));
		$this->assertSame('pixels', self::pixels($written));
		$this->assertSame(1, substr_count($written, 'colrprof'));
		$this->assertSame(self::cicp($data), self::cicp($written));
	}

	public static function writeProfileUnchangedProvider(): array
	{
		$ispe = self::ispe();

		return [
			'full'       => [self::createImage(array_fill(0, 127, $ispe))],
			'overflow'   => [self::createImage([$ispe], offset: 0xFFFFFFF0)],
			'sequence'   => [self::fixture('heif/animated.avif')],
			'unassigned' => [self::createImage([$ispe], [2 => [1]])],
		];
	}

	#[DataProvider('writeProfileUnchangedProvider')]
	public function testWriteProfileUnchanged(string $data): void
	{
		$written = self::write($data, icc: self::icc(300));

		// copied without meta, as without a profile
		$this->assertSame(self::write($data), $written);
	}

	public function testWriteWithoutItem(): void
	{
		$data   = self::fixture('heif/plain.heic');
		$tiff   = self::tiff([[0x0100, 4, 30]]);

		$written = self::write($data, $tiff);

		// without an item of its own, as for a thumb
		$this->assertSame($data, $written);
	}
}
