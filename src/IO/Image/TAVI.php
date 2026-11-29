<?php

/**
 * TAVI class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\TStream;
use Prado\Prado;
use Psr\Http\Message\StreamInterface;

/**
 * TAVI class.
 *
 * Reads and writes the metadata of an Audio Video Interleave file: a RIFF container of the
 * `AVI ` form type, whose structure is a `LIST hdrl` of headers, a `LIST movi` of the
 * interleaved media, and an optional `idx1` index.  The media itself is never decoded — an
 * AVI is opened here to read or edit what it says about itself, not to understand video.
 *
 * The carriers are the ones the format actually defines:
 * - **`LIST INFO`** — the RIFF INFO tags ({@see getInfo()}, {@see setInfoValue()}), which
 *   is where an AVI's title, artist, copyright, and creation date live.
 * - **`_PMX`** — the XMP packet ({@see getXMP()}), the chunk id Adobe's XMP specification
 *   gives RIFF files.
 * - **`IDIT`** — the digitization timestamp, scrubbed with the other timestamps.
 *
 * There is no TIFF/Exif carrier and no ICC or IPTC carrier in AVI, so {@see setEXIF()},
 * {@see setICCProfile()}, and {@see setIPTC()} throw rather than accept data they would
 * drop.  (A `LIST exif` attribute list — `ecor`, `emdl`, `etim` — is a different structure
 * from a TIFF block and is not modelled here.)
 *
 * **The `movi` list never moves.**  An AVI's `idx1` entries and any OpenDML `indx` tables
 * address the media, so shifting it would invalidate them.  Every metadata write therefore
 * goes through the same placement rule: a chunk that sits after `movi` is rewritten where it
 * is, a chunk before `movi` is rewritten **in its own slot whenever it fits** — the same
 * length, or shorter with the remainder filled by a `JUNK` chunk — and only a chunk that does
 * not fit has its slot overwritten by `JUNK` and the new one appended at the end.  Nothing
 * before or inside `movi` ever moves, so no index needs fixing up and no file is silently
 * corrupted.
 *
 * "Fits" has a floor.  What is left over has to hold a padding chunk's own eight-byte header,
 * so a replacement that frees fewer than eight bytes cannot reuse its slot even though it is
 * smaller; RIFF pads payloads to an even length, so that means a shortfall of two, four or
 * six bytes falls back to moving.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://learn.microsoft.com/en-us/windows/win32/directshow/avi-riff-file-reference
 */
class TAVI extends TImageFile
{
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

	/**
	 * @var class-string<TRIFF> The class created for RIFF containers.
	 *   A subclass names its own here to have that created instead.
	 */
	public const RiffClass = TRIFF::class;

	/** The RIFF form type of an AVI file. */
	public const FormType = 'AVI ';

	/**
	 * The smallest chunk that can exist: a four-character id and a size, with no payload.
	 * A slot that frees fewer bytes than this cannot hold the padding that would keep the
	 * media still, so such a write has to move instead.
	 */
	public const MinimumChunk = 8;

	/** The bytes of one `idx1` entry: a chunk id, flags, an offset and a length. */
	public const IndexEntryLength = 16;

	/** The bytes of a `MainAVIHeader`, whose last two fields are the frame dimensions. */
	public const MainHeaderLength = 40;

	// The RIFF INFO tag ids an AVI commonly carries.  The vocabulary is open: any four
	// character id in the list is read and written, these are the ones named here.
	public const InfoArtist = 'IART';
	public const InfoComment = 'ICMT';
	public const InfoCopyright = 'ICOP';
	public const InfoCreationDate = 'ICRD';
	public const InfoEngineer = 'IENG';
	public const InfoGenre = 'IGNR';
	public const InfoKeywords = 'IKEY';
	public const InfoName = 'INAM';
	public const InfoProduct = 'IPRD';
	public const InfoSoftware = 'ISFT';
	public const InfoSource = 'ISRC';
	public const InfoSubject = 'ISBJ';
	public const InfoTechnician = 'ITCH';

	/**
	 * The INFO tags each {@see TPrivacyCategory} removes.  Only identifying fields are
	 * listed: what the file says about the picture (dimensions, rates, stream formats)
	 * is never touched, so a scrubbed AVI is still a playable video.
	 */
	protected const PrivacyInfoTags = [
		TPrivacyCategory::Location => ['IARL'],   // where the original is archived
		TPrivacyCategory::Author => [
			self::InfoArtist, self::InfoCopyright, self::InfoEngineer,
			self::InfoTechnician, self::InfoSource, self::InfoProduct,
			'ICMS',   // who commissioned it
		],
		TPrivacyCategory::Description => [
			self::InfoName, self::InfoComment, self::InfoKeywords,
			self::InfoSubject, self::InfoGenre,
			'IMED', 'ISRF',   // the medium and the form of the original
		],
		TPrivacyCategory::Timestamp => [self::InfoCreationDate, TRIFFChunkType::DigitizationTime, 'ISMP'],
		TPrivacyCategory::Software => [self::InfoSoftware],
	];

	/** @var string[] The INFO tags that describe the picture and stay through a scrub: its cropping, dimensions, resolution, lightness, palette, sharpness and language. */
	protected const KeptInfoTags = ['ICRP', 'IDIM', 'IDPI', 'ILGT', 'ILNG', 'IPLT', 'ISHP'];

	/**
	 * The fields of a `LIST exif` list each {@see TPrivacyCategory} removes: the Exif
	 * fields a camera writes into a movie, each a chunk named for its field.
	 */
	protected const PrivacyExifTags = [
		TPrivacyCategory::Description => ['erel', 'eucm'],   // the related sound file, the user comment
		TPrivacyCategory::CameraModel => ['ecor', 'emdl'],   // the maker, the model
		TPrivacyCategory::Timestamp => ['etim'],
		TPrivacyCategory::MakerNote => ['emnt'],
	];

	/** @var string[] The fields of a `LIST exif` list that stay through a scrub: the version of Exif. */
	protected const KeptExifTags = ['ever'];

	/**
	 * @var array<string, array{0: array<int, string[]>, 1: string[]}> The lists of tags a
	 *   scrub goes through, by list type: what each category removes of it, and what is
	 *   kept.  A tag in neither is of unknown purpose.
	 */
	protected const TagLists = [
		TRIFFChunkType::InfoList => [self::PrivacyInfoTags, self::KeptInfoTags],
		TRIFFChunkType::ExifList => [self::PrivacyExifTags, self::KeptExifTags],
	];

	/** @var string[] The lists a file holds at its top level that this class knows: the header, the media, and the two lists of tags. */
	public const KnownLists = [TRIFFChunkType::HeaderList, TRIFFChunkType::MovieList, TRIFFChunkType::InfoList, TRIFFChunkType::ExifList];

	/** @var string[] The chunks of the header list and of the lists in it that say how the streams are stored and played. */
	public const KnownHeaderChunks = [TRIFFChunkType::AviHeader, TRIFFChunkType::StreamHeader, TRIFFChunkType::StreamFormat, TRIFFChunkType::OpenDmlIndex, 'dmlh', 'vprp', TRIFFChunkType::Junk];

	/**
	 * @var string[] How the data a camera keeps for itself in a stream begins: Fujifilm's
	 *   directory of Exif fields, Casio's and Samsung's.  Stream data that begins any other
	 *   way is taken for the codec's.
	 */
	public const CameraStreamData = ['AVIF', 'CASI', 'Zora'];

	/** @var string What the data a stream holds for its codec is called where it is reported. */
	public const CodecStreamData = 'stream data held for a codec';

	/** @var string[] The lists the header list holds that are gone into: one for each stream, and the OpenDML header. */
	public const HeaderLists = [TRIFFChunkType::StreamList, 'odml'];

	/** @var string[] The top-level chunks read as carriers, the first of each: the `INFO` list, the XMP packet and the digitization time. */
	public const ReadOnceChunks = [TRIFFChunkType::RiffList . ':' . TRIFFChunkType::InfoList, TRIFFChunkType::XmpRiff, TRIFFChunkType::DigitizationTime];

	/** @var string[] The top-level chunks this class knows besides those: lists, padding, the indexes and the size table of a 64-bit container. */
	public const KnownChunks = [TRIFFChunkType::RiffList, TRIFFChunkType::Junk, TRIFFChunkType::Index, TRIFFChunkType::OpenDmlIndex, TRIFFChunkType::DataSize64];

	/** @var ?TRIFF The underlying RIFF container, or null before a parse. */
	private ?TRIFF $_riff = null;

	/** @var bool Whether a scrub removes the data a stream holds for its codec. */
	private bool $_removeStreamData = false;

	/** @var ?int The total frame count from the main header. */
	private ?int $_totalFrames = null;

	/** @var ?int The frame period in microseconds, from the main header. */
	private ?int $_microSecPerFrame = null;

	/**
	 * Returns the format name.
	 * @return string The format name.
	 */
	public function getFormat(): string
	{
		return 'AVI';
	}

	/**
	 * Indicates whether the bytes are a RIFF container of the `AVI ` form type.
	 * @param string $data The candidate bytes.
	 * @return bool Whether the data is an AVI.
	 */
	public static function isAVI(string $data): bool
	{
		return strlen($data) >= 12 && strncmp($data, TRIFFChunkType::Riff, 4) === 0
			&& strncmp(substr($data, 8, 4), self::FormType, 4) === 0;
	}

	/**
	 * Returns the RIFF container backing the AVI, starting an empty `AVI ` form when the
	 * container has not been parsed from bytes.
	 * @return TRIFF The RIFF container.
	 */
	public function getRIFF(): TRIFF
	{
		if ($this->_riff === null) {
			$this->_riff = new (static::RiffClass)();
			$this->_riff->setFormType(self::FormType);
		}
		return $this->_riff;
	}

	/**
	 * Returns the total frame count declared by the main header.
	 * @return ?int The frame count, or null when the header is absent.
	 */
	public function getTotalFrames(): ?int
	{
		return $this->_totalFrames;
	}

	/**
	 * Returns the frame period in microseconds declared by the main header.
	 * @return ?int The frame period, or null when the header is absent.
	 */
	public function getMicroSecPerFrame(): ?int
	{
		return $this->_microSecPerFrame;
	}

	//
	// ─── The INFO list ───────────────────────────────────────────────────────
	//

	/**
	 * Returns the `LIST INFO` tags in file order, each id mapped to its text with the
	 * trailing NUL of the stored string removed.
	 * @return array<string, string> The INFO tags, empty when the list is absent.
	 */
	public function getInfo(): array
	{
		$list = $this->getRIFF()->getList(TRIFFChunkType::InfoList);
		if ($list === null) {
			return [];
		}
		$info = [];
		foreach ($list->getChunks() as $chunk) {
			$info[$chunk->getType()] = rtrim($chunk->getData(), "\0");
		}
		return $info;
	}

	/**
	 * Replaces the `LIST INFO` tags wholesale, writing each value as the NUL-terminated
	 * string the format stores.  An empty array drops the list.
	 * @param array<string, string> $info The INFO tags, each keyed by its four-character id.
	 */
	public function setInfo(array $info): void
	{
		$existing = $this->findChunkIndex(TRIFFChunkType::RiffList, TRIFFChunkType::InfoList);
		if ($info === []) {
			$this->placeChunk($existing, null);
			return;
		}
		$payload = TRIFFChunkType::InfoList;
		foreach ($info as $id => $value) {
			$text = rtrim($value, "\0") . "\0";
			$payload .= substr(str_pad((string) $id, 4), 0, 4) . pack('V', strlen($text)) . $text;
			if (strlen($text) & 1) {
				$payload .= "\0"; // pad to an even length
			}
		}
		$this->placeChunk($existing, new (static::ListClass)(TRIFFChunkType::RiffList, strlen($payload), 0, $payload));
	}

	/**
	 * Returns one `LIST INFO` tag.
	 * @param string $id The four-character INFO tag id (e.g. {@see InfoArtist}).
	 * @return ?string The text, or null when the tag is absent.
	 */
	public function getInfoValue(string $id): ?string
	{
		return $this->getInfo()[$id] ?? null;
	}

	/**
	 * Sets (or removes, when null) one `LIST INFO` tag, keeping the others in their order.
	 * @param string $id The four-character INFO tag id (e.g. {@see InfoArtist}).
	 * @param ?string $value The text, or null to remove the tag.
	 */
	public function setInfoValue(string $id, ?string $value): void
	{
		$info = $this->getInfo();
		if ($value === null) {
			unset($info[$id]);
		} else {
			$info[$id] = $value;
		}
		$this->setInfo($info);
	}

	//
	// ─── The metadata carriers ───────────────────────────────────────────────
	//

	/**
	 * Returns the XMP packet text of the `_PMX` chunk.
	 * @return ?string The packet text, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		return $this->getRIFF()->getChunk(TRIFFChunkType::XmpRiff)?->getData();
	}

	/**
	 * Sets (or removes, when null) the XMP packet text of the `_PMX` chunk.
	 * @param ?string $xmp The packet text, or null to drop the chunk.
	 */
	public function setXmpText(?string $xmp): void
	{
		$this->setMetaChunk(TRIFFChunkType::XmpRiff, $xmp);
	}

	/**
	 * Returns the parsed XMP packet of the `_PMX` chunk.
	 * @return ?TXMP The XMP, or null when absent or unparsable.
	 */
	public function getXMP(): ?TXMP
	{
		$text = $this->getXmpText();
		if ($text === null) {
			return null;
		}
		$xmp = static::XmpClass::parse($text);
		return $xmp === false ? null : $xmp;
	}

	/**
	 * Sets (or removes, when null) the XMP packet.
	 * @param ?TXMP $xmp The XMP, or null to drop the chunk.
	 */
	public function setXMP(?TXMP $xmp): void
	{
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Returns the digitization timestamp of the `IDIT` chunk.
	 * @return ?string The timestamp text, or null when absent.
	 */
	public function getDigitizationTime(): ?string
	{
		$data = $this->getRIFF()->getChunk(TRIFFChunkType::DigitizationTime)?->getData();
		return $data === null ? null : rtrim($data, "\0");
	}

	/**
	 * Sets (or removes, when null) the digitization timestamp of the `IDIT` chunk.
	 * @param ?string $value The timestamp text, or null to drop the chunk.
	 */
	public function setDigitizationTime(?string $value): void
	{
		$this->setMetaChunk(TRIFFChunkType::DigitizationTime, $value === null ? null : rtrim($value, "\0") . "\0");
	}

	/**
	 * Returns no IPTC: an AVI has no carrier for IIM records.
	 * @return ?TIPTC Always null.
	 */
	public function getIPTC(): ?TIPTC
	{
		return null;
	}

	/**
	 * Refuses an IPTC record set: the AVI file reference defines the INFO tags, and there
	 * is no established RIFF chunk for IIM records.  Rather than accept data it would drop
	 * on {@see save()}, this throws — put the equivalent properties in {@see setXMP() XMP},
	 * which AVI does carry in `_PMX`.
	 * @param ?TIPTC $iptc The IPTC record set; only null is accepted.
	 * @throws TIOException When an IPTC record set is given.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		if ($iptc !== null) {
			throw new TIOException('avi_iptc_unsupported');
		}
	}

	/**
	 * Returns no ICC profile: an AVI has no carrier for one (`ICCP` is WebP's chunk).
	 * @return ?string Always null.
	 */
	public function getICCProfile(): ?string
	{
		return null;
	}

	/**
	 * Refuses an ICC profile: the `ICCP` chunk belongs to the WebP form, and AVI defines
	 * no equivalent.  Rather than accept a profile it would drop on {@see save()}, this
	 * throws.
	 * @param ?string $profile The profile bytes; only null is accepted.
	 * @throws TIOException When a profile is given.
	 */
	public function setICCProfile(?string $profile): void
	{
		if ($profile !== null) {
			throw new TIOException('avi_icc_unsupported');
		}
	}

	//
	// ─── Reading and writing ─────────────────────────────────────────────────
	//

	/**
	 * Lazily reads an AVI from a seekable stream: the headers and metadata chunks are read,
	 * but the `LIST movi` media is kept as a deferred range into the still-open source, so
	 * an AVI far larger than memory opens for a metadata edit.  Pair it with
	 * {@see streamTo()}; the source must stay open and seekable until then.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is not a stream.
	 * @throws TIOException When the stream is not seekable or the form type is not `AVI `.
	 * @return static The lazily parsed AVI.
	 */
	public static function fromStreamLazy(mixed $stream): static
	{
		return static::guardStream(static function () use ($stream): static {
			if (is_resource($stream)) {
				$stream = TStream::fromResource($stream, false);
			}
			if (!$stream instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
			}
			$riff = static::RiffClass::fromStreamLazy($stream, [TRIFFChunkType::RiffList . ':' . TRIFFChunkType::MovieList]);
			if ($riff->getFormType() !== self::FormType) {
				throw new TIOException('avi_invalid', 'RIFF form type is not AVI');
			}
			$avi = Prado::createComponent(static::class);
			$avi->_riff = $riff;
			$avi->readMainHeader();
			return $avi;
		});
	}

	/**
	 * Writes the AVI to a target, copying the deferred `LIST movi` straight from the source
	 * in bounded memory, so an AVI opened with {@see fromStreamLazy()} is rewritten around
	 * a metadata edit without holding its media.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			return $this->getRIFF()->streamTo($target);
		});
	}

	/**
	 * Rebuilds the AVI from its RIFF container.
	 * @return string The composed AVI bytes.
	 */
	protected function compose(): string
	{
		return $this->getRIFF()->toBinary();
	}

	/**
	 * Parses the RIFF/`AVI ` container and reads the main header.
	 * @throws TIOException When the bytes are not a RIFF container of the `AVI ` form.
	 */
	protected function parse(): void
	{
		$riff = static::RiffClass::fromString($this->getBytesDirect());
		if ($riff->getFormType() !== self::FormType) {
			throw new TIOException('avi_invalid', 'RIFF form type is not AVI');
		}
		$this->_riff = $riff;
		$this->readMainHeader();
	}

	/**
	 * Reads the frame dimensions, frame count, and frame period from the `avih` main header
	 * inside `LIST hdrl`.  A file without one keeps them unknown rather than guessing.
	 */
	private function readMainHeader(): void
	{
		$avih = $this->getRIFF()->getList(TRIFFChunkType::HeaderList)?->getChunk(TRIFFChunkType::AviHeader)?->getData();
		if ($avih === null || strlen($avih) < self::MainHeaderLength) {
			return;
		}
		$fields = unpack('VmicroSecPerFrame/VmaxBytesPerSec/VpaddingGranularity/Vflags/VtotalFrames/VinitialFrames/Vstreams/VsuggestedBufferSize/Vwidth/Vheight', $avih);
		$this->_microSecPerFrame = $fields['microSecPerFrame'];
		$this->_totalFrames = $fields['totalFrames'];
		$this->setWidthDirect($fields['width']);
		$this->setHeightDirect($fields['height']);
	}

	//
	// ─── Placement: the media list never moves ───────────────────────────────
	//

	/**
	 * Indicates whether the file's chunks may simply be rearranged, which is the exception to
	 * the never-move rule: it holds when **every structure that addresses the media can be
	 * shown to survive the move**, and for an AVI that comes down to two questions.
	 *
	 * - Is there an OpenDML index?  `indx` super-indexes and the `ix##` chunks they point at
	 *   hold **file-absolute** positions, so a move invalidates them.  A file carrying one is
	 *   refused.  Only `indx` is looked for: `ix##` chunks exist only in files that also carry
	 *   an `indx`, and finding them would mean reading the media this class never reads.
	 * - Are the `idx1` offsets relative to `movi`?  Both conventions are in the wild.  A
	 *   relative table stays correct however far the media moves, because every entry is
	 *   measured from the list's own start; an absolute one does not, so it is refused.
	 *
	 * The test compares the table's first entry against where the media list's first chunk
	 * actually sits, which is a fact the parse already knows.  A **deferred** media list has
	 * not been read, so nothing can be proven about it and the answer is no.
	 * @return bool Whether chunks may be moved rather than fitted into the file's padding.
	 */
	public function getCanRearrange(): bool
	{
		if ($this->getHasMovieSegments()) {
			return false;   // the chunks after the first lie where an index says they do
		}
		if ($this->getRIFF()->getList(TRIFFChunkType::HeaderList)?->getChunk(TRIFFChunkType::OpenDmlIndex) !== null) {
			return false;
		}
		foreach ($this->getRIFF()->getList(TRIFFChunkType::HeaderList)?->getChunks() ?? [] as $child) {
			if ($child instanceof TRIFFList && $child->getChunk(TRIFFChunkType::OpenDmlIndex) !== null) {
				return false;   // an OpenDML super-index inside a stream list
			}
		}
		$index = $this->getRIFF()->getChunk(TRIFFChunkType::Index);
		if ($index === null) {
			return true;   // nothing addresses the media at all
		}
		$movi = $this->findMoviIndex();
		$list = $movi === null ? null : $this->getRIFF()->getChunks()[$movi];
		if (!$list instanceof TRIFFList || strlen($index->getData()) < self::IndexEntryLength) {
			return false;   // a deferred or absent media list proves nothing
		}
		$first = $list->getChunks()[0] ?? null;
		if ($first === null) {
			return false;
		}
		$stored = (int) unpack('V', substr($index->getData(), 8, 4))[1];
		return $stored === $first->getOffset() - self::MinimumChunk - $list->getOffset();
	}

	/**
	 * Returns the index of the top-level chunk of an id, optionally narrowed to a `LIST` of
	 * a list type.
	 * @param string $id The four-character chunk id.
	 * @param ?string $listType The list type to match, or null for any chunk of the id.
	 * @return ?int The index within the container's chunks, or null when absent.
	 */
	private function findChunkIndex(string $id, ?string $listType = null): ?int
	{
		foreach ($this->getRIFF()->getChunks() as $i => $chunk) {
			if ($chunk->getType() !== $id) {
				continue;
			}
			if ($listType === null || ($chunk instanceof TRIFFList && $chunk->getListType() === $listType)) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * Returns the index of the `LIST movi` media list, which the writer holds in place.  A
	 * deferred `LIST` is it by construction: {@see fromStreamLazy()} defers that list alone.
	 * @return ?int The index within the container's chunks, or null when there is no media.
	 */
	private function findMoviIndex(): ?int
	{
		foreach ($this->getRIFF()->getChunks() as $i => $chunk) {
			if ($chunk->getType() !== TRIFFChunkType::RiffList) {
				continue;
			}
			if ($chunk->getIsDeferred() || ($chunk instanceof TRIFFList && $chunk->getListType() === TRIFFChunkType::MovieList)) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * Stores (or drops, when null) a top-level metadata chunk of an id under the placement
	 * rule of {@see placeChunk()}.
	 * @param string $id The four-character chunk id.
	 * @param ?string $data The payload, or null to drop the chunk.
	 */
	protected function setMetaChunk(string $id, ?string $data): void
	{
		$existing = $this->findChunkIndex($id);
		$this->placeChunk($existing, $data === null ? null : new (static::ChunkClass)($id, strlen($data), 0, $data));
	}

	/**
	 * Puts a metadata chunk into the container without moving the `LIST movi` media, which
	 * `idx1` and any OpenDML index address:
	 *
	 * - a chunk that is not there yet is appended at the end, past everything;
	 * - a chunk that sits after the media is rewritten (or removed) where it is, since
	 *   nothing addresses what follows the media;
	 * - a chunk before the media is rewritten **in its own slot whenever it fits**: exactly,
	 *   or shorter with a `JUNK` chunk filling what is left over, which holds every later byte
	 *   still while keeping the metadata where a reader expects it;
	 * - a chunk that does not fit vacates its slot to `JUNK` and then looks for room in the
	 *   file's **other** padding, which is space already set aside and so costs nothing to
	 *   fill; adjacent padding is merged first, so two small runs can serve one larger write;
	 * - only when no padding can take it is the chunk appended at the end.
	 *
	 * @param ?int $index The index of the chunk being replaced, or null when there is none.
	 * @param ?TImageChunk $chunk The chunk to store, or null to drop the existing one.
	 */
	private function placeChunk(?int $index, ?TImageChunk $chunk): void
	{
		$riff = $this->getRIFF();
		if ($this->getCanRearrange()) {
			$this->rearrangeChunk($index, $chunk);
			return;
		}
		// Where the movie continues in further RIFF chunks, the first keeps its length
		// whatever is written: its end is no longer past every offset.
		$held = $this->getHasMovieSegments();
		if ($index === null) {
			if ($chunk !== null && !$this->placeInPadding($chunk)) {
				$this->assertMayGrow();
				$riff->addChunk($chunk);   // nothing moves: the end is past every offset
			}
			return;
		}
		$chunks = $riff->getChunks();
		$movi = $this->findMoviIndex();
		$existing = $chunks[$index];
		if (!$held && ($movi === null || $index > $movi)) {
			// Past the media, so the bytes are free to change length.
			if ($chunk === null) {
				unset($chunks[$index]);
			} else {
				$chunks[$index] = $chunk;
			}
			$riff->setChunks($chunks);
			return;
		}
		$gap = $chunk === null ? null : self::slotGap($this->wholeSize($existing->getSize()), $this->wholeSize(strlen($chunk->getData())));
		if ($gap !== null) {
			// It fits where it is, so the media stays put; anything left over becomes padding.
			$chunks[$index] = $chunk;
			if ($gap > 0) {
				array_splice($chunks, $index + 1, 0, [$this->junk($gap - self::MinimumChunk)]);
			}
			$riff->setChunks($chunks);
			return;
		}
		// It outgrew its own slot, so the slot becomes padding and the chunk looks for room
		// among the file's other padding before resorting to the end.
		$before = $chunks;
		$chunks[$index] = $this->junk($existing->getSize());
		$riff->setChunks($chunks);
		$this->mergeAdjacentPadding();
		if ($chunk !== null && !$this->placeInPadding($chunk)) {
			if ($held) {
				$riff->setChunks($before);   // undone: a write that is refused leaves the file as it was
			}
			$this->assertMayGrow();
			$riff->addChunk($chunk);
		}
	}

	/**
	 * Tells whether a scrub removes the data a stream holds for its codec.
	 * @return bool Whether it does; false unless {@see setRemoveStreamData()} asked for it.
	 */
	public function getRemoveStreamData(): bool
	{
		return $this->_removeStreamData;
	}

	/**
	 * Says whether a scrub removes the data a stream holds for its codec: the `strd` chunk
	 * of a stream, where it does not begin as a camera's does
	 * ({@see CameraStreamData}; that goes with the maker notes).  It does not unless this
	 * is asked for.  What the chunk holds is the codec's to say and nothing here reads it;
	 * some codecs cannot play the stream without it, and a scrubbed movie is to stay one
	 * that plays.  It may as well hold what identifies someone -- a licence, the name of a
	 * device -- so {@see getStreamDataLength()} says how much of it a file holds.  Asked
	 * for, it is an unknown block like any other: {@see getUnreadData()} reports it and a
	 * scrub of {@see TPrivacyCategory::UnknownBlock} puts padding in its place.
	 * @param bool $value Whether a scrub removes it.
	 */
	public function setRemoveStreamData(bool $value): void
	{
		$this->_removeStreamData = $value;
	}

	/**
	 * Returns how much data the streams hold for their codecs, which a scrub leaves unless
	 * {@see setRemoveStreamData()} says otherwise.
	 * @return int The bytes of it, zero where there is none.
	 */
	public function getStreamDataLength(): int
	{
		$length = 0;
		foreach ($this->classifyHeaderChunks() as [$list, $index, $name]) {
			if ($name === self::CodecStreamData) {
				$length += $list->getChunks()[$index]->getHeldSize();
			}
		}
		return $length;
	}

	/**
	 * Indicates whether the movie continues in further RIFF chunks after its first, as an
	 * OpenDML file longer than one chunk may be does: chunks of the form `AVIX`, each
	 * holding more of the media.  They are the movie as much as the first is -- kept by
	 * every write and by a scrub of everything -- and an index addresses them by where
	 * they lie, so the first chunk may not change its length ahead of them.
	 * @return bool Whether `AVIX` chunks follow the first.
	 */
	public function getHasMovieSegments(): bool
	{
		return $this->getRIFF()->getSegmentForm() === TRIFFChunkType::OpenDmlSegment;
	}

	/**
	 * Refuses a write that would lengthen the first RIFF chunk of a movie that continues
	 * in further ones ({@see getHasMovieSegments()}).
	 * @throws TIOException When a longer first chunk would move the ones after it.
	 */
	protected function assertMayGrow(): void
	{
		if ($this->getHasMovieSegments()) {
			throw new TIOException('avi_segments_stay');
		}
	}

	/**
	 * Removes top-level chunks, all in one pass, by the rule {@see placeChunk()} removes
	 * one by: a chunk the media does not depend on staying where it is leaves the file, and
	 * the slot of any other becomes padding, joined to the padding beside it.  Removed one
	 * at a time, each cost a reading of the whole chunk list and a merge of its padding, and
	 * a file states how many there are: twenty thousand empty chunks held a scrub for longer
	 * than a request may run.
	 * @param int[] $indexes The places of the chunks among the top-level chunks.
	 */
	protected function removeChunks(array $indexes): void
	{
		$riff = $this->getRIFF();
		$chunks = $riff->getChunks();
		$free = $this->getCanRearrange();
		$movi = $this->getHasMovieSegments() ? PHP_INT_MAX : $this->findMoviIndex();   // every chunk is ahead of the further segments
		$padded = false;
		foreach ($indexes as $index) {
			if ($free || $movi === null || $index > $movi) {
				unset($chunks[$index]);
				continue;
			}
			$chunks[$index] = $this->junk($chunks[$index]->getSize());
			$padded = true;
		}
		$riff->setChunks($chunks);
		if ($padded) {
			$this->mergeAdjacentPadding();
		}
	}

	/**
	 * Writes a chunk into the file's existing padding, if any of it is the right size.  A
	 * `JUNK` chunk is space the file has already set aside, so filling it moves nothing:
	 * every byte before and after stays exactly where it was.  The smallest padding that can
	 * take the chunk is used, which leaves the larger runs intact for a larger write later.
	 * @param TImageChunk $chunk The chunk to place.
	 * @return bool Whether a padding chunk took it.
	 */
	protected function placeInPadding(TImageChunk $chunk): bool
	{
		$riff = $this->getRIFF();
		$want = $this->wholeSize(strlen($chunk->getData()));
		$best = null;
		$bestGap = null;
		foreach ($riff->getChunks() as $i => $candidate) {
			if ($candidate->getType() !== TRIFFChunkType::Junk) {
				continue;
			}
			$gap = self::slotGap($this->wholeSize($candidate->getSize()), $want);
			if ($gap !== null && ($bestGap === null || $gap < $bestGap)) {
				$best = $i;
				$bestGap = $gap;
			}
		}
		if ($best === null || $bestGap === null) {
			return false;
		}
		$chunks = $riff->getChunks();
		$chunks[$best] = $chunk;
		if ($bestGap > 0) {
			array_splice($chunks, $best + 1, 0, [$this->junk($bestGap - self::MinimumChunk)]);
		}
		$riff->setChunks($chunks);
		return true;
	}

	/**
	 * Joins neighbouring padding chunks into one.  Two adjacent `JUNK` chunks occupy the same
	 * bytes as a single one of their combined length, so merging them moves nothing and turns
	 * two slots too small to be useful into one that may not be.
	 */
	protected function mergeAdjacentPadding(): void
	{
		$merged = [];
		foreach ($this->getRIFF()->getChunks() as $chunk) {
			$last = $merged === [] ? null : $merged[count($merged) - 1];
			if ($chunk->getType() === TRIFFChunkType::Junk && $last !== null && $last->getType() === TRIFFChunkType::Junk) {
				$merged[count($merged) - 1] = $this->junk($this->wholeSize($last->getSize()) + $this->wholeSize($chunk->getSize()) - self::MinimumChunk);
				continue;
			}
			$merged[] = $chunk;
		}
		$this->getRIFF()->setChunks($merged);
	}

	/**
	 * Returns the whole on-disk length of a chunk: its header, its payload, and the byte that
	 * pads an odd payload to an even length.
	 * @param int $payload The payload length.
	 * @return int The whole length.
	 */
	protected function wholeSize(int $payload): int
	{
		return self::MinimumChunk + $payload + ($payload & 1);
	}

	/**
	 * Returns how many bytes a replacement leaves over in the slot it is written into, or
	 * null when it cannot be written there at all.  Nothing left over is a perfect fit; what
	 * is left over must be enough for a padding chunk's own header, so a slot that frees
	 * fewer bytes than {@see MinimumChunk} has to be vacated rather than reused.
	 * @param int $slot The whole length available.
	 * @param int $want The whole length to write.
	 * @return ?int The bytes left over, or null when the replacement does not fit.
	 */
	protected static function slotGap(int $slot, int $want): ?int
	{
		$gap = $slot - $want;
		return ($gap === 0 || $gap >= self::MinimumChunk) ? $gap : null;
	}

	/**
	 * Builds a padding chunk of a payload length.
	 * @param int $payload The payload length.
	 * @return TImageChunk The padding chunk.
	 */
	protected function junk(int $payload): TImageChunk
	{
		return new (static::ChunkClass)(TRIFFChunkType::Junk, $payload, 0, str_repeat("\0", $payload));
	}

	/**
	 * Removes the identifying INFO tags and the digitization timestamp, leaving every field
	 * that describes the video itself.  The XMP packet is scrubbed by the base class through
	 * {@see getXMP()}/{@see setXMP()}.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of fields removed.
	 */
	protected function clearFormatPrivateData(int $types): int
	{
		$removed = 0;
		foreach (array_keys(self::TagLists) as $listType) {
			$tags = $this->readTagList($listType);
			$kept = array_filter($tags, fn (string $id): bool => ($this->tagCategory($listType, $id) & $types) === 0, ARRAY_FILTER_USE_KEY);
			if (count($kept) < count($tags)) {
				$this->writeTagList($listType, $kept);
				$removed += count($tags) - count($kept);
			}
		}
		foreach ($this->classifyHeaderChunks() as [$list, $index, , $category]) {
			if ($category & $types & ~TPrivacyCategory::Unread) {
				$this->blankHeaderChunk($list, $index);
				$removed++;
			}
		}
		if (($types & TPrivacyCategory::Timestamp) && $this->getDigitizationTime() !== null) {
			$this->setDigitizationTime(null);
			$removed++;
		}
		return $removed;
	}

	/**
	 * Returns the tags of a list of tags at the top level, each as the bytes it holds.
	 * @param string $listType The list type: `INFO` or `exif`.
	 * @return array<string, string> The tags in file order, by id; none when the list is absent.
	 */
	protected function readTagList(string $listType): array
	{
		$tags = [];
		foreach ($this->getRIFF()->getList($listType)?->getChunks() ?? [] as $chunk) {
			$tags[$chunk->getType()] = $chunk->getData();
		}
		return $tags;
	}

	/**
	 * Writes a list of tags in the place of the one the file holds, each tag as the bytes
	 * given.  None drops the list.
	 * @param string $listType The list type: `INFO` or `exif`.
	 * @param array<string, string> $tags The tags, by id.
	 */
	protected function writeTagList(string $listType, array $tags): void
	{
		$existing = $this->findChunkIndex(TRIFFChunkType::RiffList, $listType);
		if ($tags === []) {
			$this->placeChunk($existing, null);
			return;
		}
		$payload = $listType;
		foreach ($tags as $id => $data) {
			$payload .= substr(str_pad((string) $id, 4), 0, 4) . pack('V', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		}
		$this->placeChunk($existing, new (static::ListClass)(TRIFFChunkType::RiffList, strlen($payload), 0, $payload));
	}

	/**
	 * Says what a tag of a list of tags is to a scrub.
	 * @param string $listType The list type: `INFO` or `exif`.
	 * @param int|string $id The tag's four-character id.
	 * @return int 0 for a tag that is kept, the {@see TPrivacyCategory} flag that removes
	 *   it, or {@see TPrivacyCategory::UnknownBlock} for one in neither list.
	 */
	protected function tagCategory(string $listType, int|string $id): int
	{
		[$private, $kept] = self::TagLists[$listType];
		foreach ($private as $category => $ids) {
			if (in_array((string) $id, $ids, true)) {
				return $category;
			}
		}
		return in_array((string) $id, $kept, true) ? 0 : TPrivacyCategory::UnknownBlock;
	}

	/**
	 * Says which chunks of the header list a scrub should know of, in it and in the
	 * lists of its streams.  The header says how the streams are stored and played; it
	 * also has room for a name for each stream, for data a codec or a camera keeps for
	 * itself, and for anything else a writer puts there.
	 * @return array<int, array{0: TRIFFList, 1: int, 2: string, 3: int, 4: string}> For
	 *   each: the list holding it, its place there, the name of its kind, the
	 *   {@see TPrivacyCategory} flag that removes it (zero for one that is kept), and what
	 *   it is.
	 */
	protected function classifyHeaderChunks(): array
	{
		$found = [];
		$header = $this->getRIFF()->getList(TRIFFChunkType::HeaderList);
		$pending = $header === null ? [] : [$header];
		while ($pending !== []) {
			$list = array_pop($pending);
			foreach ($list->getChunks() as $index => $chunk) {
				$type = $chunk->getType();
				if ($chunk instanceof TRIFFList) {
					if (in_array($chunk->getListType(), self::HeaderLists, true)) {
						$pending[] = $chunk;
					} else {
						$found[] = [$list, $index, 'lists in the header not read', TPrivacyCategory::UnreadCarrier, 'a list where the header has none this library reads'];
					}
				} elseif ($type === 'strn') {
					$found[] = [$list, $index, 'stream names', TPrivacyCategory::Description, 'the name a stream was given'];
				} elseif ($type === TRIFFChunkType::Junk) {
					if (trim($chunk->getData(), "\0") !== '') {
						$found[] = [$list, $index, 'padding that holds data', TPrivacyCategory::UnknownBlock, 'bytes left where padding is declared'];
					}
				} elseif ($type === TRIFFChunkType::StreamData) {
					if (in_array(substr($chunk->getData(), 0, 4), self::CameraStreamData, true)) {
						$found[] = [$list, $index, 'camera stream data', TPrivacyCategory::MakerNote, 'what a camera keeps for itself in a stream'];
					} else {
						// The codec's, and kept: listed under no flag unless the caller asked.
						$found[] = [$list, $index, self::CodecStreamData, $this->_removeStreamData ? TPrivacyCategory::UnknownBlock : 0, 'what a stream keeps for its codec'];
					}
				} elseif (!in_array($type, self::KnownHeaderChunks, true)) {
					$found[] = [$list, $index, 'header chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a chunk of the header this library knows'];
				}
			}
		}
		return $found;
	}

	/**
	 * Empties a chunk of the header list where it lies: padding of the same length takes
	 * its place, so the header keeps its length and the media after it does not move.
	 * @param TRIFFList $list The list holding the chunk.
	 * @param int $index The chunk's place in it.
	 */
	protected function blankHeaderChunk(TRIFFList $list, int $index): void
	{
		$chunks = $list->getChunks();
		$chunks[$index] = $this->junk($chunks[$index]->getSize());
		$list->setChunks($chunks);
	}

	/**
	 * Finds what an AVI holds that this class does not read
	 * ({@see classifyUnreadChunks()}).  Each is removed the way any chunk here is: where
	 * the media or an index would move, its place is left as padding.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$chunks = $this->getRIFF()->getChunks();
		$kinds = [];
		foreach ($this->classifyUnreadChunks() as $index => [$name, $category, $what]) {
			$kinds[$name] ??= [$category, $what, 0, 0];
			$kinds[$name][2]++;
			$kinds[$name][3] += $chunks[$index]->getHeldSize();
		}
		foreach ($this->classifyHeaderChunks() as [$list, $index, $name, $category, $what]) {
			if ($category & TPrivacyCategory::Unread) {
				$kinds[$name] ??= [$category, $what, 0, 0];
				$kinds[$name][2]++;
				$kinds[$name][3] += $list->getChunks()[$index]->getHeldSize();
			}
		}
		$found = [];
		// The further RIFF chunks of an OpenDML movie are the movie; after any other AVI
		// they are an appended file, like the bytes that are no chunk at all.
		$trailing = $this->getRIFF()->getTrailingLength() + ($this->getHasMovieSegments() ? 0 : $this->getRIFF()->getSegmentsLength());
		if ($trailing > 0) {
			$found['data after the end of the movie'] = [
				TPrivacyCategory::TrailingData,
				sprintf('%d bytes that are no part of the movie', $trailing),
				function (): void {
					if (!$this->getHasMovieSegments()) {
						$this->getRIFF()->removeSegments();
					}
					$this->getRIFF()->removeTrailingData();
				},
			];
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes]) {
			$found[$name] = [$category, self::describeUnread($count, 'chunk', $bytes, $what), function () use ($name): void {
				// Found afresh, since removing another kind first has moved these, and then
				// all removed together.
				$this->removeChunks(array_keys(array_filter($this->classifyUnreadChunks(), static fn (array $kind): bool => $kind[0] === $name)));
				foreach ($this->classifyHeaderChunks() as [$list, $index, $kind]) {
					if ($kind === $name) {
						$this->blankHeaderChunk($list, $index);
					}
				}
			}];
		}
		foreach (array_keys(self::TagLists) as $listType) {
			$unknown = fn (): array => array_filter(
				$this->readTagList($listType),
				fn (string $id): bool => $this->tagCategory($listType, $id) === TPrivacyCategory::UnknownBlock,
				ARRAY_FILTER_USE_KEY,
			);
			if ($unknown() !== []) {
				$found["$listType tags of unknown purpose"] = [
					TPrivacyCategory::UnknownBlock,
					self::describeUnread(count($unknown()), 'tag', array_sum(array_map('strlen', $unknown())), 'not a tag this library knows'),
					fn () => $this->writeTagList($listType, array_diff_key($this->readTagList($listType), $unknown())),
				];
			}
		}
		return $found;
	}

	/**
	 * Lists the copies of the Exif block and the XMP packet after the first of each.
	 * @return array<int, array{0: string, 1: string, 2: \Closure}> The copies by the place
	 *   of each, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		$seen = false;
		foreach ($this->getRIFF()->getChunks() as $index => $chunk) {
			if ($chunk->getType() !== TRIFFChunkType::XmpRiff) {
				continue;
			}
			if ($seen) {
				$copies[$index] = ['XMP', $chunk->getData(), function (string $bytes) use ($chunk): void {
					// Found afresh: an earlier write may have left padding that moved it.
					$index = array_search($chunk, $this->getRIFF()->getChunks(), true);
					$this->placeChunk((int) $index, new (static::ChunkClass)(TRIFFChunkType::XmpRiff, strlen($bytes), 0, $bytes));
				}];
			}
			$seen = true;
		}
		return $copies;
	}

	/**
	 * Says which top-level chunks a scrub should know of.  An `INFO` list, an XMP chunk
	 * or a digitization time after the first is an unread carrier, since only the first
	 * of each is read; a chunk that is not a list, padding, an index or one of those is a
	 * block of unknown purpose.
	 * @return array<int, array{0: string, 1: int, 2: string}> By the chunk's place in the
	 *   file: the name of its kind, the {@see TPrivacyCategory::Unread} flag, and what it is.
	 */
	protected function classifyUnreadChunks(): array
	{
		$unread = [];
		$seen = [];
		// The second copies that are read are cleaned by category, and are not unread.
		$further = $this->findReadCopies();
		foreach ($this->getRIFF()->getChunks() as $index => $chunk) {
			$type = $chunk->getType();
			$key = $chunk instanceof TRIFFList ? $type . ':' . $chunk->getListType() : $type;
			if (in_array($key, self::ReadOnceChunks, true)) {
				if (isset($seen[$key]) && !isset($further[$index])) {
					$unread[$index] = ['metadata chunks not read', TPrivacyCategory::UnreadCarrier, 'a second copy, where only the first is read'];
				}
				$seen[$key] = true;
			} elseif ($chunk instanceof TRIFFList && !in_array($chunk->getListType(), self::KnownLists, true)) {
				$unread[$index] = ['lists of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a list this library knows'];
			} elseif ($type === TRIFFChunkType::Junk && trim($chunk->getData(), "\0") !== '') {
				$unread[$index] = ['padding that holds data', TPrivacyCategory::UnknownBlock, 'bytes left where padding is declared'];
			} elseif (!in_array($type, self::KnownChunks, true)) {
				$unread[$index] = ['chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a chunk this library knows'];
			}
		}
		return $unread;
	}

	/**
	 * Writes a chunk the straightforward way, for a file that has been shown to tolerate its
	 * contents moving: the chunk simply replaces, is removed, or is inserted before the media
	 * list, and everything after it shifts.  No padding is left behind and the file grows or
	 * shrinks by exactly what changed.
	 * @param ?int $index The index of the chunk being replaced, or null when there is none.
	 * @param ?TImageChunk $chunk The chunk to store, or null to drop the existing one.
	 */
	protected function rearrangeChunk(?int $index, ?TImageChunk $chunk): void
	{
		$riff = $this->getRIFF();
		$chunks = $riff->getChunks();
		if ($index !== null) {
			if ($chunk === null) {
				unset($chunks[$index]);
			} else {
				$chunks[$index] = $chunk;
			}
			$riff->setChunks($chunks);
			return;
		}
		if ($chunk === null) {
			return;
		}
		$movi = $this->findMoviIndex();
		if ($movi === null) {
			$riff->addChunk($chunk);
			return;
		}
		array_splice($chunks, $movi, 0, [$chunk]);   // metadata belongs ahead of the media
		$riff->setChunks($chunks);
	}
}
