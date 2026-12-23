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
 * smaller: a shortfall of two, four or six bytes, or of any number under eight where a chunk
 * was written with no byte to pad it, falls back to moving.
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

	/** The bytes of a `BITMAPINFOHEADER`, the least a video stream's format chunk opens with. */
	public const BitmapHeaderLength = 40;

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
	 * @var class-string<TRIFFTags> The class that says what a scrub makes of the tags of the
	 *   `INFO` and `exif` lists.  A subclass names its own here to have that used instead.
	 */
	public const TagsClass = TRIFFTags::class;

	/** How much of media left in its source is read at a time to go through the headers of its chunks. */
	public const HeaderWindow = 4096;

	/** The name a scrub's report gives the bytes a list ends with that are no whole chunk. */
	public const ListRemainders = 'bytes of a list that are no chunk';

	/** @var string[] The lists a file holds at its top level that this class knows: the header, the media, and the two lists of tags. */
	public const KnownLists = [TRIFFChunkType::HeaderList, TRIFFChunkType::MovieList, TRIFFChunkType::InfoList, TRIFFChunkType::ExifList];

	/**
	 * @var array<string, string[]> The chunks that say how the streams are stored and played,
	 *   by the type of the list each has its place in.  A reader takes the first of each
	 *   there, and none in another list: a format chunk in the OpenDML header, or a second
	 *   one of a stream, is no format.
	 */
	public const KnownHeaderChunks = [
		TRIFFChunkType::HeaderList => [TRIFFChunkType::AviHeader, TRIFFChunkType::OpenDmlIndex],
		TRIFFChunkType::StreamList => [TRIFFChunkType::StreamHeader, TRIFFChunkType::StreamFormat, TRIFFChunkType::StreamData, TRIFFChunkType::OpenDmlIndex, 'vprp'],
		'odml' => ['dmlh'],
	];

	/** @var int[] The compressions of a bitmap that is not coded: its header is as long as it says, and holds nothing of a codec's. */
	public const PlainBitmaps = [0, 1, 2, 3, 6];

	/** @var int[] The lengths a bitmap header is defined at, from `BITMAPINFOHEADER` to `BITMAPV5HEADER`. */
	public const BitmapHeaderLengths = [40, 52, 56, 64, 108, 124];

	/** The bytes an OpenDML index opens with, before its entries. */
	public const OpenDmlIndexHeader = 24;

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

	/** @var string[] The top-level chunks this class knows besides those and the lists: padding and the index.  The size table of a 64-bit container is known in one, and nowhere else. */
	public const KnownChunks = [TRIFFChunkType::Junk, TRIFFChunkType::Index];

	/** @var string What a digitization time kept in the header list is called where it is reported. */
	public const HeaderTimes = 'digitization times in the header';

	/** @var string What the chunks the media holds that are no media are called where they are reported. */
	public const StrayMediaChunks = 'chunks in the media that are no media';

	/**
	 * The first byte of what is blank after a chunk the file has no pad byte for, the rest
	 * of it zeros.  Were it a zero too, the first byte of the padding chunk would itself be
	 * read as that pad ({@see TRIFF::readPad()}), and what follows lost.
	 */
	public const PaddingMark = "\xFF";

	/** @var string The list type of the lists a media list groups its chunks in. */
	public const RecordList = 'rec ';

	/** @var string What the chunks of the media named for a stream the header has no list for are called where they are reported. */
	public const UnlistedMedia = 'media of streams the header does not list';

	/**
	 * The two characters that name a stream in the id of a chunk of the media, as a
	 * pattern: two hex digits, as Video for Windows writes them, or FFmpeg's tens and
	 * units, whose tens past nine are the characters after `9` ({@see streamDigits()}).
	 */
	public const StreamPattern = '(?:[0-9A-Fa-f]{2}|[:-I][0-9])';

	/**
	 * @var array<string, string[]> What the two characters after the digits of a chunk of
	 *   the media are, by the kind of its stream: a video stream's chunks are frames
	 *   (`db` uncompressed, `dc` compressed), changes of its palette (`pc`) and the
	 *   subtitles a widely used writer keeps in a stream of that kind (`sb`); a sound
	 *   stream's are sound (`wb`); a text stream's are text (`tx`, `sb`).  The standard index
	 *   of OpenDML is any stream's.  A stream of a kind not named here may hold any.
	 */
	public const StreamChunkCodes = [
		'vids' => ['db', 'dc', 'pc', 'sb'],
		'auds' => ['wb'],
		'txts' => ['tx', 'sb'],
	];

	/** @var ?TRIFF The underlying RIFF container, or null before a parse. */
	private ?TRIFF $_riff = null;

	/** @var bool Whether a scrub removes the data a stream holds for its codec. */
	private bool $_removeStreamData = false;

	/** @var bool Whether a scrub removes the media of a stream the header has no list for. */
	private bool $_removeUnlistedMedia = false;

	/** @var ?int The total frame count from the main header. */
	private ?int $_totalFrames = null;

	/** @var ?int The frame period in microseconds, from the main header. */
	private ?int $_microSecPerFrame = null;

	/**
	 * Copies the RIFF container with the file ({@see TRIFF::__clone()}).  What was
	 * last found of its media is known by the list it was found in, and is found again.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_riff = $this->_riff === null ? null : clone $this->_riff;
		$this->_window = [null, 0, ''];
		$this->_standardIndex = [null, 0, false];
	}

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
			$info[$chunk->getType()] ??= rtrim($chunk->getData(), "\0");   // the first of an id is the one read
		}
		return $info;
	}

	/**
	 * Replaces the `LIST INFO` tags wholesale, writing each value as the NUL-terminated
	 * string the format stores.  An empty array drops the list.  A tag holds text: a number
	 * is written as its digits, and any other value is refused before anything is changed.
	 * @param array<string, float|int|string> $info The INFO tags, each keyed by its four-character id.
	 * @throws TInvalidDataTypeException When a value is not text.
	 */
	public function setInfo(array $info): void
	{
		$tags = [];
		foreach ($info as $id => $value) {
			$tags[] = $this->makeTag((string) $id, self::tagText($id, $value));
		}
		$this->placeChunk($this->findChunkIndex(TRIFFChunkType::RiffList, TRIFFChunkType::InfoList), $tags === [] ? null : $this->makeList(TRIFFChunkType::InfoList, $tags));
	}

	/**
	 * Gives the text a tag is to hold, refusing a value that is none: one that was taken
	 * stopped the write with an Error.
	 * @param int|string $id The id the value was given for.
	 * @param mixed $value The value.
	 * @throws TInvalidDataTypeException When the value is neither text nor a number.
	 * @return string The text.
	 */
	private static function tagText(int|string $id, mixed $value): string
	{
		if (!is_string($value) && !is_int($value) && !is_float($value)) {
			throw new TInvalidDataTypeException('avi_info_value_invalid', $id, get_debug_type($value));
		}
		return (string) $value;
	}

	/**
	 * Builds an INFO tag: its text as the NUL-terminated string the format stores.
	 * @param string $id The four-character tag id; padded or cut to four characters.
	 * @param string $value The text.
	 * @return TImageChunk The tag.
	 */
	protected function makeTag(string $id, string $value): TImageChunk
	{
		$text = rtrim($value, "\0") . "\0";
		return new (static::ChunkClass)(substr(str_pad($id, 4), 0, 4), strlen($text), 0, $text);
	}

	/**
	 * Builds a list of chunks in the byte order of the file.
	 * @param string $listType The four-character list type.
	 * @param array<int, TImageChunk> $chunks The chunks it holds.
	 * @return TRIFFList The list.
	 */
	protected function makeList(string $listType, array $chunks): TRIFFList
	{
		$list = new (static::ListClass)(TRIFFChunkType::RiffList, 4, 0, $listType, 0, $this->getRIFF()->getIsBigEndian());
		$list->setChunks($chunks);
		return $list;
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
	 * Sets (or removes, when null) one `LIST INFO` tag.  The others stay as the chunks they
	 * are, in their order: a tag is written where the first of its id stood, or after the
	 * last tag when the list has none, and any further tag of that id goes, so that the list
	 * holds one value for it.  Removing a tag the list does not hold writes nothing.
	 * @param string $id The four-character INFO tag id (e.g. {@see InfoArtist}).
	 * @param ?string $value The text, or null to remove the tag.
	 */
	public function setInfoValue(string $id, ?string $value): void
	{
		$tag = $value === null ? null : $this->makeTag($id, $value);
		$id = substr(str_pad($id, 4), 0, 4);
		$chunks = $this->getRIFF()->getList(TRIFFChunkType::InfoList)?->getChunks() ?? [];
		$kept = [];
		$found = false;
		foreach ($chunks as $chunk) {
			if ($chunk->getType() !== $id) {
				$kept[] = $chunk;
			} elseif (!$found) {
				$found = true;
				if ($tag !== null) {
					$kept[] = $tag;
				}
			}
		}
		if (!$found && $tag === null) {
			return;
		}
		if (!$found) {
			$kept[] = $tag;
		}
		$this->placeChunk($this->findChunkIndex(TRIFFChunkType::RiffList, TRIFFChunkType::InfoList), $kept === [] ? null : $this->makeList(TRIFFChunkType::InfoList, $kept));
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
	 * Sets (or removes, when null) the XMP packet text of the `_PMX` chunk.  In a movie that
	 * continues in further RIFF chunks a packet has no place but one it fits.  Where the
	 * file holds its packet without the instructions that wrap one, and only they make the
	 * new one longer than that, it is written without them too: a scrub that took a name
	 * out of such a packet handed back a longer one, and threw.  One that is shorter by less
	 * than a padding chunk takes is followed by spaces, to the length of the old.
	 * @param ?string $xmp The packet text, or null to drop the chunk.
	 */
	public function setXmpText(?string $xmp): void
	{
		$held = $xmp === null || !$this->getHasMovieSegments() ? null : $this->getXmpText();
		if ($held !== null && strlen((string) $xmp) > strlen($held) && !str_contains($held, '<?xpacket')) {
			$bare = trim((string) preg_replace('/\A<\?xpacket [^>]*\?>|<\?xpacket [^>]*\?>\z/', '', (string) $xmp));
			$xmp = strlen($bare) <= strlen($held) ? $bare : $xmp;
		}
		if ($held !== null && strlen((string) $xmp) > strlen($held) - self::MinimumChunk) {
			$xmp = str_pad((string) $xmp, strlen($held));
		}
		$this->setMetaChunk(TRIFFChunkType::XmpRiff, $xmp);
	}

	/**
	 * Returns the digitization timestamp of the `IDIT` chunk: the one at the top level of
	 * the file or, where there is none, the first in the header list, which is where the
	 * format puts it.
	 * @return ?string The timestamp text, or null when absent.
	 */
	public function getDigitizationTime(): ?string
	{
		$data = $this->getRIFF()->getChunk(TRIFFChunkType::DigitizationTime)?->getData();
		if ($data === null) {
			foreach ($this->findHeaderTimes() as [$list, $index]) {
				$data = $list->getChunks()[$index]->getData();
				break;
			}
		}
		return $data === null ? null : rtrim($data, "\0");
	}

	/**
	 * Sets (or removes, when null) the digitization timestamp of the `IDIT` chunk.  A file
	 * that keeps it in the header list alone is given the new one there when it is no
	 * longer than the old, at the length the old one had, so that the header keeps its
	 * length and the media does not move.  Otherwise it is written at the top level, and
	 * every one the header holds becomes padding: the file then states one time.
	 * @param ?string $value The timestamp text, or null to drop the chunk.
	 */
	public function setDigitizationTime(?string $value): void
	{
		$text = $value === null ? null : rtrim($value, "\0") . "\0";
		$inHeader = $this->findHeaderTimes();
		if ($text !== null && $inHeader !== [] && $this->getRIFF()->getChunk(TRIFFChunkType::DigitizationTime) === null) {
			[$list, $index] = $inHeader[0];
			$chunks = $list->getChunks();
			$held = $chunks[$index]->getHeldSize();
			if (strlen($text) <= $held) {
				$pad = $chunks[$index]->getPad();
				$chunks[$index] = new (static::ChunkClass)(TRIFFChunkType::DigitizationTime, $held, 0, str_pad($text, $held, "\0"));
				$chunks[$index]->setPad($pad);
				$list->setChunks($chunks);
				$this->blankHeaderChunks(array_slice($inHeader, 1));
				return;
			}
		}
		// Written first: a write that is refused leaves the times the header has.
		$this->setMetaChunk(TRIFFChunkType::DigitizationTime, $text);
		$this->blankHeaderChunks($inHeader);
	}

	/**
	 * Finds the digitization times the header list holds, in it and in the lists of its
	 * streams.
	 * @return array<int, array{0: TRIFFList, 1: int, 2: string, 3: int, 4: string, 5: ?int}>
	 *   Each as {@see classifyHeaderChunks()} gives it.
	 */
	protected function findHeaderTimes(): array
	{
		return array_values(array_filter($this->classifyHeaderChunks(), static fn (array $found): bool => $found[2] === self::HeaderTimes));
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
			if (static::isStreamResource($stream)) {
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
	 * @var array{0: ?TSourceRange, 1: int, 2: string} The part of media left in its source
	 *   that was last read for its chunk headers ({@see headerAt()}): the media, where the
	 *   part starts, and its bytes.
	 */
	private array $_window = [null, 0, ''];

	/**
	 * @var array{0: ?int, 1: int, 2: array<int|string, true>, 3: array<int, string>, 4: array<int|string, string>} The streams the movie has, for
	 *   the walk of its media under way ({@see findStrayMedia()}), as {@see findStreams()}
	 *   gives them.
	 */
	private array $_streams = [null, 0, [], [], []];

	/**
	 * @var array{0: ?TRIFFList, 1: int, 2: bool} The media list last walked for a standard
	 *   index ({@see holdsStandardIndex()}): the list, its length then, and the answer.
	 */
	private array $_standardIndex = [null, 0, false];

	/**
	 * @var array{0: int, 1: int} What the last walk of the media found of
	 *   {@see UnlistedMedia}: how many chunks, and the bytes they hold.
	 */
	private array $_unlisted = [0, 0];

	/**
	 * Tells how many bytes of the file are held: all of one that was read whole, and of
	 * one opened lazily everything but the media left in its source.
	 * @return int The bytes held.
	 */
	protected function getHeldSize(): int
	{
		return $this->getRIFF()->getHeldSize() ?? parent::getHeldSize();
	}

	/**
	 * Tells how many bytes of the file a lazy read left in its source.
	 * @return int The bytes of the media that was not read.
	 */
	protected function getDeferredSize(): int
	{
		return $this->getRIFF()->getDeferredSize();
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
	 * - Is there an OpenDML index anywhere?  `indx` super-indexes and the standard indexes
	 *   they point at (`ix##`, or `##ix` as some writers name them) hold **file-absolute**
	 *   positions, so a move invalidates them.  A file carrying one is refused: an `indx` in
	 *   the header or in a stream's list, a standard index in the media, in a list that
	 *   groups its chunks, or at the top level, and the further RIFF chunks of an OpenDML
	 *   movie.  A standard index needs no super-index to address the media: a writer may
	 *   leave the header without one, and the media moved under such an index was read from
	 *   the wrong bytes.
	 * - Are the `idx1` offsets relative to `movi`?  Both conventions are in the wild.  A
	 *   relative table stays correct however far the media moves, because every entry is
	 *   measured from the list's own start; an absolute one does not, so it is refused.
	 *
	 * The test compares the table's first entry against where the media list's first chunk
	 * actually sits, which is a fact the parse already knows.  A **deferred** media list has
	 * not been read, so nothing can be proven about it and the answer is no, with or without
	 * an index.  Only the headers of the media's chunks are read for the standard indexes,
	 * and once for the media as it is.
	 * @return bool Whether chunks may be moved rather than fitted into the file's padding.
	 */
	public function getCanRearrange(): bool
	{
		if ($this->getHasMovieSegments()) {
			return false;   // the chunks after the first lie where an index says they do
		}
		$riff = $this->getRIFF();
		$header = $riff->getList(TRIFFChunkType::HeaderList);
		$lists = $header === null ? [] : [$header, ...array_filter($header->getChunks(), static fn (TImageChunk $chunk): bool => $chunk instanceof TRIFFList)];
		foreach ([...$lists, ...$this->findOuterStreamLists()] as $list) {
			if ($list->getChunk(TRIFFChunkType::OpenDmlIndex) !== null) {
				return false;   // an OpenDML super-index, in the header or a stream's list
			}
		}
		foreach ($riff->getChunks() as $chunk) {
			if (self::isStandardIndex($chunk->getType())) {
				return false;   // a standard index outside the media addresses it all the same
			}
		}
		$movi = $this->findMoviIndex();
		$list = $movi === null ? null : $riff->getChunks()[$movi];
		if ($list !== null && (!$list instanceof TRIFFList || $this->holdsStandardIndex($list))) {
			return false;   // a deferred media list proves nothing
		}
		$index = $riff->getChunk(TRIFFChunkType::Index);
		if ($index === null) {
			return true;   // nothing addresses the media at all
		}
		if ($list === null || strlen($index->getData()) < self::IndexEntryLength || $list->getHeldSize() < 4 + self::MinimumChunk) {
			return false;   // an absent or empty media list proves nothing
		}
		// The first chunk of a list that was read lies after its type: four bytes into it.
		return (int) unpack('V', substr($index->getData(), 8, 4))[1] === 4;
	}

	/**
	 * Finds the stream lists that lie at the top level of the file and not in the header
	 * list: where a writer gave the header a length that ends before its last streams, they
	 * follow it.  A player reads them as the streams they are -- the ones that stop at the
	 * media read the chunks before it whatever list holds them -- so they are the movie's
	 * streams here too, numbered after the header's own, and their chunks are header chunks
	 * like any other.  Taken for lists of no known purpose, they were padding after a scrub,
	 * and the movie had media for a stream with no header.
	 * @return array<int, TRIFFList> The lists, in order.
	 */
	protected function findOuterStreamLists(): array
	{
		return array_values(array_filter($this->getRIFF()->getChunks(), static fn (TImageChunk $chunk): bool => $chunk instanceof TRIFFList && $chunk->getListType() === TRIFFChunkType::StreamList));
	}

	/**
	 * Finds the movie's stream lists in the order of its streams: the ones the header list
	 * holds, then the ones that follow it ({@see findOuterStreamLists()}).
	 * @return array<int, TRIFFList> The lists, the first stream's first.
	 */
	protected function findStreamLists(): array
	{
		$header = $this->getRIFF()->getList(TRIFFChunkType::HeaderList);
		$lists = array_filter($header?->getChunks() ?? [], static fn (TImageChunk $chunk): bool => $chunk instanceof TRIFFList && $chunk->getListType() === TRIFFChunkType::StreamList);
		return [...array_values($lists), ...$this->findOuterStreamLists()];
	}

	/**
	 * Tells whether an id is that of an OpenDML standard index: `ix` and the two digits of
	 * its stream, or the digits first, as some writers name it.
	 * @param string $id The four-character chunk id.
	 * @return bool Whether it is.
	 */
	protected static function isStandardIndex(string $id): bool
	{
		return preg_match('/^(?:ix' . self::StreamPattern . '|' . self::StreamPattern . 'ix)$/D', $id) === 1;
	}

	/**
	 * Tells whether the media list holds a standard index of OpenDML (`ix##` or `##ix`),
	 * directly or in one of its record lists.  Such an index names the chunks of its stream
	 * by their place in the file, so a file that holds one is not rearranged.  A list whose
	 * children have not been read is gone through by its chunk headers where it lies, and
	 * none of it is read into chunks: an edit of the tags of a long movie is not to cost
	 * a part for every frame.  The answer is kept for the list at the length it holds.
	 * @param TRIFFList $movi The media list.
	 * @return bool Whether it holds a standard index.
	 */
	protected function holdsStandardIndex(TRIFFList $movi): bool
	{
		[$of, $length, $holds] = $this->_standardIndex;
		$held = $movi->getHeldSize();
		if ($of !== $movi || $length !== $held) {
			$holds = $this->findStandardIndex($movi, false);
			$this->_standardIndex = [$movi, $held, $holds];
		}
		return $holds;
	}

	/**
	 * Looks for a standard index among the chunks of a list, and of the record lists in it.
	 * @param TRIFFList $list The list.
	 * @param bool $grouped Whether the list is a record list, whose lists are not looked into.
	 * @return bool Whether one is there.
	 */
	private function findStandardIndex(TRIFFList $list, bool $grouped): bool
	{
		if (!$list->getIsMaterialized()) {
			return $this->findStandardIndexIn($list->getData(), 4, $grouped, $list->getSize() <= $list->getHeldSize());
		}
		foreach ($list->getChunks() as $chunk) {
			if (self::isStandardIndex($chunk->getType())
				|| (!$grouped && $chunk instanceof TRIFFList && $chunk->getListType() === self::RecordList && $this->findStandardIndex($chunk, true))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Looks for a standard index among the chunk headers of the bytes of a list, a header
	 * at a time, and in the record lists among them.
	 * @param string $bytes The bytes.
	 * @param int $at Where the first chunk header lies.
	 * @param bool $grouped Whether the bytes are a record list's, whose lists are not looked into.
	 * @param bool $whole Whether the list is all there ({@see TRIFF::readPad()}).
	 * @param ?int $end Where the chunks end; null for the end of the bytes.
	 * @return bool Whether one is there.
	 */
	private function findStandardIndexIn(string $bytes, int $at, bool $grouped, bool $whole, ?int $end = null): bool
	{
		$end ??= strlen($bytes);
		$big = $this->getRIFF()->getIsBigEndian();
		while ($at + self::MinimumChunk <= $end) {
			$id = substr($bytes, $at, 4);
			$stated = TRIFF::unpackSize(substr($bytes, $at + 4, 4), $big);
			$held = min($stated, $end - $at - self::MinimumChunk);
			if (self::isStandardIndex($id)
				|| (!$grouped && $id === TRIFFChunkType::RiffList && substr($bytes, $at + 8, 4) === self::RecordList
					&& $this->findStandardIndexIn($bytes, $at + 12, true, $held === $stated, $at + self::MinimumChunk + $held))) {
				return true;
			}
			$at += self::MinimumChunk + $held;
			$at += $held & 1 ? strlen(static::RiffClass::readPad(substr($bytes, $at, min(9, $end - $at)), $end - $at, $whole, $big)) : 0;
		}
		return false;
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
			if ($chunk->getDeferredRange() !== null || ($chunk instanceof TRIFFList && $chunk->getListType() === TRIFFChunkType::MovieList)) {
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
	 * Puts a metadata chunk into the container ({@see layChunk()}), and marks the padding
	 * that then follows a chunk with no pad byte.  Marked only once the chunk is in place:
	 * a write that is refused leaves every byte of the file as it was.
	 * @param ?int $index The index of the chunk being replaced, or null when there is none.
	 * @param ?TImageChunk $chunk The chunk to store, or null to drop the existing one.
	 */
	private function placeChunk(?int $index, ?TImageChunk $chunk): void
	{
		$before = $this->getRIFF()->getChunks();
		$this->layChunk($index, $chunk);
		$this->markPadding($this->getRIFF(), $before);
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
	private function layChunk(?int $index, ?TImageChunk $chunk): void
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
		$gap = $chunk === null ? null : $this->fitInSlot($existing, $chunk);
		if ($gap !== null) {
			// It fits where it is, so the media stays put; anything left over becomes padding.
			$chunks[$index] = $chunk;
			if ($gap > 0) {
				array_splice($chunks, $index + 1, 0, [$this->junkOf($gap)]);
			}
			$riff->setChunks($chunks);
			return;
		}
		// It outgrew its own slot, so the slot becomes padding and the chunk looks for room
		// among the file's other padding before resorting to the end.
		$before = $chunks;
		$chunks[$index] = $this->junkFor($existing);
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
	 * ({@see CameraStreamData}; that goes with the maker notes), and what its `strf` chunk
	 * holds past the header of its format ({@see findCodecData()}), which is made zeros
	 * where it lies.  It does not unless this is asked for.  What the chunk holds is the
	 * codec's to say and nothing here reads it; some codecs cannot play the stream without it, and a scrubbed movie is to stay one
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
		foreach ($this->classifyHeaderChunks() as [$list, $index, $name, , , $kept]) {
			if ($name === self::CodecStreamData) {
				$length += $list->getChunks()[$index]->getHeldSize() - (int) $kept;
			}
		}
		return $length;
	}

	/**
	 * Tells whether a scrub removes the media of a stream the header has no list for.
	 * @return bool Whether it does; false unless {@see setRemoveUnlistedMedia()} asked for it.
	 */
	public function getRemoveUnlistedMedia(): bool
	{
		return $this->_removeUnlistedMedia;
	}

	/**
	 * Says whether a scrub removes the chunks of the media that are named for a stream the
	 * header has no list for, where something else in the file says the movie has that
	 * stream: the count of streams in the main header, an entry of the index, or an
	 * OpenDML index in the header.  It does not unless this is asked for.  The header and
	 * the media of such a file disagree, and nothing here can tell which is right: a writer
	 * that left a stream's list out wrote sound or pictures an index still addresses, and
	 * padding in their place is the stream gone, with an index that names padding.  They
	 * may as well be bytes nothing plays, so {@see getUnreadData()} reports them as
	 * {@see UnlistedMedia} and {@see getUnlistedMediaLength()} says how much there is.
	 * Asked for, they are chunks that are no media like any other
	 * ({@see StrayMediaChunks}), and a scrub of {@see TPrivacyCategory::UnknownBlock} puts
	 * padding in their place.  A chunk named for a stream that nothing in the file says the
	 * movie has is no media whatever is set here.
	 * @param bool $value Whether a scrub removes them.
	 */
	public function setRemoveUnlistedMedia(bool $value): void
	{
		$this->_removeUnlistedMedia = $value;
	}

	/**
	 * Returns how much media the file holds for streams its header has no list for, which
	 * a scrub leaves unless {@see setRemoveUnlistedMedia()} says otherwise.  The headers of
	 * the chunks of the media are gone through for it, as a report of unread data does.
	 * @throws TIOException When the header or the media holds more parts
	 *   than the part ceiling allows.
	 * @return int The bytes of it, zero where there is none.
	 */
	public function getUnlistedMediaLength(): int
	{
		$this->findStrayMedia();
		$this->_window = [null, 0, ''];
		return $this->_unlisted[1];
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
		$chunks = $before = $riff->getChunks();
		$free = $this->getCanRearrange();
		$movi = $this->getHasMovieSegments() ? PHP_INT_MAX : $this->findMoviIndex();   // every chunk is ahead of the further segments
		$padded = false;
		foreach ($indexes as $index) {
			if ($free || $movi === null || $index > $movi) {
				unset($chunks[$index]);
				continue;
			}
			$chunks[$index] = $this->junkFor($chunks[$index]);
			$padded = true;
		}
		$riff->setChunks($chunks);
		if ($padded) {
			$this->mergeAdjacentPadding();
		}
		$this->markPadding($riff, $before);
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
		$best = null;
		$bestGap = null;
		foreach ($riff->getChunks() as $i => $candidate) {
			if ($candidate->getType() !== TRIFFChunkType::Junk) {
				continue;
			}
			$gap = $this->fitInSlot($candidate, $chunk);
			if ($gap !== null && ($bestGap === null || $gap < $bestGap)) {
				$best = $i;
				$bestGap = $gap;
			}
		}
		if ($best === null || $bestGap === null) {
			return false;
		}
		$chunks = $riff->getChunks();
		$this->fitInSlot($chunks[$best], $chunk);   // padded as this slot asks, and not as the last one that was tried
		$chunks[$best] = $chunk;
		if ($bestGap > 0) {
			array_splice($chunks, $best + 1, 0, [$this->junkOf($bestGap)]);
		}
		$riff->setChunks($chunks);
		return true;
	}

	/**
	 * Joins neighbouring padding chunks into one.  Two adjacent `JUNK` chunks occupy the same
	 * bytes as a single one of their combined length, so merging them moves nothing and turns
	 * two slots too small to be useful into one that may not be.
	 *
	 * One with no pad byte is not joined to the next: the length would be odd, and what
	 * follows, which the next one had at an even place, would be read as padded.
	 */
	protected function mergeAdjacentPadding(): void
	{
		$merged = [];
		foreach ($this->getRIFF()->getChunks() as $chunk) {
			$last = end($merged);
			if ($last !== false && $last->getType() === TRIFFChunkType::Junk && $last->getPad() !== '' && $chunk->getType() === TRIFFChunkType::Junk) {
				$chunk = $this->junkOf($this->slotSize(array_pop($merged)) + $this->slotSize($chunk));
			}
			$merged[] = $chunk;
		}
		$this->getRIFF()->setChunks($merged);
	}

	/**
	 * Marks what is blank and follows a chunk the file has no pad byte for
	 * ({@see PaddingMark}), once chunks were changed or bytes made zeros, and takes the mark
	 * off what had it and follows such a chunk no longer: there it is data like any other.
	 * Left a zero, the first byte is read as that pad, a write puts one there, and
	 * everything after it moves, the media an index addresses with it.  What is blank is
	 * padding, the first entry of the index, or bytes that are no chunk after an empty one:
	 * that chunk has no byte to mark, so padding that holds those bytes takes its place.
	 * The mark keeps a size stated low byte first from being read as one that fits, so an
	 * `RIFX` file, whose sizes it would not change, is given none.
	 * @param TRIFF|TRIFFList $of What holds the chunks.
	 * @param array<int, TImageChunk> $before The chunks it held before the change.
	 */
	private function markPadding(TRIFF|TRIFFList $of, array $before): void
	{
		$marked = [];
		$last = null;
		foreach ($before as $chunk) {
			if ($last?->getPad() === '' && self::isEmptyPadding(self::blankable($chunk), $last)) {
				$marked[spl_object_id($chunk)] = true;
			}
			$last = $chunk;
		}
		$last = null;
		foreach ($of->getChunks() as $chunk) {
			$bare = $last?->getPad() === '' && !$of->getIsBigEndian();
			$last = $chunk;
			$data = self::blankable($chunk);
			if ($data !== '' && ($bare ? $data[0] === "\0" : isset($marked[spl_object_id($chunk)]))) {
				$chunk->setData(($bare ? self::PaddingMark : "\0") . substr($chunk->getData(), 1));
			}
		}
		$rest = $of->getRemainder();
		$chunks = $of->getChunks();
		if ($last?->getHeldSize() !== 0 || !str_starts_with($rest, "\0") || ($chunks[count($chunks) - 2] ?? null)?->getPad() !== '') {
			return;
		}
		$chunks[count($chunks) - 1] = $this->junkOf(self::MinimumChunk + strlen($rest));
		$chunks[count($chunks) - 1]->setData(self::PaddingMark . substr($rest, 1));
		$of->setChunks($chunks);
		$of->setRemainder('');
	}

	/**
	 * Returns the bytes of a chunk that are all zeros where it is blank: the whole of a
	 * padding chunk, and the first entry of an index.
	 * @param TImageChunk $chunk The chunk.
	 * @return string The bytes, or '' for a chunk that is neither.
	 */
	private static function blankable(TImageChunk $chunk): string
	{
		return match ($chunk->getType()) {
			TRIFFChunkType::Junk => $chunk->getData(),
			TRIFFChunkType::Index => substr($chunk->getData(), 0, self::IndexEntryLength),
			default => '',
		};
	}

	/**
	 * Tells whether padding is only that: zeros, after a mark where it has one
	 * ({@see PaddingMark}).
	 * @param string $data What the padding chunk holds.
	 * @param ?TImageChunk $before The chunk before it, or null for the first.
	 * @return bool Whether it holds nothing else.
	 */
	private static function isEmptyPadding(string $data, ?TImageChunk $before): bool
	{
		$marked = $before?->getPad() === '' && str_starts_with($data, self::PaddingMark);
		return trim($marked ? substr($data, 1) : $data, "\0") === '';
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
	 * Returns the whole length a chunk of the file takes in it: its header, what it holds
	 * and the byte that pads it, where the file has one ({@see TImageChunk::getPad()}).
	 * @param TImageChunk $chunk The chunk.
	 * @return int The whole length.
	 */
	protected function slotSize(TImageChunk $chunk): int
	{
		$held = $chunk->getHeldSize();
		return $chunk->getPad() === '' ? self::MinimumChunk + $held : $this->wholeSize($held);
	}

	/**
	 * Measures a chunk against the slot of another ({@see slotGap()}), and pads it as that
	 * slot asks.  The slot of a chunk that was written without its pad byte is of an odd
	 * length, which a chunk of an odd length fills only when it goes without one too.
	 * @param TImageChunk $existing The chunk whose slot it is.
	 * @param TImageChunk $chunk The chunk to write there.
	 * @return ?int The bytes left over, or null when it does not fit.
	 */
	private function fitInSlot(TImageChunk $existing, TImageChunk $chunk): ?int
	{
		$slot = $this->slotSize($existing);
		$held = $chunk->getHeldSize();
		$chunk->setPad(($held & 1) && $slot === self::MinimumChunk + $held ? '' : null);
		return self::slotGap($slot, $this->slotSize($chunk));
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
	 * Builds a padding chunk of a payload length.  The length is always one that was
	 * measured -- what a chunk holds ({@see TImageChunk::getHeldSize()}), never what its
	 * header states, which a file may put at anything: four bytes of one asked for
	 * gigabytes of padding here.
	 * @param int $payload The payload length.
	 * @return TImageChunk The padding chunk.
	 */
	protected function junk(int $payload): TImageChunk
	{
		return new (static::ChunkClass)(TRIFFChunkType::Junk, $payload, 0, str_repeat("\0", $payload));
	}

	/**
	 * Builds the padding chunk that takes the place of a chunk, byte for byte: of the length
	 * it holds, and padded as it is.
	 * @param TImageChunk $chunk The chunk whose place it takes.
	 * @return TImageChunk The padding chunk.
	 */
	protected function junkFor(TImageChunk $chunk): TImageChunk
	{
		$junk = $this->junk($chunk->getHeldSize());
		$junk->setPad($chunk->getPad() === '' ? '' : null);
		return $junk;
	}

	/**
	 * Builds the padding chunk of a whole length, its header counted, so that it fills a
	 * run of that many bytes: one of an odd length has no byte to pad it.
	 * @param int $whole The whole length, {@see MinimumChunk} or more.
	 * @return TImageChunk The padding chunk.
	 */
	protected function junkOf(int $whole): TImageChunk
	{
		$junk = $this->junk($whole - self::MinimumChunk);
		$junk->setPad($whole & 1 ? '' : null);
		return $junk;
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
		foreach (array_keys(static::TagsClass::TagLists) as $listType) {
			$removed += $this->removeTags($listType, static fn (string $id): bool => (static::TagsClass::category($listType, $id) & $types) !== 0);
		}
		$blanked = array_filter($this->classifyHeaderChunks(), static fn (array $found): bool => ($found[3] & $types & ~TPrivacyCategory::Unread) !== 0);
		$this->blankHeaderChunks($blanked);
		$removed += count($blanked);
		if (($types & TPrivacyCategory::Timestamp) && $this->getRIFF()->getChunk(TRIFFChunkType::DigitizationTime) !== null) {
			$this->setMetaChunk(TRIFFChunkType::DigitizationTime, null);
			$removed++;
		}
		return $removed;
	}

	/**
	 * Removes tags from the first list of a type at the top level, leaving the others the
	 * chunks they are, in their order and in the byte order of the file.  A list left
	 * with no tag is dropped.
	 * @param string $listType The list type: `INFO` or `exif`.
	 * @param callable(string): bool $remove Says of a tag's id whether it goes.
	 * @return int The number of tags removed.
	 */
	protected function removeTags(string $listType, callable $remove): int
	{
		return $this->cutTags($listType, static fn (TImageChunk $chunk): ?int => $remove($chunk->getType()) ? 0 : null);
	}

	/**
	 * Cuts tags of the first list of a type at the top level to the bytes of each that are
	 * kept, and removes the ones of which none are, leaving the others the chunks they are.
	 * A list left with no tag is dropped.  Where the list has to stay in its slot and what
	 * was cut is too little for a padding chunk, the tags keep their length, with zeros in
	 * the place of what was cut: a movie that continues in further RIFF chunks has no other
	 * place to put such a list, and the scrub that cut six bytes of it threw.
	 * @param string $listType The list type: `INFO` or `exif`.
	 * @param callable(TImageChunk): ?int $keep Says of a tag how many of its bytes stay:
	 *   null for all of them, zero for none.
	 * @return int The number of tags cut or removed.
	 */
	protected function cutTags(string $listType, callable $keep): int
	{
		$list = $this->getRIFF()->getList($listType);
		$chunks = $list?->getChunks() ?? [];
		$kept = [];
		$cut = [];
		$changed = 0;
		foreach ($chunks as $chunk) {
			$length = $keep($chunk);
			if ($length === null) {
				$kept[] = $chunk;
				continue;
			}
			$changed++;
			if ($length > 0) {
				$cut[count($kept)] = $chunk;
				$kept[] = new (static::ChunkClass)($chunk->getType(), $length, 0, substr($chunk->getData(), 0, $length));
			}
		}
		if ($list === null || $changed === 0) {
			return 0;
		}
		$new = $kept === [] ? null : $this->makeList($listType, $kept);
		$short = $new === null ? 0 : $this->slotSize($list) - $this->slotSize($new);
		if ($new !== null && $short > 0 && $short < self::MinimumChunk && !$this->getCanRearrange()) {
			foreach ($cut as $place => $chunk) {
				$length = $chunk->getHeldSize();
				$kept[$place] = new (static::ChunkClass)($chunk->getType(), $length, 0, str_pad($kept[$place]->getData(), $length, "\0"));
				$kept[$place]->setPad($chunk->getPad() === '' ? '' : null);
			}
			$new = $this->makeList($listType, $kept);
			$new->setRemainder($list->getRemainder());
		}
		$this->placeChunk($this->findChunkIndex(TRIFFChunkType::RiffList, $listType), $new);
		return $changed;
	}

	/**
	 * Says which chunks of the header list a scrub should know of, in it and in the
	 * lists of its streams.  The header says how the streams are stored and played; it
	 * also has room for a name for each stream, for the time the movie was digitized, for
	 * data a codec or a camera keeps for itself, and for anything else a writer puts there
	 * -- after the end of a chunk whose length the format defines, too.
	 *
	 * Only the lists the header itself holds are gone into.  A list inside one of those
	 * is no part of the format, and every list gone into is held once more as its chunks:
	 * followed as deep as lists go, a chunk fifteen lists down was held sixteen times.
	 * @return array<int, array{0: TRIFFList, 1: int, 2: string, 3: int, 4: string, 5: ?int}>
	 *   For each: the list holding it, its place there, the name of its kind, the
	 *   {@see TPrivacyCategory} flag that removes it (zero for one that is kept), what it
	 *   is, and how many of its bytes stay when it is removed: null for a chunk that goes
	 *   whole.
	 */
	protected function classifyHeaderChunks(): array
	{
		$found = [];
		$header = $this->getRIFF()->getList(TRIFFChunkType::HeaderList);
		$pending = array_map(static fn (TRIFFList $list): array => [$list, false], $this->findOuterStreamLists());
		if ($header !== null) {
			$pending[] = [$header, true];
		}
		while ($pending !== []) {
			[$list, $outer] = array_pop($pending);
			// What kind of stream a stream list is for, which says what its format chunk holds.
			$listType = $list->getListType();
			$stream = $listType === TRIFFChunkType::StreamList ? $list->getChunk(TRIFFChunkType::StreamHeader) : null;
			$kind = substr((string) $stream?->getData(), 0, 4);
			$seen = [];
			$chunks = $list->getChunks();
			foreach ($chunks as $index => $chunk) {
				$type = $chunk->getType();
				// A chunk of the format is one where it has its place, and once there; the
				// format of a stream is one after a header that says what stream it is.
				$known = in_array($type, self::KnownHeaderChunks[$listType] ?? [], true) && !isset($seen[$type])
					&& ($type !== TRIFFChunkType::StreamFormat || $stream !== null);
				if ($known) {
					$seen[$type] = true;
				}
				if ($chunk instanceof TRIFFList) {
					if ($outer && in_array($chunk->getListType(), self::HeaderLists, true)) {
						$pending[] = [$chunk, false];
					} else {
						$found[] = [$list, $index, 'lists in the header not read', TPrivacyCategory::UnreadCarrier, 'a list where the header has none this library reads', null];
					}
				} elseif ($type === 'strn') {
					$found[] = [$list, $index, 'stream names', TPrivacyCategory::Description, 'the name a stream was given', null];
				} elseif ($type === TRIFFChunkType::DigitizationTime) {
					$found[] = [$list, $index, self::HeaderTimes, TPrivacyCategory::Timestamp, 'when the movie was digitized', null];
				} elseif ($type === TRIFFChunkType::Junk) {
					if (!self::isEmptyPadding($chunk->getData(), $chunks[$index - 1] ?? null)) {
						$found[] = [$list, $index, 'padding that holds data', TPrivacyCategory::UnknownBlock, 'bytes left where padding is declared', null];
					}
				} elseif ($type === TRIFFChunkType::StreamData && in_array(substr($chunk->getData(), 0, 4), self::CameraStreamData, true)) {
					$found[] = [$list, $index, 'camera stream data', TPrivacyCategory::MakerNote, 'what a camera keeps for itself in a stream', null];
				} elseif ($known && $type === TRIFFChunkType::StreamData) {
					// The codec's, and kept: listed under no flag unless the caller asked.
					$found[] = [$list, $index, self::CodecStreamData, $this->_removeStreamData ? TPrivacyCategory::UnknownBlock : 0, 'what a stream keeps for its codec', null];
				} elseif ($known && $type === TRIFFChunkType::StreamFormat) {
					// What is not the format's own header is the codec's, as stream data is.
					$data = $chunk->getData();
					$runs = self::findCodecData($kind, $data);
					if (array_filter($runs, static fn (array $run): bool => strspn($data, "\0", ...$run) < $run[1]) !== []) {
						$found[] = [$list, $index, self::CodecStreamData, $this->_removeStreamData ? TPrivacyCategory::UnknownBlock : 0, 'what a stream keeps for its codec', strlen($data) - array_sum(array_column($runs, 1))];
					}
				} elseif (!$known) {
					$found[] = [$list, $index, 'header chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a chunk of the header this library knows', null];
				} else {
					$data = $chunk->getData();
					$defined = self::definedLength($type, $data);
					if ($defined === null) {
						$found[] = [$list, $index, 'header chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a chunk of the header this library knows', null];
					} elseif (trim(substr($data, $defined), "\0") !== '') {
						$found[] = [$list, $index, 'bytes after the end of a header chunk', TPrivacyCategory::UnknownBlock, 'past what the chunk is defined to hold', $defined];
					}
				}
			}
		}
		return $found;
	}

	/**
	 * Says how many bytes a chunk of the header is defined to hold, so that what lies
	 * after them can be told from the chunk.  The main header is ten numbers and sixteen
	 * bytes kept for later, which a scrub of everything leaves as zeros; a stream's header
	 * ends with its frame, four numbers of sixteen bits or of thirty-two; the OpenDML
	 * header is one number; an index and the video properties state how many entries
	 * follow.  A stream's format chunk is measured by the kind of its stream instead
	 * ({@see findCodecData()}).
	 * @param string $type The chunk id, one of {@see KnownHeaderChunks} other than the
	 *   format chunk and the stream data.
	 * @param string $data The bytes the chunk holds.
	 * @return ?int The length; the length of the data or more where nothing lies after
	 *   it, and null for a chunk that cannot be what its id says.
	 */
	protected static function definedLength(string $type, string $data): ?int
	{
		$length = strlen($data);
		$longs = static fn (int $from, int $to): array => array_values(unpack('V*', substr($data, $from, $to - $from)) ?: []);
		// A size on a screen, a rate or a count of lines: text read as such a number is not one.
		$small = static fn (array $numbers): bool => $numbers === [] || max($numbers) < 0x10000;
		switch ($type) {
			case TRIFFChunkType::AviHeader:
				return self::MainHeaderLength;
			case TRIFFChunkType::StreamHeader:
				return $length >= 64 && $small($longs(48, 64)) ? 64 : 56;
			case 'dmlh':
				return 4;
			case TRIFFChunkType::OpenDmlIndex:
				return $length < self::OpenDmlIndexHeader ? $length : static::openDmlLength($data, $length);
			default:   // the video properties, `vprp`
				// Nine numbers, then eight for each field of a frame, of which there are one or two.
				$fields = $length < 36 ? 3 : $longs(32, 36)[0];
				return $fields > 2 || !$small([...$longs(0, 20), ...$longs(24, 32), ...$longs(36, 36 + 32 * $fields)]) ? null : 36 + 32 * $fields;
		}
	}

	/**
	 * Says how many bytes of an OpenDML index are the index: its header and the entries
	 * that states.  An index says how many numbers of four bytes an entry has, two to
	 * four, what kind of index it is, and which chunks it names.
	 * @param string $header The first {@see OpenDmlIndexHeader} bytes, or all of them; what
	 *   follows a shorter chunk may follow them.
	 * @param int $length The bytes the chunk holds.
	 * @return ?int The length; zero for an index that is all zeros so far, and null for
	 *   bytes that are no index, or state more entries than are there.
	 */
	protected static function openDmlLength(string $header, int $length): ?int
	{
		$header = substr($header, 0, min(self::OpenDmlIndexHeader, $length));
		if (trim($header, "\0") === '') {
			return 0;
		}
		if (strlen($header) < self::OpenDmlIndexHeader) {
			return null;
		}
		$fields = unpack('vlongs/Csub/Ctype/Vcount', $header);
		$defined = self::OpenDmlIndexHeader + 4 * $fields['longs'] * $fields['count'];
		return $fields['longs'] < 2 || $fields['longs'] > 4 || $defined > $length || self::streamDigits(substr($header, 8, 4)) === null ? null : $defined;
	}

	/**
	 * Finds what a stream's format chunk holds that is the codec's and not the format's own
	 * header.  A video stream's header is a bitmap header, then the masks of a bitmap of bit
	 * fields and the colors of its palette, and a sound stream's a wave format, whose
	 * eighteen bytes end with the length of what the format adds to them.  Of any other
	 * stream nothing is found, since nothing here says what its format is.
	 *
	 * The first number of a bitmap header is its length, and writers count what they put
	 * there for the codec in it: only a bitmap that is not coded ({@see PlainBitmaps}), of
	 * a length that is defined, is taken at its word.  Any other header is its forty bytes,
	 * and what lies between them and the length stated is the codec's, with the palette
	 * after it -- unless the chunk has no room for the palette there and the length counts
	 * it ({@see findPalette()}).
	 * @param string $kind The kind of the stream, from its header: `vids`, `auds` or another.
	 * @param string $data The bytes the chunk holds.
	 * @return array<int, array{0: int, 1: int}> The runs of bytes that are the codec's:
	 *   where each starts and its length, in order; empty where there are none.
	 */
	protected static function findCodecData(string $kind, string $data): array
	{
		$length = strlen($data);
		if ($kind === 'auds' && $length >= 18) {
			$runs = [[18 + (int) unpack('v', $data, 16)[1], $length]];
		} elseif ($kind === 'vids' && $length >= self::BitmapHeaderLength) {
			$header = unpack('Vsize/x10/vbits/Vcompression/x12/Vcolors', $data);
			$size = max(self::BitmapHeaderLength, $header['size']);
			$plain = in_array($header['compression'], self::PlainBitmaps, true) && in_array($size, self::BitmapHeaderLengths, true);
			$masks = $size === self::BitmapHeaderLength ? [3 => 12, 6 => 16][$header['compression']] ?? 0 : 0;   // BI_BITFIELDS, BI_ALPHABITFIELDS
			$colors = 4 * ($header['colors'] > 0 || $header['bits'] > 8 || $header['bits'] === 0 ? $header['colors'] : 1 << $header['bits']);
			$palette = $plain || $header['bits'] > 8 || $colors === 0 || $size + $colors <= $length ? null
				: self::findPalette($data, min($size, $length), [$header['bits'] === 0 ? $colors : 4 << $header['bits'], $colors]);
			$runs = [
				[$plain ? $size : self::BitmapHeaderLength, $palette[0] ?? $size],
				[$palette[1] ?? $size + $masks + $colors, $length],
			];
		} else {
			$runs = [];
		}
		$found = [];
		foreach ($runs as [$from, $to]) {
			if ($from < min($to, $length)) {
				$found[] = [$from, min($to, $length) - $from];
			}
		}
		return $found;
	}

	/**
	 * Finds the palette the stated length of a bitmap header counts: the last bytes of that
	 * length, where decoders look for it, or the first after the header itself.  It is as
	 * long as the depth of the pixels allows, whatever the count of colors says, or as that
	 * count.  Where zeros are all there is beside one of these, that is it: bytes a scrub
	 * made zeros have the form of colors as well.  Bytes that have not that form
	 * ({@see isPalette()}) cannot be told from the codec's own, and are taken for those.
	 * @param string $data The bytes of the format chunk.
	 * @param int $end Where the length the header states ends in them.
	 * @param array<int, int> $lengths The lengths the palette may have.
	 * @return ?array{0: int, 1: int} Where it starts and ends, or null where none is found.
	 */
	private static function findPalette(string $data, int $end, array $lengths): ?array
	{
		$start = self::BitmapHeaderLength;
		$found = null;
		foreach ([true, false] as $last) {
			foreach ($lengths as $length) {
				$from = $last ? $end - $length : $start;
				if ($from < $start || $length > $end - $from || !self::isPalette(substr($data, $from, $length))) {
					continue;
				}
				if (trim(substr($data, $start, $from - $start) . substr($data, $from + $length, $end - $from - $length), "\0") === '') {
					return [$from, $from + $length];
				}
				$found ??= [$from, $from + $length];
			}
		}
		return $found;
	}

	/**
	 * Tells whether bytes have the form of a palette: four for each color, of which the last
	 * is of no use and the same in all.
	 * @param string $data The bytes, a whole number of colors.
	 * @return bool Whether they do.
	 */
	private static function isPalette(string $data): bool
	{
		for ($at = 7; $at < strlen($data); $at += 4) {
			if ($data[$at] !== $data[3]) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Empties chunks of the header list where they lie: padding of the same length takes
	 * the place of each, or zeros the place of the bytes after its end, so the header keeps
	 * its length and the media after it does not move.  Each list is written once for all
	 * of its chunks: written for each, the list was copied as often as it had chunks to
	 * blank, and a file states how many those are.
	 * @param array<int, array{0: TRIFFList, 1: int, 2: string, 3: int, 4: string, 5: ?int}> $found
	 *   The chunks, as {@see classifyHeaderChunks()} gives them.
	 */
	protected function blankHeaderChunks(array $found): void
	{
		$lists = [];
		foreach ($found as [$list, $index, , , , $kept]) {
			$key = spl_object_id($list);
			$lists[$key] ??= [$list, $list->getChunks()];
			$chunk = $lists[$key][1][$index];
			if ($kept === null) {
				$lists[$key][1][$index] = $this->junkFor($chunk);
			} else {
				$data = $chunk->getData();
				$runs = [[$kept, strlen($data) - $kept]];
				if ($chunk->getType() === TRIFFChunkType::StreamFormat) {
					// Zeros where the codec's bytes lie: a palette stays in its place.
					$runs = self::findCodecData(substr((string) $list->getChunk(TRIFFChunkType::StreamHeader)?->getData(), 0, 4), $data);
				}
				foreach ($runs as [$from, $length]) {
					$data = substr_replace($data, str_repeat("\0", $length), $from, $length);
				}
				$cleaned = new (static::ChunkClass)($chunk->getType(), strlen($data), $chunk->getOffset(), $data);
				$cleaned->setPad($chunk->getPad() === '' ? '' : null);
				$lists[$key][1][$index] = $cleaned;
			}
		}
		foreach ($lists as [$list, $chunks]) {
			$before = $list->getChunks();
			$list->setChunks($chunks);
			$this->markPadding($list, $before);
		}
	}

	/**
	 * Reports what the file holds that the library does not read
	 * ({@see TImageFile::getUnreadData()}), and the media it holds for streams its header
	 * has no list for ({@see UnlistedMedia}), which a scrub keeps unless
	 * {@see setRemoveUnlistedMedia()} says otherwise: reported and not removed, being
	 * sound or pictures by every sign but the header's.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name, with what it is and its size.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$unread = parent::getUnreadData($types);
		[$count, $bytes] = $this->_unlisted;
		if ($count > 0 && !$this->_removeUnlistedMedia && ($types & TPrivacyCategory::UnknownBlock)) {
			$unread[self::UnlistedMedia] = self::describeUnread($count, 'chunk', $bytes, 'named for a stream the header has no list for, which its count of streams or an index names: kept, unless setRemoveUnlistedMedia() asks for them to go');
		}
		return $unread;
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
			$kinds[$name] ??= [$category, $what, 0, 0, [], []];
			$kinds[$name][2]++;
			$kinds[$name][3] += $chunks[$index]->getHeldSize();
			$kinds[$name][4][spl_object_id($chunks[$index])] = $chunks[$index];
		}
		$listed = [];   // the chunks of each list of the header, asked of it once
		foreach ($this->classifyHeaderChunks() as [$list, $index, $name, $category, $what, $kept]) {
			if ($category & TPrivacyCategory::Unread) {
				$chunk = ($listed[spl_object_id($list)] ??= $list->getChunks())[$index];
				$kinds[$name] ??= [$category, $what, 0, 0, [], []];
				$kinds[$name][2]++;
				$kinds[$name][3] += $chunk->getHeldSize() - (int) $kept;
				$kinds[$name][5][] = [$list, $chunk, $kept];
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
					$this->markPadding($this->getRIFF(), $this->getRIFF()->getChunks());
				},
			];
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes, $held, $inHeader]) {
			$found[$name] = [$category, self::describeUnread($count, 'chunk', $bytes, $what), function () use ($held, $inHeader): void {
				// The chunks that were found, wherever removing another kind first has moved
				// them, and all removed together.
				$this->removeHeld($held);
				$this->blankHeaderChunks($this->placeHeaderChunks($inHeader));
			}];
		}
		// A list is chunks, and may end with a few bytes too short to be one.
		// They go before the tags of unknown purpose, padding among them, are removed, and
		// before a list of tags is cut, which may put another list in its place.
		$read = $this->findReadLists();
		$remainders = array_filter($read, static fn (TRIFFList $list): bool => trim($list->getRemainder(), "\0") !== '');
		if ($remainders !== []) {
			$found[self::ListRemainders] = [
				TPrivacyCategory::UnknownBlock,
				sprintf('%d bytes after the last chunk of a list', array_sum(array_map(static fn (TRIFFList $list): int => strlen($list->getRemainder()), $remainders))),
				function () use ($remainders): void {
					foreach ($remainders as $list) {
						$list->setRemainder(str_repeat("\0", strlen($list->getRemainder())));
						$this->markPadding($list, $list->getChunks());
					}
				},
			];
		}
		foreach (array_keys(static::TagsClass::TagLists) as $listType) {
			$tags = $this->getRIFF()->getList($listType)?->getChunks() ?? [];
			$unknown = array_filter($tags, static fn (TImageChunk $chunk): bool => static::TagsClass::category($listType, $chunk->getType()) === TPrivacyCategory::UnknownBlock);
			if ($unknown !== []) {
				$size = array_sum(array_map(static fn (TImageChunk $chunk): int => $chunk->getHeldSize(), $unknown));
				$goes = static fn (string $id): bool => static::TagsClass::category($listType, $id) === TPrivacyCategory::UnknownBlock;
				$found["$listType tags of unknown purpose"] = [
					TPrivacyCategory::UnknownBlock,
					self::describeUnread(count($unknown), 'tag', $size, 'not a tag this library knows'),
					fn () => $this->removeTags($listType, $goes),
				];
			}
			// A tag that is kept, holding other than it is defined to: cut to what it is, or
			// removed where none of it is.
			$excess = 0;
			$held = array_filter($tags, static function (TImageChunk $chunk) use ($listType, &$excess): bool {
				$length = static::TagsClass::heldLength($listType, $chunk);
				$excess += $length === null ? 0 : $chunk->getHeldSize() - $length;
				return $length !== null;
			});
			if ($held !== []) {
				$stays = static fn (TImageChunk $chunk): ?int => static::TagsClass::heldLength($listType, $chunk);
				$found[$listType . ' ' . static::TagsClass::HeldName] = [
					TPrivacyCategory::UnknownBlock,
					self::describeUnread(count($held), 'tag', $excess, 'past what the tag is defined to hold'),
					fn () => $this->cutTags($listType, $stays),
				];
			}
		}
		// An index is entries of sixteen bytes, each opening with the id of the chunk it
		// names.  What names none ({@see readIndex()}) is made zeros, and the index keeps
		// its length.
		$index = $this->getRIFF()->getChunk(TRIFFChunkType::Index);
		[$whole, $indexed, $among, $cleaned] = $this->readIndex();
		$after = $index === null || self::isEmptyPadding(substr($index->getData(), $whole), $whole === 0 ? $this->findBeforeIndex() : null) ? 0 : $index->getHeldSize() - $whole;
		if ($among + $after > 0) {
			$found['index bytes that are no entry'] = [
				TPrivacyCategory::UnknownBlock,
				$among === 0
					? sprintf('%d bytes after the last entry of the index that names a chunk of the media', $after)
					: sprintf('%d bytes of the index that name no chunk of the media', $among + $after),
				function () use ($index, $cleaned): void {
					$index?->setData($cleaned);
					$this->markPadding($this->getRIFF(), $this->getRIFF()->getChunks());
				},
			];
		}
		$found += static::RiffClass::findUnreadPads([$chunks, ...array_map(static fn (TRIFFList $list): array => $list->getChunks(), $read)]);
		[$count, $bytes, $parts] = $this->findStrayMedia($indexed);
		$this->_window = [null, 0, ''];
		if ($count > 0) {
			$found[self::StrayMediaChunks] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread($count, 'chunk', $bytes, 'not a frame, an index or padding'),
				function () use ($parts): void {
					foreach ($parts as [$media, $runs, $put]) {
						$put($this->blankRuns($media, $runs));
					}
				},
			];
		}
		return $found;
	}

	/**
	 * Removes top-level chunks: these chunks, wherever they now lie among the others.
	 * @param array<int, TImageChunk> $held The chunks, each by its object id.
	 */
	private function removeHeld(array $held): void
	{
		$this->removeChunks(array_keys(array_filter($this->getRIFF()->getChunks(), static fn (TImageChunk $chunk): bool => isset($held[spl_object_id($chunk)]))));
	}

	/**
	 * Finds where chunks of the header now lie in their lists, for
	 * {@see blankHeaderChunks()}.  One that its list no longer holds is left out.  Each
	 * list is gone through once, for all of its chunks that are looked for: searched for
	 * each of them, a header of twenty-eight thousand chunks of unknown purpose held a
	 * scrub for seconds, and a file states how many there are.
	 * @param array<int, array{0: TRIFFList, 1: TImageChunk, 2: ?int}> $found For each: the
	 *   list that held it, the chunk, and how many of its bytes stay.
	 * @return array<int, array{0: TRIFFList, 1: int, 2: string, 3: int, 4: string, 5: ?int}>
	 *   The same chunks as {@see classifyHeaderChunks()} gives them.
	 */
	private function placeHeaderChunks(array $found): array
	{
		// By list: the list and, by the chunk looked for in it, how many of its bytes stay.
		$wanted = [];
		foreach ($found as [$list, $chunk, $kept]) {
			$key = spl_object_id($list);
			$wanted[$key] ??= [$list, []];
			$wanted[$key][1][spl_object_id($chunk)] = $kept;
		}
		$placed = [];
		foreach ($wanted as [$list, $chunks]) {
			foreach ($list->getChunks() as $index => $chunk) {
				$id = spl_object_id($chunk);
				if (array_key_exists($id, $chunks)) {   // null is a chunk that goes whole
					$placed[] = [$list, $index, '', 0, '', $chunks[$id]];
				}
			}
		}
		return $placed;
	}

	/**
	 * Finds an XMP packet that does not read as one, as every container does, and removes
	 * the chunk it was read from: that chunk, and not whichever is the first of its id by
	 * the time the removal is made.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The packet, in the form
	 *   {@see findUnreadData()} gives; empty when there is none or it reads.
	 */
	protected function findUnreadPacket(): array
	{
		$found = parent::findUnreadPacket();
		$chunk = $this->getRIFF()->getChunk(TRIFFChunkType::XmpRiff);
		foreach (array_keys($found) as $name) {
			$found[$name][2] = fn () => $this->removeHeld([spl_object_id($chunk) => $chunk]);
		}
		return $found;
	}

	//
	// ─── What the media holds that is no media ───────────────────────────────
	//

	/**
	 * Reads the stream a chunk of a media list is named for.  The media is stored under
	 * ids of one form: two characters naming a stream and two saying what of it the chunk
	 * holds (`00dc` a compressed frame, `01wb` sound), or the `ix` of an OpenDML index and
	 * the stream's two characters.  What such a chunk holds is the stream's and is never
	 * read -- which is why the stream has to be one the movie has ({@see findStreams()}):
	 * a chunk named for the hundredth stream of a movie of one is played by nothing, and
	 * was kept by a scrub of everything all the same.
	 *
	 * Writers name a stream in two ways ({@see streamNumber()}): Video for Windows in two
	 * hex digits, and FFmpeg as the tens and the units, each added to the character `0`,
	 * so that the tens of a stream past the ninety-ninth are a character after `9` -- `:0`
	 * is its stream 100.  The first character is therefore a hex digit or one of the
	 * characters from `:` to `I`, the tens of FFmpeg's streams up to 259; taken for hex
	 * digits alone, the chunks of a stream past the ninety-ninth were chunks of no stream.
	 * @param string $id The four-character chunk id.
	 * @return ?string The two characters of the stream, a letter among them in upper case;
	 *   null for an id that is not of that form.
	 */
	protected static function streamDigits(string $id): ?string
	{
		if (preg_match('/^(?:(' . self::StreamPattern . ')[A-Za-z_]{2}|ix(' . self::StreamPattern . '))$/D', $id, $found) !== 1) {
			return null;
		}
		return strtoupper($found[2] ?? $found[1]);
	}

	/**
	 * Reads the two characters of a stream as its number, the lower of the two numbers
	 * writers mean by them, so a chunk either reading makes a stream's is kept: as hex
	 * digits, and as FFmpeg's tens and units, which take the tens as the distance of the
	 * first character from `0` and need a decimal digit for the units.
	 * @param string $digits The characters, as {@see streamDigits()} gives them.
	 * @return int The number of the stream, counted from zero.
	 */
	protected static function streamNumber(string $digits): int
	{
		$readings = [];
		if (strspn($digits, '0123456789ABCDEFabcdef') === 2) {
			$readings[] = (int) hexdec($digits);
		}
		if (strspn($digits, '0123456789', 1) === 1) {
			$readings[] = (ord($digits[0]) - 0x30) * 10 + (int) $digits[1];
		}
		return min($readings);
	}

	/**
	 * Goes through the entries of the index once: sixteen bytes each, opening with the id
	 * of the chunk it names, and holding where that chunk lies and how long it is.  An entry
	 * of a stream or of a record list is one whatever it holds, up to the first that is
	 * neither.  That one ends the index only where it does not say where in the media a
	 * chunk lies ({@see isInMedia()}), and neither does any after it that does not: a
	 * writer may index the padding of its media as well, and an entry left blank is one that
	 * was taken out.  Taken for the end, an entry of padding cost the movie the entries of
	 * every frame after it.  An entry of padding stays; one of any other id that names a
	 * place in the media is no entry, and is made zeros by itself.
	 *
	 * What the entries name is kept as a string of marks for each stream, a mark for each
	 * two characters an id may end with ({@see codeNumber()}), and not as a list of the ids:
	 * an index is a file's to fill, and one of a million ids held a hundred megabytes.
	 * @return array{0: int, 1: array<int|string, string>, 2: int, 3: string} Where the last
	 *   entry ends; the marks, by the two characters of the stream as they are written; how
	 *   many bytes before that end are no entry; and the index with zeros for all that is none.
	 */
	protected function readIndex(): array
	{
		$riff = $this->getRIFF();
		$entries = $riff->getChunk(TRIFFChunkType::Index)?->getData() ?? '';
		if (str_starts_with($entries, self::PaddingMark) && self::isEmptyPadding(substr($entries, 0, self::IndexEntryLength), $this->findBeforeIndex())) {
			$entries[0] = "\0";   // blank, and marked as such ({@see markPadding()})
		}
		$cleaned = $entries;
		$movi = $this->findMoviIndex();
		$media = $movi === null ? null : $riff->getChunks()[$movi];
		$ids = [];
		$among = $skipped = $whole = 0;
		$plain = true;   // no entry but those of streams and record lists so far
		for ($at = 0; $at + self::IndexEntryLength <= strlen($entries); $at += self::IndexEntryLength) {
			$id = substr($entries, $at, 4);
			$digits = self::streamDigits($id);
			$named = $digits !== null || $id === self::RecordList;
			$fits = ($named && $plain) || self::isInMedia(substr($entries, $at + 8, 8), $media);
			if ($digits !== null && $fits) {
				$stream = str_starts_with($id, 'ix') ? substr($id, 2, 2) : substr($id, 0, 2);
				$ids[$stream] ??= str_repeat("\0", 53 * 53);
				if (!str_starts_with($id, 'ix')) {
					$ids[$stream][self::codeNumber($id)] = "\1";
				}
			}
			if ($fits && ($named || $id === TRIFFChunkType::Junk)) {
				$plain = $plain && $named;
				$among += $skipped;
				$skipped = 0;
				$whole = $at + self::IndexEntryLength;
				continue;
			}
			$plain = false;
			if (strspn($entries, "\0", $at, self::IndexEntryLength) === self::IndexEntryLength) {
				continue;   // blank
			}
			if (!$fits) {
				break;
			}
			$skipped += self::IndexEntryLength;
			for ($byte = 0; $byte < self::IndexEntryLength; $byte++) {
				$cleaned[$at + $byte] = "\0";
			}
		}
		return [$whole, $ids, $among, str_pad(substr($cleaned, 0, $whole), strlen($entries), "\0")];
	}

	/**
	 * Finds the chunk before the index.
	 * @return ?TImageChunk The chunk, or null where there is none, or no index.
	 */
	private function findBeforeIndex(): ?TImageChunk
	{
		return $this->getRIFF()->getChunks()[(int) $this->findChunkIndex(TRIFFChunkType::Index) - 1] ?? null;
	}

	/**
	 * Tells whether the second half of an entry of the index names a place in the media: a
	 * distance and a length that lie in the media list, measured from its type or, as
	 * other writers have it, from the start of the file.
	 * @param string $place The eight bytes.
	 * @param ?TImageChunk $media The media list, or null where the file has none.
	 * @return bool Whether it does.
	 */
	private static function isInMedia(string $place, ?TImageChunk $media): bool
	{
		[1 => $from, 2 => $length] = unpack('V2', $place);
		$held = $media?->getHeldSize() ?? 0;
		$fits = static fn (int $at): bool => $at >= 4 && $at + self::MinimumChunk + $length <= $held;
		return $fits($from) || $fits($from - (int) $media?->getOffset());
	}

	/**
	 * Numbers the last two characters of the id of a chunk of the media, each a letter or
	 * an underscore ({@see streamDigits()}).
	 * @param string $id The four-character chunk id.
	 * @return int The number, under 53 times 53.
	 */
	private static function codeNumber(string $id): int
	{
		$letters = '_ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
		return 53 * (int) strpos($letters, $id[2]) + (int) strpos($letters, $id[3]);
	}

	/**
	 * Says which streams the movie has, by everything in the file that says so.  The
	 * header has a list for each stream, and a chunk of the media named for one of those
	 * is that stream's.  A file may say of a further stream that the movie has it and
	 * hold no list for it: the main header counts the streams, an entry of the index names
	 * the chunk it addresses, and an OpenDML index in the header names the chunks of its
	 * stream.  Counted by its lists alone, the sound of a movie whose header stated two
	 * streams and listed one was chunks of no stream, and a scrub made padding of chunks
	 * the index went on naming.  The header is gone through once.
	 * @param array<int|string, string> $indexed The marks of the chunks the entries of the
	 *   index name, as {@see readIndex()} gives them.
	 * @return array{0: ?int, 1: int, 2: array<int|string, true>, 3: array<int, string>, 4: array<int|string, string>}
	 *   How many stream lists the movie has ({@see findStreamLists()}), null for one that
	 *   has none and so says nothing about which chunks of the media are a stream's; how
	 *   many streams the main header states, zero where there is none; the streams an index
	 *   names, by the digits of each; the kind of each listed stream, from its header
	 *   (`vids`, `auds`, `txts` or another, empty where it has none); and the marks of what
	 *   the index names.
	 */
	protected function findStreams(array $indexed): array
	{
		$header = $this->getRIFF()->getList(TRIFFChunkType::HeaderList);
		$named = [];
		foreach ($indexed as $digits => $marks) {
			$named[strtoupper((string) $digits)] = true;
		}
		$streams = $this->findStreamLists();
		$kinds = [];
		foreach ([...($header === null ? [] : [$header]), ...$streams] as $list) {
			foreach ($list->getChunks() as $chunk) {
				if ($chunk->getType() === TRIFFChunkType::OpenDmlIndex) {
					// An index opens with eight bytes of its own form, then the id of the chunks it indexes.
					$digits = self::streamDigits(substr($chunk->getData(), 8, 4));
					if ($digits !== null) {
						$named[$digits] = true;
					}
				}
			}
		}
		foreach ($streams as $list) {
			$kinds[] = substr((string) $list->getChunk(TRIFFChunkType::StreamHeader)?->getData(), 0, 4);
		}
		// The seventh number of the main header, as readMainHeader() reads the others.
		$avih = $header?->getChunk(TRIFFChunkType::AviHeader)?->getData() ?? '';
		$stated = strlen($avih) < self::MainHeaderLength ? 0 : (int) unpack('V', substr($avih, 24, 4))[1];
		return [$streams === [] ? null : count($streams), $stated, $named, $kinds, $indexed];
	}

	/**
	 * Tells whether a chunk of the media is of what its stream is: the two characters after
	 * the digits of a chunk of a video stream are those of a frame or of a change of its
	 * palette, of a sound stream those of sound, and of a stream of text those of text
	 * ({@see StreamChunkCodes}).  A standard index is any stream's, and a chunk the index
	 * names is what the index says it is.  Of a stream of any other kind, and of one whose
	 * header says no kind, nothing is known, and any two characters are taken.
	 * @param string $kind The kind of the stream, from its header.
	 * @param string $id The four-character chunk id.
	 * @param array<int|string, string> $indexed The marks of what the index names
	 *   ({@see readIndex()}).
	 * @return bool Whether the chunk is the stream's.
	 */
	protected static function isStreamChunk(string $kind, string $id, array $indexed): bool
	{
		$codes = self::StreamChunkCodes[$kind] ?? null;
		return $codes === null || self::isStandardIndex($id) || in_array(substr($id, 2, 2), $codes, true)
			|| ($indexed[substr($id, 0, 2)][self::codeNumber($id)] ?? "\0") === "\1";
	}

	/**
	 * Lists the lists whose chunks this class reads: the first header list with the
	 * stream and OpenDML lists directly in it, the stream lists that follow it
	 * ({@see findOuterStreamLists()}), and the first of each list of tags.  The
	 * media list is gone through where it lies ({@see findStrayMedia()}), and any other
	 * list is unread as a whole.
	 * @return array<int, TRIFFList> The lists.
	 */
	protected function findReadLists(): array
	{
		$lists = $this->findOuterStreamLists();
		$header = $this->getRIFF()->getList(TRIFFChunkType::HeaderList);
		if ($header !== null) {
			$lists[] = $header;
			foreach ($header->getChunks() as $child) {
				if ($child instanceof TRIFFList && in_array($child->getListType(), self::HeaderLists, true)) {
					$lists[] = $child;
				}
			}
		}
		foreach (array_keys(static::TagsClass::TagLists) as $listType) {
			$list = $this->getRIFF()->getList($listType);
			if ($list !== null) {
				$lists[] = $list;
			}
		}
		return $lists;
	}

	/**
	 * Finds what the media of the movie holds that is no media.  A media list is frames,
	 * indexes, padding and lists that group those; the further RIFF chunks of an OpenDML
	 * movie are media lists and padding.  Nothing else belongs there, and a reader of
	 * metadata looks there all the same: a list of tags inside a media list is read as the
	 * movie's, and text in a padding chunk is shown as text.  A scrub that took a chunk's
	 * place in the media for proof that it is media left all of that, and reported none.
	 *
	 * Only the headers of the chunks are read, one after another by where each says the
	 * next lies, and nothing is made of them: a movie has a chunk for every frame.  The
	 * media stays where a lazy read left it, and is then read a header at a time.
	 *
	 * A chunk named for a stream is that stream's where the header has a list for it.
	 * Where it has none and something else in the file says the movie has the stream
	 * ({@see findStreams()}), the chunk is counted apart ({@see UnlistedMedia}) and is no
	 * media only when {@see setRemoveUnlistedMedia()} asked for that.
	 * @param ?array<int|string, string> $indexed The marks of the chunks the entries of the
	 *   index name, as {@see readIndex()} gives them; null to have the index read here.
	 * @return array{0: int, 1: int, 2: array<int, array{0: string|TSourceRange, 1: array<int, array{0: int, 1: int, 2: int, 3: bool}>, 2: \Closure}>}
	 *   How many such chunks there are, the bytes they hold, and for each part of the
	 *   media that holds some: its bytes, the runs of them as {@see findStrayChunks()}
	 *   gives them, and a function that takes the bytes back.
	 */
	protected function findStrayMedia(?array $indexed = null): array
	{
		$riff = $this->getRIFF();
		$count = 0;
		$size = 0;
		$found = [];
		$this->_streams = $this->findStreams($indexed ?? $this->readIndex()[1]);
		$this->_unlisted = [0, 0];
		$movi = $this->findMoviIndex();
		if ($movi !== null) {
			$chunk = $riff->getChunks()[$movi];
			$range = $chunk->getDeferredRange();
			// A list that was read holds its type and its chunks; one left in its source
			// is the whole chunk, the eight bytes of its header first.
			$media = $range ?? $chunk->getData();
			$skip = $range === null ? 0 : self::MinimumChunk;
			$runs = [];
			$this->findStrayChunks($media, $skip + 4, $skip + $chunk->getHeldSize(), !$riff->getIsCutShort($chunk), 1, $runs, $count, $size);
			if ($runs !== []) {
				// The list stays the chunk it is, whichever way its bytes are held: put in
				// its place, another was not the chunk the container had read as its last,
				// and a file cut off at an odd length was written a byte longer.
				$found[] = [$media, $runs, static fn (TSourceRange|string $bytes) => is_string($bytes) ? $chunk->setData($bytes) : $chunk->setDeferredRange($bytes)];
			}
		}
		if ($this->getHasMovieSegments()) {
			$segments = $riff->getSegments();
			$runs = [];
			foreach ($riff->getSegmentPlaces() as [$at, $whole]) {
				$stated = TRIFF::unpackSize(substr(self::bytesAt($segments, $at, 8), 4), $riff->getIsBigEndian());
				$held = min($stated, $whole - self::MinimumChunk);
				$this->findStrayChunks($segments, $at + 12, $at + self::MinimumChunk + $held, $held === $stated, 0, $runs, $count, $size);
			}
			if ($runs !== []) {
				$found[] = [$segments, $runs, static fn (TSourceRange|string $bytes) => $riff->setSegments($bytes)];
			}
		}
		return [$count, $size, $found];
	}

	/**
	 * Walks the headers of a sequence of chunks in the media and notes the ones that are
	 * no media, going into the lists that hold more of it.  A standard index in the media
	 * is held to its form ({@see openDmlLength()}): one that is no index is no media, and
	 * what one holds after its entries is made zeros where it lies.
	 * @param string|TSourceRange $media The bytes holding the sequence.
	 * @param int $start Where the sequence starts in them.
	 * @param int $end Where it ends.
	 * @param bool $sound Whether that is where it says it does ({@see TRIFF::readPad()}).
	 * @param int $level What holds the sequence: 0 a further RIFF chunk of the movie, 1 a
	 *   media list, 2 a list that groups chunks in one.
	 * @param array<int, array{0: int, 1: int, 2: int, 3: bool}> $runs The runs of such chunks, by
	 *   reference: where each starts, its length, and the start of the sequence it lies
	 *   in, or -1 for bytes that are no chunks, and whether the chunk before it has no pad
	 *   byte.  Chunks that follow one another in a sequence are one run, up to one that has
	 *   no pad byte.
	 * @param int $count The chunks found, by reference.
	 * @param int $size The bytes they hold, by reference.
	 * @throws TIOException When there are more runs than the part ceiling allows.
	 */
	private function findStrayChunks(TSourceRange|string $media, int $start, int $end, bool $sound, int $level, array &$runs, int &$count, int &$size): void
	{
		$big = $this->getRIFF()->getIsBigEndian();
		[$listed, $stated, $named, $kinds, $indexed] = $this->_streams;
		$next = false;
		for ($at = $start; $at + self::MinimumChunk <= $end; $at += $whole) {
			$header = $this->headerAt($media, $at);
			$id = substr($header, 0, 4);
			$size32 = TRIFF::unpackSize(substr($header, 4, 4), $big);
			$held = min($size32, $end - $at - self::MinimumChunk);
			$whole = self::MinimumChunk + $held;
			$bare = $next;   // whether the chunk before this one has no pad byte
			$next = false;
			if ($held & 1) {
				// Read from the part of the media the next header is read from.
				$room = $end - $at - $whole;
				$pad = static::RiffClass::readPad(substr($this->headerAt($media, $at + $whole), 0, min(9, $room)), $room, $sound, $big);
				$next = $pad === '';
				$whole += strlen($pad);
			}
			$listType = $id === TRIFFChunkType::RiffList && $held >= 4 ? substr($header, 8, 4) : null;
			if (($level === 0 && $listType === TRIFFChunkType::MovieList) || ($level === 1 && $listType === self::RecordList)) {
				$this->findStrayChunks($media, $at + 12, $at + self::MinimumChunk + $held, $held === $size32, $level + 1, $runs, $count, $size);
				continue;
			}
			$digits = $level > 0 ? self::streamDigits($id) : null;
			if ($digits !== null) {
				$stream = self::streamNumber($digits);
				$index = 0;
				if (self::isStandardIndex($id)) {
					$index = static::openDmlLength($this->headerAt($media, $at, self::MinimumChunk + self::OpenDmlIndexHeader, 8), $held);
					if ($index !== null && !self::isZeros($media, $at + self::MinimumChunk + $index, $held - $index)) {
						$count++;
						$size += $held - $index;
						$runs[] = [$at + self::MinimumChunk + $index, $held - $index, -1, false];
						self::assertPartCount(count($runs), $end);
					}
				}
				if ($index !== null && ($listed === null || ($stream < $listed && self::isStreamChunk($kinds[$stream], $id, $indexed)))) {
					continue;   // a chunk of a stream the header has a list for, or of a header that lists none
				}
				if ($index !== null && $stream >= $listed && ($stream < $stated || isset($named[$digits]))) {
					// The header has no list for the stream, and its count or an index says
					// the movie has it: kept and reported, unless the caller asked otherwise.
					$this->_unlisted[0]++;
					$this->_unlisted[1] += $held;
					if (!$this->_removeUnlistedMedia) {
						continue;
					}
				}
			} elseif ($id === TRIFFChunkType::Junk) {
				$marked = $bare && $held > 0 && substr($header, 8, 1) === self::PaddingMark ? 1 : 0;
				if (self::isZeros($media, $at + self::MinimumChunk + $marked, $held - $marked)) {
					continue;
				}
			}
			$count++;
			$size += $held;
			$last = array_key_last($runs);
			if (!$bare && $last !== null && $runs[$last][2] === $start && $runs[$last][0] + $runs[$last][1] === $at) {
				$runs[$last][1] += $whole;
				continue;
			}
			$runs[] = [$at, $whole, $start, $bare];
			self::assertPartCount(count($runs), $end);
		}
		// What is left is too short to be a chunk.  Zeros are padding; anything else is
		// bytes of the writer's own, and is made zeros.
		if ($at < $end && !self::isZeros($media, $at, $end - $at)) {
			$count++;
			$size += $end - $at;
			$runs[] = [$at, $end - $at, -1, false];
			self::assertPartCount(count($runs), $end);
		}
	}

	/**
	 * Puts padding in the place of runs of chunks, each run one padding chunk of its
	 * length ({@see PaddingMark}) -- or zeros, where the run is no chunk -- so that nothing
	 * after it moves.
	 * Bytes that are held are put together once; bytes left in their source are patched
	 * there and stay unread.
	 * @param string|TSourceRange $media The bytes holding the runs.
	 * @param array<int, array{0: int, 1: int, 2: int, 3: bool}> $runs The runs, in the order they lie.
	 * @return string|TSourceRange The bytes with padding where the runs were.
	 */
	private function blankRuns(TSourceRange|string $media, array $runs): TSourceRange|string
	{
		$big = $this->getRIFF()->getIsBigEndian();
		$patches = [];
		$parts = [];
		$at = 0;
		foreach ($runs as [$from, $whole, $of, $bare]) {
			$held = $whole - self::MinimumChunk;
			$header = $of < 0 ? '' : TRIFFChunkType::Junk . TRIFF::packSize($held, $big) . ($bare && $held > 0 && !$big ? self::PaddingMark : '');
			$patches[] = [$from, $header];
			$patches[] = [$from + strlen($header), $whole - strlen($header)];
			if (is_string($media)) {
				$parts[] = substr($media, $at, $from - $at);
				$parts[] = $header . str_repeat("\0", $whole - strlen($header));
				$at = $from + $whole;
			}
		}
		return is_string($media) ? implode('', $parts) . substr($media, $at) : $media->withPatches($patches);
	}

	/**
	 * Returns the bytes a chunk of the media opens with -- its id, its size and the type of a
	 * list, or, of an index, the header of that.  Media left in its source is read a window
	 * at a time: a movie has a chunk for every frame, and a read for each would be a read
	 * for each frame.
	 * @param string|TSourceRange $media The media.
	 * @param int $at Where the chunk starts.
	 * @param int $length How many bytes are wanted.
	 * @param int $skip How many of them to leave out, from the first.
	 * @return string The bytes, fewer where the media ends first.
	 */
	private function headerAt(TSourceRange|string $media, int $at, int $length = 12, int $skip = 0): string
	{
		if (is_string($media)) {
			return substr($media, $at + $skip, $length - $skip);
		}
		[$of, $from, $bytes] = $this->_window;
		if ($of !== $media || $at < $from || $at + $length > $from + strlen($bytes)) {
			$this->_window = [$media, $from = $at, $bytes = $media->slice($at, self::HeaderWindow)->read()];
		}
		return substr($bytes, $at - $from + $skip, $length - $skip);
	}

	/**
	 * Returns bytes of the media from where they are: held, or left in the source.
	 * @param string|TSourceRange $media The media.
	 * @param int $at Where the bytes start.
	 * @param int $length How many are wanted.
	 * @return string The bytes, fewer where the media ends first.
	 */
	private static function bytesAt(TSourceRange|string $media, int $at, int $length): string
	{
		return is_string($media) ? substr($media, $at, $length) : $media->slice($at, $length)->read();
	}

	/**
	 * Says whether a run of the media is nothing but zeros, a megabyte at a time where it
	 * was left in the source.
	 * @param string|TSourceRange $media The media.
	 * @param int $at Where the run starts.
	 * @param int $length Its length.
	 * @return bool Whether every byte of it is zero.
	 */
	private static function isZeros(TSourceRange|string $media, int $at, int $length): bool
	{
		if (is_string($media)) {
			return strspn($media, "\0", $at, $length) >= $length;
		}
		for ($done = 0; $done < $length; $done += 1048576) {
			if (trim($media->slice($at + $done, min(1048576, $length - $done))->read(), "\0") !== '') {
				return false;
			}
		}
		return true;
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
	 * of each is read, and so is any other list this class knows after the first of its
	 * type: a second header, a second media list, a second list of Exif fields.  A chunk
	 * that is not a list, padding, the index or one of those is a block of unknown
	 * purpose.  So is an index after the first, which no reader takes, and the size table
	 * of a 64-bit container anywhere but at the head of one.
	 * @return array<int, array{0: string, 1: int, 2: string}> By the chunk's place in the
	 *   file: the name of its kind, the {@see TPrivacyCategory::Unread} flag, and what it is.
	 */
	protected function classifyUnreadChunks(): array
	{
		$unread = [];
		$seen = [];
		// The second copies that are read are cleaned by category, and are not unread.
		$further = $this->findReadCopies();
		$size64 = $this->getRIFF()->getIsSize64();
		$chunks = $this->getRIFF()->getChunks();
		foreach ($chunks as $index => $chunk) {
			$type = $chunk->getType();
			// A list left in its source is the media: a lazy read leaves that list alone.
			$listType = $chunk instanceof TRIFFList ? $chunk->getListType() : ($chunk->getDeferredRange() !== null ? TRIFFChunkType::MovieList : null);
			$key = $listType === null ? $type : $type . ':' . $listType;
			if (in_array($key, self::ReadOnceChunks, true)) {
				if (isset($seen[$key]) && !isset($further[$index])) {
					$unread[$index] = ['metadata chunks not read', TPrivacyCategory::UnreadCarrier, 'a second copy, where only the first is read'];
				}
				$seen[$key] = true;
			} elseif ($listType !== null && in_array($listType, self::KnownLists, true)) {
				if (isset($seen[$key])) {
					$unread[$index] = ['lists after the first of their kind', TPrivacyCategory::UnreadCarrier, 'a second list, where only the first is read'];
				}
				$seen[$key] = true;   // the kinds that are asked about, and not whatever ids the file holds
			} elseif ($listType === TRIFFChunkType::StreamList) {
				// A stream's list after the header: its chunks are the header's ({@see findOuterStreamLists()}).
			} elseif ($listType !== null || $type === TRIFFChunkType::RiffList) {
				$unread[$index] = ['lists of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a list this library knows'];
			} elseif ($type === TRIFFChunkType::Junk && !self::isEmptyPadding($chunk->getData(), $chunks[$index - 1] ?? null)) {
				$unread[$index] = ['padding that holds data', TPrivacyCategory::UnknownBlock, 'bytes left where padding is declared'];
			} elseif ($type === TRIFFChunkType::Index) {
				if (isset($seen[$key])) {
					$unread[$index] = ['indexes after the first', TPrivacyCategory::UnknownBlock, 'a second index, where only the first is read'];
				}
				$seen[$key] = true;
			} elseif (!in_array($type, self::KnownChunks, true) && !($size64 && $index === 0 && $type === TRIFFChunkType::DataSize64)) {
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
