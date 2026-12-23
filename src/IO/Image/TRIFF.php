<?php

/**
 * TRIFF class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\TStream;
use Prado\IO\Util\TStreamHelper;
use Prado\Prado;
use Prado\TComponent;
use Psr\Http\Message\StreamInterface;

/**
 * TRIFF class.
 *
 * Reads a Resource Interchange File Format container (used by WAV, AVI, and WebP).  A
 * RIFF file is the literal `RIFF`, a little-endian 32-bit size, a four-character form
 * type (such as `WEBP`), then a sequence of chunks, each a four-character id, a
 * little-endian 32-bit size, and a payload padded to an even length.
 *
 * Three variants of that header exist and all are read and written back as they were found:
 *
 * - **`RIFX`** is the same grammar with **every size big-endian**.  The byte order is carried
 *   into nested lists, so a `RIFX` file rewrites correctly at any depth.
 * - **`RF64`** (EBU Tech 3306) and **`BW64`** (ITU-R BS.2088, the same structure under its
 *   later name) carry files past four gigabytes: the container size is the sentinel
 *   `0xFFFFFFFF` and the real 64-bit sizes live in a leading `ds64` chunk — one field for the
 *   container, one for `data`, and a table for any other chunk.  A chunk whose stored size is
 *   the sentinel takes its real size from there, and a rewrite updates `ds64` to match what
 *   it actually wrote.
 *
 * It exposes the {@see getFormType() form type} and the {@see getChunks() chunks};
 * {@see TWebP} builds on it to read WebP dimensions.
 *
 * A `LIST` chunk holds a four-character list type and a nested chunk sequence in the same
 * grammar, so the walk recurses: a list is read as a {@see TRIFFList}, which is a chunk to
 * this container and a chunk collection in its own right.  The nesting is what AVI's
 * `LIST hdrl`/`LIST INFO` and Exif WAVE's `LIST exif` are made of.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TRIFF extends TComponent
{
	use TStreamIOTrait;

	/**
	 * @var class-string<TImageChunk> The class created for chunks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ChunkClass = TImageChunk::class;

	/**
	 * @var class-string<TRIFFList> The class created for RIFF lists.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ListClass = TRIFFList::class;

	/** The container signatures this class reads; the first is the ordinary one. */
	public const Signatures = [
		TRIFFChunkType::Riff,
		TRIFFChunkType::Rifx,
		TRIFFChunkType::Rf64,
		TRIFFChunkType::Bw64,
	];

	/**
	 * @var string[] The form types of the further RIFF chunks that continue the first, as the
	 *   segments of an OpenDML movie do.  One of these is known for what it is where the file
	 *   ends inside it, and after a run of zeros; a further chunk of any other form is an
	 *   appended file, and is looked for only where the one before it ends.
	 */
	public const ContinuingForms = [TRIFFChunkType::OpenDmlSegment];

	/** The most zeros a segment of {@see ContinuingForms} is looked for after: the padding a writer aligns one with. */
	public const MaxSegmentPadding = 65536;

	/**
	 * @var string[] The ids the formats of this container define, but for those of the media
	 *   of a movie ({@see MediaChunk}): where a byte that is not zero follows an odd payload,
	 *   only one of these says that it is the first of the next chunk ({@see readPad()}).
	 */
	public const KnownIds = [
		TRIFFChunkType::Riff, TRIFFChunkType::Rifx, TRIFFChunkType::Rf64, TRIFFChunkType::Bw64, TRIFFChunkType::RiffList,
		TRIFFChunkType::Junk, 'junk', 'PAD ', 'pad ', 'FLLR', TRIFFChunkType::XmpRiff,
		'fmt ', TRIFFChunkType::WaveData, 'fact', 'cue ', 'smpl', 'inst', 'chna', 'slnt',
		'bext', 'iXML', 'axml', 'cart', 'id3 ', 'ID3 ', 'labl', 'note', 'ltxt', 'file',
		TRIFFChunkType::AviHeader, TRIFFChunkType::StreamHeader, TRIFFChunkType::StreamFormat, TRIFFChunkType::StreamData, 'strn', 'vprp', 'dmlh',
		TRIFFChunkType::OpenDmlIndex, TRIFFChunkType::Index, TRIFFChunkType::DigitizationTime,
		TRIFFChunkType::Vp8, TRIFFChunkType::Vp8Lossless, TRIFFChunkType::Vp8Extended, TRIFFChunkType::Alpha, TRIFFChunkType::Animation, TRIFFChunkType::AnimationFrame,
		TRIFFChunkType::ICCProfile, TRIFFChunkType::Exif, TRIFFChunkType::Xmp,
		'IARL', 'IART', 'ICOP', 'IENG', 'ITCH', 'ISRC', 'IPRD', 'ICMS', 'INAM', 'ICMT', 'IKEY', 'ISBJ', 'IGNR', 'IMED', 'ISRF',
		'ICRP', 'ILGT', 'ISHP', 'ICRD', 'ISMP', 'ISFT', 'IDIM', 'IDPI', 'ILNG', 'IPLT',
		'erel', 'eucm', 'ecor', 'emdl', 'etim', 'emnt', 'ever',
	];

	/** @var string The ids of the chunks of a movie's media: two characters for the stream and two for what the chunk is, or a standard index. */
	public const MediaChunk = '/\A(?:[0-9A-Fa-f:-I][0-9A-Fa-f](?:db|dc|pc|sb|wb|tx|ix)|ix[0-9A-Fa-f]{2})\z/';

	/** @var string What the bytes that pad chunks and are not zeros are called where they are reported. */
	public const PaddedName = 'pad bytes that are not zeros';

	/** The longest container, and the longest chunk, whose size four bytes state. */
	public const MaxSize = 0xFFFFFFFF;

	/** @var string The container signature, one of {@see Signatures}. */
	private string $_signature = TRIFFChunkType::Riff;

	/** @var string The four-character form type (e.g. 'WEBP', 'WAVE', 'AVI '). */
	private string $_formType = '';

	/** @var array<int, TImageChunk> The chunks in file order. */
	private array $_chunks = [];

	/** @var string The bytes of the container after its last whole chunk: fewer than the header of one, and counted in its size. */
	private string $_remainder = '';

	/** @var string|TSourceRange The whole RIFF chunks of one form type that follow the first, as the `AVIX` segments of an OpenDML movie do: held, or where a lazy read left them in its source. */
	private TSourceRange|string $_segments = '';

	/**
	 * @var ?TImageChunk The last chunk as it was read, where its length is odd and the
	 *   container ended on it with no byte to pad it ({@see findUnpadded()}).
	 */
	private ?TImageChunk $_unpadded = null;

	/**
	 * @var ?array{0: TImageChunk, 1: int, 2: int} The last chunk as it was read, where it
	 *   states more than the container holds of it ({@see statedLength()}): the chunk, the
	 *   size it states and the bytes it held.
	 */
	private ?array $_cutShort = null;

	/** @var ?int The size the container's header stated as it was read; null for one built here. */
	private ?int $_statedSize = null;

	/** @var ?int The length of the container's body as it was read; null for one built here. */
	private ?int $_readBody = null;

	/** @var ?string The form type of those, or null when none follows. */
	private ?string $_segmentForm = null;

	/** @var array<int, array{0: int, 1: int}> Where each of them lies: its place in {@see $_segments} and its whole length. */
	private array $_segmentPlaces = [];

	/** @var string|TSourceRange The bytes after all of that: held, or where a lazy read left them in its source. */
	private TSourceRange|string $_trailing = '';

	/** @var mixed The stream a lazy read left chunks in, which {@see streamTo()} does not write to; null for a container read whole. */
	private mixed $_source = null;

	/**
	 * @var array<int, true> The chunks whose headers state the sentinel in the write under
	 *   way, by object id, as {@see updateSize64()} found them.
	 */
	private array $_sentinelChunks = [];

	/** @var bool Whether the container's own header states the sentinel in the write under way. */
	private bool $_sentinelSize = false;

	/**
	 * @var array<int, TImageChunk> The chunks of a 64-bit container that were read stating
	 *   their own size in their header and not the sentinel, by object id: a file under four
	 *   gigabytes may be written so, and is written back so.
	 */
	private array $_plainChunks = [];

	/** @var bool Whether a 64-bit container was read stating its own size in its header. */
	private bool $_plainSize = false;

	/**
	 * @var array<int, true> The ids whose size in `ds64` was read as another than the chunk
	 *   has, which states its own in its header, by {@see sizeKey()}: no reader of the chunk
	 *   goes by that size, and it is written back as it was read.
	 */
	private array $_unusedSizes = [];

	/** @var array<int|string, int> The sizes the sentinels stand for in the write under way, by {@see sizeKey()}. */
	private array $_writtenSizes = [];

	/** @var int The number the ids of a `ds64` table are combined with ({@see sizeKey()}); zero until one is asked for. */
	private static int $_sizeSeed = 0;

	/**
	 * Copies the chunks with the container, and the lists among them with theirs, so that a
	 * change to either leaves the other as it was.  What the container knows of a chunk it
	 * was read with, it knows of the copy, and the lists of the copy have one part count of
	 * their own ({@see TRIFFList::joinPartCount()}).
	 */
	public function __clone()
	{
		parent::__clone();
		[$this->_chunks, $this->_unpadded, $this->_cutShort, $copies] = static::copyChunks($this->_chunks, $this->_unpadded, $this->_cutShort);
		$plain = [];
		foreach (array_intersect_key($copies, $this->_plainChunks) as $chunk) {
			$plain[spl_object_id($chunk)] = $chunk;
		}
		$this->_plainChunks = $plain;
		$this->_sentinelChunks = [];   // told anew by each write
		$count = null;
		foreach ($this->_chunks as $chunk) {
			if ($chunk instanceof TRIFFList) {
				$chunk->joinPartCount($count);
			}
		}
	}

	/**
	 * Copies the chunks of a container or a list for a copy of it, with what it knows of the
	 * last of them as it was read.
	 * @param array<int, TImageChunk> $chunks The chunks.
	 * @param ?TImageChunk $unpadded The one that ended the data with no pad byte, or null.
	 * @param ?array{0: TImageChunk, 1: int, 2: int} $cutShort The one that states more than there was, or null.
	 * @return array{0: array<int, TImageChunk>, 1: ?TImageChunk, 2: ?array{0: TImageChunk, 1: int, 2: int}, 3: array<int, TImageChunk>}
	 *   The copies in the places of the chunks; what was known, of the copy, or null where that
	 *   chunk is no longer among them; and the copies by the object id of the chunk each is of.
	 */
	public static function copyChunks(array $chunks, ?TImageChunk $unpadded, ?array $cutShort): array
	{
		$copies = [];
		foreach ($chunks as $place => $chunk) {
			$chunks[$place] = $copies[spl_object_id($chunk)] = clone $chunk;
		}
		if ($cutShort !== null) {
			$cutShort[0] = $copies[spl_object_id($cutShort[0])] ?? null;
		}
		return [
			$chunks,
			$unpadded === null ? null : $copies[spl_object_id($unpadded)] ?? null,
			isset($cutShort[0]) ? $cutShort : null,
			$copies,
		];
	}

	/**
	 * Creates a reader from a raw byte string.
	 * @param string $bytes The RIFF bytes.
	 * @throws TIOException When the bytes are longer than the
	 *   {@see TImageFile::getMaxFileSize() file ceiling}.
	 * @return static The parsed reader.
	 */
	public static function fromString(string $bytes): static
	{
		TImageFile::assertFileSize(strlen($bytes));
		$riff = Prado::createComponent(static::class);
		$riff->parse($bytes);
		return $riff;
	}

	/**
	 * Creates a reader from a PSR-7 stream or stream resource, reading it in full
	 * (a seekable stream is rewound first).
	 * @param mixed $stream The RIFF {@see StreamInterface} or PHP stream resource.
	 * @return static The parsed reader.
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
	 * Lazily reads a RIFF container from a seekable stream: every chunk header is read, but
	 * a chunk whose id is in {@see $deferTypes} keeps its bytes as a deferred range into the
	 * still-open source rather than loading them, so a container far larger than memory
	 * opens for a metadata edit.  Pair it with {@see streamTo()}; the source must stay open
	 * and seekable until then.
	 * A `LIST` may be deferred either by its bare id or by the qualified `LIST:<listType>`
	 * form, so AVI can stream its `LIST movi` past while still reading `LIST hdrl` and
	 * `LIST INFO`.  A deferred list stays an opaque {@see TImageChunk}; one that is read
	 * becomes a {@see TRIFFList} exactly as an eager parse would make it.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @param string[] $deferTypes The chunk ids to keep deferred (the large payloads), each a
	 *   four-character id or, for a list, the qualified `LIST:<listType>`.
	 * @throws TInvalidDataTypeException When the source is neither a stream nor a stream resource.
	 * @throws TIOException When the stream is not seekable, lacks a RIFF header, or fails.
	 * @return static The lazily parsed container.
	 */
	public static function fromStreamLazy(mixed $stream, array $deferTypes): static
	{
		if (static::isStreamResource($stream)) {
			$stream = TStream::fromResource($stream, false);
		}
		if (!$stream instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
		}
		return static::guardStream(static fn (): static => self::readLazily($stream, $deferTypes));
	}

	/**
	 * Reads a container lazily, as {@see fromStreamLazy()} describes.
	 * @param StreamInterface $stream The source.
	 * @param string[] $deferTypes The chunk ids to keep deferred.
	 * @throws TIOException When the stream is not seekable or lacks a RIFF header.
	 * @return static The lazily parsed container.
	 */
	private static function readLazily(StreamInterface $stream, array $deferTypes): static
	{
		if (!$stream->isSeekable()) {
			throw new TIOException('imagefile_stream_not_seekable', 'a RIFF container');
		}
		$binary = new TSourceReader($stream);
		$binary->seek(0);
		$header = TStreamHelper::copyToString($binary, 12);
		if (strlen($header) < 12 || !in_array(substr($header, 0, 4), self::Signatures, true)) {
			throw new TIOException('riff_invalid', 'missing RIFF header');
		}
		$riff = Prado::createComponent(static::class);
		$riff->_signature = substr($header, 0, 4);
		$riff->_formType = substr($header, 8, 4);
		$big = $riff->getIsBigEndian();
		$riff->_plainSize = self::unpackSize(substr($header, 4, 4), $big) !== TRIFFChunkType::Size64Sentinel;
		$count = 0;
		$kept = 0;
		$stated = 0;
		$held = 0;
		$length = TImageFile::sourceEnd($binary);
		$source = new TSourceRange($stream, 0, $length);
		$sizes64 = $riff->readSize64($source, $length, $count);
		$end = $riff->bodyEnd(substr($header, 4, 4), $sizes64, $length, $source, $whole);
		$binary->seek(12);
		while (true) {
			$start = $binary->tell();
			if ($start + 8 > $end) {
				break;   // no more chunks
			}
			$chunkHeader = $binary->readBytes(8);
			$id = substr($chunkHeader, 0, 4);
			$size = self::readSize($chunkHeader, $big, $sizes64);
			$plain = self::unpackSize(substr($chunkHeader, 4, 4), $big) !== TRIFFChunkType::Size64Sentinel && $riff->getIsSize64();
			// The size is the file's word.  What a chunk holds is what lies before the end of
			// the container, as the eager reader has it: a chunk that states more is cut
			// there, and nothing is counted, held or sought by a number no file backs.
			$room = $end - $start - 8;
			$held = min($size, $room);
			$stated = $size;
			$next = $start + 8 + $held;
			$pad = $held & 1 ? self::readPad(self::bytesAt($source, $next, min(9, $end - $next)), $end - $next, $whole, $big, $sizes64) : null;
			$slot = 8 + $held + strlen((string) $pad); // header + payload + even-length pad
			$binary->seek($start + 8);
			$isList = $id === TRIFFChunkType::RiffList && $held >= 4;
			$qualified = $isList ? $id . ':' . $binary->readBytes(4) : $id;
			if ($isList) {
				$binary->seek($start + 8); // the list type was only peeked at
			}
			$deferred = in_array($id, $deferTypes, true) || ($isList && in_array($qualified, $deferTypes, true));
			if (!$deferred) {
				TImageFile::assertHeldSize($kept += $held);   // before it is read
			}
			// Counted against what is held and not the length of the source: a chunk left
			// there costs its record and nothing more, however long it is.
			TImageFile::assertPartCount(++$count, $kept, $length);
			if ($deferred) {
				$riff->_chunks[] = static::ChunkClass::deferred($id, $held, $start + 8, new TSourceRange($stream, $start, $slot));
			} else {
				$payload = $binary->readBytes($held);
				$chunk = $isList
					? new (static::ListClass)($id, $size, $start + 8, $payload, 0, $big)
					: new (static::ChunkClass)($id, $size, $start + 8, $payload);
				if ($chunk instanceof TRIFFList) {
					$chunk->sharePartCount($count, $kept, $length);
				}
				$riff->_chunks[] = $chunk;
			}
			$last = end($riff->_chunks);
			$last->setPad($pad);
			if ($plain) {
				$riff->_plainChunks[spl_object_id($last)] = $last;
			}
			$binary->seek($start + $slot);
		}
		// What follows the last whole chunk: the few bytes the container counts as its own,
		// then what stays in the source and is copied from there -- the RIFF chunks that
		// follow the container, and the rest.
		$riff->_remainder = $start < $end ? $binary->readBytes($end - $start) : '';
		$riff->_unpadded = self::findUnpadded($riff->_chunks, $end);
		$riff->_cutShort = $riff->_chunks !== [] && $stated > $held ? [end($riff->_chunks), $stated, $held] : null;
		$riff->noteStatedSize(substr($header, 4, 4), $end);
		$riff->noteUnusedSizes($sizes64);
		$from = max($start, $end);
		$at = $riff->findSegments($source, $from, $length, $count, $kept);
		$riff->_segments = $at > $from ? new TSourceRange($stream, $from, $at - $from) : '';
		$riff->_trailing = $length > $at ? new TSourceRange($stream, $at, $length - $at) : '';
		$riff->_held = $kept;
		$riff->_source = $stream;
		return $riff;
	}

	/**
	 * Creates a reader from a file path.
	 * @param string $path The file path.
	 * @throws TIOException When the file cannot be read.
	 * @return static The parsed reader.
	 */
	public static function fromFile(string $path): static
	{
		return static::fromString(static::readFile($path));
	}

	/**
	 * Packs a chunk size in the container's byte order.  A size past what the four bytes
	 * state is refused: packed, it was the size less 4 GiB, and the file it was written to
	 * ended for every reader where its media had begun.
	 * @param int $size The size.
	 * @param bool $bigEndian Whether the container is `RIFX`.
	 * @throws TIOException When the size is past {@see MaxSize}.
	 * @return string The four packed bytes.
	 */
	public static function packSize(int $size, bool $bigEndian): string
	{
		if ($size > self::MaxSize) {
			throw new TIOException('riff_size_too_large', (string) self::MaxSize, (string) $size);
		}
		return pack($bigEndian ? 'N' : 'V', $size);
	}

	/**
	 * Reads a chunk size in the container's byte order.
	 * @param string $bytes The four packed bytes.
	 * @param bool $bigEndian Whether the container is `RIFX`.
	 * @return int The size.
	 */
	public static function unpackSize(string $bytes, bool $bigEndian): int
	{
		return (int) unpack($bigEndian ? 'N' : 'V', str_pad($bytes, 4, "\0"))[1];
	}

	/**
	 * Returns the container signature: `RIFF`, the big-endian `RIFX`, or the 64-bit `RF64`
	 * or `BW64`.
	 * @return string The signature.
	 */
	public function getSignature(): string
	{
		return $this->_signature;
	}

	/**
	 * Sets the container signature, which decides the byte order and whether sizes may be
	 * carried in a `ds64` chunk.  The order goes down to every list, whatever its depth
	 * ({@see TRIFFList::setIsBigEndian()}): only the sizes are turned round, and what the
	 * chunks hold is the format's.  What cannot be turned round -- a list a lazy read left in
	 * its source, one that lies deeper than lists are read -- refuses the change, and so do
	 * further RIFF chunks ({@see getSegmentForm()}), which belong to the container by the
	 * signature they share with it.
	 * @param string $value One of {@see Signatures}.
	 * @throws TIOException When the signature is not one this class writes, when the lists of
	 *   the container hold more chunks than their ceiling allows, and when it holds what
	 *   cannot be written under the signature, before anything is changed.
	 */
	public function setSignature(string $value): void
	{
		if (!in_array($value, self::Signatures, true)) {
			throw new TIOException('riff_invalid', 'unknown container signature ' . $value);
		}
		if ($value !== $this->_signature && $this->_segmentForm !== null) {
			throw new TIOException('riff_segments_signature');
		}
		$big = $value === TRIFFChunkType::Rifx;
		if ($big !== $this->getIsBigEndian()) {
			$lists = static::ListClass::findNested($this->_chunks);
			foreach ($lists as $list) {
				$list->setIsBigEndian($big);
			}
		}
		$this->_signature = $value;
	}

	/**
	 * Indicates whether the container's sizes are big-endian, which only `RIFX` makes them.
	 * @return bool Whether the sizes are big-endian.
	 */
	public function getIsBigEndian(): bool
	{
		return $this->_signature === TRIFFChunkType::Rifx;
	}

	/**
	 * Indicates whether the container carries its real sizes in a `ds64` chunk, which the
	 * 64-bit signatures do.
	 * @return bool Whether the container is a 64-bit one.
	 */
	public function getIsSize64(): bool
	{
		return $this->_signature === TRIFFChunkType::Rf64 || $this->_signature === TRIFFChunkType::Bw64;
	}

	/**
	 * Returns the four-character form type.
	 * @return string The form type (e.g. 'WEBP').
	 */
	public function getFormType(): string
	{
		return $this->_formType;
	}

	/**
	 * Returns all chunks in file order.
	 * @return array<int, TImageChunk> The chunks.
	 */
	public function getChunks(): array
	{
		return $this->_chunks;
	}

	/** @var ?int How many bytes of chunks a lazy read holds of its source; null for a container read whole. */
	private ?int $_held = null;

	/**
	 * Tells how many bytes of chunks a lazy read holds of its source: what a carrier of
	 * the file is opened beside.
	 * @return ?int The bytes held; null for a container that was read whole, which holds all of it.
	 */
	public function getHeldSize(): ?int
	{
		return $this->_held;
	}

	/**
	 * Tells how many bytes of the container a lazy read left in its source: what composing
	 * it as one string would read.
	 * @return int The payload bytes of the chunks that were not read, and what follows the
	 *   container where that was left in the source too.
	 */
	public function getDeferredSize(): int
	{
		$deferred = 0;
		foreach ($this->_chunks as $chunk) {
			if ($chunk->getDeferredRange() !== null) {
				$deferred += $chunk->getHeldSize();
			}
		}
		foreach ([$this->_segments, $this->_trailing] as $rest) {
			$deferred += is_string($rest) ? 0 : $rest->getLength();
		}
		return $deferred;
	}

	/**
	 * Replaces the chunks wholesale, for a caller that rearranges them itself (AVI places a
	 * metadata chunk by index, to hold the media list where it is).
	 * @param array<int, TImageChunk> $value The chunks in file order.
	 * @throws TInvalidDataTypeException When a value of the list is not a chunk.
	 */
	public function setChunks(array $value): void
	{
		self::assertChunks($value);
		$this->_chunks = array_values($value);
	}

	/**
	 * Returns the bytes the container counts as its own after its last chunk that are no
	 * whole chunk.  They are written back after the chunks.
	 * @return string The bytes; empty for a container that ends with its last chunk.
	 */
	public function getRemainder(): string
	{
		return $this->_remainder;
	}

	/**
	 * Sets the bytes the container counts as its own after its last chunk.
	 * @param string $value The bytes.
	 */
	public function setRemainder(string $value): void
	{
		$this->_remainder = $value;
	}

	/**
	 * Refuses a list that holds anything but chunks: one that was taken could not be
	 * written, and the file it was set on was then no file at all.
	 * @param array<mixed> $chunks What was given as a list of chunks.
	 * @throws TInvalidDataTypeException When a value of the list is not a chunk.
	 */
	public static function assertChunks(array $chunks): void
	{
		foreach ($chunks as $chunk) {
			if (!$chunk instanceof TImageChunk) {
				throw new TInvalidDataTypeException('riff_chunk_invalid', get_debug_type($chunk));
			}
		}
	}

	/**
	 * Returns the first chunk of a given id.
	 * @param string $id The four-character chunk id (e.g. 'VP8 ', 'VP8L').
	 * @return ?TImageChunk The chunk, or null when absent.
	 */
	public function getChunk(string $id): ?TImageChunk
	{
		foreach ($this->getChunks() as $chunk) {
			if ($chunk->getType() === $id) {
				return $chunk;
			}
		}
		return null;
	}

	/**
	 * Returns the first `LIST` chunk of a given list type (e.g. 'INFO', 'hdrl', 'exif').
	 * @param string $listType The four-character list type.
	 * @return ?TRIFFList The list, or null when absent.
	 */
	public function getList(string $listType): ?TRIFFList
	{
		foreach ($this->getChunks() as $chunk) {
			if ($chunk instanceof TRIFFList && $chunk->getListType() === $listType) {
				return $chunk;
			}
		}
		return null;
	}

	/**
	 * Sets the four-character form type (e.g. 'WAVE', 'WEBP').
	 * @param string $value The form type.
	 */
	public function setFormType(string $value): void
	{
		$this->_formType = substr(str_pad($value, 4), 0, 4);
	}

	/**
	 * Stores a chunk: replaces the first chunk with the same id, or appends.
	 * @param TImageChunk $chunk The chunk.
	 */
	public function setChunk(TImageChunk $chunk): void
	{
		// No ordering: a plain RIFF form places its chunks freely.  The formats whose
		// order is normative pass one to {@see setChunkInOrder()}.
		$this->setChunkInOrder($chunk, []);
	}

	/**
	 * Appends a chunk, even when one of the same id is present.
	 * @param TImageChunk $chunk The chunk.
	 */
	public function addChunk(TImageChunk $chunk): void
	{
		$this->_chunks[] = $chunk;
	}

	/**
	 * Inserts a chunk before every other, for the formats whose header chunk must lead.
	 * @param TImageChunk $chunk The chunk.
	 */
	public function prependChunk(TImageChunk $chunk): void
	{
		array_unshift($this->_chunks, $chunk);
	}

	/**
	 * Inserts a chunk at a position, for the formats whose chunk order is normative.
	 * @param TImageChunk $chunk The chunk.
	 * @param int $index The position; clamped to the chunk count, so a large index appends.
	 */
	public function insertChunk(TImageChunk $chunk, int $index): void
	{
		array_splice($this->_chunks, max(0, min($index, count($this->_chunks))), 0, [$chunk]);
	}

	/**
	 * Stores a chunk in the position a canonical ordering gives it: an existing chunk of
	 * the same id is replaced in place, otherwise the chunk is inserted before the first
	 * chunk that must follow it.  An id absent from the ordering is appended.
	 * @param TImageChunk $chunk The chunk.
	 * @param string[] $order The chunk ids in the order the format requires.
	 */
	public function setChunkInOrder(TImageChunk $chunk, array $order): void
	{
		foreach ($this->_chunks as $i => $existing) {
			if ($existing->getType() === $chunk->getType()) {
				$this->_chunks[$i] = $chunk;
				return;
			}
		}
		$rank = array_search($chunk->getType(), $order, true);
		if ($rank === false) {
			$this->_chunks[] = $chunk;
			return;
		}
		foreach ($this->_chunks as $i => $existing) {
			$existingRank = array_search($existing->getType(), $order, true);
			if ($existingRank === false || $existingRank > $rank) {
				$this->insertChunk($chunk, $i);
				return;
			}
		}
		$this->_chunks[] = $chunk;
	}

	/**
	 * Removes every chunk with an id.
	 * @param string $id The four-character chunk id.
	 * @return bool Whether a chunk was removed.
	 */
	public function removeChunk(string $id): bool
	{
		$before = count($this->_chunks);
		$this->_chunks = array_values(array_filter($this->_chunks, fn ($c) => $c->getType() !== $id));
		return count($this->_chunks) !== $before;
	}

	/**
	 * Works out what stands around the payloads of the container as it is written: its own
	 * header, the header of each chunk and what pads it.  Both writers go by it, and it is
	 * made whole before either writes a byte, so a size that cannot be stated refuses the
	 * write and not the rest of it.
	 * @throws TIOException When the container or a chunk of it is longer than its size
	 *   can state.
	 * @return array{0: array<int|string, string>, 1: array<int, string>} The headers, the
	 *   container's own under the empty string and each chunk's under its place; and what
	 *   pads each chunk, by its place.
	 */
	private function layOut(): array
	{
		$big = $this->getIsBigEndian();
		$this->updateSize64();
		$headers = [];
		$pads = $this->layPads();
		$length = strlen($this->_formType) + strlen($this->_remainder);
		foreach ($this->_chunks as $i => $chunk) {
			$held = $chunk->getHeldSize();
			$headers[$i] = $chunk->getType() . self::packSize($this->storedSize($chunk, $held), $big);
			$length += 8 + $held + strlen($pads[$i]);
		}
		$headers[''] = $this->_signature . self::packSize($this->storedSize(null, $length), $big) . $this->_formType;
		return [$headers, $pads];
	}

	/**
	 * Works out what pads each chunk of the container ({@see padsOf()}), by the sizes
	 * {@see updateSize64()} settled.
	 * @return array<int, string> The byte that pads each, or '', by its place.
	 */
	private function layPads(): array
	{
		$held = array_map(static fn (TImageChunk $chunk): int => $chunk->getHeldSize(), $this->_chunks);
		$stated = array_map($this->storedSize(...), $this->_chunks, $held);
		return self::padsOf($this->_chunks, $held, $stated, $this->_unpadded, $this->_remainder, $this->isFollowed(), $this->getIsBigEndian(), $this->_writtenSizes);
	}

	/**
	 * Tells whether bytes that are no chunk follow the last chunk of the container at once:
	 * its own, or, where no further RIFF chunk does, those of an appended file.
	 * @return bool Whether they do.
	 */
	private function isFollowed(): bool
	{
		return $this->_remainder !== '' || ($this->_segmentForm === null && $this->getTrailingLength() > 0);
	}

	/**
	 * Rebuilds the RIFF container from its form type and chunks.
	 * @throws TIOException When the container or a chunk of it is longer than its size
	 *   can state.
	 * @return string The composed RIFF bytes.
	 */
	public function toBinary(): string
	{
		[$headers, $pads] = $this->layOut();
		// Gathered and joined once, so no chunk is copied to its header and again to the file.
		$parts = [$headers['']];
		foreach ($this->_chunks as $i => $chunk) {
			$parts[] = $headers[$i];
			// A list hands back its pieces as they are held, so that no list is composed
			// into a string of its own before the file is: each such string was one more
			// copy of everything the list holds.
			foreach (self::payloadParts($chunk) as $part) {
				$parts[] = $part;
			}
			$parts[] = $pads[$i];   // pad to an even length
		}
		// What the file held past its last chunk goes back where it stood: the bytes the
		// container counted as its own, the RIFF chunks that follow it, and the rest.
		$parts[] = $this->_remainder;
		$parts[] = is_string($this->_segments) ? $this->_segments : $this->_segments->read();
		$parts[] = is_string($this->_trailing) ? $this->_trailing : $this->_trailing->read();
		return implode('', $parts);
	}

	/**
	 * Writes the container to a target, copying each deferred chunk straight from the source
	 * in bounded memory and rebuilding every other (loaded or edited) chunk, so a container
	 * opened with {@see fromStreamLazy()} is rewritten without holding its large payloads.
	 * The RIFF size header is computed from the chunk sizes, deferred included.  The target
	 * is not the source the chunks are copied from ({@see TStreamIOTrait::assertNotSource()}).
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TInvalidDataValueException When the target is the source of a lazy read.
	 * @throws TIOException When the target stops accepting bytes, or, before anything is
	 *   written, when the container or a chunk of it is longer than its size can state.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		if (static::isStreamResource($target)) {
			$target = TStream::fromResource($target, false);
		}
		if (!$target instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
		}
		static::assertNotSource($target, $this->_source);
		return static::guardStream(function () use ($target): int {
			[$headers, $pads] = $this->layOut();
			$written = static::writeBytes($target, $headers['']);
			foreach ($this->_chunks as $i => $chunk) {
				$written += static::writeBytes($target, $headers[$i]);
				$range = $chunk->getDeferredRange();
				if ($range !== null) {
					// The payload is copied from the source under a header written here: the
					// one in the source may state more than the file held, and the byte that
					// pads the chunk is written and not copied, since the source may lack it.
					$written += $range->slice(8, $chunk->getHeldSize())->writeTo($target);
				} else {
					foreach (self::payloadParts($chunk) as $part) {
						$written += static::writeBytes($target, $part);
					}
				}
				$written += static::writeBytes($target, $pads[$i]);
			}
			$written += static::writeBytes($target, $this->_remainder);
			foreach ([$this->_segments, $this->_trailing] as $rest) {
				$written += is_string($rest) ? static::writeBytes($target, $rest) : $rest->writeTo($target);
			}
			return $written;
		});
	}

	/**
	 * Returns the payload of a chunk as the pieces it is held in: a list's are its own
	 * ({@see TRIFFList::toParts()}), and any other chunk's is its bytes.
	 * @param TImageChunk $chunk The chunk, which is not left in its source.
	 * @return array<int, string> The pieces, in order.
	 */
	protected static function payloadParts(TImageChunk $chunk): array
	{
		return $chunk instanceof TRIFFList ? $chunk->toParts() : [$chunk->getData()];
	}

	/**
	 * Walks the RIFF header and chunk list.
	 * @param string $bytes The RIFF bytes.
	 * @throws TIOException When the bytes lack a RIFF header.
	 */
	protected function parse(string $bytes): void
	{
		$len = strlen($bytes);
		if ($len < 12 || !in_array(substr($bytes, 0, 4), self::Signatures, true)) {
			throw new TIOException('riff_invalid', 'missing RIFF header');
		}
		$this->_signature = substr($bytes, 0, 4);
		$this->_formType = substr($bytes, 8, 4);
		$count = 0;
		$total = $len;
		$sizes64 = $this->readSize64($bytes, $len, $count);
		// The container ends where its size says, and not where the file does.  What lies
		// past that is kept as it is: read as chunks of the container, an appended file was
		// rewritten under sizes it never stated, the further segments of an OpenDML movie
		// were chunks of no known purpose, and what was no whole chunk was dropped.
		$end = $this->bodyEnd(substr($bytes, 4, 4), $sizes64, $len, $bytes, $whole);
		[$this->_chunks, $this->_remainder, $this->_cutShort] = self::parseChunks($bytes, 12, $end, 0, 0, $this->getIsBigEndian(), $sizes64, $count, $total, null, $whole);
		$this->_unpadded = self::findUnpadded($this->_chunks, $end);
		$this->noteStatedSize(substr($bytes, 4, 4), $end);
		$big = $this->getIsBigEndian();
		$this->_plainSize = self::unpackSize(substr($bytes, 4, 4), $big) !== TRIFFChunkType::Size64Sentinel;
		foreach ($this->getIsSize64() ? $this->_chunks : [] as $chunk) {
			if (self::unpackSize(substr($bytes, $chunk->getOffset() - 4, 4), $big) !== TRIFFChunkType::Size64Sentinel) {
				$this->_plainChunks[spl_object_id($chunk)] = $chunk;
			}
		}
		$this->noteUnusedSizes($sizes64);
		$at = $this->findSegments($bytes, $end, $len, $count, $total);
		$this->_segments = substr($bytes, $end, $at - $end);
		$this->_trailing = substr($bytes, $at);
	}

	/**
	 * Works out where the container ends: eight bytes of header and the size it states,
	 * with the byte that pads an odd one.  A size that reaches past the end of the file,
	 * or is too small to hold the form type -- or, in a 64-bit file, its size table
	 * ({@see readSize64Chunk()}) -- says nothing, and the container then runs to the end
	 * of the file.  An odd size is not padded where a further RIFF chunk begins at once.
	 * @param string $stored The four bytes of the size, as stored.
	 * @param array<int|string, int> $sizes64 The real sizes of a 64-bit container, from its `ds64` chunk.
	 * @param int $length The length of the file.
	 * @param string|TSourceRange $bytes The file: its bytes, or where they lie in a source.
	 * @param ?bool $whole Whether the size says where the container ends, by reference: where
	 *   it does not, the file may have been cut off ({@see readPad()}).
	 * @return int The offset the container ends at.
	 */
	protected function bodyEnd(string $stored, array $sizes64, int $length, TSourceRange|string $bytes, ?bool &$whole = null): int
	{
		$size = self::unpackSize($stored, $this->getIsBigEndian());
		if ($size === TRIFFChunkType::Size64Sentinel) {
			$size = $sizes64[''] ?? $size;
		}
		$whole = $size >= 4 && $size <= $length - 8;
		return $whole ? $this->paddedEnd($bytes, 0, 8 + $size, $length) : $length;
	}

	/**
	 * Tells where a RIFF chunk ends: past the byte that pads an odd length, or at its last
	 * byte where another begins at once ({@see readPad()}).
	 * @param string|TSourceRange $bytes The file.
	 * @param int $start Where the chunk starts.
	 * @param int $whole Its length, header and all, without that byte.
	 * @param int $length The length of the file.
	 * @return int Where the chunk ends.
	 */
	private function paddedEnd(TSourceRange|string $bytes, int $start, int $whole, int $length): int
	{
		$end = $start + $whole;
		return $end + ($whole & 1 ? strlen(self::readPad(self::bytesAt($bytes, $end, min(9, $length - $end)), $length - $end, true, $this->getIsBigEndian())) : 0);
	}

	/**
	 * Notes the size the container's header states and the length of the body it was read
	 * with.  A size that says nothing ({@see bodyEnd()}) -- one past the end of the file, one
	 * too small for the form type, an odd one the bytes do not pad -- is the file's own, and
	 * a write that leaves the body the length it was read with writes it back as it was
	 * ({@see storedSize()}): a file that was only read is written as the bytes it was read
	 * from.  A write that changes the length states the length it writes.
	 * @param string $stored The four bytes of the size, as stored.
	 * @param int $end Where the container was found to end.
	 */
	protected function noteStatedSize(string $stored, int $end): void
	{
		$this->_statedSize = self::unpackSize($stored, $this->getIsBigEndian());
		$this->_readBody = $end - 8;
	}

	/**
	 * Finds the RIFF chunks that follow the first ({@see getSegmentForm()}) and notes where
	 * each lies.  One of {@see ContinuingForms} may stand after zeros, and be the last of a
	 * file that ends inside it, as a recording that was cut off does: taken for trailing
	 * data, the rest of the movie was removed by a scrub and moved by an edit.
	 * @param string|TSourceRange $bytes The file: its bytes, or where they lie in a source.
	 * @param int $from Where the container ends.
	 * @param int $length The length of the file.
	 * @param int $count The parts counted so far, by reference.
	 * @param int $held The bytes that are held of the file.
	 * @throws TIOException When there are more than the part ceiling allows.
	 * @return int Where the last of them ends, or the container where none follows.
	 */
	private function findSegments(TSourceRange|string $bytes, int $from, int $length, int &$count, int $held): int
	{
		$at = $from;
		while ($at + 12 <= $length) {
			$start = $at;
			$header = self::bytesAt($bytes, $start, 12);
			if ($header[0] === "\0") {
				$start += self::zerosAt($bytes, $start);
				$header = self::bytesAt($bytes, $start, 12);
			}
			$segment = $this->readSegmentHeader($header, $length - $start);
			if ($segment === null || ($start > $at && !in_array($segment[0], self::ContinuingForms, true))) {
				break;
			}
			TImageFile::assertPartCount(++$count, $held, $length);
			$this->_segmentForm = $segment[0];
			$at = $this->paddedEnd($bytes, $start, $segment[1], $length);
			$this->_segmentPlaces[] = [$start - $from, $at - $start];
		}
		return $at;
	}

	/**
	 * Counts the zeros at a place, up to {@see MaxSegmentPadding}.  They are read a little
	 * at a time, and more at once the more there are: read at that length for every segment,
	 * a file of many short ones was read again for each of them.
	 * @param string|TSourceRange $bytes The file.
	 * @param int $at The place.
	 * @return int How many there are.
	 */
	private static function zerosAt(TSourceRange|string $bytes, int $at): int
	{
		$zeros = 0;
		for ($window = 64; $zeros < self::MaxSegmentPadding; $window *= 4) {
			$length = min($window, self::MaxSegmentPadding - $zeros);
			$run = strspn(self::bytesAt($bytes, $at + $zeros, $length), "\0");
			$zeros += $run;
			if ($run < $length) {
				break;
			}
		}
		return $zeros;
	}

	/**
	 * Reads the header of a RIFF chunk that follows the first: one with the signature of
	 * this container, whole within the file unless its form is of {@see ContinuingForms},
	 * and of the form type of the ones before it.
	 * @param string $header The twelve bytes at its place.
	 * @param int $room The bytes from there to the end of the file.
	 * @return ?array{0: string, 1: int} Its form type and its length, without the byte that
	 *   pads an odd one, or null where no such chunk lies.
	 */
	protected function readSegmentHeader(string $header, int $room): ?array
	{
		if (strlen($header) < 12 || substr($header, 0, 4) !== $this->_signature) {
			return null;
		}
		$size = self::unpackSize(substr($header, 4, 4), $this->getIsBigEndian());
		$form = substr($header, 8, 4);
		if ($size < 4 || ($size > $room - 8 && !in_array($form, self::ContinuingForms, true)) || ($this->_segmentForm ?? $form) !== $form) {
			return null;
		}
		return [$form, 8 + min($size, $room - 8)];
	}

	/**
	 * Returns the form type of the RIFF chunks that follow the first.  An OpenDML movie
	 * longer than its first chunk may be continues in chunks of the form `AVIX`, which are
	 * as much the movie as the first; after any other file, a further RIFF chunk is an
	 * appended file.  Which it is is the format's to say: this class keeps them, writes
	 * them back where they stood, and removes them only when asked ({@see removeSegments()}).
	 * @return ?string The form type they share, or null when none follows.
	 */
	public function getSegmentForm(): ?string
	{
		return $this->_segmentForm;
	}

	/**
	 * Returns the length of the RIFF chunks that follow the first.
	 * @return int Their length in bytes.
	 */
	public function getSegmentsLength(): int
	{
		return is_string($this->_segments) ? strlen($this->_segments) : $this->_segments->getLength();
	}

	/**
	 * Returns where each of the RIFF chunks that follow the first lies among their bytes
	 * ({@see getSegments()}).
	 * @return array<int, array{0: int, 1: int}> For each, where it begins and its whole
	 *   length, in order; between two there may be zeros.
	 */
	public function getSegmentPlaces(): array
	{
		return $this->_segmentPlaces;
	}

	/**
	 * Returns the RIFF chunks that follow the first, as they are held: their bytes, or where
	 * a lazy read left them in its source.
	 * @return string|TSourceRange The chunks, '' when none follows.
	 */
	public function getSegments(): TSourceRange|string
	{
		return $this->_segments;
	}

	/**
	 * Puts bytes in the place of the RIFF chunks that follow the first, for a caller that
	 * has blanked a part of them where it lay.  They are written as given, so they are to
	 * be the chunks they were at the length they had.
	 * @param string|TSourceRange $value The chunks.
	 */
	public function setSegments(TSourceRange|string $value): void
	{
		$this->_segments = $value;
	}

	/**
	 * Removes the RIFF chunks that follow the first ({@see getSegmentForm()}).
	 * @return bool Whether anything was removed.
	 */
	public function removeSegments(): bool
	{
		$removed = $this->getSegmentsLength() > 0;
		$this->_segments = '';
		$this->_segmentForm = null;
		$this->_segmentPlaces = [];
		return $removed;
	}

	/**
	 * Returns the bytes no chunk accounts for, where a reader of this file does not look:
	 * what the container holds after its last whole chunk, unless that is padding, and what
	 * follows the container and any further RIFF chunks -- typically an appended file.
	 * They are written back where they stood.
	 * @return string The trailing bytes, or '' when there are none.
	 */
	public function getTrailingData(): string
	{
		return (trim($this->_remainder, "\0") === '' ? '' : $this->_remainder) . (is_string($this->_trailing) ? $this->_trailing : $this->_trailing->read());
	}

	/**
	 * Returns the length of the bytes no chunk accounts for ({@see getTrailingData()}),
	 * without reading the ones a lazy read left in its source.
	 * @return int The number of trailing bytes.
	 */
	public function getTrailingLength(): int
	{
		return (trim($this->_remainder, "\0") === '' ? 0 : strlen($this->_remainder))
			+ (is_string($this->_trailing) ? strlen($this->_trailing) : $this->_trailing->getLength());
	}

	/**
	 * Removes the bytes no chunk accounts for ({@see getTrailingData()}).  Where further
	 * RIFF chunks follow the container, the bytes after its last chunk are made padding
	 * and not taken out: taken out, everything after them would move.
	 * @return bool Whether anything was removed.
	 */
	public function removeTrailingData(): bool
	{
		$removed = $this->getTrailingLength() > 0;
		$this->_trailing = '';
		if (trim($this->_remainder, "\0") !== '') {   // padding is the file's own, and stays
			$this->_remainder = $this->_segmentForm === null ? '' : str_repeat("\0", strlen($this->_remainder));
		}
		return $removed;
	}

	/**
	 * Finds the last chunk of a walk where the bytes ended on it and its length is odd: a
	 * chunk with no byte to pad it, as some writers leave the last of a file.  It is
	 * written back that way while it is still the last ({@see padsOf()}), so that a
	 * file that was only read is written as it was read.
	 * @param array<int, TImageChunk> $chunks The chunks of the walk, in order.
	 * @param int $end Where the walk ended, counted as the chunks' offsets are.
	 * @return ?TImageChunk The chunk, or null where the last one is padded or even.
	 */
	public static function findUnpadded(array $chunks, int $end): ?TImageChunk
	{
		$last = end($chunks);
		if ($last === false) {
			return null;
		}
		$held = $last->getHeldSize();
		return ($held & 1) && $last->getOffset() + $held === $end ? $last : null;
	}

	/**
	 * Tells the size a chunk's header is to state.  The last chunk of a walk may state more
	 * than the bytes hold of it, as the last chunk of a file cut short does; while it is
	 * still the last and holds what it held, it is written back stating what it stated, so
	 * that a file that was only read is written as it was read.  A chunk after it, or a
	 * change to what it holds, has it state its length: a size reaching past it would take
	 * in what follows.
	 * @param TImageChunk $chunk The chunk.
	 * @param int $length The length of its payload.
	 * @param array<int, TImageChunk> $chunks The chunks it is written among.
	 * @param ?array{0: TImageChunk, 1: int, 2: int} $cutShort The chunk of the walk that was
	 *   cut short, as {@see parseChunks()} gives it; null where none was.
	 * @return int The size to state.
	 */
	public static function statedLength(TImageChunk $chunk, int $length, array $chunks, ?array $cutShort): int
	{
		if ($cutShort === null || $chunk !== $cutShort[0] || $length !== $cutShort[2] || $chunk !== end($chunks)) {
			return $length;
		}
		return $cutShort[1];
	}

	/**
	 * Tells whether a chunk of the container was read stating more than the bytes hold of it
	 * ({@see statedLength()}).
	 * @param TImageChunk $chunk The chunk.
	 * @return bool Whether it was.
	 */
	public function getIsCutShort(TImageChunk $chunk): bool
	{
		return $this->_cutShort !== null && $this->_cutShort[0] === $chunk;
	}

	/**
	 * Tells what is written after each chunk of a sequence to pad it to an even length:
	 * nothing after an even payload, and after an odd one a zero, or what the file it was
	 * read from had there ({@see TImageChunk::getPad()}).  A chunk that had nothing is
	 * written with nothing again, whatever follows it now, since what comes after may be
	 * addressed by where it lies -- unless its reader would then take the first byte of that
	 * for its pad ({@see readPad()}), or it was read as the last and is no longer, or bytes
	 * that are no chunk follow it now that it is the last: it is then given its zero.
	 * @param array<int, TImageChunk> $chunks The chunks, in order.
	 * @param array<int, int> $lengths The lengths of their payloads.
	 * @param array<int, int> $stated The sizes their headers state.
	 * @param ?TImageChunk $unpadded The chunk that was read as the last and had nothing
	 *   ({@see findUnpadded()}).
	 * @param string $rest The bytes of the sequence after its last chunk.
	 * @param bool $followed Whether bytes that are no chunk follow the last one.
	 * @param bool $bigEndian Whether the sizes are big-endian.
	 * @param array<int|string, int> $sizes64 The sizes the sentinels stand for, by {@see sizeKey()}.
	 * @return array<int, string> The byte that pads each, or '', by its place.
	 */
	public static function padsOf(array $chunks, array $lengths, array $stated, ?TImageChunk $unpadded, string $rest, bool $followed, bool $bigEndian, array $sizes64 = []): array
	{
		$pads = [];
		$next = substr($rest, 0, 9);   // the bytes after the chunk, and how many there are
		$room = strlen($rest);
		for ($i = count($chunks) - 1; $i >= 0; $i--) {
			$chunk = $chunks[$i];
			$held = $lengths[$i];
			$pads[$i] = $held & 1 ? $chunk->getPad() ?? "\0" : '';
			if (($held & 1) && $pads[$i] === '') {
				$last = !isset($chunks[$i + 1]);
				$zero = $last ? $followed && $chunk !== $unpadded : $chunk === $unpadded || self::readPad($next, $room, true, $bigEndian, $sizes64) !== '';
				$pads[$i] = $zero ? "\0" : '';
			}
			// Of a payload one byte is asked for, and only where the chunk before it may
			// have nothing between the two.
			$first = $held === 0 || $i === 0 || $chunks[$i - 1]->getPad() !== '' ? substr("\0", 0, $held) : self::firstByte($chunk);
			$next = substr($chunk->getType() . pack($bigEndian ? 'N' : 'V', $stated[$i]) . $first . ($held === 0 ? $next : ''), 0, 9);
			$room += 8 + $held + strlen($pads[$i]);
		}
		return $pads;
	}

	/**
	 * Returns the first byte a chunk holds.
	 * @param TImageChunk $chunk The chunk, which holds one or more.
	 * @return string The byte.
	 */
	private static function firstByte(TImageChunk $chunk): string
	{
		return match (true) {
			$chunk instanceof TRIFFList => substr($chunk->getListType(), 0, 1),
			$chunk->getDeferredRange() !== null => $chunk->getDeferredRange()->slice(8, 1)->read(),
			default => substr($chunk->getData(), 0, 1),
		};
	}

	/**
	 * Reads what follows an odd payload: the byte that pads it to an even length, or nothing
	 * where the writer left that byte out.  Read as padded all the same, a file so written
	 * lost the chunk after it and all that follow.
	 *
	 * The format pads every odd payload, and other readers go by that, so a byte is taken for
	 * the first of the next chunk only where it cannot be padding: where a header after it
	 * states a chunk that runs past the end of the sequence, or has no room, and the header
	 * it would open itself has an id a format defines ({@see KnownIds}, {@see MediaChunk})
	 * and states a chunk that is all there.  A reader that takes the byte for padding then
	 * finds nothing after it, so nothing it shows is read as another thing here.  Of a
	 * sequence that may have been cut off, a chunk running past the end is no sign.
	 * @param string $next The bytes after the payload: nine, or as many as the sequence has.
	 * @param int $room How many the sequence has.
	 * @param bool $whole Whether the sequence ends where it says it does.
	 * @param bool $bigEndian Whether the sizes are big-endian.
	 * @param array<int|string, int> $sizes64 The real sizes of a 64-bit container.
	 * @return string The byte, or '' where there is none.
	 */
	public static function readPad(string $next, int $room, bool $whole, bool $bigEndian = false, array $sizes64 = []): string
	{
		$pad = substr($next, 0, 1);
		if ($pad === '' || $pad === "\0" || !$whole || $room < 8) {
			return $pad;
		}
		$id = substr($next, 0, 4);
		$size = static fn (int $at): int => self::readSize(substr($next, $at, 8), $bigEndian, $sizes64);
		$opens = (in_array($id, self::KnownIds, true) || preg_match(self::MediaChunk, $id) === 1) && $size(0) <= $room - 8;
		return $opens && ($room === 8 || $size(1) > $room - 9) ? '' : $pad;
	}

	/**
	 * Reads the size a chunk's header states.
	 * @param string $header The eight bytes of the header.
	 * @param bool $bigEndian Whether the size is big-endian.
	 * @param array<int|string, int> $sizes64 The real sizes of a 64-bit container: where the
	 *   header states the {@see TRIFFChunkType::Size64Sentinel}, the real size lies there.
	 * @return int The size.
	 */
	private static function readSize(string $header, bool $bigEndian, array $sizes64): int
	{
		$size = self::unpackSize(substr($header, 4, 4), $bigEndian);
		return $size === TRIFFChunkType::Size64Sentinel ? self::size64(substr($header, 0, 4), $sizes64) ?? $size : $size;
	}

	/**
	 * Returns bytes from where they are: held, or left in a source.
	 * @param string|TSourceRange $bytes The bytes, or where they lie in a source.
	 * @param int $at Where the wanted ones start.
	 * @param int $length How many are wanted.
	 * @return string They, fewer where the bytes end first.
	 */
	private static function bytesAt(TSourceRange|string $bytes, int $at, int $length): string
	{
		return is_string($bytes) ? substr($bytes, $at, $length) : $bytes->slice($at, $length)->read();
	}

	/**
	 * Lists the chunks whose payload is padded with a byte that is not zero.  Such a byte is
	 * written back with a file that was only read, and is no part of any chunk: to a scrub
	 * it is of no known purpose, and {@see TImageChunk::setPad()} makes it the zero it
	 * should be.
	 * @param array<int, TImageChunk> $chunks The chunks of a container or a list.
	 * @return array<int, TImageChunk> The ones that have such a byte.
	 */
	public static function findPadded(array $chunks): array
	{
		$padded = [];
		foreach ($chunks as $chunk) {
			if ((string) $chunk->getPad() !== '' && ($chunk->getHeldSize() & 1)) {
				$padded[] = $chunk;
			}
		}
		return $padded;
	}

	/**
	 * Finds what pads the chunks of a file with other than zeros ({@see findPadded()}), for
	 * the report of what a scrub does not read.
	 * @param array<int, array<int, TImageChunk>> $sequences The chunks of the container, and of each of its lists that is read.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the
	 *   {@see TPrivacyCategory} flag, what it is and how much, and a function that makes each
	 *   of the bytes the zero it should be; empty where there are none.
	 */
	public static function findUnreadPads(array $sequences): array
	{
		$padded = [];
		foreach ($sequences as $chunks) {
			foreach (static::findPadded($chunks) as $chunk) {
				$padded[] = $chunk;
			}
		}
		if ($padded === []) {
			return [];
		}
		return [static::PaddedName => [
			TPrivacyCategory::UnknownBlock,
			sprintf('%d byte%s where a chunk of an odd length is padded', count($padded), count($padded) === 1 ? '' : 's'),
			static function () use ($padded): void {
				foreach ($padded as $chunk) {
					$chunk->setPad(null);
				}
			},
		]];
	}

	/**
	 * Walks a RIFF chunk sequence — the container's own body and, recursively, the payload of
	 * every {@see TRIFFList} — into chunks in file order.  A `LIST` whose payload can hold a
	 * list type becomes a {@see TRIFFList} until {@see TRIFFList::MaxDepth} is reached, past
	 * which it stays an opaque {@see TImageChunk}.
	 *
	 * The trailing bytes that are not a whole chunk are returned rather than dropped, so the
	 * caller can re-append them and rewrite a sequence byte-faithfully.
	 * @param string $bytes The bytes holding the sequence.
	 * @param int $start The index the sequence starts at.
	 * @param int $end The index the sequence ends at.
	 * @param int $origin The file offset that index 0 of $bytes sits at, for chunk offsets.
	 * @param int $depth The nesting depth of the sequence, counted from the container's chunks.
	 * @param bool $bigEndian Whether the sizes are big-endian, as an `RIFX` container's are.
	 * @param array<int|string, int> $sizes64 The real sizes of the chunks whose stored size is the
	 *   {@see TRIFFChunkType::Size64Sentinel}, by {@see sizeKey()}, from a `ds64` chunk.
	 * @param int $count The chunks counted so far against the {@see TImageFile::getMaxParts() part
	 *   ceiling}, by reference; a caller starting a walk leaves it out.  Every list found is joined to it.
	 * @param ?int $total The length of the data the walk covers, by reference; null for these bytes.
	 * @param ?int $length The length of the source a lazy read found the data in; null for a
	 *   read of the whole.
	 * @param bool $whole Whether the sequence ends where it says it does ({@see readPad()}).
	 * @throws TIOException When the walk meets more chunks than its ceiling and length allow.
	 * @return array{0: array<int, TImageChunk>, 1: string, 2: ?array{0: TImageChunk, 1: int, 2: int}}
	 *   The chunks, the trailing remainder, and the last chunk where it states more than the
	 *   bytes hold of it: the chunk, the size it states and the bytes it holds
	 *   ({@see statedLength()}).
	 */
	public static function parseChunks(string $bytes, int $start, int $end, int $origin = 0, int $depth = 0, bool $bigEndian = false, array $sizes64 = [], int &$count = 0, ?int &$total = null, ?int $length = null, bool $whole = true): array
	{
		$chunks = [];
		$total ??= strlen($bytes);
		$i = $start;
		$cutShort = null;
		while ($i + 8 <= $end) {
			$id = substr($bytes, $i, 4);
			$size = self::readSize(substr($bytes, $i, 8), $bigEndian, $sizes64);
			$payload = substr($bytes, $i + 8, min($size, $end - $i - 8));
			TImageFile::assertPartCount(++$count, $total, $length);
			$held = strlen($payload);
			if ($id === TRIFFChunkType::RiffList && strlen($payload) >= 4 && $depth < TRIFFList::MaxDepth) {
				$list = new (static::ListClass)($id, $size, $origin + $i + 8, $payload, $depth, $bigEndian);
				$list->sharePartCount($count, $total, $length);
				$chunks[] = $list;
			} else {
				$chunks[] = new (static::ChunkClass)($id, $size, $origin + $i + 8, $payload);
			}
			$last = end($chunks);
			$cutShort = $size > $held ? [$last, $size, $held] : null;
			$i += 8 + $held;
			if ($held & 1) {   // padded to an even length, or meant to be
				$last->setPad($pad = self::readPad(substr($bytes, $i, min(9, $end - $i)), $end - $i, $whole, $bigEndian, $sizes64));
				$i += strlen($pad);
			}
		}
		return [$chunks, $i < $end ? substr($bytes, $i, $end - $i) : '', $cutShort];
	}


	//
	// ─── The 64-bit size chunk ───────────────────────────────────────────────
	//

	/**
	 * Reads the real sizes a 64-bit container keeps in its leading `ds64` chunk, so the walk
	 * can resolve a chunk whose stored size is the sentinel.
	 * @param string|TSourceRange $bytes The file: its bytes, or where they lie in a source.
	 * @param int $length The length of the file.
	 * @param int $count The parts counted so far, by reference.
	 * @throws TIOException When its table has more rows than the part ceiling
	 *   allows, or is longer than may be held.
	 * @return array<int|string, int> The real sizes, as {@see readSize64Chunk()} gives them;
	 *   empty for a 32-bit container.
	 */
	protected function readSize64(TSourceRange|string $bytes, int $length, int &$count): array
	{
		$header = $this->getIsSize64() ? self::bytesAt($bytes, 12, 8) : '';
		if (substr($header, 0, 4) !== TRIFFChunkType::DataSize64) {
			return [];
		}
		$size = min(self::unpackSize(substr($header, 4, 4), $this->getIsBigEndian()), $length - 20);
		if (is_string($bytes)) {
			return self::readSize64Chunk(substr($bytes, 20, $size), $count, $length);
		}
		TImageFile::assertHeldSize($size);   // before it is read
		return self::readSize64Chunk(self::bytesAt($bytes, 20, $size), $count, $size, $length);
	}

	/**
	 * Reads a `ds64` payload: the container size, the `data` size, the sample count, then a
	 * table of any other chunk that needs a 64-bit size.  Each row of the table is counted
	 * as a part, being kept as one; of an id it names twice, or that has a field of its
	 * own, the first is the one read, as it is the one written ({@see updateSize64()}).
	 * @param string $payload The `ds64` payload.
	 * @param int $count The parts counted so far, by reference.
	 * @param int $held The bytes that are held of the file.
	 * @param ?int $length The length of the source of a lazy read; null for a read of the whole.
	 * @throws TIOException When the table has more rows than the part ceiling allows.
	 * @return array<int|string, int> The real sizes, by {@see sizeKey()}.  The container's own size
	 *   is keyed by the empty string, since it has no chunk id.  One that reads as a
	 *   negative number is no size ({@see size64()}).
	 */
	protected static function readSize64Chunk(string $payload, int &$count, int $held, ?int $length = null): array
	{
		if (strlen($payload) < 28) {
			return [];
		}
		$rows = min(self::unpackSize(substr($payload, 24, 4), false), intdiv(strlen($payload) - 28, 12));
		TImageFile::assertPartCount($count += $rows, $held, $length);
		$sizes = [
			'' => self::unpackSize64(substr($payload, 0, 8)),
			self::sizeKey(TRIFFChunkType::WaveData) => self::unpackSize64(substr($payload, 8, 8)),
		];
		for ($i = 0; $i < $rows; $i++) {
			$entry = 28 + $i * 12;
			$sizes[self::sizeKey(substr($payload, $entry, 4))] ??= self::unpackSize64(substr($payload, $entry + 4, 8));
		}
		// A container too short to hold the form type and this table says nothing of where it
		// ends, as a size under four does ({@see bodyEnd()}): read as the end, the eager
		// reader found no table and the lazy one a table past the end of its container.
		if ($sizes[''] < 12 + strlen($payload)) {
			unset($sizes['']);
		}
		return $sizes;
	}

	/**
	 * Returns the size a `ds64` chunk states for an id.  Eight bytes with the top bit set
	 * read as a negative number, which is no size: the chunk is then as long as its own
	 * header says, and ends with the file.
	 * @param string $id The four-character chunk id.
	 * @param array<int|string, int> $sizes64 The sizes, as {@see readSize64Chunk()} gives them.
	 * @return ?int The size, or null where it states none.
	 */
	private static function size64(string $id, array $sizes64): ?int
	{
		$size = $sizes64 === [] ? -1 : $sizes64[self::sizeKey($id)] ?? -1;
		return $size < 0 ? null : $size;
	}

	/**
	 * Returns the key a chunk id is kept under in a table of the ids of a `ds64` chunk.  The
	 * file chooses them, and PHP hashes a string to the same number in every process: ids
	 * chosen to collide made a list of the table, and a file of less than a megabyte took
	 * a second to read.  The id is combined with a number chosen for the process, which no
	 * file can know, and mixed so that every bit of it reaches the low ones, by steps that
	 * can each be undone, so that two ids never share a key.
	 * @param string $id The four-character chunk id.
	 * @return int The key, of 32 bits.
	 */
	private static function sizeKey(string $id): int
	{
		self::$_sizeSeed = self::$_sizeSeed !== 0 ? self::$_sizeSeed : random_int(1, 0xFFFFFFFF);
		$key = unpack('N', $id)[1] ^ self::$_sizeSeed;
		$key = ((($key >> 16) ^ $key) * 0x45D9F3B) & 0xFFFFFFFF;   // under 2^59 before the mask
		$key = ((($key >> 16) ^ $key) * 0x45D9F3B) & 0xFFFFFFFF;
		return ($key >> 16) ^ $key;
	}

	/**
	 * Notes the ids whose first chunk states its own size where `ds64` states another
	 * ({@see $_unusedSizes}).
	 * @param array<int|string, int> $sizes64 The sizes `ds64` states, as {@see readSize64Chunk()} gives them.
	 */
	private function noteUnusedSizes(array $sizes64): void
	{
		$seen = [];
		foreach ($sizes64 === [] ? [] : $this->_chunks as $chunk) {
			$key = self::sizeKey($chunk->getType());
			if (isset($sizes64[$key]) && !isset($seen[$key])) {
				$seen[$key] = true;
				$length = self::statedLength($chunk, $chunk->getHeldSize(), $this->_chunks, $this->_cutShort);   // as a write states it
				if (isset($this->_plainChunks[spl_object_id($chunk)]) && $sizes64[$key] !== $length) {
					$this->_unusedSizes[$key] = true;
				}
			}
		}
	}

	/**
	 * Rewrites the `ds64` chunk so its sizes are the ones about to be written: the container
	 * size, the `data` size, and each id the table already names.  The sample count is left
	 * as it was read, being a fact about the audio rather than about the layout.
	 *
	 * It also settles which headers state the sentinel ({@see storedSize()}).  A size in
	 * `ds64` is keyed by an id and so speaks for one length: the first chunk of that id that
	 * was not read stating its own size takes it, and so does any later one of the same
	 * length, as the file that was read had it; every other chunk states its size itself.
	 * The container's own header states the sentinel unless it was read stating a size.
	 *
	 * A size no header goes by, and that was read as another than the chunk has
	 * ({@see $_unusedSizes}), is left as it was read, and so is the size of the last chunk
	 * of a file cut short, which states what the file was to hold.  The table is the
	 * container's only where it is the first chunk, as it is read.
	 */
	protected function updateSize64(): void
	{
		$this->_sentinelChunks = [];
		$this->_sentinelSize = false;
		$this->_writtenSizes = [];
		$ds64 = $this->getIsSize64() ? $this->_chunks[0] ?? null : null;
		if ($ds64?->getType() !== TRIFFChunkType::DataSize64) {
			return;
		}
		$payload = $ds64->getData();
		if (strlen($payload) < 28) {
			return;
		}
		// Where each id's size lies in the payload: the table is gone through once, and a
		// size is written into its place -- replacing it by splicing copies the whole
		// table for every entry of it.  An id the table names twice has the first place.
		$slots = [self::sizeKey(TRIFFChunkType::WaveData) => 8];
		$count = min(self::unpackSize(substr($payload, 24, 4), false), intdiv(strlen($payload) - 28, 12));
		for ($i = 0; $i < $count; $i++) {
			$slots[self::sizeKey(substr($payload, 28 + $i * 12, 4))] ??= 32 + $i * 12;
		}
		// Summed over the chunks, and not over their ids: two chunks of one id are two chunks.
		$first = [];
		$taken = [];
		$body = strlen($this->_formType) + strlen($this->_remainder);
		foreach ($this->_chunks as $chunk) {
			$key = self::sizeKey($chunk->getType());
			$held = $chunk->getHeldSize();
			$body += 8 + $held;
			if (!isset($slots[$key])) {
				continue;
			}
			$length = self::statedLength($chunk, $held, $this->_chunks, $this->_cutShort);
			$first[$key] ??= $length;
			if (!isset($this->_plainChunks[spl_object_id($chunk)]) && ($taken[$key] ??= $length) === $length) {
				$this->_sentinelChunks[spl_object_id($chunk)] = true;
				if ($length !== $held) {
					unset($slots[$key]);   // cut short, and the last: the size is what it was read by
				}
			}
		}
		$this->_writtenSizes = $taken;
		$body += strlen(implode('', $this->layPads()));   // by the headers as they were just settled
		foreach ($taken + array_diff_key($first, $this->_unusedSizes) as $key => $length) {
			$size = self::packSize64($length);
			for ($byte = 0; $byte < 8 && isset($slots[$key]); $byte++) {
				$payload[$slots[$key] + $byte] = $size[$byte];
			}
		}
		// The container's own size as it was read, while the body has the length it was read
		// with: a size that says nothing is the file's, as the one in the header is.
		$size = $body === $this->_readBody ? substr($payload, 0, 8) : self::packSize64($body);
		for ($byte = 0; $byte < 8; $byte++) {
			$payload[$byte] = $size[$byte];
		}
		if ($payload !== $ds64->getData()) {
			$ds64->setData($payload);
		}
		$this->_sentinelSize = !$this->_plainSize || $body >= TRIFFChunkType::Size64Sentinel;
	}

	/**
	 * Returns the size to store in a 32-bit header: the sentinel where a 64-bit container
	 * carries the real size in `ds64`, and the size itself otherwise -- or the size that was
	 * read, where the chunk is the last of the file cut short ({@see statedLength()}) or the
	 * container's body has the length it was read with ({@see noteStatedSize()}).  Which headers those
	 * are is what {@see updateSize64()} found when the write began, so the table is read
	 * once for the write and not once for every chunk.
	 * @param ?TImageChunk $chunk The chunk, or null for the container's own size.
	 * @param int $size The real size.
	 * @return int The size to store.
	 */
	protected function storedSize(?TImageChunk $chunk, int $size): int
	{
		$sentinel = $chunk === null ? $this->_sentinelSize : isset($this->_sentinelChunks[spl_object_id($chunk)]);
		if ($sentinel) {
			return TRIFFChunkType::Size64Sentinel;
		}
		if ($chunk !== null) {
			return self::statedLength($chunk, $size, $this->_chunks, $this->_cutShort);
		}
		return $size === $this->_readBody ? (int) $this->_statedSize : $size;
	}

	/**
	 * Reads a little-endian 64-bit size.
	 * @param string $bytes The eight packed bytes.
	 * @return int The size.
	 */
	protected static function unpackSize64(string $bytes): int
	{
		return (int) unpack('P', str_pad($bytes, 8, "\0"))[1];
	}

	/**
	 * Packs a little-endian 64-bit size.
	 * @param int $size The size.
	 * @return string The eight packed bytes.
	 */
	protected static function packSize64(int $size): string
	{
		return pack('P', $size);
	}
}
