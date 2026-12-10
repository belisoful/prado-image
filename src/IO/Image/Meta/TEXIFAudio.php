<?php

/**
 * TEXIFAudio class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta;

use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\IPrivacyScrubbable;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TRIFF;
use Prado\IO\Image\TRIFFList;
use Prado\IO\Image\TRIFFTags;
use Prado\IO\Image\TStreamIOTrait;
use Prado\IO\TStream;
use Prado\TComponent;
use Psr\Http\Message\StreamInterface;

/**
 * TEXIFAudio class.
 *
 * An Exif audio file: the WAVE form audio file of the Exif standard, whose
 * Exif-specific attributes live in a `LIST` chunk of the dedicated `exif` list type so
 * the file stays a plain WAVE for any other reader.  The camera that records a voice
 * memo beside a photograph writes this, and {@see getRelatedImage() erel} carries the
 * name of the image it belongs to — the audio half of the
 * {@see TEXIF::getValueByName() RelatedSoundFile} link.
 *
 * The attribute chunks are the spec's seven: the mandatory {@see getVersion() ever}
 * version, {@see getRelatedImage() erel}, the {@see getRecordingTime() etim} start of
 * recording, {@see getManufacturer() ecor}, {@see getModel() emdl}, the
 * {@see getMakerNote() emnt} maker block, and the {@see getUserComment() eucm} user
 * comment with its eight-byte character-code prefix.  Editing one changes that chunk of
 * the `exif` list and nothing else: the other attributes, the file's other lists and the
 * `fmt ` and `data` chunks — the audio itself — are carried through untouched, so a file
 * that was only read is written back as the bytes it was read from.
 *
 * ```php
 * $audio = TEXIFAudio::fromFile('SND00001.WAV');
 * $audio->getRelatedImage();                       // 'DSC00001.JPG'
 * $audio->getDurationSeconds();                    // 4.5
 * $audio->setUserComment('Voice memo at the summit');
 * $audio->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Author);
 * $audio->save('SND00001.WAV');
 * ```
 *
 * A WAVE file is scrubbed like any container ({@see clearPrivateData()}): the fields of the
 * `exif` list and the tags of the `LIST INFO` list by category, as an AVI's are
 * ({@see TRIFFTags}), and the XMP packet of the `_PMX` chunk Adobe's XMP specification gives
 * RIFF files ({@see getXMP()}).  The sound and what says how it is played -- `fmt `, `data`,
 * `fact`, the cue points and the sampler and instrument chunks -- stay, each held to the
 * length its format gives it.  The broadcast extension (`bext`), the `iXML`, `axml`, `cart`
 * and ID3 chunks are read by their published layouts ({@see TWAVEMetadata}) and cleaned by
 * category where they lie, every copy of each, and so are the labels and notes of an
 * `adtl` list; a picture an ID3 tag holds is cleaned as the image it is, with the same
 * flags, and written back into its frame.  What this class does not read is reported ({@see getUnreadData()}) and
 * removed whole only when its own flag is asked for: one of those chunks that does not read
 * as its layout, and what one holds of no known purpose; a second `INFO` list, `exif` list
 * or packet; chunks and lists of no known purpose; padding that holds data; and what
 * follows the container.  A WAVE file has no place for a TIFF Exif block, an IPTC record set
 * or an ICC profile: their setters refuse one rather than accept what they would drop.  A
 * WAVE file is sound and no picture, so {@see \Prado\IO\Image\TImageFile} does not open one.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TEXIFAudio extends TComponent implements IPrivacyScrubbable
{
	use TStreamIOTrait;

	/**
	 * @var class-string<TImageChunk> The class created for chunks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ChunkClass = TImageChunk::class;

	/**
	 * @var class-string<TRIFF> The class created for RIFF containers.
	 *   A subclass names its own here to have that created instead.
	 */
	public const RiffClass = TRIFF::class;

	/**
	 * @var class-string<TRIFFList> The class created for the Exif attribute list.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ListClass = TRIFFList::class;

	/**
	 * @var class-string<TXMP> The class created for the XMP packet.
	 *   A subclass names its own here to have that created instead.
	 */
	public const XmpClass = TXMP::class;

	/**
	 * @var class-string<TRIFFTags> The class that says what a scrub makes of the tags of the
	 *   `INFO` and `exif` lists.  A subclass names its own here to have that used instead.
	 */
	public const TagsClass = TRIFFTags::class;

	/**
	 * @var class-string<TWAVEMetadata> The class that reads the chunks of {@see CarrierChunks}
	 *   and the labels of an `adtl` list.  A subclass names its own here to have that used instead.
	 */
	public const MetadataClass = TWAVEMetadata::class;

	/** The chunks that are the sound and say how it is played: kept by a scrub, each held to its length. */
	public const AudioChunks = ['fmt ', TRIFFChunkType::WaveData, 'fact', 'cue ', 'smpl', 'inst'];

	/** The chunks that are padding, which holds nothing where it is zeros. */
	public const PaddingChunks = [TRIFFChunkType::Junk, 'junk', 'PAD ', 'pad ', 'FLLR'];

	/**
	 * @var string[] The chunks and lists that carry metadata in a form of their own: the
	 *   broadcast extension, the iXML and aXML documents, the cart chunk, ID3 tags, and the
	 *   labels and notes of an `adtl` list.  Each is read by its layout ({@see MetadataClass})
	 *   and cleaned by category; one that does not read as its layout is an unread carrier,
	 *   which a scrub of {@see TPrivacyCategory::UnreadCarrier} removes.
	 */
	public const CarrierChunks = ['bext', 'iXML', 'axml', 'cart', 'id3 ', 'ID3 ', TRIFFChunkType::RiffList . ':adtl'];

	/** @var string[] The chunks read as carriers, the first of each: the `INFO` list, the `exif` list and the XMP packet. */
	public const ReadOnceChunks = [TRIFFChunkType::RiffList . ':' . TRIFFChunkType::InfoList, TRIFFChunkType::RiffList . ':' . self::ExifListType, TRIFFChunkType::XmpRiff];

	/** The RIFF form type of a WAVE audio file. */
	public const FormType = 'WAVE';

	/** The list type of the Exif attribute list. */
	public const ExifListType = 'exif';

	/** The version chunk (four ASCII digits, no NUL); mandatory. */
	public const VersionChunk = 'ever';

	/** The related image file chunk (NUL-terminated ASCII). */
	public const RelatedImageChunk = 'erel';

	/** The recording-time chunk (NUL-terminated `hh:mm:ss.sub` ASCII). */
	public const TimeChunk = 'etim';

	/** The manufacturer chunk (NUL-terminated ASCII). */
	public const ManufacturerChunk = 'ecor';

	/** The model chunk (NUL-terminated ASCII). */
	public const ModelChunk = 'emdl';

	/** The maker-note chunk (opaque bytes). */
	public const MakerNoteChunk = 'emnt';

	/** The user-comment chunk (eight-byte character code then the comment). */
	public const UserCommentChunk = 'eucm';

	/** @var TRIFF The underlying RIFF container. */
	private TRIFF $_riff;

	/** @var array<string, string> The Exif list sub-chunks, keyed by id, in order: the first of each id. */
	private array $_attributes = [];

	/** @var ?int The length of the file this was read from; null for one built here. */
	private ?int $_held = null;

	/**
	 * @var array{0: ?string, 1: ?TXMP} The XMP packet last read ({@see readXmp()}): what
	 *   tells its text apart -- the length and a digest, not the text, which would hold
	 *   the packet once more -- and what it read as, null for text that is no packet.
	 */
	private array $_packet = [null, null];

	/**
	 * @var \WeakMap<TImageChunk, array{0: string, 1: ?TWAVEMetadata}> Each chunk of
	 *   {@see CarrierChunks} read, with the bytes it was read from and what they read as.
	 */
	private \WeakMap $_carriers;

	/**
	 * Constructs an Exif audio over a RIFF container (an empty WAVE by default).
	 * @param ?TRIFF $riff The container, or null to start a new WAVE.
	 */
	final public function __construct(?TRIFF $riff = null)
	{
		if ($riff === null) {
			$riff = new (static::RiffClass)();
			$riff->setFormType(self::FormType);
		}
		$this->_riff = $riff;
		$this->_carriers = new \WeakMap();
		$this->readAttributes();
		parent::__construct();
	}

	/**
	 * Indicates whether bytes are a WAVE audio file.
	 * @param string $bytes The candidate bytes.
	 * @return bool Whether the RIFF form type is WAVE.
	 */
	public static function isWave(string $bytes): bool
	{
		return strlen($bytes) >= 12 && strncmp($bytes, 'RIFF', 4) === 0 && substr($bytes, 8, 4) === self::FormType;
	}

	/**
	 * Indicates whether bytes are a WAVE file carrying the Exif attribute list.  Bytes that
	 * would be refused as a file -- no RIFF container, or one of more parts than may be
	 * read -- are not one.
	 * @param string $bytes The candidate bytes.
	 * @return bool Whether an Exif audio file.
	 */
	public static function isExifAudio(string $bytes): bool
	{
		if (!self::isWave($bytes)) {
			return false;
		}
		try {
			return static::fromString($bytes)->getHasExifList();
		} catch (TIOException $e) {
			return false;
		}
	}

	/**
	 * Parses an Exif audio file from bytes.
	 * @param string $bytes The WAVE bytes.
	 * @throws TIOException When the bytes are not a WAVE RIFF container.
	 * @return static The parsed audio.
	 */
	public static function fromString(string $bytes): static
	{
		$riff = static::RiffClass::fromString($bytes);
		if ($riff->getFormType() !== self::FormType) {
			// The four bytes are the file's, and may be anything: shown as text only where they are.
			throw new TIOException('exifaudio_not_wave', preg_replace('/[^\x20-\x7E]/', '?', $riff->getFormType()));
		}
		$audio = new static($riff);
		$audio->_held = strlen($bytes);
		return $audio;
	}

	/**
	 * Parses an Exif audio file from a PSR-7 stream or stream resource.  A seekable stream
	 * is read from its start, wherever it stands, as every other reader of a file does.
	 * @param mixed $stream The {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @throws TIOException When the bytes are not a WAVE RIFF container.
	 * @return static The parsed audio.
	 */
	public static function fromStream(mixed $stream): static
	{
		if (static::isStreamResource($stream)) {
			$stream = TStream::fromResource($stream, false);
		}
		$bytes = static::guardStream(static function () use ($stream): string {
			if ($stream instanceof StreamInterface && $stream->isSeekable()) {
				$stream->seek(0);
			}
			return static::fileBytes($stream);
		});
		return static::fromString($bytes);
	}

	/**
	 * Parses an Exif audio file from disk.
	 * @param string $path The file path.
	 * @throws TIOException When the file cannot be read or is not a WAVE.
	 * @return static The parsed audio.
	 */
	public static function fromFile(string $path): static
	{
		return static::fromString(static::readFile($path));
	}

	/**
	 * Reads the Exif list's sub-chunks from the container: the list as the container read
	 * it, so its chunks count against the part ceiling of the file like any others.  Where
	 * an id occurs twice the first is the attribute, as it is to any reader that stops at
	 * the one it finds.
	 * @throws TIOException When the list holds more chunks than may be read.
	 */
	protected function readAttributes(): void
	{
		$this->_attributes = [];
		foreach ($this->findExifList()?->getChunks() ?? [] as $chunk) {
			$this->_attributes[$chunk->getType()] ??= $chunk->getData();
		}
	}

	/**
	 * Returns the list whose list type is `exif`.
	 * @return ?TRIFFList The list, or null when absent.
	 */
	protected function findExifList(): ?TRIFFList
	{
		return $this->_riff->getList(self::ExifListType);
	}

	/**
	 * Gives an attribute id the four characters a chunk id has.
	 * @param string $id The id as a caller gave it.
	 * @return string The id, padded with spaces or cut to four characters.
	 */
	protected static function chunkId(string $id): string
	{
		return substr(str_pad($id, 4), 0, 4);
	}

	/**
	 * Returns the underlying RIFF container.
	 * @return TRIFF The container.
	 */
	public function getRiff(): TRIFF
	{
		return $this->_riff;
	}

	/**
	 * Indicates whether the file carries the Exif attribute list.
	 * @return bool Whether an `exif` LIST chunk is present.
	 */
	public function getHasExifList(): bool
	{
		return $this->findExifList() !== null;
	}

	/**
	 * Returns every Exif attribute chunk, keyed by id.
	 * @return array<string, string> The raw chunk payloads.
	 */
	public function getAttributes(): array
	{
		return $this->_attributes;
	}

	/**
	 * Returns one Exif attribute chunk's raw payload.
	 * @param string $id The four-character chunk id.
	 * @return ?string The payload, or null when absent.
	 */
	public function getAttribute(string $id): ?string
	{
		return $this->_attributes[static::chunkId($id)] ?? null;
	}

	/**
	 * Sets (or removes, when null) one Exif attribute chunk's raw payload, in the list
	 * itself: the first chunk of that id is replaced where it stands and any after it is
	 * dropped, since two that disagree would be read differently by different readers; an
	 * id the list lacks is added at its end, in a new list where the file has none; and
	 * the list goes with its last attribute.  Every other chunk of the list keeps its
	 * place and its bytes.  Setting the payload an attribute already has, or removing one
	 * the list lacks, changes nothing.
	 * @param string $id The four-character chunk id.
	 * @param ?string $value The payload, or null to remove the chunk.
	 */
	public function setAttribute(string $id, ?string $value): void
	{
		$id = static::chunkId($id);
		if (($this->_attributes[$id] ?? null) === $value) {
			return;
		}
		$list = $this->findExifList();
		$chunks = [];
		$placed = $value === null;
		foreach ($list?->getChunks() ?? [] as $chunk) {
			if ($chunk->getType() !== $id) {
				$chunks[] = $chunk;
			} elseif (!$placed) {
				$chunk->setData($value);
				$chunks[] = $chunk;
				$placed = true;
			}
		}
		if (!$placed) {
			$chunks[] = new (static::ChunkClass)($id, strlen($value), 0, $value);
		}
		if ($value === null) {
			unset($this->_attributes[$id]);
		} else {
			$this->_attributes[$id] = $value;
		}
		if ($chunks === []) {
			// Only the list that was found: the file's other lists are not this class's.
			$this->_riff->setChunks(array_values(array_filter($this->_riff->getChunks(), static fn (TImageChunk $chunk): bool => $chunk !== $list)));
			return;
		}
		if ($list === null) {
			$list = new (static::ListClass)('LIST', 4, 0, self::ExifListType, 0, $this->_riff->getIsBigEndian());
			$this->_riff->addChunk($list);
		}
		$list->setChunks($chunks);
	}

	/**
	 * Returns a NUL-terminated ASCII attribute's text.
	 * @param string $id The chunk id.
	 * @return ?string The text, or null when absent.
	 */
	protected function getTextAttribute(string $id): ?string
	{
		$value = $this->_attributes[$id] ?? null;
		return $value === null ? null : rtrim($value, "\0");
	}

	/**
	 * Sets (or removes, when null) a NUL-terminated ASCII attribute.
	 * @param string $id The chunk id.
	 * @param ?string $value The text, or null to remove the chunk.
	 */
	protected function setTextAttribute(string $id, ?string $value): void
	{
		$this->setAttribute($id, $value === null ? null : rtrim($value, "\0") . "\0");
	}

	/**
	 * Returns the Exif audio version (e.g. '0300' for version 3.0).
	 * @return ?string The four-digit version, or null when absent.
	 */
	public function getVersion(): ?string
	{
		return $this->_attributes[self::VersionChunk] ?? null;
	}

	/**
	 * Sets the Exif audio version, recorded as four ASCII digits without termination.
	 * @param string $value The version (e.g. '0300').
	 */
	public function setVersion(string $value): void
	{
		$this->setAttribute(self::VersionChunk, substr(str_pad($value, 4, '0', STR_PAD_LEFT), 0, 4));
	}

	/**
	 * Returns the related Exif image file name (8.3, no path).
	 * @return ?string The file name, or null when absent.
	 */
	public function getRelatedImage(): ?string
	{
		return $this->getTextAttribute(self::RelatedImageChunk);
	}

	/**
	 * Sets (or removes, when null) the related Exif image file name.
	 * @param ?string $value The 8.3 file name, or null.
	 */
	public function setRelatedImage(?string $value): void
	{
		$this->setTextAttribute(self::RelatedImageChunk, $value);
	}

	/**
	 * Returns the time the recording started, as the spec's `hh:mm:ss.sub` text.
	 * @return ?string The time, or null when absent.
	 */
	public function getRecordingTime(): ?string
	{
		return $this->getTextAttribute(self::TimeChunk);
	}

	/**
	 * Sets (or removes, when null) the time the recording started.
	 * @param null|\DateTimeInterface|string $value The `hh:mm:ss.sub` text, a
	 *   {@see \DateTimeInterface} to format, or null to remove the chunk.
	 */
	public function setRecordingTime(null|string|\DateTimeInterface $value): void
	{
		if ($value instanceof \DateTimeInterface) {
			$value = $value->format('H:i:s.v');
		}
		$this->setTextAttribute(self::TimeChunk, $value);
	}

	/**
	 * Returns the recording equipment's manufacturer.
	 * @return ?string The manufacturer, or null when absent.
	 */
	public function getManufacturer(): ?string
	{
		return $this->getTextAttribute(self::ManufacturerChunk);
	}

	/**
	 * Sets (or removes, when null) the recording equipment's manufacturer.
	 * @param ?string $value The manufacturer, or null.
	 */
	public function setManufacturer(?string $value): void
	{
		$this->setTextAttribute(self::ManufacturerChunk, $value);
	}

	/**
	 * Returns the recording equipment's model name.
	 * @return ?string The model, or null when absent.
	 */
	public function getModel(): ?string
	{
		return $this->getTextAttribute(self::ModelChunk);
	}

	/**
	 * Sets (or removes, when null) the recording equipment's model name.
	 * @param ?string $value The model, or null.
	 */
	public function setModel(?string $value): void
	{
		$this->setTextAttribute(self::ModelChunk, $value);
	}

	/**
	 * Returns the maker-specific block.
	 * @return ?string The maker note bytes, or null when absent.
	 */
	public function getMakerNote(): ?string
	{
		return $this->_attributes[self::MakerNoteChunk] ?? null;
	}

	/**
	 * Sets (or removes, when null) the maker-specific block.
	 * @param ?string $value The maker note bytes, or null.
	 */
	public function setMakerNote(?string $value): void
	{
		$this->setAttribute(self::MakerNoteChunk, $value);
	}

	/**
	 * Returns the user comment, decoded through its eight-byte character-code prefix.
	 * UNICODE text with no byte-order mark is in the byte order of the file: little-endian
	 * in a `RIFF` file, big-endian in a `RIFX` one.
	 * @return ?string The comment text, or null when absent.
	 */
	public function getUserComment(): ?string
	{
		$value = $this->_attributes[self::UserCommentChunk] ?? null;
		return $value === null ? null : TEXIFTags::decodeCodedString($value, $this->_riff->getIsBigEndian());
	}

	/**
	 * Sets (or removes, when null) the user comment, prefixing the character code
	 * (ASCII when the text is plain, UNICODE otherwise, in the byte order of the file).
	 * The comment itself is not NUL-terminated, per the spec.
	 * @param ?string $value The comment text, or null to remove the chunk.
	 * @param ?string $charset The character code to force ('ASCII', 'UNICODE', 'JIS'),
	 *   or null to choose by content.
	 */
	public function setUserComment(?string $value, ?string $charset = null): void
	{
		$this->setAttribute(self::UserCommentChunk, $value === null ? null : TEXIFTags::encodeCodedString($value, $charset, $this->_riff->getIsBigEndian()));
	}

	/**
	 * Returns the character code of the user comment.
	 * @return ?string The charset name ('ASCII', 'UNICODE', 'JIS', or '' when
	 *   undefined), or null when there is no comment.
	 */
	public function getUserCommentCharset(): ?string
	{
		$value = $this->_attributes[self::UserCommentChunk] ?? null;
		return $value === null ? null : rtrim(substr($value, 0, 8), "\0");
	}

	/**
	 * Returns the audio format fields of the `fmt ` chunk.
	 * @return ?array The format/channels/sampleRate/byteRate/blockAlign/bitsPerSample
	 *   set, or null when the chunk is absent or short.
	 */
	public function getFormat(): ?array
	{
		$chunk = $this->_riff->getChunk('fmt ');
		if ($chunk === null || strlen($chunk->getData()) < 16) {
			return null;
		}
		$fields = unpack('vformat/vchannels/VsampleRate/VbyteRate/vblockAlign/vbits', $chunk->getData());
		return [
			'format' => $fields['format'],
			'channels' => $fields['channels'],
			'sampleRate' => $fields['sampleRate'],
			'byteRate' => $fields['byteRate'],
			'blockAlign' => $fields['blockAlign'],
			'bitsPerSample' => $fields['bits'],
		];
	}

	/**
	 * Returns the playing time of the audio data.
	 * @return ?float The duration in seconds, or null when it cannot be computed.
	 */
	public function getDurationSeconds(): ?float
	{
		$format = $this->getFormat();
		$data = $this->_riff->getChunk('data');
		if ($format === null || $data === null || ($format['byteRate'] ?? 0) < 1) {
			return null;
		}
		return strlen($data->getData()) / $format['byteRate'];
	}

	//
	// ─── The XMP packet ──────────────────────────────────────────────────────
	//

	/**
	 * Returns the XMP packet text of the first `_PMX` chunk, the chunk Adobe's XMP
	 * specification gives RIFF files.
	 * @return ?string The packet text, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		return $this->_riff->getChunk(TRIFFChunkType::XmpRiff)?->getData();
	}

	/**
	 * Sets (or removes, when null) the XMP packet text: the first `_PMX` chunk is replaced
	 * where it stands, or one is added at the end where the file has none.
	 * @param ?string $xmp The packet text, or null to drop the chunk.
	 */
	public function setXmpText(?string $xmp): void
	{
		$chunks = $this->_riff->getChunks();
		foreach ($chunks as $index => $chunk) {
			if ($chunk->getType() === TRIFFChunkType::XmpRiff) {
				if ($xmp === null) {
					unset($chunks[$index]);
				} else {
					$chunks[$index] = new (static::ChunkClass)(TRIFFChunkType::XmpRiff, strlen($xmp), 0, $xmp);
				}
				$this->_riff->setChunks($chunks);
				return;
			}
		}
		if ($xmp !== null) {
			$this->_riff->addChunk(new (static::ChunkClass)(TRIFFChunkType::XmpRiff, strlen($xmp), 0, $xmp));
		}
	}

	/**
	 * Returns the parsed XMP packet: a copy of its own for each call, so that a change
	 * made to the object is in the file, and in what the next call gives, once it is given
	 * to {@see setXMP()}, and not before.  The text is parsed once until it changes
	 * ({@see readXmp()}), as an image's is ({@see \Prado\IO\Image\TImageFile::getXMP()}).
	 * @return ?TXMP The XMP, or null when absent or unparsable.
	 */
	public function getXMP(): ?TXMP
	{
		$xmp = $this->readXmp();
		return $xmp === null ? null : clone $xmp;
	}

	/**
	 * Sets (or removes, when null) the XMP packet, as the text it writes.
	 * @param ?TXMP $xmp The XMP, or null to drop the chunk.
	 */
	public function setXMP(?TXMP $xmp): void
	{
		$this->_packet = [null, null];   // the packet read before is let go before the new text is made
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Reads the XMP packet the file holds, parsing its text only where it is not the text
	 * read last, so that a report and a scrub read it once between them.  What this
	 * answers is never handed to a caller ({@see getXMP()} gives a copy): it is only read.
	 * @return ?TXMP The packet, or null when absent or unparsable.
	 */
	protected function readXmp(): ?TXMP
	{
		$text = $this->getXmpText();
		if ($text === null) {
			return null;
		}
		$key = strlen($text) . ':' . hash('xxh128', $text, true);
		if ($this->_packet[0] !== $key) {
			$this->_packet = [null, null];
			$this->_packet = [$key, static::XmpClass::parse($text, $this->_held) ?: null];
		}
		return $this->_packet[1];
	}

	/**
	 * Indicates whether the file carries an XMP packet that reads.
	 * @return bool Whether {@see getXMP()} gives one.
	 */
	public function hasXMP(): bool
	{
		return $this->readXmp() !== null;
	}

	//
	// ─── The carriers a WAVE file has no place for ───────────────────────────
	//

	/**
	 * Returns no TIFF Exif block: what Exif gives a sound file is the `exif` list
	 * ({@see getAttributes()}), not a TIFF structure.
	 * @return ?TEXIF Always null.
	 */
	public function getEXIF(): ?TEXIF
	{
		return null;
	}

	/**
	 * Indicates whether the file carries a TIFF Exif block, which a WAVE file has no place for.
	 * @return bool Always false.
	 */
	public function hasEXIF(): bool
	{
		return $this->getEXIF() !== null;
	}

	/**
	 * Refuses a TIFF Exif block: a WAVE file has no chunk for one, and the Exif fields it
	 * does have are the `exif` list's ({@see setAttribute()}).  Rather than accept a block
	 * it would drop, this throws.
	 * @param ?TEXIF $exif The Exif block; only null is accepted.
	 * @throws TIOException When an Exif block is given.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		if ($exif !== null) {
			throw new TIOException('exifaudio_exif_unsupported');
		}
	}

	/**
	 * Returns no IPTC: a WAVE file has no carrier for IIM records.
	 * @return ?TIPTC Always null.
	 */
	public function getIPTC(): ?TIPTC
	{
		return null;
	}

	/**
	 * Indicates whether the file carries an IPTC record set, which a WAVE file has no place for.
	 * @return bool Always false.
	 */
	public function hasIPTC(): bool
	{
		return $this->getIPTC() !== null;
	}

	/**
	 * Refuses an IPTC record set: no RIFF chunk is defined for IIM records.  Rather than
	 * accept one it would drop, this throws -- put the equivalent properties in
	 * {@see setXMP() TXMP}, which a WAVE file carries in `_PMX`.
	 * @param ?TIPTC $iptc The IPTC record set; only null is accepted.
	 * @throws TIOException When an IPTC record set is given.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		if ($iptc !== null) {
			throw new TIOException('exifaudio_iptc_unsupported');
		}
	}

	/**
	 * Returns no ICC profile: a WAVE file is sound, and has no colors to profile.
	 * @return ?string Always null.
	 */
	public function getICCProfile(): ?string
	{
		return null;
	}

	/**
	 * Indicates whether the file carries an ICC profile, which a WAVE file has no place for.
	 * @return bool Always false.
	 */
	public function hasICCProfile(): bool
	{
		return $this->getICCProfile() !== null;
	}

	/**
	 * Refuses an ICC profile, which a WAVE file has no place for.
	 * @param ?string $profile The profile bytes; only null is accepted.
	 * @throws TIOException When a profile is given.
	 */
	public function setICCProfile(?string $profile): void
	{
		if ($profile !== null) {
			throw new TIOException('exifaudio_icc_unsupported');
		}
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	/**
	 * Removes identifying information by category: the fields of the `exif` list and the
	 * tags of the `INFO` list each category names ({@see TRIFFTags}), the fields of the
	 * chunks of {@see CarrierChunks} and the labels of an `adtl` list
	 * ({@see TWAVEMetadata}), and what the XMP packet holds of it.  What this class does not read goes first, when its flag is asked for
	 * ({@see getUnreadData()}), while it is still what was found.  The sound, and every
	 * field that describes it, stays.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of fields, chunks and kinds of unread data removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$removed = 0;
		foreach ($this->findUnreadData() as [$category, , $remove]) {
			if ($types & $category) {
				$remove();
				$removed++;
			}
		}
		foreach (array_keys(static::TagsClass::TagLists) as $listType) {
			$removed += $this->cutTags($listType, static fn (TImageChunk $tag): ?int => (static::TagsClass::category($listType, $tag->getType()) & $types & ~TPrivacyCategory::Unread) !== 0 ? 0 : null);
		}
		foreach ($this->findCarrierChunks() as $chunk) {
			$removed += $this->clearCarrier($chunk, $types & ~TPrivacyCategory::Unread);
		}
		foreach ($this->findLabelLists() as $list) {
			$removed += $this->cutList($list, static fn (TImageChunk $label): ?int => (static::MetadataClass::labelCategory($label) & $types & ~TPrivacyCategory::Unread) !== 0 ? 0 : null);
		}
		$xmp = $this->getXMP();
		if ($xmp !== null) {
			$count = $xmp->clearPrivateData($types);
			if ($count > 0) {
				$this->setXMP($xmp);
				$removed += $count;
			}
		}
		return $removed;
	}

	/**
	 * Reports what the file holds that this class does not read: nothing is changed.
	 * What the XMP packet holds unread is named after it.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name, with what it is and its size.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$unread = [];
		foreach ($this->readXmp()?->getUnreadData($types) ?? [] as $name => $what) {
			$unread["XMP $name"] = $what;
		}
		foreach ($this->findUnreadData() as $name => [$category, $what]) {
			if ($types & $category) {
				$unread[$name] = $what;
			}
		}
		return $unread;
	}

	/**
	 * Finds what the file holds that this class does not read, each kind once with the
	 * means of removing all of it: the chunks {@see classifyChunks()} names, the tags of
	 * the two lists of tags that are of no known purpose or hold other than they are
	 * defined to, the bytes a list of tags ends with that are no chunk, a packet that does
	 * not read, and what follows the container.  Nothing a WAVE file holds is addressed by
	 * where it lies, so a chunk removed leaves the file.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the
	 *   {@see TPrivacyCategory::Unread} flag, what it is and how much, and a function that
	 *   removes it.
	 */
	protected function findUnreadData(): array
	{
		$found = [];
		$trailing = $this->_riff->getTrailingLength() + $this->_riff->getSegmentsLength();
		if ($trailing > 0) {
			$found['data after the end of the sound'] = [TPrivacyCategory::TrailingData, sprintf('%d bytes that are no part of the file', $trailing), function (): void {
				$this->_riff->removeSegments();
				$this->_riff->removeTrailingData();
			}];
		}
		$chunks = $this->_riff->getChunks();
		$kinds = [];
		foreach ($this->classifyChunks() as $index => [$name, $category, $what, $kept]) {
			$kinds[$name] ??= [$category, $what, 0, 0, []];
			$kinds[$name][2]++;
			$kinds[$name][3] += $chunks[$index]->getHeldSize() - (int) $kept;
			$kinds[$name][4][spl_object_id($chunks[$index])] = [$chunks[$index], $kept];
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes, $held]) {
			$found[$name] = [$category, sprintf('%d chunk%s, %d bytes: %s', $count, $count === 1 ? '' : 's', $bytes, $what), fn () => $this->cutChunks($held)];
		}
		foreach (array_keys(static::TagsClass::TagLists) as $listType) {
			$list = $this->_riff->getList($listType);
			$tags = $list?->getChunks() ?? [];
			$unknown = array_filter($tags, static fn (TImageChunk $tag): bool => static::TagsClass::category($listType, $tag->getType()) === TPrivacyCategory::UnknownBlock);
			if ($unknown !== []) {
				$found["$listType tags of unknown purpose"] = [
					TPrivacyCategory::UnknownBlock,
					sprintf('%d tag%s, %d bytes: not a tag this library knows', count($unknown), count($unknown) === 1 ? '' : 's', array_sum(array_map(static fn (TImageChunk $tag): int => $tag->getHeldSize(), $unknown))),
					fn () => $this->cutTags($listType, static fn (TImageChunk $tag): ?int => static::TagsClass::category($listType, $tag->getType()) === TPrivacyCategory::UnknownBlock ? 0 : null),
				];
			}
			$excess = 0;
			$held = array_filter($tags, static function (TImageChunk $tag) use ($listType, &$excess): bool {
				$length = static::TagsClass::heldLength($listType, $tag);
				$excess += $length === null ? 0 : $tag->getHeldSize() - $length;
				return $length !== null;
			});
			if ($held !== []) {
				$found[$listType . ' ' . static::TagsClass::HeldName] = [
					TPrivacyCategory::UnknownBlock,
					sprintf('%d tag%s, %d bytes: past what the tag is defined to hold', count($held), count($held) === 1 ? '' : 's', $excess),
					fn () => $this->cutTags($listType, static fn (TImageChunk $tag): ?int => static::TagsClass::heldLength($listType, $tag)),
				];
			}
			if ($list !== null && trim($list->getRemainder(), "\0") !== '') {
				$found["$listType bytes that are no tag"] = [
					TPrivacyCategory::UnknownBlock,
					sprintf('%d bytes after the last tag of the list', strlen($list->getRemainder())),
					static fn () => $list->setRemainder(''),
				];
			}
		}
		$found += $this->findUnreadCarrierParts();
		$text = $this->getXmpText();
		if ($text !== null && $text !== '' && $this->readXmp() === null) {
			$found['XMP packet not read'] = [TPrivacyCategory::UnreadCarrier, sprintf('%d bytes that do not parse as a packet', strlen($text)), fn () => $this->setXmpText(null)];
		}
		return $found;
	}

	/**
	 * Says which chunks of the file a scrub should know of.  An `INFO` list, an `exif`
	 * list or an XMP chunk after the first is an unread carrier, since only the first of
	 * each is read, and so is a chunk of {@see CarrierChunks} that does not read as its
	 * layout ({@see readCarrier()}).  A chunk that is not one of
	 * those, the sound ({@see AudioChunks}) or padding is of unknown purpose, as is any
	 * other list and padding that holds data; the size table of a 64-bit container is
	 * known in one and in no other file.  A chunk of the sound that holds more than its
	 * format gives it ({@see definedLength()}) holds bytes of unknown purpose after it.
	 * @return array<int, array{0: string, 1: int, 2: string, 3: ?int}> By the chunk's place
	 *   in the file: the name of its kind, the {@see TPrivacyCategory::Unread} flag, what it
	 *   is, and how many of its bytes stay when it is removed: null for one that goes whole.
	 */
	protected function classifyChunks(): array
	{
		$unread = [];
		$seen = [];
		$known = $this->_riff->getIsSize64() ? [...self::AudioChunks, TRIFFChunkType::DataSize64] : self::AudioChunks;
		foreach ($this->_riff->getChunks() as $index => $chunk) {
			$type = $chunk->getType();
			$key = $chunk instanceof TRIFFList ? $type . ':' . $chunk->getListType() : $type;
			if (in_array($key, self::ReadOnceChunks, true)) {
				if (isset($seen[$key])) {
					$unread[$index] = ['metadata chunks not read', TPrivacyCategory::UnreadCarrier, 'a second copy, where only the first is read', null];
				}
			} elseif (in_array($key, self::CarrierChunks, true)) {
				if (!$chunk instanceof TRIFFList && $this->readCarrier($chunk) === null) {
					$unread[$index] = ['metadata chunks that do not read', TPrivacyCategory::UnreadCarrier, 'not the layout their kind is defined to have', null];
				}
			} elseif ($type === TRIFFChunkType::RiffList) {
				$unread[$index] = ['lists of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a list this library knows', null];
			} elseif (in_array($type, self::PaddingChunks, true)) {
				if (trim($chunk->getData(), "\0") !== '') {
					$unread[$index] = ['padding that holds data', TPrivacyCategory::UnknownBlock, 'bytes left where padding is declared', null];
				}
			} elseif (!in_array($type, $known, true)) {
				$unread[$index] = ['chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a chunk this library knows', null];
			} else {
				$data = $chunk->getData();
				$defined = static::definedLength($type, $data);
				if (trim(substr($data, $defined), "\0") !== '') {
					$unread[$index] = ['bytes after the end of a chunk', TPrivacyCategory::UnknownBlock, 'past what the chunk is defined to hold', $defined];
				}
			}
			$seen[$key] = true;
		}
		return $unread;
	}

	/**
	 * Says how many bytes a chunk of the sound is defined to hold.  The format is a wave
	 * format, whose eighteen bytes end with the length of what the format adds to them, or
	 * the sixteen or fourteen of the older forms; the cue points are a count and that many
	 * points of twenty-four bytes; the sampler chunk is nine numbers, that many loops of
	 * twenty-four bytes and the sampler's own data of the length it states; and the
	 * instrument chunk is seven bytes.  The sound and the length of the sound are what they hold.
	 * @param string $type The chunk id, one of {@see AudioChunks}.
	 * @param string $data The bytes the chunk holds.
	 * @return int The length, at most that of the data.
	 */
	protected static function definedLength(string $type, string $data): int
	{
		$length = strlen($data);
		$number = static fn (int $at): int => $length < $at + 4 ? 0 : (int) unpack('V', $data, $at)[1];
		return min($length, match ($type) {
			'fmt ' => $length < 18 ? $length : 18 + (int) unpack('v', $data, 16)[1],
			'cue ' => 4 + 24 * $number(0),
			'smpl' => 36 + 24 * $number(28) + $number(32),
			'inst' => 7,
			default => $length,
		});
	}

	/**
	 * Cuts chunks of the file to the bytes of each that stay, and removes the ones of
	 * which none do: these chunks, wherever they now lie among the others.
	 * @param array<int, array{0: TImageChunk, 1: ?int}> $held The chunks, each by its object
	 *   id, with how many of its bytes stay: null for none.
	 */
	protected function cutChunks(array $held): void
	{
		$chunks = [];
		foreach ($this->_riff->getChunks() as $chunk) {
			[, $kept] = $held[spl_object_id($chunk)] ?? [null, -1];
			if ($kept === -1) {
				$chunks[] = $chunk;
			} elseif ($kept !== null) {
				$chunks[] = new (static::ChunkClass)($chunk->getType(), $kept, 0, substr($chunk->getData(), 0, $kept));
			}
		}
		$this->_riff->setChunks($chunks);
		$this->readAttributes();
	}

	/**
	 * Cuts tags of the first list of a type to the bytes of each that are kept, and
	 * removes the ones of which none are, leaving the others the chunks they are.  A list
	 * left with no tag leaves the file.
	 * @param string $listType The list type: `INFO` or `exif`.
	 * @param callable(TImageChunk): ?int $keep Says of a tag how many of its bytes stay:
	 *   null for all of them, zero for none.
	 * @return int The number of tags cut or removed.
	 */
	protected function cutTags(string $listType, callable $keep): int
	{
		$list = $this->_riff->getList($listType);
		return $list === null ? 0 : $this->cutList($list, $keep);
	}

	/**
	 * Cuts chunks of a list to the bytes of each that are kept, and removes the ones of
	 * which none are, leaving the others the chunks they are.  A list left with no chunk
	 * leaves the file.
	 * @param TRIFFList $list The list, one of the file's.
	 * @param callable(TImageChunk): ?int $keep Says of a chunk how many of its bytes stay:
	 *   null for all of them, zero for none.
	 * @return int The number of chunks cut or removed.
	 */
	protected function cutList(TRIFFList $list, callable $keep): int
	{
		$kept = [];
		$changed = 0;
		foreach ($list->getChunks() as $tag) {
			$length = $keep($tag);
			if ($length === null) {
				$kept[] = $tag;
				continue;
			}
			$changed++;
			if ($length > 0) {
				$kept[] = new (static::ChunkClass)($tag->getType(), $length, 0, substr($tag->getData(), 0, $length));
			}
		}
		if ($changed === 0) {
			return 0;
		}
		if ($kept === []) {
			$this->_riff->setChunks(array_values(array_filter($this->_riff->getChunks(), static fn (TImageChunk $chunk): bool => $chunk !== $list)));
		} else {
			$list->setChunks($kept);
		}
		$this->readAttributes();
		return $changed;
	}

	/**
	 * Lists the chunks of the file that {@see MetadataClass} reads, every copy of each, in
	 * the order of the file.
	 * @return array<int, TImageChunk> The chunks.
	 */
	protected function findCarrierChunks(): array
	{
		return array_values(array_filter($this->_riff->getChunks(), static fn (TImageChunk $chunk): bool => !$chunk instanceof TRIFFList && static::MetadataClass::isReadType($chunk->getType())));
	}

	/**
	 * Lists the `adtl` lists of the file, which hold the labels and notes of cue points.
	 * @return array<int, TRIFFList> The lists.
	 */
	protected function findLabelLists(): array
	{
		return array_values(array_filter($this->_riff->getChunks(), static fn (TImageChunk $chunk): bool => $chunk instanceof TRIFFList && $chunk->getListType() === static::MetadataClass::LabelListType));
	}

	/**
	 * Reads a chunk of {@see CarrierChunks} by its layout.  It is read once and what it read
	 * as kept until its bytes change, so that a report and a scrub open it once between them.
	 * @param TImageChunk $chunk The chunk.
	 * @return ?TWAVEMetadata What it holds, or null where it does not read.
	 */
	protected function readCarrier(TImageChunk $chunk): ?TWAVEMetadata
	{
		$data = $chunk->getData();
		[$read, $metadata] = $this->_carriers[$chunk] ?? [null, null];
		if ($read !== $data) {
			$metadata = static::MetadataClass::read($chunk->getType(), $data, $this->_held, $this->_riff->getIsBigEndian());
			$this->_carriers[$chunk] = [$data, $metadata];
		}
		return $metadata;
	}

	/**
	 * Removes fields of a chunk of {@see CarrierChunks} where it lies, and writes the chunk
	 * with what is left.
	 * @param TImageChunk $chunk The chunk.
	 * @param int $types The {@see TPrivacyCategory} flags.
	 * @param ?string $name The name of the parts to remove, as {@see TWAVEMetadata::getUnread()}
	 *   gives them; null for every part of those flags.
	 * @return int How many fields and parts were removed.
	 */
	protected function clearCarrier(TImageChunk $chunk, int $types, ?string $name = null): int
	{
		$metadata = $this->readCarrier($chunk);
		$count = $metadata?->clear($types, $name) ?? 0;
		if ($metadata !== null && $count > 0) {
			$data = $metadata->toBinary();
			$chunk->setData($data);
			$this->_carriers[$chunk] = [$data, $metadata];
		}
		return $count;
	}

	/**
	 * Removes parts of the same name from chunks of {@see CarrierChunks}, each where it lies.
	 * @param TImageChunk[] $chunks The chunks.
	 * @param int $flag The {@see TPrivacyCategory::Unread} flag of the parts.
	 * @param string $name Their name, as {@see TWAVEMetadata::getUnread()} or
	 *   {@see TWAVEMetadata::getPictureUnread()} gives it.
	 */
	protected function clearCarriers(array $chunks, int $flag, string $name): void
	{
		foreach ($chunks as $chunk) {
			$this->clearCarrier($chunk, $flag, $name);
		}
	}

	/**
	 * Finds what the chunks of {@see CarrierChunks} and the `adtl` lists hold that is not
	 * read, each kind once across every chunk that holds it, with the means of removing it
	 * from the chunks it was found in.  What an attached picture of an ID3 tag holds unread
	 * is named after it ({@see TWAVEMetadata::PictureName}), with what the image says of it.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> In the form {@see findUnreadData()} gives.
	 */
	protected function findUnreadCarrierParts(): array
	{
		$kinds = [];
		$pictures = [];
		foreach ($this->findCarrierChunks() as $chunk) {
			$metadata = $this->readCarrier($chunk);
			foreach ($metadata?->getUnread() ?? [] as $name => [$flag, $count, $bytes, $what]) {
				$kinds[$name] ??= [$flag, $what, 0, 0, []];
				$kinds[$name][2] += $count;
				$kinds[$name][3] += $bytes;
				$kinds[$name][4][] = $chunk;
			}
			foreach ($metadata?->getPictureUnread() ?? [] as $name => [$flag, $what]) {
				$pictures[$name] ??= [$flag, [], []];
				array_push($pictures[$name][1], ...$what);
				$pictures[$name][2][] = $chunk;
			}
		}
		$found = [];
		foreach ($kinds as $name => [$flag, $what, $count, $bytes, $chunks]) {
			$found[$name] = [$flag, sprintf('%d part%s, %d bytes: %s', $count, $count === 1 ? '' : 's', $bytes, $what), fn () => $this->clearCarriers($chunks, $flag, $name)];
		}
		// What an attached picture holds unread, in the words of the image, each picture's
		// beside the others'.
		foreach ($pictures as $name => [$flag, $what, $chunks]) {
			$found[$name] = [$flag, implode('; ', $what), fn () => $this->clearCarriers($chunks, $flag, $name)];
		}
		$labels = [];
		$loose = [0, []];
		foreach ($this->findLabelLists() as $list) {
			foreach ($list->getChunks() as $label) {
				$flag = static::MetadataClass::labelCategory($label);
				if ($flag & TPrivacyCategory::Unread) {
					$labels[$flag] ??= [0, 0, []];
					$labels[$flag][0]++;
					$labels[$flag][1] += $label->getHeldSize();
					$labels[$flag][2][spl_object_id($list)] = $list;
				}
			}
			if (trim($list->getRemainder(), "\0") !== '') {
				$loose[0] += strlen($list->getRemainder());
				$loose[1][] = $list;
			}
		}
		if ($loose[1] !== []) {
			$found['adtl bytes that are no chunk'] = [TPrivacyCategory::UnknownBlock, sprintf('%d bytes after the last chunk of a list', $loose[0]), static function () use ($loose): void {
				foreach ($loose[1] as $list) {
					$list->setRemainder('');
				}
			}];
		}
		foreach ($labels as $flag => [$count, $bytes, $lists]) {
			$name = $flag === TPrivacyCategory::UnknownBlock ? 'adtl chunks of unknown purpose' : 'adtl files not read';
			$found[$name] = [$flag, sprintf('%d chunk%s, %d bytes: %s', $count, $count === 1 ? '' : 's', $bytes, $flag === TPrivacyCategory::UnknownBlock ? 'not a chunk this library knows' : 'a file kept beside a cue point, whose metadata is not read'), function () use ($lists, $flag): void {
				foreach ($lists as $list) {
					$this->cutList($list, static fn (TImageChunk $label): ?int => static::MetadataClass::labelCategory($label) === $flag ? 0 : null);
				}
			}];
		}
		return $found;
	}

	/**
	 * Writes the rebuilt WAVE file to disk.  An existing file is replaced whole or left as
	 * it was; see {@see writeFile()}.  A path that names a stream wrapper is refused: a
	 * caller who means the stream opens it and hands the handle to {@see writeTo()}.
	 * @param string $path The destination path.
	 * @throws TIOException When the file cannot be written, or the path names a stream
	 *   wrapper.
	 * @return int The number of bytes written.
	 */
	public function save(string $path): int
	{
		return $this->writeFile($path, $this->toBinary());
	}

	/**
	 * Composes the WAVE file from its container: the Exif attribute list as the setters
	 * left it, and every other chunk (the format and audio data included) as it was read.
	 * @return string The composed WAVE bytes.
	 */
	public function toBinary(): string
	{
		return $this->_riff->toBinary();
	}
}
