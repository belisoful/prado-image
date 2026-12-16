<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\ICC\TICCTransform;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TTIFF;

class TICCProfileTest extends PHPUnit\Framework\TestCase
{
	public function testParseHeaderFields()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertInstanceOf(TICCProfile::class, $profile);

		self::assertSame(strlen(ICCProfileBuilder::sRgb()), $profile->getSize());
		self::assertSame(0x02300000, $profile->getVersion());
		self::assertSame('2.3.0', $profile->getVersionString());
		self::assertSame(TICCProfile::ClassDisplay, $profile->getDeviceClass());
		self::assertSame(TICCProfile::SpaceRgb, $profile->getColorSpace());
		self::assertSame(TICCProfile::SpaceXyz, $profile->getConnectionSpace());
		self::assertSame(TICCProfile::IntentPerceptual, $profile->getRenderingIntent());
		self::assertSame('2026-01-01 00:00:00', $profile->getDateTime());
		self::assertSame('APPL', $profile->getPlatform());
		self::assertSame('    ', $profile->getManufacturer());
		self::assertSame('    ', $profile->getModel());
		self::assertSame('    ', $profile->getCreator());
		self::assertNull($profile->getProfileId());

		$illuminant = $profile->getIlluminant();
		self::assertEqualsWithDelta(0.9642, $illuminant[0], 0.0001);
		self::assertEqualsWithDelta(1.0, $illuminant[1], 0.0001);
		self::assertEqualsWithDelta(0.8249, $illuminant[2], 0.0001);
	}

	public function testUnsetDateAndVersion4()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::build(
			['desc' => ICCProfileBuilder::descTag('No date')],
			['date' => [0, 0, 0, 0, 0, 0], 'version' => 0x04300000],
		));
		self::assertNull($profile->getDateTime());
		self::assertSame('4.3.0', $profile->getVersionString());
	}

	public function testTextTagForms()
	{
		// Version 2 textDescriptionType, version 4 multiLocalizedUnicodeType, and textType.
		self::assertSame('sRGB built for tests', TICCProfile::parse(ICCProfileBuilder::sRgb())->getDescription());
		self::assertSame('Public Domain', TICCProfile::parse(ICCProfileBuilder::sRgb())->getCopyright());
		self::assertSame('Wide gamut built for tests', TICCProfile::parse(ICCProfileBuilder::wideGamut())->getDescription());

		// Non-ASCII survives the UTF-16BE decoding of an mluc tag.
		$profile = TICCProfile::parse(ICCProfileBuilder::build(['desc' => ICCProfileBuilder::mlucTag('Profil couleur — sRGB ✓')]));
		self::assertSame('Profil couleur — sRGB ✓', $profile->getDescription());

		// An absent, empty, or foreign-typed tag reports null rather than guessing.
		self::assertNull(TICCProfile::parse(ICCProfileBuilder::wideGamut())->getCopyright());
		self::assertNull(TICCProfile::parse(ICCProfileBuilder::build(['desc' => ICCProfileBuilder::xyzTag(1, 1, 1)]))->getDescription());
		self::assertNull(TICCProfile::parse(ICCProfileBuilder::build(['desc' => 'mluc' . str_repeat("\0", 12)]))->getDescription());
		self::assertNull(TICCProfile::parse(ICCProfileBuilder::build(['desc' => 'desc' . "\0\0\0\0"]))->getDescription());
		self::assertNull(TICCProfile::parse(ICCProfileBuilder::build(['desc' => 'text']))->getDescription());
	}

	public function testTagAccess()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertSame(
			['desc', 'wtpt', 'rXYZ', 'gXYZ', 'bXYZ', 'rTRC', 'gTRC', 'bTRC', 'cprt'],
			$profile->getTagSignatures(),
		);
		self::assertTrue($profile->hasTag('wtpt'));
		self::assertFalse($profile->hasTag('A2B0'));
		self::assertNull($profile->getTag('A2B0'));
		self::assertSame('XYZ ', $profile->getTagType('wtpt'));
		self::assertSame('para', $profile->getTagType('rTRC'));
		self::assertNull($profile->getTagType('A2B0'));
	}

	public function testEditAndRecompose()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());

		$profile->setTag('cprt', ICCProfileBuilder::textTag('Prado License BSD 3 Paragraph'));
		$profile->setTag('desc', null);
		$profile->setTag('tech', ICCProfileBuilder::textTag('CRT '));
		$profile->setRenderingIntent(TICCProfile::IntentRelativeColorimetric);

		$reparsed = TICCProfile::parse($profile->toBinary());
		self::assertInstanceOf(TICCProfile::class, $reparsed);
		self::assertSame('Prado License BSD 3 Paragraph', $reparsed->getCopyright());
		self::assertNull($reparsed->getDescription());
		self::assertFalse($reparsed->hasTag('desc'));
		self::assertTrue($reparsed->hasTag('tech'));
		self::assertSame(TICCProfile::IntentRelativeColorimetric, $reparsed->getRenderingIntent());

		// The recomposed size is declared correctly, and the color math survives.
		self::assertSame(strlen($profile->toBinary()), $reparsed->getSize());
		self::assertTrue($reparsed->getIsMatrixShaper());
	}

	public function testEditingClearsTheProfileId()
	{
		$identified = ICCProfileBuilder::build(
			['desc' => ICCProfileBuilder::descTag('Identified')],
			['id' => str_repeat("\x11", 16)],
		);
		$profile = TICCProfile::parse($identified);
		self::assertSame(str_repeat("\x11", 16), $profile->getProfileId());

		// An untouched profile keeps its digest; an edited one drops it rather than
		// carrying a digest that no longer matches the bytes.
		self::assertSame(str_repeat("\x11", 16), TICCProfile::parse($profile->toBinary())->getProfileId());
		$profile->setTag('cprt', ICCProfileBuilder::textTag('Edited'));
		self::assertNull(TICCProfile::parse($profile->toBinary())->getProfileId());
	}

	public function testRepeatedTagContentSharesOneBlock()
	{
		// A profile that was only read is written as the bytes it was read from, its
		// stored id still the digest of them.
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertSame(bin2hex(ICCProfileBuilder::sRgb()), bin2hex($profile->toBinary()));

		// Laid out afresh once it is changed, the three identical tone curves of a real
		// profile are stored once.
		$profile->setTag('cprt', ICCProfileBuilder::textTag('Edited'));
		$bytes = $profile->toBinary();
		$reparsed = TICCProfile::parse($bytes);
		self::assertSame($profile->getTag('rTRC'), $reparsed->getTag('bTRC'));

		$curve = (string) $profile->getTag('rTRC');
		self::assertSame(1, substr_count($bytes, $curve), 'the shared curve should appear once');
	}

	public function testSetTagRejectsAMalformedSignature()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::expectException(TInvalidDataValueException::class);
		$profile->setTag('toolong', ICCProfileBuilder::textTag('x'));
	}

	public function testSetRenderingIntentRejectsAnUnknownIntent()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setRenderingIntent(TICCProfile::IntentAbsoluteColorimetric);
		self::assertSame(3, $profile->getRenderingIntent());

		self::expectException(TInvalidDataValueException::class);
		$profile->setRenderingIntent(4);
	}

	public function testParseRejectsNonProfiles()
	{
		self::assertNull(TICCProfile::parse(''));
		self::assertNull(TICCProfile::parse(str_repeat("\0", 100)));
		// 132 bytes without the 'acsp' signature.
		self::assertNull(TICCProfile::parse(str_repeat("\0", 132)));
		// An absurd tag count, and a count the data cannot cover.
		$profile = ICCProfileBuilder::sRgb();
		self::assertNull(TICCProfile::parse(substr($profile, 0, 128) . pack('N', 0x10000) . substr($profile, 132)));
		self::assertNull(TICCProfile::parse(substr($profile, 0, 128) . pack('N', 500) . substr($profile, 132)));
	}

	public function testTruncatedTagIsDropped()
	{
		// A tag pointing past the end of the data is skipped, leaving the rest readable.
		$profile = TICCProfile::parse(ICCProfileBuilder::build([
			'desc' => ICCProfileBuilder::descTag('Partly readable'),
			'cprt' => ICCProfileBuilder::textTag('Public Domain'),
		]));
		$bytes = $profile->toBinary();
		$broken = substr($bytes, 0, 128 + 4 + 12) . 'cprt' . pack('N', 0xFFFF) . pack('N', 32) . substr($bytes, 128 + 4 + 24);

		$reparsed = TICCProfile::parse($broken);
		self::assertInstanceOf(TICCProfile::class, $reparsed);
		self::assertSame('Partly readable', $reparsed->getDescription());
		self::assertFalse($reparsed->hasTag('cprt'));
	}

	public function testMatrixAndWhitePoint()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertTrue($profile->getIsMatrixShaper());
		self::assertFalse($profile->getIsLutBased());

		$white = (array) $profile->getWhitePoint();
		self::assertEqualsWithDelta([0.9642, 1.0, 0.8249], $white, 0.0001);

		// The colorant matrix holds the primaries as columns, so the row sums are the
		// white point the primaries add up to.
		$matrix = (array) $profile->getMatrix();
		self::assertCount(3, $matrix);
		self::assertEqualsWithDelta(0.4360, $matrix[0][0], 0.0001);
		self::assertEqualsWithDelta(0.3851, $matrix[0][1], 0.0001);
		self::assertEqualsWithDelta(0.1431, $matrix[0][2], 0.0001);
		for ($row = 0; $row < 3; $row++) {
			self::assertEqualsWithDelta($white[$row], array_sum($matrix[$row]), 0.001, "row $row");
		}
	}

	public function testLutProfileIsReadButNotMatrixShaped()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::cmykLut());
		self::assertSame(TICCProfile::SpaceCmyk, $profile->getColorSpace());
		self::assertSame(TICCProfile::ClassOutput, $profile->getDeviceClass());
		self::assertSame(TICCProfile::IntentRelativeColorimetric, $profile->getRenderingIntent());
		self::assertTrue($profile->getIsLutBased());
		self::assertFalse($profile->getIsMatrixShaper());
		self::assertNull($profile->getMatrix());
		self::assertNull($profile->getToneCurves());
		self::assertSame('mft2', $profile->getTagType('A2B0'));

		// It still rewrites faithfully: the tables survive untouched.
		$reparsed = TICCProfile::parse($profile->toBinary());
		self::assertSame($profile->getTag('A2B0'), $reparsed->getTag('A2B0'));
	}

	public function testMatrixShaperNeedsEveryTagAndAnRgbSpace()
	{
		// A grayscale profile carries a kTRC, not the three curves.
		$gray = TICCProfile::parse(ICCProfileBuilder::build([
			'wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249),
			'kTRC' => ICCProfileBuilder::curvGamma(2.2),
		], ['space' => 'GRAY']));
		self::assertFalse($gray->getIsMatrixShaper());
		self::assertNull($gray->getWhitePoint() === null ? null : $gray->getMatrix());

		// Missing one colorant, and a Lab connection space, both disqualify.
		$partial = TICCProfile::parse(ICCProfileBuilder::build([
			'rXYZ' => ICCProfileBuilder::xyzTag(0.4360, 0.2225, 0.0139),
			'gXYZ' => ICCProfileBuilder::xyzTag(0.3851, 0.7169, 0.0971),
			'rTRC' => ICCProfileBuilder::curvGamma(2.2),
			'gTRC' => ICCProfileBuilder::curvGamma(2.2),
			'bTRC' => ICCProfileBuilder::curvGamma(2.2),
		]));
		self::assertFalse($partial->getIsMatrixShaper());
		self::assertNull($partial->getMatrix());

		$lab = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertTrue($lab->getIsMatrixShaper());
		$labBytes = substr($lab->toBinary(), 0, 20) . 'Lab ' . substr($lab->toBinary(), 24);
		self::assertFalse(TICCProfile::parse($labBytes)->getIsMatrixShaper());

		// A malformed colorant tag reports null instead of a partial matrix.
		$malformed = TICCProfile::parse(ICCProfileBuilder::build([
			'rXYZ' => 'XYZ ' . "\0\0\0\0",
			'gXYZ' => ICCProfileBuilder::xyzTag(0.3851, 0.7169, 0.0971),
			'bXYZ' => ICCProfileBuilder::xyzTag(0.1431, 0.0606, 0.7141),
		]));
		self::assertNull($malformed->getMatrix());
		self::assertNull($malformed->getWhitePoint());
	}

	public function testDecodeCurveForms()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::build([
			'rTRC' => ICCProfileBuilder::curvIdentity(),
			'gTRC' => ICCProfileBuilder::curvGamma(2.2),
			'bTRC' => ICCProfileBuilder::curvTable([0.0, 0.25, 1.0]),
			'kTRC' => ICCProfileBuilder::paraCurve(3, [2.4, 1 / 1.055, 0.055 / 1.055, 1 / 12.92, 0.04045]),
		]));

		self::assertSame(['type' => 'identity'], $profile->decodeCurve('rTRC'));

		$gamma = (array) $profile->decodeCurve('gTRC');
		self::assertSame('gamma', $gamma['type']);
		self::assertEqualsWithDelta(2.19921875, $gamma['gamma'], 0.0001);

		$table = (array) $profile->decodeCurve('bTRC');
		self::assertSame('table', $table['type']);
		self::assertEqualsWithDelta([0.0, 0.25, 1.0], $table['samples'], 0.0001);

		$parametric = (array) $profile->decodeCurve('kTRC');
		self::assertSame('parametric', $parametric['type']);
		self::assertSame(3, $parametric['function']);
		self::assertCount(5, $parametric['parameters']);
		self::assertEqualsWithDelta(2.4, $parametric['parameters'][0], 0.0001);

		self::assertNull($profile->decodeCurve('mTRC'));
	}

	public function testDecodeCurveRejectsMalformedCurves()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::build([
			'aTRC' => 'sf32' . "\0\0\0\0" . pack('N', 1),                       // the wrong tag type
			'bTRC' => 'curv' . "\0\0\0\0" . pack('N', 40) . "\0\0\0\0",         // a count the data cannot cover
			'cTRC' => 'para' . "\0\0\0\0" . pack('n', 9) . "\0\0" . pack('N', 0), // an unknown function type
			'dTRC' => 'para' . "\0\0\0\0" . pack('n', 4) . "\0\0" . pack('N', 0), // too few parameters for type 4
			'eTRC' => 'curv' . "\0\0",                                          // truncated before the count
			'fTRC' => 'curv' . "\0\0\0\0" . pack('N', 1),                        // a gamma with no value after the count
		]));
		set_error_handler(static function (int $no, string $message): never {
			throw new \ErrorException($message, 0, $no);
		});
		try {
			foreach (['aTRC', 'bTRC', 'cTRC', 'dTRC', 'eTRC', 'fTRC'] as $signature) {
				self::assertNull($profile->decodeCurve($signature), $signature);
			}
		} finally {
			restore_error_handler();
		}
	}

	public function testToneCurvesRequireAllThree()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::build([
			'rTRC' => ICCProfileBuilder::curvGamma(2.2),
			'gTRC' => ICCProfileBuilder::curvGamma(2.2),
		]));
		self::assertNull($profile->getToneCurves());

		$curves = (array) TICCProfile::parse(ICCProfileBuilder::wideGamut())->getToneCurves();
		self::assertCount(3, $curves);
		self::assertSame('gamma', $curves[2]['type']);
	}

	public function testNegativeFixedPointValues()
	{
		// s15Fixed16 is signed; a negative colorant must not read as a huge positive.
		$profile = TICCProfile::parse(ICCProfileBuilder::build([
			'rXYZ' => ICCProfileBuilder::xyzTag(-0.25, 0.5, 0.0),
			'gXYZ' => ICCProfileBuilder::xyzTag(0.3851, 0.7169, 0.0971),
			'bXYZ' => ICCProfileBuilder::xyzTag(0.1431, 0.0606, 0.7141),
		]));
		$matrix = (array) $profile->getMatrix();
		self::assertEqualsWithDelta(-0.25, $matrix[0][0], 0.0001);
		self::assertEqualsWithDelta(0.5, $matrix[1][0], 0.0001);
	}

	//
	// ─── The write side: editing a profile rather than replacing it ──────────
	//

	public function testHeaderFieldsAreWritable()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());

		$profile->setCMMType('appl');
		$profile->setVersionString('4.3.0');
		$profile->setDeviceClass(TICCProfile::ClassOutput);
		$profile->setColorSpace(TICCProfile::SpaceCmyk);
		$profile->setConnectionSpace(TICCProfile::SpaceLab);
		$profile->setDateTime('2026-07-30 12:34:56');
		$profile->setPlatform('MSFT');
		$profile->setFlags(0x00000003);
		$profile->setManufacturer('ACME');
		$profile->setModel('MDL1');
		$profile->setAttributes(0x0000000100000002);
		$profile->setRenderingIntent(TICCProfile::IntentSaturation);
		$profile->setIlluminant([0.9642, 1.0, 0.8249]);
		$profile->setCreator('PRDO');

		$round = TICCProfile::parse($profile->toBinary());
		self::assertSame('appl', $round->getCMMType());
		self::assertSame(0x04300000, $round->getVersion());
		self::assertSame('4.3.0', $round->getVersionString());
		self::assertSame([4, 3, 0], [$round->getVersionMajor(), $round->getVersionMinor(), $round->getVersionBugFix()]);
		self::assertSame(TICCProfile::ClassOutput, $round->getDeviceClass());
		self::assertSame(TICCProfile::SpaceCmyk, $round->getColorSpace());
		self::assertSame(TICCProfile::SpaceLab, $round->getConnectionSpace());
		self::assertSame('2026-07-30 12:34:56', $round->getDateTime());
		self::assertSame('MSFT', $round->getPlatform());
		self::assertSame(0x00000003, $round->getFlags());
		self::assertSame('ACME', $round->getManufacturer());
		self::assertSame('MDL1', $round->getModel());
		self::assertSame(0x0000000100000002, $round->getAttributes());
		self::assertSame(TICCProfile::IntentSaturation, $round->getRenderingIntent());
		self::assertSame('PRDO', $round->getCreator());
		self::assertEqualsWithDelta([0.9642, 1.0, 0.8249], $round->getIlluminant(), 0.0001);
	}

	public function testVersionAndDateEdgeCases()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());

		// The minor and bug-fix parts are optional.
		$profile->setVersionString('2');
		self::assertSame('2.0.0', $profile->getVersionString());
		$profile->setVersion(0x02100000);
		self::assertSame('2.1.0', $profile->getVersionString());

		// A DateTimeInterface is taken as given and stored as UTC.
		$profile->setDateTime(new \DateTimeImmutable('2020-02-29 06:07:08', new \DateTimeZone('+02:00')));
		self::assertSame('2020-02-29 04:07:08', $profile->getDateTime());

		$profile->setDateTime(null);
		self::assertNull($profile->getDateTime());

		$signatures = ['a', 'ab', 'abc', 'abcd'];
		foreach ($signatures as $signature) {
			$profile->setCreator($signature);
			self::assertSame(str_pad($signature, 4, ' '), $profile->getCreator(), $signature);
		}
	}

	public function testVersionRejectsNonDottedDecimal()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::expectException(TInvalidDataValueException::class);
		$profile->setVersionString('four point three');
	}

	public function testDateRejectsNonsense()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::expectException(TInvalidDataValueException::class);
		$profile->setDateTime('not a date at all');
	}

	public function testSignatureLongerThanFourIsRejected()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::expectException(TInvalidDataValueException::class);
		$profile->setPlatform('TOOLONG');
	}

	public function testComputeProfileId()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertNull($profile->getProfileId());

		$digest = $profile->computeProfileId();
		self::assertSame(16, strlen($digest));
		self::assertSame($digest, $profile->getProfileId());

		// The stored digest matches the bytes: recomputing from the written profile
		// reproduces it, and the id survives the write because it is no longer stale.
		$round = TICCProfile::parse($profile->toBinary());
		self::assertSame(bin2hex($digest), bin2hex((string) $round->getProfileId()));
		self::assertSame(bin2hex($digest), bin2hex($round->computeProfileId()));

		// It is the specification's digest: flags, intent, and the id itself are zeroed.
		$bytes = $round->toBinary();
		$zeroed = substr_replace($bytes, str_repeat("\0", 16), 84, 16);
		$zeroed = substr_replace($zeroed, "\0\0\0\0", 44, 4);
		$zeroed = substr_replace($zeroed, "\0\0\0\0", 64, 4);
		self::assertSame(bin2hex(md5($zeroed, true)), bin2hex($digest));

		// Editing after computing invalidates it again.
		$round->setDescription('Changed');
		self::assertNull(TICCProfile::parse($round->toBinary())->getProfileId());
	}

	public function testTextTagsAreWritable()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());

		// An existing tag keeps its type: the sRGB fixture's desc is a version 2 desc.
		self::assertSame('desc', $profile->getTagType('desc'));
		$profile->setDescription('An edited description');
		self::assertSame('desc', $profile->getTagType('desc'));
		self::assertSame('An edited description', $profile->getDescription());

		$profile->setCopyright('Prado License BSD 3 Paragraph');
		self::assertSame('Prado License BSD 3 Paragraph', $profile->getCopyright());

		// A forced type is honored, and each decodes back.
		foreach (['text', 'desc', 'mluc'] as $type) {
			$profile->setTagText('cprt', "Copyright $type", $type);
			self::assertSame($type, $profile->getTagType('cprt'), $type);
			self::assertSame("Copyright $type", $profile->getCopyright(), $type);
		}

		// A version 2 desc holds 7-bit ASCII, so other characters become '?' -- one per
		// character, not one per byte.
		$profile->setTagText('desc', 'Prófîl — ✓', 'desc');
		self::assertSame('Pr?f?l ? ?', $profile->getDescription());

		// A mluc carries the text intact.
		$profile->setTagText('desc', 'Prófîl — ✓', 'mluc');
		self::assertSame('Prófîl — ✓', $profile->getDescription());

		$round = TICCProfile::parse($profile->toBinary());
		self::assertSame('Prófîl — ✓', $round->getDescription());
	}

	public function testTextTagRejectsAnUnknownType()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::expectException(TInvalidDataValueException::class);
		$profile->setTagText('desc', 'x', 'sig ');
	}

	public function testLocalizedTexts()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$texts = ['enUS' => 'Colour profile', 'frFR' => 'Profil couleur', 'jaJP' => 'カラープロファイル'];
		$profile->setLocalizedTexts('desc', $texts);

		$round = TICCProfile::parse($profile->toBinary());
		self::assertSame($texts, $round->getLocalizedTexts('desc'));
		// The English record is the one a plain read prefers.
		self::assertSame('Colour profile', $round->getDescription());

		// Astral characters survive the surrogate pairing both ways.
		$profile->setLocalizedTexts('desc', ['enUS' => 'Emoji 🎨 profile']);
		self::assertSame('Emoji 🎨 profile', TICCProfile::parse($profile->toBinary())->getDescription());

		// A tag of another type is not a localized text.
		self::assertNull($round->getLocalizedTexts('wtpt'));
		self::assertNull($round->getLocalizedTexts('nope'));
	}

	public function testXyzAndCurveTagsAreWritable()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());

		$profile->setWhitePoint([0.9505, 1.0, 1.0890]);
		self::assertEqualsWithDelta([0.9505, 1.0, 1.0890], (array) $profile->getWhitePoint(), 0.0001);
		self::assertEqualsWithDelta([0.9505, 1.0, 1.0890], (array) $profile->getTagXYZ('wtpt'), 0.0001);

		// A multi-value XYZ tag, and the single-triplet shorthand.
		$profile->setTagXYZ('chrm', [[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]]);
		self::assertCount(2, (array) $profile->getTagXYZAll('chrm'));
		self::assertEqualsWithDelta([0.1, 0.2, 0.3], (array) $profile->getTagXYZ('chrm'), 0.0001);
		self::assertNull($profile->getTagXYZAll('rTRC'));
		self::assertNull($profile->getTagXYZ('nope'));

		// Negative values keep their sign through the fixed-point encoding.
		$profile->setTagXYZ('bkpt', [-0.25, 0.5, 0.0]);
		self::assertEqualsWithDelta([-0.25, 0.5, 0.0], (array) $profile->getTagXYZ('bkpt'), 0.0001);

		// Curves in each form.
		$profile->setTagCurve('rTRC', 2.2);
		$gamma = (array) $profile->decodeCurve('rTRC');
		self::assertSame('gamma', $gamma['type']);
		self::assertEqualsWithDelta(2.2, $gamma['gamma'], 0.01);

		$profile->setTagCurve('gTRC', []);
		self::assertSame(['type' => 'identity'], $profile->decodeCurve('gTRC'));

		$profile->setTagCurve('bTRC', [0.0, 0.25, 1.0]);
		$table = (array) $profile->decodeCurve('bTRC');
		self::assertSame('table', $table['type']);
		self::assertEqualsWithDelta([0.0, 0.25, 1.0], $table['samples'], 0.0001);

		$profile->setTagParametricCurve('kTRC', 3, [2.4, 1 / 1.055, 0.055 / 1.055, 1 / 12.92, 0.04045]);
		$parametric = (array) $profile->decodeCurve('kTRC');
		self::assertSame('parametric', $parametric['type']);
		self::assertSame(3, $parametric['function']);
		self::assertEqualsWithDelta(2.4, $parametric['parameters'][0], 0.0001);
	}

	public function testParametricCurveChecksItsParameterCount()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::expectException(TInvalidDataValueException::class);
		$profile->setTagParametricCurve('rTRC', 3, [2.4, 1.0]);   // type 3 takes five
	}

	public function testParametricCurveRejectsAnUnknownFunction()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::expectException(TInvalidDataValueException::class);
		$profile->setTagParametricCurve('rTRC', 9, [1.0]);
	}

	public function testS15Fixed16ArrayTag()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$chad = [1.0478, 0.0229, -0.0502, 0.0295, 0.9905, -0.0171, -0.0092, 0.0150, 0.7521];
		$profile->setTagS15Fixed16Array('chad', $chad);

		$round = TICCProfile::parse($profile->toBinary());
		self::assertEqualsWithDelta($chad, (array) $round->getTagS15Fixed16Array('chad'), 0.0001);
		self::assertSame('sf32', $round->getTagType('chad'));

		$profile->setTagS15Fixed16Array('chad', []);
		self::assertSame([], $profile->getTagS15Fixed16Array('chad'));
		self::assertNull($profile->getTagS15Fixed16Array('wtpt'));
		self::assertNull($profile->getTagS15Fixed16Array('nope'));
	}

	public function testTagRemovalAliasingAndSharing()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertCount(9, $profile->getTags());

		// The sRGB fixture writes one curve into all three channels.
		self::assertTrue($profile->sharesData('rTRC', 'gTRC'));
		self::assertFalse($profile->sharesData('rTRC', 'wtpt'));
		self::assertFalse($profile->sharesData('rTRC', 'nope'));

		$profile->setTagCurve('rTRC', 1.8);
		self::assertFalse($profile->sharesData('rTRC', 'gTRC'));
		$profile->aliasTag('gTRC', 'rTRC');
		$profile->aliasTag('bTRC', 'rTRC');
		self::assertTrue($profile->sharesData('gTRC', 'bTRC'));

		// Shared content is written once.
		$bytes = $profile->toBinary();
		self::assertSame(1, substr_count($bytes, (string) $profile->getTag('rTRC')));

		self::assertTrue($profile->removeTag('cprt'));
		self::assertFalse($profile->removeTag('cprt'));
		self::assertNull($profile->getCopyright());
		self::assertCount(8, $profile->getTags());
	}

	public function testAliasRejectsAnAbsentTarget()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::expectException(TInvalidDataValueException::class);
		$profile->aliasTag('gTRC', 'nope');
	}

	public function testMatrixAndToneCurvesAreWritable()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());

		// Adobe RGB's D50-relative primaries, written through the matrix accessor.
		$matrix = [
			[0.6097, 0.2052, 0.1492],
			[0.3111, 0.6257, 0.0632],
			[0.0195, 0.0609, 0.7448],
		];
		$profile->setMatrix($matrix);
		$profile->setToneCurves(2.19921875);

		$round = TICCProfile::parse($profile->toBinary());
		self::assertTrue($round->getIsMatrixShaper());
		foreach ($matrix as $row => $values) {
			self::assertEqualsWithDelta($values, ((array) $round->getMatrix())[$row], 0.0001, "row $row");
		}
		$curves = (array) $round->getToneCurves();
		self::assertCount(3, $curves);
		self::assertSame('gamma', $curves[0]['type']);
		self::assertTrue($round->sharesData('rTRC', 'bTRC'), 'identical curves share one block');

		// Curves that differ per channel go through setTagCurve(), which cannot be
		// confused with one sampled curve.
		$profile->setTagCurve('rTRC', 1.8);
		$profile->setTagCurve('gTRC', 2.0);
		$profile->setTagCurve('bTRC', 2.2);
		$perChannel = (array) TICCProfile::parse($profile->toBinary())->getToneCurves();
		self::assertEqualsWithDelta(1.8, $perChannel[0]['gamma'], 0.01);
		self::assertEqualsWithDelta(2.0, $perChannel[1]['gamma'], 0.01);
		self::assertEqualsWithDelta(2.2, $perChannel[2]['gamma'], 0.01);
		self::assertFalse($profile->sharesData('rTRC', 'gTRC'));

		// The identity and a sampled curve also apply to all three.
		$profile->setToneCurves([]);
		self::assertSame(['type' => 'identity'], $profile->decodeCurve('bTRC'));
	}

	public function testAProfileCanBeBuiltFromNothingAndTransformed()
	{
		// The point of the coder: author a working profile rather than embed a blob.
		$profile = TICCProfile::parse(ICCProfileBuilder::build([]));
		self::assertSame([], $profile->getTagSignatures());
		self::assertFalse($profile->getIsMatrixShaper());

		$profile->setDeviceClass(TICCProfile::ClassDisplay);
		$profile->setColorSpace(TICCProfile::SpaceRgb);
		$profile->setConnectionSpace(TICCProfile::SpaceXyz);
		$profile->setDescription('Authored wide gamut');
		$profile->setCopyright('Public Domain');
		$profile->setWhitePoint([0.9642, 1.0, 0.8249]);
		$profile->setMatrix([
			[0.6097, 0.2052, 0.1492],
			[0.3111, 0.6257, 0.0632],
			[0.0195, 0.0609, 0.7448],
		]);
		$profile->setToneCurves(2.19921875);
		$profile->computeProfileId();

		$round = TICCProfile::parse($profile->toBinary());
		self::assertSame('Authored wide gamut', $round->getDescription());
		self::assertTrue($round->getIsMatrixShaper());
		self::assertNotNull($round->getProfileId());

		// And it drives a real transform: sRGB red lands on the published Adobe RGB value.
		$transform = TICCTransform::between(TICCProfile::parse(ICCProfileBuilder::sRgb()), $round);
		self::assertInstanceOf(TICCTransform::class, $transform);
		$converted = $transform->rgbPixels("\xFF\x00\x00");
		self::assertEqualsWithDelta(219, ord($converted[0]), 2);
		self::assertSame(0, ord($converted[1]));
	}

	public function testLocalizedTextPrefersEnglishAndFallsBackToTheFirstRecord()
	{
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());

		// No English record at all: the first stored record answers.
		$profile->setLocalizedTexts('desc', ['frFR' => 'Profil de test', 'deDE' => 'Testprofil']);
		$reparsed = TICCProfile::parse($profile->toBinary());
		self::assertSame('Profil de test', $reparsed->getDescription());
		self::assertSame(['frFR' => 'Profil de test', 'deDE' => 'Testprofil'], $reparsed->getLocalizedTexts('desc'));

		// An English record is preferred wherever it sits, whatever its region.
		$profile->setLocalizedTexts('desc', ['frFR' => 'Profil de test', 'enGB' => 'Test profile']);
		self::assertSame('Test profile', TICCProfile::parse($profile->toBinary())->getDescription());
	}

	public function testMalformedMlucTagsDecodeToNull()
	{
		// Too short to hold the record count and size.
		$short = TICCProfile::parse(ICCProfileBuilder::build(['desc' => 'mluc' . str_repeat("\0", 8)]));
		self::assertNull($short->getDescription());
		self::assertNull($short->getLocalizedTexts('desc'));

		// One record whose string runs past the end of the tag.
		$overrun = 'mluc' . "\0\0\0\0" . pack('N2', 1, 12) . 'enUS' . pack('N2', 4096, 28) . 'text';
		$profile = TICCProfile::parse(ICCProfileBuilder::build(['desc' => $overrun]));
		self::assertNull($profile->getDescription());
		self::assertNull($profile->getLocalizedTexts('desc'));
	}

	public function testBrokenUnicodeBecomesTheReplacementCharacter()
	{
		// A lone surrogate in the stored UTF-16BE has no counterpart to pair with.
		$lone = 'mluc' . "\0\0\0\0" . pack('N2', 1, 12) . 'enUS' . pack('N2', 2, 28) . "\xD8\x3D";
		self::assertSame(
			"\u{FFFD}",
			TICCProfile::parse(ICCProfileBuilder::build(['desc' => $lone]))->getDescription(),
		);
		$trailing = 'mluc' . "\0\0\0\0" . pack('N2', 1, 12) . 'enUS' . pack('N2', 4, 28) . "\xDC\x00\x00\x41";
		self::assertSame(
			"\u{FFFD}A",
			TICCProfile::parse(ICCProfileBuilder::build(['desc' => $trailing]))->getDescription(),
		);

		// A high surrogate that *is* followed by another unit, but not by the low
		// surrogate it needs: the pair is abandoned and the following character is kept.
		$unpaired = 'mluc' . "\0\0\0\0" . pack('N2', 1, 12) . 'enUS' . pack('N2', 4, 28) . "\xD8\x3D\x00\x41";
		self::assertSame(
			"\u{FFFD}A",
			TICCProfile::parse(ICCProfileBuilder::build(['desc' => $unpaired]))->getDescription(),
		);

		// Two high surrogates in a row: the first is replaced, the second re-examined.
		$doubled = 'mluc' . "\0\0\0\0" . pack('N2', 1, 12) . 'enUS' . pack('N2', 6, 28) . "\xD8\x3D\xD8\x3D\x00\x41";
		self::assertSame(
			"\u{FFFD}\u{FFFD}A",
			TICCProfile::parse(ICCProfileBuilder::build(['desc' => $doubled]))->getDescription(),
		);

		// And text that is not valid UTF-8 is encoded as replacement characters rather
		// than rejected: a stray byte, a truncated sequence, a broken continuation, an
		// encoded surrogate, and a code point above the Unicode range.
		$profile = TICCProfile::parse(ICCProfileBuilder::wideGamut());
		$profile->setLocalizedTexts('desc', [
			'enUS' => "\xFF",
			'frFR' => "A\xC3",
			'deDE' => "\xE2\x28\xA1",
			'esES' => "\xED\xA0\x80",
			'itIT' => "\xF4\x90\x80\x80",
		]);
		self::assertSame([
			'enUS' => "\u{FFFD}",
			'frFR' => "A\u{FFFD}",
			'deDE' => "\u{FFFD}(\u{FFFD}",
			'esES' => "\u{FFFD}",
			'itIT' => "\u{FFFD}",
		], TICCProfile::parse($profile->toBinary())->getLocalizedTexts('desc'));

		// A valid astral character still round-trips through the surrogate pair.
		$profile->setLocalizedTexts('cprt', ['enUS' => "sign \u{1F4F7}"]);
		self::assertSame("sign \u{1F4F7}", TICCProfile::parse($profile->toBinary())->getCopyright());
	}

	public function testTextDescriptionFallsBackToTheByteWisePattern()
	{
		// The ASCII projection of a version 2 'desc' replaces one *character* at a time,
		// which needs a UTF-8 subject; text that is not valid UTF-8 makes that pattern
		// fail, and the byte-wise pattern behind it still produces a storable string.
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setDescription("Caf\xE9 description");   // latin-1 e-acute: invalid UTF-8

		self::assertSame('desc', $profile->getTagType('desc'));
		self::assertSame('Caf? description', $profile->getDescription());
		self::assertSame('Caf? description', TICCProfile::parse($profile->toBinary())->getDescription());

		// Valid UTF-8 takes the per-character pattern: one '?' for the one non-ASCII
		// character, not one per byte of its two-byte encoding.
		$profile->setDescription("Caf\u{00E9} description");
		self::assertSame('Caf? description', TICCProfile::parse($profile->toBinary())->getDescription());
	}

	public function testFromStreamAndWriteTo()
	{
		$bytes = ICCProfileBuilder::sRgb();

		$stream = fopen('php://memory', 'r+b');
		fwrite($stream, $bytes);
		rewind($stream);
		$profile = TICCProfile::fromStream($stream);
		self::assertInstanceOf(TICCProfile::class, $profile);
		self::assertSame('sRGB built for tests', $profile->getDescription());
		fclose($stream);

		$out = fopen('php://memory', 'r+b');
		self::assertSame(strlen($profile->toBinary()), $profile->writeTo($out));
		rewind($out);
		self::assertSame(bin2hex($profile->toBinary()), bin2hex(stream_get_contents($out)));
		fclose($out);

		self::assertNull(TICCProfile::fromStream('not a profile'));
	}

	public function testUnterminatedTextTagReadsToTheEndOfTheTag()
	{
		// A `text` tag is NUL terminated by the specification, but a writer that left the
		// terminator off still has a length: the text is then the whole tag, not null and
		// not the terminated prefix of the next tag's bytes.
		$profile = TICCProfile::parse(ICCProfileBuilder::build([
			'desc' => ICCProfileBuilder::descTag('Unterminated'),
			'cprt' => 'text' . "\0\0\0\0" . 'No terminator here',
		]));
		self::assertSame('text', $profile->getTagType('cprt'));
		self::assertSame('No terminator here', $profile->getCopyright());

		// The terminated form stops at the NUL, which is what makes the two distinct.
		$terminated = TICCProfile::parse(ICCProfileBuilder::build([
			'cprt' => ICCProfileBuilder::textTag('No terminator here'),
		]));
		self::assertSame('No terminator here', $terminated->getCopyright());
		self::assertSame(
			strlen((string) $profile->getTag('cprt')) + 1,
			strlen((string) $terminated->getTag('cprt')),
		);
	}

	public function testNewTextTagTakesTheTypeItsVersionCallsFor()
	{
		// A tag that does not exist yet has no type to keep, so the profile's version
		// decides: a version 2 profile writes the textDescriptionType ...
		$v2 = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertSame(2, $v2->getVersionMajor());
		self::assertNull($v2->getTagType('dmnd'));
		$v2->setTagText('dmnd', 'Prado device');
		self::assertSame('desc', $v2->getTagType('dmnd'));
		self::assertSame('Prado device', TICCProfile::parse($v2->toBinary())->getTagText('dmnd'));

		// ... and a version 4 profile writes the multiLocalizedUnicodeType.
		$v4 = TICCProfile::parse(ICCProfileBuilder::wideGamut());
		self::assertSame(4, $v4->getVersionMajor());
		$v4->setTagText('dmnd', 'Prado device');
		self::assertSame('mluc', $v4->getTagType('dmnd'));
		self::assertSame('Prado device', TICCProfile::parse($v4->toBinary())->getTagText('dmnd'));

		// A tag holding something that is not text has no text type to keep either: it
		// is replaced by the version's text type rather than left as it was.
		self::assertSame('XYZ ', $v2->getTagType('wtpt'));
		$v2->setTagText('wtpt', 'not a white point');
		self::assertSame('desc', $v2->getTagType('wtpt'));
		self::assertSame('not a white point', $v2->getTagText('wtpt'));
		self::assertNull($v2->getTagXYZ('wtpt'));
	}

	public function testEmptyXyzListWritesAnEmptyTagRatherThanAMalformedOne()
	{
		// An empty list is not a single triplet: the tag has to be written as a typed
		// XYZType with no XYZNumbers in it, not as one triplet of missing values.
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setTagXYZ('bkpt', []);
		self::assertSame('XYZ ', $profile->getTagType('bkpt'));
		self::assertSame(8, strlen((string) $profile->getTag('bkpt')));
		self::assertSame([], $profile->getTagXYZAll('bkpt'));
		self::assertNull($profile->getTagXYZ('bkpt'));

		$round = TICCProfile::parse($profile->toBinary());
		self::assertSame([], $round->getTagXYZAll('bkpt'));
		// The one-triplet shorthand still writes one triplet, so the empty case is not
		// simply "everything is a list".
		$profile->setTagXYZ('bkpt', [0.0, 0.0, 0.0]);
		self::assertSame(20, strlen((string) $profile->getTag('bkpt')));
		self::assertCount(1, (array) $profile->getTagXYZAll('bkpt'));
	}

	public function testTheIntentAndTheFlagsOfAProfileOnlyReadAreWritten()
	{
		// Neither field is part of what the profile id is a digest of, so setting one
		// neither clears a stored id nor lays the profile out afresh: the profile is the
		// bytes it was read from with that one field changed.  Set alone on a profile that
		// was only read, the intent was once left out of what was written.
		$read = ICCProfileBuilder::build(
			['desc' => ICCProfileBuilder::descTag('Identified'), 'cprt' => ICCProfileBuilder::textTag('x')],
			['id' => str_repeat("\x22", 16)],
		) . "\0\0\0";   // bytes after the last tag, which a fresh layout would not write

		$profile = TICCProfile::parse($read);
		$profile->setRenderingIntent(TICCProfile::IntentSaturation);
		self::assertSame(TICCProfile::IntentSaturation, $profile->getRenderingIntent());
		$written = $profile->toBinary();
		self::assertSame(bin2hex(substr_replace($read, pack('N', 2), 64, 4)), bin2hex($written));
		$again = TICCProfile::parse($written);
		self::assertSame(TICCProfile::IntentSaturation, $again->getRenderingIntent());
		self::assertSame(str_repeat("\x22", 16), $again->getProfileId());

		$profile = TICCProfile::parse($read);
		$profile->setFlags(3);
		self::assertSame(bin2hex(substr_replace($read, pack('N', 3), 44, 4)), bin2hex($profile->toBinary()));
		self::assertSame(3, TICCProfile::parse($profile->toBinary())->getFlags());
		self::assertSame(str_repeat("\x22", 16), TICCProfile::parse($profile->toBinary())->getProfileId());

		// On a profile that has been changed already, both are written with the rest, and
		// the id that change cleared stays cleared.
		$profile = TICCProfile::parse($read);
		$profile->setCopyright('Edited');
		$profile->setRenderingIntent(TICCProfile::IntentAbsoluteColorimetric);
		$profile->setFlags(1);
		$again = TICCProfile::parse($profile->toBinary());
		self::assertSame(TICCProfile::IntentAbsoluteColorimetric, $again->getRenderingIntent());
		self::assertSame(1, $again->getFlags());
		self::assertSame('Edited', $again->getCopyright());
		self::assertNull($again->getProfileId());

		// And an id computed for the profile is still its digest after either is set.
		$profile = TICCProfile::parse($read);
		$digest = $profile->computeProfileId();
		$profile->setRenderingIntent(TICCProfile::IntentRelativeColorimetric);
		$profile->setFlags(2);
		$again = TICCProfile::parse($profile->toBinary());
		self::assertSame(bin2hex($digest), bin2hex((string) $again->getProfileId()));
		self::assertSame(bin2hex($digest), bin2hex($again->computeProfileId()));
	}

	public function testEverySetterAloneOnAProfileOnlyReadReachesTheBytes()
	{
		// A profile that was only read is written as the bytes it was read from, so each
		// setter has to say that the profile has changed.  Each is called here on its
		// own, on a profile nothing else has touched.
		$setters = [
			'setCMMType' => [['appl'], 'getCMMType', 'appl'],
			'setVersion' => [[0x04300000], 'getVersion', 0x04300000],
			'setVersionString' => [['4.2.0'], 'getVersionString', '4.2.0'],
			'setDeviceClass' => [[TICCProfile::ClassOutput], 'getDeviceClass', TICCProfile::ClassOutput],
			'setColorSpace' => [[TICCProfile::SpaceGray], 'getColorSpace', TICCProfile::SpaceGray],
			'setConnectionSpace' => [[TICCProfile::SpaceLab], 'getConnectionSpace', TICCProfile::SpaceLab],
			'setDateTime' => [['2026-07-30 12:34:56'], 'getDateTime', '2026-07-30 12:34:56'],
			'setPlatform' => [['MSFT'], 'getPlatform', 'MSFT'],
			'setFlags' => [[3], 'getFlags', 3],
			'setManufacturer' => [['ACME'], 'getManufacturer', 'ACME'],
			'setModel' => [['MDL1'], 'getModel', 'MDL1'],
			'setAttributes' => [[5], 'getAttributes', 5],
			'setRenderingIntent' => [[TICCProfile::IntentSaturation], 'getRenderingIntent', TICCProfile::IntentSaturation],
			'setIlluminant' => [[[0.5, 0.25, 0.125]], 'getIlluminant', [0.5, 0.25, 0.125]],
			'setCreator' => [['PRDO'], 'getCreator', 'PRDO'],
			'setDescription' => [['Renamed'], 'getDescription', 'Renamed'],
			'setCopyright' => [['Mine'], 'getCopyright', 'Mine'],
			'setWhitePoint' => [[[0.5, 0.25, 0.125]], 'getWhitePoint', [0.5, 0.25, 0.125]],
		];
		foreach ($setters as $setter => [$arguments, $getter, $expected]) {
			$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
			$profile->$setter(...$arguments);
			$written = $profile->toBinary();
			self::assertNotSame(bin2hex(ICCProfileBuilder::sRgb()), bin2hex($written), $setter);
			self::assertSame($expected, TICCProfile::parse($written)->$getter(), $setter);
		}

		// The tag setters that have no getter of one value to compare.
		$tagSetters = [
			'setTag' => ['tech', ICCProfileBuilder::textTag('CRT ')],
			'setTagText' => ['dmnd', 'A device'],
			'setLocalizedTexts' => ['dmdd', ['enUS' => 'A model']],
			'setTagXYZ' => ['bkpt', [0.0, 0.0, 0.0]],
			'setTagCurve' => ['kTRC', 2.0],
			'setTagParametricCurve' => ['kTRC', 0, [2.0]],
			'setTagS15Fixed16Array' => ['chad', [1.0, 0.0, 0.0]],
			'aliasTag' => ['kTRC', 'rTRC'],
		];
		foreach ($tagSetters as $setter => $arguments) {
			$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
			$profile->$setter(...$arguments);
			$again = TICCProfile::parse($profile->toBinary());
			self::assertTrue($again->hasTag($arguments[0]), $setter);
			self::assertSame($profile->getTag($arguments[0]), $again->getTag($arguments[0]), $setter);
		}
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		self::assertTrue($profile->removeTag('cprt'));
		self::assertFalse(TICCProfile::parse($profile->toBinary())->hasTag('cprt'));
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setMatrix([[0.5, 0.25, 0.125], [0.25, 0.5, 0.125], [0.125, 0.25, 0.5]]);
		self::assertSame([[0.5, 0.25, 0.125], [0.25, 0.5, 0.125], [0.125, 0.25, 0.5]], TICCProfile::parse($profile->toBinary())->getMatrix());
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setToneCurves(2.0);
		self::assertSame('gamma', TICCProfile::parse($profile->toBinary())->getToneCurves()[2]['type']);
	}

	/**
	 * Builds a `mluc` tag whose records name stretches of one run of text.
	 * @param array<int, array{0: string, 1: int, 2: int}> $records For each record its
	 *   locale, and where in the text its string starts and how long it is, in bytes.
	 * @param string $utf16 The UTF-16BE text the records name.
	 * @return string The tag content.
	 */
	private function mlucNaming(array $records, string $utf16): string
	{
		$table = '';
		$strings = 16 + count($records) * 12;
		foreach ($records as [$locale, $from, $length]) {
			$table .= $locale . pack('N2', $length, $strings + $from);
		}
		return 'mluc' . "\0\0\0\0" . pack('N2', count($records), 12) . $table . $utf16;
	}

	public function testMlucRecordsThatNameTheSameBytesShareOneDecoding()
	{
		// A hundred and fifty records each name the one string of 400 characters.  Decoded
		// afresh for each, a tag of 68 kilobytes with three thousand records naming 16,000
		// characters was 144 megabytes of text; the string is decoded once and the records
		// share it.  (The sizes here are what shows it cheaply: a branch coverage run pays
		// for every turn of the decoding loop.)
		$text = str_repeat("\x4E\x00", 400);
		$records = [];
		for ($i = 0; $i < 150; $i++) {
			$records[] = [sprintf('%04d', $i), 0, strlen($text)];
		}
		$profile = TICCProfile::parse(ICCProfileBuilder::build(['desc' => $this->mlucNaming($records, $text)]));
		$profile->getLocalizedTexts('desc');   // what the first reading loads
		$before = memory_get_usage();
		$texts = $profile->getLocalizedTexts('desc');
		self::assertLessThan(64 * 1024, memory_get_usage() - $before, 'held once, where 150 copies are 180 kilobytes');
		self::assertSame(150, count($texts));   // counted here: an assertion on the list would print all of it
		self::assertSame(str_repeat("\u{4E00}", 400), $texts['0000']);
		self::assertSame($texts['0000'], $texts['0149']);
		self::assertSame($texts['0000'], $profile->getDescription());

		// Records that name different stretches are each decoded, where those are together
		// no longer than the tag ...
		$profile = TICCProfile::parse(ICCProfileBuilder::build(['desc' => $this->mlucNaming(
			[['enUS', 0, 4], ['frFR', 4, 4], ['deDE', 0, 4]],
			"\x00A\x00B\x00C\x00D",
		)]));
		self::assertSame(['enUS' => 'AB', 'frFR' => 'CD', 'deDE' => 'AB'], $profile->getLocalizedTexts('desc'));

		// ... and a tag whose records name more than it holds, each a stretch of its own
		// over the same bytes, is malformed: read as absent, nothing decoded past the tag's
		// own length.
		$text = str_repeat("\x4E\x00", 300);
		$records = [];
		for ($i = 0; $i < 40; $i++) {
			$records[] = [sprintf('%04d', $i), 0, strlen($text) - 2 * $i];
		}
		$profile = TICCProfile::parse(ICCProfileBuilder::build(['desc' => $this->mlucNaming($records, $text)]));
		self::assertNull($profile->getLocalizedTexts('desc'));
		self::assertNull($profile->getDescription());
	}

	public function testUnpackedTagValuesAreCountedAgainstThePartCeiling()
	{
		// A tag is as long as its profile says, and a few bytes of it become a PHP value of
		// twenty times as many: the triplets of an XYZ tag, the numbers of an sf32 tag and
		// the records of a mluc tag are counted before they are unpacked, at what each was
		// measured to take.  Over the ceiling the tag reads as absent.
		$profile = TICCProfile::parse(ICCProfileBuilder::build([
			'wtpt' => 'XYZ ' . "\0\0\0\0" . str_repeat(ICCProfileBuilder::s15(0.5) . ICCProfileBuilder::s15(0.25) . ICCProfileBuilder::s15(0.125), 16),
			'bkpt' => 'XYZ ' . "\0\0\0\0" . str_repeat(ICCProfileBuilder::s15(0.5) . ICCProfileBuilder::s15(0.25) . ICCProfileBuilder::s15(0.125), 15),
			'chad' => 'sf32' . "\0\0\0\0" . str_repeat(ICCProfileBuilder::s15(1.0), 128),
			'chrm' => 'sf32' . "\0\0\0\0" . str_repeat(ICCProfileBuilder::s15(1.0), 127),
			'desc' => $this->mlucNaming(array_map(static fn (int $i): array => [sprintf('%04d', $i), 0, 2], range(0, 31)), "\x00A"),
			'dmnd' => $this->mlucNaming(array_map(static fn (int $i): array => [sprintf('%04d', $i), 0, 2], range(0, 30)), "\x00A"),
		]));
		self::assertCount(16, $profile->getTagXYZAll('wtpt'));
		self::assertCount(128, $profile->getTagS15Fixed16Array('chad'));
		self::assertCount(32, $profile->getLocalizedTexts('desc'));
		try {
			\Prado\IO\Image\TImageFile::setMaxParts(1);   // room for 2,048 bytes of unpacked values and no more
			self::assertNull($profile->getTagXYZAll('wtpt'));
			self::assertCount(15, $profile->getTagXYZAll('bkpt'));
			self::assertNull($profile->getTagS15Fixed16Array('chad'));
			self::assertCount(127, $profile->getTagS15Fixed16Array('chrm'));
			self::assertNull($profile->getLocalizedTexts('desc'));
			self::assertNull($profile->getDescription());
			self::assertCount(31, $profile->getLocalizedTexts('dmnd'));

			// The first triplet is read on its own, however many follow it.
			self::assertSame([0.5, 0.25, 0.125], $profile->getTagXYZ('wtpt'));
			self::assertSame([0.5, 0.25, 0.125], $profile->getWhitePoint());
		} finally {
			\Prado\IO\Image\TImageFile::setMaxParts(null);
		}
		self::assertNull($profile->getTagXYZ('chad'));
		self::assertNull($profile->getTagXYZ('none'));
		// A tag too short for one triplet holds none.
		$short = TICCProfile::parse(ICCProfileBuilder::build(['bkpt' => 'XYZ ' . "\0\0\0\0" . str_repeat("\0", 8)]));
		self::assertNull($short->getTagXYZ('bkpt'));
		self::assertSame([], $short->getTagXYZAll('bkpt'));
	}

	public function testTagsOfDifferentContentAreNeverWrittenAsOne()
	{
		// Tags of equal content share one copy when a profile is laid out.  Equal was once
		// told by a digest, and these two strings of 128 bytes differ in six of them and
		// have the same MD5 (the collision Wang and Yu published in 2004): the second tag
		// was written as the first.
		$one = hex2bin(
			'd131dd02c5e6eec4693d9a0698aff95c2fcab58712467eab4004583eb8fb7f89'
			. '55ad340609f4b30283e488832571415a085125e8f7cdc99fd91dbdf280373c5b'
			. 'd8823e3156348f5bae6dacd436c919c6dd53e2b487da03fd02396306d248cda0'
			. 'e99f33420f577ee8ce54b67080a80d1ec69821bcb6a8839396f9652b6ff72a70',
		);
		$other = hex2bin(
			'd131dd02c5e6eec4693d9a0698aff95c2fcab50712467eab4004583eb8fb7f89'
			. '55ad340609f4b30283e4888325f1415a085125e8f7cdc99fd91dbd7280373c5b'
			. 'd8823e3156348f5bae6dacd436c919c6dd53e23487da03fd02396306d248cda0'
			. 'e99f33420f577ee8ce54b67080280d1ec69821bcb6a8839396f965ab6ff72a70',
		);
		self::assertNotSame(bin2hex($one), bin2hex($other));
		self::assertSame(md5($one), md5($other));

		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setTag('aaaa', $one);
		$profile->setTag('bbbb', $other);
		$profile->setTag('cccc', $one);
		// Content that reads as a whole number is a key like any other.
		$profile->setTag('dddd', '1234');
		$profile->setTag('eeee', '1234');
		$written = $profile->toBinary();
		$again = TICCProfile::parse($written);
		self::assertSame(bin2hex($one), bin2hex((string) $again->getTag('aaaa')));
		self::assertSame(bin2hex($other), bin2hex((string) $again->getTag('bbbb')));
		self::assertSame(bin2hex($one), bin2hex((string) $again->getTag('cccc')));
		self::assertSame('1234', $again->getTag('eeee'));
		self::assertSame(1, substr_count($written, $one), 'tags of equal content still share one copy');
		self::assertSame(1, substr_count($written, '1234'));
	}

	public function testATagOfNoRegisteredPurposeOrFormIsOfUnknownPurpose()
	{
		// A tag under a signature its writer kept for itself held whatever was put there,
		// and a profile is kept whole for the picture: so did a registered tag in another
		// type, or one longer than its type makes it.
		$curve = ICCProfileBuilder::curvGamma(2.2);
		$tags = [
			'desc' => ICCProfileBuilder::descTag('held to its definition'),
			'wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249),
			'rTRC' => $curve . "\0\0",                                        // padded to a whole word: the curve still
			'gTRC' => ICCProfileBuilder::paraCurve(0, [2.2]),
			'chad' => 'sf32' . "\0\0\0\0" . str_repeat(ICCProfileBuilder::s15(1.0), 9),
			'tech' => 'sig ' . "\0\0\0\0" . 'CRT ',
			'calt' => 'dtim' . "\0\0\0\0" . pack('n6', 2026, 1, 1, 0, 0, 0),
			'1234' => $curve,                                                 // a signature of digits, and nobody's
			'zzzz' => 'data' . "\0\0\0\0" . 'SECRET-private',                 // a writer's own
			'cprt' => ICCProfileBuilder::xyzTag(0.1, 0.2, 0.3),              // text, stored as numbers
			'rXYZ' => ICCProfileBuilder::xyzTag(0.4, 0.2, 0.0) . 'SECRET',    // three numbers, and more
			'bXYZ' => 'XYZ ' . "\0\0\0\0" . 'SEC',                            // fewer than three
			'bTRC' => $curve . 'SE',                                          // a curve of one value, and more
			'kTRC' => ICCProfileBuilder::paraCurve(3, [2.4, 1.0, 0.0, 1.0, 0.04]) . 'SECRET',
			'aarg' => 'para' . "\0\0\0\0" . pack('nn', 9, 0) . 'SECRET',      // a function there is none of
			'arts' => 'sf32' . "\0\0\0\0",                                    // numbers, and none
			'ciis' => 'sig ' . "\0\0\0\0" . 'scoeSECRET',
			'meas' => 'dtim' . "\0\0\0\0" . pack('n6', 2026, 1, 1, 0, 0, 0),  // a type that is another tag's
			'gamt' => 'mf',                                                   // too short to say what it is
		];
		$profile = TICCProfile::parse(ICCProfileBuilder::build($tags));
		$unknown = ['1234', 'zzzz', 'cprt', 'rXYZ', 'bXYZ', 'bTRC', 'kTRC', 'aarg', 'arts', 'ciis', 'meas', 'gamt'];
		self::assertSame($unknown, $profile->getUnknownTags());
		self::assertSame(0, $profile->getLooseLength());

		self::assertSame(12, $profile->removeUnknownData());
		self::assertSame(['desc', 'wtpt', 'rTRC', 'gTRC', 'chad', 'tech', 'calt'], $profile->getTagSignatures());
		$written = $profile->toBinary();
		self::assertStringNotContainsString('SECRET', $written);
		$again = TICCProfile::parse($written);
		self::assertSame([], $again->getUnknownTags());
		self::assertSame(0, $again->removeUnknownData(), 'and a second pass finds nothing');
		self::assertSame($written, $again->toBinary(), 'nor does it change a byte');
		self::assertSame([], TICCProfile::parse(ICCProfileBuilder::sRgb())->getUnknownTags());
		self::assertSame([], TICCProfile::parse(ICCProfileBuilder::cmykLut())->getUnknownTags());
	}

	public function testTheTagsAProfilingToolFillsGoByTheirCategory()
	{
		// The text a profiling tool is given, and when and on what a profile was made, are
		// read and kept like the tags that convert colors: each goes by its category, and
		// the description and the copyright that name the profile stay.
		$tags = [
			'desc' => ICCProfileBuilder::descTag('named'),
			'wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249),
			'cprt' => ICCProfileBuilder::textTag('owned'),
		];
		foreach (TICCProfile::PrivacyTags as $signatures) {
			foreach ($signatures as $signature) {
				$tags[$signature] = ICCProfileBuilder::textTag("SECRET-$signature");
			}
		}
		$profile = TICCProfile::parse(ICCProfileBuilder::build($tags));
		$found = [];
		foreach (array_keys(TICCProfile::PrivacyTags) as $category) {
			$found[$category] = $profile->getPrivateTags($category);
		}
		self::assertSame(TICCProfile::PrivacyTags, $found);
		self::assertSame([0, 5], [$profile->removePrivateTags(TPrivacyCategory::Location), $profile->removePrivateTags(TPrivacyCategory::CameraModel)]);
		self::assertSame([], $profile->getPrivateTags(TPrivacyCategory::CameraModel));
		self::assertSame(12, $profile->removePrivateTags());
		self::assertSame(['desc', 'wtpt', 'cprt'], $profile->getTagSignatures());
		self::assertStringNotContainsString('SECRET', $profile->toBinary());
		self::assertSame(0, $profile->removePrivateTags(), 'and a second pass finds nothing');
	}

	public function testTheHeaderSaysWhenOnWhatAndWithWhatAProfileWasMadeAndIsClearedOnlyOnRequest()
	{
		// The header names the date a profile was made, the maker, the model and the media
		// of the device, and the software that made it.  A scrub keeps them unless asked,
		// since a shared profile is known by them; asked, it clears them by category.
		$built = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$built->setDateTime('2024-05-06 07:08:09+00:00');
		$built->setManufacturer('SECm');
		$built->setModel('SECd');
		$built->setAttributes(5);
		$built->setCreator('SECc');
		$built->setCMMType('SECk');
		$built->computeProfileId();
		$bytes = $built->toBinary();
		$fields = [
			'DateTime' => '2024-05-06 07:08:09',
			'Manufacturer' => 'SECm', 'Model' => 'SECd', 'Attributes' => '0x0000000000000005',
			'CMMType' => 'SECk', 'Creator' => 'SECc',
		];
		$profile = TICCProfile::parse($bytes);
		self::assertSame($fields, $profile->getPrivateHeaderFields());
		$found = [];
		foreach (array_keys(TICCProfile::PrivacyHeaderFields) as $category) {
			$found[$category] = array_keys($profile->getPrivateHeaderFields($category));
		}
		self::assertSame(array_map('array_keys', TICCProfile::PrivacyHeaderFields), $found);
		self::assertSame([], $profile->getPrivateHeaderFields(TPrivacyCategory::Location));

		// Not asked, the header is left byte for byte, and so is the profile.
		self::assertSame(0, $profile->removePrivateData());
		self::assertSame($bytes, $profile->toBinary());

		// Asked, each field goes with its own category and no other.
		self::assertSame([0, 1, 3], [$profile->removePrivateData(TPrivacyCategory::Location, true), $profile->removePrivateData(TPrivacyCategory::Timestamp, true), $profile->removePrivateData(TPrivacyCategory::CameraModel, true)]);
		self::assertSame(['CMMType' => 'SECk', 'Creator' => 'SECc'], $profile->getPrivateHeaderFields());
		self::assertSame(2, $profile->clearPrivateHeaderFields());
		$written = $profile->toBinary();
		$again = TICCProfile::parse($written);
		self::assertSame([[], null, null, 'sRGB built for tests'], [$again->getPrivateHeaderFields(), $again->getProfileId(), $again->getDateTime(), $again->getDescription()]);
		self::assertSame(str_repeat("\0", 4), substr($written, 48, 4));
		self::assertStringNotContainsString('SEC', $written);
		self::assertSame(0, $again->removePrivateData(TPrivacyCategory::All, true), 'and a second pass finds nothing');
		self::assertSame($written, $again->toBinary());

		// A field of spaces or zeros says nothing, and is not counted.
		$plain = TICCProfile::parse(ICCProfileBuilder::build(['wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249)], ['date' => [0, 0, 0, 0, 0, 0]]));
		self::assertSame([[], 0], [$plain->getPrivateHeaderFields(), $plain->clearPrivateHeaderFields()]);
	}

	public function testBytesOfAProfileThatNoTagHoldsAreCountedAndNotWritten()
	{
		// Between the tag table and the tags, between two tags, after the last, and where
		// a tag lay that the table names a second time: nothing reads them.
		$tag = ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249);
		$entry = static fn (string $signature, int $offset): string => $signature . pack('NN', $offset, 20);
		$build = static function (string $table, string $body) use ($tag): string {
			$bytes = ICCProfileBuilder::build(['wtpt' => $tag]);
			return pack('N', 128 + strlen($table) + strlen($body)) . substr($bytes, 4, 124) . $table . $body;
		};
		// Two entries: the table is 28 bytes, and the tags begin at 156.
		$plain = $build(pack('N', 2) . $entry('wtpt', 156) . $entry('rXYZ', 176), $tag . $tag);
		self::assertSame(0, TICCProfile::parse($plain)->getLooseLength());
		$padded = $build(pack('N', 2) . $entry('wtpt', 160) . $entry('rXYZ', 184), "\0\0\0\0" . $tag . "\0\0\0\0" . $tag . "\0\0");
		self::assertSame(0, TICCProfile::parse($padded)->getLooseLength(), 'zeros are padding');
		$loose = $build(pack('N', 2) . $entry('wtpt', 162) . $entry('rXYZ', 186), 'SECRET' . $tag . 'SECR' . $tag . 'SECRET-after');
		$profile = TICCProfile::parse($loose);
		self::assertSame(6 + 4 + 12, $profile->getLooseLength());
		self::assertSame([], $profile->getUnknownTags());
		// Named twice, a tag is the one its last entry names; the bytes of the first are nobody's.
		$twice = $build(pack('N', 2) . $entry('wtpt', 156) . $entry('wtpt', 176), 'XYZ ' . "\0\0\0\0" . 'SECRET-first' . $tag);
		self::assertSame(20, TICCProfile::parse($twice)->getLooseLength());

		self::assertSame($loose, $profile->toBinary(), 'a profile only read is the bytes it was read from');
		self::assertSame(1, $profile->removeUnknownData());
		self::assertSame(0, $profile->getLooseLength());
		self::assertStringNotContainsString('SECRET', $profile->toBinary());
		self::assertSame(['wtpt', 'rXYZ'], TICCProfile::parse($profile->toBinary())->getTagSignatures());
	}

	public function testTheReservedFieldOfTheHeaderIsHeldToZeros()
	{
		// The last 28 bytes of the header are reserved, and zeros: text put there lasted
		// through every scrub, the header's fields cleared too, and nothing reported it.
		$bytes = substr_replace(ICCProfileBuilder::sRgb(), 'SECRET-reserved', 100, 15);
		$profile = TICCProfile::parse($bytes);
		self::assertSame([28, 0], [$profile->getReservedLength(), TICCProfile::parse(ICCProfileBuilder::sRgb())->getReservedLength()]);
		self::assertSame('0 tags of no registered purpose or form (none) and 28 bytes no tag holds, 28 bytes in all', $profile->describeUnknownData());
		$profile->removePrivateData(TPrivacyCategory::All, true);
		self::assertStringContainsString('SECRET', $profile->toBinary(), 'it is no field a category names');
		self::assertSame(1, $profile->removeUnknownData());
		$written = $profile->toBinary();
		self::assertSame([str_repeat("\0", 28), null, 0], [substr($written, 100, 28), TICCProfile::parse($written)->describeUnknownData(), TICCProfile::parse($written)->removeUnknownData()]);

		// A profile of version 5 defines the fields of a spectral connection space there,
		// and keeps the last four bytes reserved.
		$five = substr_replace($bytes, "\x05\x00\x00\x00", 8, 4);
		self::assertSame([0, 4], [TICCProfile::parse($five)->getReservedLength(), TICCProfile::parse(substr_replace($five, 'SECR', 124, 4))->getReservedLength()]);

		// A file reports it and a scrub of unknown blocks takes it out.
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->getIfd0()->setTagValues(256, TTIFFDataType::UShort, [1]);
		$tiff = TTIFF::fromString($exif->toBinary());
		$tiff->setICCProfile($bytes);
		self::assertSame(['ICC profile data of unknown purpose'], array_keys($tiff->getUnreadData()));
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertStringNotContainsString('SECRET', $tiff->toBinary());
	}

	public function testAProfileHeldByAFileIsHeldToItsDefinitionByAScrub()
	{
		// The profile of a file stayed whole through every scrub, a writer's own tag with it.
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setTag('zzzz', 'data' . "\0\0\0\0" . 'SECRET-private');
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->getIfd0()->setTagValues(256, TTIFFDataType::UShort, [1]);
		$tiff = TTIFF::fromString($exif->toBinary());
		$tiff->setICCProfile($profile->toBinary());
		self::assertSame(
			['ICC profile data of unknown purpose' => '1 tag of no registered purpose or form (zzzz) and 0 bytes no tag holds, 22 bytes in all'],
			$tiff->getUnreadData(),
		);
		self::assertSame(0, $tiff->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::UnreadCarrier));
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$again = TTIFF::fromString($tiff->toBinary());
		self::assertStringNotContainsString('SECRET', $again->getICCProfile());
		self::assertSame(TICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures(), TICCProfile::parse($again->getICCProfile())->getTagSignatures());
		self::assertSame([], $again->getUnreadData());
		self::assertSame(0, $again->clearPrivateData());

		// Bytes no tag holds are reported with it, and a file with no profile reports none.
		$bytes = ICCProfileBuilder::build(['wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249)]) . 'SECRET';
		$tiff->setICCProfile(pack('N', strlen($bytes)) . substr($bytes, 4));
		self::assertSame(
			['ICC profile data of unknown purpose' => '0 tags of no registered purpose or form (none) and 6 bytes no tag holds, 6 bytes in all'],
			$tiff->getUnreadData(),
		);
		$tiff->setICCProfile(null);
		self::assertSame([], $tiff->getUnreadData());

		// A profile that is left with no tag describes no color: it goes whole.
		$tiff->setICCProfile(ICCProfileBuilder::build(['zzzz' => 'data' . "\0\0\0\0" . 'SECRET-private']));
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertNull($tiff->getICCProfile());
		self::assertStringNotContainsString('SECRET', $tiff->toBinary());
	}

	public function testANumberThatIsNoNumberIsRefusedByEverySetterOfOne()
	{
		// Rounded to the whole number a profile stores, a value that is not a number was
		// written as zero, and is a warning of PHP's own from PHP 8.5 on.
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$before = $profile->toBinary();
		$refused = 0;
		$calls = [
			static fn () => $profile->setTagCurve('rTRC', NAN),
			static fn () => $profile->setTagCurve('rTRC', INF),
			static fn () => $profile->setTagCurve('rTRC', [0.0, NAN, 1.0]),
			static fn () => $profile->setTagXYZ('wtpt', [0.9642, -INF, 0.8249]),
			static fn () => $profile->setTagParametricCurve('rTRC', 0, [1.0E+300]),
		];
		foreach ($calls as $call) {
			try {
				$call();
			} catch (TInvalidDataValueException $e) {
				$refused += str_starts_with($e->getMessage(), 'A number of an ICC profile must be finite; ') ? 1 : 0;
			}
		}
		self::assertSame(5, $refused);
		self::assertSame($before, $profile->toBinary(), 'and the profile is as it was');
		$profile->setTagCurve('rTRC', 2.0);
		self::assertSame('curv' . "\0\0\0\0" . pack('Nn', 1, 512), $profile->getTag('rTRC'));
	}
}
