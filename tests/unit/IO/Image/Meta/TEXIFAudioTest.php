<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFAudio;
use Prado\IO\Image\TRIFF;
use Prado\IO\TStream;

class TEXIFAudioTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Builds a small PCM WAVE file, optionally with an Exif attribute list.
	 * @param array<string, string> $exifChunks The exif list sub-chunks.
	 * @param int $samples
	 */
	private function waveBytes(array $exifChunks = [], int $samples = 8000): string
	{
		$channels = 1;
		$rate = 8000;
		$bits = 8;
		$byteRate = $rate * $channels * intdiv($bits, 8);
		$fmt = pack('vvVVvv', 1, $channels, $rate, $byteRate, $channels * intdiv($bits, 8), $bits);
		$audio = str_repeat("\x80", $samples);

		$body = 'WAVE';
		$body .= 'fmt ' . pack('V', strlen($fmt)) . $fmt;
		if ($exifChunks !== []) {
			$list = 'exif';
			foreach ($exifChunks as $id => $payload) {
				$list .= $id . pack('V', strlen($payload)) . $payload;
				if (strlen($payload) & 1) {
					$list .= "\0";
				}
			}
			$body .= 'LIST' . pack('V', strlen($list)) . $list;
		}
		$body .= 'data' . pack('V', strlen($audio)) . $audio;
		return 'RIFF' . pack('V', strlen($body)) . $body;
	}

	public function testReadsSpecAttributeChunks()
	{
		$bytes = $this->waveBytes([
			'ever' => '0300',
			'erel' => "DSC00001.JPG\0",
			'etim' => "10:05:10.130\0",
			'ecor' => "Digital Still Camera Corporation\0",
			'emdl' => "DSCamera1000\0",
			'emnt' => "\x01\x02\x03maker",
			'eucm' => "ASCII\0\0\0Voice memo",
		]);

		self::assertTrue(TEXIFAudio::isWave($bytes));
		self::assertTrue(TEXIFAudio::isExifAudio($bytes));

		$audio = TEXIFAudio::fromString($bytes);
		self::assertTrue($audio->getHasExifList());
		self::assertSame('0300', $audio->getVersion());
		self::assertSame('DSC00001.JPG', $audio->getRelatedImage());
		self::assertSame('10:05:10.130', $audio->getRecordingTime());
		self::assertSame('Digital Still Camera Corporation', $audio->getManufacturer());
		self::assertSame('DSCamera1000', $audio->getModel());
		self::assertSame("\x01\x02\x03maker", $audio->getMakerNote());
		self::assertSame('Voice memo', $audio->getUserComment());
		self::assertSame('ASCII', $audio->getUserCommentCharset());
		self::assertCount(7, $audio->getAttributes());
	}

	public function testWaveFormatAndDuration()
	{
		$audio = TEXIFAudio::fromString($this->waveBytes(['ever' => '0300'], 16000));
		$format = $audio->getFormat();
		self::assertSame(1, $format['format']);
		self::assertSame(1, $format['channels']);
		self::assertSame(8000, $format['sampleRate']);
		self::assertSame(8, $format['bitsPerSample']);
		self::assertEqualsWithDelta(2.0, $audio->getDurationSeconds(), 1e-9);
	}

	public function testEditPreservesAudioDataAndOtherChunks()
	{
		$original = $this->waveBytes(['ever' => '0300', 'erel' => "DSC00001.JPG\0"]);
		$audio = TEXIFAudio::fromString($original);
		$audio->setRelatedImage('DSC00042.JPG');
		$audio->setManufacturer('PradoCam Corp');
		$audio->setUserComment('Edited memo');

		$reparsed = TEXIFAudio::fromString($audio->toBinary());
		self::assertSame('DSC00042.JPG', $reparsed->getRelatedImage());
		self::assertSame('PradoCam Corp', $reparsed->getManufacturer());
		self::assertSame('Edited memo', $reparsed->getUserComment());
		self::assertSame('0300', $reparsed->getVersion());

		// The fmt and data chunks came through untouched.
		$before = TRIFF::fromString($original);
		$after = TRIFF::fromString($audio->toBinary());
		self::assertSame(bin2hex($before->getChunk('data')->getData()), bin2hex($after->getChunk('data')->getData()));
		self::assertSame(bin2hex($before->getChunk('fmt ')->getData()), bin2hex($after->getChunk('fmt ')->getData()));
	}

	public function testAddsExifListToPlainWave()
	{
		$plain = $this->waveBytes();
		self::assertTrue(TEXIFAudio::isWave($plain));
		self::assertFalse(TEXIFAudio::isExifAudio($plain));

		$audio = TEXIFAudio::fromString($plain);
		$audio->setVersion('0300');
		$audio->setRelatedImage('DSC00007.JPG');
		$audio->setRecordingTime(new DateTimeImmutable('2026-07-28 14:03:09.250'));

		$bytes = $audio->toBinary();
		self::assertTrue(TEXIFAudio::isExifAudio($bytes));
		$reparsed = TEXIFAudio::fromString($bytes);
		self::assertSame('0300', $reparsed->getVersion());
		self::assertSame('DSC00007.JPG', $reparsed->getRelatedImage());
		self::assertSame('14:03:09.250', $reparsed->getRecordingTime());
		// Still a valid plain WAVE for any other reader.
		self::assertNotNull(TRIFF::fromString($bytes)->getChunk('data'));
	}

	public function testUnicodeUserCommentAndRemoval()
	{
		TestExtensions::requireIconv();
		$audio = TEXIFAudio::fromString($this->waveBytes(['ever' => '0300']));
		$audio->setUserComment('メモ 音声');
		self::assertSame('UNICODE', $audio->getUserCommentCharset());

		$reparsed = TEXIFAudio::fromString($audio->toBinary());
		self::assertSame('メモ 音声', $reparsed->getUserComment());

		$reparsed->setUserComment(null);
		self::assertNull($reparsed->getUserComment());
		self::assertNull(TEXIFAudio::fromString($reparsed->toBinary())->getUserComment());
	}

	public function testOddLengthChunksPadCorrectly()
	{
		$audio = TEXIFAudio::fromString($this->waveBytes(['ever' => '0300']));
		$audio->setModel('ODD');                       // 3 + NUL = 4 (even)
		$audio->setManufacturer('FIVEC');              // 5 + NUL = 6 (even)
		$audio->setMakerNote("\x01\x02\x03");          // 3 bytes: needs a pad byte
		$audio->setRelatedImage('A.JPG');              // 5 + NUL = 6

		$reparsed = TEXIFAudio::fromString($audio->toBinary());
		self::assertSame('ODD', $reparsed->getModel());
		self::assertSame('FIVEC', $reparsed->getManufacturer());
		self::assertSame("\x01\x02\x03", $reparsed->getMakerNote());
		self::assertSame('A.JPG', $reparsed->getRelatedImage());
	}

	public function testImageAudioLinkage()
	{
		// The image half of the link is the EXIF RelatedSoundFile tag.
		$exif = new TEXIF();
		$exif->setValueByName('RelatedSoundFile', 'SND00001.WAV');
		$reparsed = TEXIF::fromSegment($exif->toBinary());
		self::assertSame('SND00001.WAV', $reparsed->getValueByName('RelatedSoundFile'));

		$audio = TEXIFAudio::fromString($this->waveBytes(['ever' => '0300']));
		$audio->setRelatedImage('DSC00001.JPG');
		self::assertSame('DSC00001.JPG', TEXIFAudio::fromString($audio->toBinary())->getRelatedImage());
	}

	public function testStreamAndFileIo()
	{
		$audio = TEXIFAudio::fromString($this->waveBytes(['ever' => '0300', 'ecor' => "PradoCam\0"]));

		$stream = TStream::fromString('');
		$audio->writeTo($stream);
		$stream->rewind();
		self::assertSame('PradoCam', TEXIFAudio::fromStream($stream)->getManufacturer());

		$path = tempnam(sys_get_temp_dir(), 'exifaudio');
		try {
			self::assertGreaterThan(0, $audio->save($path));
			self::assertSame('PradoCam', TEXIFAudio::fromFile($path)->getManufacturer());
		} finally {
			@unlink($path);
		}

		self::expectException(TIOException::class);
		TEXIFAudio::fromFile('/nonexistent/nope.wav');
	}

	public function testBlankAudioAndRawAttributeAccess()
	{
		// A blank instance builds its own WAVE container.
		$audio = new TEXIFAudio();
		self::assertSame('WAVE', $audio->getRiff()->getFormType());
		self::assertFalse($audio->getHasExifList());

		$audio->setVersion('0300');
		$audio->setAttribute('exlt', "\x09custom");
		self::assertSame("\x09custom", $audio->getAttribute('exlt'));
		self::assertNull($audio->getAttribute('none'));

		$reparsed = TEXIFAudio::fromString($audio->toBinary());
		self::assertTrue($reparsed->getHasExifList());
		self::assertSame("\x09custom", $reparsed->getAttribute('exlt'));
		self::assertSame('0300', $reparsed->getVersion());
	}

	public function testAbsentTextAttributesReadAsNull()
	{
		// A WAVE carrying only the mandatory version has none of the text chunks, and
		// none of them is invented as an empty string.
		$audio = TEXIFAudio::fromString($this->waveBytes(['ever' => '0300']));
		self::assertNull($audio->getRelatedImage());
		self::assertNull($audio->getRecordingTime());
		self::assertNull($audio->getManufacturer());
		self::assertNull($audio->getModel());
		self::assertNull($audio->getUserComment());
		self::assertNull($audio->getUserCommentCharset());
		self::assertCount(1, $audio->getAttributes());
	}

	public function testRemovingATextAttributeDropsItsChunk()
	{
		$audio = TEXIFAudio::fromString($this->waveBytes([
			'ever' => '0300',
			'erel' => "DSC00001.JPG\0",
			'etim' => "10:05:10.130\0",
			'ecor' => "PradoCam\0",
			'emdl' => "PC-2000\0",
		]));
		$audio->setRelatedImage(null);
		$audio->setRecordingTime(null);
		$audio->setManufacturer(null);
		$audio->setModel(null);

		self::assertNull($audio->getAttribute(TEXIFAudio::RelatedImageChunk));
		self::assertSame(['ever'], array_keys($audio->getAttributes()));

		$reparsed = TEXIFAudio::fromString($audio->toBinary());
		self::assertTrue($reparsed->getHasExifList());
		self::assertSame('0300', $reparsed->getVersion());
		self::assertNull($reparsed->getRelatedImage());
		self::assertNull($reparsed->getRecordingTime());
		self::assertNull($reparsed->getManufacturer());
		self::assertNull($reparsed->getModel());
	}

	public function testDroppingEveryAttributeRemovesTheExifList()
	{
		$audio = TEXIFAudio::fromString($this->waveBytes(['ever' => '0300', 'erel' => "DSC00001.JPG\0"]));
		self::assertTrue($audio->getHasExifList());

		foreach (array_keys($audio->getAttributes()) as $id) {
			$audio->setAttribute($id, null);
		}
		self::assertSame([], $audio->getAttributes());

		$bytes = $audio->toBinary();
		self::assertTrue(TEXIFAudio::isWave($bytes));
		self::assertFalse(TEXIFAudio::isExifAudio($bytes));
		self::assertNull(TRIFF::fromString($bytes)->getChunk('LIST'));
		// The audio itself came through untouched.
		self::assertSame(8000, strlen(TRIFF::fromString($bytes)->getChunk('data')->getData()));

		// A WAVE that never had a list composes unchanged too.
		$plain = TEXIFAudio::fromString($this->waveBytes());
		self::assertFalse($plain->getHasExifList());
		self::assertNull(TRIFF::fromString($plain->toBinary())->getChunk('LIST'));
	}

	public function testWaveWithoutFormatOrDataChunks()
	{
		$body = 'WAVE' . 'data' . pack('V', 4) . "\x01\x02\x03\x04";
		$audio = TEXIFAudio::fromString('RIFF' . pack('V', strlen($body)) . $body);
		self::assertNull($audio->getFormat());
		self::assertNull($audio->getDurationSeconds());

		// A format chunk too short to hold the sixteen mandatory bytes is not read.
		$short = 'WAVE' . 'fmt ' . pack('V', 8) . pack('vvV', 1, 1, 8000);
		$truncated = TEXIFAudio::fromString('RIFF' . pack('V', strlen($short)) . $short);
		self::assertNull($truncated->getFormat());
		self::assertNull($truncated->getDurationSeconds());
	}

	public function testIsExifAudioRejectsNonWaveBytes()
	{
		self::assertFalse(TEXIFAudio::isExifAudio('not a riff container at all'));
		self::assertFalse(TEXIFAudio::isExifAudio('RIFF' . pack('V', 4) . 'AVI '));
	}

	public function testSaveToAnUnwritablePath()
	{
		$audio = TEXIFAudio::fromString($this->waveBytes(['ever' => '0300']));
		try {
			$audio->save('/no-such-directory-for-prado/SND00001.WAV');
			self::fail('save() accepted an unwritable path');
		} catch (TIOException $e) {
			self::assertSame('imagefile_no_temporary_file', $e->getErrorCode());
		}
	}

	public function testRejectsNonWaveRiff()
	{
		$riff = 'RIFF' . pack('V', 4) . 'AVI ';
		self::assertFalse(TEXIFAudio::isWave($riff));
		// The form type is four bytes of the file, which may be anything: the message shows
		// them as text only where they are text.
		try {
			TEXIFAudio::fromString('RIFF' . pack('V', 4) . "A\xFF\x00I");
			self::fail('a container of another form is not an Exif audio file');
		} catch (TIOException $e) {
			self::assertStringContainsString("the form type is 'A??I'", $e->getMessage());
		}
		self::expectException(TIOException::class);
		TEXIFAudio::fromString($riff);
	}

	public function testAFileThatWasOnlyReadIsWrittenAsItWasRead()
	{
		// Other lists beside an Exif list that holds nothing, an attribute id used twice,
		// and a last attribute with no byte to pad it: all of it is the file's.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$fmt = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8));
		$info = $chunk('LIST', 'INFO' . $chunk('INAM', "Title\0"));
		$cues = $chunk('LIST', 'adtl' . $chunk('labl', pack('V', 1) . "a cue\0"));
		$data = $chunk('data', str_repeat("\x80", 100));
		$wave = static fn (string ...$chunks): string => 'RIFF' . pack('V', 4 + strlen(implode('', $chunks))) . 'WAVE' . implode('', $chunks);

		$empty = $wave($fmt, $info, $chunk('LIST', 'exif'), $cues, $data);
		$audio = TEXIFAudio::fromString($empty);
		self::assertTrue($audio->getHasExifList());
		self::assertSame([], $audio->getAttributes());
		self::assertSame($empty, $audio->toBinary());

		$list = 'exif' . $chunk('ever', '0230') . $chunk('ecor', "first\0") . $chunk('ecor', "second\0") . 'emdl' . pack('V', 5) . 'model';
		$twice = $wave($fmt, 'LIST' . pack('V', strlen($list)) . $list . "\0", $data);
		$audio = TEXIFAudio::fromString($twice);
		self::assertSame('first', $audio->getManufacturer(), 'the first of an id is the attribute');
		self::assertSame($twice, $audio->toBinary());

		// Setting what an attribute already holds, or removing one the list lacks, is no change.
		$audio->setManufacturer('first');
		$audio->setRelatedImage(null);
		self::assertSame($twice, $audio->toBinary());

		// A changed attribute is replaced where it stands, and the second of its id goes;
		// the others keep their place and their bytes.
		$audio->setManufacturer('other');
		$round = TRIFF::fromString($audio->toBinary());
		self::assertSame(['ever', 'ecor', 'emdl'], array_map(static fn ($c) => $c->getType(), $round->getList('exif')->getChunks()));
		self::assertSame("other\0", $round->getList('exif')->getChunk('ecor')->getData());
		self::assertSame('model', $round->getList('exif')->getChunk('emdl')->getData());

		// Removing the last attribute takes the Exif list, and that list alone.
		$audio = TEXIFAudio::fromString($wave($fmt, $info, $chunk('LIST', 'exif' . $chunk('ever', '0230')), $cues, $data));
		$audio->setAttribute('ever', null);
		self::assertSame($wave($fmt, $info, $cues, $data), $audio->toBinary());

		// An id is four characters, however it is given.
		$audio->setAttribute('ab', 'short id');
		self::assertSame('short id', $audio->getAttribute('ab'));
		self::assertSame(['ab  ' => 'short id'], $audio->getAttributes());
		self::assertSame('short id', TEXIFAudio::fromString($audio->toBinary())->getAttribute('ab  '));
	}

	public function testABigEndianFileKeepsItsByteOrder()
	{
		$chunk = static fn (string $id, string $data): string => $id . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		$body = 'WAVE' . $chunk('fmt ', pack('nnNNnn', 1, 1, 8000, 8000, 1, 8)) . $chunk('LIST', 'exif' . $chunk('ever', '0230') . $chunk('ecor', "Maker\0")) . $chunk('data', str_repeat("\x80", 10));
		$bytes = 'RIFX' . pack('N', strlen($body)) . $body;
		$audio = TEXIFAudio::fromString($bytes);
		self::assertSame('Maker', $audio->getManufacturer());
		self::assertSame($bytes, $audio->toBinary());

		$audio->setModel('Model');
		$round = TEXIFAudio::fromString($audio->toBinary());
		self::assertSame(['0230', 'Maker', 'Model'], [$round->getVersion(), $round->getManufacturer(), $round->getModel()]);
		self::assertStringContainsString('emdl' . pack('N', 6) . "Model\0", $audio->toBinary());

		// A list made where the file had none is in the file's byte order as well.
		$plain = 'WAVE' . $chunk('data', str_repeat("\x80", 10));
		$audio = TEXIFAudio::fromString('RIFX' . pack('N', strlen($plain)) . $plain);
		$audio->setVersion('0230');
		self::assertStringContainsString('LIST' . pack('N', 16) . 'exif' . 'ever' . pack('N', 4) . '0230', $audio->toBinary());
	}

	public function testTheAttributesCountAgainstThePartCeiling()
	{
		// Each attribute is eight bytes on disk and a part in memory: read uncounted, a
		// file under the file ceiling ended the process.
		$list = 'exif';
		for ($i = 0; $i < 400; $i++) {
			$list .= sprintf('e%03d', $i) . pack('V', 0);
		}
		$body = 'WAVE' . 'LIST' . pack('V', strlen($list)) . $list;
		$bytes = 'RIFF' . pack('V', strlen($body)) . $body;
		self::assertCount(400, TEXIFAudio::fromString($bytes)->getAttributes());

		\Prado\IO\Image\TImageFile::setMaxParts(100);
		try {
			self::assertFalse(TEXIFAudio::isExifAudio($bytes), 'a file that is refused is not one');
			TEXIFAudio::fromString($bytes);
			self::fail('more attributes than the part ceiling allows were read');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertStringContainsString('parts', $e->getMessage());
		} finally {
			\Prado\IO\Image\TImageFile::setMaxParts(null);
		}
	}

	public function testAStreamIsReadFromItsStart()
	{
		$bytes = $this->waveBytes(['ever' => '0300']);
		$stream = TestIOHelper::dataResource($bytes);
		fseek($stream, 0, SEEK_END);
		self::assertSame('0300', TEXIFAudio::fromStream($stream)->getVersion());
		fclose($stream);
	}
}
