<?php

use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPhotoshopResource;
use Prado\IO\Image\TPrivacyCategory;

/**
 * One scrub of everything is the whole of it, whichever copies of a carrier a file holds.
 *
 * A file can hold a carrier more than once, and each copy either reads -- and holds a
 * name a scrub removes by category -- or does not, and is removed whole.  What a scrub
 * removes it finds first and removes afterwards, so a removal that was worked out by
 * where a copy stood ("every one but the first") meant something else once the copy ahead
 * of it had gone: of two color profiles that were none, the second was left in the file
 * for the next scrub to find.  Every pairing of a copy that reads and one that does not,
 * two and three to a file, in each container that has the carrier, is held here to the
 * one promise: a scrub leaves no marker, the file it leaves reports nothing unread, and a
 * second scrub removes nothing and changes nothing.
 */
class TCarrierCopiesTest extends PHPUnit\Framework\TestCase
{
	/** Every pairing of a copy that reads (`g`) and one that does not (`b`), two and three to a file. */
	private const Pairings = ['gg', 'gb', 'bg', 'bb', 'ggg', 'ggb', 'gbg', 'gbb', 'bgg', 'bgb', 'bbg', 'bbb'];

	/**
	 * Builds one copy of a carrier.
	 * @param string $carrier `exif`, `xmp`, `icc` or `8bim`.
	 * @param int $number Which copy it is, for the marker it holds.
	 * @param bool $reads Whether it reads as the carrier.  A profile that reads holds no
	 *   marker: a scrub keeps it as it is.
	 * @return string Its bytes.
	 */
	private static function copy(string $carrier, int $number, bool $reads): string
	{
		$marker = "SECRET-$carrier$number";
		if (!$reads) {
			return match ($carrier) {
				'xmp' => "<not-a-packet $marker",
				'icc' => str_pad("$marker ", 140, 'x'),
				default => "$marker not a block",
			};
		}
		if ($carrier === 'exif') {
			$exif = new TEXIF();
			$exif->setValueByName('Artist', $marker);
			$exif->setSignature('');
			return $exif->toBinary();
		}
		if ($carrier === 'xmp') {
			$xmp = new TXMP();
			$xmp->setProperty(TXMP::NS_DC, 'creator', [$marker]);
			return $xmp->toPacketText();
		}
		if ($carrier === 'icc') {
			return ICCProfileBuilder::sRgb();
		}
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ByLine] = $marker;
		$irb = new TPhotoshopIRB();
		$irb->setIPTC($iptc);
		return $irb->toBinary();
	}

	private static function segment(int $marker, string $payload): string
	{
		return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
	}

	private static function jpeg(string $segments): string
	{
		return "\xFF\xD8" . $segments
			. "\xFF\xDB" . pack('n', 67) . "\0" . str_repeat("\x01", 64)
			. "\xFF\xC0" . pack('nCnnC', 11, 8, 1, 1, 1) . "\x01\x11\x00"
			. "\xFF\xDA" . pack('nC', 8, 1) . "\x01\x00\x00\x3F\x00" . "\x00\xFF\xD9";
	}

	private static function pngChunk(string $type, string $data): string
	{
		return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
	}

	private static function png(string $chunks): string
	{
		return "\x89PNG\r\n\x1A\n" . self::pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0)) . $chunks
			. self::pngChunk('IDAT', (string) gzcompress("\0\0")) . self::pngChunk('IEND', '');
	}

	private static function rawProfile(string $name, string $bytes): string
	{
		return self::pngChunk('zTXt', "Raw profile type $name\0\0" . gzcompress("\n$name\n" . sprintf('%8d', strlen($bytes)) . "\n" . chunk_split(bin2hex($bytes), 72, "\n")));
	}

	private static function webp(string $chunks, int $flags): string
	{
		$body = 'WEBP' . ContainerFixtures::chunk('VP8X', chr($flags) . str_repeat("\0", 9)) . $chunks
			. ContainerFixtures::chunk('VP8 ', "\x10\x00\x00\x9D\x01\x2A\x01\x00\x01\x00" . str_repeat("\0", 6));
		return 'RIFF' . pack('V', strlen($body)) . $body;
	}

	private static function gif(string $extensions): string
	{
		return 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 1, 0) . "\0\0\0\xFF\xFF\xFF" . $extensions
			. ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\x00" . ';';
	}

	private static function subBlocks(string $data): string
	{
		return implode('', array_map(static fn (string $block): string => chr(strlen($block)) . $block, str_split($data, 255))) . "\0";
	}

	/**
	 * Puts one copy of a carrier in the form a place of a container gives it.
	 * @param string $place The container and the place, as {@see places()} names them.
	 * @param string $bytes The copy.
	 * @return string The segment, chunk or extension.
	 */
	private static function part(string $place, string $bytes): string
	{
		return match ($place) {
			'JPEG exif' => self::segment(0xE1, "Exif\0\0" . $bytes),
			'JPEG xmp' => self::segment(0xE1, "http://ns.adobe.com/xap/1.0/\0" . $bytes),
			'JPEG icc' => self::segment(0xE2, "ICC_PROFILE\0\x01\x01" . $bytes),
			'PNG exif' => self::pngChunk('eXIf', $bytes),
			'PNG xmp' => self::pngChunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . $bytes),
			'PNG xmp deflated' => self::pngChunk('iTXt', "XML:com.adobe.xmp\0\1\0\0\0" . gzcompress($bytes)),
			'PNG icc' => self::pngChunk('iCCP', "icc\0\0" . gzcompress($bytes)),
			'PNG raw exif' => self::rawProfile('exif', $bytes),
			'PNG raw icc' => self::rawProfile('icc', $bytes),
			'PNG raw 8bim' => self::rawProfile('8bim', $bytes),
			'WebP exif' => ContainerFixtures::chunk('EXIF', $bytes),
			'WebP xmp' => ContainerFixtures::chunk('XMP ', $bytes),
			'WebP icc' => ContainerFixtures::chunk('ICCP', $bytes),
			'GIF xmp' => "!\xFF\x0BXMP DataXMP" . $bytes . "\x01" . implode('', array_map('chr', range(255, 0))) . "\0",
			'GIF icc' => "!\xFF\x0BICCRGBG1012" . self::subBlocks($bytes),
		};
	}

	/**
	 * Wraps the parts of a file in the smallest file of a container that holds them.
	 * @param string $format `JPEG`, `PNG`, `WebP` or `GIF`.
	 * @param string $parts The segments, chunks or extensions.
	 * @return string The file.
	 */
	private static function file(string $format, string $parts): string
	{
		return match ($format) {
			'JPEG' => self::jpeg($parts),
			'PNG' => self::png($parts),
			'WebP' => self::webp($parts, 0x2C),
			'GIF' => self::gif($parts),
		};
	}

	/**
	 * Finds the markers a file holds: as they are, and in whatever of it inflates, the
	 * hexadecimal of a raw profile read as the bytes it stands for.
	 * @param string $bytes The file.
	 * @return string[] The markers.
	 */
	private static function markers(string $bytes): array
	{
		$texts = [$bytes];
		// Only a PNG deflates what it holds, and its tests are not run where nothing inflates.
		for ($at = 0; str_starts_with($bytes, "\x89PNG") && ($at = strpos($bytes, "\x78", $at)) !== false; $at++) {
			$inflated = @gzuncompress(substr($bytes, $at));
			if ($inflated !== false) {
				$texts[] = $inflated;
				$texts[] = (string) @hex2bin((string) preg_replace('/^\s*\w+\s+\d+\s|\s+/', '', $inflated));
			}
		}
		preg_match_all('/SECRET-\w+/', implode("\n", $texts), $found);
		return array_values(array_unique($found[0]));
	}

	/**
	 * Scrubs a file of everything and says what is wrong with what is left.
	 * @param string $bytes The file.
	 * @return string What a scrub left undone, or '' when it left nothing.
	 */
	private static function scrubOnce(string $bytes): string
	{
		$file = TImageFile::fromString($bytes);
		$file->clearPrivateData();
		$out = $file->toBinary();
		$again = TImageFile::fromString($out);
		$report = array_keys($again->getUnreadData());
		$more = $again->clearPrivateData();
		$wrong = [];
		if (($left = self::markers($out)) !== []) {
			$wrong[] = 'left ' . implode(' ', $left);
		}
		if ($report !== []) {
			$wrong[] = 'still reports ' . implode(', ', $report);
		}
		if ($more !== 0 || $again->toBinary() !== $out) {
			$wrong[] = "a second scrub removed $more";
		}
		return implode('; ', $wrong);
	}

	/** @return array<string, array{0: string, 1: string}> Each place a container keeps a carrier in, and the carrier. */
	public static function places(): array
	{
		$places = [];
		foreach ([
			'JPEG exif' => 'exif', 'JPEG xmp' => 'xmp', 'JPEG icc' => 'icc',
			'PNG exif' => 'exif', 'PNG xmp' => 'xmp', 'PNG xmp deflated' => 'xmp', 'PNG icc' => 'icc',
			'PNG raw exif' => 'exif', 'PNG raw icc' => 'icc', 'PNG raw 8bim' => '8bim',
			'WebP exif' => 'exif', 'WebP xmp' => 'xmp', 'WebP icc' => 'icc',
			'GIF xmp' => 'xmp', 'GIF icc' => 'icc',
		] as $place => $carrier) {
			$places[$place] = [$place, $carrier];
		}
		return $places;
	}

	/** @dataProvider places */
	public function testOneScrubCleansEveryPairingOfCopiesThatReadAndCopiesThatDoNot(string $place, string $carrier)
	{
		$format = explode(' ', $place)[0];
		if ($format === 'PNG') {
			TestExtensions::requireZlib();
		}
		$wrong = [];
		foreach (self::Pairings as $pairing) {
			$parts = '';
			foreach (str_split($pairing) as $index => $reads) {
				$parts .= self::part($place, self::copy($carrier, $index + 1, $reads === 'g'));
			}
			$found = self::scrubOnce(self::file($format, $parts));
			if ($found !== '') {
				$wrong[] = "$pairing: $found";
			}
		}
		self::assertSame([], $wrong, $place);
	}

	public function testWhatASingleScrubFindsInSeveralKindsItRemovesInAnyOrder()
	{
		TestExtensions::requireZlib();
		$bad = static fn (string $place, string $carrier, int $number): string => self::part($place, self::copy($carrier, $number, false));
		$vp8 = ContainerFixtures::chunk('VP8 ', "\x10\x00\x00\x9D\x01\x2A\x01\x00\x01\x00" . str_repeat("\0", 6));
		$header = ContainerFixtures::chunk('VP8X', "\x10" . str_repeat("\0", 9));
		$riff = static fn (string $chunks): string => 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WEBP' . $chunks;
		$wrong = [];
		foreach ([
			// Two chunks of a kind that may stand once, neither in the form of its type: the
			// first is out of form and the second a second one, and each is one removal.
			'PNG two scales' => self::png(self::pngChunk('sCAL', "\x01SECRET-scal1") . self::pngChunk('sCAL', "\x01SECRET-scal2")),
			'PNG two calibrations' => self::png(self::pngChunk('pCAL', 'SECRET-pcal1') . self::pngChunk('pCAL', 'SECRET-pcal2')),
			// A chunk of another kind between two of one, removed ahead of them.
			'PNG profiles about a private chunk' => self::png($bad('PNG icc', 'icc', 1) . self::pngChunk('prVt', 'SECRET-private') . $bad('PNG icc', 'icc', 2)),
			// Every carrier at once, twice, none of them reading.
			'PNG every carrier' => self::png($bad('PNG icc', 'icc', 1) . $bad('PNG icc', 'icc', 2) . $bad('PNG exif', 'exif', 1) . $bad('PNG exif', 'exif', 2) . $bad('PNG xmp', 'xmp', 1) . $bad('PNG xmp deflated', 'xmp', 2) . $bad('PNG raw 8bim', '8bim', 1) . $bad('PNG raw exif', 'exif', 3)),
			'JPEG every carrier' => self::jpeg($bad('JPEG exif', 'exif', 1) . $bad('JPEG xmp', 'xmp', 1) . $bad('JPEG icc', 'icc', 1) . $bad('JPEG icc', 'icc', 2) . $bad('JPEG xmp', 'xmp', 2) . $bad('JPEG exif', 'exif', 2)),
			'WebP every carrier' => self::webp($bad('WebP icc', 'icc', 1) . $bad('WebP icc', 'icc', 2) . $bad('WebP exif', 'exif', 1) . $bad('WebP xmp', 'xmp', 1) . $bad('WebP exif', 'exif', 2) . $bad('WebP xmp', 'xmp', 2), 0x2C),
			'GIF every carrier' => self::gif($bad('GIF icc', 'icc', 1) . $bad('GIF xmp', 'xmp', 1) . $bad('GIF icc', 'icc', 2) . $bad('GIF xmp', 'xmp', 2)),
			// A chunk whose place is told by what stands ahead of it: the header of a file
			// that opens with a chunk of no known purpose, and the plane that goes by it.
			'WebP header behind a private chunk' => $riff(ContainerFixtures::chunk('SECR', 'SECRET-unknown') . $header . ContainerFixtures::chunk('ALPH', "\0SECRET-alpha") . $vp8),
			'WebP two headers' => $riff($header . ContainerFixtures::chunk('VP8X', 'SECRET-header') . $vp8),
			'WebP two planes' => $riff($header . ContainerFixtures::chunk('ALPH', "\0SECRET-alpha1") . ContainerFixtures::chunk('ALPH', "\0SECRET-alpha2") . $vp8),
		] as $case => $bytes) {
			$found = self::scrubOnce($bytes);
			if ($found !== '') {
				$wrong[] = "$case: $found";
			}
		}
		self::assertSame([], $wrong);
	}

	public function testACopyThatReadsIsCleanedAndKeptWhateverStoodAheadOfIt()
	{
		TestExtensions::requireZlib();
		$packet = new TXMP();
		$packet->setProperty(TXMP::NS_DC, 'creator', ['SECRET-creator']);
		$packet->setProperty(TXMP::NS_DC, 'format', 'image/png');
		$block = new TEXIF();
		$block->setValueByName('Artist', 'SECRET-artist');
		$block->setValueByName('Orientation', 6);
		$block->setSignature('');

		// A packet that does not read is removed as the chunk it is, and the one after it,
		// which reads, is a copy like any other: cleaned of the names in it and kept.
		foreach ([
			self::png(self::part('PNG xmp', self::copy('xmp', 1, false)) . self::part('PNG xmp', $packet->toPacketText())),
			self::webp(self::part('WebP xmp', self::copy('xmp', 1, false)) . self::part('WebP xmp', $packet->toPacketText()), 0x04),
		] as $bytes) {
			$file = TImageFile::fromString($bytes);
			$file->clearPrivateData();
			$again = TImageFile::fromString($file->toBinary());
			self::assertSame([[], 'image/png', []], [self::markers($file->toBinary()), $again->getXMP()?->getProperty(TXMP::NS_DC, 'format'), $again->getUnreadData()], $file->getFormat());
		}

		// So is a second Exif block of a WebP behind one that does not read.
		$file = TImageFile::fromString(self::webp(self::part('WebP exif', self::copy('exif', 1, false)) . self::part('WebP exif', $block->toBinary()), 0x08));
		$file->clearPrivateData();
		$again = TImageFile::fromString($file->toBinary());
		self::assertSame([[], 6, []], [self::markers($file->toBinary()), $again->getEXIF()?->getValueByName('Orientation'), $again->getUnreadData()]);

		// A color profile is read once: a second one is an unread carrier whatever it
		// holds, and goes with the first that was none.
		$file = TImageFile::fromString(self::png(self::part('PNG icc', self::copy('icc', 1, false)) . self::part('PNG icc', self::copy('icc', 2, true))));
		self::assertSame(2, $file->clearPrivateData());
		self::assertStringNotContainsString('iCCP', $file->toBinary());
	}

	public function testAProfileIsHeldToWhatAProfileIsWhereItLiesInEveryFormat()
	{
		TestExtensions::requireZlib();
		// A profile that reads stays through a scrub, and is held to what a profile is: a
		// tag its writer kept for itself goes, and so does what the chunk, the segment or
		// the extension holds past the end of the profile.  The two are found together
		// and removed one after the other, and each removal is of the profile the file
		// holds by then: the profile that was found, put back cut, was the tag put back.
		$plain = ICCProfileBuilder::sRgb();
		$tags = TICCProfile::parse($plain)->getTagSignatures();
		$tagged = TICCProfile::parse($plain);
		$tagged->setTag('zzzz', 'data' . "\0\0\0\0" . 'SECRET-private');
		$tagged = $tagged->toBinary();
		$only = ICCProfileBuilder::build(['zzzz' => 'data' . "\0\0\0\0" . 'SECRET-private']);
		$unknown = 'ICC profile data of unknown purpose';
		$formats = [
			'PNG' => [static fn (string $profile): string => self::png(self::pngChunk('iCCP', "A writer's name\0\0" . gzcompress($profile))), 'bytes a chunk has no place for'],
			'WebP' => [static fn (string $profile): string => self::webp(self::part('WebP icc', $profile), 0x20), 'bytes after the color profile'],
			'JPEG' => [static fn (string $profile): string => self::jpeg(self::part('JPEG icc', $profile)), 'bytes after the end of the ICC profile'],
			'GIF' => [static fn (string $profile): string => self::gif(self::part('GIF icc', $profile)), 'bytes after the color profile'],
		];
		foreach ($formats as $format => [$file, $past]) {
			// The tag is reported, and removed by the category it is of and by no other.
			$image = TImageFile::fromString($file($tagged));
			self::assertSame([$unknown], array_keys($image->getUnreadData()), $format);
			self::assertSame(0, $image->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::UnreadCarrier), $format);
			self::assertSame(1, $image->clearPrivateData(TPrivacyCategory::UnknownBlock), $format);
			$kept = (string) TImageFile::fromString($image->toBinary())->getICCProfile();
			self::assertSame([$tags, false], [TICCProfile::parse($kept)?->getTagSignatures(), str_contains($kept, 'SECRET')], $format);

			// A default scrub leaves the profile without the tag and without what followed
			// it, and a second scrub finds nothing and changes nothing.
			$image = TImageFile::fromString($file($tagged . 'SECRET-tail'));
			self::assertSame([$unknown, $past], array_keys($image->getUnreadData()), $format);
			$image->clearPrivateData();
			$out = $image->toBinary();
			$again = TImageFile::fromString($out);
			$kept = (string) $again->getICCProfile();
			self::assertSame([$tags, false, []], [TICCProfile::parse($kept)?->getTagSignatures(), str_contains($kept, 'SECRET'), $again->getUnreadData()], $format);
			self::assertSame([0, bin2hex($out)], [$again->clearPrivateData(), bin2hex($again->toBinary())], $format);

			// A profile that is nothing but such a tag describes no color: it goes whole,
			// and what followed it has nothing left to be cut from.
			$image = TImageFile::fromString($file($only . 'SECRET-tail'));
			self::assertSame(2, $image->clearPrivateData(TPrivacyCategory::UnknownBlock), $format);
			$again = TImageFile::fromString($image->toBinary());
			self::assertSame([null, [], []], [$again->getICCProfile(), $again->getUnreadData(), self::markers($image->toBinary())], $format);

			// A profile ends where the last of its tags does, whatever its header states.
			// One that states less is not cut to that length, which left no profile at
			// all and a second scrub to remove what the first had made of it.
			$image = TImageFile::fromString($file(pack('N', 200) . substr($plain, 4) . 'SECRET-tail'));
			self::assertSame([$past], array_keys($image->getUnreadData()), $format);
			self::assertSame(1, $image->clearPrivateData(TPrivacyCategory::UnknownBlock), $format);
			$again = TImageFile::fromString($image->toBinary());
			$kept = (string) $again->getICCProfile();
			self::assertSame([$tags, false, []], [TICCProfile::parse($kept)?->getTagSignatures(), str_contains($kept, 'SECRET'), $again->getUnreadData()], $format);
		}

		// A PNG's profile is written into the chunk it was read from, under the name it
		// had there and deflated as it was.
		$png = TImageFile::fromString($formats['PNG'][0]($tagged));
		$png->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertStringContainsString("iCCPA writer's name\0\0\x78", $png->toBinary());
	}

	public function testTheTextOfAProfileGoesByItsCategoryWhereItLiesInEveryFormat()
	{
		TestExtensions::requireZlib();
		// Beside its description and its copyright a profile holds text a profiling tool
		// fills with whatever it is given -- the maker and the model of the device, the
		// characterization target -- and when and on what it was made.  Each went through
		// every scrub, and nothing reported it.
		$private = [
			'dmnd' => ICCProfileBuilder::descTag('SECRET-maker'),
			'dmdd' => ICCProfileBuilder::mlucTag('SECRET-model'),
			'targ' => ICCProfileBuilder::textTag('SECRET-target, ORIGINATOR "A. Person"'),
			'calt' => 'dtim' . "\0\0\0\0" . pack('n6', 2026, 1, 2, 3, 4, 5),
			'mmod' => 'mmod' . "\0\0\0\0" . 'SECRET-serial',
		];
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		foreach ($private as $signature => $content) {
			$profile->setTag($signature, $content);
		}
		$profile = $profile->toBinary();
		$colour = TICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures();
		$formats = [
			'PNG' => static fn (string $bytes): string => self::png(self::pngChunk('iCCP', "A writer's name\0\0" . gzcompress($bytes))),
			'WebP' => static fn (string $bytes): string => self::webp(self::part('WebP icc', $bytes), 0x20),
			'JPEG' => static fn (string $bytes): string => self::jpeg(self::part('JPEG icc', $bytes)),
			'GIF' => static fn (string $bytes): string => self::gif(self::part('GIF icc', $bytes)),
		];
		foreach ($formats as $format => $file) {
			$image = TImageFile::fromString($file($profile));
			self::assertSame([], $image->getUnreadData(), $format);
			self::assertSame(0, $image->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Unread), $format);
			self::assertSame(2, $image->clearPrivateData(TPrivacyCategory::CameraModel), $format);
			$kept = TICCProfile::parse((string) TImageFile::fromString($image->toBinary())->getICCProfile());
			self::assertSame([...$colour, 'targ', 'calt', 'mmod'], $kept->getTagSignatures(), $format);

			// The rest go with the categories they are of, and the description and the
			// copyright stay; so does a PNG's chunk, without the name it was given.
			self::assertSame($format === 'PNG' ? 4 : 3, $image->clearPrivateData(), $format);
			$out = $image->toBinary();
			$again = TImageFile::fromString($out);
			$kept = TICCProfile::parse((string) $again->getICCProfile());
			self::assertSame([$colour, 'sRGB built for tests', 'Public Domain', [], []], [$kept->getTagSignatures(), $kept->getDescription(), $kept->getCopyright(), self::markers($out), $again->getUnreadData()], $format);
			self::assertSame([0, bin2hex($out)], [$again->clearPrivateData(), bin2hex($again->toBinary())], $format);

			// A profile that is nothing but such tags describes no color, and goes whole.
			$image = TImageFile::fromString($file(ICCProfileBuilder::build($private)));
			self::assertSame(5, $image->clearPrivateData(), $format);
			self::assertSame([null, []], [TImageFile::fromString($image->toBinary())->getICCProfile(), self::markers($image->toBinary())], $format);
		}

		// A PNG's profile is written into the chunk it was read from, under the name it
		// had there and deflated as it was.
		$png = TImageFile::fromString($formats['PNG']($profile));
		$png->clearPrivateData(TPrivacyCategory::Timestamp);
		self::assertStringContainsString("iCCPA writer's name\0\0\x78", $png->toBinary());
	}

	public function testTheHeaderOfAProfileIsClearedByCategoryOnlyWhereAsked()
	{
		TestExtensions::requireZlib();
		// The header of a profile names when it was made, the device and the software that
		// made it.  A scrub keeps it, as a shared profile is known by it; a container asked
		// to clears it by category in every profile it holds, the copy in a Photoshop
		// resource block among them.
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setDateTime('2024-05-06 07:08:09+00:00');
		$profile->setManufacturer('SECm');
		$profile->setModel('SECd');
		$profile->setCreator('SECc');
		$profile = $profile->toBinary();
		$fields = ['DateTime' => '2024-05-06 07:08:09', 'Manufacturer' => 'SECm', 'Model' => 'SECd', 'Creator' => 'SECc'];
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::ICCProfile, $profile));
		$exif = new TEXIF();
		$exif->setIRB($irb);
		$exif->setSignature('');
		$formats = [
			'PNG' => [
				self::png(self::pngChunk('iCCP', "ICC Profile\0\0" . gzcompress($profile)) . self::part('PNG raw 8bim', $irb->toBinary()) . self::part('PNG raw 8bim', $irb->toBinary())
					. self::part('PNG xmp', (new TXMP())->toPacketText()) . self::part('PNG xmp', (new TXMP())->toPacketText())),
				['ICC profile', 'PhotoshopIRB copy of ICC profile', 'other Photoshop: copy of ICC profile'],
			],
			'WebP' => [self::webp(self::part('WebP icc', $profile), 0x20), ['ICC profile']],
			'JPEG' => [
				self::jpeg(self::part('JPEG exif', $exif->toBinary()) . self::part('JPEG icc', $profile) . self::segment(0xED, "Photoshop 3.0\0" . $irb->toBinary())),
				['ICC profile', 'EXIF field holding a Photoshop resource block: copy of ICC profile', 'PhotoshopIRB copy of ICC profile'],
			],
			'GIF' => [self::gif(self::part('GIF icc', $profile)), ['ICC profile']],
		];
		foreach ($formats as $format => [$bytes, $places]) {
			$image = TImageFile::fromString($bytes);
			self::assertSame(
				[array_fill_keys($places, $fields), array_fill_keys($places, ['Manufacturer' => 'SECm', 'Model' => 'SECd'])],
				[$image->getProfileHeaderFields(), $image->getProfileHeaderFields(TPrivacyCategory::CameraModel)],
				$format,
			);
			// Not asked, a scrub of everything leaves the header byte for byte.
			self::assertSame([false, 0, $bytes], [$image->getClearProfileHeader(), $image->clearPrivateData(), $image->toBinary()], $format);

			// Asked, each field goes with its category and no other, in every profile.
			$image->setClearProfileHeader(true);
			$count = count($places);
			$removed = [];
			foreach ([TPrivacyCategory::Location, TPrivacyCategory::Timestamp, TPrivacyCategory::CameraModel, TPrivacyCategory::Software] as $category) {
				$removed[] = $image->clearPrivateData($category);
			}
			self::assertSame([0, $count, 2 * $count, $count], $removed, $format);
			$again = TImageFile::fromString($image->toBinary());
			$again->setClearProfileHeader(true);
			self::assertSame([[], 0, 'sRGB built for tests', null], [$again->getProfileHeaderFields(), $again->clearPrivateData(), TICCProfile::parse((string) $again->getICCProfile())->getDescription(), TICCProfile::parse((string) $again->getICCProfile())->getProfileId()], $format);
		}
		// No profile, and bytes that are no profile, say nothing.
		$image = TImageFile::fromString(self::jpeg(''));
		$none = $image->getProfileHeaderFields();
		$image->setICCProfile('not a profile');
		self::assertSame([[], []], [$none, $image->getProfileHeaderFields()]);
	}
}
