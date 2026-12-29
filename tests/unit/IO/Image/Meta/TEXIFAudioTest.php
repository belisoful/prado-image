<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFAudio;
use Prado\IO\Image\Meta\TWAVEMetadata;
use Prado\IO\Image\TPrivacyCategory;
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

	public function testAUnicodeCommentIsInTheByteOrderOfTheFile()
	{
		TestExtensions::requireIconv();
		// Unmarked UNICODE text is in the byte order of what holds it: a RIFF file's is
		// little-endian, a RIFX file's big-endian.
		$chunk = static fn (string $id, string $data): string => $id . pack('N', strlen($data)) . $data;
		$big = 'WAVE' . $chunk('data', "\x80\x80");
		$found = [];
		foreach (['RIFF' => $this->waveBytes(['ever' => '0300']), 'RIFX' => 'RIFX' . pack('N', strlen($big)) . $big] as $form => $bytes) {
			$audio = TEXIFAudio::fromString($bytes);
			$audio->setUserComment('Hi', 'UNICODE');
			$round = TEXIFAudio::fromString($audio->toBinary());
			$found[$form] = [bin2hex((string) $round->getAttribute('eucm')), $round->getUserComment()];
		}
		self::assertSame([
			'RIFF' => [bin2hex("UNICODE\0H\0i\0"), 'Hi'],
			'RIFX' => [bin2hex("UNICODE\0\0H\0i"), 'Hi'],
		], $found);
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
	public function testAScrubHoldsTheSoundToWhatItsChunksAreDefinedToHold()
	{
		// The sound and what says how it is played stay, cut to the length each is defined
		// to: the cue points to their count, the sampler chunk to its loops (the data of
		// the sampler is the maker's, and goes with the length that states it), the
		// instrument chunk to its seven bytes, and a format of the older forms to what it
		// holds.  A file with none of the carriers has nothing more to report.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$cue = pack('V', 1) . str_repeat("\x01", 24);
		$smpl = pack('V9', 0, 0, 0, 0, 0, 0, 0, 1, 2) . str_repeat("\x02", 24) . "\x03\x03";
		$inst = "\x3C\x00\x00\x00\x7F\x01\x7F";
		$wave = ContainerFixtures::wave($chunk('cue ', $cue . 'SECRET-cue'), $chunk('smpl', $smpl . 'SECRET-smpl'), $chunk('inst', $inst . 'SECRET-inst'), $chunk('fact', pack('V', 16)));
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(['bytes after the end of a chunk' => '3 chunks, 34 bytes: past what the chunk is defined to hold'], $audio->getUnreadData());
		self::assertSame(1, $audio->clearPrivateData());
		$loops = pack('V9', 0, 0, 0, 0, 0, 0, 0, 1, 0) . str_repeat("\x02", 24);
		self::assertSame(ContainerFixtures::wave($chunk('cue ', $cue), $chunk('smpl', $loops), $chunk('inst', $inst), $chunk('fact', pack('V', 16))), $audio->toBinary());
		self::assertSame([], $audio->getUnreadData());
		self::assertSame(0, $audio->clearPrivateData());

		// Chunks too short to state their counts hold what they hold.
		$short = ContainerFixtures::wave($chunk('cue ', "\x00\x00"), $chunk('smpl', 'ab'));
		self::assertSame([], TEXIFAudio::fromString($short)->getUnreadData());
		$plain = 'RIFF' . pack('V', 4 + 24) . 'WAVE' . $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8));
		$audio = TEXIFAudio::fromString($plain);
		self::assertSame([], $audio->getUnreadData());
		self::assertSame(0, $audio->clearPrivateData());
		self::assertSame($plain, $audio->toBinary());
	}

	public function testTheChunksOfTheSoundAreTakenOnceAndHeldToTheirLengths()
	{
		// The length of the sound, the size table of a 64-bit file and the sampler chunk
		// were held to no length, and a second format, sound, length or size table, which
		// no reader takes, was kept as the sound.  Each is held to its length, and the
		// second of a kind is of no known purpose.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$format = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16));
		$sound = $chunk('data', str_repeat("\x11", 32));
		$body = $format . $chunk('fact', pack('V', 16) . 'SECRET-fact') . $chunk('smpl', pack('V9', 0, 0, 0, 60, 0, 0, 0, 0, 12) . 'SECRET-smpl.')
			. $sound . $chunk('fmt ', 'SECRET-format') . $chunk('fact', 'SECRET-fact2') . $chunk('data', 'SECRET-data');
		$wave = 'RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body;
		$audio = TEXIFAudio::fromString($wave);
		$reported = $audio->getUnreadData();
		$removed = $audio->clearPrivateData(TPrivacyCategory::UnknownBlock);
		$kept = $format . $chunk('fact', pack('V', 16)) . $chunk('smpl', pack('V9', 0, 0, 0, 60, 0, 0, 0, 0, 0)) . $sound;
		self::assertSame([[
			'bytes after the end of a chunk' => '2 chunks, 23 bytes: past what the chunk is defined to hold',
			'second copies of the sound\'s chunks' => '3 chunks, 36 bytes: a chunk of the sound after the first of its kind, which no reader takes',
		], 2, 'RIFF' . pack('V', 4 + strlen($kept)) . 'WAVE' . $kept, []], [$reported, $removed, $audio->toBinary(), $audio->getUnreadData()]);

		// In a 64-bit file, the size table holds its sizes and its table and no more, and a
		// second one is no table.
		$rest = $format . $sound;
		$table = pack('PPPV', 0, 32, 8, 1) . 'abcd' . pack('P', 32);
		$wide = static fn (string $table, string $more = ''): string => 'RF64' . pack('V', 0xFFFFFFFF) . 'WAVE' . $chunk('ds64', $table) . $rest . $more;
		$audio = TEXIFAudio::fromString($wide($table . 'SECRET-table', $chunk('ds64', 'SECRET-ds64')));
		$reported = $audio->getUnreadData();
		$audio->clearPrivateData();
		$out = $audio->toBinary();
		self::assertSame([[
			'bytes after the end of a chunk' => '1 chunk, 12 bytes: past what the chunk is defined to hold',
			'second copies of the sound\'s chunks' => '1 chunk, 11 bytes: a chunk of the sound after the first of its kind, which no reader takes',
		], false, [], substr($table, 8)], [$reported, str_contains($out, 'SECRET'), TEXIFAudio::fromString($out)->getUnreadData(), substr(TEXIFAudio::fromString($out)->getRiff()->getChunk('ds64')->getData(), 8)]);
	}

	public function testWhatFollowsTheLengthOfACodedSoundIsKept()
	{
		// The length of the sound was held to four bytes in any coding; a coding other than
		// samples adds fields of its own after them.  Only where the sound is samples, of
		// whole numbers or of floating point, plainly or in an extensible format, does what
		// follows the four bytes go.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$fact = $chunk('fact', pack('VV', 16, 7));
		$extensible = static fn (int $coding): string => $chunk('fmt ', pack('vvVVvvvvV', 0xFFFE, 1, 8000, 16000, 2, 16, 22, 16, 4) . pack('V', $coding) . "\x00\x00\x10\x00\x80\x00\x00\xAA\x00\x38\x9B\x71");
		$outcomes = [];
		foreach ([
			'pcm' => $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16)),
			'float' => $chunk('fmt ', pack('vvVVvv', 3, 1, 8000, 32000, 4, 32)),
			'adpcm' => $chunk('fmt ', pack('vvVVvvv', 2, 1, 8000, 4096, 256, 4, 0)),
			'extensible pcm' => $extensible(1),
			'extensible other' => $extensible(0x55),
			'extensible cut short' => $chunk('fmt ', pack('vvVVvvv', 0xFFFE, 1, 8000, 16000, 2, 16, 0)),
			'no format' => '',
		] as $case => $format) {
			$body = $format . $fact . $chunk('data', str_repeat("\x11", 32));
			$audio = TEXIFAudio::fromString('RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body);
			$audio->clearPrivateData();
			$outcomes[$case] = $audio->getRiff()->getChunk('fact')?->getData();
		}
		self::assertSame(['pcm' => pack('V', 16), 'float' => pack('V', 16), 'adpcm' => pack('VV', 16, 7), 'extensible pcm' => pack('V', 16), 'extensible other' => pack('VV', 16, 7), 'extensible cut short' => pack('VV', 16, 7), 'no format' => pack('VV', 16, 7)], $outcomes);
	}

	public function testASoundInAWaveListIsKept()
	{
		// The sound may lie in a wave list, its data chunks between runs of silence; it was
		// removed as a list of unknown purpose.  It is the sound, held to the chunks a wave
		// list holds, and a data chunk after it is a second copy.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$format = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16));
		$list = 'wavl' . $chunk('data', str_repeat("\x11", 32)) . $chunk('slnt', pack('V', 100)) . $chunk('data', str_repeat("\x22", 32));
		$body = $format . $chunk('fact', pack('V', 116)) . $chunk('LIST', $list);
		$wave = 'RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body;
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame([[], 0, $wave], [$audio->getUnreadData(), $audio->clearPrivateData(), $audio->toBinary()]);
		$body = $format . $chunk('LIST', $list . $chunk('zzzz', 'SECRET-z'));
		self::assertSame(
			['wave list parts of unknown purpose' => '1 chunk, 8 bytes: not the sound or a run of silence'],
			TEXIFAudio::fromString('RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body)->getUnreadData(),
		);

		$held = 'wavl' . $chunk('data', str_repeat("\x11", 32)) . $chunk('slnt', pack('V', 100) . 'SECRET-slnt') . $chunk('zzzz', 'SECRET-zz') . 'SECRET';
		$body = $format . $chunk('LIST', $held) . $chunk('LIST', 'wavl' . $chunk('data', 'SECRET-second'));
		$audio = TEXIFAudio::fromString('RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body);
		$reported = $audio->getUnreadData();
		$audio->clearPrivateData();
		$body = $format . $chunk('LIST', 'wavl' . $chunk('data', str_repeat("\x11", 32)) . $chunk('slnt', pack('V', 100)));
		self::assertSame([[
			'lists of unknown purpose' => '1 chunk, 26 bytes: not a list this library knows',
			'wave list parts of unknown purpose' => '2 chunks, 26 bytes: not the sound or a run of silence',
		], 'RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body], [$reported, $audio->toBinary()]);
	}

	public function testTheDataChunkIsTheSoundBesideAWaveList()
	{
		// Where a wave list stood before the data chunk, the list was taken for the sound
		// and the data chunk for a second copy, which a scrub removed: a list that held no
		// sound left the file with none.  A data chunk is what every reader plays, so it is
		// the sound wherever it stands, and a wave list beside it is of unknown purpose; a
		// wave list that holds no sound or silence is none.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$format = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16));
		$sound = $chunk('data', str_repeat("\x11", 32));
		$wave = static fn (string $body): string => 'RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body;
		$outcomes = [];
		foreach ([
			'wave list first' => $chunk('LIST', 'wavl' . $chunk('data', 'SECRET-list')) . $sound,
			'empty wave list first' => $chunk('LIST', 'wavl' . $chunk('junk', 'SECRET')) . $sound,
			'wave list after' => $sound . $chunk('LIST', 'wavl' . $chunk('slnt', pack('V', 9)) . 'SECRET'),
			'no sound' => $chunk('LIST', 'wavl' . $chunk('junk', 'SECRET')),
		] as $case => $body) {
			$audio = TEXIFAudio::fromString($wave($format . $body));
			$audio->clearPrivateData();
			$outcomes[$case] = $audio->toBinary();
		}
		self::assertSame([
			'wave list first' => $wave($format . $sound),
			'empty wave list first' => $wave($format . $sound),
			'wave list after' => $wave($format . $sound),
			'no sound' => $wave($format),
		], $outcomes);
	}

	public function testAWaveListALazyReadLeavesInItsSourceIsTheSoundKeptWhole()
	{
		// A wave list a lazy read left in its source was not seen to be the sound, and a
		// scrub of unknown blocks removed it whole as a list of unknown purpose, the sound
		// with it.  It is told by the four bytes that open it, and kept whole and not looked
		// into, as media left in the source is, and reported as not looked into, kept by
		// every scrub; a list too short to hold a list type, left there or not, is none.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$list = $chunk('LIST', 'wavl' . $chunk('slnt', pack('V', 100)) . $chunk('data', str_repeat("\x11", 16)) . $chunk('zzzz', 'unlooked'));
		$body = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16)) . $list . $chunk('LIST', 'INFO' . $chunk('IART', "SECRET\0")) . $chunk('LIST', 'ab');
		$wave = 'RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body;
		$outcomes = [];
		foreach (['wave list' => ['LIST:wavl'], 'every list' => ['LIST']] as $name => $defer) {
			$source = fopen('php://memory', 'w+b');
			fwrite($source, $wave);
			rewind($source);
			$audio = new TEXIFAudio(TRIFF::fromStreamLazy($source, $defer));
			$report = $audio->getUnreadData();
			$removed = $audio->clearPrivateData();
			$target = fopen('php://memory', 'w+b');
			$audio->getRiff()->streamTo($target);
			rewind($target);
			$written = stream_get_contents($target);
			$outcomes[$name] = [array_keys($report), $removed, str_contains($written, $list), str_contains($written, 'SECRET'), array_keys($audio->getUnreadData())];
		}
		$unmeasured = [TEXIFAudio::UnmeasuredWaveList => '1 list, ' . (strlen($list) - 8) . ' bytes: the sound, left in its source by a lazy read; kept whole, with whatever it holds besides the sound'];
		self::assertSame($unmeasured, array_intersect_key($report, $unmeasured));
		self::assertSame([
			'wave list' => [['lists of unknown purpose', TEXIFAudio::UnmeasuredWaveList], 2, true, false, [TEXIFAudio::UnmeasuredWaveList]],
			'every list' => [['lists of unknown purpose', TEXIFAudio::UnmeasuredWaveList], 1, true, false, [TEXIFAudio::UnmeasuredWaveList]],
		], $outcomes);
	}

	public function testAWaveListIsMeasuredKeepingNothingAndCutInOneCopy()
	{
		// What a wave list holds besides the sound was measured by gathering the header, the
		// bytes and the pad of every chunk, whether it was cut or not, and every report
		// measures: a list of a million runs of silence, in a file within the file ceiling,
		// took more memory than the limit the ceiling was sized from.  Measuring keeps
		// nothing, and a cut costs one copy of the list.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$list = $chunk('LIST', 'wavl' . str_repeat($chunk('slnt', pack('V', 100)), 50000) . $chunk('zzzz', 'unlooked'));
		$body = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16)) . $list;
		$audio = TEXIFAudio::fromString('RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body);
		unset($body);
		$costs = [];
		foreach (['report' => static fn () => $audio->getUnreadData(), 'scrub' => static fn () => $audio->clearPrivateData(TPrivacyCategory::UnknownBlock)] as $name => $operation) {
			$held = memory_get_usage();
			memory_reset_peak_usage();
			$outcome = $operation();
			$costs[$name] = [is_array($outcome) ? count($outcome) : $outcome, (memory_get_peak_usage() - $held) / strlen($list)];
		}
		self::assertSame([['report' => 1, 'scrub' => 1], false], [array_map(static fn (array $cost) => $cost[0], $costs), str_contains($audio->toBinary(), 'unlooked')]);
		self::assertLessThan(0.5, $costs['report'][1], 'a report keeps nothing of the list');
		self::assertLessThan(2.5, $costs['scrub'][1], 'a cut costs one copy of the list');
	}

	public function testAWaveListIsGoneThroughByItsHeadersAndNeverReadIntoChunks()
	{
		// A wave list was read into its chunks, each counted against the part allowance the
		// file's chunks share: one of more chunks than the allowance threw at every scrub, and
		// one that fitted beside the chunks then held left too little for the list of tags
		// read after it, so that a report and every scrub threw, in either order of the
		// lists, with a segment after the container, and after an earlier scrub.  It is gone
		// through by its headers and cut where it lies, the sound and its silence kept, and
		// a byte that pads a chunk of the sound written as zero.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$info = $chunk('LIST', 'INFO' . $chunk('IART', "SECRET\0") . str_repeat($chunk('ICMT', "x\0"), 19));
		$outcomes = [];
		TImageFile::setMaxParts(50);
		try {
			foreach ([30, 300] as $runs) {
				$list = $chunk('LIST', 'wavl' . str_repeat($chunk('slnt', pack('V', 100)), $runs) . $chunk('data', 'abc') . 'data' . pack('V', 3) . 'defP' . $chunk('zzzz', 'unlooked'));
				foreach (['wave list first' => [$list, $info], 'tags first' => [$info, $list]] as $order => $lists) {
					$body = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16)) . implode('', $lists);
					$wave = 'RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body . 'RIFF' . pack('V', 4) . 'WAVE';
					$audio = TEXIFAudio::fromString($wave);
					$report = $audio->getUnreadData();
					$removed = [$audio->clearPrivateData(TPrivacyCategory::Author), $audio->clearPrivateData(TPrivacyCategory::Location), $audio->clearPrivateData(), $audio->clearPrivateData()];
					$written = $audio->toBinary();
					$outcomes["$runs $order"] = [$report['wave list parts of unknown purpose'] ?? null, $removed, str_contains($written, 'SECRET'), str_contains($written, 'unlooked'), substr_count($written, 'slnt' . pack('V', 4)), str_contains($written, "abc\0data" . pack('V', 3) . "def\0")];
				}
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
		$expected = static fn (int $runs) => ['1 chunk, 9 bytes: not the sound or a run of silence', [1, 0, 21, 0], false, false, $runs, true];
		self::assertSame([
			'30 wave list first' => $expected(30),
			'30 tags first' => $expected(30),
			'300 wave list first' => $expected(300),
			'300 tags first' => $expected(300),
		], $outcomes);
	}

	public function testAChannelAllocationIsKeptAndHeldToItsEntries()
	{
		// The channel allocation ties the tracks to the audio definition an axml document
		// holds, and was removed as a chunk of unknown purpose while the definition stayed.
		// It is kept; an entry that is not in the form of one is made zeros, and what
		// follows its entries is of no known purpose.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$entry = pack('v', 1) . 'ATU_00000001AT_00031001_01AP_00031001' . "\0";
		$wrong = pack('v', 2) . 'SECRET-entry' . str_repeat('.', 26);
		$axml = $chunk('axml', '<ebuCoreMain><coreMetadata><format><audioFormatExtended><audioTrackUID UID="ATU_00000001"/></audioFormatExtended></format></coreMetadata></ebuCoreMain>');
		$wave = ContainerFixtures::wave($chunk('chna', pack('vv', 1, 2) . $entry . str_repeat("\0", 40)), $axml);
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame([[], 0, $wave], [$audio->getUnreadData(), $audio->clearPrivateData(), $audio->toBinary()]);
		self::assertSame([], TEXIFAudio::fromString(ContainerFixtures::wave($chunk('chna', "\x01\x00")))->getUnreadData(), 'too short to state its entries');

		$audio = TEXIFAudio::fromString(ContainerFixtures::wave($chunk('chna', pack('vv', 2, 2) . $entry . $wrong . 'SECRET-after'), $axml));
		$reported = $audio->getUnreadData();
		$audio->clearPrivateData();
		self::assertSame([
			['chna entries of unknown purpose' => '1 chunk, 52 bytes: not in the form the entry is defined to have'],
			pack('vv', 2, 2) . $entry . str_repeat("\0", 40),
			[],
		], [$reported, $audio->getRiff()->getChunk('chna')->getData(), $audio->getUnreadData()]);
	}

	public function testAChannelAllocationOfChannelFormatsIsKept()
	{
		// An entry whose track names a channel format (BS.2076-2), or that leaves a
		// reference empty, was made zeros as an entry of no known purpose.  Every form the
		// standards give an entry is kept.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$entries = '';
		foreach (['AT_00010001_01', 'AC_00010001_00', "AC_00010001\0\0\0", 'AC_00010001   ', str_repeat("\0", 14)] as $index => $track) {
			$entries .= pack('v', $index + 1) . 'ATU_0000000' . ($index + 1) . $track . ($index === 4 ? str_repeat(' ', 11) : 'AP_00010001') . ($index === 3 ? ' ' : "\0");
		}
		$wave = ContainerFixtures::wave($chunk('chna', pack('vv', 5, 5) . $entries));
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame([[], 0, $wave], [$audio->getUnreadData(), $audio->clearPrivateData(), $audio->toBinary()]);
	}

	public function testAScrubOfA64BitWaveKeepsItsSizeTable()
	{
		// In a file of the 64-bit form the size table is how its sizes are read; in any other
		// it is one more chunk nothing here knows.  A document cleaned shorter changes the
		// size of the file, and the table says so.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$ixml = $chunk('iXML', '<BWFXML><NOTE>SECRET-note</NOTE></BWFXML>');
		$rest = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8)) . $chunk('LIST', 'exif' . $chunk('ever', '0230') . $chunk('emdl', "SECRET-model\0")) . $ixml . $chunk('data', str_repeat("\x80", 8));
		$table = $chunk('ds64', pack('PPPV', 4 + 36 + strlen($rest), 8, 8, 0));
		$wide = 'RF64' . pack('V', 0xFFFFFFFF) . 'WAVE' . $table . $rest;
		$audio = TEXIFAudio::fromString($wide);
		self::assertSame([], $audio->getUnreadData());
		self::assertSame(2, $audio->clearPrivateData(TPrivacyCategory::CameraModel | TPrivacyCategory::Description));
		$out = $audio->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame([strlen($out) - 8, '0230'], [unpack('P', $out, 20)[1], TEXIFAudio::fromString($out)->getVersion()]);

		$narrow = 'RIFF' . pack('V', 4 + strlen($table . $rest)) . 'WAVE' . $table . $rest;
		self::assertSame(['chunks of unknown purpose' => '1 chunk, 28 bytes: not a chunk this library knows'], TEXIFAudio::fromString($narrow)->getUnreadData());
	}

	public function testWhatThePacketHoldsUnreadIsReportedUnderItsName()
	{
		$xmp = new \Prado\IO\Image\Meta\TXMP();
		$xmp->setProperty('http://example.com/unknown/', 'secret', 'SECRET-value');
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('_PMX', $xmp->toPacketText())));
		$report = $audio->getUnreadData();
		self::assertNotSame([], $report);
		self::assertSame([], array_filter(array_keys($report), static fn (string $name): bool => !str_starts_with($name, 'XMP ')));
		self::assertGreaterThan(0, $audio->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertStringNotContainsString('SECRET', $audio->toBinary());
		self::assertSame([], TEXIFAudio::fromString($audio->toBinary())->getUnreadData());
	}

	/**
	 * Scrubs a WAVE file by each flag and says what each took: the markers gone, whether the
	 * chunk of a type kept its length, and what a second scrub by that flag found.
	 * @param string $wave The file.
	 * @param int[] $flags The flags.
	 * @param string $type The chunk whose length is told.
	 * @return array<int, array{0: string[], 1: int, 2: int}> By flag: the markers gone,
	 *   the length of that chunk after, and what a second scrub removed.
	 */
	private function scrubEach(string $wave, array $flags, string $type): array
	{
		$markers = static function (string $bytes): array {
			preg_match_all('/SECRET-[a-z0-9]+/', $bytes, $found);
			return $found[0];
		};
		$taken = [];
		foreach ($flags as $flag) {
			$audio = TEXIFAudio::fromString($wave);
			$audio->clearPrivateData($flag);
			$out = $audio->toBinary();
			$gone = array_values(array_diff($markers($wave), $markers($out)));
			sort($gone);
			$taken[$flag] = [$gone, strlen((string) $audio->getRiff()->getChunk($type)?->getData()), TEXIFAudio::fromString($out)->clearPrivateData($flag)];
		}
		return $taken;
	}

	public function testTheBroadcastExtensionIsCleanedFieldByField()
	{
		// The broadcast extension was reported and removed whole, so a scrub of the time or
		// the place left the originator, the date and time of origination, the UMID and the
		// coding history.  Each field goes with its category, made zeros where it lies; the
		// time reference and the loudness describe the sound and stay.
		$field = static fn (string $text, int $length): string => str_pad($text, $length, "\0");
		$fixed = $field('SECRET-description', 256) . $field('SECRET-originator', 32) . $field('SECRET-reference', 32) . 'SECRET-dat' . 'SECRET-t'
			. pack('P', 172800000) . pack('v', 2)
			. $field('SECRET-umid', 32) . 'SECRET-w' . $field('SECRET-where', 12) . $field('SECRET-org', 12)
			. pack('v5', 0xFF00, 0x0101, 0x0202, 0x0303, 0x0404) . str_repeat("\0", 180);
		$bext = $fixed . "SECRET-history\r\n";
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('bext', $bext));
		self::assertSame([], TEXIFAudio::fromString($wave)->getUnreadData());
		self::assertSame([
			TPrivacyCategory::Description => [['SECRET-description'], 618, 0],
			TPrivacyCategory::Author => [['SECRET-org', 'SECRET-originator'], 618, 0],
			TPrivacyCategory::CameraModel => [['SECRET-history', 'SECRET-originator'], 618, 0],
			TPrivacyCategory::SerialNumber => [['SECRET-reference', 'SECRET-umid'], 618, 0],
			TPrivacyCategory::Timestamp => [['SECRET-dat', 'SECRET-t', 'SECRET-w'], 618, 0],
			TPrivacyCategory::Location => [['SECRET-where'], 618, 0],
			TPrivacyCategory::Software => [['SECRET-history'], 618, 0],
		], $this->scrubEach($wave, [TPrivacyCategory::Description, TPrivacyCategory::Author, TPrivacyCategory::CameraModel, TPrivacyCategory::SerialNumber, TPrivacyCategory::Timestamp, TPrivacyCategory::Location, TPrivacyCategory::Software], 'bext'));
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(10, $audio->clearPrivateData());
		$kept = $audio->getRiff()->getChunk('bext')->getData();
		self::assertSame([pack('P', 172800000) . pack('v', 2), pack('v5', 0xFF00, 0x0101, 0x0202, 0x0303, 0x0404), 618], [substr($kept, 338, 10), substr($kept, 412, 10), strlen($kept)]);
		self::assertSame(str_repeat("\0", 338), substr($kept, 0, 338));

		// A field a version does not define is reserved, and is to be zeros: in a version 1
		// extension the loudness, read in the byte order of the file.  A chunk shorter than
		// the fixed fields does not read, and goes whole.
		$version1 = substr_replace($fixed, pack('n', 1), 346, 2);
		$rifx = 'RIFX' . pack('N', 4 + 8 + strlen($version1)) . 'WAVE' . 'bext' . pack('N', strlen($version1)) . $version1;
		self::assertSame(['bext fields of unknown purpose' => '5 parts, 10 bytes: not a field this library knows'], TEXIFAudio::fromString($rifx)->getUnreadData());
		$audio = TEXIFAudio::fromString($rifx);
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(str_repeat("\0", 10), substr($audio->getRiff()->getChunk('bext')->getData(), 412, 10));
		self::assertSame([], $audio->getUnreadData());
		self::assertSame(['metadata chunks that do not read' => '1 chunk, 601 bytes: not the layout their kind is defined to have'], TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('bext', substr($fixed, 0, 601))))->getUnreadData());
	}

	public function testTheCartChunkIsCleanedFieldByField()
	{
		// The fields of AES46, each with its category; the level and the post timers
		// describe the sound.  A timer's usage is four characters, a version four digits,
		// and the reserved bytes zeros: anything else there is of no known purpose.
		$field = static fn (string $text, int $length): string => str_pad($text, $length, "\0");
		$cart = '0101' . $field('SECRET-title', 64) . $field('SECRET-artist', 64) . $field('SECRET-cut', 64) . $field('SECRET-client', 64)
			. $field('SECRET-category', 64) . $field('SECRET-class', 64) . $field('SECRET-outcue', 64)
			. 'SECRET-sda' . 'SECRET-s' . 'SECRET-eda' . 'SECRET-e' . $field('SECRET-app', 64) . $field('SECRET-appversion', 64) . $field('SECRET-user', 64)
			. pack('V', 32768) . 'MRK ' . pack('V', 112) . "\x01\x02\x03\x04" . pack('V', 1) . str_repeat("\0", 48)
			. $field('SECRET-reserved', 276) . $field('SECRET-url', 1024) . "SECRET-tagtext\r\n";
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('cart', $cart));
		self::assertSame([
			'cart fields holding other than they are defined to' => '1 part, 8 bytes: past what the field is defined to hold',
			'cart fields of unknown purpose' => '1 part, 276 bytes: not a field this library knows',
		], TEXIFAudio::fromString($wave)->getUnreadData());
		self::assertSame([
			TPrivacyCategory::Description => [['SECRET-category', 'SECRET-class', 'SECRET-outcue', 'SECRET-tagtext', 'SECRET-title', 'SECRET-url', 'SECRET-user'], 2064, 0],
			TPrivacyCategory::Author => [['SECRET-artist', 'SECRET-client'], 2064, 0],
			TPrivacyCategory::SerialNumber => [['SECRET-cut'], 2064, 0],
			TPrivacyCategory::Timestamp => [['SECRET-e', 'SECRET-eda', 'SECRET-s', 'SECRET-sda'], 2064, 0],
			TPrivacyCategory::Software => [['SECRET-app', 'SECRET-appversion'], 2064, 0],
			TPrivacyCategory::UnknownBlock => [['SECRET-reserved'], 2064, 0],
		], $this->scrubEach($wave, [TPrivacyCategory::Description, TPrivacyCategory::Author, TPrivacyCategory::SerialNumber, TPrivacyCategory::Timestamp, TPrivacyCategory::Software, TPrivacyCategory::UnknownBlock], 'cart'));
		$audio = TEXIFAudio::fromString($wave);
		$audio->clearPrivateData();
		$kept = $audio->getRiff()->getChunk('cart')->getData();
		self::assertSame(['0101', pack('V', 32768) . 'MRK ' . pack('V', 112) . str_repeat("\0", 56)], [substr($kept, 0, 4), substr($kept, 680, 68)]);
		self::assertSame([], TEXIFAudio::fromString($audio->toBinary())->getUnreadData());
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('cart', 'v1.0' . str_repeat("\0", 2044))));
		self::assertSame(['cart fields holding other than they are defined to' => '1 part, 4 bytes: past what the field is defined to hold'], $audio->getUnreadData());
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(str_repeat("\0", 2048), $audio->getRiff()->getChunk('cart')->getData());
	}

	public function testAnIxmlDocumentIsCleanedElementByElement()
	{
		// iXML is read as XML, each element by where it lies: the production's notes, its
		// place, the copy of the broadcast extension; the rates and the place of the sound
		// on the timeline are kept and held to their form, and what iXML does not define is
		// of no known purpose.
		$ixml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<BWFXML><IXML_VERSION>2.10</IXML_VERSION><PROJECT>SECRET-project</PROJECT><NOTE>SECRET-note</NOTE><FILE_UID>SECRET-uid</FILE_UID><UBITS>SECRET-ubits</UBITS>'
			. '<SPEED><FILE_SAMPLE_RATE>48000</FILE_SAMPLE_RATE><TIMECODE_RATE>30000/1001</TIMECODE_RATE><TIMECODE_FLAG>NDF</TIMECODE_FLAG><MASTER_SPEED>SECRET-speed</MASTER_SPEED></SPEED>'
			. '<TRACK_LIST><TRACK_COUNT>1</TRACK_COUNT><TRACK_COUNT>1<!--SECRET-countcomment--></TRACK_COUNT><TRACK><CHANNEL_INDEX>1</CHANNEL_INDEX><NAME>SECRET-boom</NAME><FUNCTION>LEFT</FUNCTION></TRACK></TRACK_LIST>'
			. '<BEXT><BWF_ORIGINATOR>SECRET-recorder</BWF_ORIGINATOR><BWF_UMID>SECRET-umid</BWF_UMID><BWF_TIME_REFERENCE_LOW>172800000</BWF_TIME_REFERENCE_LOW><BWF_CODING_HISTORY>SECRET-history</BWF_CODING_HISTORY></BEXT>'
			. '<LOCATION><LOCATION_NAME>SECRET-place</LOCATION_NAME><LOCATION_GPS>SECRET-gps</LOCATION_GPS><LOCATION_TIME>SECRET-when</LOCATION_TIME></LOCATION>'
			. '<HISTORY>' . "\n " . '<ORIGINAL_FILENAME>SECRET-file</ORIGINAL_FILENAME>SECRET-loose</HISTORY>'
			. '<ASWG><project>SECRET-aswg</project></ASWG><!--SECRET-comment--><SPEED_NOTE>SECRET-stray</SPEED_NOTE></BWFXML>';
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('iXML', $ixml));
		self::assertSame([
			'iXML fields holding other than they are defined to' => '1 part, 41 bytes: past what the field is defined to hold',
			'iXML fields of unknown purpose' => '5 parts, 167 bytes: not a field this library knows',
		], TEXIFAudio::fromString($wave)->getUnreadData());
		$taken = $this->scrubEach($wave, [TPrivacyCategory::Description, TPrivacyCategory::Location, TPrivacyCategory::Timestamp, TPrivacyCategory::SerialNumber, TPrivacyCategory::Author, TPrivacyCategory::Software], 'iXML');
		self::assertSame([
			TPrivacyCategory::Description => ['SECRET-boom', 'SECRET-file', 'SECRET-note', 'SECRET-project'],
			TPrivacyCategory::Location => ['SECRET-gps', 'SECRET-place', 'SECRET-umid'],
			TPrivacyCategory::Timestamp => ['SECRET-ubits', 'SECRET-umid', 'SECRET-when'],
			TPrivacyCategory::SerialNumber => ['SECRET-uid', 'SECRET-umid'],
			TPrivacyCategory::Author => ['SECRET-recorder', 'SECRET-umid'],
			TPrivacyCategory::Software => ['SECRET-history'],
		], array_map(static fn (array $each): array => $each[0], $taken));
		self::assertSame([0, 0, 0, 0, 0, 0], array_values(array_map(static fn (array $each): int => $each[2], $taken)));

		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(14, $audio->clearPrivateData());
		self::assertSame(
			'<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<BWFXML><IXML_VERSION>2.10</IXML_VERSION><SPEED><FILE_SAMPLE_RATE>48000</FILE_SAMPLE_RATE><TIMECODE_RATE>30000/1001</TIMECODE_RATE><TIMECODE_FLAG>NDF</TIMECODE_FLAG></SPEED>'
			. '<TRACK_LIST><TRACK_COUNT>1</TRACK_COUNT><TRACK><CHANNEL_INDEX>1</CHANNEL_INDEX><FUNCTION>LEFT</FUNCTION></TRACK></TRACK_LIST><BEXT><BWF_TIME_REFERENCE_LOW>172800000</BWF_TIME_REFERENCE_LOW></BEXT><LOCATION/><HISTORY>' . "\n " . '</HISTORY></BWFXML>' . "\n",
			$audio->getRiff()->getChunk('iXML')->getData(),
		);
		self::assertSame([], TEXIFAudio::fromString($audio->toBinary())->getUnreadData());

		// A document that does not parse, or is not iXML, does not read, and goes whole.
		$unread = ['metadata chunks that do not read' => '2 chunks, 39 bytes: not the layout their kind is defined to have'];
		self::assertSame($unread, TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('iXML', '<BWFXML>SECRET-a'), ContainerFixtures::chunk('iXML', '<OTHER>SECRET-b</OTHER>')))->getUnreadData());
	}

	public function testAnAxmlDocumentIsCleanedElementByElement()
	{
		// EBU Core by its elements; the Audio Definition Model is the layout of the sound,
		// and only the names a person gives a programme, its contents and its objects go,
		// with the descriptions.  Its other values are held to the form of ids, numbers,
		// times and the words of its vocabularies.
		$axml = '<?xml-stylesheet href="SECRET-pi"?>' . '<ebuCoreMain xmlns="urn:ebu:metadata-schema:ebuCore_2014" version="1.0" dateLastModified="SECRET-modified" foo="SECRET-attr">'
			. '<coreMetadata><title>SECRET-title</title><creator>SECRET-creator</creator><date>SECRET-date</date><coverage>SECRET-coverage</coverage><identifier>SECRET-id</identifier>'
			. '<format><audioFormatExtended><!--SECRET-admcomment-->'
			. '<audioProgramme audioProgrammeID="APR_1001" audioProgrammeName="SECRET-programme" start="00:00:00.00000">' . "\n  " . '<audioProgrammeLabel>SECRET-label</audioProgrammeLabel>SECRET-stray<audioContentIDRef>ACO_1001</audioContentIDRef></audioProgramme>'
			. '<audioChannelFormat audioChannelFormatID="AC_00010001" audioChannelFormatName="RoomCentricLeft"><audioBlockFormat audioBlockFormatID="AB_00010001_00000001"><speakerLabel>M+030</speakerLabel><position coordinate="azimuth">30.0</position><gain>SECRET gain!</gain></audioBlockFormat></audioChannelFormat>'
			. '</audioFormatExtended><fileName>SECRET-filename</fileName></format></coreMetadata></ebuCoreMain>';
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('axml', $axml));
		self::assertSame([
			'axml fields of unknown purpose' => '5 parts, 125 bytes: not a field this library knows',
			'axml fields holding other than they are defined to' => '1 part, 12 bytes: past what the field is defined to hold',
		], TEXIFAudio::fromString($wave)->getUnreadData());
		self::assertSame([
			TPrivacyCategory::Description => [['SECRET-label', 'SECRET-programme', 'SECRET-title'], 0],
			TPrivacyCategory::Author => [['SECRET-creator'], 0],
			TPrivacyCategory::Timestamp => [['SECRET-coverage', 'SECRET-date', 'SECRET-modified'], 0],
			TPrivacyCategory::Location => [['SECRET-coverage'], 0],
			TPrivacyCategory::SerialNumber => [['SECRET-id'], 0],
		], array_map(static fn (array $each): array => [$each[0], $each[2]], $this->scrubEach($wave, [TPrivacyCategory::Description, TPrivacyCategory::Author, TPrivacyCategory::Timestamp, TPrivacyCategory::Location, TPrivacyCategory::SerialNumber], 'axml')));
		$audio = TEXIFAudio::fromString($wave);
		$audio->clearPrivateData();
		$out = $audio->getRiff()->getChunk('axml')->getData();
		self::assertSame([false, true, true, true], [str_contains($out, 'SECRET'), str_contains($out, 'audioChannelFormatName="RoomCentricLeft"'), str_contains($out, '<speakerLabel>M+030</speakerLabel>'), str_contains($out, 'audioProgrammeID="APR_1001"')]);
		self::assertSame([], TEXIFAudio::fromString($audio->toBinary())->getUnreadData());
	}

	public function testTheFormsOfAFieldDoNotGoBackOverItsSpaces()
	{
		// Two of the forms a field of iXML or aXML is held to went back over the spaces
		// around the value for every place they could begin: 161 KB of spaces took seventeen
		// seconds to report.  Each form takes the spaces once.
		$forms = [TWAVEMetadata::NumberForm, TWAVEMetadata::RateForm, TWAVEMetadata::WordForm, TWAVEMetadata::VersionForm, TWAVEMetadata::LanguageForm, TWAVEMetadata::AdmValueForm, TWAVEMetadata::IxmlFields['BWFXML/SPEED/TIMECODE_FLAG']];
		// Counted, not timed: PCRE is given two steps of backtracking for each space, which
		// a form that goes back over them runs out of (PREG_BACKTRACK_LIMIT_ERROR).
		$spaces = str_repeat(' ', 50000);
		$limit = ini_get('pcre.backtrack_limit');
		ini_set('pcre.backtrack_limit', (string) (2 * strlen($spaces)));
		$took = [];
		try {
			foreach ($forms as $form) {
				$took[] = [preg_match($form, $spaces . '!'), preg_last_error()];
			}
		} finally {
			ini_set('pcre.backtrack_limit', (string) $limit);
		}
		self::assertSame(array_fill(0, count($forms), [0, PREG_NO_ERROR]), $took);
	}

	public function testANamespaceDeclarationNothingUsesIsRemoved()
	{
		// A document may declare namespaces nothing in it uses, and the prefix and the name
		// of each are text of the writer's choosing: they stayed through every scrub.  Each
		// is of no known purpose, and one that named only what a scrub removed goes with it.
		$ixml = '<BWFXML xmlns:unused="urn:SECRET-uri" xmlns:SECRET-prefix="urn:x" xmlns:n="urn:SECRET-n"><IXML_VERSION>2.10</IXML_VERSION>'
			. '<n:EXTRA xmlns="urn:SECRET-default">1</n:EXTRA><NOTE>SECRET-note</NOTE></BWFXML>';
		$outcomes = [];
		foreach ([TEXIFAudio::class, TWaveNoSimpleXmlAudio::class] as $class) {
			$audio = $class::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('iXML', $ixml)));
			$reported = $audio->getUnreadData();
			$audio->clearPrivateData(TPrivacyCategory::UnknownBlock);
			$unknown = $audio->getRiff()->getChunk('iXML')->getData();
			$audio->clearPrivateData(TPrivacyCategory::Description);
			$outcomes[$class] = [$reported, preg_match('/SECRET-(?!note)/', $unknown), $audio->getRiff()->getChunk('iXML')->getData(), $audio->getUnreadData()];
		}
		self::assertSame(array_fill_keys([TEXIFAudio::class, TWaveNoSimpleXmlAudio::class], [
			['iXML fields of unknown purpose' => '4 parts, ' . (strlen(' xmlns:unused="urn:SECRET-uri"') + strlen(' xmlns:SECRET-prefix="urn:x"') + strlen('<n:EXTRA xmlns="urn:SECRET-default">1</n:EXTRA>') + strlen(' xmlns="urn:SECRET-default"')) . ' bytes: not a field this library knows'],
			0,
			'<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<BWFXML><IXML_VERSION>2.10</IXML_VERSION></BWFXML>' . "\n",
			[],
		]), $outcomes);
	}

	public function testADeclarationIsFoundUnderAnyLocale()
	{
		// The start tags were read with a class of spaces, which depends on the locale:
		// under a UTF-8 one on macOS it takes in byte A0, the second byte of `à` and of
		// `Р`, so a declaration whose prefix holds one was not found, reported removed and
		// written back, at every scrub.  The spaces are XML's four, spelled out.
		$previous = setlocale(LC_CTYPE, '0');
		$locale = setlocale(LC_CTYPE, 'en_US.UTF-8', 'en_US.utf8', 'C.UTF-8', 'C.utf8', 'de_DE.UTF-8');
		if ($locale === false) {
			self::markTestSkipped('No UTF-8 locale is installed.');
		}
		$ixml = "<BWFXML xmlns:\u{E0}=\"urn:SECRET-a\" xmlns:\u{420}=\"urn:SECRET-b\"><NOTE xmlns:x\u{E0}=\"urn:SECRET-c\">n</NOTE></BWFXML>";
		$outcomes = [];
		try {
			foreach ([TEXIFAudio::class, TWaveNoSimpleXmlAudio::class] as $class) {
				$audio = $class::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('iXML', $ixml)));
				$reported = $audio->getUnreadData();
				$audio->clearPrivateData(TPrivacyCategory::UnknownBlock);
				$again = $class::fromString($audio->toBinary());
				$outcomes[$class] = [count($reported), str_contains($audio->toBinary(), 'SECRET'), $again->getUnreadData(), $again->clearPrivateData(TPrivacyCategory::UnknownBlock)];
			}
		} finally {
			setlocale(LC_CTYPE, $previous);
		}
		self::assertSame(array_fill_keys([TEXIFAudio::class, TWaveNoSimpleXmlAudio::class], [1, false, [], 0]), $outcomes);
	}

	public function testANamespaceThatHoldsALessThanSignIsWrittenSoItReads()
	{
		// libxml writes a namespace as it holds it, so one declared with `&lt;` was written
		// with a `<`: the document no longer read, and a full scrub of the file after that
		// removed the chunk with every field it keeps.  It is written escaped, and a tab,
		// a line feed or a carriage return as a reference, since written as itself it is
		// read back as a space and the namespace is another.
		$outcomes = [];
		foreach ([
			'unused prefix' => ['<BWFXML xmlns="u:x&lt;y" xmlns:b="u:SECRET"><NOTE>n</NOTE><IXML_VERSION>2.10</IXML_VERSION></BWFXML>', TPrivacyCategory::UnknownBlock],
			'full scrub' => ['<BWFXML xmlns="u:x&lt;y"><NOTE>n</NOTE><IXML_VERSION>2.10</IXML_VERSION></BWFXML>', TPrivacyCategory::All],
			'tab' => ['<BWFXML xmlns="u:x&#9;y&#10;z&#13;" xmlns:b="u:SECRET"><NOTE>n</NOTE></BWFXML>', TPrivacyCategory::UnknownBlock],
		] as $case => [$ixml, $types]) {
			$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('iXML', $ixml)));
			$removed = $audio->clearPrivateData($types);
			$again = TEXIFAudio::fromString($audio->toBinary());
			$read = new \DOMDocument();
			$errors = libxml_use_internal_errors(true);
			$read->loadXML($again->getRiff()->getChunk('iXML')->getData());
			libxml_clear_errors();
			libxml_use_internal_errors($errors);
			$outcomes[$case] = [$removed > 0, str_contains($audio->toBinary(), 'SECRET'), $again->getUnreadData(), $read->documentElement->namespaceURI, $again->clearPrivateData()];
		}
		self::assertSame([
			'unused prefix' => [true, false, [], 'u:x<y', 1],
			'full scrub' => [true, false, [], 'u:x<y', 0],
			'tab' => [true, false, [], "u:x\ty\nz\r", 1],
		], $outcomes);
	}

	public function testACopyOfAFileKnowsWhatWasFoundOfItsChunks()
	{
		// A document that could not be written cleaned is known by its chunk, and so it is
		// in a copy, by the copy's.
		$ixml = '<BWFXML xmlns:b="u:SECRET"><NOTE>SECRET-note</NOTE></BWFXML>';
		$audio = TUnwritableXmlAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('iXML', $ixml)));
		$audio->clearPrivateData(TPrivacyCategory::Description);
		$copy = clone $audio;
		self::assertSame([TEXIFAudio::UnwritableCarrier], array_keys($copy->getUnreadData()));
		self::assertSame([1, []], [$copy->clearPrivateData(), $copy->getUnreadData()]);
		self::assertSame([TEXIFAudio::UnwritableCarrier], array_keys($audio->getUnreadData()));
		self::assertStringContainsString('SECRET', $audio->toBinary());
	}

	public function testACopyOfAnXmlChunkIsADocumentOfItsOwn()
	{
		// The declarations a scrub removes are known by their elements, which in a copy
		// are others: the copy was written with those it reported gone.
		$ixml = '<BWFXML xmlns:SECRET="u:x"><PROJECT xmlns:SECRET2="u:y">SECRET-project</PROJECT><NOTE>SECRET-note</NOTE></BWFXML>';
		$read = TWAVEMetadata::read('iXML', $ixml);
		$plain = clone $read;
		$plain->clear(TPrivacyCategory::Description);
		$read->clear(TPrivacyCategory::UnknownBlock);
		$copy = clone $read;
		$copy->clear(TPrivacyCategory::Description);
		self::assertSame([
			'<BWFXML xmlns:SECRET="u:x"/>',
			'<BWFXML><PROJECT>SECRET-project</PROJECT><NOTE>SECRET-note</NOTE></BWFXML>',
			'<BWFXML/>',
		], array_map(static fn (object $chunk): string => trim((string) preg_replace('/^<\?xml[^>]*>/', '', $chunk->toBinary())), [$plain, $read, $copy]));
	}

	public function testADocumentThatWouldNotBeWrittenAsXmlIsKeptAsItWasRead()
	{
		// A document that would be written as text that does not read is not written: the
		// chunk is kept as it was read, and nothing is counted removed from it.  It keeps
		// the fields of the categories asked for, so it is from then on an unread carrier,
		// reported, and removed whole by a scrub of unread carriers.
		$ixml = '<BWFXML xmlns:b="u:SECRET"><NOTE>SECRET-note</NOTE></BWFXML>';
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('iXML', $ixml));
		$audio = TUnwritableXmlAudio::fromString($wave);
		$reported = $audio->getUnreadData();
		$outcomes = [$reported, $audio->clearPrivateData(TPrivacyCategory::Description), $audio->toBinary(), $audio->getUnreadData(), $audio->clearPrivateData(TPrivacyCategory::Description)];
		$outcomes[] = $audio->clearPrivateData();
		$outcomes[] = str_contains($audio->toBinary(), 'SECRET');
		$outcomes[] = $audio->getUnreadData();
		// One full scrub of a file just opened is enough: the document is found unwritable
		// in that call and removed whole in it, counted once, and a second finds nothing.
		$fresh = TUnwritableXmlAudio::fromString($wave);
		$outcomes[] = [$fresh->clearPrivateData(), str_contains($fresh->toBinary(), 'SECRET'), $fresh->getUnreadData(), $fresh->clearPrivateData()];
		self::assertSame([
			['iXML fields of unknown purpose' => '1 part, 19 bytes: not a field this library knows'],
			0,
			$wave,
			[TEXIFAudio::UnwritableCarrier => '1 chunk, ' . strlen($ixml) . ' bytes: a document a scrub could not write as XML that reads, kept with every field it held'],
			0,
			1,
			false,
			[],
			[1, false, [], 0],
		], $outcomes);
	}

	public function testTheDeclarationsOfADocumentAreReadFromItsText()
	{
		// Without SimpleXML an element's declarations were read from the namespace axis of
		// a copy of it, which costs the square of what it declares.  They are read from
		// the start tags of the document as libxml writes it, past its comments,
		// instructions, character data and end tags, a namespace in either quotes.
		$text = '<?xml version="1.0"?><?first <a xmlns:x="1">?><!-- <b xmlns:y="2"> --><R xmlns:a="urn:a&amp;1" xmlns:b=\'urn:b"\' xmlns:c="urn:c&quot;\'" xmlns="urn:d&amp;2">'
			. '<![CDATA[<c xmlns:z="3">]]><!-- <d> --><?second <e xmlns:w="4"?><a:S xmlns:e="urn:e"/><T xmlns:a="urn:other"></T></R>';
		$document = new \DOMDocument();
		$document->loadXML($text, LIBXML_NOWARNING | LIBXML_NOERROR);
		// A libxml before 2.14 holds the ampersand of a namespace as a reference to it.
		$first = $document->documentElement->lookupNamespaceURI('a');
		$default = $document->documentElement->lookupNamespaceURI(null);
		$read = [];
		foreach ([\Prado\IO\Image\Meta\TXMP::class, TWaveNoSimpleXmlXmp::class] as $class) {
			[$declared, $used] = $class::readNamespaceUse($document->documentElement);
			$read[$class] = [array_map(static fn (array $declaration): string => $declaration[0]->localName . ' ' . $declaration[1] . ' ' . $declaration[2], $declared), array_keys($used)];
		}
		self::assertSame(array_fill_keys([\Prado\IO\Image\Meta\TXMP::class, TWaveNoSimpleXmlXmp::class], [
			["R a $first", 'R b urn:b"', 'R c urn:c"\'', "R  $default", 'S e urn:e', 'T a urn:other'],
			[" $default", "a $first"],
		]), $read);
	}

	public function testAChunkIsGoneThroughOnceToReportWhatItAndItsPicturesHoldUnread()
	{
		// What a chunk holds unread and what its pictures hold were found by two walks of
		// the chunk, one for each report, and a walk of a long document is most of the cost
		// of a report.  One walk gives both.
		$ixml = '<BWFXML><NOTE>a note</NOTE><ZZZZ>unknown</ZZZZ></BWFXML>';
		$audio = TPartsCountingAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('iXML', $ixml)));
		TPartsCountingMetadata::$walks = 0;
		$report = $audio->getUnreadData();
		$metadata = TWAVEMetadata::read('iXML', $ixml);
		self::assertSame([
			['iXML fields of unknown purpose' => '1 part, 20 bytes: not a field this library knows'],
			1,
			[$metadata->getUnread(), $metadata->getPictureUnread()],
		], [$report, TPartsCountingMetadata::$walks, $metadata->getUnreadWithPictures()]);
	}

	public function testManyNamespaceDeclarationsAreRemovedInTheTimeTheyAreLong()
	{
		// Each unused declaration was removed from the tree on its own, and PHP 8.2 keeps
		// a removed declaration in a list of the document's that each removal goes through
		// to its end: 112,000 took twenty-four seconds to remove, where reading them took
		// one.  The document is written without them, in one pass over the text: ten times
		// as many declarations take the same calls, the start tags are gone through a
		// constant number of times for each element, and no declaration is removed from
		// the tree.  Counted, not timed.
		$counts = [];
		foreach ([true, false] as $simpleXml) {
			foreach ([200, 2000] as $many) {
				$declarations = '';
				for ($i = 0; $i < $many / 20; $i++) {
					$declarations .= " xmlns:p$i=\"urn:$i\"";
				}
				$wave = ContainerFixtures::wave(ContainerFixtures::chunk('iXML', '<BWFXML>' . str_repeat("<NOTE$declarations>a</NOTE>", 20) . '</BWFXML>'));
				TNamespaceCountingXmp::$simpleXml = $simpleXml;
				TNamespaceCountingXmp::$calls = ['readNamespaceUse' => 0, 'writeWithoutDeclarations' => 0, 'removeAttributeNS' => 0];
				TNamespaceCountingXmp::$tags = 0;
				$audio = TNamespaceCountingAudio::fromString($wave);
				$reported = $audio->getUnreadData();
				$removed = $audio->clearPrivateData(TPrivacyCategory::UnknownBlock);
				$written = $audio->toBinary();
				$counts[$simpleXml ? 'SimpleXML' : 'start tags'][$many] = [
					$reported === ['iXML fields of unknown purpose' => "$many parts, " . (strlen($declarations) * 20) . ' bytes: not a field this library knows'],
					$removed > 0 && substr_count($written, 'xmlns') === 0,
					TNamespaceCountingXmp::$calls,
					TNamespaceCountingXmp::$tags,
				];
			}
		}
		// Twenty-one elements, each start tag gone through by every reading of the
		// declarations a report and a scrub make, and by the one writing.
		$expected = [];
		foreach ($counts as $way => $at) {
			$expected[$way] = array_fill_keys([200, 2000], [true, true, array_replace($at[200][2], ['removeAttributeNS' => 0]), min($at[200][3], 10 * 21)]);
		}
		self::assertSame($expected, $counts);
	}

	public function testAChunkThatDidNotReadUnderALowerCeilingIsReadAgain()
	{
		// A chunk judged not to read was judged so for as long as its bytes stayed, and a
		// caller that raised the ceiling it did not read under had a scrub of the category
		// that names its fields remove nothing.  The judgement is kept with the ceilings it
		// was made within.
		$ixml = '<BWFXML>' . str_repeat('<NOTE>a</NOTE>', 40) . '<PROJECT>SECRET</PROJECT></BWFXML>';
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('iXML', $ixml));
		$audio = TEXIFAudio::fromString($wave);
		TImageFile::setMaxParts(4 - intdiv(strlen($wave), TImageFile::BytesPerExtraPart));
		try {
			$low = array_keys($audio->getUnreadData());
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::assertSame([['metadata chunks that do not read'], [], true, false], [$low, $audio->getUnreadData(), $audio->clearPrivateData(TPrivacyCategory::Description) > 0, str_contains($audio->toBinary(), 'SECRET')]);

		// So where a file ceiling is set, one of the length in force too, which takes the
		// bytes held out of what the budget pays for.
		$text = mb_convert_encoding($ixml, 'UTF-16LE', 'UTF-8');
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('iXML', "\xFF\xFE" . $text));
		$audio = TEXIFAudio::fromString($wave);
		TImageFile::setMaxParts(100000);
		TImageFile::setMemoryBudget(4 * strlen($wave) + 1000);
		try {
			$low = array_keys($audio->getUnreadData());
			TImageFile::setMaxFileSize(TImageFile::getMaxFileSize());
			self::assertSame([['metadata chunks that do not read'], []], [$low, $audio->getUnreadData()]);
		} finally {
			TImageFile::setMaxParts(null);
			TImageFile::setMemoryBudget(null);
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testTheDocumentsOfAFileAreReadOneAtATime()
	{
		// Each document was read and held for as long as the file was: 110 documents each
		// within the part allowance took 437 MB.  Each is read within an allowance of its
		// own and let go before the next is read, so that what one reads as does not
		// depend on the others, and a scrub of the same flags a second time finds nothing.
		$text = static fn (string $mark): string => '<BWFXML>' . str_repeat('<NOTE>a</NOTE>', 10) . "<PROJECT>$mark</PROJECT></BWFXML>";
		$document = static fn (string $mark): string => ContainerFixtures::chunk('iXML', $text($mark));
		$long = '<BWFXML>' . str_repeat('<NOTE>a</NOTE>', 20) . '<PROJECT>SECRET-four</PROJECT></BWFXML>';
		$wave = ContainerFixtures::wave($document('SECRET-one'), $document('SECRET-two'), $document('SECRET-three'), ContainerFixtures::chunk('iXML', $long));
		TDocumentCountingMetadata::$open = [];
		TDocumentCountingMetadata::$most = 0;
		try {
			TImageFile::setMaxParts(16 - intdiv(strlen($wave), TImageFile::BytesPerExtraPart));
			$audio = TDocumentCountingAudio::fromString($wave);
			$reported = $audio->getUnreadData();
			$removed = $audio->clearPrivateData(TPrivacyCategory::Description);
			$most = TDocumentCountingMetadata::$most;
			$again = TEXIFAudio::fromString($audio->toBinary());
			$outcomes = [$reported, $removed, $again->getUnreadData(), $again->clearPrivateData(TPrivacyCategory::Description), substr_count($again->toBinary(), 'SECRET'), $most];
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::assertSame([['metadata chunks that do not read' => '1 chunk, ' . strlen($long) . ' bytes: not the layout their kind is defined to have'], 33, $reported, 0, 1, 1], $outcomes);
	}

	/**
	 * An ID3v2 tag of frames, padded to a length.
	 * @param int $version 3 or 4.
	 * @param string $frames The frames.
	 * @param int $padding The zeros after them.
	 * @param int $flags The flags of the tag.
	 * @return string The tag.
	 */
	private function id3(int $version, string $frames, int $padding = 0, int $flags = 0): string
	{
		$size = strlen($frames) + $padding;
		return 'ID3' . chr($version) . "\0" . chr($flags) . pack('C4', $size >> 21 & 0x7F, $size >> 14 & 0x7F, $size >> 7 & 0x7F, $size & 0x7F) . $frames . str_repeat("\0", $padding);
	}

	/**
	 * A frame of an ID3v2.3 tag, or of an ID3v2.4 one where the length is under 128 or
	 * is given in four bytes of seven.
	 * @param string $id The frame id.
	 * @param string $payload What it holds.
	 * @param int $format The second byte of its flags.
	 * @param bool $syncSafe Whether the length is in four bytes of seven, as ID3v2.4 has it.
	 * @return string The frame.
	 */
	private function frame(string $id, string $payload, int $format = 0, bool $syncSafe = false): string
	{
		$size = strlen($payload);
		return $id . ($syncSafe ? pack('C4', $size >> 21 & 0x7F, $size >> 14 & 0x7F, $size >> 7 & 0x7F, $size & 0x7F) : pack('N', $size)) . "\0" . chr($format) . $payload;
	}

	public function testAnId3TagIsCleanedFrameByFrame()
	{
		// The frames of an ID3 tag by their ids, the tag keeping its length with the zeros
		// ID3 pads a tag with.  A picture is a file of its own and an unread carrier; the
		// tempo is kept and held to its form.
		$frames = $this->frame('TIT2', "\x00SECRET-title") . $this->frame('TPE1', "\x03SECRET-artist") . $this->frame('TDRC', "\x00SECRET-date")
			. $this->frame('TSSE', "\x00SECRET-encoder") . $this->frame('UFID', "SECRET-ufid") . $this->frame('APIC', "SECRET-picture")
			. $this->frame('PRIV', 'SECRET-private') . $this->frame('TBPM', "\x00" . '120') . $this->frame('TLEN', "\x00SECRET-length")
			. $this->frame('TKEY', "\x00" . 'Ebm', 0x40);
		$tag = $this->id3(4, $frames, 32);
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $tag));
		self::assertSame([
			'ID3 pictures and files not read' => '1 part, 24 bytes: a picture or a file of its own, whose metadata is not read',
			'ID3 fields of unknown purpose' => '1 part, 24 bytes: not a field this library knows',
			'ID3 fields holding other than they are defined to' => '2 parts, 38 bytes: past what the field is defined to hold',
		], TEXIFAudio::fromString($wave)->getUnreadData());
		$length = strlen($tag);
		self::assertSame([
			TPrivacyCategory::Description => [['SECRET-title'], $length, 0],
			TPrivacyCategory::Author => [['SECRET-artist'], $length, 0],
			TPrivacyCategory::Timestamp => [['SECRET-date'], $length, 0],
			TPrivacyCategory::Software => [['SECRET-encoder'], $length, 0],
			TPrivacyCategory::SerialNumber => [['SECRET-ufid'], $length, 0],
			TPrivacyCategory::UnreadCarrier => [['SECRET-picture'], $length, 0],
			TPrivacyCategory::UnknownBlock => [['SECRET-length', 'SECRET-private'], $length, 0],
		], $this->scrubEach($wave, [TPrivacyCategory::Description, TPrivacyCategory::Author, TPrivacyCategory::Timestamp, TPrivacyCategory::Software, TPrivacyCategory::SerialNumber, TPrivacyCategory::UnreadCarrier, TPrivacyCategory::UnknownBlock], 'id3 '));
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(8, $audio->clearPrivateData());
		self::assertSame($this->id3(4, $this->frame('TBPM', "\x00" . '120'), $length - 10 - 14), $audio->getRiff()->getChunk('id3 ')->getData());

		// An ID3v2.3 tag made safe from synchronization, with an extended header, is
		// written as it reads, its flags saying so; a tag with a footer has no padding and
		// is written as long as what it holds; bytes that are no frame, in the padding or
		// after the tag, are of no known purpose.
		$frames = "\x00\x00\x00\x06" . str_repeat("\0", 6) . $this->frame('TIT2', "\x00SECRET-\xFFtitle") . $this->frame('TBPM', "\x00" . '120');
		$unsynced = $this->id3(3, str_replace("\xFF", "\xFF\x00", $frames), 8, 0xC0);
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('ID3 ', $unsynced)));
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::Description));
		self::assertSame($this->id3(3, $this->frame('TBPM', "\x00" . '120'), strlen($unsynced) - 10 - 14), $audio->getRiff()->getChunk('ID3 ')->getData());
		$footed = $this->id3(4, $this->frame('TIT2', "\x00SECRET-title") . $this->frame('TBPM', "\x00" . '120'), 0, 0x10);
		$footed .= '3DI' . substr($footed, 3, 7);
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $footed . 'SECRET-after')));
		self::assertSame(['ID3 fields of unknown purpose' => '1 part, 12 bytes: not a field this library knows'], $audio->getUnreadData());
		self::assertSame(2, $audio->clearPrivateData(TPrivacyCategory::Description | TPrivacyCategory::UnknownBlock));
		$tag = $this->id3(4, $this->frame('TBPM', "\x00" . '120'), 0, 0x10);
		self::assertSame($tag . '3DI' . substr($tag, 3, 7) . str_repeat("\0", 12), $audio->getRiff()->getChunk('id3 ')->getData());
		$flagged = $this->id3(3, $this->frame('TIT2', "\x00SECRET-title") . $this->frame('TBPM', "\x00" . '120'), 4, 0x10);
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $flagged)));
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::Description));
		self::assertSame($this->id3(3, $this->frame('TBPM', "\x00" . '120'), strlen($flagged) - 10 - 14, 0x10), $audio->getRiff()->getChunk('id3 ')->getData(), 'only an ID3v2.4 tag has a footer');
		$padded = $this->id3(3, $this->frame('TBPM', "\x00" . '120') . "\0\0SECRET-padding", 4);
		self::assertSame(['ID3 fields of unknown purpose' => '1 part, 20 bytes: not a field this library knows'], TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $padded)))->getUnreadData());

		// An extended header is stepped over, and the frames end at the first that is not
		// one: here, a length that is not four bytes of seven.
		$extended = $this->id3(4, "\x00\x00\x00\x06\x01\x00" . $this->frame('TBPM', "\x00" . '120') . 'TIT2' . "\x00\x00\x00\x80\x00\x00SECRET-title", 0, 0x40);
		self::assertSame(['ID3 fields of unknown purpose' => '1 part, 22 bytes: not a field this library knows'], TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $extended)))->getUnreadData());

		// A tag of another version, one that runs past its chunk, a size that is not four
		// bytes of seven, an ID3v1 tag shorter than one, and extended headers too short for
		// their tag or for themselves, do not read.
		$unread = ['metadata chunks that do not read' => '6 chunks, 110 bytes: not the layout their kind is defined to have'];
		$others = [
			substr_replace($this->id3(4, 'SECRET-v5'), "\5", 3, 1), substr($this->id3(4, 'SECRET-cut'), 0, -1), substr_replace($this->id3(4, 'SECRET-big'), "\x80", 9, 1),
			'TAGSECRET-v1', $this->id3(4, "\0\0", 0, 0x40), $this->id3(3, "\0\0\0\x02\0\0" . 'SECRET-short', 0, 0x40),
		];
		self::assertSame($unread, TEXIFAudio::fromString(ContainerFixtures::wave(...array_map(static fn (string $each): string => ContainerFixtures::chunk('id3 ', $each), $others)))->getUnreadData());
	}

	/**
	 * A frame of an ID3v2.2 tag: three characters of id and three bytes of length.
	 * @param string $id The frame id.
	 * @param string $payload What it holds.
	 * @return string The frame.
	 */
	private function frame22(string $id, string $payload): string
	{
		return $id . substr(pack('N', strlen($payload)), 1) . $payload;
	}

	public function testAnId3v22TagIsReadByItsLayout()
	{
		// An ID3v2.2 tag did not read and went whole.  Its frames are read by their
		// three-character ids, each with the category of the frame ID3v2.3 made of it; the
		// tempo is kept and held to its form, an encrypted frame is of no known purpose,
		// and an object is a file of its own.
		$frames = $this->frame22('TT2', "\x00SECRET-title") . $this->frame22('TP1', "\x00SECRET-artist") . $this->frame22('TYE', "\x00SECRET-year")
			. $this->frame22('TSS', "\x00SECRET-encoder") . $this->frame22('UFI', 'SECRET-ufid') . $this->frame22('COM', "\x00eng\x00SECRET-comment")
			. $this->frame22('GEO', 'SECRET-object') . $this->frame22('CRM', 'SECRET-encrypted') . $this->frame22('TBP', "\x00" . '120')
			. $this->frame22('TLE', "\x00SECRET-length");
		$tag = $this->id3(2, $frames, 16);
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $tag));
		self::assertSame([
			'ID3 pictures and files not read' => '1 part, 19 bytes: a picture or a file of its own, whose metadata is not read',
			'ID3 fields of unknown purpose' => '1 part, 22 bytes: not a field this library knows',
			'ID3 fields holding other than they are defined to' => '1 part, 20 bytes: past what the field is defined to hold',
		], TEXIFAudio::fromString($wave)->getUnreadData());
		$length = strlen($tag);
		self::assertSame([
			TPrivacyCategory::Description => [['SECRET-comment', 'SECRET-title'], $length, 0],
			TPrivacyCategory::Author => [['SECRET-artist'], $length, 0],
			TPrivacyCategory::Timestamp => [['SECRET-year'], $length, 0],
			TPrivacyCategory::Software => [['SECRET-encoder'], $length, 0],
			TPrivacyCategory::SerialNumber => [['SECRET-ufid'], $length, 0],
			TPrivacyCategory::UnreadCarrier => [['SECRET-object'], $length, 0],
			TPrivacyCategory::UnknownBlock => [['SECRET-encrypted', 'SECRET-length'], $length, 0],
		], $this->scrubEach($wave, [TPrivacyCategory::Description, TPrivacyCategory::Author, TPrivacyCategory::Timestamp, TPrivacyCategory::Software, TPrivacyCategory::SerialNumber, TPrivacyCategory::UnreadCarrier, TPrivacyCategory::UnknownBlock], 'id3 '));
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(9, $audio->clearPrivateData());
		self::assertSame($this->id3(2, $this->frame22('TBP', "\x00" . '120'), $length - 10 - 10), $audio->getRiff()->getChunk('id3 ')->getData());

		// Made safe from synchronization, it is written as it reads, its flags saying so;
		// one that says it is compressed, which no scheme was given for, does not read.
		$frames = $this->frame22('TT2', "\x00SECRET-\xFFtitle") . $this->frame22('TBP', "\x00" . '120');
		$unsynced = $this->id3(2, str_replace("\xFF", "\xFF\x00", $frames), 4, 0x80);
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('ID3 ', $unsynced)));
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::Description));
		self::assertSame($this->id3(2, $this->frame22('TBP', "\x00" . '120'), strlen($unsynced) - 10 - 10), $audio->getRiff()->getChunk('ID3 ')->getData());
		self::assertSame(
			['metadata chunks that do not read' => '1 chunk, 40 bytes: not the layout their kind is defined to have'],
			TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(2, $frames, 0, 0x40))))->getUnreadData(),
		);
	}

	public function testAFrameOfNumbersIsHeldToItsLayout()
	{
		// The adjustments of volume and equalization, the timing codes and the tables a
		// player seeks by were kept whatever they held: the identification of an `RVA2` or
		// an `EQU2` frame is words, and an `ETCO` frame took text after its events.  Each
		// is read by its layout now; one that is not is of no known purpose, and an
		// adjustment someone named goes with the description.
		$n = static fn (int ...$values): string => pack('n*', ...$values);
		$cases = [
			['RVA2', "track\0\x01" . $n(0x0200) . "\x10\x7F\xFF", 'kept'],
			['RVA2', "\0\x01" . $n(0) . "\x00\x02" . $n(0) . "\x00", 'kept'],
			['RVA2', "SECRET-rva2\0\x01" . $n(0) . "\x00", 'named'],
			['RVA2', "track\0\x01" . $n(0) . "\x00SECRET-type", 'other'],
			['RVA2', "track\0\x01" . $n(0) . "\x00SE", 'other'],
			['RVA2', 'SECRET-unended', 'other'],
			['EQU2', "\x00Album\0" . $n(1000, 0), 'kept'],
			['EQU2', "\x01SECRET-equ2\0" . $n(1000, 0), 'named'],
			['EQU2', "\x02\0" . $n(1000, 0) . 'SECRET-method', 'other'],
			['EQU2', "\x00SECRET-unended", 'other'],
			['EQU2', "\x00\0SECRET-points", 'other'],
			['RVAD', "\x03\x10" . $n(1, 2, 3, 4), 'kept'],
			['RVAD', "\x03\x00SECRET-none", 'other'],
			['RVAD', "\xC0\x10" . $n(1, 2), 'other'],
			['RVAD', "\x03\x08SECRET-fields", 'other'],
			['RVAD', "\x03\x08SEC", 'other'],
			['RVAD', "\x03\x10" . $n(1, 2) . 'S', 'other'],
			['RVAD', '', 'other'],
			['EQUA', "\x10" . $n(0x8000 | 1000, 5), 'kept'],
			['EQUA', "\x00SECRET-bits", 'other'],
			['EQUA', "\x10" . $n(1000, 5) . 'S', 'other'],
			['EQUA', '', 'other'],
			['RVRB', str_repeat("\x01", 12), 'kept'],
			['RVRB', str_repeat("\x02", 12) . 'SECRET-rvrb', 'other'],
			['MLLT', $n(1) . "\0\0\x10\0\0\x1A\x04\x04\x01\x02", 'kept'],
			['MLLT', 'SECRET-ml', 'other'],
			['MLLT', $n(2) . "\0\0\x10\0\0\x1A\x00\x00", 'other'],
			['MLLT', $n(3) . "\0\0\x10\0\0\x1A\x03\x03", 'other'],
			['MLLT', $n(4) . "\0\0\x10\0\0\x1A\x08\x04S", 'other'],
			['SYTC', "\x02\x78" . pack('N', 0) . "\xFF\x01" . pack('N', 1000), 'kept'],
			['SYTC', "\x00SECRET-sytc", 'other'],
			['SYTC', "\x02\x78" . pack('N', 0) . 'S', 'other'],
			['ETCO', "\x02\x01" . pack('N', 0) . "\xE5" . pack('N', 10) . "\xFD" . pack('N', 5000), 'kept'],
			['ETCO', "\x02SECRET-etco_tail", 'other'],
			['ETCO', "\x02\xF0" . pack('N', 0), 'other'],
			['ETCO', "\x01\x80" . pack('N', 0), 'other'],
			['ETCO', "\x00\x01" . pack('N', 0), 'other'],
			['ETCO', "\x02\x01" . pack('N', 0) . 'SE', 'other'],
			['SEEK', pack('N', 100), 'kept'],
			['SEEK', 'SECRET-seek', 'other'],
			['ASPI', pack('NN', 0, 1000) . $n(2) . "\x08\x10\x20", 'kept'],
			['ASPI', pack('NN', 0, 2000) . $n(1) . "\x10\x10\x20", 'kept'],
			['ASPI', 'SECRET', 'other'],
			['ASPI', pack('NN', 0, 3000) . $n(2) . "\x04\x10", 'other'],
			['ASPI', pack('NN', 0, 4000) . $n(2) . "\x08\x10\x20S", 'other'],
			['POSS', "\x02" . pack('N', 1234), 'kept'],
			['POSS', "\x00" . pack('N', 1234), 'other'],
			['POSS', "\x01", 'other'],
			['POSS', "\x02SECRET-poss", 'other'],
			['RBUF', "\x00\x10\x00\x01", 'kept'],
			['RBUF', "\x00\x20\x00\x00" . pack('N', 0), 'kept'],
			['RBUF', "\x00\x10\x00\x01S", 'other'],
			['RBUF', "\x00\x30\x00\x02", 'other'],
			['SEEK', pack('N', 200), 'other', 0x08],
		];
		$frames = array_map(fn (array $case): string => $this->frame($case[0], $case[1], $case[3] ?? 0), $cases);
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(4, implode('', $frames))));
		$held = 0;
		foreach ($cases as $at => $case) {
			$held += $case[2] === 'other' ? strlen($frames[$at]) : 0;
		}
		$other = count(array_filter($cases, static fn (array $case): bool => $case[2] === 'other'));
		self::assertSame(
			['ID3 fields holding other than they are defined to' => "$other parts, $held bytes: past what the field is defined to hold"],
			TEXIFAudio::fromString($wave)->getUnreadData(),
		);
		$left = [];
		foreach ([TPrivacyCategory::Description, TPrivacyCategory::UnknownBlock, TPrivacyCategory::All] as $types) {
			$audio = TEXIFAudio::fromString($wave);
			$audio->clearPrivateData($types);
			$data = $audio->getRiff()->getChunk('id3 ')->getData();
			$left[$types] = array_keys(array_filter($frames, static fn (string $frame): bool => str_contains($data, $frame)));
		}
		$by = static fn (string ...$outcomes): array => array_keys(array_filter($cases, static fn (array $case): bool => in_array($case[2], $outcomes, true)));
		self::assertSame([
			TPrivacyCategory::Description => $by('kept', 'other'),
			TPrivacyCategory::UnknownBlock => $by('kept', 'named'),
			TPrivacyCategory::All => $by('kept'),
		], $left);
	}

	public function testAFrameOfNumbersOfAnyLengthIsReadWithoutAFault()
	{
		// An empty `EQU2` frame was a ValueError in every report and scrub: the zero that
		// ends its identification was looked for past its end.  Every frame of numbers and
		// every kept text frame, at every length from none to one past a frame that holds
		// its layout, in every version, reads, is reported or kept, and a full scrub leaves
		// nothing a second one finds.
		$n = static fn (int ...$values): string => pack('n*', ...$values);
		$whole = [
			'RVA2' => "a\0\x01" . $n(0x0200) . "\x10\x7F\xFF", 'EQU2' => "\x00a\0" . $n(1000, 0), 'RVAD' => "\x03\x10" . $n(1, 2, 3, 4),
			'EQUA' => "\x10" . $n(0x8000 | 1000, 5), 'RVRB' => str_repeat("\x01", 12), 'MLLT' => $n(1) . "\0\0\x10\0\0\x1A\x04\x04\x01\x02",
			'SYTC' => "\x02\x78" . pack('N', 0) . "\xFF\x01" . pack('N', 1000), 'ETCO' => "\x02\x01" . pack('N', 0), 'SEEK' => pack('N', 100),
			'ASPI' => pack('NN', 0, 1000) . $n(2) . "\x08\x10\x20", 'POSS' => "\x02" . pack('N', 1234), 'RBUF' => "\x00\x10\x00\x01" . pack('N', 0),
			'TBPM' => "\x00" . '120', 'TKEY' => "\x00" . 'Ebm', 'TLAN' => "\x00" . 'eng', 'TLEN' => "\x01\xFF\xFE1\x000\x00",
		];
		$short = ['RVAD' => 'RVA', 'EQUA' => 'EQU', 'RVRB' => 'REV', 'MLLT' => 'MLL', 'SYTC' => 'STC', 'ETCO' => 'ETC', 'RBUF' => 'BUF', 'TBPM' => 'TBP', 'TKEY' => 'TKE', 'TLAN' => 'TLA', 'TLEN' => 'TLE'];
		$outcomes = [];
		TestErrors::throwOnWarnings();
		try {
			foreach ([2, 3, 4] as $version) {
				$frames = '';
				foreach ($whole as $id => $payload) {
					for ($length = 0; $length <= strlen($payload) + 1; $length++) {
						$held = substr($payload . "\x01", 0, $length);
						$frames .= match ($version) {
							2 => isset($short[$id]) ? $this->frame22($short[$id], $held) : '',
							3 => $this->frame($id, $held),
							default => $this->frame($id, $held, 0, true),
						};
					}
				}
				$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3($version, $frames, 16))));
				$reported = $audio->getUnreadData();
				$audio->clearPrivateData();
				$again = TEXIFAudio::fromString($audio->toBinary());
				$outcomes[$version] = [isset($reported['ID3 fields holding other than they are defined to']), $again->getUnreadData(), $again->clearPrivateData()];
			}
		} finally {
			TestErrors::restore();
		}
		self::assertSame([2 => [true, [], 0], 3 => [true, [], 0], 4 => [true, [], 0]], $outcomes);
	}

	public function testATextFrameInUtf16IsReadForItsText()
	{
		// A kept text frame in UTF-16 was held to its form as the bytes it is, and a tempo
		// and a key written by an editor that writes UTF-16 went as malformed.  The text is
		// read by its encoding first: with the mark of its order, or big-endian without one.
		$frames = [
			'kept' => $this->frame('TBPM', "\x01\xFF\xFE1\x002\x000\x00\x00\x00") . $this->frame('TKEY', "\x01\xFE\xFF\x00A\x00m") . $this->frame('TLAN', "\x02\x00e\x00n\x00g")
				. $this->frame('TLEN', "\x03" . '1000'),
			'other' => $this->frame('TBPM', "\x011\x002\x00") . $this->frame('TKEY', "\x01\xFF\xFEA\x00m") . $this->frame('TLAN', "\x01\xFF\xFE\xE9\x00")
				. $this->frame('TLEN', "\x04" . '1000') . $this->frame('TBPM', "\x01\xFF\xFE1\x00SECRET"),
		];
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(3, $frames['kept'] . $frames['other'])));
		$audio = TEXIFAudio::fromString($wave);
		$reported = $audio->getUnreadData();
		$audio->clearPrivateData();
		self::assertSame(
			[['ID3 fields holding other than they are defined to' => '5 parts, ' . strlen($frames['other']) . ' bytes: past what the field is defined to hold'], $this->id3(3, $frames['kept'], strlen($frames['other']))],
			[$reported, $audio->getRiff()->getChunk('id3 ')->getData()],
		);
	}

	public function testTheZerosAfterAFrameCutShortDoNotCompleteIt()
	{
		// A tag rebuilt kept its length by padding what it held with zeros, and a frame cut
		// short by the end of the tag was made whole by them: what was bytes of no known
		// purpose was read as a frame the next time, and the first full scrub left its text.
		// The padding goes before what is no frame, in every version, made safe from
		// synchronization or not, and a frame cut inside its header is no frame either.
		$outcomes = [];
		$unsync = static fn (string $bytes): string => (string) preg_replace('/\xFF(?=[\x00\xE0-\xFF]|\z)/', "\xFF\x00", $bytes);
		foreach ([2, 3, 4] as $version) {
			$frame = fn (string $payload): string => match ($version) {
				2 => $this->frame22('TT2', $payload),
				3 => $this->frame('TIT2', $payload),
				default => $this->frame('TIT2', $payload, 0, true),
			};
			foreach (['payload' => -7, 'header' => -(strlen($frame("\x00SECRET-delay")) - 4)] as $where => $cut) {
				foreach ([0, 0x80] as $flags) {
					$frames = $frame("\x00SECRET-\xFF\xF0title") . substr($frame("\x00SECRET-delay"), 0, $cut);
					$tag = $this->id3($version, $flags === 0 ? $frames : $unsync($frames), 0, $flags);
					$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $tag));
					$described = TEXIFAudio::fromString($wave);
					$described->clearPrivateData(TPrivacyCategory::Description);
					$audio = TEXIFAudio::fromString($wave);
					$audio->clearPrivateData();
					$out = $audio->toBinary();
					$outcomes["$version $where $flags"] = [array_keys(TEXIFAudio::fromString($described->toBinary())->getUnreadData()), str_contains($out, 'SECRET'), TEXIFAudio::fromString($out)->clearPrivateData()];
				}
			}
		}
		self::assertSame(array_fill_keys(array_keys($outcomes), [['ID3 fields of unknown purpose'], false, 0]), $outcomes);
	}

	public function testWhatAnExtendedHeaderOrAFooterHoldsPastItsFieldsIsReported()
	{
		// The extended header was stepped over and the footer taken on trust, so what either
		// held past what ID3 defines stayed through every scrub.  They are bytes of no known
		// purpose, and the tag is written without them.
		$tbpm = $this->frame('TBPM', "\x00" . '120');
		$tags = [
			'v2.3 header' => $this->id3(3, "\x00\x00\x00\x0C\x00\x00\x00\x00\x00\x00SECRET" . $tbpm, 0, 0x40),
			'v2.4 header' => $this->id3(4, "\x00\x00\x00\x0C\x01\x00SECRET" . $tbpm, 0, 0x40),
			'v2.4 flag' => $this->id3(4, "\x00\x00\x00\x0C\x01\x01SECRET" . $tbpm, 0, 0x40),
			'v2.4 data' => $this->id3(4, "\x00\x00\x00\x0D\x01\x10\x02SECRET" . $tbpm, 0, 0x40),
			'v2.4 footer' => $this->id3(4, $tbpm, 0, 0x10) . 'SECRET-foo',
		];
		// What ID3 defines there is kept: a checksum, an update, the restrictions.
		$defined = [
			'v2.3 checksum' => $this->id3(3, "\x00\x00\x00\x0A\x80\x00\x00\x00\x00\x00\x12\x34\x56\x78" . $tbpm, 0, 0x40),
			'v2.4 flags' => $this->id3(4, "\x00\x00\x00\x0F\x01\x70\x00\x05\x01\x02\x03\x04\x05\x01\x00" . $tbpm, 0, 0x40),
		];
		$tag = $this->id3(4, $tbpm, 0, 0x10);
		$defined['v2.4 footer'] = $tag . '3DI' . substr($tag, 3, 7);
		$outcomes = [];
		foreach ($tags + $defined as $name => $each) {
			$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $each)));
			$reported = $audio->getUnreadData();
			$audio->clearPrivateData(TPrivacyCategory::UnknownBlock);
			$outcomes[$name] = [$reported['ID3 fields of unknown purpose'] ?? null, str_contains($audio->toBinary(), 'SECRET'), $audio->getUnreadData()];
		}
		self::assertSame([
			'v2.3 header' => ['1 part, 6 bytes: not a field this library knows', false, []],
			'v2.4 header' => ['1 part, 6 bytes: not a field this library knows', false, []],
			'v2.4 flag' => ['1 part, 8 bytes: not a field this library knows', false, []],
			'v2.4 data' => ['1 part, 7 bytes: not a field this library knows', false, []],
			'v2.4 footer' => ['1 part, 10 bytes: not a field this library knows', false, []],
			'v2.3 checksum' => [null, false, []],
			'v2.4 flags' => [null, false, []],
		], $outcomes);
	}

	public function testAFrameOfID3v24IsReadAsItIsStored()
	{
		// A frame of ID3v2.4 may be made safe from synchronization -- by its own flag, or by
		// the tag's, which stands for every frame -- and may state the length of what it
		// holds.  Each was read as it is stored, so the picture of a tag whose flag alone said
		// so was read as bytes it is not, and an Author scrub left its Artist.  Each is read
		// as it was, and a picture cleaned is written back in the form it was stored in.
		$unsync = static fn (string $bytes): string => (string) preg_replace('/\xFF(?=[\x00\xE0-\xFF]|\z)/', "\xFF\x00", $bytes);
		$apic = "\x00image/jpeg\x00\x03\x00" . $this->picture();
		$length = static fn (string $bytes): string => pack('C4', strlen($bytes) >> 21 & 0x7F, strlen($bytes) >> 14 & 0x7F, strlen($bytes) >> 7 & 0x7F, strlen($bytes) & 0x7F);
		$tbpm = "\x00" . '120';
		$tags = [
			'as it is' => $this->id3(4, $this->frame('APIC', $apic, 0, true) . $this->frame('TBPM', $tbpm), 8),
			'by the tag' => $this->id3(4, $this->frame('APIC', $unsync($apic), 0, true) . $this->frame('TBPM', $tbpm), 8, 0x80),
			'by the frame' => $this->id3(4, $this->frame('APIC', $unsync($apic), 0x02, true) . $this->frame('TBPM', $tbpm, 0x02), 8),
			'with its length' => $this->id3(4, $this->frame('APIC', $length($apic) . $unsync($apic), 0x03, true) . $this->frame('TBPM', $length($tbpm) . $tbpm, 0x01), 8),
		];
		$outcomes = [];
		foreach ($tags as $name => $tag) {
			$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $tag)));
			$reported = $audio->getUnreadData();
			$audio->clearPrivateData(TPrivacyCategory::Author);
			$data = $audio->getRiff()->getChunk('id3 ')->getData();
			$again = TEXIFAudio::fromString($audio->toBinary());
			$outcomes[$name] = [$reported, str_contains($data, 'SECRET-artist'), $name !== 'as it is' && preg_match('/\xFF[\xE0-\xFF]/', $data) === 1, $again->getUnreadData(), $again->clearPrivateData(TPrivacyCategory::Author)];
		}
		self::assertSame(array_fill_keys(array_keys($tags), $outcomes['as it is']), $outcomes);
		self::assertSame([false, 0], [$outcomes['as it is'][1], $outcomes['as it is'][4]]);

		// A length that is not that of what the frame holds, a frame compressed, encrypted
		// or grouped, and a flag ID3v2.4 does not define, are not where the layout has them.
		$wrong = $this->frame('TBPM', "\x00\x00\x00\x09" . $tbpm, 0x01) . $this->frame('TBPM', $tbpm, 0x08) . $this->frame('TBPM', $tbpm, 0x04)
			. $this->frame('TBPM', $tbpm, 0x40) . $this->frame('TBPM', $tbpm, 0x80) . $this->frame('TBPM', "\x00\x00", 0x01);
		self::assertSame(
			['ID3 fields holding other than they are defined to' => '6 parts, ' . strlen($wrong) . ' bytes: past what the field is defined to hold'],
			TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(4, $wrong))))->getUnreadData(),
		);
	}

	public function testAnId3v1TagIsReadByItsFields()
	{
		// An ID3v1 tag alone did not read and went whole, and one after an ID3v2 tag was
		// bytes of no known purpose.  Its fields go by category, each blanked where it
		// lies: the text with zeros, and the genre with 255, which is none.  The tag keeps
		// its 128 bytes; in ID3v1.1 the track goes with the comment it ends.
		$v1 = 'TAG' . str_pad('SECRET-title', 30, "\0") . str_pad('SECRET-artist', 30, ' ') . str_pad('SECRET-album', 30, "\0") . '1999'
			. str_pad('SECRET-comment', 28, "\0") . "\0\x07" . "\x11";
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $v1));
		self::assertSame([], TEXIFAudio::fromString($wave)->getUnreadData());
		self::assertSame([
			TPrivacyCategory::Description => [['SECRET-album', 'SECRET-comment', 'SECRET-title'], 128, 0],
			TPrivacyCategory::Author => [['SECRET-artist'], 128, 0],
		], $this->scrubEach($wave, [TPrivacyCategory::Description, TPrivacyCategory::Author], 'id3 '));
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::Timestamp));
		self::assertSame(["\0\0\0\0", "\x07\x11"], [substr($audio->getRiff()->getChunk('id3 ')->getData(), 93, 4), substr($audio->getRiff()->getChunk('id3 ')->getData(), 126)]);
		self::assertSame(5, $audio->clearPrivateData());
		$blank = 'TAG' . str_repeat("\0", 124) . "\xFF";
		self::assertSame($blank, $audio->getRiff()->getChunk('id3 ')->getData());
		self::assertSame(0, TEXIFAudio::fromString($audio->toBinary())->clearPrivateData());

		// After an ID3v2 tag, in the last 128 bytes of the chunk, with what lies between
		// of no known purpose.  A chunk of 128 bytes that is not one does not read.
		$tag = $this->id3(3, $this->frame('TBPM', "\x00" . '120'), 4);
		self::assertNull(TWAVEMetadata::read('zzzz', $v1), 'a type this class does not read');
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $tag . 'SECRET-between' . $v1)));
		self::assertSame(['ID3 fields of unknown purpose' => '1 part, 14 bytes: not a field this library knows'], $audio->getUnreadData());
		self::assertSame(7, $audio->clearPrivateData());
		self::assertSame($tag . str_repeat("\0", 14) . $blank, $audio->getRiff()->getChunk('id3 ')->getData());
		self::assertSame(
			['metadata chunks that do not read' => '1 chunk, 128 bytes: not the layout their kind is defined to have'],
			TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', 'TAB' . substr($v1, 3))))->getUnreadData(),
		);
	}

	/**
	 * A JPEG that places its picture, holds the name of who took it and an application
	 * segment of no known purpose, and ends with bytes after its end.
	 * @return string The JPEG.
	 */
	private function picture(): string
	{
		$exif = new TEXIF();
		$exif->setLatitude(48.5);
		$exif->setLongitude(2.25);
		$exif->setValueByName('Artist', 'SECRET-artist');
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		return "\xFF\xD8" . $segment(0xE1, $exif->toBinary()) . $segment(0xE9, 'SECRET-app')
			. $segment(0xDB, "\0" . str_repeat("\x01", 64)) . $segment(0xC0, pack('CnnC', 8, 1, 1, 1) . "\x01\x11\x00")
			. $segment(0xDA, pack('C', 1) . "\x01\x00\x00\x3F\x00") . "\x00\xFF\xD9" . 'SECRET-trail';
	}

	/**
	 * Finds the picture a frame of the first ID3 chunk holds, by where a JPEG begins.
	 * @param string $wave The WAVE file.
	 * @param string $type The chunk.
	 * @return TImageFile The picture.
	 */
	private function pictureIn(string $wave, string $type = 'id3 '): TImageFile
	{
		$data = (string) TEXIFAudio::fromString($wave)->getRiff()->getChunk($type)?->getData();
		$at = (int) strpos($data, "\xFF\xD8\xFF");
		return TImageFile::fromString(substr($data, $at, (int) strrpos($data, 'SECRET-trail') + 12 - $at));
	}

	public function testAnAttachedPictureIsCleanedAsTheImageItIs()
	{
		// A picture a tag holds was an unread carrier, removed whole or not at all.  It is
		// read as the image it is, cleaned with the same flags, and written back into its
		// frame; what it holds unread is reported under its name.  Its description is
		// text a person gives it, and goes with the descriptions.
		$jpeg = $this->picture();
		$apic = "\x00image/jpeg\x00\x03SECRET-cover\x00" . $jpeg;
		$tag = $this->id3(3, $this->frame('APIC', $apic) . $this->frame('TBPM', "\x00" . '120'), 8);
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $tag));
		self::assertSame([
			'attached picture: data after the end of the image' => '12 bytes and 0 index segments: further images or video, each with metadata of its own',
			'attached picture: application segments of unknown purpose' => '1 segment, 10 bytes: not a carrier this library knows',
		], TEXIFAudio::fromString($wave)->getUnreadData());

		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::Location));
		$out = $audio->toBinary();
		$picture = $this->pictureIn($out);
		self::assertSame([null, 'SECRET-artist'], [$picture->getEXIF()->getLatitude(), $picture->getEXIF()->getValueByName('Artist')]);
		self::assertStringContainsString("\x00image/jpeg\x00\x03SECRET-cover\x00\xFF\xD8", $out, 'the frame keeps what says what the picture is');
		$data = $audio->getRiff()->getChunk('id3 ')->getData();
		$frame = strlen($apic) - strlen($jpeg) + strlen($picture->toBinary());
		self::assertSame([$frame, strlen($tag)], [unpack('N', $data, 14)[1], strlen($data)], 'the frame states its new length, and the tag keeps its own');

		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::Description));
		self::assertStringContainsString("\x00image/jpeg\x00\x03\x00" . $jpeg, $audio->toBinary(), 'a description goes, and the picture is not written again');

		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(2, $audio->clearPrivateData(TPrivacyCategory::UnknownBlock | TPrivacyCategory::TrailingData));
		self::assertSame([], $audio->getUnreadData());
		$audio->clearPrivateData();
		$out = $audio->toBinary();
		self::assertSame([false, true, []], [str_contains($out, 'SECRET'), str_contains($out, "\x00image/jpeg\x00\x03\x00\xFF\xD8"), TEXIFAudio::fromString($out)->getUnreadData()]);
		self::assertSame(0, TEXIFAudio::fromString($out)->clearPrivateData());

		// An ID3v2.2 picture names its format in three characters, and an ID3v2.4 one may
		// describe it in UTF-16, ended by two zero bytes at an even place.
		$pic = "\x00JPG\x00SECRET-pic\x00" . $jpeg;
		$wide = "\x01image/jpeg\x00\x03" . "\xFF\xFEA\x00\x00B" . "\x00\x00" . $jpeg;
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(2, $this->frame22('PIC', $pic))), ContainerFixtures::chunk('ID3 ', $this->id3(4, $this->frame('APIC', $wide, 0, true))));
		self::assertSame([
			'attached picture: data after the end of the image' => '12 bytes and 0 index segments: further images or video, each with metadata of its own; 12 bytes and 0 index segments: further images or video, each with metadata of its own',
			'attached picture: application segments of unknown purpose' => '1 segment, 10 bytes: not a carrier this library knows; 1 segment, 10 bytes: not a carrier this library knows',
		], TEXIFAudio::fromString($wave)->getUnreadData());
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(4, $audio->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Description));
		$out = $audio->toBinary();
		self::assertSame([null, null], [$this->pictureIn($out)->getEXIF()->getLatitude(), $this->pictureIn($out, 'ID3 ')->getEXIF()->getLatitude()]);
		self::assertSame([true, true], [str_contains($out, "\x00JPG\x00\x00\xFF\xD8"), str_contains($out, "\x01image/jpeg\x00\x03\x00\x00\xFF\xD8")]);

		// A name is removed from the pictures that hold it, and the others are left as they are.
		$plain = substr($jpeg, 0, -12);
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(3, $this->frame('APIC', "\x00\x00\x03\x00" . $jpeg) . $this->frame('APIC', "\x00JPG\x00\x03\x00" . $plain)))));
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::TrailingData));
		self::assertSame([false, true], [str_contains($audio->toBinary(), 'SECRET-trail'), str_contains($audio->toBinary(), "\x00JPG\x00\x03\x00" . $plain)]);

		// A picture that is no image the library reads, one that links to a picture
		// elsewhere, one stored compressed or the like, and one of a picture type that is
		// none, stay unread carriers, and go whole.
		$frames = $this->frame('APIC', "\x00image/jpeg\x00\x03\x00SECRET-notjpeg") . $this->frame('APIC', "\x00-->\x00\x03\x00SECRET-link")
			. $this->frame('APIC', "\x00image/jpeg\x00\x03\x00" . $jpeg, 0x01) . $this->frame('APIC', "\x00image/jpeg\x00\x15\x00" . $jpeg)
			. $this->frame('APIC', "\x09image/jpeg\x00\x03\x00" . $jpeg) . $this->frame('APIC', "\x01image/jpeg\x00\x03SECRET-noend\x00" . 'x');
		$audio = TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(3, $frames))));
		self::assertSame(['ID3 pictures and files not read'], array_keys($audio->getUnreadData()));
		self::assertSame(1, $audio->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame([], $audio->getUnreadData());
	}

	public function testThePicturesOfATagAreOpenedWithinTheirCeilings()
	{
		// The first of the pictures of a tag are opened, and the rest are unread carriers;
		// a picture is held beside the file and the pictures before it, and is not opened
		// where those together pass the file ceiling.
		$jpeg = $this->picture();
		$frame = $this->frame('APIC', "\x00image/jpeg\x00\x03\x00" . $jpeg);
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(3, str_repeat($frame, TImageFile::MaxFurtherCopies + 1))));
		$unread = TEXIFAudio::fromString($wave)->getUnreadData();
		self::assertSame(['1 part, ' . strlen($frame) . ' bytes: a picture or a file of its own, whose metadata is not read', TImageFile::MaxFurtherCopies], [$unread['ID3 pictures and files not read'], substr_count($unread['attached picture: data after the end of the image'], ';') + 1]);
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(3, $frame . $frame)));
		try {
			TImageFile::setMaxFileSize(strlen($wave) + strlen($jpeg) + 10);
			self::assertSame('1 part, ' . strlen($frame) . ' bytes: a picture or a file of its own, whose metadata is not read', TEXIFAudio::fromString($wave)->getUnreadData()['ID3 pictures and files not read']);
			TImageFile::setMaxFileSize(strlen($wave) + strlen($jpeg) - 1);
			self::assertSame('2 parts, ' . 2 * strlen($frame) . ' bytes: a picture or a file of its own, whose metadata is not read', TEXIFAudio::fromString($wave)->getUnreadData()['ID3 pictures and files not read']);
		} finally {
			TImageFile::setMaxFileSize(null);
		}

		// A tag of more frames than the part allowance does not read, and goes whole.
		$tag = $this->id3(3, str_repeat($this->frame('TIT2', "\x00a"), 6));
		try {
			TImageFile::setMaxParts(5);
			self::assertSame(['metadata chunks that do not read'], array_keys(TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $tag)))->getUnreadData()));
			TImageFile::setMaxParts(6);
			self::assertSame([], TEXIFAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $tag)))->getUnreadData());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testThePicturesOfATagAreOpenedOneAtATime()
	{
		// The pictures of a tag were opened together, each within a part allowance of its
		// own, and held at once: sixteen pictures of many boxes were a fatal memory error.
		// Each is opened, judged and let go before the next, in a report and in a scrub.
		$frame = $this->frame('APIC', "\x00image/jpeg\x00\x03\x00" . $this->picture());
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(3, str_repeat($frame, 4))));
		TPictureCountingMetadata::$open = [];
		TPictureCountingMetadata::$most = 0;
		$audio = TPictureCountingAudio::fromString($wave);
		$reported = count($audio->getUnreadData());
		$audio->clearPrivateData();
		self::assertSame([2, 0, false], [$reported, TPictureCountingMetadata::$most, str_contains($audio->toBinary(), 'SECRET')]);
	}

	public function testAPictureOrATagThatCannotBeWrittenBackIsRefused()
	{
		// A picture a scrub leaves longer than its frame, or a tag longer than its header,
		// can say is not written: the scrub throws, and the file is as it was.
		$jpeg = $this->picture();
		$wave = ContainerFixtures::wave(ContainerFixtures::chunk('id3 ', $this->id3(3, $this->frame('APIC', "\x00image/jpeg\x00\x03SECRET-cover\x00" . $jpeg) . $this->frame('TIT2', "\x00SECRET-title"))));
		foreach ([TShortFrameAudio::class => TPrivacyCategory::Location, TShortTagAudio::class => TPrivacyCategory::Description] as $class => $flag) {
			$audio = $class::fromString($wave);
			try {
				$audio->clearPrivateData($flag);
				self::fail("$class: the scrub is refused");
			} catch (TIOException $e) {
				self::assertSame($wave, $audio->toBinary(), "$class: nothing is changed");
			}
		}
	}

	public function testTheLabelsOfCuePointsAreCleanedByCategory()
	{
		// The labels, notes and labelled text of the cue points are what someone wrote
		// about the sound, and go with the descriptions; a file kept beside a cue point is
		// an unread carrier, and a chunk of no other id is known.  Every list is gone through.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$list = 'adtl' . $chunk('labl', pack('V', 1) . "SECRET-label\0") . $chunk('note', pack('V', 1) . "SECRET-note\0")
			. $chunk('ltxt', pack('V2', 1, 100) . 'rgn ' . pack('v4', 0, 0, 0, 0) . "SECRET-text\0") . $chunk('file', pack('V', 1) . 'WAVESECRET-file')
			. $chunk('zzzz', 'SECRET-zz') . 'loose..';
		$wave = ContainerFixtures::wave($chunk('LIST', $list), $chunk('LIST', 'adtl' . $chunk('labl', pack('V', 2) . "SECRET-second\0") . $chunk('yyyy', 'SECRET-y.')));
		self::assertSame([
			'adtl bytes that are no chunk' => '7 bytes after the last chunk of a list',
			'adtl files not read' => '1 chunk, 19 bytes: a file kept beside a cue point, whose metadata is not read',
			'adtl chunks of unknown purpose' => '2 chunks, 18 bytes: not a chunk this library knows',
		], TEXIFAudio::fromString($wave)->getUnreadData());
		self::assertSame([
			TPrivacyCategory::Description => [['SECRET-label', 'SECRET-note', 'SECRET-second', 'SECRET-text'], 0, 0],
			TPrivacyCategory::UnreadCarrier => [['SECRET-file'], 0, 0],
			TPrivacyCategory::UnknownBlock => [['SECRET-y', 'SECRET-zz'], 0, 0],
		], $this->scrubEach($wave, [TPrivacyCategory::Description, TPrivacyCategory::UnreadCarrier, TPrivacyCategory::UnknownBlock], 'adtl'));
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame(7, $audio->clearPrivateData());
		self::assertSame(ContainerFixtures::wave(), $audio->toBinary(), 'the lists go with their last chunk');
	}

	public function testManyLabelListsAreCutInOnePass()
	{
		// Each list a scrub emptied was taken out of the file by a pass over every chunk of
		// it: 289 KB of lists took six seconds.  The lists a scrub empties leave the file in
		// one pass.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$lists = '';
		for ($i = 0; $i < 200; $i++) {
			$lists .= $chunk('LIST', 'adtl' . $chunk('labl', pack('V', $i) . "SECRET-label\0"));
		}
		$audio = TChunkCountingAudio::fromString(ContainerFixtures::wave($lists));
		TChunkCountingRiff::$set = 0;
		$removed = $audio->clearPrivateData(TPrivacyCategory::Description);
		self::assertSame([200, 1, ContainerFixtures::wave()], [$removed, TChunkCountingRiff::$set, $audio->toBinary()]);
	}

	public function testThePacketIsParsedOnceUntilItChanges()
	{
		// The packet was parsed again by every call that asked for it: twice to report what
		// the file holds and three times for a report and a scrub.  It is parsed once for
		// the text the file was read with and once for the text a scrub wrote; an iXML
		// document is opened once as well, and kept as it is cleaned.
		$xmp = new \Prado\IO\Image\Meta\TXMP();
		$xmp->setProperty(\Prado\IO\Image\Meta\TXMP::NS_DC, 'creator', 'SECRET-creator');
		$ixml = ContainerFixtures::chunk('iXML', '<BWFXML><PROJECT>SECRET-project</PROJECT><NOTE>SECRET-note</NOTE></BWFXML>');
		$audio = TParseCountingAudio::fromString(ContainerFixtures::wave(ContainerFixtures::chunk('_PMX', $xmp->toPacketText()), $ixml));
		TParseCountingXmp::$parsed = 0;
		self::assertSame([], $audio->getUnreadData());
		self::assertSame(3, $audio->clearPrivateData(TPrivacyCategory::Author | TPrivacyCategory::Description));
		self::assertSame([], $audio->getUnreadData());
		self::assertTrue($audio->hasXMP());
		self::assertNotSame($audio->getXMP(), $audio->getXMP(), 'each call is given a copy of its own');
		self::assertSame(3, TParseCountingXmp::$parsed);
		self::assertStringNotContainsString('SECRET', $audio->toBinary());
		TParseCountingXmp::$parsed = 0;

		// A packet set is read again from the text it was written as, once, and the same
		// text set again is not; other text is read anew, and a packet removed is none.
		$audio->setXMP($xmp);
		self::assertNotSame($xmp, $audio->getXMP());
		$audio->setXmpText($xmp->toPacketText());
		self::assertSame('SECRET-creator', $audio->getXMP()->getProperty(\Prado\IO\Image\Meta\TXMP::NS_DC, 'creator'));
		self::assertSame(1, TParseCountingXmp::$parsed);
		$audio->setXmpText($xmp->toPacketText(false));
		self::assertSame('SECRET-creator', $audio->getXMP()->getProperty(\Prado\IO\Image\Meta\TXMP::NS_DC, 'creator'));
		self::assertSame(2, TParseCountingXmp::$parsed);
		$audio->setXMP(null);
		self::assertNull($audio->getXMP());
		self::assertFalse($audio->hasXMP());
		self::assertSame(2, TParseCountingXmp::$parsed);
	}

	public function testAListOfTagsIsHeldToItsTags()
	{
		// A kept version that holds more than its four digits is cut to them; bytes after the
		// last tag of a list are no tag; and a list a scrub empties leaves the file.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$list = 'exif' . $chunk('ever', '0230SECRET-tail') . $chunk('ecor', "SECRET-maker\0") . 'SECRET';
		$wave = ContainerFixtures::wave($chunk('LIST', $list), $chunk('LIST', 'INFO' . $chunk('IART', "SECRET-artist\0")));
		$audio = TEXIFAudio::fromString($wave);
		self::assertSame([
			'exif tags holding other than they are defined to' => '1 tag, 11 bytes: past what the tag is defined to hold',
			'exif bytes that are no tag' => '6 bytes after the last tag of the list',
		], $audio->getUnreadData());
		self::assertSame(2, $audio->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame('0230', $audio->getVersion());
		self::assertSame([], $audio->getUnreadData());
		self::assertSame(2, $audio->clearPrivateData(TPrivacyCategory::CameraModel | TPrivacyCategory::Author));
		self::assertSame(ContainerFixtures::wave($chunk('LIST', 'exif' . $chunk('ever', '0230'))), $audio->toBinary());
		self::assertSame(['0230'], array_values($audio->getAttributes()));

		// Counted in the plural where there are more.
		$info = $chunk('LIST', 'INFO' . $chunk('ZZZ1', 'a') . $chunk('ZZZ2', 'b') . $chunk('IDPI', 'x') . $chunk('IPLT', 'y'));
		self::assertSame([
			'INFO tags of unknown purpose' => '2 tags, 2 bytes: not a tag this library knows',
			'INFO tags holding other than they are defined to' => '2 tags, 2 bytes: past what the tag is defined to hold',
		], TEXIFAudio::fromString(ContainerFixtures::wave($info))->getUnreadData());
	}

	public function testAWaveListIsGoneThroughWhereItsChunksHaveNoPadByte(): void
	{
		// The walk of a wave list stepped over a pad byte the list did not have, read every
		// header after it from its second byte, and a scrub cut the rest of the sound off.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$none = static fn (string $id, string $payload): string => $id . pack('V', strlen($payload)) . $payload;
		$wave = static function (string ...$parts) use ($chunk): string {
			$body = 'WAVE' . $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8)) . $chunk('LIST', 'wavl' . implode('', $parts));
			return 'RIFF' . pack('V', strlen($body)) . $body;
		};
		$before = $chunk('slnt', pack('V', 5)) . $none('data', 'abc') . $chunk('data', str_repeat('SOUND', 40));
		$after = $chunk('data', str_repeat('SOUND', 2));
		$bytes = $wave($before, $none('note', 'SECRET!'), $after);
		$audio = TEXIFAudio::fromString($bytes);
		self::assertSame(
			[$bytes, ['wave list parts of unknown purpose' => '1 chunk, 7 bytes: not the sound or a run of silence'], 1, $wave($chunk('slnt', pack('V', 5)), $chunk('data', 'abc'), $chunk('data', str_repeat('SOUND', 40)), $after)],
			[$audio->toBinary(), $audio->getUnreadData(), $audio->clearPrivateData(TPrivacyCategory::UnknownBlock), $audio->toBinary()],
		);
		// Of a list that was cut off the end is no sign of where a chunk ends: the byte is a pad.
		$parts = $none('data', 'abc') . $none('note', '') . $none('note', 'SECR');
		$ends = static fn (int $more): array => TEXIFAudio::fromString('RIFF' . pack('V', 1000) . 'WAVE' . $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8)) . 'LIST' . pack('V', 4 + strlen($parts) + $more) . 'wavl' . $parts)->getUnreadData();
		$gone = static fn (string $what): array => ['wave list parts of unknown purpose' => $what . ' bytes: not the sound or a run of silence'];
		self::assertSame([$gone('2 chunks, 4'), $gone('1 chunk, 12')], [$ends(0), $ends(9)]);
		// What a cut leaves after such a chunk need not show that it had no pad byte: here
		// sound that the list ends inside, which the next scrub took for no sound at all.
		$cut = 'data' . pack('V', 40) . str_repeat('S', 39);
		$audio = TEXIFAudio::fromString($wave($none('data', 'abc'), $chunk('note', 'SECRET!'), $cut));
		$removed = $audio->clearPrivateData();
		$again = TEXIFAudio::fromString($audio->toBinary());
		self::assertSame([1, $wave($chunk('data', 'abc'), $cut), [], 0], [$removed, $audio->toBinary(), $again->getUnreadData(), $again->clearPrivateData()]);
	}

	public function testTheChunkAfterASoundWithNoPadByteIsRead(): void
	{
		// `bext` at once after an odd `data`: one byte on, its header states gigabytes.
		$none = static fn (string $id, string $payload): string => $id . pack('V', strlen($payload)) . $payload;
		$body = 'WAVE' . $none('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8)) . $none('data', str_repeat("\x80", 27)) . $none('bext', str_pad('SECRET-description', 602, "\0"));
		$bytes = 'RIFF' . pack('V', strlen($body)) . $body;
		$audio = TEXIFAudio::fromString($bytes);
		$same = $audio->toBinary() === $bytes;
		$removed = $audio->clearPrivateData(TPrivacyCategory::Description);
		$out = $audio->toBinary();
		// Opening with a zero now, it would be read from its second byte: the sound is given its pad.
		self::assertSame([true, 1, false, strlen($bytes) + 1, str_repeat("\x80", 27)], [$same, $removed, str_contains($out, 'SECRET'), strlen($out), TEXIFAudio::fromString($out)->getRiff()->getChunk('data')->getData()]);
	}
}

class TParseCountingXmp extends \Prado\IO\Image\Meta\TXMP
{
	public static int $parsed = 0;

	public static function readDocument(string $xml, ?int $held = null): ?array
	{
		self::$parsed++;
		return parent::readDocument($xml, $held);
	}
}

class TParseCountingMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	public const XmpClass = TParseCountingXmp::class;
}

class TShortFrameMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	public const MaxFrameSizes = [2 => 64, 3 => 64, 4 => 64];
}

class TShortFrameAudio extends TEXIFAudio
{
	public const MetadataClass = TShortFrameMetadata::class;
}

class TShortTagMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	public const MaxTagSize = 64;
}

class TShortTagAudio extends TEXIFAudio
{
	public const MetadataClass = TShortTagMetadata::class;
}

class TParseCountingAudio extends TEXIFAudio
{
	public const XmpClass = TParseCountingXmp::class;

	public const MetadataClass = TParseCountingMetadata::class;
}

class TWaveNoSimpleXmlXmp extends \Prado\IO\Image\Meta\TXMP
{
	protected static function hasSimpleXml(): bool
	{
		return false;
	}
}

class TWaveNoSimpleXmlMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	public const XmpClass = TWaveNoSimpleXmlXmp::class;
}

class TWaveNoSimpleXmlAudio extends TEXIFAudio
{
	public const MetadataClass = TWaveNoSimpleXmlMetadata::class;
}

class TNamespaceCountingElement extends \DOMElement
{
	public function removeAttributeNS(?string $namespace, string $localName): void
	{
		TNamespaceCountingXmp::$calls['removeAttributeNS']++;
		parent::removeAttributeNS($namespace, $localName);
	}
}

class TNamespaceCountingXmp extends \Prado\IO\Image\Meta\TXMP
{
	public static bool $simpleXml = true;
	public static array $calls = [];
	public static int $tags = 0;

	protected static function hasSimpleXml(): bool
	{
		return self::$simpleXml && parent::hasSimpleXml();
	}

	public static function readDocument(string $xml, ?int $held = null): ?array
	{
		$read = parent::readDocument($xml, $held);
		if ($read !== null) {
			$read[0]->registerNodeClass(\DOMElement::class, TNamespaceCountingElement::class);
		}
		return $read;
	}

	public static function readNamespaceUse(\DOMElement $root): array
	{
		self::$calls['readNamespaceUse']++;
		return parent::readNamespaceUse($root);
	}

	public static function writeWithoutDeclarations(\DOMDocument $document, array $declarations): ?string
	{
		self::$calls['writeWithoutDeclarations']++;
		return parent::writeWithoutDeclarations($document, $declarations);
	}

	protected static function readStartTags(string $xml): \Generator
	{
		foreach (parent::readStartTags($xml) as $tag) {
			self::$tags++;
			yield $tag;
		}
	}
}

class TNamespaceCountingMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	public const XmpClass = TNamespaceCountingXmp::class;
}

class TNamespaceCountingAudio extends TEXIFAudio
{
	public const MetadataClass = TNamespaceCountingMetadata::class;
}

class TUnwritableXmlXmp extends \Prado\IO\Image\Meta\TXMP
{
	protected static function isReadable(string $xml): bool
	{
		return false;
	}
}

class TUnwritableXmlMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	public const XmpClass = TUnwritableXmlXmp::class;
}

class TUnwritableXmlAudio extends TEXIFAudio
{
	public const MetadataClass = TUnwritableXmlMetadata::class;
}

class TChunkCountingRiff extends TRIFF
{
	public static int $set = 0;

	public function setChunks(array $value): void
	{
		self::$set++;
		parent::setChunks($value);
	}
}

class TChunkCountingAudio extends TEXIFAudio
{
	public const RiffClass = TChunkCountingRiff::class;
}

class TPictureCountingMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	/** @var WeakReference[] The pictures opened. */
	public static array $open = [];

	/** @var int The most pictures still held when another was opened. */
	public static int $most = 0;

	protected function openPicture(string $bytes, int $beside): ?TImageFile
	{
		gc_collect_cycles();
		self::$most = max(self::$most, count(array_filter(self::$open, static fn (WeakReference $picture): bool => $picture->get() !== null)));
		$picture = parent::openPicture($bytes, $beside);
		if ($picture !== null) {
			self::$open[] = WeakReference::create($picture);
		}
		return $picture;
	}
}

class TDocumentCountingMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	/** @var WeakReference[] The documents and tags read. */
	public static array $open = [];

	/** @var int The most of them held at once. */
	public static int $most = 0;

	public static function read(string $type, string $data, ?int $held = null, bool $bigEndian = false): ?static
	{
		gc_collect_cycles();
		$metadata = parent::read($type, $data, $held, $bigEndian);
		if ($metadata !== null) {
			self::$open[] = WeakReference::create($metadata);
		}
		self::$most = max(self::$most, count(array_filter(self::$open, static fn (WeakReference $read): bool => $read->get() !== null)));
		return $metadata;
	}
}

class TDocumentCountingAudio extends TEXIFAudio
{
	public const MetadataClass = TDocumentCountingMetadata::class;
}

class TPictureCountingAudio extends TEXIFAudio
{
	public const MetadataClass = TPictureCountingMetadata::class;
}

class TPartsCountingMetadata extends \Prado\IO\Image\Meta\TWAVEMetadata
{
	/** @var int How many times a chunk was gone through for its parts. */
	public static int $walks = 0;

	protected function findParts(): array
	{
		self::$walks++;
		return parent::findParts();
	}
}

class TPartsCountingAudio extends TEXIFAudio
{
	public const MetadataClass = TPartsCountingMetadata::class;
}
