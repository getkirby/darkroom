<?php

namespace Darkroom\Tests;

use Darkroom\Driver;
use Darkroom\Format;
use Darkroom\Options;
use Darkroom\Orientation;
use Darkroom\Plan;
use Darkroom\Source;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Driver::class)]
class DriverTest extends TestCase
{
	public function testAnimated(): void
	{
		$still     = new Source(__DIR__ . '/fixtures/exif.jpg');
		$animated  = new Source(__DIR__ . '/fixtures/gif/animated.gif');
		$options   = new Options(format: Format::Webp);
		$driver    = new FakeDriver();
		$animating = new FakeDriver(['animate' => Format::cases()]);

		$this->assertFalse($driver->animated(Plan::for($still, $options)));
		$this->assertFalse($animating->animated(Plan::for($still, $options)));
		$this->assertFalse($driver->animated(Plan::for($animated, $options)));
		$this->assertTrue($animating->animated(Plan::for($animated, $options)));

		// probed only for an animated source
		$this->assertSame(['animate:Webp'], $driver->runs);
		$this->assertSame(['animate:Webp'], $animating->runs);
	}

	public function testCache(): void
	{
		$driver = new FakeDriver();
		$runs   = 0;
		$probe  = function () use (&$runs): string {
			$runs++;
			return 'result';
		};

		$this->assertSame('result', $driver->cache('a', $probe));
		$this->assertSame('result', $driver->cache('a', $probe));
		$this->assertSame(1, $runs);

		$this->assertSame('result', $driver->cache('b', $probe));
		$this->assertSame(2, $runs);
	}

	public function testCacheNull(): void
	{
		$driver = new FakeDriver();
		$runs   = 0;
		$probe  = function () use (&$runs): null {
			$runs++;
			return null;
		};

		$this->assertNull($driver->cache('a', $probe));
		$this->assertNull($driver->cache('a', $probe));
		$this->assertSame(1, $runs);
	}

	public function testCacheProbes(): void
	{
		$driver = new FakeDriver(['read' => [Format::Jpeg]]);

		$this->assertTrue($driver->canRead(Format::Jpeg));
		$this->assertTrue($driver->canRead(Format::Jpeg));
		$this->assertFalse($driver->canRead(Format::Png));
		$this->assertFalse($driver->canRead(Format::Png));
		$this->assertSame(['read:Jpeg', 'read:Png'], $driver->runs);
	}

	public function testCacheProbesWrite(): void
	{
		$driver = new FakeDriver(['animate' => [Format::Gif]]);

		$driver->canAnimate(Format::Gif);
		$driver->canAnimate(Format::Gif);
		$driver->canWrite(Format::Gif);
		$driver->canWrite(Format::Gif);

		$this->assertSame(['animate:Gif', 'write:Gif'], $driver->runs);
	}

	public function testCanReadSource(): void
	{
		$file   = __DIR__ . '/fixtures/exif.jpg';
		$driver = new FakeDriver(['refuse' => [$file]]);
		$source = new Source($file);

		$format = $driver->canRead(Format::Jpeg);
		$read   = $driver->canRead($source);

		$this->assertTrue($format);
		$this->assertFalse($read);
	}

	public function testCanReadSourceFormat(): void
	{
		$driver = new FakeDriver(['read' => []]);
		$source = new Source(__DIR__ . '/fixtures/exif.jpg');

		$read = $driver->canRead($source);

		$this->assertFalse($read);
	}

	public function testCanReadSourceHdr(): void
	{
		$driver = new FakeDriver();
		$tones  = new FakeDriver(['tones' => true]);
		$source = new Source(__DIR__ . '/fixtures/heif/hdr.avif');
		$plain  = new Source(__DIR__ . '/fixtures/heif/plain.avif');

		$refused = $driver->canRead($source);
		$still   = $driver->canRead($plain);
		$first   = $tones->canRead($source);
		$second  = $tones->canRead($source);

		$this->assertFalse($refused);
		$this->assertTrue($still);
		$this->assertTrue($first);
		$this->assertTrue($second);

		// asks once
		$this->assertSame(['tones'], array_values(array_intersect($tones->runs, ['tones'])));
	}

	public function testConstruct(): void
	{
		$driver   = new FakeDriver();
		$settings = $driver->settings();

		$this->assertNull($settings['limit']);
		$this->assertSame(1, $settings['threads']);
	}

	public function testConstructSettings(): void
	{
		$driver = new FakeDriver([
			'threads' => 4,
			'limit'   => 1000,
			'quality' => 80,
		]);

		$settings = $driver->settings();

		$this->assertSame(4, $settings['threads']);
		$this->assertSame(1000, $settings['limit']);
		$this->assertArrayNotHasKey('quality', $settings);
	}

	public function testInfo(): void
	{
		$driver = new FakeDriver();

		$this->assertSame(['library' => null, 'version' => null], $driver->info());
	}

	public function testOrientation(): void
	{
		$source    = new Source(__DIR__ . '/fixtures/orientation/Landscape_6.jpg');
		$plan      = Plan::for($source, new Options());
		$driver    = new FakeDriver();
		$orienting = new FakeDriver(['orients' => true]);

		$this->assertSame(Orientation::Rotate90, $driver->orientation($plan));
		$this->assertSame(Orientation::None, $orienting->orientation($plan));
	}

	public function testOrients(): void
	{
		$driver = new FakeDriver();
		$source = new Source(__DIR__ . '/fixtures/exif.jpg');

		$this->assertFalse($driver->orients($source));
	}
}
