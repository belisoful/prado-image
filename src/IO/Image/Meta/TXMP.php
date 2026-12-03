<?php

/**
 * TXMP class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta;

use Prado\Exceptions\TIOException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\IConformable;
use Prado\IO\Image\TConformanceCategory;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\IPrivacyScrubbable;
use Prado\IO\Image\TPrivacyCategory;
use Prado\TComponent;

/**
 * TXMP class.
 *
 * An XMP metadata packet (ISO 16684-1) as a live DOM: {@see parse()} loads the RDF/XML
 * of a JPEG APP1 XMP segment, a PNG `iTXt` chunk, a WebP `XMP ` chunk, or the TIFF tag
 * 700 form, and {@see toPacketText()} serializes it back inside the `xpacket` wrapper
 * with the whitespace padding in-place editors rely on.
 *
 * Properties are addressed by namespace URI and local name, and the reader models the
 * whole XMP value grammar:
 *
 * | Form | {@see getProperty()} answers |
 * |------|------------------------------|
 * | Simple value (element or attribute shorthand) | the string |
 * | `rdf:Alt` / `rdf:Bag` / `rdf:Seq` | a list array, recursively read |
 * | Structure (`rdf:parseType="Resource"`, a nested `rdf:Description`, or attribute shorthand) | a field-name to value array |
 * | Arrays of structures (`xmpMM:History`, `Iptc4xmpExt` blocks) | a list of field arrays |
 * | A qualified value (`rdf:value` plus qualifiers) | the value, with {@see getQualifiers()} for the rest |
 *
 * Language alternatives get first-class treatment — {@see getLangAlt()} answers the
 * whole language map, {@see getLangAltValue()} selects one with the specification's
 * `x-default` fallback, and {@see setLangAlt()} writes them — and
 * {@see getByPath() path expressions} (`xmpMM:History[1]/stEvt:action`) reach into
 * nested structures.  {@see getProperties()} enumerates everything the packet holds.
 *
 * ```php
 * $xmp = $jpeg->getXMP() ?? TXMP::blank();
 * $xmp->getLangAltValue(TXMP::NS_DC, 'title', 'de');       // 'Sonnenuntergang'
 * $xmp->setKeywords(['sunset', 'norway']);
 * $xmp->getByPath('xmpMM:History[1]/stEvt:action');        // 'edited'
 * $jpeg->setXMP($xmp);                                     // split across APP1 if large
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.iso.org/standard/75163.html ISO 16684-1 (XMP)
 */
class TXMP extends TComponent implements IPrivacyScrubbable, IConformable
{
	use \Prado\IO\Image\TStreamIOTrait;

	/** The RDF syntax namespace. */
	public const NS_RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

	/** The x:xmpmeta wrapper namespace. */
	public const NS_X = 'adobe:ns:meta/';

	/** The XML namespace (xml:lang and friends). */
	public const NS_XML = 'http://www.w3.org/XML/1998/namespace';

	/** The Dublin Core namespace. */
	public const NS_DC = 'http://purl.org/dc/elements/1.1/';

	/** The XMP Basic namespace. */
	public const NS_XMP = 'http://ns.adobe.com/xap/1.0/';

	/** The XMP Rights Management namespace. */
	public const NS_RIGHTS = 'http://ns.adobe.com/xap/1.0/rights/';

	/** The XMP Media Management namespace. */
	public const NS_MM = 'http://ns.adobe.com/xap/1.0/mm/';

	/** The XMP Basic Job Ticket namespace. */
	public const NS_BJ = 'http://ns.adobe.com/xap/1.0/bj/';

	/** The XMP Paged-Text namespace. */
	public const NS_TPG = 'http://ns.adobe.com/xap/1.0/t/pg/';

	/** The XMP Dynamic Media namespace. */
	public const NS_DM = 'http://ns.adobe.com/xmp/1.0/DynamicMedia/';

	/** The XMP note namespace (carrying the extended-XMP digest). */
	public const NS_NOTE = 'http://ns.adobe.com/xmp/note/';

	/** The Adobe PDF namespace. */
	public const NS_PDF = 'http://ns.adobe.com/pdf/1.3/';

	/** The Photoshop namespace. */
	public const NS_PHOTOSHOP = 'http://ns.adobe.com/photoshop/1.0/';

	/** The Camera Raw settings namespace. */
	public const NS_CRS = 'http://ns.adobe.com/camera-raw-settings/1.0/';

	/** The additional EXIF properties namespace (exifEX). */
	public const NS_EXIF_AUX = 'http://ns.adobe.com/exif/1.0/aux/';

	/** The embedded TIFF properties namespace. */
	public const NS_TIFF = 'http://ns.adobe.com/tiff/1.0/';

	/** The embedded EXIF properties namespace. */
	public const NS_EXIF = 'http://ns.adobe.com/exif/1.0/';

	/** The EXIF 2.3 extension properties namespace. */
	public const NS_EXIFEX = 'http://cipa.jp/exif/1.0/';

	/** The IPTC Core namespace. */
	public const NS_IPTC_CORE = 'http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/';

	/** The IPTC Extension namespace. */
	public const NS_IPTC_EXT = 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/';

	/** The PLUS licensing namespace. */
	public const NS_PLUS = 'http://ns.useplus.org/ldf/xmp/1.0/';

	/** The Google photo-sphere (panorama) namespace. */
	public const NS_GPANO = 'http://ns.google.com/photos/1.0/panorama/';

	/** The Metadata Working Group image-regions namespace (named face regions). */
	public const NS_MWG_RS = 'http://www.metadataworkinggroup.com/schemas/regions/';

	/** The Microsoft Photo 1.2 namespace (People Tagging regions). */
	public const NS_MP = 'http://ns.microsoft.com/photo/1.2/';

	/** The Job (stJob) structure namespace. */
	public const NS_STJOB = 'http://ns.adobe.com/xap/1.0/sType/Job#';

	/** The resource-event (stEvt) structure namespace. */
	public const NS_STEVT = 'http://ns.adobe.com/xap/1.0/sType/ResourceEvent#';

	/** The resource-reference (stRef) structure namespace. */
	public const NS_STREF = 'http://ns.adobe.com/xap/1.0/sType/ResourceRef#';

	/** The dimensions (stDim) structure namespace. */
	public const NS_STDIM = 'http://ns.adobe.com/xap/1.0/sType/Dimensions#';

	/** The version (stVer) structure namespace. */
	public const NS_STVER = 'http://ns.adobe.com/xap/1.0/sType/Version#';

	/** The xpacket id of a writable packet. */
	public const XPACKET_ID = 'W5M0MpCehiHzreSzNTczkc9d';

	/** The language of the default alternative. */
	public const DefaultLanguage = 'x-default';

	/** @var array<string, string> The canonical prefix of each known namespace. */
	public const Prefixes = [
		self::NS_DC => 'dc',
		self::NS_XMP => 'xmp',
		self::NS_RIGHTS => 'xmpRights',
		self::NS_MM => 'xmpMM',
		self::NS_BJ => 'xmpBJ',
		self::NS_TPG => 'xmpTPg',
		self::NS_DM => 'xmpDM',
		self::NS_NOTE => 'xmpNote',
		self::NS_PDF => 'pdf',
		self::NS_PHOTOSHOP => 'photoshop',
		self::NS_CRS => 'crs',
		self::NS_EXIF_AUX => 'aux',
		self::NS_TIFF => 'tiff',
		self::NS_EXIF => 'exif',
		self::NS_EXIFEX => 'exifEX',
		self::NS_IPTC_CORE => 'Iptc4xmpCore',
		self::NS_IPTC_EXT => 'Iptc4xmpExt',
		self::NS_PLUS => 'plus',
		self::NS_GPANO => 'GPano',
		self::NS_MWG_RS => 'mwg-rs',
		self::NS_MP => 'MP',
		self::NS_STJOB => 'stJob',
		self::NS_STEVT => 'stEvt',
		self::NS_STREF => 'stRef',
		self::NS_STDIM => 'stDim',
		self::NS_STVER => 'stVer',
	];

	/** @var int The default whitespace padding bytes appended for in-place editing. */
	protected const PACKET_PADDING = 2048;

	/** @var \DOMDocument The packet DOM. */
	private \DOMDocument $_dom;

	/** @var int The whitespace padding bytes {@see toPacketText()} appends. */
	private int $_packetPadding = self::PACKET_PADDING;

	/** @var bool Whether the packet is marked writable (`end="w"`). */
	private bool $_writable = true;

	/** @var array<string, string> The extra namespace => prefix registrations. */
	private array $_prefixes = [];

	/**
	 * @var string What the text of a packet may consist of: the characters XML 1.0 allows,
	 *   as UTF-8.  Text that is not valid UTF-8 does not match at all.
	 */
	/**
	 * @var int The most attributes one tag of a packet may have.  A packet written by any
	 *   tool has a few hundred on its fullest: the parser of libxml2 before 2.12 compares
	 *   each attribute of a tag with every other, so that 40,000 on one tag took it three
	 *   seconds.  A subclass names its own number here.
	 */
	public const MaxAttributes = 4096;

	public const TextPattern = '/^[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*$/Du';

	/**
	 * @var array<string, array{0: int, 1: string, 2: int}> How a packet that is not UTF-8
	 *   begins: for each opening, the bytes of a code unit, the {@see unpack()} code of one
	 *   and the length of the byte order mark to step over.  The four-byte openings come
	 *   first, since UTF-32 in the low-byte-first order begins as UTF-16 does.
	 */
	protected const UnicodeSignatures = [
		"\x00\x00\xFE\xFF" => [4, 'N', 4],
		"\xFF\xFE\x00\x00" => [4, 'V', 4],
		"\x00\x00\x00<" => [4, 'N', 0],
		"<\x00\x00\x00" => [4, 'V', 0],
		"\xFE\xFF" => [2, 'n', 2],
		"\xFF\xFE" => [2, 'v', 2],
		"\x00<" => [2, 'n', 0],
		"<\x00" => [2, 'v', 0],
	];

	/**
	 * @var string The XML declaration a packet may begin with, and nothing looser: the
	 *   version, then the encoding, whose name is the first group, then whether the
	 *   document stands alone.
	 */
	protected const DeclarationPattern = '/^<\?xml[ \t\r\n]+version[ \t\r\n]*=[ \t\r\n]*["\']1\.[0-9]+["\']'
		. '(?:[ \t\r\n]+encoding[ \t\r\n]*=[ \t\r\n]*["\']([A-Za-z][A-Za-z0-9._\-]*)["\'])?'
		. '(?:[ \t\r\n]+standalone[ \t\r\n]*=[ \t\r\n]*["\'](?:yes|no)["\'])?[ \t\r\n]*\?>/';

	/**
	 * @var string[] The names, in capitals, under which a packet may declare itself
	 *   Latin-1, or the ASCII that is its lower half.  Every other encoding that is not
	 *   Unicode is refused: read by the parser, its markup is not the bytes that were
	 *   counted.
	 */
	protected const LatinEncodings = ['ISO-8859-1', 'ISO_8859-1', 'ISO-LATIN-1', 'LATIN1', 'L1', 'US-ASCII', 'ASCII'];

	/** The namespace of namespace declarations themselves, which no property can be in. */
	public const NS_XMLNS = 'http://www.w3.org/2000/xmlns/';

	/** @var string What a property name, a field name or a prefix may be: an XML name with no colon. */
	public const NamePattern = '/^[\pL_][\pL\pN_.\-]*$/Du';

	/**
	 * Constructs an XMP over a DOM (a blank skeleton by default).
	 * @param ?\DOMDocument $dom The packet DOM, or null for a blank packet.
	 */
	final public function __construct(?\DOMDocument $dom = null)
	{
		$this->_dom = $dom ?? static::blankDom();
		parent::__construct();
	}

	/**
	 * Indicates whether ext-dom, which is suggested rather than required, is loaded.
	 * Without it a packet reads as absent, as one that does not parse does, and making one
	 * throws.
	 * @return bool Whether the DOM classes are available.
	 */
	protected static function hasDom(): bool
	{
		return class_exists(\DOMDocument::class, false);
	}

	/**
	 * Builds the minimal x:xmpmeta / rdf:RDF skeleton.
	 * @throws TIOException When ext-dom is not loaded.
	 * @return \DOMDocument The blank packet DOM.
	 */
	protected static function blankDom(): \DOMDocument
	{
		if (!static::hasDom()) {
			throw new TIOException('xmp_dom_required');
		}
		$dom = new \DOMDocument('1.0', 'UTF-8');
		$meta = $dom->createElementNS(self::NS_X, 'x:xmpmeta');
		$dom->appendChild($meta);
		$meta->appendChild($dom->createElementNS(self::NS_RDF, 'rdf:RDF'));
		return $dom;
	}

	/**
	 * Returns a blank packet.
	 * @return static The empty XMP.
	 */
	public static function blank(): static
	{
		return new static();
	}

	/**
	 * Parses an XMP packet (raw RDF/XML, with or without the xpacket wrapper).
	 * @param string $xml The packet text.
	 * A document that declares a document type is not a packet.  XMP defines none, and a
	 * document type is where entities are declared: the parser keeps a reference to one as
	 * a node, so its own guard against expansion never sees it, and reading a property's
	 * text then expands every reference, in memory the limit does not count until the text
	 * comes back: a packet of a few kilobytes read as hundreds of megabytes.  It is also
	 * where attributes are given defaults, which the parser adds to every tag they name
	 * without the text holding a `=` for any of them.
	 *
	 * Nor is one with more markup than {@see allowsMarkup()} takes: it reads as absent,
	 * as metadata over a ceiling does, and its container reports it as a carrier that
	 * was not read.  The markup is counted in the text {@see normalizeText()} answers,
	 * which is the text the parser is then given: UTF-8, with no XML declaration to say
	 * it is anything else.
	 * @return false|static The parsed XMP, or false when the text is empty, is in no
	 *   encoding a packet has, the XML does not parse, it declares a document type, it
	 *   holds more markup than is read, or it carries no rdf:RDF element.
	 */
	public static function parse(string $xml): false|static
	{
		if (!static::hasDom()) {
			return false;
		}
		$xml = static::normalizeText($xml);
		if ($xml === null || !static::allowsMarkup($xml)) {
			return false;
		}
		$dom = new \DOMDocument('1.0', 'UTF-8');
		$useErrors = libxml_use_internal_errors(true);
		$loaded = $dom->loadXML($xml);
		libxml_clear_errors();
		libxml_use_internal_errors($useErrors);
		if (!$loaded || $dom->getElementsByTagNameNS(self::NS_RDF, 'RDF')->length === 0) {
			return false;
		}
		$xmp = new static($dom);
		// A packet is written back with the padding it had, and writable or not as it
		// said.  Given this library's own two kilobytes, a packet that had none came back
		// from a scrub longer than it went in, and no longer fitted where it had lain.
		$end = strrpos($xml, '<?xpacket end=');
		$xmp->_packetPadding = $end === false ? 0 : max(0, $end - strlen(rtrim(substr($xml, 0, $end), " \t\r\n")) - 1);
		$xmp->_writable = $end === false || substr($xml, $end + 15, 1) !== 'r';
		return $xmp;
	}

	/**
	 * Answers the text of a packet as the UTF-8 the parser is given, or null for text that
	 * is no packet.  A packet is Unicode: UTF-8, or UTF-16 or UTF-32 in either byte order,
	 * told by its byte order mark or by the zero bytes beside its first `<`, and those two
	 * are rewritten as UTF-8 here.  The XML declaration is taken off, having been held to
	 * naming that same encoding, and a second one is refused.  One encoding that is not
	 * Unicode is read as well, because writers use it and a byte of it is a character
	 * whatever the byte: Latin-1 ({@see LatinEncodings}), rewritten as UTF-8 like the others.
	 *
	 * This is what makes {@see allowsMarkup()} a count of what the parser will see.  The
	 * parser otherwise decides the encoding for itself, from the first four bytes and from
	 * the declaration: a packet declared as UTF-7 writes its `<` and `=` as other bytes, so
	 * that forty thousand attributes on one tag were counted as none; so does one in a
	 * 16-bit encoding or in EBCDIC.  With no declaration, no byte order mark and no zero
	 * byte the parser reads UTF-8 and nothing else.  A document type is refused here
	 * rather than after the parse, for the defaults it gives attributes.
	 *
	 * Zero bytes that end the text, with or without white space among them, are the
	 * padding a writer of fixed-length fields leaves and are taken off; a zero byte with
	 * anything else after it makes the text no packet, since the parser reads no further
	 * than the first and what followed would be neither read nor counted.
	 * @param string $xml The packet text as it was stored.
	 * @return ?string The text as UTF-8 without its XML declaration, or null.
	 */
	protected static function normalizeText(string $xml): ?string
	{
		$bits = 8;
		foreach (self::UnicodeSignatures as $signature => [$width, $format, $skip]) {
			if (str_starts_with($xml, (string) $signature)) {
				$xml = static::decodeUnits(substr($xml, $skip), $width, $format);
				$bits = $width * 8;
				break;
			}
		}
		if ($xml === null) {
			return null;
		}
		if (str_starts_with($xml, "\xEF\xBB\xBF")) {
			$xml = substr($xml, 3);
		}
		$zero = strpos($xml, "\0");
		if ($zero !== false) {
			// Zero bytes after a packet are padding, and the parser has always stopped at
			// the first.  With anything else behind it, a zero byte hides that from the
			// parser and from the count alike.
			if (strspn($xml, "\0 \t\r\n", $zero) !== strlen($xml) - $zero) {
				return null;
			}
			$xml = substr($xml, 0, $zero);
		}
		if (str_contains($xml, '<!DOCTYPE')) {
			return null;
		}
		if (preg_match('/^<\?xml[ \t\r\n]/', $xml) === 1) {
			if (preg_match(self::DeclarationPattern, $xml, $match) !== 1) {
				return null;
			}
			$encoding = $match[1] ?? '';
			$xml = substr($xml, strlen($match[0]));
			if ($bits === 8 && in_array(strtoupper($encoding), self::LatinEncodings, true)) {
				$xml = (string) preg_replace_callback(
					'/[\x80-\xFF]/',
					static fn (array $byte): string => chr(0xC0 | (ord($byte[0]) >> 6)) . chr(0x80 | (ord($byte[0]) & 0x3F)),
					$xml,
				);
			} elseif (preg_match($bits === 8 ? '/^(?:UTF-?8)?$/Di' : '/^(?:UTF-?' . $bits . '(?:[BL]E)?)?$/Di', $encoding) !== 1) {
				return null;
			}
			if (preg_match('/^<\?xml[ \t\r\n]/', $xml) === 1) {
				return null;   // the parser would take this one for the declaration
			}
		}
		return $xml === '' ? null : $xml;   // DOMDocument::loadXML() throws a \ValueError on an empty source
	}

	/**
	 * Rewrites UTF-16 or UTF-32 text as UTF-8, a block at a time and without an extension.
	 * @param string $text The text, after any byte order mark.
	 * @param int $width The bytes of one code unit: 2 or 4.
	 * @param string $format The {@see unpack()} code of one unit in the text's byte order.
	 * @return ?string The text as UTF-8, or null when it is not whole units, a surrogate
	 *   stands without its pair, or a unit is no character.
	 */
	protected static function decodeUnits(string $text, int $width, string $format): ?string
	{
		$length = strlen($text);
		if ($length % $width !== 0) {
			return null;
		}
		$decoded = [];
		$high = null;
		for ($offset = 0; $offset < $length; $offset += 8192) {
			$block = '';
			foreach (unpack($format . '*', substr($text, $offset, 8192)) as $unit) {
				if ($high !== null) {
					if ($unit < 0xDC00 || $unit > 0xDFFF) {
						return null;
					}
					$unit = 0x10000 + (($high - 0xD800) << 10) + ($unit - 0xDC00);
					$high = null;
				} elseif ($width === 2 && $unit >= 0xD800 && $unit <= 0xDBFF) {
					$high = $unit;
					continue;
				} elseif ($unit > 0x10FFFF || ($unit >= 0xD800 && $unit <= 0xDFFF)) {
					return null;
				}
				$block .= match (true) {
					$unit < 0x80 => chr($unit),
					$unit < 0x800 => chr(0xC0 | $unit >> 6) . chr(0x80 | $unit & 0x3F),
					$unit < 0x10000 => chr(0xE0 | $unit >> 12) . chr(0x80 | $unit >> 6 & 0x3F) . chr(0x80 | $unit & 0x3F),
					default => chr(0xF0 | $unit >> 18) . chr(0x80 | $unit >> 12 & 0x3F) . chr(0x80 | $unit >> 6 & 0x3F) . chr(0x80 | $unit & 0x3F),
				};
			}
			$decoded[] = $block;
		}
		return $high === null ? implode('', $decoded) : null;
	}

	/**
	 * Tells whether a packet holds no more markup than is read, judged from its text
	 * before the parser sees it.  Its tags and attributes are counted as parts against the
	 * {@see TImageFile::getMaxParts() part ceiling}, since each becomes a node costing far
	 * more than its few bytes; and no one tag may have more than {@see MaxAttributes}.
	 * Every tag opens with `<`, one that closes an element with `</`, and every attribute
	 * has its `=`; the text between has neither often enough to matter -- a `<` there is
	 * written as an entity -- so they are counted as characters, and the attributes of a
	 * tag are the `=` up to the next `<`.
	 * @param string $xml The packet text.
	 * @return bool Whether the packet is read.
	 */
	protected static function allowsMarkup(string $xml): bool
	{
		$attributes = substr_count($xml, '=');
		$tags = substr_count($xml, '<') - substr_count($xml, '</');
		if (!TImageFile::allowsPartCount($tags + $attributes, strlen($xml))) {
			return false;
		}
		if ($attributes > static::MaxAttributes) {
			foreach (explode('<', $xml) as $tag) {
				if (substr_count($tag, '=') > static::MaxAttributes) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Parses an XMP packet from a PSR-7 stream or stream resource, reading from the
	 * current position to the end.
	 * @param mixed $stream The {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @return false|static The parsed XMP, or false when the XML does not parse.
	 */
	public static function fromStream(mixed $stream): false|static
	{
		return static::parse(static::sourceBytes($stream));
	}

	/**
	 * Returns the packet DOM for direct manipulation.
	 * @return \DOMDocument The DOM.
	 */
	public function getDom(): \DOMDocument
	{
		return $this->_dom;
	}

	/**
	 * Returns the whitespace padding {@see toPacketText()} appends.
	 * @return int The padding in bytes.
	 */
	public function getPacketPadding(): int
	{
		return $this->_packetPadding;
	}

	/**
	 * Sets the whitespace padding {@see toPacketText()} appends, which lets an editor
	 * grow the packet in place.
	 * @param int $value The padding in bytes.
	 */
	public function setPacketPadding(int $value): void
	{
		$this->_packetPadding = max(0, $value);
	}

	/**
	 * Indicates whether the packet is marked writable.
	 * @return bool Whether the trailer is `end="w"` rather than `end="r"`.
	 */
	public function getIsWritable(): bool
	{
		return $this->_writable;
	}

	/**
	 * Sets whether the packet is marked writable (`end="w"`) or read-only (`end="r"`).
	 * @param bool $value Whether the packet is writable.
	 */
	public function setIsWritable(bool $value): void
	{
		$this->_writable = $value;
	}

	/**
	 * Registers the prefix a namespace serializes under, for schemas beyond
	 * {@see Prefixes}.
	 * @param string $namespace The namespace URI.
	 * @param string $prefix The prefix.
	 * @throws TInvalidDataValueException When the namespace or the prefix is one no schema
	 *   can have: among them the namespaces of RDF and of the packet's wrapper, the
	 *   prefixes XML keeps for itself, which begin `xml`, and a prefix that already names
	 *   another namespace.
	 */
	public function registerNamespace(string $namespace, string $prefix): void
	{
		self::assertNamespace($namespace);
		self::assertName($prefix);
		if ($namespace === self::NS_RDF || $namespace === self::NS_X) {
			throw new TInvalidDataValueException('xmp_namespace_invalid', $namespace);
		}
		// One prefix names one namespace: a packet written with two under the same one
		// would say of each property that it is in the other.
		$taken = array_search($prefix, $this->_prefixes + self::Prefixes, true);
		if (stripos($prefix, 'xml') === 0 || $prefix === 'rdf' || $prefix === 'x' || ($taken !== false && $taken !== $namespace)) {
			throw new TInvalidDataValueException('xmp_name_invalid', $prefix);
		}
		$this->_prefixes[$namespace] = $prefix;
	}

	/**
	 * Refuses text a packet cannot hold: bytes that are not UTF-8, and the characters XML
	 * has no way to write (a NUL, most control characters).  Written anyway, the first
	 * makes the whole packet unreadable and the second cuts the text short, and neither
	 * says so.  An array is checked through: its items, and the names of a structure's
	 * fields.
	 * @param mixed $value The value about to be written.
	 * @param bool $namesFields Whether the string keys of an array are field names, as
	 *   they are everywhere but in a language alternative. Default true.
	 * @throws TInvalidDataValueException When any text or field name cannot be written.
	 */
	protected static function assertValue(mixed $value, bool $namesFields = true): void
	{
		if (is_array($value)) {
			foreach ($value as $key => $item) {
				if (is_string($key) && $namesFields) {
					array_map([self::class, 'assertName'], explode(':', $key, 2));
				}
				self::assertValue(is_string($key) && !$namesFields ? [$key, $item] : $item, $namesFields);
			}
			return;
		}
		if (is_string($value) && preg_match(self::TextPattern, $value) !== 1) {
			throw new TInvalidDataValueException('xmp_text_invalid');
		}
	}

	/**
	 * Refuses a name no XML element, attribute or prefix can have.  The pattern says what
	 * a name is made of; which letters and digits those are is the XML library's to say,
	 * and it is asked, since a name it refuses when the property is made is refused after
	 * the old value has gone.
	 * @param string $name The property name, field name or prefix.
	 * @throws TInvalidDataValueException When it is not a name.
	 */
	protected static function assertName(string $name): void
	{
		$named = preg_match(self::NamePattern, $name) === 1;
		if ($named) {
			try {
				(new \DOMDocument())->createElementNS('urn:x', 'x:' . $name);
			} catch (\DOMException) {
				$named = false;
			}
		}
		if (!$named) {
			throw new TInvalidDataValueException('xmp_name_invalid', $name);
		}
	}

	/**
	 * Refuses a namespace that is empty, is not text a packet can hold, or is one of the
	 * two XML keeps for itself: nothing but `xml:lang` and its like is in the first, and
	 * nothing but a namespace declaration in the second.
	 * @param string $namespace The namespace URI.
	 * @throws TInvalidDataValueException When it cannot name a schema.
	 */
	protected static function assertNamespace(string $namespace): void
	{
		if (preg_match(self::TextPattern, $namespace) !== 1 || preg_match('/^\S+$/u', $namespace) !== 1
			|| $namespace === self::NS_XML || $namespace === self::NS_XMLNS) {
			throw new TInvalidDataValueException('xmp_namespace_invalid', $namespace);
		}
	}

	/**
	 * Returns the prefix a namespace serializes under.
	 * @param string $namespace The namespace URI.
	 * @return string The registered, canonical, declared, or generated prefix.
	 */
	public function prefixFor(string $namespace): string
	{
		return $this->_prefixes[$namespace] ?? self::Prefixes[$namespace] ?? $this->declaredPrefix($namespace, $this->getDeclaredPrefixes());
	}

	/**
	 * Returns the prefix each namespace is declared under in the packet: the first, where
	 * a namespace has several.
	 * @return array<string, string> The namespace URI => prefix map.
	 */
	protected function getDeclaredPrefixes(): array
	{
		return array_flip(array_reverse($this->getNamespaces(), true));
	}

	/**
	 * Returns the prefix of a namespace that is neither registered nor canonical: the one
	 * the packet declares it under, or a generated one.
	 * @param string $namespace The namespace URI.
	 * @param array<string, string> $declared The {@see getDeclaredPrefixes() declared prefixes}.
	 * @return string The declared or generated prefix.
	 */
	protected function declaredPrefix(string $namespace, array $declared): string
	{
		$prefix = (string) ($declared[$namespace] ?? '');
		return $prefix === '' ? 'ns' . (count($this->_prefixes) + 1) : $prefix;
	}

	/**
	 * Resolves a prefix to its namespace URI, across the canonical table, the
	 * registrations, and the packet's own declarations.
	 * @param string $prefix The prefix.
	 * @return ?string The namespace URI, or null when unknown.
	 */
	public function namespaceFor(string $prefix): ?string
	{
		$found = array_search($prefix, $this->_prefixes, true);
		if ($found !== false) {
			return $found;
		}
		$found = array_search($prefix, self::Prefixes, true);
		if ($found !== false) {
			return $found;
		}
		return $this->getNamespaces()[$prefix] ?? null;
	}

	/**
	 * Returns the rdf:RDF element.
	 * @return ?\DOMElement The RDF root, or null on a malformed DOM.
	 */
	protected function getRdf(): ?\DOMElement
	{
		// The first one, and not a count of them: counting walks the whole packet.
		return $this->_dom->getElementsByTagNameNS(self::NS_RDF, 'RDF')->item(0);
	}

	/**
	 * Returns the rdf:Description elements.
	 * @return \DOMElement[] The descriptions.
	 */
	protected function getDescriptions(): array
	{
		$rdf = $this->getRdf();
		if ($rdf === null) {
			return [];
		}
		$descriptions = [];
		foreach ($rdf->childNodes as $node) {
			if ($node instanceof \DOMElement && $node->namespaceURI === self::NS_RDF && $node->localName === 'Description') {
				$descriptions[] = $node;
			}
		}
		return $descriptions;
	}

	/**
	 * Returns the namespaces declared across the descriptions.
	 * @return array<string, string> The prefix => namespace URI map.
	 */
	public function getNamespaces(): array
	{
		[$inherited, $own] = $this->readDeclarations($this->getDescriptions());
		// Each description's scope in turn, a later one's prefix replacing an earlier
		// one's: what all inherit, then what each declares, then what the last inherits
		// of the prefixes an earlier one had declared again.
		$last = $own === [] ? [] : $own[count($own) - 1];
		$scopes = [...$own, array_diff_key($inherited, $last)];
		$namespaces = [];
		foreach ([$inherited, ...$scopes] as $declared) {
			foreach ($declared as $prefix => $uri) {
				if ($prefix !== 'xml' && $uri !== self::NS_RDF && $uri !== self::NS_X) {
					$namespaces[$prefix] = $uri;
				}
			}
		}
		return $namespaces;
	}

	/**
	 * Reads the namespace declarations in scope of the descriptions without asking for
	 * the whole scope of each.  The namespace axis lists what a node inherits as well as
	 * what it declares, at the cost of the square of that list every time it is asked: a
	 * packet of a hundred kilobytes that declares two thousand namespaces on rdf:RDF, over
	 * two thousand empty descriptions, took a minute to list.  What the descriptions
	 * inherit is read once, from the element that holds them, and what each declares is
	 * read from a copy of it that stands alone.
	 * @param \DOMElement[] $descriptions The rdf:Description elements.
	 * @return array{0: array<string, string>, 1: array<int, array<string, string>>} The
	 *   prefix => URI declarations every description inherits, then those each makes
	 *   itself together with the ones its own name and attributes use, in the order of
	 *   the descriptions; the default namespace is under the prefix ''.
	 */
	protected function readDeclarations(array $descriptions): array
	{
		if ($descriptions === []) {
			return [[], []];
		}
		$xpath = new \DOMXPath($this->_dom);
		$read = static function (\DOMNode $element) use ($xpath): array {
			$declared = [];
			foreach ($xpath->query('namespace::*', $element) as $node) {
				$declared[$node->localName === 'xmlns' ? '' : $node->localName] = $node->nodeValue;
			}
			return $declared;
		};
		$inherited = $read($descriptions[0]->parentNode);
		$own = [];
		foreach ($descriptions as $description) {
			$own[] = $read($description->cloneNode(false));
		}
		return [$inherited, $own];
	}

	/**
	 * Finds a property node: an attribute or child element of any rdf:Description.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return null|\DOMAttr|\DOMElement The property node, or null.
	 */
	protected function findProperty(string $namespace, string $name): null|\DOMElement|\DOMAttr
	{
		foreach ($this->getDescriptions() as $description) {
			if ($description->hasAttributeNS($namespace, $name)) {
				return $description->getAttributeNodeNS($namespace, $name);
			}
			foreach ($description->childNodes as $node) {
				if ($node instanceof \DOMElement && $node->namespaceURI === $namespace && $node->localName === $name) {
					return $node;
				}
			}
		}
		return null;
	}

	/**
	 * Indicates whether an XMP property exists.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return bool Whether the property is present.
	 */
	public function containsProperty(string $namespace, string $name): bool
	{
		return $this->findProperty($namespace, $name) !== null;
	}

	/**
	 * Reads a property, recursively: a string for a simple value, a list array for an
	 * rdf:Alt/Bag/Seq collection (whose items may themselves be structures), and a
	 * field-name to value array for a structure.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return null|array|string The value, or null when absent.
	 */
	public function getProperty(string $namespace, string $name): null|string|array
	{
		$node = $this->findProperty($namespace, $name);
		if ($node === null) {
			return null;
		}
		if ($node instanceof \DOMAttr) {
			return $node->value;
		}
		return $this->readNode($node);
	}

	/**
	 * Reads a property node's value by the XMP value grammar.
	 * @param \DOMElement $node The property (or item) element.
	 * @return array|string The value.
	 */
	protected function readNode(\DOMElement $node): string|array
	{
		$collection = $this->findCollection($node);
		if ($collection !== null) {
			$items = [];
			foreach ($collection->childNodes as $child) {
				if ($child instanceof \DOMElement && $child->namespaceURI === self::NS_RDF && $child->localName === 'li') {
					$items[] = $this->readNode($child);
				}
			}
			return $items;
		}

		// A nested rdf:Description is the longhand structure (and qualifier) form.
		$description = null;
		foreach ($node->childNodes as $child) {
			if ($child instanceof \DOMElement && $child->namespaceURI === self::NS_RDF && $child->localName === 'Description') {
				$description = $child;
				break;
			}
		}
		$source = $description ?? $node;

		// A qualified value reads as its rdf:value; the qualifiers come from
		// getQualifiers().
		foreach ($source->childNodes as $child) {
			if ($child instanceof \DOMElement && $child->namespaceURI === self::NS_RDF && $child->localName === 'value') {
				return $this->readNode($child);
			}
		}

		$structure = $this->readStructureFields($source);
		if ($structure !== []) {
			return $structure;
		}
		if ($source->getAttributeNS(self::NS_RDF, 'parseType') === 'Resource' || $description !== null) {
			return [];   // an empty structure, not a text value
		}
		return $node->textContent;
	}

	/**
	 * Reads the fields of a structure: the namespaced attribute shorthand and the
	 * child elements.
	 * @param \DOMElement $node The structure element.
	 * @return array The field-name to value map.
	 */
	protected function readStructureFields(\DOMElement $node): array
	{
		$structure = [];
		foreach ($node->attributes as $attribute) {
			if ($attribute->namespaceURI !== null
				&& $attribute->namespaceURI !== self::NS_RDF
				&& $attribute->namespaceURI !== self::NS_XML
				&& $attribute->prefix !== 'xmlns') {
				$structure[$attribute->localName] = $attribute->value;
			}
		}
		foreach ($node->childNodes as $child) {
			if ($child instanceof \DOMElement && !($child->namespaceURI === self::NS_RDF && $child->localName === 'Description')) {
				$structure[$child->localName] = $this->readNode($child);
			}
		}
		return $structure;
	}

	/**
	 * Returns the rdf:Alt, rdf:Bag, or rdf:Seq child of a property node.
	 * @param \DOMElement $node The property element.
	 * @return ?\DOMElement The collection element, or null when the value is not an array.
	 */
	protected function findCollection(\DOMElement $node): ?\DOMElement
	{
		foreach ($node->childNodes as $child) {
			if ($child instanceof \DOMElement && $child->namespaceURI === self::NS_RDF
				&& in_array($child->localName, ['Alt', 'Bag', 'Seq'], true)) {
				return $child;
			}
		}
		return null;
	}

	/**
	 * Returns the array form of a property.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return ?string 'Alt', 'Bag', or 'Seq', or null when the property is absent or
	 *   not an array.
	 */
	public function getArrayType(string $namespace, string $name): ?string
	{
		$node = $this->findProperty($namespace, $name);
		if (!$node instanceof \DOMElement) {
			return null;
		}
		return $this->findCollection($node)?->localName;
	}

	/**
	 * Returns a property's items as a list, whatever its array form (a simple value
	 * answers as a one-item list).
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return array The items.
	 */
	public function getArrayItems(string $namespace, string $name): array
	{
		$value = $this->getProperty($namespace, $name);
		if ($value === null) {
			return [];
		}
		return is_array($value) && array_is_list($value) ? $value : [$value];
	}

	/**
	 * Appends an item to an array property, creating the array when absent.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @param mixed $value The item value (a string, a structure array, or a nested array).
	 * @param string $arrayType The array form to create: 'Bag', 'Seq', or 'Alt'. Default 'Bag'.
	 */
	public function addArrayItem(string $namespace, string $name, mixed $value, ?string $arrayType = null): void
	{
		$existing = $this->getArrayType($namespace, $name)
			?? $arrayType
			?? TXMPSchemas::arrayFormOf($namespace, $name)
			?? 'Bag';
		$items = $this->getArrayItems($namespace, $name);
		$items[] = $value;
		$this->setProperty($namespace, $name, $items, $existing);
	}

	/**
	 * Reads a language-alternative property as a language map.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return array<string, string> The language to text map ('x-default' included),
	 *   empty when the property is absent.
	 */
	public function getLangAlt(string $namespace, string $name): array
	{
		$node = $this->findProperty($namespace, $name);
		if ($node instanceof \DOMAttr) {
			return [self::DefaultLanguage => $node->value];
		}
		if (!$node instanceof \DOMElement) {
			return [];
		}
		$collection = $this->findCollection($node);
		if ($collection === null) {
			return [self::DefaultLanguage => $node->textContent];
		}
		$values = [];
		$index = 0;
		foreach ($collection->childNodes as $child) {
			if ($child instanceof \DOMElement && $child->namespaceURI === self::NS_RDF && $child->localName === 'li') {
				$lang = $child->getAttributeNS(self::NS_XML, 'lang');
				$values[$lang !== '' ? $lang : ($index === 0 ? self::DefaultLanguage : (string) $index)] = $child->textContent;
				$index++;
			}
		}
		return $values;
	}

	/**
	 * Reads one language of a language-alternative property, falling back the way the
	 * specification prescribes: the exact language, then the same primary language
	 * (`de` for `de-CH`), then `x-default`, then the first alternative.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @param string $language The requested language. Default 'x-default'.
	 * @return ?string The text, or null when the property is absent.
	 */
	public function getLangAltValue(string $namespace, string $name, string $language = self::DefaultLanguage): ?string
	{
		$values = $this->getLangAlt($namespace, $name);
		if ($values === []) {
			return null;
		}
		if (isset($values[$language])) {
			return $values[$language];
		}
		$primary = strtolower(explode('-', $language)[0]);
		foreach ($values as $lang => $text) {
			if (strtolower(explode('-', $lang)[0]) === $primary) {
				return $text;
			}
		}
		return $values[self::DefaultLanguage] ?? reset($values);
	}

	/**
	 * Writes (or removes, when empty) a language-alternative property, ordering
	 * `x-default` first as the specification requires.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @param array<string, string> $values The language to text map.
	 */
	public function setLangAlt(string $namespace, string $name, array $values): void
	{
		self::assertNamespace($namespace);
		self::assertName($name);
		self::assertValue($values, false);   // before anything is removed: a refusal leaves the packet as it was
		$this->removeProperty($namespace, $name);
		if ($values === []) {
			return;
		}
		if (isset($values[self::DefaultLanguage])) {
			$values = [self::DefaultLanguage => $values[self::DefaultLanguage]] + $values;
		}
		$prefix = $this->prefixFor($namespace);
		$description = $this->descriptionFor($namespace, $prefix);
		$property = $this->_dom->createElementNS($namespace, "$prefix:$name");
		$description->appendChild($property);
		$collection = $this->_dom->createElementNS(self::NS_RDF, 'rdf:Alt');
		$property->appendChild($collection);
		foreach ($values as $language => $text) {
			$li = $this->_dom->createElementNS(self::NS_RDF, 'rdf:li');
			$li->setAttributeNS(self::NS_XML, 'xml:lang', (string) $language);
			$li->appendChild($this->_dom->createTextNode((string) $text));
			$collection->appendChild($li);
		}
	}

	/**
	 * Returns the qualifiers of a qualified property (the fields beside its
	 * `rdf:value`).
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return array The qualifier name to value map (empty when unqualified).
	 */
	public function getQualifiers(string $namespace, string $name): array
	{
		$node = $this->findProperty($namespace, $name);
		if (!$node instanceof \DOMElement) {
			return [];
		}
		$source = $node;
		foreach ($node->childNodes as $child) {
			if ($child instanceof \DOMElement && $child->namespaceURI === self::NS_RDF && $child->localName === 'Description') {
				$source = $child;
				break;
			}
		}
		$hasValue = false;
		foreach ($source->childNodes as $child) {
			if ($child instanceof \DOMElement && $child->namespaceURI === self::NS_RDF && $child->localName === 'value') {
				$hasValue = true;
				break;
			}
		}
		if (!$hasValue) {
			return [];
		}
		$qualifiers = $this->readStructureFields($source);
		unset($qualifiers['value']);
		return $qualifiers;
	}

	/**
	 * Reads a property as a date.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return ?\DateTimeImmutable The instant, or null when absent or unparsable.
	 */
	public function getDateProperty(string $namespace, string $name): ?\DateTimeImmutable
	{
		$value = $this->getProperty($namespace, $name);
		if (!is_string($value) || $value === '') {
			return null;
		}
		try {
			return new \DateTimeImmutable($value);
		} catch (\Exception $e) {
			return null;
		}
	}

	/**
	 * Writes (or removes, when null) a property as an ISO 8601 date.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @param ?\DateTimeInterface $value The instant, or null to remove the property.
	 */
	public function setDateProperty(string $namespace, string $name, ?\DateTimeInterface $value): void
	{
		$this->setProperty($namespace, $name, $value?->format('Y-m-d\TH:i:sP'));
	}

	/**
	 * Reads a value through an XMP path expression: `prefix:name`, array indexes
	 * (`dc:creator[1]`, one-based), and structure fields joined by `/`
	 * (`xmpMM:History[1]/stEvt:action`).
	 * @param string $path The path expression.
	 * @return mixed The value, or null when any step is absent.
	 */
	public function getByPath(string $path): mixed
	{
		$steps = explode('/', trim($path, '/'));
		$value = null;
		foreach ($steps as $index => $step) {
			if (!preg_match('/^(?:([^:\[\]]+):)?([^\[\]]+)((?:\[\d+\])*)$/', trim($step), $match)) {
				return null;
			}
			[, $prefix, $name, $indexes] = $match;
			if ($index === 0) {
				$namespace = $prefix === '' ? null : $this->namespaceFor($prefix);
				if ($namespace === null) {
					return null;
				}
				$value = $this->getProperty($namespace, $name);
			} else {
				if (!is_array($value) || !array_key_exists($name, $value)) {
					return null;
				}
				$value = $value[$name];
			}
			if ($indexes !== '' && preg_match_all('/\[(\d+)\]/', $indexes, $all)) {
				foreach ($all[1] as $position) {
					if (!is_array($value) || !array_key_exists((int) $position - 1, $value)) {
						return null;
					}
					$value = $value[(int) $position - 1];
				}
			}
		}
		return $value;
	}

	/**
	 * Enumerates every top-level property in the packet.
	 * @return array<string, mixed> The `prefix:name` to value map, in document order.
	 */
	public function getProperties(): array
	{
		$properties = [];
		foreach ($this->getLabelledNodes() as $label => $node) {
			$properties[$label] = $node instanceof \DOMAttr ? $node->value : $this->readNode($node);
		}
		return $properties;
	}

	/**
	 * Lists the node each top-level property is read from, under the name it is shown by.
	 * The packet is walked once and its namespace declarations are read once, and only
	 * when a property is in a namespace that is neither registered nor canonical: asked
	 * of {@see prefixFor()} and {@see getProperty()} for each property in turn, both went
	 * through every description again, so that four thousand descriptions took a minute.
	 * @return array<string, \DOMAttr|\DOMElement> The first node of each property by its
	 *   `prefix:name`, in document order; where two namespaces are shown under one prefix,
	 *   the later property of a name.
	 */
	protected function getLabelledNodes(): array
	{
		$labelled = [];
		$declared = null;
		foreach ($this->getPropertyNodes() as [$node]) {
			$namespace = $node->namespaceURI;
			$prefix = $this->_prefixes[$namespace] ?? self::Prefixes[$namespace] ?? $this->declaredPrefix($namespace, $declared ??= $this->getDeclaredPrefixes());
			$labelled[$prefix . ':' . $node->localName] = $node;
		}
		return $labelled;
	}

	/**
	 * Enumerates the namespace and name of every top-level property.
	 * @return array<int, array{0: string, 1: string}> The [namespace, name] pairs.
	 */
	public function getPropertyNames(): array
	{
		$names = [];
		foreach ($this->getPropertyNodes() as [$node]) {
			$names[] = [$node->namespaceURI, $node->localName];
		}
		return $names;
	}

	/**
	 * Lists the nodes of every top-level property in the order of the packet: the
	 * attributes of each rdf:Description, then its child elements.  One walk of the
	 * packet, where asking for each property in turn is a search of it for each.
	 * @return array<string, array<int, \DOMAttr|\DOMElement>> The nodes of each property,
	 *   keyed by its namespace, a space, and its local name.
	 */
	protected function getPropertyNodes(): array
	{
		$nodes = [];
		foreach ($this->getDescriptions() as $description) {
			foreach (self::propertyNodesOf($description) as $key => $found) {
				foreach ($found as $node) {
					$nodes[$key][] = $node;   // one at a time: merged, the list was copied for every description
				}
			}
		}
		return $nodes;
	}

	/**
	 * Lists the nodes of the properties one rdf:Description holds: its attributes that
	 * are properties, then its child elements.
	 * @param \DOMElement $description The description.
	 * @return array<string, array<int, \DOMAttr|\DOMElement>> The nodes of each property,
	 *   keyed as {@see getPropertyNodes()} keys them.
	 */
	protected static function propertyNodesOf(\DOMElement $description): array
	{
		$nodes = [];
		foreach ($description->attributes as $attribute) {
			if ($attribute->namespaceURI !== null
				&& $attribute->namespaceURI !== self::NS_RDF
				&& $attribute->namespaceURI !== self::NS_XML
				&& $attribute->prefix !== 'xmlns') {
				$nodes[$attribute->namespaceURI . ' ' . $attribute->localName][] = $attribute;
			}
		}
		foreach ($description->childNodes as $child) {
			if ($child instanceof \DOMElement && $child->namespaceURI !== null) {
				$nodes[$child->namespaceURI . ' ' . $child->localName][] = $child;
			}
		}
		return $nodes;
	}

	/**
	 * Removes a property.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return bool Whether a property was removed.
	 */
	public function removeProperty(string $namespace, string $name): bool
	{
		// One pass over the descriptions: found again from the top after each removal, a
		// property stated in every description cost the square of their number.
		$removed = false;
		foreach ($this->getDescriptions() as $description) {
			$attribute = $description->getAttributeNodeNS($namespace, $name);
			if ($attribute instanceof \DOMAttr) {
				$description->removeAttributeNode($attribute);
				$removed = true;
			}
			foreach (iterator_to_array($description->childNodes) as $node) {
				if ($node instanceof \DOMElement && $node->namespaceURI === $namespace && $node->localName === $name) {
					$description->removeChild($node);
					$removed = true;
				}
			}
		}
		return $removed;
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	/**
	 * @var array<int, array<int, array{0: string, 1: string}>> The XMP properties each
	 *   {@see TPrivacyCategory} flag removes, as [namespace, property] pairs — the same
	 *   facts the EXIF and IPTC scrubs remove, in their XMP schema homes.
	 */
	protected const PrivacyProperties = [
		TPrivacyCategory::Location => [
			[self::NS_EXIF, 'GPSLatitude'], [self::NS_EXIF, 'GPSLongitude'], [self::NS_EXIF, 'GPSAltitude'],
			[self::NS_EXIF, 'GPSAltitudeRef'], [self::NS_EXIF, 'GPSVersionID'],
			[self::NS_EXIF, 'GPSMapDatum'], [self::NS_EXIF, 'GPSImgDirection'], [self::NS_EXIF, 'GPSImgDirectionRef'],
			[self::NS_EXIF, 'GPSDestLatitude'], [self::NS_EXIF, 'GPSDestLongitude'], [self::NS_EXIF, 'GPSAreaInformation'],
			[self::NS_EXIF, 'GPSProcessingMethod'], [self::NS_EXIF, 'GPSSpeed'], [self::NS_EXIF, 'GPSSpeedRef'],
			[self::NS_EXIF, 'GPSTrack'], [self::NS_EXIF, 'GPSTrackRef'], [self::NS_EXIF, 'GPSDifferential'],
			[self::NS_EXIF, 'GPSHPositioningError'],
			[self::NS_PHOTOSHOP, 'City'], [self::NS_PHOTOSHOP, 'State'], [self::NS_PHOTOSHOP, 'Country'],
			[self::NS_IPTC_CORE, 'Location'], [self::NS_IPTC_CORE, 'CountryCode'],
			[self::NS_IPTC_EXT, 'LocationCreated'], [self::NS_IPTC_EXT, 'LocationShown'],
			[self::NS_DC, 'coverage'],
		],
		TPrivacyCategory::Author => [
			[self::NS_DC, 'creator'], [self::NS_DC, 'rights'], [self::NS_DC, 'publisher'], [self::NS_DC, 'contributor'],
			[self::NS_RIGHTS, 'Owner'], [self::NS_RIGHTS, 'UsageTerms'], [self::NS_RIGHTS, 'WebStatement'],
			[self::NS_RIGHTS, 'Marked'], [self::NS_RIGHTS, 'Certificate'],
			[self::NS_PHOTOSHOP, 'Credit'], [self::NS_PHOTOSHOP, 'Source'], [self::NS_PHOTOSHOP, 'AuthorsPosition'],
			[self::NS_PHOTOSHOP, 'CaptionWriter'],
			[self::NS_IPTC_CORE, 'CreatorContactInfo'],
			[self::NS_IPTC_EXT, 'PersonInImage'], [self::NS_IPTC_EXT, 'PersonInImageWDetails'],
			[self::NS_PLUS, 'ImageCreator'], [self::NS_PLUS, 'ImageSupplier'], [self::NS_PLUS, 'CopyrightOwner'],
			[self::NS_PLUS, 'Licensor'], [self::NS_PLUS, 'ImageSupplierImageID'],
			// Face regions name the people in the picture: the MWG regions (mwg-rs:Name)
			// and Microsoft's People Tagging (MPRI:PersonDisplayName) beneath MP:RegionInfo.
			[self::NS_MWG_RS, 'Regions'], [self::NS_MP, 'RegionInfo'],
			[self::NS_TIFF, 'Artist'], [self::NS_TIFF, 'Copyright'],
			[self::NS_CRS, 'Copyright'], [self::NS_CRS, 'ContactInfo'],   // of a preset or a look
			[self::NS_EXIF, 'CameraOwnerName'], [self::NS_EXIFEX, 'CameraOwnerName'],
			[self::NS_EXIFEX, 'Photographer'], [self::NS_EXIFEX, 'ImageEditor'],
			[self::NS_EXIF_AUX, 'OwnerName'], [self::NS_XMP, 'Author'], [self::NS_PDF, 'Author'],
		],
		TPrivacyCategory::Description => [
			[self::NS_DC, 'title'], [self::NS_DC, 'description'], [self::NS_DC, 'subject'],
			[self::NS_PHOTOSHOP, 'Headline'], [self::NS_PHOTOSHOP, 'Instructions'], [self::NS_PHOTOSHOP, 'Category'],
			[self::NS_PHOTOSHOP, 'SupplementalCategories'], [self::NS_PHOTOSHOP, 'TransmissionReference'],
			[self::NS_IPTC_CORE, 'SubjectCode'], [self::NS_IPTC_CORE, 'IntellectualGenre'], [self::NS_IPTC_CORE, 'Scene'],
			[self::NS_IPTC_EXT, 'Event'], [self::NS_IPTC_EXT, 'AdditionalModelInformation'],
			[self::NS_XMP, 'Label'], [self::NS_XMP, 'Rating'], [self::NS_XMP, 'Nickname'],
			[self::NS_EXIF, 'UserComment'], [self::NS_TIFF, 'ImageDescription'],
			[self::NS_EXIF, 'RelatedSoundFile'], [self::NS_EXIFEX, 'Title'], [self::NS_CRS, 'RawFileName'],
			// What a raw converter's presets, looks, local corrections and masks are called,
			// and where on the writer's disk the converter kept its cache.
			[self::NS_CRS, 'Cluster'], [self::NS_CRS, 'LookName'], [self::NS_CRS, 'Description'], [self::NS_CRS, 'Group'],
			[self::NS_CRS, 'Name'], [self::NS_CRS, 'ShortName'], [self::NS_CRS, 'SortName'], [self::NS_CRS, 'CorrectionName'],
			[self::NS_CRS, 'MaskName'], [self::NS_CRS, 'NegativeCachePath'],
			[self::NS_DC, 'relation'], [self::NS_DC, 'source'], [self::NS_XMP, 'BaseURL'],
			[self::NS_PDF, 'Keywords'], [self::NS_PDF, 'Title'], [self::NS_PDF, 'Subject'],
		],
		TPrivacyCategory::CameraModel => [
			[self::NS_TIFF, 'Make'], [self::NS_TIFF, 'Model'],
			[self::NS_EXIF, 'LensMake'], [self::NS_EXIF, 'LensModel'], [self::NS_EXIF, 'LensSpecification'],
			[self::NS_EXIFEX, 'LensMake'], [self::NS_EXIFEX, 'LensModel'], [self::NS_EXIFEX, 'LensSpecification'],
			[self::NS_EXIF_AUX, 'Lens'], [self::NS_EXIF_AUX, 'LensInfo'], [self::NS_EXIF_AUX, 'LensID'],
			// The camera and the lens again, as the profiles a raw converter chose for them.
			[self::NS_CRS, 'CameraProfile'], [self::NS_CRS, 'CameraProfileDigest'], [self::NS_CRS, 'CameraModelRestriction'],
			[self::NS_CRS, 'LensProfileName'], [self::NS_CRS, 'LensProfileFilename'], [self::NS_CRS, 'LensProfileDigest'],
			[self::NS_CRS, 'LensProfileMatchKeyCameraModelName'], [self::NS_CRS, 'LensProfileMatchKeyExifMake'],
			[self::NS_CRS, 'LensProfileMatchKeyExifModel'], [self::NS_CRS, 'LensProfileMatchKeyLensID'],
			[self::NS_CRS, 'LensProfileMatchKeyLensInfo'], [self::NS_CRS, 'LensProfileMatchKeyLensName'],
		],
		TPrivacyCategory::SerialNumber => [
			[self::NS_EXIF, 'BodySerialNumber'], [self::NS_EXIF, 'LensSerialNumber'], [self::NS_EXIF, 'ImageUniqueID'],
			[self::NS_EXIFEX, 'BodySerialNumber'], [self::NS_EXIFEX, 'LensSerialNumber'],
			[self::NS_EXIF_AUX, 'SerialNumber'], [self::NS_EXIF_AUX, 'LensSerialNumber'], [self::NS_EXIF_AUX, 'ImageNumber'],
			[self::NS_MM, 'DocumentID'], [self::NS_MM, 'InstanceID'], [self::NS_MM, 'OriginalDocumentID'],
			[self::NS_MM, 'DerivedFrom'], [self::NS_MM, 'History'], [self::NS_MM, 'Ingredients'],
			[self::NS_MM, 'Pantry'], [self::NS_MM, 'ManageTo'], [self::NS_MM, 'ManageUI'], [self::NS_MM, 'Manager'],
			[self::NS_MM, 'ManagedFrom'], [self::NS_MM, 'RenditionOf'], [self::NS_MM, 'VersionID'], [self::NS_MM, 'Versions'],
			[self::NS_IPTC_EXT, 'DigitalImageGUID'], [self::NS_IPTC_EXT, 'RegistryId'],
			[self::NS_DC, 'identifier'], [self::NS_XMP, 'Identifier'],
			[self::NS_CRS, 'UUID'], [self::NS_CRS, 'CorrectionSyncID'], [self::NS_CRS, 'MaskSyncID'],
		],
		TPrivacyCategory::Timestamp => [
			[self::NS_XMP, 'CreateDate'], [self::NS_XMP, 'ModifyDate'], [self::NS_XMP, 'MetadataDate'],
			[self::NS_EXIF, 'DateTimeOriginal'], [self::NS_EXIF, 'DateTimeDigitized'],
			[self::NS_EXIF, 'OffsetTime'], [self::NS_EXIF, 'OffsetTimeOriginal'], [self::NS_EXIF, 'OffsetTimeDigitized'],
			[self::NS_EXIFEX, 'OffsetTime'], [self::NS_EXIFEX, 'OffsetTimeOriginal'], [self::NS_EXIFEX, 'OffsetTimeDigitized'],
			[self::NS_TIFF, 'DateTime'], [self::NS_PHOTOSHOP, 'DateCreated'],
			[self::NS_DC, 'date'], [self::NS_GPANO, 'FirstPhotoDate'], [self::NS_GPANO, 'LastPhotoDate'],
		],
		TPrivacyCategory::Software => [
			[self::NS_XMP, 'CreatorTool'], [self::NS_TIFF, 'Software'],
			[self::NS_EXIF, 'CameraFirmware'], [self::NS_EXIFEX, 'CameraFirmware'],
			[self::NS_EXIF_AUX, 'Firmware'],
			[self::NS_PDF, 'Producer'], [self::NS_PDF, 'Creator'],
			[self::NS_TIFF, 'HostComputer'], [self::NS_PHOTOSHOP, 'History'],
			[self::NS_EXIFEX, 'RAWDevelopingSoftware'], [self::NS_EXIFEX, 'ImageEditingSoftware'], [self::NS_EXIFEX, 'MetadataEditingSoftware'],
			[self::NS_GPANO, 'CaptureSoftware'], [self::NS_GPANO, 'StitchingSoftware'],
			[self::NS_X, 'xmptk'],   // the toolkit that wrote the packet, on its outermost element
		],
		TPrivacyCategory::MakerNote => [
			[self::NS_EXIF, 'MakerNote'],
		],
		TPrivacyCategory::Thumbnail => [
			[self::NS_XMP, 'Thumbnails'],
		],
	];

	/**
	 * @var array<string, string[]> The properties that describe the picture and stay
	 *   through a scrub, by namespace, with the fields their structures are made of.  No
	 *   namespace is kept whole: a raw converter's holds the names of the camera, the lens
	 *   and the writer's files beside its settings, and those are in
	 *   {@see PrivacyProperties}.  With the properties of that list these are every
	 *   property this class knows: any other is of unknown purpose, reported as such and
	 *   removed when that is asked for.  And each is kept only for holding what a setting
	 *   or a measurement is ({@see isSettingText()}); the properties whose definition is
	 *   text of the writer's choosing are not here.
	 */
	protected const PictureProperties = [
		self::NS_TIFF => [
			'ImageWidth', 'ImageLength', 'BitsPerSample', 'Compression', 'PhotometricInterpretation', 'Orientation',
			'SamplesPerPixel', 'PlanarConfiguration', 'YCbCrSubSampling', 'YCbCrPositioning', 'XResolution', 'YResolution',
			'ResolutionUnit', 'TransferFunction', 'WhitePoint', 'PrimaryChromaticities', 'YCbCrCoefficients',
			'ReferenceBlackWhite', 'NativeDigest',
		],
		self::NS_EXIF => [
			'ExifVersion', 'FlashpixVersion', 'ColorSpace', 'ComponentsConfiguration', 'CompressedBitsPerPixel',
			'PixelXDimension', 'PixelYDimension', 'ExposureTime', 'FNumber', 'ExposureProgram',
			'ISOSpeedRatings', 'OECF', 'ShutterSpeedValue', 'ApertureValue', 'BrightnessValue', 'ExposureBiasValue',
			'MaxApertureValue', 'SubjectDistance', 'MeteringMode', 'LightSource', 'Flash', 'FocalLength', 'SubjectArea',
			'FlashEnergy', 'SpatialFrequencyResponse', 'FocalPlaneXResolution', 'FocalPlaneYResolution',
			'FocalPlaneResolutionUnit', 'SubjectLocation', 'ExposureIndex', 'SensingMethod', 'FileSource', 'SceneType',
			'CFAPattern', 'CustomRendered', 'ExposureMode', 'WhiteBalance', 'DigitalZoomRatio', 'FocalLengthIn35mmFilm',
			'SceneCaptureType', 'GainControl', 'Contrast', 'Saturation', 'Sharpness', 'DeviceSettingDescription',
			'SubjectDistanceRange', 'NativeDigest',
			// The fields of exif:Flash, and of the tables: the numbers of each, not the
			// names a table gives its columns or the settings a device describes in words.
			'Fired', 'Return', 'Mode', 'Function', 'RedEyeMode', 'Columns', 'Rows', 'Values',
		],
		self::NS_EXIFEX => [
			'PhotographicSensitivity', 'SensitivityType', 'StandardOutputSensitivity', 'RecommendedExposureIndex',
			'ISOSpeed', 'ISOSpeedLatitudeyyy', 'ISOSpeedLatitudezzz', 'Gamma', 'CompositeImage',
			'SourceImageNumberOfCompositeImage', 'SourceExposureTimesOfCompositeImage', 'InteroperabilityIndex',
		],
		self::NS_EXIF_AUX => [
			'ApproximateFocusDistance', 'FlashCompensation', 'DistortionCorrectionAlreadyApplied',
			'LateralChromaticAberrationCorrectionAlreadyApplied', 'VignetteCorrectionAlreadyApplied',
			'IsMergedHDR', 'IsMergedPanorama',
		],
		// How a raw converter renders the picture: its settings, and the fields of its
		// local corrections, masks and looks.
		self::NS_CRS => [
			'Active', 'Alpha', 'AlreadyApplied', 'Amount', 'Angle', 'AreaComponents', 'AreaModels', 'AutoBrightness',
			'AutoContrast', 'AutoExposure', 'AutoLateralCA', 'AutoShadows', 'AutoTone', 'AutoToneDigest',
			'AutoToneDigestNoSat', 'AutoWhiteVersion', 'BaseHighlightGuideInputDigest', 'BaseHighlightGuideTable',
			'BaseHighlightGuideVersion', 'BaseLayeredDepthInputDigest', 'BaseLayeredDepthTable', 'BaseLayeredDepthVersion',
			'BaseRawDepthInputDigest', 'BaseRawDepthTable', 'BaseRawDepthVersion', 'Blacks2012', 'BlueHue', 'BlueSaturation',
			'BlurAmount', 'BokehAspect', 'BokehRotation', 'BokehShape', 'BokehShapeDetail', 'Bottom', 'Brightness',
			'CatEyeAmount', 'CatEyeScale', 'CenterValue', 'CenterWeight', 'ChromaticAberrationB', 'ChromaticAberrationR',
			'CircularGradientBasedCorrections', 'Clarity', 'Clarity2012', 'ClipboardAspectRatio', 'ClipboardOrientation',
			'ColorAmount', 'ColorGradeBlending', 'ColorGradeGlobalHue', 'ColorGradeGlobalLum', 'ColorGradeGlobalSat',
			'ColorGradeHighlightLum', 'ColorGradeMidtoneHue', 'ColorGradeMidtoneLum', 'ColorGradeMidtoneSat',
			'ColorGradeShadowLum', 'ColorNoiseReduction', 'ColorNoiseReductionDetail', 'ColorNoiseReductionSmoothness',
			'ColorRangeMaskAreaSampleInfo', 'ColorVariance', 'CompatibleVersion', 'Contrast', 'Contrast2012',
			'ConvertToGrayscale', 'Converter', 'CorrectionActive', 'CorrectionAmount', 'CorrectionMasks',
			'CorrectionRangeMask', 'CropAngle', 'CropBottom', 'CropConstrainToUnitSquare', 'CropConstrainToWarp',
			'CropHeight', 'CropLeft', 'CropRight', 'CropTop', 'CropUnit', 'CropUnits', 'CropWidth', 'DNGIgnoreSidecars',
			'Dabs', 'DefaultAutoGray', 'DefaultAutoTone', 'DefaultsSpecificToISO', 'DefaultsSpecificToSerial', 'Defringe',
			'DefringeGreenAmount', 'DefringeGreenHueHi', 'DefringeGreenHueLo', 'DefringePurpleAmount', 'DefringePurpleHueHi',
			'DefringePurpleHueLo', 'Dehaze', 'DepthBasedCorrections', 'DepthFeather', 'DepthMapInfo', 'DepthMax', 'DepthMin',
			'DepthSource', 'Exposure', 'Exposure2012', 'Feather', 'FillLight', 'Flipped', 'Flow', 'FocalRange',
			'FocalRangeSource', 'FullX', 'FullY', 'GradientBasedCorrections', 'GrainAmount', 'GrainFrequency', 'GrainSeed',
			'GrainSize', 'GrayMixerAqua', 'GrayMixerBlue', 'GrayMixerGreen', 'GrayMixerMagenta', 'GrayMixerOrange',
			'GrayMixerPurple', 'GrayMixerRed', 'GrayMixerYellow', 'GreenHue', 'GreenSaturation', 'HDREditMode', 'HDRMaxValue',
			'HasCrop', 'HasSettings', 'Highlight2012', 'HighlightRecovery', 'Highlights2012', 'HighlightsBoost',
			'HighlightsThreshold', 'HueAdjustmentAqua', 'HueAdjustmentBlue', 'HueAdjustmentGreen', 'HueAdjustmentMagenta',
			'HueAdjustmentOrange', 'HueAdjustmentPurple', 'HueAdjustmentRed', 'HueAdjustmentYellow', 'IncrementalTemperature',
			'IncrementalTint', 'InputDigest', 'Invert', 'JPEGHandling', 'LabMax', 'LabMin', 'Left', 'LensBlur',
			'LensManualDistortionAmount', 'LensProfileChromaticAberrationScale', 'LensProfileDistortionScale',
			'LensProfileEnable', 'LensProfileIsEmbedded', 'LensProfileMatchKeyIsRaw', 'LensProfileMatchKeySensorFormatFactor',
			'LensProfileSetup', 'LensProfileVignettingScale', 'LocalBlacks2012', 'LocalBrightness', 'LocalClarity',
			'LocalClarity2012', 'LocalContrast', 'LocalContrast2012', 'LocalCorrectedDepth', 'LocalCurveRefineSaturation',
			'LocalDefringe', 'LocalDehaze', 'LocalExposure', 'LocalExposure2012', 'LocalHighlights2012', 'LocalHue',
			'LocalLuminanceNoise', 'LocalMoire', 'LocalSaturation', 'LocalShadows2012', 'LocalSharpness', 'LocalTemperature',
			'LocalTexture', 'LocalTint', 'LocalToningHue', 'LocalToningSaturation', 'LocalWhites2012', 'Look', 'LookTable',
			'LumEq', 'LumFeather', 'LumMax', 'LumMin', 'LumRange', 'LuminanceAdjustmentAqua', 'LuminanceAdjustmentBlue',
			'LuminanceAdjustmentGreen', 'LuminanceAdjustmentMagenta', 'LuminanceAdjustmentOrange',
			'LuminanceAdjustmentPurple', 'LuminanceAdjustmentRed', 'LuminanceAdjustmentYellow', 'LuminanceDepthSampleInfo',
			'LuminanceNoiseReductionContrast', 'LuminanceNoiseReductionDetail', 'LuminanceSmoothing', 'MaskActive',
			'MaskBlendMode', 'MaskDigest', 'MaskGroupBasedCorrections', 'MaskInverted', 'MaskSubType', 'MaskValue',
			'MaskVersion', 'Masks', 'Method', 'Midpoint', 'MoireFilter', 'NegativeCacheLargePreviewSize',
			'NegativeCacheMaximumSize', 'OffsetY', 'Opacity', 'Origin', 'OverrideLookVignette', 'PaintBasedCorrections',
			'Parameters', 'ParametricDarks', 'ParametricHighlightSplit', 'ParametricHighlights', 'ParametricLights',
			'ParametricMidtoneSplit', 'ParametricShadowSplit', 'ParametricShadows', 'PerimeterValue', 'PerspectiveAspect',
			'PerspectiveHorizontal', 'PerspectiveRotate', 'PerspectiveScale', 'PerspectiveUpright', 'PerspectiveVertical',
			'PerspectiveX', 'PerspectiveY', 'PointColors', 'PostCropVignetteAmount', 'PostCropVignetteFeather',
			'PostCropVignetteHighlightContrast', 'PostCropVignetteMidpoint', 'PostCropVignetteRoundness',
			'PostCropVignetteStyle', 'PresetType', 'ProcessVersion', 'RGBMax', 'RGBMin', 'Radius', 'RangeMaskMapInfo',
			'RedEyeInfo', 'RedHue', 'RedSaturation', 'ReferencePoint', 'RetouchAreas', 'RetouchInfo', 'Right', 'Roundness',
			'SDRBlend', 'SDRBrightness', 'SDRContrast', 'SDRHighlights', 'SDRShadows', 'SDRWhites', 'SampleType',
			'SampledArea', 'SampledRange', 'Saturation', 'SaturationAdjustmentAqua', 'SaturationAdjustmentBlue',
			'SaturationAdjustmentGreen', 'SaturationAdjustmentMagenta', 'SaturationAdjustmentOrange',
			'SaturationAdjustmentPurple', 'SaturationAdjustmentRed', 'SaturationAdjustmentYellow', 'Seed', 'ShadowTint',
			'Shadows', 'Shadows2012', 'SharpenDetail', 'SharpenEdgeMasking', 'SharpenRadius', 'Sharpness', 'SizeX', 'SizeY',
			'Smoothness', 'SourceState', 'SourceX', 'SphericalAberration', 'SplitToningBalance', 'SplitToningHighlightHue',
			'SplitToningHighlightSaturation', 'SplitToningShadowHue', 'SplitToningShadowSaturation', 'SpotType',
			'SubjectRange', 'SupportsAmount', 'SupportsColor', 'SupportsHighDynamicRange', 'SupportsMonochrome',
			'SupportsNormalDynamicRange', 'SupportsOutputReferred', 'SupportsSceneReferred', 'TIFFHandling', 'Temperature',
			'Texture', 'Tint', 'ToggleStyleAmount', 'ToggleStyleDigest', 'ToneCurve', 'ToneCurveBlue', 'ToneCurveGreen',
			'ToneCurveName', 'ToneCurveName2012', 'ToneCurvePV2012', 'ToneCurvePV2012Blue', 'ToneCurvePV2012Green',
			'ToneCurvePV2012Red', 'ToneCurveRed', 'ToneMapStrength', 'Top', 'Type', 'UprightCenterMode', 'UprightCenterNormX',
			'UprightCenterNormY', 'UprightDependentDigest', 'UprightFocalLength35mm', 'UprightFocalMode',
			'UprightFourSegmentsCount', 'UprightFourSegments_0', 'UprightFourSegments_1', 'UprightFourSegments_2',
			'UprightFourSegments_3', 'UprightGuidedDependentDigest', 'UprightPreview', 'UprightTransformCount',
			'UprightTransform_0', 'UprightTransform_1', 'UprightTransform_2', 'UprightTransform_3', 'UprightTransform_4',
			'UprightTransform_5', 'UprightVersion', 'Version', 'Vibrance', 'VignetteAmount', 'VignetteMidpoint', 'What',
			'WhiteBalance', 'Whites2012', 'WholeImageArea', 'X', 'Y', 'ZeroX', 'ZeroY',
		],
		// How a panorama is projected.
		self::NS_GPANO => [
			'CroppedAreaImageHeightPixels', 'CroppedAreaImageWidthPixels', 'CroppedAreaLeftPixels', 'CroppedAreaTopPixels',
			'ExposureLockUsed', 'FullPanoHeightPixels', 'FullPanoWidthPixels', 'InitialCameraDolly',
			'InitialHorizontalFOVDegrees', 'InitialVerticalFOVDegrees', 'InitialViewHeadingDegrees',
			'InitialViewPitchDegrees', 'InitialViewRollDegrees', 'LargestValidInteriorRectHeight',
			'LargestValidInteriorRectLeft', 'LargestValidInteriorRectTop', 'LargestValidInteriorRectWidth',
			'PoseHeadingDegrees', 'PosePitchDegrees', 'PoseRollDegrees', 'ProjectionType', 'SourcePhotosCount',
			'UsePanoramaViewer',
		],
		self::NS_PHOTOSHOP => ['ColorMode', 'ICCProfile', 'LegacyIPTCDigest', 'Urgency'],
		self::NS_DC => ['format'],
		self::NS_NOTE => ['HasExtendedXMP'],
	];

	/**
	 * @var string What a property that is kept may hold whatever it is: nothing, a
	 *   boolean, a digest of thirty-two hexadecimal digits with or without the list of
	 *   tags it was taken over, or numbers -- whole, decimal or rational, one or a list,
	 *   after the one letter a brush stroke begins with.
	 */
	protected const SettingPattern = '/^(?:|[Tt]rue|[Ff]alse|(?:[0-9]+(?:,[0-9]+)*;)?[0-9A-Fa-f]{32}'
		. '|(?:[A-Za-z] )?[+\-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+\-]?[0-9]+)?(?:[ ,;\/]+[+\-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+\-]?[0-9]+)?)*)$/D';

	/** @var int The longest text of numbers a kept property may hold. */
	protected const MaxSettingLength = 1024;

	/**
	 * @var array<string, string[]> The words a kept property may hold in place of a
	 *   number, by its namespace, a space and its name: the few each definition lists.
	 *   A word that is not listed here is text of the writer's choosing as far as this
	 *   class can tell, and the property holding it is of unknown purpose.
	 */
	protected const PictureWords = [
		self::NS_DC . ' format' => [
			'image/jpeg', 'image/tiff', 'image/png', 'image/apng', 'image/webp', 'image/gif', 'image/heic', 'image/heif',
			'image/avif', 'image/jxl', 'image/dng', 'image/x-adobe-dng', 'image/vnd.adobe.photoshop',
			'application/vnd.adobe.photoshop', 'video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/avi',
		],
		self::NS_PHOTOSHOP . ' ICCProfile' => [
			'sRGB IEC61966-2.1', 'Adobe RGB (1998)', 'Display P3', 'ProPhoto RGB', 'Dot Gain 20%', 'Gray Gamma 2.2',
			'U.S. Web Coated (SWOP) v2',
		],
		self::NS_EXIFEX . ' InteroperabilityIndex' => ['R98', 'R03', 'THM'],
		self::NS_GPANO . ' ProjectionType' => ['equirectangular', 'cylindrical'],
		self::NS_CRS . ' WhiteBalance' => ['As Shot', 'Auto', 'Daylight', 'Cloudy', 'Shade', 'Tungsten', 'Fluorescent', 'Flash', 'Custom'],
		self::NS_CRS . ' ToneCurveName' => ['Linear', 'Medium Contrast', 'Strong Contrast', 'Custom'],
		self::NS_CRS . ' ToneCurveName2012' => ['Linear', 'Medium Contrast', 'Strong Contrast', 'Custom'],
		self::NS_CRS . ' LensProfileSetup' => ['LensDefaults', 'Auto', 'Custom'],
		self::NS_CRS . ' PresetType' => ['Normal', 'Look'],
		self::NS_CRS . ' What' => ['Correction', 'Mask/Gradient', 'Mask/CircularGradient', 'Mask/Paint', 'Mask/Image', 'Mask/Range'],
		self::NS_CRS . ' SpotType' => ['clone', 'heal'],
		self::NS_CRS . ' SourceState' => ['sourceInvalid', 'sourceSetExplicitly', 'sourceAutoComputed'],
		self::NS_CRS . ' Method' => ['gaussian', 'poisson'],
		self::NS_CRS . ' MoireFilter' => ['Off', 'On'],
	];

	/**
	 * @var string The data of the two processing instructions a packet is wrapped in: the
	 *   one that begins it, with or without the byte order mark, and the one that ends it.
	 *   Any other processing instruction, and either of these holding more, is markup of
	 *   no known purpose.
	 */
	protected const WrapperPattern = '/^(?:begin=(["\'])(?:\xEF\xBB\xBF)?\1[ \t\r\n]+id=(["\'])' . self::XPACKET_ID . '\2|end=(["\'])[wr]\3)[ \t\r\n]*$/D';

	/** @var ?array<string, int> The category that removes each property of {@see PrivacyProperties}, by namespace, a space and name; built when first asked. */
	private static ?array $_propertyCategories = null;

	/** @var ?array<string, true> The properties of {@see PictureProperties}, by namespace, a space and name; built with the categories. */
	private static ?array $_pictureProperties = null;

	/**
	 * Reports what the packet holds that is of no purpose this class knows: properties
	 * in no list of it and markup that is no property at all ({@see classifyNodes()},
	 * {@see findLooseMarkup()}), and properties that describe the picture holding what
	 * their definition does not.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report.
	 * @return array<string, string> What is unread, by name.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		if (($types & TPrivacyCategory::UnknownBlock) === 0) {
			return [];
		}
		$count = $this->findLooseMarkup();
		$overfull = [];
		foreach ($this->classifyNodes() as $found) {
			if ($found[1] !== TPrivacyCategory::UnknownBlock) {
				continue;
			}
			if (isset($found[3])) {
				$overfull[$found[2]] = true;
			} else {
				$count++;
			}
		}
		$report = [];
		if ($count > 0) {
			$report['properties of unknown purpose'] = sprintf('%d item%s: properties this library does not know, or markup that is no property', $count, $count === 1 ? '' : 's');
		}
		if ($overfull !== []) {
			$report['properties holding more than they are defined to'] = sprintf('%d of the properties that describe the picture: text, fields or markup their definition has no place for', count($overfull));
		}
		return $report;
	}

	/**
	 * Says what a property is to a scrub.  Every property is one of three things: one
	 * that describes the picture, which is kept; one that identifies someone or
	 * something, which its category removes; or one of no purpose this class knows,
	 * which is reported and removed when that is asked for.  A list of what to remove
	 * alone leaves whatever it does not name in the packet, and says nothing of it.
	 * @param ?string $namespace The property's namespace URI.
	 * @param string $name Its local name.
	 * @return int 0 for a property that is kept, else the {@see TPrivacyCategory} flag.
	 */
	protected static function propertyCategory(?string $namespace, string $name): int
	{
		if (self::$_propertyCategories === null) {
			self::$_propertyCategories = [];
			foreach (self::PrivacyProperties as $flag => $properties) {
				foreach ($properties as [$uri, $local]) {
					self::$_propertyCategories["$uri $local"] = $flag;
				}
			}
			self::$_pictureProperties = [];
			foreach (self::PictureProperties as $uri => $names) {
				foreach ($names as $local) {
					self::$_pictureProperties["$uri $local"] = true;
				}
			}
		}
		if ($namespace === self::NS_EXIF && ($name === 'GPSTimeStamp' || $name === 'GPSDateStamp')) {
			// When the position was fixed is a time as much as it is part of the position:
			// asked to remove either, a scrub removes it.
			return TPrivacyCategory::Location | TPrivacyCategory::Timestamp;
		}
		$category = self::$_propertyCategories["$namespace $name"] ?? null;
		if ($category !== null) {
			return $category;
		}
		if ($namespace === self::NS_EXIF && str_starts_with($name, 'GPS')) {
			return TPrivacyCategory::Location;   // every field of the GPS directory
		}
		if ($namespace === self::NS_MM) {
			return TPrivacyCategory::SerialNumber;   // the identifiers and the history of a document
		}
		return isset(self::$_pictureProperties["$namespace $name"]) ? 0 : TPrivacyCategory::UnknownBlock;   // an attribute may be in no namespace
	}

	/**
	 * Tells whether text is what a property that is kept may hold: a setting or a
	 * measurement ({@see SettingPattern}), or one of the words its definition lists
	 * ({@see PictureWords}).  A property is kept for describing the picture, and one that
	 * holds a sentence instead describes something else: kept by its name alone, an
	 * orientation or a format was a place for any text to outlast a scrub.
	 * @param string $key The namespace of the property or field, a space and its name.
	 * @param string $text Its text.
	 * @return bool Whether the text is within the definition.
	 */
	protected static function isSettingText(string $key, string $text): bool
	{
		$text = trim($text, " \t\r\n");
		return (strlen($text) <= self::MaxSettingLength && preg_match(self::SettingPattern, $text) === 1)
			|| in_array($text, self::PictureWords[$key] ?? [], true);
	}

	/**
	 * Goes through a property that is kept and tells whether it holds only what its
	 * definition has a place for: the RDF elements a value is built of, fields that are
	 * themselves kept, and text that {@see isSettingText() is a setting}.  A field that is
	 * a property a category removes is noted for that category, and a comment or a
	 * processing instruction as markup of no known purpose, as they always were.
	 * Anything else -- a field of another vocabulary, an `rdf:resource` or an `xml:lang`,
	 * text beside the fields of a structure -- is not this property's, and the property
	 * is then no longer one this class knows.
	 * @param \DOMElement $property The property element.
	 * @param array<int, array{0: \DOMNode, 1: int, 2: ?string, 3?: true}> $found What
	 *   {@see classifyNodes()} has found, to which the fields a category removes are added.
	 * @return bool Whether the property holds to its definition.
	 */
	protected static function classifyHeld(\DOMElement $property, array &$found): bool
	{
		$sound = true;
		$pending = [[$property, $property]];
		while ($pending !== []) {
			[$node, $field] = array_pop($pending);
			foreach ($node->attributes as $attribute) {
				if ($attribute->namespaceURI === self::NS_RDF) {
					$sound = $sound && $attribute->localName === 'parseType' && $attribute->value === 'Resource';
					continue;
				}
				$held = self::propertyCategory($attribute->namespaceURI, $attribute->localName);
				if ($held === 0) {
					$sound = $sound && self::isSettingText($attribute->namespaceURI . ' ' . $attribute->localName, $attribute->value);
				} elseif ($held === TPrivacyCategory::UnknownBlock) {
					$sound = false;
				} else {
					$found[] = [$attribute, $held, null];
				}
			}
			$elements = 0;
			$text = '';
			foreach ($node->childNodes as $child) {
				if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
					$found[] = [$child, TPrivacyCategory::UnknownBlock, null];
				} elseif (!$child instanceof \DOMElement) {
					$text .= $child->nodeValue;
				} elseif ($child->namespaceURI === self::NS_RDF) {
					$elements++;
					$sound = $sound && in_array($child->localName, ['Alt', 'Bag', 'Seq', 'li', 'Description', 'value'], true);
					$pending[] = [$child, $field];
				} else {
					$elements++;
					$held = self::propertyCategory($child->namespaceURI, $child->localName);
					if ($held === 0) {
						$pending[] = [$child, $child];
					} elseif ($held === TPrivacyCategory::UnknownBlock) {
						$sound = false;
					} else {
						$found[] = [$child, $held, null];
					}
				}
			}
			$sound = $sound && ($elements > 0 ? trim($text) === '' : self::isSettingText($field->namespaceURI . ' ' . $field->localName, $text));
		}
		return $sound;
	}

	/**
	 * Counts the markup that says nothing of the picture and is no node a scrub could
	 * take out: an element wrapped around `rdf:RDF` other than the one `x:xmpmeta`, a
	 * namespace declared and used by nothing, and a namespace this class knows under a
	 * prefix other than its own.  Each is text of the writer's choosing -- the name of the
	 * element, the address, the prefix -- in a place no property accounts for.  A
	 * namespace this class does not know is the business of whatever uses it, and is
	 * counted here only once nothing does.
	 * @return int The number of such elements and declarations.
	 */
	protected function findLooseMarkup(): int
	{
		$loose = 0;
		$wrappers = 0;
		for ($outer = $this->getRdf()->parentNode; $outer instanceof \DOMElement; $outer = $outer->parentNode) {
			if ($outer->namespaceURI !== self::NS_X || $outer->localName !== 'xmpmeta' || ++$wrappers > 1) {
				$loose++;
			}
		}
		$xpath = new \DOMXPath($this->_dom);
		$declared = [];
		$used = [];
		foreach ($xpath->query('//*') as $element) {
			foreach ([$element, ...iterator_to_array($element->attributes, false)] as $node) {
				if ($node->namespaceURI !== null) {
					$used[$node->prefix . ' ' . $node->namespaceURI] = true;
				}
			}
			// What the element declares and what its own name and attributes use, read
			// from a copy that stands alone, as readDeclarations() reads them.
			foreach ($xpath->query('namespace::*', $element->cloneNode(false)) as $declaration) {
				$declared[($declaration->localName === 'xmlns' ? '' : $declaration->localName) . ' ' . $declaration->nodeValue] = true;
			}
		}
		$known = [self::NS_RDF => 'rdf', self::NS_X => 'x', self::NS_XML => 'xml'] + $this->_prefixes + self::Prefixes;
		foreach (array_keys($declared) as $pair) {
			[$prefix, $namespace] = explode(' ', $pair, 2);
			$loose += (int) (isset($known[$namespace]) ? $known[$namespace] !== $prefix : !isset($used[$pair]));
		}
		return $loose;
	}

	/**
	 * Writes the packet afresh from what it holds, leaving out the {@see findLooseMarkup()
	 * markup that says nothing}: one `x:xmpmeta` around one `rdf:RDF`, each namespace in
	 * use declared once on that, under its own prefix where this class knows it and a
	 * numbered one that is no other namespace's where it does not, and every element, attribute and piece of text
	 * under `rdf:RDF` made again in its place.  The toolkit named on the wrapper stays
	 * where a scrub has left it.  Nothing a declaration can be removed with reaches one
	 * that is merely unused, so the packet is made without it instead.
	 */
	protected function rebuild(): void
	{
		$rdf = $this->getRdf();
		$toolkit = '';
		for ($outer = $rdf->parentNode; $outer instanceof \DOMElement && $toolkit === ''; $outer = $outer->parentNode) {
			$toolkit = $outer->getAttributeNS(self::NS_X, 'xmptk');
		}
		$prefixes = [self::NS_RDF => 'rdf', self::NS_X => 'x', self::NS_XML => 'xml'];
		$unknown = [];
		foreach ((new \DOMXPath($this->_dom))->query('.//*', $rdf) as $element) {
			foreach ([$element, ...iterator_to_array($element->attributes, false)] as $node) {
				$namespace = (string) $node->namespaceURI;
				$prefix = $this->_prefixes[$namespace] ?? self::Prefixes[$namespace] ?? null;
				if ($prefix !== null) {
					$prefixes += [$namespace => $prefix];
				} elseif ($namespace !== '') {
					$unknown[$namespace] = true;
				}
			}
		}
		$number = 0;
		foreach (array_keys(array_diff_key($unknown, $prefixes)) as $namespace) {
			do {
				$prefix = 'ns' . ++$number;
			} while (in_array($prefix, $prefixes + $this->_prefixes, true));
			$prefixes[$namespace] = $prefix;
		}
		$meta = $this->_dom->createElementNS(self::NS_X, 'x:xmpmeta');
		$old = $this->_dom->documentElement;   // held until it has been read: let go, what it holds is freed
		$this->_dom->replaceChild($meta, $old);
		if ($toolkit !== '') {
			$meta->setAttributeNS(self::NS_X, 'x:xmptk', $toolkit);
		}
		$fresh = $this->_dom->createElementNS(self::NS_RDF, 'rdf:RDF');
		$meta->appendChild($fresh);
		foreach (array_slice($prefixes, 3, null, true) as $namespace => $prefix) {
			$fresh->setAttributeNS(self::NS_XMLNS, 'xmlns:' . $prefix, $namespace);
		}
		$this->copyChildren($rdf, $fresh, $prefixes);
	}

	/**
	 * Makes the children of one element again under another, each element and attribute
	 * under the prefix given for its namespace.  An element is added to the packet before
	 * anything is put in it, which is what lets it use the declarations already there.
	 * @param \DOMElement $from The element whose children are read.
	 * @param \DOMElement $to The element they are made under.
	 * @param array<string, string> $prefixes The prefix of each namespace in use.
	 */
	protected function copyChildren(\DOMElement $from, \DOMElement $to, array $prefixes): void
	{
		foreach ($from->childNodes as $child) {
			if (!$child instanceof \DOMElement) {
				$to->appendChild($child->cloneNode(true));
				continue;
			}
			$namespace = $child->namespaceURI;
			$copy = $namespace === null
				? $this->_dom->createElement($child->localName)
				: $this->_dom->createElementNS($namespace, $prefixes[$namespace] . ':' . $child->localName);
			$to->appendChild($copy);
			foreach ($child->attributes as $attribute) {
				$namespace = $attribute->namespaceURI;
				if ($namespace === null) {
					$copy->setAttribute($attribute->localName, $attribute->value);
				} else {
					$copy->setAttributeNS($namespace, $prefixes[$namespace] . ':' . $attribute->localName, $attribute->value);
				}
			}
			$this->copyChildren($child, $copy, $prefixes);
		}
	}

	/**
	 * Finds everything in the packet that a scrub removes, with the category that
	 * removes it.  A packet is the element that wraps it, `rdf:RDF`, the
	 * `rdf:Description` elements under that and their properties; whatever else it holds
	 * is markup of no known purpose -- a comment, a processing instruction, text between
	 * the elements, an element or an attribute where none belongs -- and is found here
	 * with the properties.  A property that is kept is gone through for properties that
	 * are not, held in it as fields of a structure, and is itself of unknown purpose
	 * when it holds what its definition has no place for ({@see classifyHeld()}).  The
	 * two processing instructions that wrap a packet are its own, at the top of the
	 * document and saying what {@see WrapperPattern} allows; one that says more, or
	 * stands anywhere else, is not.
	 * @return array<int, array{0: \DOMNode, 1: int, 2: ?string, 3?: true}> For each: the
	 *   node; the {@see TPrivacyCategory} flag; for a property of an `rdf:Description`, its
	 *   namespace, a space and its name, which one property stated twice shares; and
	 *   true for a property that is known and holds more than it is defined to.
	 */
	protected function classifyNodes(): array
	{
		$found = [];
		$unknown = TPrivacyCategory::UnknownBlock;
		$stray = static fn (\DOMNode $node): bool => $node instanceof \DOMComment
			|| ($node instanceof \DOMProcessingInstruction
				&& !($node->parentNode instanceof \DOMDocument && $node->target === 'xpacket' && preg_match(self::WrapperPattern, $node->data) === 1))
			|| ($node instanceof \DOMCharacterData && trim($node->data) !== '');
		$rdf = $this->getRdf();
		// Around rdf:RDF: the document itself, and each element that wraps it.
		for ($inner = $rdf, $outer = $rdf->parentNode; $outer !== null; $inner = $outer, $outer = $outer->parentNode) {
			foreach ($outer->attributes ?? [] as $attribute) {
				$found[] = [$attribute, $attribute->namespaceURI === self::NS_X && $attribute->localName === 'xmptk' ? self::propertyCategory(self::NS_X, 'xmptk') : $unknown, null];
			}
			foreach ($outer->childNodes as $child) {
				if ($child !== $inner && ($child instanceof \DOMElement || $stray($child))) {
					$found[] = [$child, $unknown, null];
				}
			}
		}
		foreach ($rdf->attributes as $attribute) {
			$found[] = [$attribute, $unknown, null];
		}
		foreach ($rdf->childNodes as $description) {
			if (!$description instanceof \DOMElement || $description->namespaceURI !== self::NS_RDF || $description->localName !== 'Description') {
				if ($description instanceof \DOMElement || $stray($description)) {
					$found[] = [$description, $unknown, null];   // a typed node is no rdf:Description
				}
				continue;
			}
			foreach ($description->attributes as $attribute) {
				if ($attribute->namespaceURI === self::NS_RDF) {
					if ($attribute->localName !== 'about') {
						$found[] = [$attribute, $unknown, null];
					} elseif ($attribute->value !== '') {
						$found[] = [$attribute, TPrivacyCategory::SerialNumber, null];   // the name of the resource: an identifier
					}
					continue;
				}
				$key = $attribute->namespaceURI . ' ' . $attribute->localName;
				$category = self::propertyCategory($attribute->namespaceURI, $attribute->localName);
				if ($category !== 0) {
					$found[] = [$attribute, $category, $key];
				} elseif (!self::isSettingText($key, $attribute->value)) {
					$found[] = [$attribute, $unknown, $key, true];
				}
			}
			foreach ($description->childNodes as $property) {
				if (!$property instanceof \DOMElement) {
					if ($stray($property)) {
						$found[] = [$property, $unknown, null];
					}
					continue;
				}
				$category = self::propertyCategory($property->namespaceURI, $property->localName);
				if ($category !== 0) {
					$found[] = [$property, $category, $property->namespaceURI . ' ' . $property->localName];
					continue;
				}
				// Kept: what it holds is its own, but for a field that is a property a
				// category removes, and a comment; and kept only while that is all it holds.
				if (!self::classifyHeld($property, $found)) {
					$found[] = [$property, $unknown, $property->namespaceURI . ' ' . $property->localName, true];
				}
			}
		}
		return $found;
	}

	/**
	 * Removes identifying information from the packet by category: the XMP homes of the
	 * same facts the EXIF and IPTC scrubs remove — location, authorship and rights,
	 * descriptive text, camera and lens identity, serial and document identifiers,
	 * timestamps, software, and embedded thumbnails.  Every namespaced instance of a
	 * listed property is removed (element or attribute form, in any `rdf:Description`).
	 * Properties that describe the picture — exposure, colour, dimensions, rendering
	 * settings — are left, so the packet remains a useful description of the image.
	 * Whatever is neither ({@see propertyCategory()}), and markup that is no property at
	 * all, goes under {@see TPrivacyCategory::UnknownBlock}, which the default includes; so
	 * does a property that is kept by its name and holds what its definition has no place
	 * for.  Under that flag the packet is also {@see rebuild() written afresh} where it has
	 * {@see findLooseMarkup() markup that says nothing}, and its padding gives up what
	 * that made it longer by, so that it still fits where it lay.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of properties and pieces of markup removed; a property
	 *   stated in more than one `rdf:Description` is one.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$removed = [];
		foreach ($this->classifyNodes() as $index => [$node, $category, $property]) {
			if (($category & $types) === 0) {
				continue;
			}
			$removed[$property ?? $index] = true;
			if (!$node instanceof \DOMAttr) {
				$node->parentNode->removeChild($node);
			} elseif ($node->namespaceURI === self::NS_RDF && $node->localName === 'about') {
				$node->value = '';   // rdf:about stays, and names nothing
			} else {
				$node->ownerElement->removeAttributeNode($node);
			}
		}
		// After the nodes have gone: a namespace is loose once nothing is left that uses it.
		$loose = ($types & TPrivacyCategory::UnknownBlock) === 0 ? 0 : $this->findLooseMarkup();
		if ($loose > 0) {
			$length = strlen($this->toXml());
			$this->rebuild();
			$this->_packetPadding = max(0, $this->_packetPadding - max(0, strlen($this->toXml()) - $length));
		}
		return count($removed) + $loose;
	}

	/**
	 * Writes (or removes, when null) a property.  A string becomes a simple element; a
	 * list array becomes an rdf collection of `$arrayType` whose items may themselves
	 * be structures or arrays; a string-keyed array becomes an
	 * `rdf:parseType="Resource"` structure, nested to any depth.
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * When {@see TXMPSchemas} names the property, its schema-defined form wins unless
	 * the caller passes an explicit `$arrayType`: `dc:subject` becomes a Bag,
	 * `dc:creator` a Seq, and a language-alternative property such as `dc:title`
	 * becomes an `rdf:Alt` of `xml:lang` items even when given a bare string.
	 * @param null|array|bool|float|int|string $value The value, or null to remove.
	 * @param ?string $arrayType The collection form for list arrays: 'Bag', 'Seq', or
	 *   'Alt'; null takes the schema's form, falling back to 'Bag'.
	 */
	public function setProperty(string $namespace, string $name, null|string|int|float|bool|array $value, ?string $arrayType = null): void
	{
		self::assertNamespace($namespace);
		self::assertName($name);
		if ($value !== null && ($arrayType !== null || !TXMPSchemas::isLangAlt($namespace, $name))) {
			self::assertValue($value);   // before anything is removed: a refusal leaves the packet as it was
		}
		if ($value !== null && $arrayType === null && TXMPSchemas::isLangAlt($namespace, $name)) {
			$this->setLangAlt($namespace, $name, $this->langMap(is_array($value) ? $value : (string) $value));
			return;
		}
		$arrayType ??= TXMPSchemas::arrayFormOf($namespace, $name) ?? 'Bag';
		$this->removeProperty($namespace, $name);
		if ($value === null) {
			return;
		}
		$prefix = $this->prefixFor($namespace);
		$description = $this->descriptionFor($namespace, $prefix);
		$property = $this->_dom->createElementNS($namespace, "$prefix:$name");
		$description->appendChild($property);
		$this->writeValue($property, $namespace, $prefix, $value, $arrayType);
	}

	/**
	 * Writes a value into a property (or item) element, recursively.
	 * @param \DOMElement $element The target element.
	 * @param string $namespace The namespace of the value's fields.
	 * @param string $prefix The prefix of that namespace.
	 * @param mixed $value The value.
	 * @param string $arrayType The collection form for a list value.
	 */
	protected function writeValue(\DOMElement $element, string $namespace, string $prefix, mixed $value, string $arrayType = 'Seq'): void
	{
		if (is_bool($value)) {
			$value = $value ? 'True' : 'False';
		}
		if (!is_array($value)) {
			$element->appendChild($this->_dom->createTextNode((string) $value));
			return;
		}
		if ($value !== [] && !array_is_list($value)) {
			$element->setAttributeNS(self::NS_RDF, 'rdf:parseType', 'Resource');
			foreach ($value as $fieldName => $fieldValue) {
				[$fieldNamespace, $fieldPrefix, $localName] = $this->resolveFieldName((string) $fieldName, $namespace, $prefix);
				$field = $this->_dom->createElementNS($fieldNamespace, "$fieldPrefix:$localName");
				$element->appendChild($field);
				$this->writeValue($field, $fieldNamespace, $fieldPrefix, $fieldValue);
			}
			return;
		}
		$form = in_array($arrayType, ['Alt', 'Bag', 'Seq'], true) ? $arrayType : 'Bag';
		$collection = $this->_dom->createElementNS(self::NS_RDF, 'rdf:' . $form);
		$element->appendChild($collection);
		foreach ($value as $index => $item) {   // a list by now: a structure was written above
			$li = $this->_dom->createElementNS(self::NS_RDF, 'rdf:li');
			if ($form === 'Alt' && $index === 0 && !is_array($item)) {
				$li->setAttributeNS(self::NS_XML, 'xml:lang', self::DefaultLanguage);
			}
			$collection->appendChild($li);
			$this->writeValue($li, $namespace, $prefix, $item);
		}
	}

	/**
	 * Resolves a structure field name, which may carry its own `prefix:` (as the
	 * `stEvt:`/`stRef:` structures do).
	 * @param string $fieldName The field name, with or without a prefix.
	 * @param string $namespace The enclosing namespace.
	 * @param string $prefix The enclosing prefix.
	 * @return array{0: string, 1: string, 2: string} The [namespace, prefix, localName] triple.
	 */
	protected function resolveFieldName(string $fieldName, string $namespace, string $prefix): array
	{
		if (str_contains($fieldName, ':')) {
			[$fieldPrefix, $localName] = explode(':', $fieldName, 2);
			$fieldNamespace = $this->namespaceFor($fieldPrefix);
			if ($fieldNamespace !== null) {
				return [$fieldNamespace, $fieldPrefix, $localName];
			}
			return [$namespace, $prefix, $localName];
		}
		return [$namespace, $prefix, $fieldName];
	}

	/**
	 * Returns (creating on demand) an rdf:Description declaring a namespace.
	 * @param string $namespace The namespace URI.
	 * @param string $prefix The prefix to declare it under when creating.
	 * @return \DOMElement The description element.
	 */
	protected function descriptionFor(string $namespace, string $prefix): \DOMElement
	{
		$descriptions = $this->getDescriptions();
		[$inherited, $own] = $this->readDeclarations($descriptions);
		// In scope where the description declares it, or inherits it under a prefix it
		// has not declared again for something else.
		$inheritedUnder = array_flip(array_keys($inherited, $namespace, true));
		foreach ($descriptions as $index => $description) {
			if (in_array($namespace, $own[$index], true) || array_diff_key($inheritedUnder, $own[$index]) !== []) {
				return $description;
			}
		}
		return $this->addDescription($namespace, $prefix);
	}

	/**
	 * Adds an rdf:Description that declares a namespace.
	 * @param string $namespace The namespace URI.
	 * @param string $prefix The prefix to declare it under.
	 * @return \DOMElement The new description.
	 */
	protected function addDescription(string $namespace, string $prefix): \DOMElement
	{
		$rdf = $this->getRdf();
		$description = $this->_dom->createElementNS(self::NS_RDF, 'rdf:Description');
		$description->setAttributeNS(self::NS_RDF, 'rdf:about', '');
		$description->setAttributeNS('http://www.w3.org/2000/xmlns/', "xmlns:$prefix", $namespace);
		$rdf->appendChild($description);
		return $description;
	}

	/**
	 * Returns the document title (dc:title), in the default language.
	 * @param string $language The language to select. Default 'x-default'.
	 * @return ?string The title, or null.
	 */
	public function getTitle(string $language = self::DefaultLanguage): ?string
	{
		return $this->getLangAltValue(self::NS_DC, 'title', $language);
	}

	/**
	 * Sets (or removes, when null) the document title (dc:title, a language alternative).
	 * @param null|array|string $value The title text, a language map, or null.
	 */
	public function setTitle(null|string|array $value): void
	{
		$this->setLangAlt(self::NS_DC, 'title', $this->langMap($value));
	}

	/**
	 * Returns the description/caption (dc:description), in the default language.
	 * @param string $language The language to select. Default 'x-default'.
	 * @return ?string The description, or null.
	 */
	public function getDescription(string $language = self::DefaultLanguage): ?string
	{
		return $this->getLangAltValue(self::NS_DC, 'description', $language);
	}

	/**
	 * Sets (or removes, when null) the description/caption (dc:description, a language
	 * alternative).
	 * @param null|array|string $value The description text, a language map, or null.
	 */
	public function setDescription(null|string|array $value): void
	{
		$this->setLangAlt(self::NS_DC, 'description', $this->langMap($value));
	}

	/**
	 * Returns the creators (dc:creator).
	 * @return string[] The creators, in order.
	 */
	public function getCreators(): array
	{
		$value = $this->getProperty(self::NS_DC, 'creator');
		return is_array($value) ? array_values(array_filter($value, 'is_string')) : ($value === null ? [] : [$value]);
	}

	/**
	 * Sets (or removes, when empty) the creators (dc:creator, a Seq).
	 * @param string[] $value The creators.
	 */
	public function setCreators(array $value): void
	{
		$this->setProperty(self::NS_DC, 'creator', $value === [] ? null : $value, 'Seq');
	}

	/**
	 * Returns the keywords (dc:subject).
	 * @return string[] The keywords.
	 */
	public function getKeywords(): array
	{
		$value = $this->getProperty(self::NS_DC, 'subject');
		return is_array($value) ? array_values(array_filter($value, 'is_string')) : ($value === null ? [] : [$value]);
	}

	/**
	 * Sets (or removes, when empty) the keywords (dc:subject, a Bag).
	 * @param string[] $value The keywords.
	 */
	public function setKeywords(array $value): void
	{
		$this->setProperty(self::NS_DC, 'subject', $value === [] ? null : $value, 'Bag');
	}

	/**
	 * Returns the rights/copyright notice (dc:rights), in the default language.
	 * @param string $language The language to select. Default 'x-default'.
	 * @return ?string The rights text, or null.
	 */
	public function getRights(string $language = self::DefaultLanguage): ?string
	{
		return $this->getLangAltValue(self::NS_DC, 'rights', $language);
	}

	/**
	 * Sets (or removes, when null) the rights/copyright notice (dc:rights, a language
	 * alternative).
	 * @param null|array|string $value The rights text, a language map, or null.
	 */
	public function setRights(null|string|array $value): void
	{
		$this->setLangAlt(self::NS_DC, 'rights', $this->langMap($value));
	}

	/**
	 * Normalizes a language-alternative argument to a language map.
	 * @param null|array|string $value The text, a language map, or null.
	 * @return array<string, string> The language map (empty for null).
	 */
	protected function langMap(null|string|array $value): array
	{
		if ($value === null) {
			return [];
		}
		if (is_string($value)) {
			return [self::DefaultLanguage => $value];
		}
		// Text is what an alternative holds: a structure where one belongs is left out.
		$texts = array_map('strval', array_filter($value, 'is_scalar'));
		if (!array_is_list($value)) {
			return $texts;
		}
		return isset($texts[0]) ? [self::DefaultLanguage => $texts[0]] : [];
	}

	/**
	 * Serializes the packet body (the x:xmpmeta element, no xpacket wrapper).
	 * @return string The RDF/XML.
	 */
	public function toXml(): string
	{
		return (string) $this->_dom->saveXML($this->_dom->documentElement);
	}

	/**
	 * Serializes the full xpacket: the begin processing instruction (the UTF-8
	 * signature character and the writable-packet id), the packet body, whitespace
	 * padding, and the end instruction — `end="w"` for a writable packet, `end="r"`
	 * for a read-only one.
	 * @param bool $pad Whether to append the {@see getPacketPadding() padding}. Default true.
	 * @return string The packet text.
	 */
	public function toPacketText(bool $pad = true): string
	{
		$padding = '';
		if ($pad && $this->_packetPadding > 0) {
			// Lines of sixty-four, and what is left over as a shorter one: as many bytes as asked for.
			$padding = str_repeat(str_repeat(' ', 63) . "\n", intdiv($this->_packetPadding, 64))
				. ($this->_packetPadding % 64 > 0 ? str_repeat(' ', $this->_packetPadding % 64 - 1) . "\n" : '');
		}
		return "<?xpacket begin=\"\u{FEFF}\" id=\"" . self::XPACKET_ID . "\"?>\n"
			. $this->toXml() . "\n"
			. $padding
			. '<?xpacket end="' . ($this->_writable ? 'w' : 'r') . '"?>';
	}

	/**
	 * Serializes the full xpacket.
	 * @return string The packet text.
	 */
	public function toBinary(): string
	{
		return $this->toPacketText();
	}

	/**
	 * Returns the schema-defined form of a property ({@see TXMPSchemas}).
	 * @param string $namespace The property namespace URI.
	 * @param string $name The property local name.
	 * @return ?string The form constant, or null when no schema names the property.
	 */
	public function schemaFormOf(string $namespace, string $name): ?string
	{
		return TXMPSchemas::formOf($namespace, $name);
	}

	/**
	 * Checks every property against its schema's defined form.
	 * @return array<string, array{0: string, 1: string, 2: string}> For each property out of
	 *   line, by `prefix:name`: its namespace, its name, and the complaint.
	 */
	private function formProblems(): array
	{
		$problems = [];
		foreach ($this->getLabelledNodes() as $label => $node) {
			[$namespace, $name] = [$node->namespaceURI, $node->localName];
			$form = TXMPSchemas::formOf($namespace, $name);
			if ($form === null) {
				continue;
			}
			$value = $node instanceof \DOMAttr ? $node->value : $this->readNode($node);
			$actualArray = $node instanceof \DOMAttr ? null : $this->findCollection($node)?->localName;
			$expectedArray = TXMPSchemas::arrayFormOf($namespace, $name);

			if ($expectedArray !== null) {
				if ($actualArray === null) {
					$problems[$label] = [$namespace, $name, "expected an rdf:$expectedArray array"];
				} elseif ($actualArray !== $expectedArray) {
					$problems[$label] = [$namespace, $name, "expected an rdf:$expectedArray array, found rdf:$actualArray"];
				} elseif ($form === TXMPSchemas::LangAlt && $value === []) {
					$problems[$label] = [$namespace, $name, 'expected language alternatives'];
				}
				continue;
			}
			if ($form === TXMPSchemas::Struct && !(is_array($value) && !array_is_list($value))) {
				$problems[$label] = [$namespace, $name, 'expected a structure'];
			} elseif ($form === TXMPSchemas::Simple && is_array($value)) {
				$problems[$label] = [$namespace, $name, 'expected a simple value'];
			}
		}
		return $problems;
	}

	/**
	 * Reports the properties stored in a form other than their schema's, changing nothing.
	 * @param int $types The {@see TConformanceCategory} flags to report; a property's form is
	 *   {@see TConformanceCategory::Type}. Default {@see TConformanceCategory::All}.
	 * @return array<string, string> The `prefix:name` to complaint map, empty when the
	 *   packet agrees with the schemas it uses.
	 */
	public function validate(int $types = TConformanceCategory::All): array
	{
		return ($types & TConformanceCategory::Type) === 0 ? [] : array_map(fn (array $problem) => $problem[2], $this->formProblems());
	}

	/**
	 * Rewrites the properties {@see validate()} reports in the form their schema gives
	 * them: text where a collection belongs becomes that collection of one item, and a
	 * collection of the wrong kind becomes the right one.  A property that would have to be
	 * taken apart or guessed at -- a collection where one value belongs, text where a
	 * structure does -- is left as it is and stays reported.
	 * @param int $types The {@see TConformanceCategory} flags to correct. Default {@see TConformanceCategory::Safe}.
	 * @return int The number of properties rewritten.
	 */
	public function conform(int $types = TConformanceCategory::Safe): int
	{
		if (($types & TConformanceCategory::Type) === 0) {
			return 0;
		}
		$corrected = 0;
		foreach ($this->formProblems() as $label => [$namespace, $name]) {
			if (TXMPSchemas::arrayFormOf($namespace, $name) === null) {
				continue;
			}
			$value = $this->getProperty($namespace, $name);
			if (!is_array($value) && TXMPSchemas::formOf($namespace, $name) !== TXMPSchemas::LangAlt) {
				$value = [$value];   // text where a collection belongs is that collection of one item
			}
			$this->setProperty($namespace, $name, null);
			$this->setProperty($namespace, $name, $value);
			$corrected += (int) !isset($this->formProblems()[$label]);
		}
		return $corrected;
	}

	/**
	 * Merges another packet's properties into this one -- the operation that rejoins an
	 * extended XMP packet with its main one.  Each rdf:Description of the other packet
	 * is copied whole, with the namespaces it declares, and added beside this packet's
	 * own once the properties that are not wanted have been taken out of the copy: a
	 * packet may hold as many descriptions as it likes, and they read as one.  Both
	 * packets are walked once.  Moved one at a time, each property was looked up in what
	 * this packet held and laid into a description of it, and the library under this
	 * class does both at the cost of everything already there: a file states how many
	 * properties there are, and thirty thousand took seconds.
	 * @param TXMP $other The packet to merge in.
	 * @param bool $overwrite Whether to replace properties this packet already has.
	 *   Default true.
	 */
	public function merge(TXMP $other, bool $overwrite = true): void
	{
		$held = $this->getPropertyNodes();
		$rdf = $this->getRdf();
		$taken = [];
		foreach ($other->getDescriptions() as $description) {
			/** @var \DOMElement $copy */
			$copy = $this->_dom->importNode($description, true);
			$properties = 0;
			foreach (self::propertyNodesOf($copy) as $key => $nodes) {
				// The first of a property is the one that is read, here as in a packet.
				$wanted = !isset($taken[$key]) && ($overwrite || !isset($held[$key]));
				foreach ($wanted ? array_merge($held[$key] ?? [], array_slice($nodes, 1)) : $nodes as $node) {
					if ($node instanceof \DOMAttr) {
						$node->ownerElement->removeAttributeNode($node);
					} else {
						$node->parentNode->removeChild($node);
					}
				}
				$taken[$key] = true;
				$properties += (int) $wanted;
			}
			if ($properties > 0) {
				$rdf->appendChild($copy);
			}
		}
	}
}
