<?php

/**
 * TMakernote class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta\Makernote;

use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\TComponent;

/**
 * TMakernote class.
 *
 * Decodes the camera-maker makernote (EXIF tag 37500) of thirteen makers, driven by
 * the container facts in {@see TMakernoteTags::Headers}: header signatures select the
 * maker variant, and the variant dictates the IFD offset (or Fujifilm's embedded
 * offset pointer), a forced byte order (Casio Type 2 and Ricoh are always big-endian,
 * Fujifilm always little-endian), makernote-relative value addressing, a missing
 * next-IFD pointer (Panasonic, Sony, Kyocera), Nikon Type 3's embedded TIFF header,
 * and the nested Ricoh camera-info sub-IFD.  A recognized-but-undecodable variant
 * (the legacy Minolta signatures, Panasonic `MKED`, an all-zero Ricoh note) is still
 * identified — {@see getIsDecoded()} is simply false.
 *
 * {@see fromExif()} detects and decodes in one step (matching the camera
 * {@see getMaker() make} against the registry, with the maker-independent `FUJIFILM`
 * signature fallback the Nikon Coolpix 775 needs); {@see registerMakerClass()} lets an
 * application supply its own subclass for a maker.  A decoded note answers
 * {@see getIfd()} (plus {@see getSubIfds()}), tag text through {@see getTagText()} /
 * {@see getValues()} using the {@see TMakernoteTags} knowledge base, the embedded
 * {@see getThumbnail() thumbnail} of the makers that carry one (Casio, Olympus,
 * Minolta — repairing the stripped leading 0xFF byte), and {@see getText()} for the
 * Ricoh plain-text form.
 *
 * Makernotes are decoded read-only; on an EXIF rewrite the note's bytes are preserved
 * verbatim at their original offset (see {@see \Prado\IO\Image\Meta\TEXIF}), so the
 * internal absolute pointers this class decodes remain valid.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TMakernote extends TComponent
{
	/**
	 * @var class-string<TTIFFDocument> The class created for TIFF documents.
	 *   A subclass names its own here to have that created instead.
	 */
	public const TiffDocumentClass = TTIFFDocument::class;

	/**
	 * @var array<string, class-string<TMakernote>> The classes decoding the makers that have
	 *   one of their own, by maker name.  A subclass names its own here; a class
	 *   {@see registerMakerClass() registered} at run time comes first.
	 */
	public const MakerClasses = [
		'Canon' => TCanonMakernote::class,
		'Konica Minolta' => TKonicaMinoltaMakernote::class,
	];

	/** @var class-string<TMakernote> The class decoding every other maker. */
	public const GenericClass = self::class;

	/** @var array<string, string> The maker => subclass registry for maker-specific decoding. */
	private static array $_makerClasses = [];

	/** @var string The maker name (a {@see TMakernoteTags::Headers} key). */
	private string $_maker = '';

	/** @var string The format variant name (e.g. 'Nikon Type 3'). */
	private string $_variant = '';

	/** @var ?string The tag group interpreting the IFD, or null when undecodable. */
	private ?string $_tagGroup = null;

	/** @var ?TTIFFIfd The decoded makernote IFD, or null. */
	private ?TTIFFIfd $_ifd = null;

	/** @var ?bool Whether the decoded IFD is big-endian, or null where none was decoded. */
	private ?bool $_bigEndian = null;

	/** @var array<string, TTIFFIfd> The decoded nested sub-IFDs, keyed by tag group. */
	private array $_subIfds = [];

	/** @var ?string The plain-text makernote body (Ricoh text form), or null. */
	private ?string $_text = null;

	/** @var string The raw makernote bytes. */
	private string $_note = '';

	/** @var string[] The parse anomalies. */
	private array $_warnings = [];

	/**
	 * @var ?TTIFFDocument While the note is decoded, the document read last from the file
	 *   it is of: the one the note was found in, then the reader of each of its
	 *   directories, which the next is {@see TTIFFDocument::countWith() counted with}.
	 */
	private ?TTIFFDocument $_counted = null;

	/**
	 * Copies the directories the note was decoded into with it.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_ifd = $this->_ifd === null ? null : clone $this->_ifd;
		$this->_subIfds = array_map(static fn (TTIFFIfd $ifd): TTIFFIfd => clone $ifd, $this->_subIfds);
	}

	/**
	 * Registers (or unregisters, when null) the subclass decoding a maker.
	 * @param string $maker The maker name (a {@see TMakernoteTags::Headers} key).
	 * @param ?string $class The {@see TMakernote} subclass, or null to restore the default.
	 */
	public static function registerMakerClass(string $maker, ?string $class): void
	{
		if ($class === null) {
			unset(self::$_makerClasses[$maker]);
		} else {
			self::$_makerClasses[$maker] = $class;
		}
	}

	/**
	 * Returns the subclass decoding a maker.
	 * @param string $maker The maker name.
	 * @return string The {@see TMakernote} class to instantiate.
	 */
	protected static function makerClass(string $maker): string
	{
		return self::$_makerClasses[$maker] ?? static::MakerClasses[$maker] ?? static::GenericClass;
	}

	/**
	 * Detects and decodes the makernote of an EXIF block.  The note is read against the
	 * bytes the block was read from only where it lies in them, at its place: a note
	 * given to another block -- the Exif of a JPEG given to a TIFF file -- keeps the place
	 * it was read at until the block is written, and was decoded against the bytes of the
	 * file it was given to, which reads as a note of nothing.  Elsewhere it is read from
	 * its own bytes, at that place ({@see fromNote()}).
	 * @param TEXIF $exif The EXIF metadata.
	 * @return ?self The decoded makernote, or null when absent or unrecognized.
	 */
	public static function fromExif(TEXIF $exif): ?self
	{
		$tag = $exif->getExifIfd()?->getTag(TEXIF::MakerNoteTag);
		$note = $exif->getMakernoteData();
		if ($tag === null || $note === null || $note === '') {
			return null;
		}
		$offset = $tag->getOffset() ?? 0;
		$bytes = $exif->getRawTiff() ?? '';
		return static::fromNote(
			$note,
			$exif->getMake() ?? '',
			substr($bytes, $offset, strlen($note)) === $note ? $bytes : '',
			$offset,
			$exif->getTiff()->getIsBigEndian(),
			$exif->getTiff(),
		);
	}

	/**
	 * Detects and decodes a raw makernote block.
	 * @param string $note The makernote bytes.
	 * @param string $make The camera make (IFD0 tag 271), guiding maker detection.
	 * @param string $tiffBytes The surrounding TIFF bytes ('' when unavailable; offsets
	 *   are then resolved within the note itself, as lying at the note's offset, and a
	 *   value outside the note is not read).
	 * @param int $noteOffset The note's offset within the TIFF bytes.
	 * @param bool $bigEndian The TIFF byte order.
	 * @param ?TTIFFDocument $document The document the note was read with, for its
	 *   directories to be {@see TTIFFDocument::countWith() counted with}: a note is
	 *   metadata of the file it lies in, and what its directories hold is held beside what
	 *   that document does.  Null when there is none, and the directories of the note are
	 *   then counted with one another alone.
	 * @return ?self The decoded makernote, or null when unrecognized.  One whose
	 *   directories hold more than may be held beside what was read before them is
	 *   recognized and not decoded, with a {@see getWarnings() warning} that says so.
	 */
	public static function fromNote(string $note, string $make, string $tiffBytes = '', int $noteOffset = 0, bool $bigEndian = true, ?TTIFFDocument $document = null): ?self
	{
		[$maker, $variantName, $variant] = static::detect($make, $note);
		if ($maker === null) {
			return null;
		}
		$class = static::makerClass($maker);
		/** @var self $parsed */
		$parsed = new $class();
		$parsed->_maker = $maker;
		$parsed->_variant = $variantName;
		$parsed->_note = $note;
		$parsed->_tagGroup = $variant['tagGroup'] ?? null;
		$parsed->_counted = $document;
		$parsed->parseNote($variant, $note, $tiffBytes, $noteOffset, $bigEndian);
		$parsed->_counted = null;   // the counts are of the decoding, and nothing is held for them after it
		return $parsed;
	}

	/**
	 * Creates the reader of one of the note's directories.  Each is counted with the
	 * document read before it -- the one the note was found in, then the reader of the
	 * directory before -- so that the note has one allowance for everything it holds, and
	 * that the allowance of the block it lies in: a reader that began its own held a
	 * directory to the whole of it, and a note of three directories held it three times.
	 * @param bool $bigEndian Whether the directory is big-endian.
	 * @return TTIFFDocument The reader.
	 */
	protected function createReader(bool $bigEndian): TTIFFDocument
	{
		$reader = new (static::TiffDocumentClass)();
		$reader->setIsBigEndian($bigEndian);
		if ($this->_counted !== null) {
			$reader->countWith($this->_counted);
		}
		return $this->_counted = $reader;
	}

	/**
	 * Matches a makernote against the maker registry.
	 * @param string $make The camera make.
	 * @param string $note The makernote bytes.
	 * @return array The [maker, variantName, variant] triple, or [null, '', []].
	 */
	protected static function detect(string $make, string $note): array
	{
		// The Fujifilm signature wins regardless of make (Nikon Coolpix 775).
		if (str_starts_with($note, 'FUJIFILM')) {
			return ['Fujifilm', 'Fujifilm', TMakernoteTags::Headers['Fujifilm']['variants']['Fujifilm']];
		}
		foreach (TMakernoteTags::Headers as $maker => $info) {
			$matched = false;
			foreach ($info['makeMatch'] as $needle) {
				if (stripos($make, $needle) !== false) {
					$matched = true;
					break;
				}
			}
			if (!$matched) {
				continue;
			}
			foreach ($info['undecodableSignatures'] ?? [] as $signature) {
				if (str_starts_with($note, $signature)) {
					return [$maker, "$maker (undecoded $signature)", ['tagGroup' => null]];
				}
			}
			foreach ($info['variants'] as $variantName => $variant) {
				if (static::variantMatches($variant, $note)) {
					return [$maker, $variantName, $variant];
				}
			}
		}
		return [null, '', []];
	}

	/**
	 * Indicates whether a variant's signature matches a note.  A signature-less variant
	 * matches any note when it is decodable, and only an all-zero note otherwise.
	 * @param array $variant The variant facts.
	 * @param string $note The makernote bytes.
	 * @return bool Whether the variant applies.
	 */
	protected static function variantMatches(array $variant, string $note): bool
	{
		foreach ($variant['signatures'] as $signature) {
			if (str_starts_with($note, $signature)) {
				return true;
			}
		}
		if ($variant['signatures'] !== []) {
			return false;
		}
		if (($variant['tagGroup'] ?? null) === null) {
			return trim($note, "\0") === '';
		}
		return true;
	}

	/**
	 * Decodes the note by its variant facts.  Subclasses extend for maker-specific
	 * post-processing; call the parent first.
	 * @param array $variant The variant facts.
	 * @param string $note The makernote bytes.
	 * @param string $tiffBytes The surrounding TIFF bytes ('' when unavailable).
	 * @param int $noteOffset The note's offset within the TIFF bytes.
	 * @param bool $bigEndian The TIFF byte order.
	 */
	protected function parseNote(array $variant, string $note, string $tiffBytes, int $noteOffset, bool $bigEndian): void
	{
		if (($variant['tagGroup'] ?? null) === null) {
			if (($variant['note'] ?? '') === 'Plain text makernote; fields separated by semicolons'
				|| str_starts_with($note, 'Rv') || str_starts_with($note, 'Rev')) {
				$this->_text = rtrim($note, "\0");
			}
			return;
		}

		$order = match ($variant['byteOrder'] ?? null) {
			'MM' => true,
			'II' => false,
			default => $bigEndian,
		};
		if ($variant['embeddedTiffHeader'] ?? false) {
			// Nikon Type 3: a complete TIFF structure follows the signature.
			try {
				$inner = static::TiffDocumentClass::fromString(substr($note, $variant['signatureLength']), [], $this->_counted);
				$inner->setIsBigEndian($inner->getIsBigEndian());
				$this->_counted = $inner;
				$this->_ifd = $inner->getIfd(0);
				$this->_bigEndian = $this->_ifd === null ? null : $inner->getIsBigEndian();
				$this->_warnings = array_merge($this->_warnings, $inner->getWarnings());
			} catch (\Prado\Exceptions\TIOException $e) {
				$this->_warnings[] = 'embedded TIFF header did not parse: ' . $e->getMessage();
			}
			return;
		}

		$ifdOffset = $variant['ifdOffset'] ?? null;
		if (isset($variant['ifdOffsetPointer'])) {
			// Fujifilm stores the IFD offset little-endian at a fixed note position.
			$pointer = $variant['ifdOffsetPointer'];
			$field = substr($note, $pointer['offset'], 4);
			$ifdOffset = strlen($field) === 4 ? unpack('V', $field)[1] : null;   // a note cut off before it has none
		}
		if ($ifdOffset === null) {
			return;
		}

		$reader = $this->createReader($order);
		$relative = ($variant['localOffsets'] ?? false) || ($variant['offsetsRelativeToMakernote'] ?? false);
		if ($relative) {
			// Offsets resolve within the note itself.
			[$this->_ifd] = $reader->readIfdAt($note, $ifdOffset, 0, $variant['hasNextIfdPointer'] ?? true);
		} elseif ($tiffBytes === '') {
			// Offsets are absolute, and there are only the note's bytes to read them in:
			// a value lies where its offset names, less the place of the note.
			[$this->_ifd] = $reader->readIfdAt($note, $ifdOffset, -$noteOffset, $variant['hasNextIfdPointer'] ?? true);
		} else {
			// Standard makernote offsets are absolute within the whole TIFF block.
			[$this->_ifd] = $reader->readIfdAt($tiffBytes, $noteOffset + $ifdOffset, 0, $variant['hasNextIfdPointer'] ?? true);
		}
		$this->_warnings = array_merge($this->_warnings, $reader->getWarnings());
		$this->_bigEndian = $this->_ifd === null ? null : $order;

		if (isset($variant['subIfd']) && $this->_ifd !== null) {
			$this->parseSubIfd($variant['subIfd'], $tiffBytes !== '' && !$relative ? $tiffBytes : $note);
		}
	}

	/**
	 * Decodes a nested signature-prefixed sub-IFD (the Ricoh camera-info block).
	 * @param array $spec The sub-IFD facts (tag, signatures, ifdOffset, byteOrder, ...).
	 * @param string $bytes The bytes the parent IFD's offsets address.
	 */
	protected function parseSubIfd(array $spec, string $bytes): void
	{
		$tag = $this->_ifd->getTag($spec['tag']);
		if ($tag === null || $tag->getOffset() === null) {
			return;
		}
		$block = substr($bytes, $tag->getOffset(), $tag->getCount());
		foreach ($spec['signatures'] as $signature) {
			if (str_starts_with($block, $signature)) {
				$reader = $this->createReader(($spec['byteOrder'] ?? 'MM') === 'MM');
				[$sub] = $reader->readIfdAt($block, $spec['ifdOffset'], 0, $spec['hasNextIfdPointer'] ?? false);
				$this->_warnings = array_merge($this->_warnings, $reader->getWarnings());
				if ($sub !== null) {
					$this->_subIfds[$spec['tagGroup']] = $sub;
				}
				return;
			}
		}
	}

	/**
	 * Returns the maker name.
	 * @return string The maker (e.g. 'Canon', 'Konica Minolta').
	 */
	public function getMaker(): string
	{
		return $this->_maker;
	}

	/**
	 * Returns the format variant name.
	 * @return string The variant (e.g. 'Nikon Type 3', 'Casio Type 1').
	 */
	public function getVariant(): string
	{
		return $this->_variant;
	}

	/**
	 * Returns the tag group interpreting the IFD.
	 * @return ?string The {@see TMakernoteTags} group, or null when undecodable.
	 */
	public function getTagGroup(): ?string
	{
		return $this->_tagGroup;
	}

	/**
	 * Indicates whether the note decoded to an IFD or text (rather than being merely
	 * recognized).
	 * @return bool Whether decoded content is available.
	 */
	public function getIsDecoded(): bool
	{
		return $this->_ifd !== null || $this->_text !== null;
	}

	/**
	 * Returns the decoded makernote IFD.
	 * @return ?TTIFFIfd The IFD, or null.
	 */
	public function getIfd(): ?TTIFFIfd
	{
		return $this->_ifd;
	}

	/**
	 * Tells the byte order the decoded IFD was read in: the one the maker's variant
	 * forces, the one of the TIFF structure a Nikon note embeds, or else the order of the
	 * block the note lies in.  Its values are decoded in it, as the values of a block are
	 * in the block's.
	 * @return ?bool Whether the IFD is big-endian, or null where none was decoded.
	 */
	public function getIsBigEndian(): ?bool
	{
		return $this->_bigEndian;
	}

	/**
	 * Returns the decoded nested sub-IFDs, keyed by their tag group.
	 * @return array<string, TTIFFIfd> The sub-IFDs.
	 */
	public function getSubIfds(): array
	{
		return $this->_subIfds;
	}

	/**
	 * Returns the plain-text makernote body (the Ricoh text form).
	 * @return ?string The text, or null.
	 */
	public function getText(): ?string
	{
		return $this->_text;
	}

	/**
	 * Returns the raw makernote bytes.
	 * @return string The note bytes.
	 */
	public function getNote(): string
	{
		return $this->_note;
	}

	/**
	 * Returns the parse anomalies.
	 * @return string[] The warnings.
	 */
	public function getWarnings(): array
	{
		return $this->_warnings;
	}

	/**
	 * Returns the human-readable text of a makernote tag.
	 * @param int $id The tag id.
	 * @return ?string The interpreted text, or null when absent.
	 */
	public function getTagText(int $id): ?string
	{
		$tag = $this->_ifd?->getTag($id);
		if ($tag === null || $this->_tagGroup === null) {
			return null;
		}
		return TMakernoteTags::textValue($tag, $this->_tagGroup, $this->_bigEndian);
	}

	/**
	 * Returns every decoded tag as name => interpreted text (unknown tags keyed
	 * 'Tag 0xNNNN').
	 * @return array<string, ?string> The name-to-text map.
	 */
	public function getValues(): array
	{
		$values = [];
		if ($this->_ifd === null || $this->_tagGroup === null) {
			return $values;
		}
		foreach ($this->_ifd->getTags() as $id => $tag) {
			$name = TMakernoteTags::nameOf($this->_tagGroup, $id) ?? sprintf('Tag 0x%04X', $id);
			$values[$name] = TMakernoteTags::textValue($tag, $this->_tagGroup, $this->_bigEndian);
		}
		return $values;
	}

	/**
	 * Extracts the embedded thumbnail of the makers that carry one (Casio tags
	 * 0x0004/0x2000, Olympus/Minolta tags 0x0081/0x0088), repairing the stripped
	 * leading 0xFF byte some cameras write.
	 * @return ?string The thumbnail JPEG bytes, or null when absent.
	 */
	public function getThumbnail(): ?string
	{
		$tags = null;
		foreach (TMakernoteTags::Headers[$this->_maker]['variants'] ?? [] as $variant) {
			if (isset($variant['thumbnailTags'])) {
				$tags = $variant['thumbnailTags'];
				break;
			}
		}
		if ($tags === null || $this->_ifd === null) {
			return null;
		}
		foreach ($tags as $id) {
			$tag = $this->_ifd->getTag($id);
			if ($tag === null) {
				continue;
			}
			$data = $tag->getBytes();
			if (strlen($data) < 4) {
				continue;
			}
			if ($data[0] !== "\xFF" && $data[1] === "\xD8") {
				$data[0] = "\xFF";   // repair the maker-stripped SOI first byte
			}
			if (str_starts_with($data, "\xFF\xD8")) {
				return $data;
			}
		}
		return null;
	}
}
