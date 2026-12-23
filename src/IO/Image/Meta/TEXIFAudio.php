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
 * RIFF files ({@see getXMP()}).  The sound and what says how it is played -- `fmt `, `data`
 * or the wave list that holds it in its place, `fact`, the cue points, the sampler and
 * instrument chunks and the channel allocation (`chna`) -- stay, each held to the length
 * its format gives it, and the first of the format, the sound, its length and the size
 * table of a 64-bit file is the one a reader takes: another is a second copy of no known
 * purpose.  The broadcast extension (`bext`), the `iXML`, `axml`, `cart`
 * and ID3 chunks are read by their published layouts ({@see TWAVEMetadata}) and cleaned by
 * category where they lie, every copy of each, and so are the labels and notes of an
 * `adtl` list; a picture an ID3 tag holds is cleaned as the image it is, with the same
 * flags, and written back into its frame.  What this class does not read is reported ({@see getUnreadData()}) and
 * removed whole only when its own flag is asked for: one of those chunks that does not read
 * as its layout, and what one holds of no known purpose; a second `INFO` list, `exif` list
 * or packet; a second copy of a chunk of the sound; chunks and lists of no known purpose;
 * padding that holds data; and what follows the container.  A WAVE file has no place for a TIFF Exif block, an IPTC record set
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

	/**
	 * The chunks that are the sound and say how it is played: kept by a scrub, each held to
	 * its length ({@see definedLength()}).  The channel allocation (`chna`) ties the tracks
	 * to the audio definition an `axml` document holds, each entry in the form its fields
	 * are defined to have ({@see ChannelEntryForm}).
	 */
	public const AudioChunks = ['fmt ', TRIFFChunkType::WaveData, 'fact', 'cue ', 'smpl', 'inst', 'chna'];

	/**
	 * The chunks of the sound that a reader takes the first of and no other: the format,
	 * the sound, the length of the sound, and the size table of a 64-bit file.  Another
	 * after the first is a second copy of unknown purpose.  The sound is the first `data`
	 * chunk, or where there is none, the first wave list that holds sound or silence
	 * ({@see findSound()}).
	 */
	public const SoundOnceChunks = ['fmt ', TRIFFChunkType::WaveData, 'fact', TRIFFChunkType::DataSize64];

	/**
	 * The list type of a wave list, which holds the sound as `data` chunks and runs of
	 * silence (`slnt`, the four-byte count of the samples it stands for) in turn, in the
	 * place of the one `data` chunk.  A `data` chunk is what every reader plays, so a file
	 * that has one has its sound there, and a wave list beside it is of unknown purpose.
	 */
	public const WaveListType = 'wavl';

	/** The chunks a wave list holds. */
	public const WaveListChunks = [TRIFFChunkType::WaveData, 'slnt'];

	/**
	 * The name under which a chunk of {@see CarrierChunks} is reported that a scrub could
	 * not write cleaned, as XML that reads ({@see clearCarrier()}): it keeps what it held,
	 * the fields of the categories asked for among it, and is from then on an unread
	 * carrier, which a scrub of {@see TPrivacyCategory::UnreadCarrier} removes whole.
	 */
	public const UnwritableCarrier = 'metadata chunks that cannot be written cleaned';

	/**
	 * The name under which a wave list that is the sound and that a lazy read left in its
	 * source ({@see TRIFF::fromStreamLazy()}) is reported ({@see getUnreadData()}),
	 * as image data a format does not measure is: it is kept whole by every scrub, with
	 * whatever it holds besides the sound, which is not looked for.
	 */
	public const UnmeasuredWaveList = 'sound not looked into';

	/**
	 * The form of an entry of a channel allocation (ITU-R BS.2088): the index of a track,
	 * in two bytes, then the ids of the audio definition the track carries -- of its
	 * object, in twelve characters; of its track format, in fourteen, or of the channel
	 * format a track may name in its place (BS.2076-2), which is eleven characters with the
	 * three after them either `_` and two digits or padding; and of its pack format, in
	 * eleven -- and a byte of padding.  A reference may be left empty, as padding of zeros
	 * or spaces, and so may the byte at the end hold a space.  An entry of zeros is one
	 * not used.  An entry is judged to be of no known purpose only where a field holds
	 * what no id is: zeroing an id the standard allows would lose the layout of the sound.
	 */
	public const ChannelEntryForm = '/\A.{2}ATU_[0-9A-Fa-f]{8}(?:AT_[0-9A-Fa-f]{8}_[0-9A-Fa-f]{2}|AC_[0-9A-Fa-f]{8}(?:_[0-9A-Fa-f]{2}|[\0 ]{3})|[\0 ]{14})(?:AP_[0-9A-Fa-f]{8}|[\0 ]{11})[\0 ]\z/s';

	/**
	 * The codings of a wave format whose sound is samples, of whole numbers (1) or of
	 * floating point (3), for which the length of the sound (`fact`) is four bytes and no
	 * more: an extensible format (0xFFFE) is the coding its sub-format names.
	 */
	public const SampleFormatTags = [1, 3];

	/** The coding that says the format is extensible, naming its coding in a sub-format. */
	public const ExtensibleFormatTag = 0xFFFE;

	/** The length of an entry of a channel allocation. */
	public const ChannelEntryLength = 40;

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
	 * @var array{0: ?string, 1: ?TXMP, 2: ?array<int, null|bool|int>} The XMP packet last read ({@see readXmp()}): what
	 *   tells its text apart -- the length and a digest, not the text, which would hold
	 *   the packet once more -- and what it read as, null for text that is no packet; and
	 *   the ceilings it was read within, since one that did not read may under others.
	 */
	private array $_packet = [null, null, null];

	/**
	 * @var \WeakMap<TImageChunk, array{0: string, 1: array<int, null|bool|int>, 2: bool, 3: array<string, array{0: int, 1: int, 2: int, 3: string}>, 4: array<string, array{0: int, 1: string[]}>}>
	 *   Each chunk of {@see CarrierChunks} judged, with the bytes it was judged from, the
	 *   ceilings it was judged within ({@see TWAVEMetadata::getCeilings()}), whether they
	 *   read, and what they hold unread ({@see judgeCarrier()}).
	 */
	private \WeakMap $_carriers;

	/**
	 * @var ?array{0: TImageChunk, 1: string, 2: array<int, null|bool|int>, 3: TWAVEMetadata} The one
	 *   chunk of {@see CarrierChunks} whose reading is held: the chunk, the bytes it was
	 *   read from, the ceilings it was read within, and what they read as ({@see readCarrier()}).
	 */
	private ?array $_open = null;

	/**
	 * @var \WeakMap<TImageChunk, string> Each chunk of {@see CarrierChunks} that a scrub could
	 *   not write as XML that reads, with the bytes it holds ({@see clearCarrier()}): an
	 *   unread carrier while it holds them ({@see UnwritableCarrier}).
	 */
	private \WeakMap $_unwritable;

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
		$this->_unwritable = new \WeakMap();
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
		$this->_packet = [null, null, null];   // the packet read before is let go before the new text is made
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
		$ceilings = static::XmpClass::getCeilings($this->_held);
		if ($this->_packet[0] !== $key || ($this->_packet[1] === null && $this->_packet[2] !== $ceilings)) {
			$this->_packet = [null, null, null];
			$this->_packet = [$key, static::XmpClass::parse($text, $this->_held) ?: null, $ceilings];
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
		$carriers = $this->findCarrierChunks();
		foreach ($this->findUnreadData() as [$category, , $remove]) {
			if (($types & $category) && $remove() !== false) {
				$removed++;
			}
		}
		foreach (array_keys(static::TagsClass::TagLists) as $listType) {
			$removed += $this->cutTags($listType, static fn (TImageChunk $tag): ?int => (static::TagsClass::category($listType, $tag->getType()) & $types & ~TPrivacyCategory::Unread) !== 0 ? 0 : null);
		}
		foreach ($this->findCarrierChunks() as $chunk) {
			$removed += $this->clearCarrier($chunk, $types & ~TPrivacyCategory::Unread);
		}
		// A document found in this call to be one that cannot be written cleaned, by the
		// removal of what it holds unread or by the scrub of its fields, is an unread
		// carrier from now on ({@see UnwritableCarrier}): it is removed whole in this same
		// call where unread carriers are asked for, counted once as the kind is.
		if (($types & TPrivacyCategory::UnreadCarrier) !== 0) {
			$present = array_flip(array_map('spl_object_id', $this->_riff->getChunks()));
			$unwritable = [];
			foreach ($carriers as $chunk) {
				if (isset($present[spl_object_id($chunk)]) && $this->isUnwritable($chunk)) {
					$unwritable[spl_object_id($chunk)] = [$chunk, null];
				}
			}
			if ($unwritable !== []) {
				$this->cutChunks($unwritable);
				$removed++;
			}
		}
		$removed += $this->cutLists($this->findLabelLists(), static fn (TImageChunk $label): ?int => (static::MetadataClass::labelCategory($label) & $types & ~TPrivacyCategory::Unread) !== 0 ? 0 : null);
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
	 * means of removing all of it: the chunks {@see classifyChunks()} names, what the wave
	 * list of the sound holds besides it ({@see findWaveListParts()}), the tags of
	 * the two lists of tags that are of no known purpose or hold other than they are
	 * defined to, the bytes a list of tags ends with that are no chunk, a packet that does
	 * not read, and what follows the container.  Nothing a WAVE file holds is addressed by
	 * where it lies, so a chunk removed leaves the file.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the
	 *   {@see TPrivacyCategory::Unread} flag, what it is and how much, and a function that
	 *   removes it, which answers false where it could remove none of it.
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
		foreach ($this->classifyChunks() as $index => [$name, $category, $what, $kept, $bytes]) {
			$kinds[$name] ??= [$category, $what, 0, 0, []];
			$kinds[$name][2]++;
			$kinds[$name][3] += $bytes;
			$kinds[$name][4][spl_object_id($chunks[$index])] = [$chunks[$index], $kept];
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes, $held]) {
			$found[$name] = [$category, sprintf('%d chunk%s, %d bytes: %s', $count, $count === 1 ? '' : 's', $bytes, $what), fn () => $this->cutChunks($held)];
		}
		$found += $this->findWaveListParts();
		foreach (array_keys(static::TagsClass::TagLists) as $listType) {
			$list = $this->_riff->getList($listType);
			$tags = $list?->getChunks() ?? [];
			$unknown = array_filter($tags, static fn (TImageChunk $tag): bool => static::TagsClass::category($listType, $tag->getType()) === TPrivacyCategory::UnknownBlock);
			if ($unknown !== []) {
				$whole = static fn (TImageChunk $tag): ?int => static::TagsClass::category($listType, $tag->getType()) === TPrivacyCategory::UnknownBlock ? 0 : null;
				$found["$listType tags of unknown purpose"] = [
					TPrivacyCategory::UnknownBlock,
					sprintf('%d tag%s, %d bytes: not a tag this library knows', count($unknown), count($unknown) === 1 ? '' : 's', array_sum(array_map(static fn (TImageChunk $tag): int => $tag->getHeldSize(), $unknown))),
					fn () => $this->cutTags($listType, $whole),
				];
			}
			$excess = 0;
			$held = array_filter($tags, static function (TImageChunk $tag) use ($listType, &$excess): bool {
				$length = static::TagsClass::heldLength($listType, $tag);
				$excess += $length === null ? 0 : $tag->getHeldSize() - $length;
				return $length !== null;
			});
			if ($held !== []) {
				$excessive = static fn (TImageChunk $tag): ?int => static::TagsClass::heldLength($listType, $tag);
				$found[$listType . ' ' . static::TagsClass::HeldName] = [
					TPrivacyCategory::UnknownBlock,
					sprintf('%d tag%s, %d bytes: past what the tag is defined to hold', count($held), count($held) === 1 ? '' : 's', $excess),
					fn () => $this->cutTags($listType, $excessive),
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
		$lists = [...array_filter(array_map($this->_riff->getList(...), array_keys(static::TagsClass::TagLists))), ...$this->findLabelLists()];
		$found += static::RiffClass::findUnreadPads([$chunks, ...array_map(static fn (TRIFFList $list): array => $list->getChunks(), $lists)]);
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
	 * layout ({@see judgeCarrier()}).  A chunk that is not one of those, the sound
	 * ({@see AudioChunks}, and the wave list that holds it, {@see findSound()}) or padding
	 * is of unknown purpose, as is any other list -- a wave list beside a `data` chunk
	 * among them -- and padding that holds data; the size table of a 64-bit container is
	 * known in one and in no other file.  A chunk of {@see SoundOnceChunks} after the first
	 * of its kind is a second copy, which no reader takes, of unknown purpose too.  A chunk
	 * of the sound that holds more than it is defined to ({@see definedLength()}) holds
	 * bytes of unknown purpose after it, and an entry of a channel allocation not in its
	 * form ({@see ChannelEntryForm}) is one of unknown purpose, made zeros where it lies.
	 * @return array<int, array{0: string, 1: int, 2: string, 3: ?string, 4: int}> By the
	 *   chunk's place in the file: the name of its kind, the {@see TPrivacyCategory::Unread}
	 *   flag, what it is, the bytes it holds once what is reported is removed (null for a
	 *   chunk that goes whole), and how many bytes are reported.
	 */
	protected function classifyChunks(): array
	{
		$unread = [];
		$seen = [];
		$sound = $this->findSound();
		$format = $this->findFormatTag();
		$size64 = $this->_riff->getIsSize64();
		$known = $size64 ? [...self::AudioChunks, TRIFFChunkType::DataSize64] : self::AudioChunks;
		foreach ($this->_riff->getChunks() as $index => $chunk) {
			$type = $chunk->getType();
			$key = $chunk instanceof TRIFFList ? $type . ':' . $chunk->getListType() : $type;
			if ($chunk === $sound && $type === TRIFFChunkType::RiffList) {
				// A wave list that is the sound is kept as it is; one that is not is a list
				// of unknown purpose.  The data chunk that is the sound is the first, and
				// held to its length below; one after it is a second copy.
				$seen[$key] = true;
				continue;
			}
			if (in_array($key, self::ReadOnceChunks, true)) {
				if (isset($seen[$key])) {
					$unread[$index] = ['metadata chunks not read', TPrivacyCategory::UnreadCarrier, 'a second copy, where only the first is read', null, $chunk->getHeldSize()];
				}
			} elseif (in_array($key, self::CarrierChunks, true)) {
				if ($this->isUnwritable($chunk)) {
					$unread[$index] = [static::UnwritableCarrier, TPrivacyCategory::UnreadCarrier, 'a document a scrub could not write as XML that reads, kept with every field it held', null, $chunk->getHeldSize()];
				} elseif (!$chunk instanceof TRIFFList && !$this->judgeCarrier($chunk)[0]) {
					$unread[$index] = ['metadata chunks that do not read', TPrivacyCategory::UnreadCarrier, 'not the layout their kind is defined to have', null, $chunk->getHeldSize()];
				}
			} elseif (in_array($key, self::SoundOnceChunks, true) && in_array($key, $known, true) && isset($seen[$key])) {
				$unread[$index] = ['second copies of the sound\'s chunks', TPrivacyCategory::UnknownBlock, 'a chunk of the sound after the first of its kind, which no reader takes', null, $chunk->getHeldSize()];
			} elseif ($type === TRIFFChunkType::RiffList) {
				$unread[$index] = ['lists of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a list this library knows', null, $chunk->getHeldSize()];
			} elseif (in_array($type, self::PaddingChunks, true)) {
				if (trim($chunk->getData(), "\0") !== '') {
					$unread[$index] = ['padding that holds data', TPrivacyCategory::UnknownBlock, 'bytes left where padding is declared', null, $chunk->getHeldSize()];
				}
			} elseif (!in_array($type, $known, true)) {
				$unread[$index] = ['chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a chunk this library knows', null, $chunk->getHeldSize()];
			} else {
				$held = static::holdToDefinition($type, $chunk->getData(), $format);
				if ($held !== null) {
					$unread[$index] = $held;
				}
			}
			$seen[$key] = true;
		}
		return $unread;
	}

	/**
	 * Holds a chunk of the sound to what it is defined to hold: the bytes after its
	 * defined length ({@see definedLength()}) are of unknown purpose where they are not
	 * zeros, and so is an entry of a channel allocation that is neither zeros nor in its
	 * form ({@see ChannelEntryForm}).  The sampler chunk keeps its loops and loses the data
	 * of its sampler, and the length of that data with it.
	 * @param string $type The chunk id, one of {@see AudioChunks} or the size table.
	 * @param string $data The bytes the chunk holds.
	 * @param ?int $format The coding of the sound ({@see findFormatTag()}), null for none.
	 * @return ?array{0: string, 1: int, 2: string, 3: string, 4: int} The kind, as
	 *   {@see classifyChunks()} gives it, or null where the chunk holds what it is defined to.
	 */
	protected static function holdToDefinition(string $type, string $data, ?int $format = null): ?array
	{
		$defined = static::definedLength($type, $data, $format);
		$excess = trim(substr($data, $defined), "\0") === '' ? 0 : strlen($data) - $defined;
		$kept = $excess === 0 ? $data : substr($data, 0, $defined);
		if ($type === 'smpl' && $excess > 0) {   // past its 36 bytes, or it would hold no more than it is defined to
			$kept = substr_replace($kept, "\0\0\0\0", 32, 4);
		}
		$wrong = 0;
		if ($type === 'chna') {
			// Built an entry at a time, each step taking forty bytes of the chunk.
			$entries = substr($kept, 0, 4);
			$blank = str_repeat("\0", self::ChannelEntryLength);
			for ($at = 4; $at < $defined; $at += self::ChannelEntryLength) {
				$entry = substr($kept, $at, self::ChannelEntryLength);
				$right = $entry === substr($blank, 0, strlen($entry)) || preg_match(self::ChannelEntryForm, $entry) === 1;
				$wrong += $right ? 0 : 1;
				$entries .= $right ? $entry : substr($blank, 0, strlen($entry));
			}
			$kept = $entries . substr($kept, $defined);
		}
		return match (true) {
			$wrong > 0 => ['chna entries of unknown purpose', TPrivacyCategory::UnknownBlock, 'not in the form the entry is defined to have', $kept, $wrong * self::ChannelEntryLength + $excess],
			$excess > 0 => ['bytes after the end of a chunk', TPrivacyCategory::UnknownBlock, 'past what the chunk is defined to hold', $kept, $excess],
			default => null,
		};
	}

	/**
	 * Says how many bytes a chunk of the sound is defined to hold.  The format is a wave
	 * format, whose eighteen bytes end with the length of what the format adds to them, or
	 * the sixteen or fourteen of the older forms; the length of the sound is four bytes
	 * where the sound is samples of whole numbers or of floating point
	 * ({@see SampleFormatTags}), and in any other coding is followed by what that coding
	 * adds, which is the coding's and so kept;
	 * the cue points are a count and that many points of twenty-four bytes; the sampler
	 * chunk is nine numbers and that many loops of twenty-four bytes, the data of the
	 * sampler that may follow them being the maker's and of no known purpose; the
	 * instrument chunk is seven bytes; the size table of a 64-bit file is three sizes of
	 * eight bytes, a count, and that many entries of twelve; and the channel allocation is
	 * two counts and as many entries as the second says.  The sound is what it holds.
	 * @param string $type The chunk id, one of {@see AudioChunks} or the size table.
	 * @param string $data The bytes the chunk holds.
	 * @param ?int $format The coding of the sound ({@see findFormatTag()}), null for none.
	 * @return int The length, at most that of the data.
	 */
	protected static function definedLength(string $type, string $data, ?int $format = null): int
	{
		$length = strlen($data);
		$number = static fn (int $at): int => $length < $at + 4 ? 0 : (int) unpack('V', $data, $at)[1];
		return min($length, match ($type) {
			'fmt ' => $length < 18 ? $length : 18 + (int) unpack('v', $data, 16)[1],
			'fact' => in_array($format, self::SampleFormatTags, true) ? 4 : $length,
			'cue ' => 4 + 24 * $number(0),
			'smpl' => 36 + 24 * $number(28),
			'inst' => 7,
			'chna' => $length < 4 ? $length : 4 + self::ChannelEntryLength * (int) unpack('v', $data, 2)[1],
			TRIFFChunkType::DataSize64 => 28 + 12 * $number(24),
			default => $length,
		});
	}

	/**
	 * Cuts chunks of the file to the bytes of each that stay, and removes the ones of
	 * which none do: these chunks, wherever they now lie among the others.
	 * @param array<int, array{0: TImageChunk, 1: ?string}> $held The chunks, each by its
	 *   object id, with the bytes it holds once what is reported is removed: null for none.
	 */
	protected function cutChunks(array $held): void
	{
		$chunks = [];
		foreach ($this->_riff->getChunks() as $chunk) {
			if (!array_key_exists(spl_object_id($chunk), $held)) {
				$chunks[] = $chunk;
			} elseif (($kept = $held[spl_object_id($chunk)][1]) !== null) {
				$chunks[] = new (static::ChunkClass)($chunk->getType(), strlen($kept), 0, $kept);
			}
		}
		$this->_riff->setChunks($chunks);
		$this->readAttributes();
	}

	/**
	 * Copies the RIFF container with the file ({@see TRIFF::__clone()}), so that a
	 * change to either leaves the other as it was.  A chunk a scrub could not write cleaned is
	 * one in the copy as well; what else was found of the chunks is found again.
	 */
	public function __clone()
	{
		parent::__clone();
		$chunks = $this->_riff->getChunks();
		$this->_riff = clone $this->_riff;
		$unwritable = $this->_unwritable;
		$this->_unwritable = new \WeakMap();
		foreach ($this->_riff->getChunks() as $place => $chunk) {
			if (isset($unwritable[$chunks[$place]])) {
				$this->_unwritable[$chunk] = $unwritable[$chunks[$place]];
			}
		}
		$this->_carriers = new \WeakMap();
		$this->_open = null;
		$this->_packet = [null, null, null];
	}

	/**
	 * Finds the sound of the file: the first `data` chunk, which is what every reader
	 * plays, or where the file has none, the first wave list ({@see WaveListType}) that
	 * holds a `data` chunk or a run of silence.  A wave list that holds neither is no sound.
	 * One a lazy read left in its source ({@see TRIFF::fromStreamLazy()}) is the
	 * sound as it stands, kept whole and not looked into, as media left there is.
	 * @return ?TImageChunk The chunk or the list, or null where the file has no sound.
	 */
	protected function findSound(): ?TImageChunk
	{
		$lists = [];
		foreach ($this->_riff->getChunks() as $chunk) {
			if ($chunk->getType() === TRIFFChunkType::WaveData) {
				return $chunk;
			}
			if ($chunk->getType() === TRIFFChunkType::RiffList && $this->listTypeOf($chunk) === self::WaveListType) {
				$lists[] = $chunk;
			}
		}
		foreach ($lists as $list) {
			if (!$list instanceof TRIFFList) {
				return $list;
			}
			foreach ($this->walkList($list, $list->getData()) as [$type]) {
				if (in_array($type, self::WaveListChunks, true)) {
					return $list;
				}
			}
		}
		return null;
	}

	/**
	 * Tells the list type of a chunk of type `LIST`: the list's, or, of one a lazy read
	 * left in its source ({@see TRIFF::fromStreamLazy()}), the four bytes that
	 * open it, read from there and nothing more.
	 * @param TImageChunk $chunk The chunk.
	 * @return ?string The list type, or null where the chunk holds fewer than four bytes.
	 */
	protected function listTypeOf(TImageChunk $chunk): ?string
	{
		if ($chunk instanceof TRIFFList) {
			return $chunk->getListType();
		}
		$range = $chunk->getDeferredRange();
		return $range !== null && $chunk->getHeldSize() >= 4 ? $range->slice(8, 4)->read() : null;
	}

	/**
	 * Goes through the chunks of a list by their headers, as the container's walk does
	 * ({@see TRIFF::parseChunks()}), making nothing: a wave list is never read into
	 * chunks, which would count each against the part allowance the file's chunks share,
	 * so that a list of more runs of silence than the allowance, or one read beside a list
	 * of tags that then no longer fit, made every report and scrub throw.  Each step passes
	 * a header's eight bytes and hands back places, not bytes, so that going through a list
	 * of a million chunks keeps nothing.
	 * @param TRIFFList $list The list.
	 * @param string $payload The list's payload, its list type first, as
	 *   {@see TRIFFList::getData()} gives it.
	 * @return \Generator<int, array{0: string, 1: int, 2: int, 3: string}, mixed, int>
	 *   Each chunk: its type, where its header lies in the payload, how many bytes it
	 *   holds, and the byte that pads it (empty where none does).  Where the bytes after
	 *   the last whole header begin is handed back as the generator's return.
	 */
	protected function walkList(TRIFFList $list, string $payload): \Generator
	{
		$end = strlen($payload);
		$whole = !$this->_riff->getIsCutShort($list);
		$at = 4;
		while ($at + 8 <= $end) {
			$size = static::RiffClass::unpackSize(substr($payload, $at + 4, 4), $list->getIsBigEndian());
			$held = min($size, $end - $at - 8);
			$next = $at + 8 + $held;
			$pad = $held & 1 ? static::RiffClass::readPad(substr($payload, $next, 9), $end - $next, $whole, $list->getIsBigEndian()) : '';
			yield [substr($payload, $at, 4), $at, $held, $pad];
			$at = $next + strlen($pad);
		}
		return $at;
	}

	/**
	 * Finds the coding of the sound, as the first `fmt ` chunk states it: its format tag,
	 * or where that says the format is extensible, the first number of the sub-format,
	 * which for the codings of {@see SampleFormatTags} is their tag.
	 * @return ?int The coding, or null where the file states none.
	 */
	protected function findFormatTag(): ?int
	{
		$format = $this->_riff->getChunk('fmt ')?->getData() ?? '';
		$tag = strlen($format) < 2 ? null : (int) unpack('v', $format)[1];
		return $tag === self::ExtensibleFormatTag ? (strlen($format) < 28 ? null : (int) unpack('V', $format, 24)[1]) : $tag;
	}

	/**
	 * Finds what the wave list that holds the sound ({@see findSound()}) holds besides it:
	 * a chunk that is not one of {@see WaveListChunks}, a run of silence that holds more
	 * than its count, a pad byte that is not zero, and bytes after the last chunk that are
	 * not zeros.  Any other wave list is of unknown purpose ({@see classifyChunks()}).  The
	 * list is gone through by its headers and cut where it lies ({@see cutWaveList()}).
	 * One a lazy read left in its source is not looked into: it is reported as such
	 * ({@see UnmeasuredWaveList}) and kept, its remover removing nothing.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> In the form {@see findUnreadData()} gives.
	 */
	protected function findWaveListParts(): array
	{
		$list = $this->findSound();
		if ($list !== null && $list->getType() === TRIFFChunkType::RiffList && !$list instanceof TRIFFList) {
			return [static::UnmeasuredWaveList => [TPrivacyCategory::UnknownBlock, sprintf('1 list, %d bytes: the sound, left in its source by a lazy read; kept whole, with whatever it holds besides the sound', $list->getHeldSize()), static fn (): bool => false]];
		}
		if (!$list instanceof TRIFFList) {
			return [];
		}
		[$count, $bytes] = $this->cutWaveList($list, false);
		if ($count === 0 && $bytes === 0) {
			return [];
		}
		return ['wave list parts of unknown purpose' => [TPrivacyCategory::UnknownBlock, sprintf('%d chunk%s, %d bytes: not the sound or a run of silence', $count, $count === 1 ? '' : 's', $bytes), fn () => $this->cutWaveList($list, true)]];
	}

	/**
	 * Measures, and where asked cuts, what a wave list holds besides the sound
	 * ({@see findWaveListParts()}), going through it by its headers ({@see walkList()}): a
	 * chunk not of {@see WaveListChunks} goes, a run of silence is cut to its count, a pad
	 * byte is written as zero, a cut putting one where a chunk had none as well, since the
	 * chunk that showed it had none may go, and what follows the last chunk goes.  Measuring keeps
	 * nothing; a cut writes the list anew as the runs of it that stay, each copied once
	 * with what replaces the chunks between them, each chunk that stays with the header it
	 * had, so that it costs one copy of the list.  It is never read into chunks.
	 * @param TRIFFList $list The list.
	 * @param bool $cut Whether to cut, or only to measure.
	 * @return array{0: int, 1: int} How many chunks go or are cut, and how many bytes.
	 */
	protected function cutWaveList(TRIFFList $list, bool $cut): array
	{
		$payload = $list->getData();
		$bigEndian = $list->getIsBigEndian();
		$count = 0;
		$bytes = 0;
		$written = '';
		$from = 0;
		$chunks = $this->walkList($list, $payload);
		foreach ($chunks as [$type, $at, $held, $pad]) {
			if (!in_array($type, self::WaveListChunks, true)) {
				$count++;
				$bytes += $held;
				$kept = '';
			} elseif ($type === 'slnt' && $held > 4 && strspn($payload, "\0", $at + 12, $held - 4) < $held - 4) {
				$count++;
				$bytes += $held - 4;
				$kept = $type . static::RiffClass::packSize(4, $bigEndian) . substr($payload, $at + 8, 4);
			} elseif (($held & 1) && $pad !== "\0" && $at + 8 + $held < strlen($payload)) {
				$bytes += strlen($pad);   // one with no byte is given it, since what shows that there is none may go
				$kept = $cut ? substr($payload, $at, 8 + $held) . "\0" : '';
			} else {
				continue;
			}
			if ($cut) {
				$written .= substr($payload, $from, $at - $from) . $kept;
			}
			$from = $at + 8 + $held + strlen($pad);
		}
		$loose = $chunks->getReturn();
		$bytes += strspn($payload, "\0", $loose) < strlen($payload) - $loose ? strlen($payload) - $loose : 0;
		if ($cut) {
			$written .= substr($payload, $from, $loose - $from);
			unset($payload);
			$list->setData($written);
		}
		return [$count, $bytes];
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
		return $list === null ? 0 : $this->cutLists([$list], $keep);
	}

	/**
	 * Cuts chunks of lists to the bytes of each that are kept, and removes the ones of
	 * which none are, leaving the others the chunks they are.  The lists left with no
	 * chunk leave the file together, in one pass over its chunks however many there are.
	 * @param TRIFFList[] $lists The lists, of the file's.
	 * @param callable(TImageChunk): ?int $keep Says of a chunk how many of its bytes stay:
	 *   null for all of them, zero for none.
	 * @return int The number of chunks cut or removed.
	 */
	protected function cutLists(array $lists, callable $keep): int
	{
		$changed = 0;
		$emptied = [];
		foreach ($lists as $list) {
			$kept = [];
			$cut = 0;
			foreach ($list->getChunks() as $chunk) {
				$length = $keep($chunk);
				if ($length === null) {
					$kept[] = $chunk;
					continue;
				}
				$cut++;
				if ($length > 0) {
					$kept[] = new (static::ChunkClass)($chunk->getType(), $length, 0, substr($chunk->getData(), 0, $length));
				}
			}
			if ($cut === 0) {
				continue;
			}
			$changed += $cut;
			if ($kept === []) {
				$emptied[spl_object_id($list)] = true;
			} else {
				$list->setChunks($kept);
			}
		}
		if ($emptied !== []) {
			$this->_riff->setChunks(array_values(array_filter($this->_riff->getChunks(), static fn (TImageChunk $chunk): bool => !isset($emptied[spl_object_id($chunk)]))));
		}
		if ($changed > 0) {
			$this->readAttributes();
		}
		return $changed;
	}

	/**
	 * Lists the chunks of the file that {@see MetadataClass} reads, every copy of each, in
	 * the order of the file.
	 * @return array<int, TImageChunk> The chunks.
	 */
	protected function findCarrierChunks(): array
	{
		return array_values(array_filter($this->_riff->getChunks(), fn (TImageChunk $chunk): bool => !$chunk instanceof TRIFFList && static::MetadataClass::isReadType($chunk->getType()) && !$this->isUnwritable($chunk)));
	}

	/**
	 * Tells whether a chunk is one a scrub could not write cleaned ({@see clearCarrier()})
	 * and still holds the bytes it held then.
	 * @param TImageChunk $chunk The chunk.
	 * @return bool Whether it is an unread carrier for that reason ({@see UnwritableCarrier}).
	 */
	protected function isUnwritable(TImageChunk $chunk): bool
	{
		return ($this->_unwritable[$chunk] ?? null) === $chunk->getData();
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
	 * Reads a chunk of {@see CarrierChunks} by its layout, against a part allowance of its
	 * own, so that a chunk reads the same whatever was done to the others.  What it reads
	 * as is held until another chunk is read: the documents and tags of a file are held
	 * one at a time, each let go before the next is read, and a report followed by a scrub
	 * of one chunk reads it once.
	 * @param TImageChunk $chunk The chunk.
	 * @return ?TWAVEMetadata What it holds, or null where it does not read.
	 */
	protected function readCarrier(TImageChunk $chunk): ?TWAVEMetadata
	{
		$data = $chunk->getData();
		$ceilings = static::MetadataClass::getCeilings($this->_held);
		if ($this->_open !== null && $this->_open[0] === $chunk && $this->_open[1] === $data && $this->_open[2] === $ceilings) {
			return $this->_open[3];
		}
		$this->_open = null;
		$metadata = static::MetadataClass::read($chunk->getType(), $data, $this->_held, $this->_riff->getIsBigEndian());
		$this->_open = $metadata === null ? null : [$chunk, $data, $ceilings, $metadata];
		return $metadata;
	}

	/**
	 * Judges a chunk of {@see CarrierChunks}: whether it reads as its layout, and what it
	 * holds that is not read, its attached pictures' included ({@see readCarrier()}).  The
	 * judgement is kept until its bytes or the ceilings it was made within change
	 * ({@see TWAVEMetadata::getCeilings()}), so that a report and a scrub judge it once
	 * between them, and a chunk that did not read is read again once a ceiling is raised.
	 * @param TImageChunk $chunk The chunk.
	 * @return array{0: bool, 1: array<string, array{0: int, 1: int, 2: int, 3: string}>, 2: array<string, array{0: int, 1: string[]}>}
	 *   Whether it reads, what it holds unread ({@see TWAVEMetadata::getUnread()}), and what
	 *   its pictures do ({@see TWAVEMetadata::getPictureUnread()}).
	 */
	protected function judgeCarrier(TImageChunk $chunk): array
	{
		$data = $chunk->getData();
		$ceilings = static::MetadataClass::getCeilings($this->_held);
		[$judged, $within, $reads, $unread, $pictures] = $this->_carriers[$chunk] ?? [null, null, false, [], []];
		if ($judged !== $data || $within !== $ceilings) {
			$metadata = $this->readCarrier($chunk);
			[$reads, [$unread, $pictures]] = [$metadata !== null, $metadata?->getUnreadWithPictures() ?? [[], []]];
			$this->_carriers[$chunk] = [$data, $ceilings, $reads, $unread, $pictures];
		}
		return [$reads, $unread, $pictures];
	}

	/**
	 * Removes fields of a chunk of {@see CarrierChunks} where it lies, and writes the chunk
	 * with what is left ({@see readCarrier()}); one judged not to read is not read again.
	 * A document that would not be written as XML that reads is kept as it was read, and
	 * nothing is counted removed from it: written, the next reading found a chunk that
	 * did not read, and a full scrub removed it with every field it keeps.  Kept, it holds
	 * the fields of the categories asked for, so it is from then on an unread carrier
	 * ({@see UnwritableCarrier}), reported and removed whole by a scrub of
	 * {@see TPrivacyCategory::UnreadCarrier}, and not read for its fields again.
	 * @param TImageChunk $chunk The chunk.
	 * @param int $types The {@see TPrivacyCategory} flags.
	 * @param ?string $name The name of the parts to remove, as {@see TWAVEMetadata::getUnread()}
	 *   gives them; null for every part of those flags.
	 * @return int How many fields and parts were removed.
	 */
	protected function clearCarrier(TImageChunk $chunk, int $types, ?string $name = null): int
	{
		$metadata = $this->judgeCarrier($chunk)[0] ? $this->readCarrier($chunk) : null;
		$count = $metadata?->clear($types, $name) ?? 0;
		if ($metadata === null || $count === 0) {
			return $count;
		}
		$data = $metadata->toBinary();
		if ($data === null) {
			$this->_open = null;
			$this->_unwritable[$chunk] = $chunk->getData();
			return 0;
		}
		$chunk->setData($data);
		$this->_open = [$chunk, $data, static::MetadataClass::getCeilings($this->_held), $metadata];
		return $count;
	}

	/**
	 * Removes parts of the same name from chunks of {@see CarrierChunks}, each where it lies.
	 * @param TImageChunk[] $chunks The chunks.
	 * @param int $flag The {@see TPrivacyCategory::Unread} flag of the parts.
	 * @param string $name Their name, as {@see TWAVEMetadata::getUnread()} or
	 *   {@see TWAVEMetadata::getPictureUnread()} gives it.
	 * @return bool Whether any were removed: none are from a chunk kept as it was read
	 *   ({@see clearCarrier()}).
	 */
	protected function clearCarriers(array $chunks, int $flag, string $name): bool
	{
		$removed = 0;
		foreach ($chunks as $chunk) {
			$removed += $this->clearCarrier($chunk, $flag, $name);
		}
		return $removed > 0;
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
			[, $unread, $held] = $this->judgeCarrier($chunk);
			foreach ($unread as $name => [$flag, $count, $bytes, $what]) {
				$kinds[$name] ??= [$flag, $what, 0, 0, []];
				$kinds[$name][2] += $count;
				$kinds[$name][3] += $bytes;
				$kinds[$name][4][] = $chunk;
			}
			foreach ($held as $name => [$flag, $what]) {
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
				$this->cutLists(array_values($lists), static fn (TImageChunk $label): ?int => static::MetadataClass::labelCategory($label) === $flag ? 0 : null);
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
