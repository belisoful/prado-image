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
use Prado\IO\Image\TRIFF;
use Prado\IO\Image\TRIFFList;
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
 * $audio->save('SND00001.WAV');
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TEXIFAudio extends TComponent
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
		return new static($riff);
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
	 * @return ?string The comment text, or null when absent.
	 */
	public function getUserComment(): ?string
	{
		$value = $this->_attributes[self::UserCommentChunk] ?? null;
		return $value === null ? null : TEXIFTags::decodeCodedString($value);
	}

	/**
	 * Sets (or removes, when null) the user comment, prefixing the character code
	 * (ASCII when the text is plain, UNICODE otherwise).  The comment itself is not
	 * NUL-terminated, per the spec.
	 * @param ?string $value The comment text, or null to remove the chunk.
	 * @param ?string $charset The character code to force ('ASCII', 'UNICODE', 'JIS'),
	 *   or null to choose by content.
	 */
	public function setUserComment(?string $value, ?string $charset = null): void
	{
		$this->setAttribute(self::UserCommentChunk, $value === null ? null : TEXIFTags::encodeCodedString($value, $charset));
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

	/**
	 * Writes the rebuilt WAVE file to disk.  An existing file is replaced whole or left as
	 * it was; see {@see writeFile()}.
	 * @param string $path The destination path.
	 * @throws TIOException When the file cannot be written.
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
