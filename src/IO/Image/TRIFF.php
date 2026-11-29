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

	/** @var ?string The form type of those, or null when none follows. */
	private ?string $_segmentForm = null;

	/** @var string|TSourceRange The bytes after all of that: held, or where a lazy read left them in its source. */
	private TSourceRange|string $_trailing = '';

	/** @var array<string, true> The ids whose real size a 64-bit container keeps in `ds64`, as the write in progress found them. */
	private array $_size64Ids = [];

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
		if (is_resource($stream)) {
			$stream = \Prado\IO\TStream::fromResource($stream, false);
		}
		if ($stream instanceof StreamInterface && $stream->isSeekable()) {
			$stream->seek(0);
		}
		return static::fromString(static::fileBytes($stream));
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
	 * @param StreamInterface $stream The seekable source.
	 * @param string[] $deferTypes The chunk ids to keep deferred (the large payloads), each a
	 *   four-character id or, for a list, the qualified `LIST:<listType>`.
	 * @throws TIOException When the stream is not seekable or lacks a RIFF header.
	 * @return static The lazily parsed container.
	 */
	public static function fromStreamLazy(StreamInterface $stream, array $deferTypes): static
	{
		if (!$stream->isSeekable()) {
			throw new TIOException('imagefile_stream_not_seekable');
		}
		$stream->seek(0);
		$header = TStreamHelper::copyToString($stream, 12);
		if (strlen($header) < 12 || !in_array(substr($header, 0, 4), self::Signatures, true)) {
			throw new TIOException('riff_invalid', 'missing RIFF header');
		}
		$riff = Prado::createComponent(static::class);
		$riff->_signature = substr($header, 0, 4);
		$riff->_formType = substr($header, 8, 4);
		$big = $riff->getIsBigEndian();
		$sizes64 = [];
		$count = 0;
		$walked = 0;
		$held = 0;
		$length = (int) $stream->getSize();
		$end = $riff->bodyEnd(substr($header, 4, 4), $sizes64, $length);
		while (true) {
			$start = $stream->tell();
			if ($start + 8 > $end) {
				break;   // no more chunks
			}
			$chunkHeader = TStreamHelper::copyToString($stream, 8);
			$id = substr($chunkHeader, 0, 4);
			$size = self::unpackSize(substr($chunkHeader, 4, 4), $big);
			if ($size === TRIFFChunkType::Size64Sentinel && isset($sizes64[$id])) {
				$size = $sizes64[$id];
			}
			$whole = 8 + $size + ($size & 1); // header + payload + even-length pad
			$walked = $start + $whole;
			TImageFile::assertPartCount(++$count, $walked);
			$isList = $id === TRIFFChunkType::RiffList && $size >= 4;
			$qualified = $isList ? $id . ':' . TStreamHelper::copyToString($stream, 4) : $id;
			if ($isList) {
				$stream->seek($start + 8); // the list type was only peeked at
			}
			if (in_array($id, $deferTypes, true) || ($isList && in_array($qualified, $deferTypes, true))) {
				$riff->_chunks[] = static::ChunkClass::deferred($id, $size, $start + 8, $stream, $start, $whole);
			} else {
				TImageFile::assertHeldSize($held += $size);   // before it is read: the size is the file's word
				$payload = TStreamHelper::copyToString($stream, $size);
				if ($id === TRIFFChunkType::DataSize64) {
					$sizes64 = self::readSize64Chunk($payload);   // the first chunk sizes the rest
					$end = $riff->bodyEnd(substr($header, 4, 4), $sizes64, $length);
				}
				$chunk = $isList
					? new (static::ListClass)($id, $size, $start + 8, $payload, 0, $big)
					: new (static::ChunkClass)($id, $size, $start + 8, $payload);
				if ($chunk instanceof TRIFFList) {
					$chunk->sharePartCount($count, $walked);
				}
				$riff->_chunks[] = $chunk;
			}
			$stream->seek($start + $whole);
		}
		// What follows the last whole chunk: the few bytes the container counts as its own,
		// then what stays in the source and is copied from there -- the RIFF chunks that
		// follow the container, and the rest.
		$riff->_remainder = $start < $end ? TStreamHelper::copyToString($stream, $end - $start) : '';
		$from = $at = max($start, $end);
		while ($at + 12 <= $length) {
			$stream->seek($at);
			$segment = $riff->readSegmentHeader(TStreamHelper::copyToString($stream, 12), $length - $at);
			if ($segment === null) {
				break;
			}
			TImageFile::assertPartCount(++$count, $length);
			$riff->_segmentForm = $segment[0];
			$at += $segment[1];
		}
		$riff->_segments = $at > $from ? new TSourceRange($stream, $from, $at - $from) : '';
		$riff->_trailing = $length > $at ? new TSourceRange($stream, $at, $length - $at) : '';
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
	 * Packs a chunk size in the container's byte order.
	 * @param int $size The size.
	 * @param bool $bigEndian Whether the container is `RIFX`.
	 * @return string The four packed bytes.
	 */
	public static function packSize(int $size, bool $bigEndian): string
	{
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
	 * carried in a `ds64` chunk.
	 * @param string $value One of {@see Signatures}.
	 * @throws TIOException When the signature is not one this class writes.
	 */
	public function setSignature(string $value): void
	{
		if (!in_array($value, self::Signatures, true)) {
			throw new TIOException('riff_invalid', 'unknown container signature ' . $value);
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

	/**
	 * Replaces the chunks wholesale, for a caller that rearranges them itself (AVI places a
	 * metadata chunk by index, to hold the media list where it is).
	 * @param array<int, TImageChunk> $value The chunks in file order.
	 */
	public function setChunks(array $value): void
	{
		$this->_chunks = array_values($value);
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
	 * Rebuilds the RIFF container from its form type and chunks.
	 * @return string The composed RIFF bytes.
	 */
	public function toBinary(): string
	{
		$big = $this->getIsBigEndian();
		$this->updateSize64();
		// Gathered and joined once, so no chunk is copied to its header and again to the file.
		$parts = [$this->_signature, '', $this->getFormType()];
		$length = strlen($parts[2]);
		foreach ($this->getChunks() as $chunk) {
			$data = $chunk->getData();
			$parts[] = $chunk->getType() . self::packSize($this->storedSize($chunk->getType(), strlen($data)), $big);
			$parts[] = $data;
			$parts[] = str_repeat("\0", strlen($data) & 1);   // pad to an even length
			$length += 8 + strlen($data) + (strlen($data) & 1);
		}
		// What the file held past its last chunk goes back where it stood: the bytes the
		// container counted as its own, the RIFF chunks that follow it, and the rest.
		$parts[] = $this->_remainder;
		$parts[] = is_string($this->_segments) ? $this->_segments : $this->_segments->read();
		$parts[] = is_string($this->_trailing) ? $this->_trailing : $this->_trailing->read();
		$length += strlen($this->_remainder);
		$parts[1] = self::packSize($this->storedSize('', $length), $big);
		return implode('', $parts);
	}

	/**
	 * Writes the container to a target, copying each deferred chunk straight from the source
	 * in bounded memory and rebuilding every other (loaded or edited) chunk, so a container
	 * opened with {@see fromStreamLazy()} is rewritten without holding its large payloads.
	 * The RIFF size header is computed from the chunk sizes, deferred included.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		if (is_resource($target)) {
			$target = TStream::fromResource($target, false);
		}
		if (!$target instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
		}
		$big = $this->getIsBigEndian();
		$this->updateSize64();
		$bodyLength = strlen($this->getFormType());
		foreach ($this->getChunks() as $chunk) {
			$dataLength = $chunk->getHeldSize();
			$bodyLength += 8 + $dataLength + ($dataLength & 1);
		}
		$bodyLength += strlen($this->_remainder);
		$header = $this->_signature . self::packSize($this->storedSize('', $bodyLength), $big) . $this->getFormType();
		$written = TStreamHelper::copyToStream(TStream::fromString($header), $target);
		foreach ($this->getChunks() as $chunk) {
			if ($chunk->getIsDeferred()) {
				$written += $chunk->copyDeferredTo($target);
				continue;
			}
			$data = $chunk->getData();
			$bytes = $chunk->getType() . self::packSize($this->storedSize($chunk->getType(), strlen($data)), $big) . $data;
			if (strlen($data) & 1) {
				$bytes .= "\0";
			}
			$written += TStreamHelper::copyToStream(TStream::fromString($bytes), $target);
		}
		$written += TStreamHelper::copyToStream(TStream::fromString($this->_remainder), $target);
		foreach ([$this->_segments, $this->_trailing] as $rest) {
			$written += is_string($rest) ? TStreamHelper::copyToStream(TStream::fromString($rest), $target) : $rest->writeTo($target);
		}
		return $written;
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
		$sizes64 = $this->readSize64($bytes);
		// The container ends where its size says, and not where the file does.  What lies
		// past that is kept as it is: read as chunks of the container, an appended file was
		// rewritten under sizes it never stated, the further segments of an OpenDML movie
		// were chunks of no known purpose, and what was no whole chunk was dropped.
		$end = $this->bodyEnd(substr($bytes, 4, 4), $sizes64, $len);
		$count = 0;
		$total = $len;
		[$this->_chunks, $this->_remainder] = self::parseChunks($bytes, 12, $end, 0, 0, $this->getIsBigEndian(), $sizes64, $count, $total);
		$at = $end;
		while (($segment = $this->readSegmentHeader(substr($bytes, $at, 12), $len - $at)) !== null) {
			TImageFile::assertPartCount(++$count, $len);
			$this->_segmentForm = $segment[0];
			$at += $segment[1];
		}
		$this->_segments = substr($bytes, $end, $at - $end);
		$this->_trailing = substr($bytes, $at);
	}

	/**
	 * Works out where the container ends: eight bytes of header and the size it states,
	 * with the byte that pads an odd one.  A size that reaches past the end of the file,
	 * or is too small to hold the form type, says nothing, and the container then runs to
	 * the end of the file.
	 * @param string $stored The four bytes of the size, as stored.
	 * @param array<string, int> $sizes64 The real sizes of a 64-bit container, from its `ds64` chunk.
	 * @param int $length The length of the file.
	 * @return int The offset the container ends at.
	 */
	protected function bodyEnd(string $stored, array $sizes64, int $length): int
	{
		$size = self::unpackSize($stored, $this->getIsBigEndian());
		if ($size === TRIFFChunkType::Size64Sentinel && isset($sizes64[''])) {
			$size = $sizes64[''];
		}
		$end = 8 + $size + ($size & 1);
		return $size < 4 || $end > $length ? $length : $end;
	}

	/**
	 * Reads the header of a RIFF chunk that follows the first: one with the signature of
	 * this container, whole within the file, and of the form type of the ones before it.
	 * @param string $header The twelve bytes at its place.
	 * @param int $room The bytes from there to the end of the file.
	 * @return ?array{0: string, 1: int} Its form type and its whole length, or null where
	 *   no such chunk lies.
	 */
	protected function readSegmentHeader(string $header, int $room): ?array
	{
		if (strlen($header) < 12 || substr($header, 0, 4) !== $this->_signature) {
			return null;
		}
		$size = self::unpackSize(substr($header, 4, 4), $this->getIsBigEndian());
		$form = substr($header, 8, 4);
		if ($size < 4 || 8 + $size > $room || ($this->_segmentForm ?? $form) !== $form) {
			return null;
		}
		return [$form, min($room, 8 + $size + ($size & 1))];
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
	 * Removes the RIFF chunks that follow the first ({@see getSegmentForm()}).
	 * @return bool Whether anything was removed.
	 */
	public function removeSegments(): bool
	{
		$removed = $this->getSegmentsLength() > 0;
		$this->_segments = '';
		$this->_segmentForm = null;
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
	 * @param array<string, int> $sizes64 The real sizes of the chunks whose stored size is the
	 *   {@see TRIFFChunkType::Size64Sentinel}, keyed by chunk id, from a `ds64` chunk.
	 * @param int $count The chunks counted so far against the {@see TImageFile::getMaxParts() part
	 *   ceiling}, by reference; a caller starting a walk leaves it out.  Every list found is joined to it.
	 * @param ?int $total The length of the data the walk covers, by reference; null for these bytes.
	 * @throws TIOException When the walk meets more chunks than its ceiling and length allow.
	 * @return array{0: array<int, TImageChunk>, 1: string} The chunks and the trailing remainder.
	 */
	public static function parseChunks(string $bytes, int $start, int $end, int $origin = 0, int $depth = 0, bool $bigEndian = false, array $sizes64 = [], int &$count = 0, ?int &$total = null): array
	{
		$chunks = [];
		$total ??= strlen($bytes);
		$i = $start;
		while ($i + 8 <= $end) {
			$id = substr($bytes, $i, 4);
			$size = self::unpackSize(substr($bytes, $i + 4, 4), $bigEndian);
			if ($size === TRIFFChunkType::Size64Sentinel && isset($sizes64[$id])) {
				$size = $sizes64[$id];   // the real size lives in the ds64 chunk
			}
			$payload = substr($bytes, $i + 8, max(0, min($size, $end - $i - 8)));
			TImageFile::assertPartCount(++$count, $total);
			if ($id === TRIFFChunkType::RiffList && strlen($payload) >= 4 && $depth < TRIFFList::MaxDepth) {
				$list = new (static::ListClass)($id, $size, $origin + $i + 8, $payload, $depth, $bigEndian);
				$list->sharePartCount($count, $total);
				$chunks[] = $list;
			} else {
				$chunks[] = new (static::ChunkClass)($id, $size, $origin + $i + 8, $payload);
			}
			$i += 8 + $size + ($size & 1); // payload padded to an even length
		}
		return [$chunks, $i < $end ? substr($bytes, $i, $end - $i) : ''];
	}

	//
	// ─── The 64-bit size chunk ───────────────────────────────────────────────
	//

	/**
	 * Reads the real sizes a 64-bit container keeps in its leading `ds64` chunk, so the walk
	 * can resolve a chunk whose stored size is the sentinel.
	 * @param string $bytes The whole container.
	 * @return array<string, int> The real sizes, keyed by chunk id; empty for a 32-bit container.
	 */
	protected function readSize64(string $bytes): array
	{
		if (!$this->getIsSize64() || substr($bytes, 12, 4) !== TRIFFChunkType::DataSize64) {
			return [];
		}
		$size = self::unpackSize(substr($bytes, 16, 4), $this->getIsBigEndian());
		return self::readSize64Chunk(substr($bytes, 20, $size));
	}

	/**
	 * Reads a `ds64` payload: the container size, the `data` size, the sample count, then a
	 * table of any other chunk that needs a 64-bit size.
	 * @param string $payload The `ds64` payload.
	 * @return array<string, int> The real sizes, keyed by chunk id.  The container's own size
	 *   is keyed by the empty string, since it has no chunk id.
	 */
	protected static function readSize64Chunk(string $payload): array
	{
		if (strlen($payload) < 28) {
			return [];
		}
		$sizes = [
			'' => self::unpackSize64(substr($payload, 0, 8)),
			TRIFFChunkType::WaveData => self::unpackSize64(substr($payload, 8, 8)),
		];
		$count = self::unpackSize(substr($payload, 24, 4), false);
		for ($i = 0; $i < $count; $i++) {
			$entry = 28 + $i * 12;
			if ($entry + 12 > strlen($payload)) {
				break;
			}
			$sizes[substr($payload, $entry, 4)] = self::unpackSize64(substr($payload, $entry + 4, 8));
		}
		return $sizes;
	}

	/**
	 * Rewrites the `ds64` chunk so its sizes are the ones about to be written: the container
	 * size, the `data` size, and each id the table already names.  The sample count is left
	 * as it was read, being a fact about the audio rather than about the layout.
	 */
	protected function updateSize64(): void
	{
		$this->_size64Ids = [];
		$ds64 = $this->getIsSize64() ? $this->getChunk(TRIFFChunkType::DataSize64) : null;
		if ($ds64 === null) {
			return;
		}
		$payload = $ds64->getData();
		if (strlen($payload) < 28) {
			return;
		}
		$lengths = [];
		foreach ($this->getChunks() as $chunk) {
			$lengths[$chunk->getType()] = $chunk->getIsDeferred() ? $chunk->getSize() : strlen($chunk->getData());
		}
		$body = strlen($this->getFormType());
		foreach ($lengths as $length) {
			$body += 8 + $length + ($length & 1);
		}
		$payload = substr_replace($payload, self::packSize64($body), 0, 8);
		if (isset($lengths[TRIFFChunkType::WaveData])) {
			$payload = substr_replace($payload, self::packSize64($lengths[TRIFFChunkType::WaveData]), 8, 8);
		}
		// The table is gone through once, and a size is written into its place: replacing
		// it by splicing copies the whole table for every entry of it.
		$count = min(self::unpackSize(substr($payload, 24, 4), false), intdiv(strlen($payload) - 28, 12));
		$ids = ['' => true, TRIFFChunkType::WaveData => true];
		for ($i = 0; $i < $count; $i++) {
			$entry = 28 + $i * 12;
			$id = substr($payload, $entry, 4);
			$ids[$id] = true;
			if (isset($lengths[$id])) {
				$size = self::packSize64($lengths[$id]);
				for ($byte = 0; $byte < 8; $byte++) {
					$payload[$entry + 4 + $byte] = $size[$byte];
				}
			}
		}
		$ds64->setData($payload);
		$this->_size64Ids = $ids;
	}

	/**
	 * Returns the size to store in a chunk's 32-bit header: the sentinel when a 64-bit
	 * container carries that chunk's real size in `ds64`, and the size itself otherwise.
	 * Which chunks those are is what {@see updateSize64()} found when the write began, so
	 * the table is read once for the write and not once for every chunk.
	 * @param string $id The chunk id, or the empty string for the container's own size.
	 * @param int $size The real size.
	 * @return int The size to store.
	 */
	protected function storedSize(string $id, int $size): int
	{
		return isset($this->_size64Ids[$id]) ? TRIFFChunkType::Size64Sentinel : $size;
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
