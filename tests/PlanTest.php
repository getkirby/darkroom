<?php

namespace Darkroom\Tests;

use Darkroom\Defaults;
use Darkroom\Exception\UnsupportedException;
use Darkroom\Format;
use Darkroom\Key;
use Darkroom\Meta;
use Darkroom\Options;
use Darkroom\Orientation;
use Darkroom\Plan;
use Darkroom\Rect;
use Darkroom\Size;
use Darkroom\Source;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

#[CoversClass(Plan::class)]
class PlanTest extends TestCase
{
	protected const string FIXTURES = __DIR__ . '/fixtures';

	protected function assertInside(
		Rect $rect,
		Size $size,
		string $message = ''
	): void {
		$this->assertGreaterThanOrEqual(0, $rect->x, $message);
		$this->assertGreaterThanOrEqual(0, $rect->y, $message);
		$this->assertLessThanOrEqual($size->width, $rect->x + $rect->width, $message);
		$this->assertLessThanOrEqual($size->height, $rect->y + $rect->height, $message);
	}

	protected static function deviation(Rect|Size $size, Size $ratio): float
	{
		return min(
			abs($size->width * $ratio->height / $ratio->width - $size->height),
			abs($size->height * $ratio->width / $ratio->height - $size->width)
		);
	}

	public static function forCropProvider(): array
	{
		$source = [1200, 768];

		return [
			'both sides'     => [$source, [1000, 500], [1000, 500], [0, 84, 1200, 600]],
			'width only'     => [$source, [500, null], [500, 500], [216, 0, 768, 768]],
			'height only'    => [$source, [null, 500], [500, 500], [216, 0, 768, 768]],
			'larger, capped' => [$source, [2000, 1000], [1200, 600], [0, 84, 1200, 600]],
			'no size'        => [$source, [null, null], [1200, 768], [0, 0, 1200, 768]],
		];
	}

	#[DataProvider('forCropProvider')]
	public function testForCrop(
		array $source,
		array $options,
		array $size,
		array $region
	): void {
		$source = $this->source(...$source);
		$options  = new Options(width: $options[0], height: $options[1], crop: 'center');

		$plan = Plan::for($source, $options);

		$this->assertEquals(new Size(...$size), $plan->size());
		$this->assertEquals(new Size(...$size), $plan->resample());
		$this->assertEquals(new Rect(...$region), $plan->region());
	}

	public static function forCropCappedProvider(): array
	{
		return [
			'square, top left'     => [[400, 400], [800, 800], 'top left', [400, 400], [0, 0, 400, 400]],
			'square, bottom right' => [[400, 400], [800, 800], 'bottom right', [400, 400], [0, 0, 400, 400]],
			'square, center'       => [[400, 400], [800, 800], 'center', [400, 400], [0, 0, 400, 400]],
			'square, focus'        => [[400, 400], [800, 800], '20% 80%', [400, 400], [0, 0, 400, 400]],
			'same ratio'           => [[400, 300], [800, 600], 'center', [400, 300], [0, 0, 400, 300]],

			'wide, top left'     => [[1000, 500], [800, 800], 'top left', [500, 500], [0, 0, 500, 500]],
			'wide, bottom right' => [[1000, 500], [800, 800], 'bottom right', [500, 500], [500, 0, 500, 500]],
			'wide, center'       => [[1000, 500], [800, 800], 'center', [500, 500], [250, 0, 500, 500]],
			'wide, focus'        => [[1000, 500], [800, 800], '70% 30%', [500, 500], [450, 0, 500, 500]],
			'wider'              => [[1000, 500], [1200, 300], 'center', [1000, 250], [0, 125, 1000, 250]],
			'a few pixels'       => [[12, 8], [1200, 300], 'center', [12, 3], [0, 3, 12, 3]],

			'exactly the region' => [[1000, 500], [500, 500], 'center', [500, 500], [250, 0, 500, 500]],

			// a region of 10 × 4, cut from 10 × 4.29, which the thumb fills
			'rounded once' => [[10, 10], [700, 300], 'center', [10, 4], [0, 3, 10, 4]],

			'never narrower than a pixel' => [[6000, 10], [50, 1000], 'center', [1, 10], [3000, 0, 1, 10]],

			'never thinner than a pixel' => [[10, 10], [3000, 100], 'center', [10, 1], [0, 5, 10, 1]],
		];
	}

	#[DataProvider('forCropCappedProvider')]
	public function testForCropCapped(
		array $source,
		array $requested,
		string $crop,
		array $size,
		array $region
	): void {
		$source    = $this->source(...$source);
		$requested = new Size(...$requested);
		$options     = new Options(
			width:  $requested->width,
			height: $requested->height,
			crop:   $crop
		);

		$plan      = Plan::for($source, $options);
		$deviation = static::deviation($plan->size(), $requested);

		$this->assertEquals(new Size(...$size), $plan->size());
		$this->assertEquals(new Size(...$size), $plan->resample());
		$this->assertEquals(new Rect(...$region), $plan->region());
		$this->assertLessThan(1, $deviation);
	}

	public static function forCropPartProvider(): array
	{
		$part = [100, 50, 600, 400];

		return [
			'both sides'     => [$part, [300, 200], [300, 200]],
			'width'          => [$part, [300, null], [300, 200]],
			'height'         => [$part, [null, 100], [150, 100]],
			'no size'        => [$part, [null, null], [600, 400]],
			'larger'         => [$part, [900, 600], [600, 400]],
			'other ratio'    => [$part, [301, 200], [301, 200]],
			'whole image'    => [[0, 0, 1200, 800], [300, 200], [300, 200]],
			'a single pixel' => [[1199, 799, 1, 1], [null, null], [1, 1]],
		];
	}

	#[DataProvider('forCropPartProvider')]
	public function testForCropPart(
		array $part,
		array $requested,
		array $size
	): void {
		$source  = $this->source(1200, 800);
		$part    = new Rect(...$part);
		$options = new Options(
			width:  $requested[0],
			height: $requested[1],
			crop:   $part
		);

		$plan = Plan::for($source, $options);

		$this->assertEquals(new Size(...$size), $plan->size());
		$this->assertEquals($part, $plan->crop);
	}

	public function testForCropPartOrientation(): void
	{
		$source  = $this->source(1200, 800, Orientation::Rotate90);
		$part    = new Rect(0, 0, 600, 400);
		$options = new Options(crop: $part);

		$plan = Plan::for($source, $options);

		// as displayed
		$this->assertEquals(new Size(600, 400), $plan->size());
		$this->assertEquals($part, $plan->crop);
	}

	public static function forCropPartOutsideProvider(): array
	{
		return [
			'left'   => [[-1, 0, 100, 100]],
			'top'    => [[0, -1, 100, 100]],
			'right'  => [[1101, 0, 100, 100]],
			'bottom' => [[0, 701, 100, 100]],
			'empty'  => [[0, 0, 0, 100]],
		];
	}

	#[DataProvider('forCropPartOutsideProvider')]
	public function testForCropPartOutside(array $part): void
	{
		$source  = $this->source(1200, 800);
		$part    = new Rect(...$part);
		$options = new Options(width: 100, crop: $part);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Crop outside the image');

		Plan::for($source, $options);
	}

	public static function forCropRegionProvider(): array
	{
		return [
			'wide, top left'     => [[1200, 700], [400, 350], '0%, 0%', [0, 0, 800, 700]],
			'wide, top right'    => [[1200, 700], [400, 350], '100%, 0%', [400, 0, 800, 700]],
			'wide, bottom left'  => [[1200, 700], [400, 350], '0%, 100%', [0, 0, 800, 700]],
			'wide, bottom right' => [[1200, 700], [400, 350], '100%, 100%', [400, 0, 800, 700]],
			'wide, center'       => [[1200, 700], [400, 350], '50%, 50%', [200, 0, 800, 700]],
			'tall, top left'     => [[700, 1200], [400, 350], '0%, 0%', [0, 0, 700, 612]],
			'tall, top right'    => [[700, 1200], [400, 350], '100%, 0%', [0, 0, 700, 612]],
			'tall, bottom left'  => [[700, 1200], [400, 350], '0%, 100%', [0, 588, 700, 612]],
			'tall, bottom right' => [[700, 1200], [400, 350], '100%, 100%', [0, 588, 700, 612]],
			'tall, center'       => [[700, 1200], [400, 350], '50%, 50%', [0, 294, 700, 612]],

			'same ratio' => [[1200, 700], [600, 350], '30% 70%', [0, 0, 1200, 700]],

			'cut side from the sizes' => [[1200, 700], [70, 50], 'center', [110, 0, 980, 700]],
		];
	}

	#[DataProvider('forCropRegionProvider')]
	public function testForCropRegion(
		array $source,
		array $size,
		string $crop,
		array $region
	): void {
		$source = $this->source(...$source);
		$options  = new Options(width: $size[0], height: $size[1], crop: $crop);

		$plan = Plan::for($source, $options);

		$this->assertEquals(new Size(...$size), $plan->size());
		$this->assertEquals(new Rect(...$region), $plan->region());
	}

	public function testForDefaults(): void
	{
		$source   = $this->source(1200, 768);
		$plain    = new Options();
		$own      = new Options(quality: 30, format: Format::Png, interlace: false, strip: false);
		$defaults = new Defaults(quality: 20, format: Format::Webp, interlace: true, strip: [Meta::Time]);

		$plan = Plan::for($source, $plain);

		$this->assertSame(Format::Jpeg, $plan->format);
		$this->assertSame(85, $plan->quality);
		$this->assertFalse($plan->interlace);
		$this->assertTrue($plan->strip);

		$plan = Plan::for($source, $plain, $defaults);

		$this->assertSame(Format::Webp, $plan->format);
		$this->assertSame(20, $plan->quality);
		$this->assertTrue($plan->interlace);
		$this->assertSame([Meta::Time], $plan->strip);

		$plan = Plan::for($source, $own, $defaults);

		$this->assertSame(Format::Png, $plan->format);
		$this->assertSame(30, $plan->quality);
		$this->assertFalse($plan->interlace);
		$this->assertFalse($plan->strip);
	}

	public function testForEmpty(): void
	{
		$file    = $this->file('empty.jpg', "\xFF\xD8\xFF\xE0");
		$source  = new Source($file);
		$resize  = new Options(width: 300);
		$crop    = new Options(width: 300, height: 200, crop: 'center');
		$decoded = new Size(300, 200);

		$plan = Plan::for($source, $resize);

		$this->assertEquals(new Size(0, 0), $plan->size());
		$this->assertEquals(new Rect(0, 0, 0, 0), $plan->region());
		$this->assertEquals(new Rect(0, 0, 0, 0), $plan->region($decoded));
		$this->assertEquals(new Size(0, 0), $plan->scale());
		$this->assertEquals(new Size(0, 0), $plan->jpegSize());

		$plan = Plan::for($source, $crop);

		$this->assertEquals(new Size(300, 200), $plan->size());
		$this->assertEquals(new Size(300, 200), $plan->resample());
		$this->assertEquals(new Rect(0, 0, 0, 0), $plan->region());
		$this->assertEquals(new Rect(0, 0, 0, 0), $plan->region($decoded));
		$this->assertEquals(new Size(0, 0), $plan->scale());
		$this->assertEquals(new Size(0, 0), $plan->jpegSize());
	}

	public function testForFormat(): void
	{
		$source = $this->source(1200, 768);
		$plain  = new Options();
		$webp   = new Options(format: Format::Webp);

		$same  = Plan::for($source, $plain);
		$other = Plan::for($source, $webp);

		$this->assertSame($source, $same->source);
		$this->assertSame(Format::Jpeg, $same->format);
		$this->assertSame(Format::Webp, $other->format);
	}

	public function testForOptions(): void
	{
		$source = $this->source(1200, 768);
		$options  = new Options(blur: 10, grayscale: true, sharpen: 50);

		$plan = Plan::for($source, $options);

		$this->assertSame($options, $plan->options);
	}

	public static function forOrientationProvider(): array
	{
		$cases = [
			'Landscape_1' => [Orientation::None, [0, 0, 90, 120], [60, 40], [0, 0, 30, 40]],
			'Landscape_2' => [Orientation::FlipHorizontal, [90, 0, 90, 120], [60, 40], [30, 0, 30, 40]],
			'Landscape_3' => [Orientation::Rotate180, [90, 0, 90, 120], [60, 40], [30, 0, 30, 40]],
			'Landscape_4' => [Orientation::FlipVertical, [0, 0, 90, 120], [60, 40], [0, 0, 30, 40]],
			'Landscape_5' => [Orientation::Transpose, [0, 0, 120, 90], [40, 60], [0, 0, 40, 30]],
			'Landscape_6' => [Orientation::Rotate90, [0, 90, 120, 90], [40, 60], [0, 30, 40, 30]],
			'Landscape_7' => [Orientation::Transverse, [0, 90, 120, 90], [40, 60], [0, 30, 40, 30]],
			'Landscape_8' => [Orientation::Rotate270, [0, 0, 120, 90], [40, 60], [0, 0, 40, 30]],
			'Portrait_1'  => [Orientation::None, [0, 0, 120, 160], [30, 45], [0, 0, 30, 40]],
			'Portrait_2'  => [Orientation::FlipHorizontal, [0, 0, 120, 160], [30, 45], [0, 0, 30, 40]],
			'Portrait_3'  => [Orientation::Rotate180, [0, 20, 120, 160], [30, 45], [0, 5, 30, 40]],
			'Portrait_4'  => [Orientation::FlipVertical, [0, 20, 120, 160], [30, 45], [0, 5, 30, 40]],
			'Portrait_5'  => [Orientation::Transpose, [0, 0, 160, 120], [45, 30], [0, 0, 40, 30]],
			'Portrait_6'  => [Orientation::Rotate90, [0, 0, 160, 120], [45, 30], [0, 0, 40, 30]],
			'Portrait_7'  => [Orientation::Transverse, [20, 0, 160, 120], [45, 30], [5, 0, 40, 30]],
			'Portrait_8'  => [Orientation::Rotate270, [20, 0, 160, 120], [45, 30], [5, 0, 40, 30]],
		];

		foreach ($cases as $name => $case) {
			$cases[$name] = [$name . '.jpg', ...$case];
		}

		return $cases;
	}

	#[DataProvider('forOrientationProvider')]
	public function testForOrientation(
		string $file,
		Orientation $orientation,
		array $region,
		array $scale,
		array $scaled
	): void {
		$source    = new Source(self::FIXTURES . '/orientation/' . $file);
		$options     = new Options(width: 30, height: 40, crop: 'top left');
		$size      = new Size(30, 40);
		$resample  = $orientation->apply($size);
		$none      = Orientation::None;
		$displayed = $source->size();
		$landscape = $displayed->isLandscape();
		$upright   = $landscape === true ? new Rect(0, 0, 90, 120) : new Rect(0, 0, 120, 160);
		$fit       = $landscape === true ? new Size(60, 40) : new Size(30, 45);

		// as stored, turned by the source's orientation
		$plan   = Plan::for($source, $options);
		$loaded = $plan->scale();

		$this->assertEquals($size, $plan->size());
		$this->assertEquals($resample, $plan->resample());
		$this->assertEquals(new Rect(...$region), $plan->region());
		$this->assertEquals(new Size(...$scale), $loaded);
		$this->assertEquals(new Rect(...$scaled), $plan->region($loaded));

		$this->assertEquals($resample, $plan->resample($orientation));
		$this->assertEquals($plan->region(), $plan->region(null, $orientation));
		$this->assertEquals($loaded, $plan->scale($orientation));

		// as displayed, for pixels a library has oriented
		$loaded = $plan->scale($none);

		$this->assertEquals($size, $plan->resample($none));
		$this->assertEquals($upright, $plan->region(null, $none));
		$this->assertEquals($fit, $loaded);
		$this->assertEquals(new Rect(0, 0, 30, 40), $plan->region($loaded, $none));
	}

	public static function forRatioProvider(): array
	{
		return [
			'width'           => [[1200, 800], [600, null, 2.0], [600, 300], [0, 100, 1200, 600]],
			'height'          => [[1200, 800], [null, 300, 2.0], [600, 300], [0, 100, 1200, 600]],
			'no side'         => [[1200, 800], [null, null, 2.0], [1200, 600], [0, 100, 1200, 600]],
			'tall'            => [[1200, 800], [200, null, 0.5], [200, 400], [400, 0, 400, 800]],
			'box, width'      => [[1200, 800], [600, 600, 2.0], [600, 300], [0, 100, 1200, 600]],
			'box, height'     => [[1200, 800], [600, 200, 2.0], [400, 200], [0, 100, 1200, 600]],
			'own ratio'       => [[1200, 800], [600, null, 1.5], [600, 400], [0, 0, 1200, 800]],
			'larger'          => [[1200, 800], [3000, null, 2.0], [1200, 600], [0, 100, 1200, 600]],
			'top'             => [[1200, 800], [600, null, 2.0, 'top'], [600, 300], [0, 0, 1200, 600]],
			'focus'           => [[1200, 800], [200, null, 0.5, '100% 50%'], [200, 400], [800, 0, 400, 800]],
			'never thinner'   => [[1200, 800], [10, null, 100.0], [10, 1], [0, 394, 1200, 12]],
			'the same part'   => [[1000, 1000], [100, null, 16 / 9], [100, 56], [0, 219, 1000, 563]],
			'at another size' => [[1000, 1000], [333, null, 16 / 9], [333, 187], [0, 219, 1000, 563]],
		];
	}

	#[DataProvider('forRatioProvider')]
	public function testForRatio(
		array $source,
		array $options,
		array $size,
		array $region
	): void {
		$source  = $this->source(...$source);
		$options = new Options(
			width:  $options[0],
			height: $options[1],
			ratio:  $options[2],
			crop:   $options[3] ?? null
		);

		$plan = Plan::for($source, $options);

		$this->assertEquals(new Size(...$size), $plan->size());
		$this->assertEquals(new Rect(...$region), $plan->region());
	}

	public function testForRatioWithPart(): void
	{
		$source  = $this->source(1200, 800);
		$options = new Options(ratio: 2.0, crop: new Rect(0, 0, 600, 400));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Either a part or a ratio, not both');

		Plan::for($source, $options);
	}

	public static function forResizeProvider(): array
	{
		return [
			'width'                    => [[1200, 768], [500, null], [500, 320]],
			'width, larger'            => [[1200, 768], [2000, null], [1200, 768]],
			'height'                   => [[1200, 768], [null, 500], [781, 500]],
			'height, larger'           => [[1200, 768], [null, 2000], [1200, 768]],
			'landscape, height limits' => [[1200, 768], [1000, 500], [781, 500]],
			'portrait, width limits'   => [[768, 1200], [500, 1000], [500, 781]],
			'box, wider than tall'     => [[1200, 768], [500, 500], [500, 320]],
			'box, taller than wide'    => [[768, 1200], [500, 500], [320, 500]],
			'box, square'              => [[1200, 1200], [500, 500], [500, 500]],
			'box, larger'              => [[300, 200], [500, 500], [300, 200]],
			'no size'                  => [[1200, 768], [null, null], [1200, 768]],

			'both sides limit, rounded once' => [[1000, 333], [100, 20], [60, 20]],
		];
	}

	#[DataProvider('forResizeProvider')]
	public function testForResize(
		array $source,
		array $options,
		array $size
	): void {
		$full   = new Rect(0, 0, ...$source);
		$source = $this->source(...$source);
		$options  = new Options(width: $options[0], height: $options[1]);

		$plan = Plan::for($source, $options);

		$this->assertEquals(new Size(...$size), $plan->size());
		$this->assertEquals(new Size(...$size), $plan->resample());
		$this->assertEquals($full, $plan->region());
	}

	public static function forUnsupportedProvider(): array
	{
		return [
			'missing'           => [null, null],
			'empty'             => ['', null],
			'no image'          => ['text', null],
			'missing, as WebP'  => [null, Format::Webp],
			'empty, as WebP'    => ['', Format::Webp],
			'no image, as WebP' => ['text', Format::Webp],
		];
	}

	#[DataProvider('forUnsupportedProvider')]
	public function testForUnsupported(string|null $data, Format|null $format): void
	{
		$file   = $this->file('image.jpg', $data);
		$source = new Source($file);
		$options  = new Options(format: $format);

		$this->expectException(UnsupportedException::class);

		Plan::for($source, $options);
	}

	public static function gainmapProvider(): array
	{
		return [
			'whole' => [['width' => 20], new Rect(0, 0, 15, 10), [10, 7]],
			'part'  => [['width' => 12, 'crop' => new Rect(6, 4, 24, 16)], new Rect(3, 2, 12, 8), [6, 4]],
			'edge'  => [['crop' => new Rect(29, 19, 1, 1)], new Rect(14, 9, 1, 1), [1, 1]],
		];
	}

	#[DataProvider('gainmapProvider')]
	public function testGainmap(
		array $options,
		Rect $crop,
		array $size
	): void {
		$source  = new Source(self::FIXTURES . '/gainmap.jpg');
		$data    = $source->gainmap();
		$file    = $this->file('map.jpg', $data);
		$map     = new Source($file);
		$options = Options::from([...$options, 'blur' => 4, 'sharpen' => 50, 'grayscale' => true]);
		$plan    = Plan::for($source, $options);

		$scaled = $plan->gainmap($map);

		$this->assertSame($map, $scaled->source);
		$this->assertEquals($crop, $scaled->crop);
		$this->assertSame($size, [$scaled->size()->width, $scaled->size()->height]);
		$this->assertSame(2, $scaled->options->blur);
		$this->assertSame(null, $scaled->options->sharpen);
		$this->assertSame(true, $scaled->options->grayscale);
		$this->assertSame($plan->format, $scaled->format);
		$this->assertSame($plan->quality, $scaled->quality);
		$this->assertSame(true, $scaled->strip);
	}

	public static function isCopyProvider(): array
	{
		return [
			'plain'       => [[], true],
			'larger'      => [['width' => 2000], true],
			'whole crop'  => [['width' => 1200, 'height' => 800, 'crop' => 'center'], true],
			'whole part'  => [['crop' => new Rect(0, 0, 1200, 800)], true],
			'same format' => [['format' => 'jpg'], true],
			'strip'       => [['strip' => false], true],
			'smaller'     => [['width' => 600], false],
			'cut'         => [['width' => 2400, 'height' => 1200, 'crop' => 'center'], false],
			'part'        => [['crop' => new Rect(0, 0, 600, 800)], false],
			'format'      => [['format' => 'webp'], false],
			'blur'        => [['blur' => 10], false],
			'sharpen'     => [['sharpen' => 50], false],
			'grayscale'   => [['grayscale' => true], false],
			'quality'     => [['quality' => 85], false],
			'interlace'   => [['interlace' => false], false],
		];
	}

	#[DataProvider('isCopyProvider')]
	public function testIsCopy(array $options, bool $copy): void
	{
		$source  = $this->source(1200, 800);
		$options = Options::from($options);
		$plan    = Plan::for($source, $options);

		$this->assertSame($copy, $plan->isCopy());
	}

	public function testIsCopyDefaults(): void
	{
		$source   = $this->source(1200, 800);
		$options  = new Options();
		$defaults = new Defaults(quality: 50, interlace: true, strip: [Meta::Location]);
		$webp     = new Defaults(format: Format::Webp);

		$copy      = Plan::for($source, $options, $defaults);
		$converted = Plan::for($source, $options, $webp);

		$this->assertTrue($copy->isCopy());
		$this->assertFalse($converted->isCopy());
	}

	public function testIsCopyFrames(): void
	{
		$source  = new Source(self::FIXTURES . '/gif/animated.gif');
		$options = new Options();

		$plan = Plan::for($source, $options);

		$this->assertTrue($plan->isCopy());
	}

	public function testIsCopyOrientation(): void
	{
		$source = $this->source(1200, 800, Orientation::Rotate90);
		$wide   = new Options(width: 1200);
		$narrow = new Options(width: 800);

		$copy    = Plan::for($source, $wide);
		$resized = Plan::for($source, $narrow);

		$this->assertTrue($copy->isCopy());
		$this->assertFalse($resized->isCopy());
	}

	public static function isHdrProvider(): array
	{
		return [
			'png'      => ['png/pq.png', Format::Png, true],
			'avif'     => ['png/pq.png', Format::Avif, true],
			'heic'     => ['png/hlg.png', Format::Heic, true],
			'jpeg'     => ['png/pq.png', Format::Jpeg, false],
			'webp'     => ['png/hlg.png', Format::Webp, false],
			'jpeg xl'  => ['png/pq.png', Format::Jxl, false],
			'sdr'      => ['png/16-bit.png', Format::Png, false],
			'sdr avif' => ['heif/plain.avif', Format::Avif, false],
		];
	}

	#[DataProvider('isHdrProvider')]
	public function testIsHdr(string $fixture, Format $format, bool $hdr): void
	{
		$source  = new Source(self::FIXTURES . '/' . $fixture);
		$options = new Options(format: $format);

		$plan = Plan::for($source, $options);

		$this->assertSame($hdr, $plan->isHdr());
	}

	public static function jpegSizeProvider(): array
	{
		$none    = Orientation::None;
		$rotated = Orientation::Rotate90;

		return [
			'3/8'             => [[6000, 4000], $none, [1000, null, null], [1875, 1250]],
			'stored rotated'  => [[6000, 4000], $rotated, [1000, null, null], [1250, 1875]],
			'crop'            => [[6000, 4000], $none, [800, 600, 'center'], [1125, 750]],
			'2/8'             => [[6000, 4000], $none, [750, null, null], [1125, 750]],
			'just above 2/8'  => [[6000, 4000], $none, [1001, null, null], [1875, 1250]],
			'4/8'             => [[6000, 4000], $none, [1600, null, null], [2625, 1750]],
			'6/8'             => [[6000, 4000], $none, [2999, null, null], [4125, 2750]],
			'8/8'             => [[6000, 4000], $none, [4000, null, null], [5625, 3750]],
			'capped'          => [[6000, 4000], $none, [4001, null, null], [5625, 3750]],
			'a few pixels'    => [[26, 4], $none, [7, null, null], [12, 2]],

			'1/8'             => [[6000, 4000], $none, [400, null, null], [400, 267]],
			'the whole image' => [[6000, 4000], $none, [null, null, null], [6000, 4000]],
			'larger crop'     => [[180, 120], $none, [360, 360, 'center'], [180, 120]],

			'562 × 375'      => [[6000, 4000], $none, [562, null, null], [1125, 750]],
			'374 × 281'      => [[4032, 3024], $none, [374, null, null], [756, 567]],
			'150 × 100'      => [[1601, 1067], $none, [150, null, null], [301, 201]],
			'91 × 137'       => [[999, 1501], $none, [91, null, null], [188, 282]],
			'half an eighth' => [[4000, 3000], $none, [375, null, null], [750, 563]],
		];
	}

	#[DataProvider('jpegSizeProvider')]
	public function testJpegSize(
		array $source,
		Orientation $orientation,
		array $options,
		array $size
	): void {
		$source = $this->source(...$source, orientation: $orientation);
		$options  = new Options(width: $options[0], height: $options[1], crop: $options[2]);
		$plan   = Plan::for($source, $options);

		$this->assertEquals(new Size(...$size), $plan->jpegSize());
	}

	public function testKey(): void
	{
		$source  = $this->source(1200, 800);
		$options = Options::from([]);
		$plan    = Plan::for($source, $options);
		$for     = Key::for($plan);

		$this->assertEquals($for, $plan->key());
	}

	public function testRegion(): void
	{
		$left    = new Options(width: 30, height: 40, crop: 'top left');
		$right   = new Options(width: 30, height: 40, crop: 'top right');
		$flipped = new Source(self::FIXTURES . '/orientation/Landscape_2.jpg');
		$rotated = new Source(self::FIXTURES . '/orientation/Landscape_6.jpg');
		$upright = new Source(self::FIXTURES . '/orientation/Landscape_1.jpg');
		$half    = new Size(90, 60);
		$eighth  = new Size(23, 15);

		$plan = Plan::for($flipped, $left);

		$this->assertEquals(new Rect(45, 0, 45, 60), $plan->region($half));

		$this->assertEquals(new Rect(11, 0, 12, 15), $plan->region($eighth));

		$plan     = Plan::for($rotated, $left);
		$portrait = new Size(60, 90);
		$full     = new Size(120, 180);

		$this->assertEquals(new Rect(0, 45, 60, 45), $plan->region($portrait));
		$this->assertEquals($plan->region(), $plan->region($full));

		$plan = Plan::for($upright, $right);

		$this->assertEquals(new Rect(11, 0, 12, 15), $plan->region($eighth));
	}

	public static function regionOrientationsProvider(): array
	{
		return [
			'portrait, center'  => [[3024, 4032], [100, 100, 'center']],
			'portrait, top'     => [[3024, 4032], [200, 300, 'top']],
			'portrait, right'   => [[3024, 4032], [500, 500, 'right']],
			'landscape, center' => [[4032, 3024], [100, 100, 'center']],
			'off centre'        => [[6000, 4000], [800, 600, '30% 70%']],
			'resize'            => [[1601, 1067], [300, null, null]],
		];
	}

	#[DataProvider('regionOrientationsProvider')]
	public function testRegionOrientations(array $size, array $options): void
	{
		$options   = new Options(width: $options[0], height: $options[1], crop: $options[2]);
		$source  = $this->source(...$size);
		$upright = Plan::for($source, $options);
		$scale   = $upright->scale();
		$hint    = $upright->jpegSize();
		$scaled  = $upright->region($scale);
		$hinted  = $upright->region($hint);

		foreach (Orientation::cases() as $orientation) {
			$source   = $this->source(...$size, orientation: $orientation);
			$plan     = Plan::for($source, $options);
			$expected = $orientation->map($scaled, $scale);
			$loaded   = $plan->scale();

			$this->assertEquals($expected, $plan->region($loaded), $orientation->name);

			$expected = $orientation->map($hinted, $hint);
			$loaded   = $plan->jpegSize();

			$this->assertEquals($expected, $plan->region($loaded), $orientation->name);
		}
	}

	public static function scaleProvider(): array
	{
		return [
			'tall crop' => [[4000, 6000], [300, 536, 'center'], [357, 536], [29, 0, 300, 536]],
			'wide crop' => [[4000, 6000], [800, 200, 'center'], [800, 1200], [0, 500, 800, 200]],

			'larger crop' => [[180, 120], [360, 360, 'center'], [180, 120], [30, 0, 120, 120]],

			'resize' => [[1200, 768], [500, null, null], [500, 320], [0, 0, 500, 320]],
		];
	}

	#[DataProvider('scaleProvider')]
	public function testScale(
		array $source,
		array $options,
		array $scale,
		array $region
	): void {
		$source = $this->source(...$source);
		$options  = new Options(width: $options[0], height: $options[1], crop: $options[2]);
		$plan   = Plan::for($source, $options);

		$loaded = $plan->scale();

		$this->assertEquals(new Size(...$scale), $loaded);
		$this->assertEquals(new Rect(...$region), $plan->region($loaded));
	}

	public function testScaleRegionInvariants(): void
	{
		$engine  = new Mt19937(42);
		$random  = new Randomizer($engine);
		$crops   = [null, 'center', 'top left', 'bottom right', '30% 70%', '100% 0%'];

		$side = fn (int $max): int => $random->getInt(0, 4) === 0
			? $random->getInt(1, 20)
			: $random->getInt(1, $max);

		$option = fn (): int|null => $random->getInt(0, 3) === 0 ? null : $side(3000);

		for ($run = 0; $run < 400; $run++) {
			$width       = $side(6000);
			$height      = $side(6000);
			$value       = $random->getInt(1, 8);
			$orientation = Orientation::from($value);
			$source      = $this->source($width, $height, $orientation);
			$displayed   = $source->size();
			$options       = new Options(
				width:  $option(),
				height: $option(),
				crop:   $crops[$random->getInt(0, count($crops) - 1)]
			);

			// as stored and as a library that orients loads it
			foreach ([$orientation, Orientation::None] as $left) {
				$plan     = Plan::for($source, $options);
				$canvas   = $left->apply($displayed);
				$resample = $plan->resample($left);
				$region   = $plan->region(null, $left);
				$scale    = $plan->scale($left);
				$oriented = $left->apply($resample);
				$case     = sprintf(
					'%d×%d, %s, %s × %s, %s',
					$canvas->width,
					$canvas->height,
					$left->name,
					$options->width ?? '-',
					$options->height ?? '-',
					$options->crop ?? 'no crop'
				);

				$this->assertEquals($plan->size(), $oriented, $case);
				$this->assertInside($region, $canvas, $case);
				$this->assertGreaterThan(0, $region->width, $case);
				$this->assertGreaterThan(0, $region->height, $case);

				if ($options->crop === null) {
					$whole = new Rect(0, 0, $canvas->width, $canvas->height);

					$this->assertEquals($whole, $region, $case);
				} else {
					$requested = new Size(
						width:  $options->width ?? $options->height ?? $displayed->width,
						height: $options->height ?? $options->width ?? $displayed->height
					);
					$requested = $left->apply($requested);
					$cut       = static::deviation($region, $requested);
					$resampled = static::deviation($resample, $requested);

					$this->assertLessThan(1, $cut, $case);
					$this->assertLessThan(1, $resampled, $case);
				}

				$this->assertLessThanOrEqual($canvas->width, $scale->width, $case);
				$this->assertLessThanOrEqual($canvas->height, $scale->height, $case);

				$scaled = $plan->region($scale, $left);

				$this->assertInside($scaled, $scale, $case);

				$this->assertLessThanOrEqual($region->width, $resample->width, $case);
				$this->assertLessThanOrEqual($region->height, $resample->height, $case);
				$this->assertSame($resample->width, $scaled->width, $case);
				$this->assertSame($resample->height, $scaled->height, $case);

				if ($left === Orientation::None && $options->crop === 'bottom right') {
					$this->assertSame($canvas->width, $region->x + $region->width, $case);
					$this->assertSame($canvas->height, $region->y + $region->height, $case);
					$this->assertSame($scale->width, $scaled->x + $scaled->width, $case);
					$this->assertSame($scale->height, $scaled->y + $scaled->height, $case);
				}

				for ($eighths = 1; $eighths <= 8; $eighths++) {
					$decoded = new Size(
						width:  (int)ceil($canvas->width * $eighths / 8),
						height: (int)ceil($canvas->height * $eighths / 8)
					);

					$this->assertInside($plan->region($decoded, $left), $decoded, $case);
				}

				$decoded = new Size(
					width:  $random->getInt(1, 2 * $canvas->width),
					height: $random->getInt(1, 2 * $canvas->height)
				);

				$this->assertInside($plan->region($decoded, $left), $decoded, $case);

				// a JPEG decoder never orients
				if ($left !== $orientation) {
					continue;
				}

				$hint    = $plan->jpegSize();
				$nearest = (int)round(8 * max(
					$hint->width / $canvas->width,
					$hint->height / $canvas->height
				));
				$shrink = (int)min(
					$canvas->width / $hint->width,
					$canvas->height / $hint->height
				);

				$this->assertLessThanOrEqual($canvas->width, $hint->width, $case);
				$this->assertLessThanOrEqual($canvas->height, $hint->height, $case);
				$this->assertGreaterThanOrEqual($scale->width, $hint->width, $case);
				$this->assertGreaterThanOrEqual($scale->height, $hint->height, $case);

				foreach ([$nearest, (int)ceil(8 / $shrink)] as $eighths) {
					$decoded = new Size(
						width:  (int)ceil($canvas->width * $eighths / 8),
						height: (int)ceil($canvas->height * $eighths / 8)
					);

					$this->assertGreaterThanOrEqual($scale->width, $decoded->width, $case);
					$this->assertGreaterThanOrEqual($scale->height, $decoded->height, $case);
				}
			}
		}
	}

	public function testSize(): void
	{
		$source  = $this->source(1200, 800);
		$options = new Options(width: 300);
		$plan    = Plan::for($source, $options);

		$this->assertEquals(new Size(300, 200), $plan->size());
	}

	public function testToArray(): void
	{
		$source   = $this->source(1200, 800);
		$options  = new Options(width: 300, crop: 'top left');
		$defaults = new Defaults(quality: 80, strip: [Meta::Rights]);
		$plan     = Plan::for($source, $options, $defaults);

		$array  = $plan->toArray();
		$filled = Options::from($array);
		$again  = Plan::for($source, $filled);

		$this->assertSame([
			'quality'   => 80,
			'format'    => 'jpg',
			'interlace' => false,
			'strip'     => ['rights'],
			'width'     => 300,
			'crop'      => 'top left',
		], $array);

		$this->assertSame($array, $again->toArray());
		$this->assertEquals($plan->crop, $again->crop);
		$this->assertEquals($plan->size(), $again->size());
	}
}
