<?php

namespace Darkroom\Tests\Formats\Jpeg;

use Darkroom\Formats\Jpeg\Reader;
use Darkroom\Formats\Jpeg\Writer;
use Darkroom\Tests\Formats\FormatTestCase;

abstract class JpegTestCase extends FormatTestCase
{
	protected const string READER = Reader::class;
	protected const string WRITER = Writer::class;

	protected static function app2(string $profile, int $size = 65519): array
	{
		$parts    = str_split($profile, $size);
		$segments = [];

		foreach ($parts as $index => $part) {
			$head       = "ICC_PROFILE\0" . chr($index + 1) . chr(count($parts));
			$segments[] = self::segment(0xE2, $head . $part);
		}

		return $segments;
	}

	protected static function frame(
		int $width,
		int $height,
		int $marker = 0xC0
	): string {
		$size       = pack('nn', $height, $width);
		$components = "\x03\x01\x22\0\x02\x11\x01\x03\x11\x01";

		return self::segment($marker, "\x08" . $size . $components);
	}

	/**
	 * A JPEG file of 30 × 20 pixels with these segments before its image data
	 */
	protected static function image(string ...$segments): string
	{
		$quant = self::segment(0xDB, "\0" . str_repeat("\x01", 64));
		$frame = self::frame(30, 20);
		$scan  = self::segment(0xDA, "\x01\x01\0\0\x3F\0") . "\x12\xFF\0\x34";

		return self::jpeg(...$segments, ...[$quant, $frame, $scan, "\xFF\xD9"]);
	}

	/**
	 * An image index's APP2 data: version, number of images and their list
	 *
	 * @param list<array{int, int}> $images Size and offset of each image
	 */
	protected static function index(
		array $images,
		bool $little = false,
		int $tag = 0xB002
	): string {
		$short = $little === true ? 'v' : 'n';
		$long  = $little === true ? 'V' : 'N';
		$order = $little === true ? "II*\0" : "MM\0*";
		$list  = '';

		foreach ($images as [$size, $offset]) {
			$list .= pack($long . $long . $long . $short . $short, 0, $size, $offset, 0, 0);
		}

		// the list follows the IFD's three entries and its next offset
		$ifd = pack($short, 3) .
			pack($short . $short . $long, 0xB000, 7, 4) . '0100' .
			pack($short . $short . $long . $long, 0xB001, 4, 1, count($images)) .
			pack($short . $short . $long . $long, $tag, 7, strlen($list), 50) .
			pack($long, 0);

		return "MPF\0" . $order . pack($long, 8) . $ifd . $list;
	}

	/**
	 * The primary image with an index of it and `$image` between
	 * `$head` and `$tail`, followed by `$image`
	 */
	protected static function indexed(
		string $head,
		string $tail,
		string $image,
		bool $little = false
	): string {
		$blank   = self::index([[0, 0], [0, 0]], $little);
		$primary = strlen($head) + strlen($blank) + 4 + strlen($tail);

		// the offsets count from the index's TIFF header
		$tiff   = strlen($head) + 8;
		$images = [[$primary, 0], [strlen($image), $primary - $tiff]];
		$data   = self::index($images, $little);
		$index  = self::segment(0xE2, $data);

		return $head . $index . $tail . $image;
	}

	protected static function jpeg(string ...$segments): string
	{
		return "\xFF\xD8" . implode('', $segments);
	}

	/**
	 * XMP with nothing but Adobe's gain map version
	 */
	protected static function version(): string
	{
		$xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/">' .
			'<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' .
			'<rdf:Description rdf:about="" xmlns:hdrgm="http://ns.adobe.com/hdr-gain-map/1.0/" hdrgm:Version="1.0"/>' .
			'</rdf:RDF></x:xmpmeta>';

		return self::segment(0xE1, "http://ns.adobe.com/xap/1.0/\0" . $xmp);
	}

	protected static function xmp(): string
	{
		return self::segment(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta/>");
	}
}
