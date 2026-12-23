<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPrivacyCategory;

class TXMPTest extends PHPUnit\Framework\TestCase
{
	private const SAMPLE = <<<XML
		<x:xmpmeta xmlns:x="adobe:ns:meta/">
		 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
		  <rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">
		   <dc:title><rdf:Alt><rdf:li xml:lang="x-default">Sunset</rdf:li></rdf:Alt></dc:title>
		   <dc:creator><rdf:Seq><rdf:li>A. Photographer</rdf:li><rdf:li>B. Editor</rdf:li></rdf:Seq></dc:creator>
		   <dc:subject><rdf:Bag><rdf:li>sky</rdf:li><rdf:li>sea</rdf:li></rdf:Bag></dc:subject>
		  </rdf:Description>
		  <rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="Oslo">
		   <photoshop:Headline>Evening light</photoshop:Headline>
		  </rdf:Description>
		 </rdf:RDF>
		</x:xmpmeta>
		XML;

	public function testParseAndRead()
	{
		$xmp = TXMP::parse(self::SAMPLE);
		self::assertNotFalse($xmp);
		self::assertSame('Sunset', $xmp->getTitle());
		self::assertSame(['A. Photographer', 'B. Editor'], $xmp->getCreators());
		self::assertSame(['sky', 'sea'], $xmp->getKeywords());
		self::assertSame('Oslo', $xmp->getProperty(TXMP::NS_PHOTOSHOP, 'City'));       // attribute form
		self::assertSame('Evening light', $xmp->getProperty(TXMP::NS_PHOTOSHOP, 'Headline'));
		self::assertNull($xmp->getProperty(TXMP::NS_PHOTOSHOP, 'Credit'));
		self::assertTrue($xmp->containsProperty(TXMP::NS_DC, 'title'));
		self::assertFalse($xmp->containsProperty(TXMP::NS_DC, 'rights'));
		self::assertArrayHasKey('dc', $xmp->getNamespaces());
	}

	public function testParseRejectsBadXml()
	{
		self::assertFalse(TXMP::parse('not xml <'));
		self::assertFalse(TXMP::parse('<root>no rdf here</root>'));
	}

	public function testWriteAndRoundTrip()
	{
		$xmp = TXMP::blank();
		$xmp->setTitle('New Title');
		$xmp->setDescription('A caption');
		$xmp->setCreators(['One', 'Two']);
		$xmp->setKeywords(['a', 'b', 'c']);
		$xmp->setRights('© Somebody');
		$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'City', 'Bergen');
		$xmp->setProperty(TXMP::NS_XMP, 'CreatorTool', 'prado-image');

		$packet = $xmp->toPacketText();
		self::assertStringContainsString(TXMP::XPACKET_ID, $packet);
		self::assertStringContainsString('<?xpacket end="w"?>', $packet);

		$reparsed = TXMP::parse($packet);
		self::assertNotFalse($reparsed);
		self::assertSame('New Title', $reparsed->getTitle());
		self::assertSame('A caption', $reparsed->getDescription());
		self::assertSame(['One', 'Two'], $reparsed->getCreators());
		self::assertSame(['a', 'b', 'c'], $reparsed->getKeywords());
		self::assertSame('© Somebody', $reparsed->getRights());
		self::assertSame('Bergen', $reparsed->getProperty(TXMP::NS_PHOTOSHOP, 'City'));
		self::assertSame('prado-image', $reparsed->getProperty(TXMP::NS_XMP, 'CreatorTool'));
	}

	public function testReplaceAndRemove()
	{
		$xmp = TXMP::parse(self::SAMPLE);
		$xmp->setTitle('Replaced');
		self::assertSame('Replaced', $xmp->getTitle());

		$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'City', 'Trondheim');   // replaces the attribute form
		self::assertSame('Trondheim', TXMP::parse($xmp->toXml())->getProperty(TXMP::NS_PHOTOSHOP, 'City'));

		$xmp->setTitle(null);
		self::assertNull($xmp->getTitle());
		$xmp->setKeywords([]);
		self::assertSame([], $xmp->getKeywords());
	}

	public function testStructuredProperty()
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_BJ, 'JobRef', ['name' => 'Job A', 'id' => '42']);
		$value = TXMP::parse($xmp->toXml())->getProperty(TXMP::NS_BJ, 'JobRef');
		self::assertSame(['name' => 'Job A', 'id' => '42'], $value);
	}

	public function testAltLanguageMarking()
	{
		$xmp = TXMP::blank();
		$xmp->setTitle('T');
		self::assertStringContainsString('xml:lang="x-default"', $xmp->toXml());
	}

	public function testJpegXmpObjectBridge()
	{
		$im = imagecreatetruecolor(8, 8);
		ob_start();
		imagejpeg($im);
		$jpeg = TJPEG::fromString(ob_get_clean());

		$xmp = TXMP::blank();
		$xmp->setTitle('Bridged');
		$jpeg->setXMP($xmp);

		$reparsed = TJPEG::fromString($jpeg->toBinary());
		self::assertNotNull($reparsed->getXMP());
		self::assertSame('Bridged', $reparsed->getXMP()->getTitle());
	}

	public function testAnEmptyPacketIsNotAPacket()
	{
		// A carrier can be present and hold nothing: a zero-length WebP `XMP ` chunk, a
		// PNG iTXt with the keyword and no text.  That is no packet, not an error.
		self::assertFalse(TXMP::parse(''));
		self::assertFalse(TXMP::parse('   '));
	}

	public function testTextAPacketCannotHoldIsRefusedBeforeAnythingIsWritten()
	{
		// Bytes that are not UTF-8 made the whole packet unreadable once it was saved, and
		// a NUL cut the text short; neither said so.
		$xmp = new TXMP();
		$xmp->setProperty(TXMP::NS_DC, 'source', 'kept');
		$xmp->setProperty(TXMP::NS_DC, 'title', 'a title');
		$before = $xmp->toPacketText();
		$refused = [
			'bytes that are not UTF-8' => fn () => $xmp->setProperty(TXMP::NS_DC, 'source', "bad \xFF\xFE bytes"),
			'a NUL' => fn () => $xmp->setProperty(TXMP::NS_DC, 'source', "nul\0inside"),
			'a control character' => fn () => $xmp->setProperty(TXMP::NS_DC, 'source', "bell\x07"),
			'an item of a list' => fn () => $xmp->setProperty(TXMP::NS_DC, 'subject', ['fine', "not\xC3"]),
			'an item added to a list' => fn () => $xmp->addArrayItem(TXMP::NS_DC, 'subject', "not\xC3"),
			'a field of a structure' => fn () => $xmp->setProperty(TXMP::NS_XMP, 'custom', ['field' => "nul\0"]),
			'a language alternative' => fn () => $xmp->setProperty(TXMP::NS_DC, 'title', "bad\xFF"),
			'a language alternative set directly' => fn () => $xmp->setLangAlt(TXMP::NS_DC, 'title', ['x-default' => "bad\xFF"]),
			'a language that is not text' => fn () => $xmp->setLangAlt(TXMP::NS_DC, 'title', ["bad\xFF" => 'fine']),
			'a language alternative given a form' => fn () => $xmp->setProperty(TXMP::NS_DC, 'title', ["bad\xFF"], 'Bag'),
			'a property name with a space' => fn () => $xmp->setProperty(TXMP::NS_DC, 'two words', 'x'),
			'an empty property name' => fn () => $xmp->setProperty(TXMP::NS_DC, '', 'x'),
			'a field name with a space' => fn () => $xmp->setProperty(TXMP::NS_XMP, 'custom', ['two words' => 'x']),
			'a field prefix that is no name' => fn () => $xmp->setProperty(TXMP::NS_XMP, 'custom', ['1x:field' => 'x']),
			'an empty namespace' => fn () => $xmp->setProperty('', 'name', 'x'),
			'a namespace with a space' => fn () => $xmp->setProperty('not a uri', 'name', 'x'),
			'a language alternative in no namespace' => fn () => $xmp->setLangAlt('', 'title', ['x-default' => 'x']),
			'a prefix that is no name' => fn () => $xmp->registerNamespace('http://example.com/ns/', '1 bad prefix'),
			'a prefix for no namespace' => fn () => $xmp->registerNamespace('', 'ex'),
		];
		foreach ($refused as $what => $write) {
			try {
				$write();
				self::fail("$what was written");
			} catch (TInvalidDataValueException $e) {
				self::assertSame($before, $xmp->toPacketText(), "$what left the packet as it was");
			}
		}

		// Everything a packet can hold still goes in: other scripts, a tab and line ends, numbers and no value.
		$xmp->setProperty(TXMP::NS_DC, 'source', "Zoë\t日本語\n𝄞");
		$xmp->setProperty(TXMP::NS_XMP, 'Rating', 5);
		$xmp->setProperty(TXMP::NS_XMP, 'custom', ['xmp:field' => 'x', 'other' => ['a', 'b']]);
		$xmp->setProperty(TXMP::NS_DC, 'source', null);
		$xmp->registerNamespace('http://example.com/ns/', 'ex');
		$xmp->setProperty('http://example.com/ns/', 'name', 'value');
		$round = TXMP::parse($xmp->toPacketText());
		self::assertNotFalse($round);
		self::assertSame('value', $round->getProperty('http://example.com/ns/', 'name'));
	}

	public function testMarkupAMergeLosesIsCountedAndAPropertyIsNot()
	{
		// What a packet loses when its properties are taken into another: markup that is
		// no property outside a description that holds one, and a namespace nothing uses.
		// A property is no such thing, known to this library or not, nor markup a
		// description carries with it, nor a namespace the library knows declared as
		// writers declare it, the one of XML among them.  What a scrub would remove under a
		// category of its own is lost as well, and was not counted: the name of a
		// description that holds no property, and the toolkit named on the wrapper -- but
		// for the toolkit the packet merged into names alike, which that packet still says.
		$open = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">';
		$close = '</rdf:RDF></x:xmpmeta>';
		$properties = '<rdf:Description rdf:about="" xmlns:GDepth="http://ns.google.com/photos/1.0/depthmap/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
			. '<GDepth:Format>RangeInverse</GDepth:Format><dc:title><rdf:Alt><rdf:li xml:lang="x-default">T</rdf:li></rdf:Alt></dc:title></rdf:Description>';
		$counted = [];
		foreach ([
			'properties' => $open . $properties . $close,
			'a comment' => $open . $properties . '<!--note-->' . $close,
			'a namespace nothing uses' => $open . str_replace('<rdf:Description ', '<rdf:Description xmlns:ex="http://example.com/ns/" ', $properties) . $close,
			'a known namespace nothing uses' => $open . str_replace('<rdf:Description ', '<rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" ', $properties) . $close,
			'a known namespace under another prefix' => $open . str_replace('<rdf:Description ', '<rdf:Description xmlns:ex="http://ns.adobe.com/exif/1.0/" ', $properties) . $close,
			'an element of no property' => $open . $properties . '<other>text</other>' . $close,
			'a comment in a description' => $open . str_replace('</rdf:Description>', '<!--note--></rdf:Description>', $properties) . $close,
			'a comment in a description of no property' => $open . $properties . '<rdf:Description rdf:about=""><!--note--></rdf:Description>' . $close,
			'an attribute of no property on a description' => $open . str_replace('<rdf:Description ', '<rdf:Description rdf:ID="note" ', $properties) . $close,
			'an attribute of no property on rdf:RDF' => str_replace('<rdf:RDF ', '<rdf:RDF rdf:ID="note" ', $open) . $properties . $close,
			'the name of a description of no property' => $open . $properties . '<rdf:Description rdf:about="uuid:SECRET"/>' . $close,
			'the toolkit on the wrapper' => str_replace('<x:xmpmeta ', '<x:xmpmeta x:xmptk="Tool 1.0" ', $open) . $properties . $close,
		] as $what => $text) {
			$xmp = TXMP::parse($text);
			self::assertNotFalse($xmp, $what);
			$counted[$what] = $xmp->countMarkupLostByMerge();
		}
		$tool = TXMP::parse(str_replace('<x:xmpmeta ', '<x:xmpmeta x:xmptk="Tool 1.0" ', $open) . $properties . $close);
		$into = static fn (string $toolkit): TXMP|false => TXMP::parse(str_replace('<x:xmpmeta ', '<x:xmpmeta x:xmptk="' . $toolkit . '" ', $open) . $close);
		self::assertNotFalse($tool);
		$counted['the toolkit the packet merged into names alike'] = $tool->countMarkupLostByMerge($into('Tool 1.0') ?: null);
		$counted['the toolkit the packet merged into names otherwise'] = $tool->countMarkupLostByMerge($into('Tool 2.0') ?: null);
		self::assertSame([
			'properties' => 0, 'a comment' => 1, 'a namespace nothing uses' => 1, 'a known namespace nothing uses' => 0, 'a known namespace under another prefix' => 1,
			'an element of no property' => 1, 'a comment in a description' => 0, 'a comment in a description of no property' => 1,
			'an attribute of no property on a description' => 0, 'an attribute of no property on rdf:RDF' => 1,
			'the name of a description of no property' => 1, 'the toolkit on the wrapper' => 1,
			'the toolkit the packet merged into names alike' => 0, 'the toolkit the packet merged into names otherwise' => 1,
		], $counted);
	}

	public function testANamespaceThatHoldsATabOrALineEndIsWrittenAsItIs()
	{
		// libxml writes a declaration as it holds it, and a tab or a line end in one reads
		// back as a space: the packet read, and the property was in another namespace.
		$wrap = static fn (string $declarations, string $rest): string => '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" ' . $declarations . $rest . '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$seen = [];
		foreach (['a tab' => "urn:a\tb", 'a line feed' => "urn:a\nb", 'a carriage return' => "urn:a\rb", 'each, and what is escaped' => "urn:<a\t\n\"\r'b>", 'none' => 'urn:a b'] as $what => $namespace) {
			$xmp = TXMP::parse($wrap('xmlns:q="' . str_replace(["\t", "\n", "\r"], ['&#9;', '&#10;', '&#13;'], htmlspecialchars($namespace)) . '"', '><q:x>one</q:x>'));
			self::assertNotFalse($xmp, $what);
			$text = $xmp->toPacketText();
			$seen[$what] = [TXMP::parse($xmp->toXml())->getProperty($namespace, 'x'), TXMP::parse($text)->getProperty($namespace, 'x'), $text === TXMP::parse($text)->toPacketText()];
		}
		self::assertSame(array_fill_keys(array_keys($seen), ['one', 'one', true]), $seen);
	}

	public function testAScrubCountsAsManyUnknownPartsAsTheReportNames()
	{
		// A property of no known purpose left the declaration of its namespace with nothing
		// that used it, and the scrub counted that as one more; stated in two descriptions,
		// the report counted it as two.
		$wrap = static fn (string $attributes, string $rest): string => '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" ' . $attributes . '>' . $rest . '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$packets = [
			'a property' => $wrap('xmlns:q="urn:q" q:x="SECRET"', ''),
			'one stated twice' => $wrap('xmlns:q="urn:q"', '<q:x>SECRET</q:x><q:x>SECRET</q:x>'),
			'two' => $wrap('xmlns:q="urn:q" q:x="SECRET"', '<q:y>SECRET</q:y>'),
			'one that holds others' => $wrap('xmlns:q="urn:q"', '<q:x rdf:parseType="Resource"><q:y>SECRET</q:y><q:z>SECRET</q:z></q:x>'),
			'a declaration nothing uses' => $wrap('xmlns:q="urn:SECRET"', ''),
			'both, and a comment' => $wrap('xmlns:q="urn:q" xmlns:r="urn:SECRET" q:x="SECRET"', '<!--SECRET-->'),
		];
		$seen = [];
		foreach ($packets as $what => $text) {
			$xmp = TXMP::parse($text);
			$reported = implode('; ', $xmp->getUnreadData(TPrivacyCategory::UnknownBlock));
			$removed = $xmp->clearPrivateData(TPrivacyCategory::UnknownBlock);
			$seen[$what] = [(int) $reported, $removed, $xmp->clearPrivateData(TPrivacyCategory::UnknownBlock), str_contains($xmp->toPacketText(), 'SECRET')];
		}
		self::assertSame([
			'a property' => [1, 1, 0, false],
			'one stated twice' => [1, 1, 0, false],
			'two' => [2, 2, 0, false],
			'one that holds others' => [1, 1, 0, false],
			'a declaration nothing uses' => [1, 1, 0, false],
			'both, and a comment' => [3, 3, 0, false],
		], $seen);
	}
}
