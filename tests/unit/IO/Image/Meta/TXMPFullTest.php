<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\Meta\TXMPSchemas;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TWebP;

/**
 * The full XMP value grammar: language alternatives, arrays of structures, nested
 * structures, qualifiers, paths, enumeration — plus the carriers (JPEG with extended
 * XMP, PNG iTXt, WebP XMP chunk).
 */
class TXMPFullTest extends PHPUnit\Framework\TestCase
{
	private const REAL_WORLD = <<<'XML'
		<x:xmpmeta xmlns:x="adobe:ns:meta/">
		 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
		  <rdf:Description rdf:about=""
		    xmlns:dc="http://purl.org/dc/elements/1.1/"
		    xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/"
		    xmlns:stEvt="http://ns.adobe.com/xap/1.0/sType/ResourceEvent#"
		    xmlns:stRef="http://ns.adobe.com/xap/1.0/sType/ResourceRef#"
		    xmlns:tiff="http://ns.adobe.com/tiff/1.0/">
		   <dc:title>
		    <rdf:Alt>
		     <rdf:li xml:lang="x-default">Sunset</rdf:li>
		     <rdf:li xml:lang="de">Sonnenuntergang</rdf:li>
		     <rdf:li xml:lang="fr-CA">Coucher</rdf:li>
		    </rdf:Alt>
		   </dc:title>
		   <xmpMM:History>
		    <rdf:Seq>
		     <rdf:li rdf:parseType="Resource">
		      <stEvt:action>created</stEvt:action>
		      <stEvt:when>2026-01-02T03:04:05+00:00</stEvt:when>
		     </rdf:li>
		     <rdf:li rdf:parseType="Resource">
		      <stEvt:action>edited</stEvt:action>
		      <stEvt:softwareAgent>prado-image</stEvt:softwareAgent>
		     </rdf:li>
		    </rdf:Seq>
		   </xmpMM:History>
		   <xmpMM:DerivedFrom rdf:parseType="Resource">
		    <stRef:instanceID>xmp.iid:1234</stRef:instanceID>
		    <stRef:documentID>xmp.did:5678</stRef:documentID>
		   </xmpMM:DerivedFrom>
		   <tiff:Make>PradoCam</tiff:Make>
		  </rdf:Description>
		 </rdf:RDF>
		</x:xmpmeta>
		XML;

	/** @var ?string The memory limit a test changed, to be put back. */
	private ?string $_memoryLimit = null;

	/** @var false|string The nesting Xdebug allowed before a test raised it, to be put back. */
	private false|string $_nesting = false;

	protected function tearDown(): void
	{
		TMisreadXMP::$mode = '';
		if ($this->_nesting !== false) {
			ini_set('xdebug.max_nesting_level', $this->_nesting);
			$this->_nesting = false;
		}
		if ($this->_memoryLimit !== null) {
			TImageFile::setMemoryBudget(null);
			TImageFile::setMaxParts(null);
			TImageFile::setMaxFileSize(null);
			ini_set('memory_limit', $this->_memoryLimit);
		}
	}

	/**
	 * Gives the library a memory budget of its own.  The ceilings follow the memory limit,
	 * so the test starts from none, whatever limit the suite itself was started with; and
	 * the parts are given a ceiling of their own, so that a budget of a few kilobytes is
	 * spent on bytes alone.
	 * @param int $budget
	 */
	private function pinBudget(int $budget): void
	{
		$this->_memoryLimit ??= (string) ini_set('memory_limit', '-1');
		TImageFile::setMemoryBudget($budget);
		TImageFile::setMaxParts(4096);
	}

	private function jpegBytes(int $w = 12, int $h = 9): string
	{
		$im = imagecreatetruecolor($w, $h);
		ob_start();
		imagejpeg($im);
		return ob_get_clean();
	}

	public function testLanguageAlternatives()
	{
		$xmp = TXMP::parse(self::REAL_WORLD);
		self::assertSame(
			['x-default' => 'Sunset', 'de' => 'Sonnenuntergang', 'fr-CA' => 'Coucher'],
			$xmp->getLangAlt(TXMP::NS_DC, 'title'),
		);
		self::assertSame('Sonnenuntergang', $xmp->getLangAltValue(TXMP::NS_DC, 'title', 'de'));
		self::assertSame('Coucher', $xmp->getLangAltValue(TXMP::NS_DC, 'title', 'fr-CA'));
		self::assertSame('Coucher', $xmp->getLangAltValue(TXMP::NS_DC, 'title', 'fr'));   // primary-language match
		self::assertSame('Sunset', $xmp->getLangAltValue(TXMP::NS_DC, 'title', 'ja'));    // x-default fallback
		self::assertSame('Sunset', $xmp->getTitle());
		self::assertSame('Sonnenuntergang', $xmp->getTitle('de'));
		self::assertNull($xmp->getLangAltValue(TXMP::NS_DC, 'rights'));
	}

	public function testWriteLanguageAlternatives()
	{
		$xmp = TXMP::blank();
		$xmp->setLangAlt(TXMP::NS_DC, 'description', ['de' => 'Beschreibung', 'x-default' => 'Caption']);
		$xml = $xmp->toXml();
		// x-default leads, as the specification requires.
		self::assertLessThan(strpos($xml, 'Beschreibung'), strpos($xml, 'Caption'));

		$reparsed = TXMP::parse($xml);
		self::assertSame(['x-default' => 'Caption', 'de' => 'Beschreibung'], $reparsed->getLangAlt(TXMP::NS_DC, 'description'));
		self::assertSame('Alt', $reparsed->getArrayType(TXMP::NS_DC, 'description'));

		// The convenience setters accept a language map too.
		$xmp->setTitle(['x-default' => 'T', 'es' => 'Título']);
		self::assertSame('Título', TXMP::parse($xmp->toXml())->getTitle('es'));
	}

	public function testArraysOfStructures()
	{
		$xmp = TXMP::parse(self::REAL_WORLD);
		$history = $xmp->getProperty(TXMP::NS_MM, 'History');
		self::assertIsArray($history);
		self::assertCount(2, $history);
		self::assertSame(['action' => 'created', 'when' => '2026-01-02T03:04:05+00:00'], $history[0]);
		self::assertSame(['action' => 'edited', 'softwareAgent' => 'prado-image'], $history[1]);
		self::assertSame('Seq', $xmp->getArrayType(TXMP::NS_MM, 'History'));
	}

	public function testStructuresAndPaths()
	{
		$xmp = TXMP::parse(self::REAL_WORLD);
		self::assertSame(
			['instanceID' => 'xmp.iid:1234', 'documentID' => 'xmp.did:5678'],
			$xmp->getProperty(TXMP::NS_MM, 'DerivedFrom'),
		);

		self::assertSame('created', $xmp->getByPath('xmpMM:History[1]/stEvt:action'));
		self::assertSame('edited', $xmp->getByPath('xmpMM:History[2]/stEvt:action'));
		self::assertSame('xmp.iid:1234', $xmp->getByPath('xmpMM:DerivedFrom/stRef:instanceID'));
		self::assertSame('PradoCam', $xmp->getByPath('tiff:Make'));
		self::assertSame('Sunset', $xmp->getByPath('dc:title[1]'));
		self::assertNull($xmp->getByPath('xmpMM:History[9]/stEvt:action'));
		self::assertNull($xmp->getByPath('nosuch:Property'));
	}

	public function testWriteNestedStructuresAndArraysOfStructures()
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_MM, 'History', [
			['stEvt:action' => 'created', 'stEvt:when' => '2026-07-28T10:00:00+00:00'],
			['stEvt:action' => 'converted', 'stEvt:parameters' => 'to WebP'],
		], 'Seq');

		$reparsed = TXMP::parse($xmp->toXml());
		$history = $reparsed->getProperty(TXMP::NS_MM, 'History');
		self::assertCount(2, $history);
		self::assertSame('created', $history[0]['action']);
		self::assertSame('to WebP', $history[1]['parameters']);
		self::assertSame('converted', $reparsed->getByPath('xmpMM:History[2]/stEvt:action'));
		// The field elements really are in the stEvt namespace.
		self::assertStringContainsString('stEvt:action', $xmp->toXml());

		// A structure nested inside a structure.
		$xmp->setProperty(TXMP::NS_MM, 'Pantry', ['name' => 'outer', 'inner' => ['a' => '1', 'b' => '2']]);
		$pantry = TXMP::parse($xmp->toXml())->getProperty(TXMP::NS_MM, 'Pantry');
		self::assertSame(['name' => 'outer', 'inner' => ['a' => '1', 'b' => '2']], $pantry);
	}

	public function testAttributeShorthandStructuresAndQualifiers()
	{
		$xml = <<<'XML'
			<x:xmpmeta xmlns:x="adobe:ns:meta/">
			 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
			  <rdf:Description rdf:about=""
			    xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/"
			    xmlns:stRef="http://ns.adobe.com/xap/1.0/sType/ResourceRef#"
			    xmlns:dc="http://purl.org/dc/elements/1.1/">
			   <xmpMM:DerivedFrom stRef:instanceID="iid:99" stRef:documentID="did:99"/>
			   <dc:format>
			    <rdf:Description>
			     <rdf:value>image/jpeg</rdf:value>
			     <dc:source>camera</dc:source>
			    </rdf:Description>
			   </dc:format>
			  </rdf:Description>
			 </rdf:RDF>
			</x:xmpmeta>
			XML;
		$xmp = TXMP::parse($xml);

		// Structure written as namespaced attributes (the shorthand form).
		self::assertSame(['instanceID' => 'iid:99', 'documentID' => 'did:99'], $xmp->getProperty(TXMP::NS_MM, 'DerivedFrom'));

		// A qualified value reads as its value, with the qualifiers beside it.
		self::assertSame('image/jpeg', $xmp->getProperty(TXMP::NS_DC, 'format'));
		self::assertSame(['source' => 'camera'], $xmp->getQualifiers(TXMP::NS_DC, 'format'));
		self::assertSame([], $xmp->getQualifiers(TXMP::NS_MM, 'DerivedFrom'));
	}

	public function testEnumerationAndArrayHelpers()
	{
		$xmp = TXMP::parse(self::REAL_WORLD);
		$properties = $xmp->getProperties();
		self::assertArrayHasKey('dc:title', $properties);
		self::assertArrayHasKey('xmpMM:History', $properties);
		self::assertArrayHasKey('tiff:Make', $properties);
		self::assertSame('PradoCam', $properties['tiff:Make']);
		self::assertCount(4, $xmp->getPropertyNames());

		$xmp->addArrayItem(TXMP::NS_DC, 'subject', 'sunset');
		$xmp->addArrayItem(TXMP::NS_DC, 'subject', 'norway');
		self::assertSame(['sunset', 'norway'], $xmp->getArrayItems(TXMP::NS_DC, 'subject'));
		self::assertSame('Bag', $xmp->getArrayType(TXMP::NS_DC, 'subject'));
		self::assertSame(['PradoCam'], $xmp->getArrayItems(TXMP::NS_TIFF, 'Make'));   // simple value as a list
		self::assertSame([], $xmp->getArrayItems(TXMP::NS_DC, 'nothing'));
		self::assertNull($xmp->getArrayType(TXMP::NS_TIFF, 'Make'));
	}

	public function testDatesBooleansAndRemoval()
	{
		$xmp = TXMP::blank();
		$when = new DateTimeImmutable('2026-07-28 12:34:56', new DateTimeZone('+02:00'));
		$xmp->setDateProperty(TXMP::NS_XMP, 'CreateDate', $when);
		self::assertSame('2026-07-28T12:34:56+02:00', $xmp->getProperty(TXMP::NS_XMP, 'CreateDate'));
		self::assertSame($when->getTimestamp(), $xmp->getDateProperty(TXMP::NS_XMP, 'CreateDate')->getTimestamp());

		$xmp->setProperty(TXMP::NS_RIGHTS, 'Marked', true);
		self::assertSame('True', $xmp->getProperty(TXMP::NS_RIGHTS, 'Marked'));

		self::assertTrue($xmp->removeProperty(TXMP::NS_RIGHTS, 'Marked'));
		self::assertFalse($xmp->removeProperty(TXMP::NS_RIGHTS, 'Marked'));
		$xmp->setDateProperty(TXMP::NS_XMP, 'CreateDate', null);
		self::assertNull($xmp->getDateProperty(TXMP::NS_XMP, 'CreateDate'));
	}

	public function testNamespaceRegistrationAndSerializationOptions()
	{
		$xmp = TXMP::blank();
		$xmp->registerNamespace('http://example.org/ns/1.0/', 'ex');
		$xmp->setProperty('http://example.org/ns/1.0/', 'Custom', 'value');
		self::assertStringContainsString('ex:Custom', $xmp->toXml());
		self::assertSame('http://example.org/ns/1.0/', $xmp->namespaceFor('ex'));
		self::assertSame('ex', $xmp->prefixFor('http://example.org/ns/1.0/'));
		self::assertSame('value', TXMP::parse($xmp->toXml())->getByPath('ex:Custom'));

		$xmp->setPacketPadding(0);
		self::assertSame(0, $xmp->getPacketPadding());
		self::assertStringNotContainsString('   ', $xmp->toPacketText());

		$xmp->setIsWritable(false);
		self::assertStringContainsString('<?xpacket end="r"?>', $xmp->toPacketText());
		self::assertFalse($xmp->getIsWritable());
	}

	public function testSchemaFormsAreAppliedAutomatically()
	{
		$xmp = TXMP::blank();
		// No $arrayType given: each property takes the form its schema defines.
		$xmp->setProperty(TXMP::NS_DC, 'subject', ['a', 'b']);          // Bag
		$xmp->setProperty(TXMP::NS_DC, 'creator', ['One', 'Two']);      // Seq
		$xmp->setProperty(TXMP::NS_DC, 'title', 'A Title');             // LangAlt from a string
		$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'City', 'Bergen');        // simple

		$reparsed = TXMP::parse($xmp->toXml());
		self::assertSame('Bag', $reparsed->getArrayType(TXMP::NS_DC, 'subject'));
		self::assertSame('Seq', $reparsed->getArrayType(TXMP::NS_DC, 'creator'));
		self::assertSame('Alt', $reparsed->getArrayType(TXMP::NS_DC, 'title'));
		self::assertSame(['x-default' => 'A Title'], $reparsed->getLangAlt(TXMP::NS_DC, 'title'));
		self::assertSame('Bergen', $reparsed->getProperty(TXMP::NS_PHOTOSHOP, 'City'));

		// An explicit form still wins, and unknown schemas are written as asked.
		$xmp->setProperty(TXMP::NS_DC, 'subject', ['x'], 'Seq');
		self::assertSame('Seq', TXMP::parse($xmp->toXml())->getArrayType(TXMP::NS_DC, 'subject'));

		self::assertSame(TXMPSchemas::LangAlt, $xmp->schemaFormOf(TXMP::NS_DC, 'rights'));
		self::assertSame(TXMPSchemas::Struct, $xmp->schemaFormOf(TXMP::NS_MM, 'DerivedFrom'));
		self::assertNull($xmp->schemaFormOf('http://example.org/', 'Whatever'));
		self::assertSame('Seq', TXMPSchemas::arrayFormOf(TXMP::NS_MM, 'History'));
		self::assertNotSame([], TXMPSchemas::schema(TXMP::NS_DC));
		self::assertSame([], TXMPSchemas::schema('http://example.org/'));
	}

	public function testAddArrayItemUsesSchemaForm()
	{
		$xmp = TXMP::blank();
		$xmp->addArrayItem(TXMP::NS_DC, 'creator', 'First');
		$xmp->addArrayItem(TXMP::NS_DC, 'creator', 'Second');
		self::assertSame('Seq', $xmp->getArrayType(TXMP::NS_DC, 'creator'));
		self::assertSame(['First', 'Second'], $xmp->getArrayItems(TXMP::NS_DC, 'creator'));
	}

	public function testValidateReportsSchemaMismatches()
	{
		$xmp = TXMP::blank();
		$xmp->setTitle('Fine');
		$xmp->setKeywords(['ok']);
		$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'City', 'Bergen');
		self::assertSame([], $xmp->validate());

		// Force the wrong forms past the schema-aware writer.
		$wrong = TXMP::blank();
		$wrong->setProperty(TXMP::NS_DC, 'subject', ['a'], 'Seq');            // Bag expected
		$wrong->setProperty(TXMP::NS_MM, 'DerivedFrom', 'not-a-structure');   // Struct expected
		$wrong->setProperty(TXMP::NS_PHOTOSHOP, 'City', ['a', 'b'], 'Bag');   // simple expected

		$problems = $wrong->validate();
		self::assertArrayHasKey('dc:subject', $problems);
		self::assertStringContainsString('rdf:Bag', $problems['dc:subject']);
		self::assertArrayHasKey('xmpMM:DerivedFrom', $problems);
		self::assertSame('expected a structure', $problems['xmpMM:DerivedFrom']);
		self::assertArrayHasKey('photoshop:City', $problems);
		self::assertSame('expected a simple value', $problems['photoshop:City']);
	}

	public function testMerge()
	{
		$main = TXMP::blank();
		$main->setTitle('Main title');
		$main->setProperty(TXMP::NS_TIFF, 'Make', 'MainCam');

		$other = TXMP::blank();
		$other->setProperty(TXMP::NS_TIFF, 'Make', 'OtherCam');
		$other->setProperty(TXMP::NS_TIFF, 'Model', 'M-1');

		$merged = TXMP::parse($main->toXml());
		$merged->merge($other);
		self::assertSame('OtherCam', $merged->getProperty(TXMP::NS_TIFF, 'Make'));
		self::assertSame('M-1', $merged->getProperty(TXMP::NS_TIFF, 'Model'));
		self::assertSame('Main title', $merged->getTitle());

		$keep = TXMP::parse($main->toXml());
		$keep->merge($other, false);
		self::assertSame('MainCam', $keep->getProperty(TXMP::NS_TIFF, 'Make'));
		self::assertSame('M-1', $keep->getProperty(TXMP::NS_TIFF, 'Model'));
	}

	public function testPrefixesOfUndeclaredAndCustomNamespaces()
	{
		$xml = <<<'XML'
			<x:xmpmeta xmlns:x="adobe:ns:meta/">
			 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
			  <rdf:Description rdf:about="" xmlns:acme="http://acme.example/ns/1.0/">
			   <acme:Widget>gear</acme:Widget>
			  </rdf:Description>
			 </rdf:RDF>
			</x:xmpmeta>
			XML;
		$xmp = TXMP::parse($xml);

		// The packet's own declaration supplies the prefix of a namespace no table names.
		self::assertSame('acme', $xmp->prefixFor('http://acme.example/ns/1.0/'));
		self::assertSame(['acme:Widget' => 'gear'], $xmp->getProperties());

		// A namespace neither registered, canonical, nor declared gets a generated prefix.
		self::assertSame('ns1', $xmp->prefixFor('http://nowhere.example/ns/'));
	}

	public function testDomWithoutAnRdfRootReadsAsEmpty()
	{
		$dom = new DOMDocument('1.0', 'UTF-8');
		$dom->appendChild($dom->createElement('notxmp'));
		$xmp = new TXMP($dom);

		self::assertSame([], $xmp->getPropertyNames());
		self::assertSame([], $xmp->getProperties());
		self::assertSame([], $xmp->getNamespaces());
		self::assertFalse($xmp->containsProperty(TXMP::NS_DC, 'title'));
		self::assertNull($xmp->getTitle());
	}

	public function testEmptyStructuresAttributeShorthandAndUnqualifiedValues()
	{
		$xml = <<<'XML'
			<x:xmpmeta xmlns:x="adobe:ns:meta/">
			 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
			  <rdf:Description rdf:about=""
			    xmlns:dc="http://purl.org/dc/elements/1.1/"
			    xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/"
			    xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"
			    photoshop:City="Oslo" dc:format="image/jpeg">
			   <dc:title>Plain title</dc:title>
			   <xmpMM:DerivedFrom rdf:parseType="Resource"/>
			   <xmpMM:ManagedFrom><rdf:Description/></xmpMM:ManagedFrom>
			  </rdf:Description>
			  <rdf:Description rdf:about=""
			    xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="Oslo"/>
			 </rdf:RDF>
			</x:xmpmeta>
			XML;
		$xmp = TXMP::parse($xml);

		// Both structure forms hold no field: an empty structure, not the empty string.
		self::assertSame([], $xmp->getProperty(TXMP::NS_MM, 'DerivedFrom'));
		self::assertSame([], $xmp->getProperty(TXMP::NS_MM, 'ManagedFrom'));

		// A language alternative stored as a plain element or as an attribute answers as
		// the default language.
		self::assertSame(['x-default' => 'Plain title'], $xmp->getLangAlt(TXMP::NS_DC, 'title'));
		self::assertSame(['x-default' => 'Oslo'], $xmp->getLangAlt(TXMP::NS_PHOTOSHOP, 'City'));
		self::assertSame([], $xmp->getLangAlt(TXMP::NS_DC, 'rights'));

		// Nothing here is a qualified value.
		self::assertSame([], $xmp->getQualifiers(TXMP::NS_DC, 'rights'));         // absent
		self::assertSame([], $xmp->getQualifiers(TXMP::NS_PHOTOSHOP, 'City'));    // attribute form
		self::assertSame([], $xmp->getQualifiers(TXMP::NS_MM, 'DerivedFrom'));

		// The attribute-shorthand properties are enumerated once each, beside the elements.
		$names = $xmp->getPropertyNames();
		self::assertContains([TXMP::NS_PHOTOSHOP, 'City'], $names);
		self::assertContains([TXMP::NS_DC, 'format'], $names);
		self::assertCount(5, $names);
		self::assertSame('Oslo', $xmp->getProperties()['photoshop:City']);
	}

	public function testDatePropertyRejectsUnparsableText()
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_XMP, 'CreateDate', 'garbage');
		self::assertSame('garbage', $xmp->getProperty(TXMP::NS_XMP, 'CreateDate'));
		self::assertNull($xmp->getDateProperty(TXMP::NS_XMP, 'CreateDate'));
		self::assertNull($xmp->getDateProperty(TXMP::NS_XMP, 'ModifyDate'));
	}

	public function testPathsThatCannotResolve()
	{
		$xmp = TXMP::parse(self::REAL_WORLD);
		self::assertNull($xmp->getByPath('dc:title[bad]'));                     // not a path step
		self::assertNull($xmp->getByPath('xmpMM:History[1]/stEvt:missing'));    // no such field
		self::assertNull($xmp->getByPath('tiff:Make/stEvt:action'));            // not a structure
	}

	public function testWritingAltCollectionsAndUnknownFieldPrefixes()
	{
		$xmp = TXMP::blank();
		// An explicit Alt of plain strings marks its first item as the default language.
		$xmp->setProperty(TXMP::NS_XMP, 'Thumbnails', ['first', 'second'], 'Alt');
		$reparsed = TXMP::parse($xmp->toXml());
		self::assertSame('Alt', $reparsed->getArrayType(TXMP::NS_XMP, 'Thumbnails'));
		self::assertSame(['x-default' => 'first', 1 => 'second'], $reparsed->getLangAlt(TXMP::NS_XMP, 'Thumbnails'));

		// A field prefix that resolves to no namespace is refused, and nothing is written:
		// put in the structure's own namespace, it was another schema's field.
		$xmp->setProperty(TXMP::NS_MM, 'DerivedFrom', ['stRef:instanceID' => 'xmp.iid:6']);
		try {
			$xmp->setProperty(TXMP::NS_MM, 'DerivedFrom', ['zz:instanceID' => 'xmp.iid:7']);
			self::fail('a prefix that names nothing is refused');
		} catch (TInvalidDataValueException $e) {
			self::assertSame('xmp_prefix_unregistered', $e->getErrorCode());
		}
		self::assertSame(['instanceID' => 'xmp.iid:6'], TXMP::parse($xmp->toXml())->getProperty(TXMP::NS_MM, 'DerivedFrom'));
		self::assertStringContainsString('xmlns:stRef="http://ns.adobe.com/xap/1.0/sType/ResourceRef#">xmp.iid:6</stRef:instanceID>', $xmp->toXml());
	}

	public function testLanguageAlternativesFromListValues()
	{
		$xmp = TXMP::blank();
		// A list given to a language-alternative setter keeps its first item as x-default.
		$xmp->setTitle(['Primary', 'Ignored']);
		self::assertSame(['x-default' => 'Primary'], $xmp->getLangAlt(TXMP::NS_DC, 'title'));

		$xmp->setTitle([]);
		self::assertNull($xmp->getTitle());
		self::assertFalse($xmp->containsProperty(TXMP::NS_DC, 'title'));
	}

	public function testValidateReportsMissingArraysAndEmptyLanguageAlternatives()
	{
		$xml = <<<'XML'
			<x:xmpmeta xmlns:x="adobe:ns:meta/">
			 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
			  <rdf:Description rdf:about=""
			    xmlns:dc="http://purl.org/dc/elements/1.1/"
			    xmlns:acme="http://acme.example/ns/1.0/">
			   <dc:subject>plain</dc:subject>
			   <dc:title><rdf:Alt></rdf:Alt></dc:title>
			   <acme:Widget>gear</acme:Widget>
			  </rdf:Description>
			 </rdf:RDF>
			</x:xmpmeta>
			XML;
		$problems = TXMP::parse($xml)->validate();

		self::assertSame('expected an rdf:Bag array', $problems['dc:subject']);
		self::assertSame('expected language alternatives', $problems['dc:title']);
		// A property no schema names is never complained about.
		self::assertArrayNotHasKey('acme:Widget', $problems);
		self::assertCount(2, $problems);
	}

	public function testMergeCopiesAttributeFormAndSkipsUnresolvedNames()
	{
		$xml = <<<'XML'
			<x:xmpmeta xmlns:x="adobe:ns:meta/">
			 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
			  <rdf:Description rdf:about=""
			    xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="Oslo"/>
			 </rdf:RDF>
			</x:xmpmeta>
			XML;

		// The attribute shorthand merges as an attribute of the target's description.
		$target = TXMP::blank();
		$target->merge(TXMP::parse($xml));
		self::assertSame('Oslo', $target->getProperty(TXMP::NS_PHOTOSHOP, 'City'));
		self::assertSame('Oslo', TXMP::parse($target->toXml())->getProperty(TXMP::NS_PHOTOSHOP, 'City'));
	}

	public function testEveryPropertyIsOneOfTheThreeThingsAScrubKnows()
	{
		// A property describes the picture and is kept, or identifies someone or something
		// and is removed by its category, or is of no known purpose: reported, and removed
		// when that is asked for.
		$private = [];
		foreach (TOpenXMP::PrivacyProperties as $flag => $properties) {
			foreach ($properties as [$namespace, $name]) {
				// Asked of the key and not of the array: an assertion that is handed the
				// whole list describes all of it each time, for each of several hundred names.
				self::assertFalse(isset($private["$namespace $name"]), "$name is removed by one category");
				$private["$namespace $name"] = $flag;
				self::assertSame($flag, TOpenXMP::category($namespace, $name));
			}
		}
		foreach (TOpenXMP::PictureProperties as $namespace => $names) {
			foreach ($names as $name) {
				self::assertFalse(isset($private["$namespace $name"]), "$name is not kept as well");
				self::assertSame(0, TOpenXMP::category($namespace, $name), $name);
			}
		}
		// No namespace is kept whole: a raw converter's names the camera, the lens and the
		// writer's files beside its settings, and a name it does not define is unknown.
		self::assertSame(TPrivacyCategory::Description, TOpenXMP::category(TXMP::NS_CRS, 'RawFileName'));
		self::assertSame(TPrivacyCategory::CameraModel, TOpenXMP::category(TXMP::NS_CRS, 'LensProfileName'));
		self::assertSame(TPrivacyCategory::CameraModel, TOpenXMP::category(TXMP::NS_CRS, 'CameraProfile'));
		self::assertSame(TPrivacyCategory::SerialNumber, TOpenXMP::category(TXMP::NS_CRS, 'UUID'));
		self::assertSame(TPrivacyCategory::Author, TOpenXMP::category(TXMP::NS_CRS, 'Copyright'));
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenXMP::category(TXMP::NS_CRS, 'AnyOfThem'));
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenXMP::category(TXMP::NS_GPANO, 'AnyOfThem'));
		foreach (array_keys(TOpenXMP::PictureWords) as $key) {
			self::assertSame(0, TOpenXMP::category(...explode(' ', $key, 2)), "$key takes words, and is kept");
		}
		self::assertSame(TPrivacyCategory::Location, TOpenXMP::category(TXMP::NS_EXIF, 'GPSSatellites'));
		// When the position was fixed is a time as much as it is part of the position.
		self::assertSame(TPrivacyCategory::Location | TPrivacyCategory::Timestamp, TOpenXMP::category(TXMP::NS_EXIF, 'GPSTimeStamp'));
		foreach ([TPrivacyCategory::Location, TPrivacyCategory::Timestamp] as $flag) {
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_EXIF, 'GPSTimeStamp', '2026-01-02T03:04:05Z');
			$xmp->setProperty(TXMP::NS_EXIF, 'FNumber', '28/10');
			self::assertSame(0, $xmp->clearPrivateData(TPrivacyCategory::All & ~(TPrivacyCategory::Location | TPrivacyCategory::Timestamp)));
			self::assertSame(1, $xmp->clearPrivateData($flag));
			self::assertNull($xmp->getProperty(TXMP::NS_EXIF, 'GPSTimeStamp'));
			self::assertSame('28/10', $xmp->getProperty(TXMP::NS_EXIF, 'FNumber'));
		}
		self::assertSame(TPrivacyCategory::SerialNumber, TOpenXMP::category(TXMP::NS_MM, 'PreservedFileName'));
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenXMP::category(TXMP::NS_EXIF, 'NoSuchProperty'));
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenXMP::category('http://vendor.example/ns/', 'Owner'));
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenXMP::category(null, 'bare'));
	}

	public function testAScrubLeavesNothingInAPacketItDoesNotKnow()
	{
		$text = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><!-- before --><?vendor before?>'
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/" x:xmptk="A toolkit 1.0" x:other="stray">'
			. 'text<!-- in the wrapper --><other xmlns="u:other"/>'
			. '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:v="http://vendor.example/ns/" v:onrdf="stray">'
			. 'text<!-- in rdf -->'
			. '<v:Typed rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="a typed node"/>'
			. '<rdf:Description rdf:about="uuid:1234" rdf:ID="an id" bare="stray" xml:lang="en"'
			. ' xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
			. ' exif:ExposureTime="1/60" photoshop:City="a city" v:Owner="an owner">'
			. 'text<!-- in the description --><?vendor inside?>'
			. '<v:Serial>a serial</v:Serial>'
			. '<exif:Flash rdf:parseType="Resource" photoshop:Country="a country"><exif:Fired>True</exif:Fired><dc:creator>a creator</dc:creator><!-- in a property --><v:Field>its own</v:Field></exif:Flash>'
			. '</rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="the city again"/>'
			. '</rdf:RDF></x:xmpmeta><!-- after --><?xpacket end="w"?>';
		$unknown = 20;   // three about the wrapper, four in it, one on rdf:RDF and three in it, eight in the description and one in a property
		$xmp = TXMP::parse($text);
		self::assertSame([
			'properties of unknown purpose' => "$unknown items: properties this library does not know, or markup that is no property",
			// exif:Flash, for the field of a vocabulary that is not its own.
			'properties holding more than they are defined to' => '1 of the properties that describe the picture: text, fields or markup their definition has no place for',
		], $xmp->getUnreadData());
		self::assertSame([], $xmp->getUnreadData(TPrivacyCategory::UnreadCarrier));
		$one = TXMP::blank();
		$one->setProperty('http://vendor.example/ns/', 'Owner', 'an owner');
		self::assertSame(['properties of unknown purpose' => '1 item: properties this library does not know, or markup that is no property'], $one->getUnreadData());

		// Each category takes what is its own, wherever it lies, and nothing else.
		$scrub = static function (int $flag) use ($text): array {
			$xmp = TXMP::parse($text);
			return [$xmp->clearPrivateData($flag), $xmp->toXml()];
		};
		[$count, $out] = $scrub(TPrivacyCategory::Location);
		self::assertSame(2, $count, 'the city, stated twice, is one; and the country held in a property that is kept');
		self::assertStringNotContainsString('a city', $out);
		self::assertStringNotContainsString('the city again', $out);
		self::assertStringNotContainsString('a country', $out);
		self::assertStringContainsString('a typed node', $out, 'which is no property, and so not a place');
		self::assertStringContainsString('an owner', $out);
		[$count, $out] = $scrub(TPrivacyCategory::Author);
		self::assertSame(1, $count);
		self::assertStringNotContainsString('a creator', $out);
		self::assertStringContainsString('<exif:Fired>True</exif:Fired>', $out);
		[$count, $out] = $scrub(TPrivacyCategory::Software);
		self::assertSame(1, $count);
		self::assertStringNotContainsString('A toolkit', $out);
		[$count, $out] = $scrub(TPrivacyCategory::SerialNumber);
		self::assertSame(1, $count);
		self::assertStringNotContainsString('uuid:1234', $out);
		self::assertStringContainsString('rdf:about=""', $out, 'the attribute stays, and names nothing');
		[$count, $out] = $scrub(TPrivacyCategory::UnknownBlock);
		self::assertSame($unknown + 1, $count, 'and the property that held a field not its own: what is reported, the namespace nothing uses any more going with its property');
		foreach (['before', 'stray', 'in the wrapper', 'u:other', 'in rdf', 'a typed node', 'an id', 'an owner', 'in the description', 'vendor inside', 'a serial', 'in a property', 'after', 'its own', 'vendor.example', 'xml:lang'] as $gone) {
			self::assertStringNotContainsString($gone, $out, $gone);
		}
		self::assertStringContainsString('a city', $out);
		self::assertStringContainsString('exif:ExposureTime="1/60"', $out);

		// Everything: what describes the picture is what is left, and a second scrub finds nothing.
		$xmp = TXMP::parse($text);
		self::assertSame($unknown + 1 + 5, $xmp->clearPrivateData());
		$round = TXMP::parse($xmp->toPacketText());
		self::assertSame('1/60', $round->getProperty(TXMP::NS_EXIF, 'ExposureTime'));
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());
		self::assertStringNotContainsString('text', preg_replace('/<[^>]*>/', '', $round->toXml()));
	}

	public function testAPacketIsWrittenBackWithThePaddingItHadAndAsWritableAsItSaid()
	{
		// Given this library's own two kilobytes of padding, a packet that had none came
		// back from a scrub longer than it went in, and no longer fitted where it had lain.
		$fresh = TXMP::blank();
		$fresh->setProperty(TXMP::NS_DC, 'format', 'image/jpeg');
		self::assertSame(2048, $fresh->getPacketPadding());
		foreach ([0, 1, 64, 100, 2048, 70000] as $padding) {   // the last is longer than the block it is measured in
			$fresh->setPacketPadding($padding);
			$text = $fresh->toPacketText();
			self::assertSame(strlen($fresh->toPacketText(false)) + $padding, strlen($text), "padding of $padding");
			$read = TXMP::parse($text);
			self::assertSame($padding, $read->getPacketPadding());
			self::assertSame($text, $read->toPacketText());
		}
		$fresh->setPacketPadding(0);
		$fresh->setIsWritable(false);
		$read = TXMP::parse($fresh->toPacketText());
		self::assertFalse($read->getIsWritable());
		self::assertSame($fresh->toPacketText(), $read->toPacketText());

		// Text with no packet around it had no padding either.
		$bare = TXMP::parse($fresh->toXml());
		self::assertSame(0, $bare->getPacketPadding());
		self::assertTrue($bare->getIsWritable());
	}

	public function testAMergeRaisesNoDeprecation()
	{
		// The nodes a description is written without were kept through attach() and
		// contains(), which PHP 8.5 deprecates: under a handler that turns every notice into
		// an exception, as PRADO's does, a merge that left any node behind threw.
		$other = TXMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmp:Rating="5">'
			. '<dc:format>image/new</dc:format><dc:source>first</dc:source><dc:source>second</dc:source></rdf:Description></rdf:RDF></x:xmpmeta>');
		$merged = TestErrors::during(static function () use ($other): array {
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_XMP, 'Rating', '1');
			$xmp->setProperty(TXMP::NS_DC, 'format', 'image/old');
			$xmp->merge($other, false);
			return [$xmp->getProperty(TXMP::NS_XMP, 'Rating'), $xmp->getProperty(TXMP::NS_DC, 'format'), $xmp->getProperty(TXMP::NS_DC, 'source')];
		});
		self::assertSame(['1', 'image/old', 'first'], $merged);
	}

	public function testMergeCopiesEachDescriptionWithTheNamespacesItDeclares()
	{
		$open = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"';
		// rdf:RDF declares p and q for both descriptions; the first declares p again, for
		// another namespace, so u:A is in scope of the second alone.
		$text = $open . ' xmlns:p="u:A" xmlns:q="u:Q">'
			. '<rdf:Description rdf:about="" xmlns:p="u:B" p:kept="b" q:old="1"><q:old2>2</q:old2></rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:own="u:own" q:old="again"/>'
			. '</rdf:RDF></x:xmpmeta>';
		$main = TXMP::parse($text);
		self::assertEquals(['p' => 'u:A', 'q' => 'u:Q', 'own' => 'u:own'], $main->getNamespaces());
		self::assertSame('p', $main->prefixFor('u:A'));

		// The other packet declares one namespace above its descriptions and the rest on
		// the first, states one property twice, and has a description of nothing new.
		$other = TXMP::parse($open . ' xmlns:in="u:inherited">'
			. '<rdf:Description rdf:about="" xmlns:a="u:A" xmlns:q="u:Q" xmlns:new="u:new" a:moved="A" q:old="new" new:attr="n" in:attr="i">'
			. '<q:old2>two</q:old2><new:el>e</new:el><new:el>second</new:el></rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:new="u:new" new:attr="later"/>'
			. '</rdf:RDF></x:xmpmeta>');
		$read = static fn (TXMP $xmp): array => array_map(
			static fn (array $name): mixed => $xmp->getProperty($name[0], $name[1]),
			['old' => ['u:Q', 'old'], 'old2' => ['u:Q', 'old2'], 'kept' => ['u:B', 'kept'], 'moved' => ['u:A', 'moved'], 'attr' => ['u:new', 'attr'], 'el' => ['u:new', 'el'], 'in' => ['u:inherited', 'attr']],
		);
		$descriptions = static fn (TXMP $xmp): int => substr_count($xmp->toXml(), '<rdf:Description');

		// What this packet holds stays, where that is asked: only what it lacks is taken,
		// the first statement of each, and a description left with nothing is not added.
		$quiet = TXMP::parse($text);
		$quiet->merge($other, false);
		$taken = ['old' => '1', 'old2' => '2', 'kept' => 'b', 'moved' => 'A', 'attr' => 'n', 'el' => 'e', 'in' => 'i'];
		self::assertSame($taken, $read($quiet));
		self::assertSame(3, $descriptions($quiet));
		self::assertSame($taken, $read(TXMP::parse($quiet->toPacketText())), 'and the packet written holds the same');
		self::assertStringNotContainsString('second', $quiet->toXml());
		self::assertStringNotContainsString('later', $quiet->toXml());

		// Otherwise the other packet's statement replaces every one this packet held.
		$main->merge($other);
		$replaced = ['old' => 'new', 'old2' => 'two'] + $taken;
		self::assertSame($replaced, $read($main));
		self::assertSame($replaced, $read(TXMP::parse($main->toPacketText())));
		self::assertSame(1, substr_count($main->toXml(), 'old='));
		self::assertSame(1, substr_count($main->toXml(), 'old2>two<'));
		self::assertSame(3, $descriptions($main));

		// A packet that holds nothing this one lacks adds nothing.
		$main->merge($other, false);
		self::assertSame(3, $descriptions($main));

		// A property set afterwards goes by the same rule.
		$main->setProperty('u:Q', 'set', 's');
		$main->setProperty('u:A', 'set', 't');
		$dom = new \DOMDocument();
		$dom->loadXML($main->toXml());
		[$first, $second] = iterator_to_array($dom->getElementsByTagNameNS(TXMP::NS_RDF, 'Description'));
		self::assertTrue($first->hasAttributeNS('u:Q', 'set') || $first->getElementsByTagNameNS('u:Q', 'set')->length === 1);
		self::assertTrue($second->hasAttributeNS('u:A', 'set') || $second->getElementsByTagNameNS('u:A', 'set')->length === 1);

		// A packet with no description has no namespaces in scope of one.
		$bare = TXMP::parse($open . ' xmlns:k="u:k"/></x:xmpmeta>');
		self::assertSame([], $bare->getNamespaces());
		self::assertSame([], $bare->getPropertyNames());
	}

	public function testJpegExtendedXmpRoundTrip()
	{
		// A packet well past the 64 KB segment limit must split and rejoin.
		$xmp = TXMP::blank();
		$xmp->setTitle('Large packet');
		$xmp->setKeywords(array_map(fn ($i) => "keyword-$i-" . str_repeat('x', 200), range(1, 500)));
		$packet = $xmp->toPacketText();
		self::assertGreaterThan(100000, strlen($packet));

		$jpeg = TJPEG::fromString($this->jpegBytes());
		$jpeg->setXMP($xmp);
		$bytes = $jpeg->toBinary();

		// The main packet carries the digest and the extension segments the rest.
		self::assertStringContainsString(TJPEG::XMP_EXTENSION_IDENTIFIER, $bytes);
		self::assertStringContainsString('HasExtendedXMP', $bytes);

		$reparsed = TJPEG::fromString($bytes);
		$readBack = $reparsed->getXMP();
		self::assertNotNull($readBack);
		self::assertSame('Large packet', $readBack->getTitle());
		self::assertCount(500, $readBack->getKeywords());
		self::assertSame($xmp->getKeywords(), $readBack->getKeywords());
		// The digest property is not left behind after the merge.
		self::assertNull($readBack->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP'));
		self::assertSame(12, $reparsed->getWidth());
	}

	public function testJpegSmallXmpStaysSingleSegment()
	{
		$jpeg = TJPEG::fromString($this->jpegBytes());
		$xmp = TXMP::blank();
		$xmp->setTitle('Small');
		$jpeg->setXMP($xmp);
		$bytes = $jpeg->toBinary();

		self::assertStringNotContainsString(TJPEG::XMP_EXTENSION_IDENTIFIER, $bytes);
		self::assertSame('Small', TJPEG::fromString($bytes)->getXMP()->getTitle());
	}

	public function testPngXmpChunk()
	{
		$im = imagecreatetruecolor(8, 6);
		ob_start();
		imagepng($im);
		$png = TPNG::fromString(ob_get_clean());
		self::assertNull($png->getXmpText());

		$xmp = TXMP::blank();
		$xmp->setTitle('PNG metadata');
		$xmp->setKeywords(['png', 'xmp']);
		$png->setXMP($xmp);

		$reparsed = TPNG::fromString($png->toBinary());
		self::assertNotNull($reparsed->getXMP());
		self::assertSame('PNG metadata', $reparsed->getXMP()->getTitle());
		self::assertSame(['png', 'xmp'], $reparsed->getXMP()->getKeywords());
		self::assertSame(8, $reparsed->getWidth());

		// The chunk is a proper iTXt keyed for XMP, placed before the image data.
		$types = array_map(fn ($c) => $c->getType(), $reparsed->getChunks());
		self::assertContains('iTXt', $types);
		self::assertLessThan(array_search('IDAT', $types, true), array_search('iTXt', $types, true));

		$reparsed->setXmpText(null);
		self::assertNull(TPNG::fromString($reparsed->toBinary())->getXmpText());
	}

	public function testWebpXmpChunkAddsExtendedHeader()
	{
		if (!function_exists('imagewebp')) {
			self::markTestSkipped('GD lacks WebP support.');
		}
		$im = imagecreatetruecolor(16, 10);
		ob_start();
		imagewebp($im);
		$webp = TWebP::fromString(ob_get_clean());
		self::assertNull($webp->getXmpText());
		self::assertNull($webp->getRIFF()->getChunk(TRIFFChunkType::Vp8Extended));

		$xmp = TXMP::blank();
		$xmp->setTitle('WebP metadata');
		$webp->setXMP($xmp);

		$reparsed = TWebP::fromString($webp->toBinary());
		self::assertSame('WebP metadata', $reparsed->getXMP()->getTitle());
		self::assertSame(16, $reparsed->getWidth());
		self::assertSame(10, $reparsed->getHeight());

		// A simple file gained the extended header with the XMP flag set and leading.
		$vp8x = $reparsed->getRIFF()->getChunk(TRIFFChunkType::Vp8Extended);
		self::assertNotNull($vp8x);
		self::assertSame(TWebP::Vp8xXmpFlag, ord($vp8x->getData()[0]) & TWebP::Vp8xXmpFlag);
		self::assertSame('VP8X', $reparsed->getRIFF()->getChunks()[0]->getType());

		$reparsed->setXmpText(null);
		$stripped = TWebP::fromString($reparsed->toBinary());
		self::assertNull($stripped->getXmpText());
		self::assertSame(0, ord($stripped->getRIFF()->getChunk(TRIFFChunkType::Vp8Extended)->getData()[0]) & TWebP::Vp8xXmpFlag);
	}

	public function testTiffXmpThroughExif()
	{
		$exif = new Prado\IO\Image\Meta\TEXIF();
		$xmp = TXMP::blank();
		$xmp->setTitle('TIFF tag 700');
		$exif->setXMP($xmp);

		$reparsed = Prado\IO\Image\Meta\TEXIF::fromSegment($exif->toBinary());
		self::assertSame('TIFF tag 700', $reparsed->getXMP()->getTitle());
	}

	public function testDefaultNamespaceDeclarationIsKeyedByTheEmptyPrefix()
	{
		$xml = <<<'XML'
			<x:xmpmeta xmlns:x="adobe:ns:meta/">
			 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
			  <rdf:Description rdf:about=""
			    xmlns="http://acme.example/default/"
			    xmlns:dc="http://purl.org/dc/elements/1.1/">
			   <dc:format>image/jpeg</dc:format>
			  </rdf:Description>
			 </rdf:RDF>
			</x:xmpmeta>
			XML;
		$namespaces = TXMP::parse($xml)->getNamespaces();

		// A default declaration (xmlns="…") has no prefix, so it is keyed by the empty string.
		self::assertArrayHasKey('', $namespaces);
		self::assertSame('http://acme.example/default/', $namespaces['']);
		self::assertSame(TXMP::NS_DC, $namespaces['dc']);
		// The rdf, x, and xml declarations are structural, not schema namespaces.
		self::assertArrayNotHasKey('rdf', $namespaces);
		self::assertArrayNotHasKey('x', $namespaces);
		self::assertArrayNotHasKey('xml', $namespaces);
	}

	public function testNamespaceDeclarationsReadTheSameWithoutSimpleXml()
	{
		// Declarations on an element around rdf:RDF, on rdf:RDF and on each description,
		// a prefix declared again nearer, the default namespace, attributes in namespaces
		// declared above them, one declared for nothing, and a namespace this class knows
		// under a prefix of its own and under another.
		$xml = '<w:wrap xmlns:w="urn:wrap" xmlns:z="urn:far" xmlns:a="urn:a"><x:xmpmeta xmlns:x="adobe:ns:meta/">'
			. '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:z="urn:near" xmlns:b="urn:b" xmlns:unused="urn:unused">'
			. '<rdf:Description rdf:about="" xmlns="urn:default" xmlns:dc="http://purl.org/dc/elements/1.1/" a:one="1" b:two="2" z:three="3" xml:lang="en">'
			. '<dc:format>image/png</dc:format><plain>p</plain></rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:alias="http://purl.org/dc/elements/1.1/" xmlns:z="urn:own" alias:source="s" z:four="4"/>'
			. '</rdf:RDF></x:xmpmeta></w:wrap>';
		$read = static function (TXMP $xmp): array {
			$found = [$xmp->getNamespaces(), $xmp->getProperties(), $xmp->getUnreadData(), $xmp->prefixFor('urn:own')];
			$xmp->setProperty('urn:near', 'added', 'v');
			return [...$found, $xmp->clearPrivateData(), $xmp->toXml()];
		};
		$with = $read(TXMP::parse($xml));
		self::assertSame(['a' => 'urn:a', 'w' => 'urn:wrap', 'unused' => 'urn:unused', 'b' => 'urn:b', 'z' => 'urn:own', 'dc' => TXMP::NS_DC, '' => 'urn:default', 'alias' => TXMP::NS_DC], $with[0]);
		self::assertSame($with, $read(TNoSimpleXmlXMP::parse($xml)));
	}

	public function testAMergeIsWrittenAsTextAndReadTheSameWithoutSimpleXml()
	{
		// The other packet's descriptions were copied in node by node, and the library
		// found the namespace of each node among every declaration in scope: thousands of
		// namespaces took most of a second.  They are written as text into this packet's
		// and the whole is read again.  A namespace is declared where it is used and not
		// already in scope, a property left out takes its declaration with it, a child
		// keeps what it declares itself, and values are escaped as XML.
		$rdf = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"';
		$main = $rdf . ' xmlns:dc="http://purl.org/dc/elements/1.1/">'
			. '<rdf:Description rdf:about="" xmlns:q="u:Q" q:held="mine"><dc:format>image/png</dc:format></rdf:Description>'
			. '<!-- after --></rdf:RDF></x:xmpmeta>';
		$other = $rdf . ' xmlns:in="u:in" xmlns:q="u:Q" xmlns:unused="u:unused">'
			. '<rdf:Description rdf:about="" xmlns="u:default" xmlns:n="u:n" q:held="theirs" n:attr="a &quot;q&quot; &lt;b&gt; &amp; c&#10;d&#9;e" xml:lang="en">'
			. "\n <in:el><in:inner xmlns:in=\"u:other\" in:x=\"1\"/></in:el><!-- a comment --><plain>p</plain><n:attr2>two</n:attr2>"
			. '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$merge = static function (string $class, bool $overwrite) use ($main, $other): array {
			$xmp = $class::parse($main);
			$xmp->merge($class::parse($other), $overwrite);
			return [$xmp->toXml(), $xmp->getProperties()];
		};
		$kept = $merge(TXMP::class, false);
		$added = substr($kept[0], strpos($kept[0], '<!-- after -->'));
		self::assertSame(
			['mine', 'a "q" <b> & c' . "\n" . 'd' . "\t" . 'e', 'p', 1],
			[$kept[1]['q:held'], $kept[1]['n:attr'], $kept[1]['ns1:plain'], substr_count($added, '<!-- a comment -->')],
		);
		self::assertStringStartsWith('<!-- after --><rdf:Description xmlns:n="u:n" xmlns:in="u:in" xmlns="u:default" rdf:about="" n:attr=', $added);
		self::assertStringContainsString('<in:inner xmlns:in="u:other" in:x="1"/>', $added);
		self::assertSame($kept, $merge(TNoSimpleXmlXMP::class, false));

		// Replaced, the property this packet held goes.
		$replaced = $merge(TXMP::class, true);
		self::assertSame(['theirs', 1], [$replaced[1]['q:held'], substr_count($replaced[0], 'q:held=')]);
		self::assertSame($replaced, $merge(TNoSimpleXmlXMP::class, true));

		// A declaration the library writes and does not read back is escaped and read
		// again, as a write escapes it; a packet that still does not read refuses the
		// merge and is left as it was.
		$odd = TXMP::parse(self::packetHolding('<a:p>kept</a:p>', ' xmlns:a="urn:&lt;x&gt;"'));
		$odd->merge(TXMP::parse($other));
		self::assertSame(['kept', 'two'], [$odd->getProperty('urn:<x>', 'p'), $odd->getProperty('u:n', 'attr2')]);
		$stand = TMisreadXMP::parse(self::packetHolding('<a:p>kept</a:p>', ' xmlns:a="urn:needs-escaping"'));   // whatever this libxml escapes by itself
		TMisreadXMP::$mode = 'unreadable';
		try {
			$stand->merge(TXMP::parse($other));
			self::fail('a packet that does not read was merged');
		} catch (TIOException $e) {
		} finally {
			TMisreadXMP::$mode = '';
		}
		self::assertSame([null, 'kept'], [$stand->getProperty('u:n', 'attr2'), $stand->getProperty('urn:needs-escaping', 'p')]);
	}

	public function testLanguageAlternativeWhoseFirstItemHasNoLanguage()
	{
		$xml = <<<'XML'
			<x:xmpmeta xmlns:x="adobe:ns:meta/">
			 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
			  <rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">
			   <dc:title>
			    <rdf:Alt>
			     <rdf:li>Untagged</rdf:li>
			     <rdf:li>Second</rdf:li>
			     <rdf:li xml:lang="de">Zweite</rdf:li>
			    </rdf:Alt>
			   </dc:title>
			  </rdf:Description>
			 </rdf:RDF>
			</x:xmpmeta>
			XML;
		$xmp = TXMP::parse($xml);

		// An unlabelled first item stands in for x-default; later unlabelled items are
		// keyed by their position instead.
		self::assertSame(['x-default' => 'Untagged', 1 => 'Second', 'de' => 'Zweite'], $xmp->getLangAlt(TXMP::NS_DC, 'title'));
		self::assertSame('Untagged', $xmp->getTitle());
	}

	public function testAPathWithoutAPrefixResolvesToNothing()
	{
		$xmp = TXMP::parse(self::REAL_WORLD);
		// The first step names the schema; a bare name has no namespace to look in.
		self::assertNull($xmp->getByPath('Make'));
		self::assertNull($xmp->getByPath('title[1]'));
		self::assertSame('PradoCam', $xmp->getByPath('tiff:Make'));
	}

	public function testSetPropertyTakesALanguageMapForALanguageAlternative()
	{
		$xmp = TXMP::blank();
		// dc:title is a language alternative in its schema, so a map is written as one
		// even though no $arrayType says so.
		$xmp->setProperty(TXMP::NS_DC, 'title', ['x-default' => 'Sunset', 'de' => 'Sonnenuntergang']);

		$reparsed = TXMP::parse($xmp->toXml());
		self::assertSame('Alt', $reparsed->getArrayType(TXMP::NS_DC, 'title'));
		self::assertSame(['x-default' => 'Sunset', 'de' => 'Sonnenuntergang'], $reparsed->getLangAlt(TXMP::NS_DC, 'title'));
		self::assertSame('Sonnenuntergang', $reparsed->getTitle('de'));
	}

	public function testBooleanValuesAreWrittenAsTrueAndFalse()
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_RIGHTS, 'Marked', false);
		self::assertSame('False', $xmp->getProperty(TXMP::NS_RIGHTS, 'Marked'));
		self::assertSame('False', TXMP::parse($xmp->toXml())->getProperty(TXMP::NS_RIGHTS, 'Marked'));

		$xmp->setProperty(TXMP::NS_RIGHTS, 'Marked', true);
		self::assertSame('True', TXMP::parse($xmp->toXml())->getProperty(TXMP::NS_RIGHTS, 'Marked'));

		// A boolean inside a structure takes the same form.
		$xmp->setProperty(TXMP::NS_MM, 'DerivedFrom', ['stRef:instanceID' => 'iid:1', 'stRef:renditionClass' => false]);
		self::assertSame(
			['instanceID' => 'iid:1', 'renditionClass' => 'False'],
			TXMP::parse($xmp->toXml())->getProperty(TXMP::NS_MM, 'DerivedFrom'),
		);
	}

	public function testAnUnknownCollectionFormFallsBackToBag()
	{
		$xmp = TXMP::blank();
		// 'Ordered' is not an rdf collection: the value is written as a Bag, not as the
		// dc:creator schema's Seq (an explicit form keeps the schema out of it).
		$xmp->setProperty(TXMP::NS_DC, 'creator', ['One', 'Two'], 'Ordered');

		$reparsed = TXMP::parse($xmp->toXml());
		self::assertSame('Bag', $reparsed->getArrayType(TXMP::NS_DC, 'creator'));
		self::assertSame(['One', 'Two'], $reparsed->getArrayItems(TXMP::NS_DC, 'creator'));
		self::assertStringContainsString('<rdf:Bag>', $xmp->toXml());
		self::assertStringNotContainsString('rdf:Ordered', $xmp->toXml());
	}

	public function testCreatorsAndKeywordsHeldAsSimpleValues()
	{
		$xml = <<<'XML'
			<x:xmpmeta xmlns:x="adobe:ns:meta/">
			 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
			  <rdf:Description rdf:about=""
			    xmlns:dc="http://purl.org/dc/elements/1.1/"
			    dc:creator="Solo Author" dc:subject="lone-keyword"/>
			 </rdf:RDF>
			</x:xmpmeta>
			XML;
		$xmp = TXMP::parse($xml);

		// A packet that stores them as plain values still answers with lists.
		self::assertSame(['Solo Author'], $xmp->getCreators());
		self::assertSame(['lone-keyword'], $xmp->getKeywords());

		// An absent property is the empty list, not a list holding nothing.
		$empty = TXMP::blank();
		self::assertSame([], $empty->getCreators());
		self::assertSame([], $empty->getKeywords());
	}

	public function testValidateAcceptsAStructureAndRejectsAListInItsPlace()
	{
		// xmpMM:DerivedFrom really is a structure here, so nothing is reported for it.
		self::assertArrayNotHasKey('xmpMM:DerivedFrom', TXMP::parse(self::REAL_WORLD)->validate());

		// An array that is a list is as wrong as a plain string would be.
		$listed = TXMP::blank();
		$listed->setProperty(TXMP::NS_MM, 'DerivedFrom', ['one', 'two'], 'Bag');
		self::assertSame(['one', 'two'], $listed->getProperty(TXMP::NS_MM, 'DerivedFrom'));
		self::assertSame('expected a structure', $listed->validate()['xmpMM:DerivedFrom']);
	}

	/** Encodes UTF-8 text as UTF-16 or UTF-32 with no extension: `n`/`v` for 16 bits, `N`/`V` for 32. */
	private static function encodeUnits(string $text, string $format): string
	{
		$out = '';
		foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $character) {
			$bytes = array_values(unpack('C*', $character));
			$code = match (count($bytes)) {
				1 => $bytes[0],
				2 => ($bytes[0] & 0x1F) << 6 | $bytes[1] & 0x3F,
				3 => ($bytes[0] & 0x0F) << 12 | ($bytes[1] & 0x3F) << 6 | $bytes[2] & 0x3F,
				default => ($bytes[0] & 0x07) << 18 | ($bytes[1] & 0x3F) << 12 | ($bytes[2] & 0x3F) << 6 | $bytes[3] & 0x3F,
			};
			if ($code > 0xFFFF && ($format === 'n' || $format === 'v')) {
				$out .= pack($format . '2', 0xD800 + (($code - 0x10000) >> 10), 0xDC00 + (($code - 0x10000) & 0x3FF));
			} else {
				$out .= pack($format, $code);
			}
		}
		return $out;
	}

	private static function packetHolding(string $properties, string $declarations = ''): string
	{
		return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:exif="http://ns.adobe.com/exif/1.0/"'
			. ' xmlns:tiff="http://ns.adobe.com/tiff/1.0/" xmlns:crs="http://ns.adobe.com/camera-raw-settings/1.0/"'
			. ' xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"' . $declarations . '>' . $properties
			. '</rdf:Description></rdf:RDF></x:xmpmeta>';
	}

	public function testAPacketIsCountedInTheEncodingTheParserReads()
	{
		// The markup of a packet is counted before the parser sees it, and counted as
		// bytes.  Declared as UTF-7, a packet writes its `=` and `<` as other bytes: forty
		// thousand attributes on one tag were counted as none, and the parser compared
		// each with every other.  A packet is Unicode, and is given to the parser as UTF-8.
		$attributes = '';
		for ($i = 0; $i < 8; $i++) {
			$attributes .= " exif:A$i=\"1\"";
		}
		$text = self::packetHolding('<exif:Flash' . $attributes . '/><dc:source>a b, ' . "\u{E9} \u{20AC} \u{1F600}" . '</dc:source>');
		self::assertNotFalse(TXMP::parse($text));
		self::assertFalse(TFewAttributesXMP::parse($text), 'eight attributes on one tag, where seven are read');
		$seven = '<?xml version="1.0" encoding="UTF-7"?>' . str_replace(['=', '<'], ['+AD0-', '+ADw-'], $text);
		self::assertFalse(TXMP::parse($seven), 'an encoding whose markup is other bytes is no packet');
		self::assertFalse(TXMP::parse('<?xml version="1.0" encoding="IBM037"?>' . $text));
		self::assertFalse(TXMP::parse('<?xml version="1.0" encoding="ISO-8859-2"?>' . $text));

		// Latin-1 is the one encoding beside Unicode that is read: each byte is a
		// character, so it is rewritten as UTF-8 and counted like the others.
		$latin = self::packetHolding('<exif:Flash' . $attributes . '/><dc:source>caf' . "\xE9" . ' na' . "\xEF" . 've</dc:source>');
		foreach (['ISO-8859-1', 'iso-8859-1', 'latin1', 'US-ASCII'] as $name) {
			$xmp = TXMP::parse('<?xml version="1.0" encoding="' . $name . '"?>' . $latin);
			self::assertNotFalse($xmp, $name);
			self::assertSame('café naïve', $xmp->getProperty(TXMP::NS_DC, 'source'), $name);
			self::assertStringContainsString('café naïve', $xmp->toPacketText(), 'and written as UTF-8');
			self::assertFalse(TFewAttributesXMP::parse('<?xml version="1.0" encoding="' . $name . '"?>' . $latin), $name);
		}
		self::assertFalse(TXMP::parse($latin), 'undeclared, those bytes are not UTF-8');
		self::assertFalse(TXMP::parse("\xFE\xFF" . self::encodeUnits('<?xml version="1.0" encoding="ISO-8859-1"?>' . $text, 'n')), 'UTF-16 is not Latin-1');

		// UTF-16 and UTF-32, in either byte order, with a byte order mark or without one,
		// are read as the same packet and counted as the same markup.
		$marks = ['n' => "\xFE\xFF", 'v' => "\xFF\xFE", 'N' => "\x00\x00\xFE\xFF", 'V' => "\xFF\xFE\x00\x00"];
		foreach ($marks as $format => $mark) {
			foreach ([$mark, ''] as $prefix) {
				$encoded = $prefix . self::encodeUnits($text, $format);
				$xmp = TXMP::parse($encoded);
				self::assertNotFalse($xmp, "$format " . bin2hex($prefix));
				self::assertSame("a b, \u{E9} \u{20AC} \u{1F600}", $xmp->getProperty(TXMP::NS_DC, 'source'));
				self::assertStringContainsString("\u{1F600}", $xmp->toPacketText(), 'and written as UTF-8');
				self::assertFalse(TFewAttributesXMP::parse($encoded), 'the attributes are counted in the text the parser is given');
			}
			$bits = $format === 'n' || $format === 'v' ? 16 : 32;
			$declared = $mark . self::encodeUnits("<?xml version='1.0' encoding='UTF-$bits' standalone='yes' ?>" . $text, $format);
			self::assertNotFalse(TXMP::parse($declared), 'a declaration that names the encoding the text is in');
			self::assertFalse(TXMP::parse($mark . self::encodeUnits('<?xml version="1.0" encoding="UTF-8"?>' . $text, $format)), 'and one that names another');
		}
		self::assertNotFalse(TXMP::parse("\xFE\xFF" . self::encodeUnits('<?xml version="1.0" encoding="utf-16BE"?>' . $text, 'n')));

		// Text that is not whole characters of the encoding it opens as is no packet.
		$sixteen = "\xFE\xFF" . self::encodeUnits($text, 'n');
		self::assertFalse(TXMP::parse($sixteen . "\x00"), 'half a unit');
		self::assertFalse(TXMP::parse($sixteen . "\xD8\x00"), 'a high surrogate with nothing after it');
		self::assertFalse(TXMP::parse($sixteen . "\xD8\x00\x00\x20"), 'or with a character after it');
		self::assertFalse(TXMP::parse($sixteen . "\xDC\x00"), 'a low surrogate alone');
		$thirtyTwo = "\x00\x00\xFE\xFF" . self::encodeUnits($text, 'N');
		self::assertFalse(TXMP::parse($thirtyTwo . "\x00\x11\x00\x00"), 'past the last character there is');
		self::assertFalse(TXMP::parse($thirtyTwo . "\x00\x00\xD8\x00"), 'a surrogate is no character of UTF-32');
		// More than one block of it is read, a pair that lies across two blocks included.
		$long = self::packetHolding('<dc:source>' . str_repeat('ab', 2046) . 'a' . str_repeat("\u{1F600}", 3000) . '</dc:source>');
		foreach (['n', 'v', 'N'] as $format) {
			$xmp = TXMP::parse($marks[$format] . self::encodeUnits($long, $format));
			self::assertSame(4093 + 12000, strlen($xmp->getProperty(TXMP::NS_DC, 'source')), $format);
		}

		// UTF-8: the byte order mark is stepped over, and the XML declaration is taken off
		// once it has been held to saying nothing the parser would act on.
		foreach (["\xEF\xBB\xBF", '<?xml version="1.0"?>', '<?xml version="1.0" encoding="UTF-8"?>', "\xEF\xBB\xBF<?xml version='1.1'\n encoding = 'utf8' standalone=\"no\"?>\n"] as $prefix) {
			$xmp = TXMP::parse($prefix . $text);
			self::assertNotFalse($xmp, $prefix);
			self::assertSame("a b, \u{E9} \u{20AC} \u{1F600}", $xmp->getProperty(TXMP::NS_DC, 'source'));
		}
		foreach ([
			'a declaration naming UTF-16 over UTF-8 text' => '<?xml version="1.0" encoding="UTF-16"?>' . $text,
			'an encoding hidden behind another' => '<?xml version="1.0" standalone="encoding=\'UTF-8\'" encoding="UTF-7"?>' . $text,
			'a declaration that does not end' => '<?xml version="1.0" ' . $text,
			'a second declaration' => '<?xml version="1.0"?><?xml version="1.0" encoding="UTF-7"?>' . $text,
			'a declaration and nothing else' => '<?xml version="1.0"?>',
			'a byte order mark and nothing else' => "\xEF\xBB\xBF",
			'nothing' => '',
			'a zero byte' => str_replace('a b,', "a\0b,", $text),
			'bytes that are not UTF-8' => str_replace('a b,', "a\xFFb,", $text),
		] as $what => $refused) {
			self::assertFalse(TXMP::parse($refused), $what);
		}

		// A document type gives attributes defaults, which the parser adds to every tag
		// they name without the text holding a `=` for any of them: refused before the
		// parse, where it was refused only after.
		$defaults = '';
		for ($i = 0; $i < 40; $i++) {
			$defaults .= "<!ATTLIST e a$i CDATA 'v'>";
		}
		self::assertFalse(TXMP::parse("<!DOCTYPE x [$defaults]>" . str_replace('<exif:Flash', '<e/><exif:Flash', $text)));
	}

	public function testZeroBytesThatEndAPacketArePaddingAndNoOthersAre()
	{
		// A writer of fixed-length fields pads a packet with zero bytes, megabytes of
		// them in a profile ImageMagick wrote.  Refused for holding a zero byte at all,
		// such a packet read as absent and its file as holding an unread carrier.
		$text = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?>' . self::packetHolding('<dc:source>kept</dc:source>')
			. "\n   \n<?xpacket end=\"w\"?>";
		foreach ([
			'one zero byte' => "\0",
			'megabytes of them' => str_repeat("\0", 4 << 20),
			'zero bytes among white space' => " \n\0\0\t \0\r\n",
		] as $what => $padding) {
			$xmp = TXMP::parse($text . $padding);
			self::assertNotFalse($xmp, $what);
			self::assertSame('kept', $xmp->getProperty(TXMP::NS_DC, 'source'), $what);
			self::assertSame(4, $xmp->getPacketPadding(), 'the padding of the packet is what lies before its trailer');
			self::assertStringNotContainsString("\0", $xmp->toPacketText(), 'and none of it is written');
		}
		$sixteen = TXMP::parse("\xFF\xFE" . self::encodeUnits($text, 'v') . str_repeat("\0", 64));
		self::assertNotFalse($sixteen, 'zero units after a packet of sixteen-bit units');
		self::assertSame('kept', $sixteen->getProperty(TXMP::NS_DC, 'source'));

		// The parser reads no further than the first zero byte, so one with anything
		// behind it but padding makes the text no packet: what followed was neither read
		// nor counted, and was written back wherever the packet was not changed.
		foreach ([
			'text after the zero bytes' => $text . "\0\0SECRET",
			'markup after them' => $text . "\0" . str_repeat('<a b="c"/>', 8),
			'a zero byte inside the packet' => str_replace('kept', "ke\0pt", $text),
			'zero bytes and nothing else' => "\0\0\0\0\0",
		] as $what => $refused) {
			self::assertFalse(TXMP::parse($refused), $what);
		}
	}

	public function testEveryPropertyIsListedInOneWalkOfThePacket()
	{
		// Asked of the packet one at a time, each property was searched for from the top
		// and its prefix looked up in every description's declarations: four thousand
		// descriptions took most of a minute.
		$descriptions = '';
		for ($i = 0; $i < 1500; $i++) {
			$descriptions .= "<rdf:Description rdf:about=\"\" xmlns:v$i=\"urn:vendor:$i\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\""
				. ($i % 2 === 0 ? " v$i:p=\"$i\"><dc:source>$i</dc:source>" : "><v$i:p>$i</v$i:p>") . '</rdf:Description>';
		}
		$xmp = TXMP::parse('<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' . $descriptions . '</rdf:RDF>');
		$properties = $xmp->getProperties();
		self::assertCount(1501, $properties);
		self::assertSame('0', $properties['dc:source'], 'the first of a property stated many times is the one that is read');
		self::assertSame('0', $properties['v0:p']);
		self::assertSame('1499', $properties['v1499:p']);
		self::assertCount(1501, $xmp->getPropertyNames());
		self::assertSame([], $xmp->validate());

		// A property stated in every description is removed in one pass over them.
		self::assertTrue($xmp->removeProperty(TXMP::NS_DC, 'source'));
		self::assertFalse($xmp->removeProperty(TXMP::NS_DC, 'source'));
		self::assertNull($xmp->getProperty(TXMP::NS_DC, 'source'));
		self::assertTrue($xmp->removeProperty('urn:vendor:0', 'p'), 'in the attribute form');
		self::assertTrue($xmp->removeProperty('urn:vendor:1', 'p'));
		self::assertCount(1498, $xmp->getProperties());

		// The form of a property is judged from the node it is read from, whichever form it has.
		$forms = TXMP::parse(self::packetHolding('<dc:subject><rdf:Seq><rdf:li>a</rdf:li></rdf:Seq></dc:subject><dc:rights><rdf:Alt/></dc:rights>', ' dc:title="a title" dc:format="image/jpeg"'));
		self::assertSame([
			'dc:title' => 'expected an rdf:Alt array',
			'dc:subject' => 'expected an rdf:Bag array, found rdf:Seq',
			'dc:rights' => 'expected language alternatives',
		], $forms->validate());
	}

	public function testAPacketOfMorePropertiesThanAreListedIsNoPacket()
	{
		// Properties are listed by their names, which a file chooses, and names that PHP
		// hashes alike made the listing cost the square of their number.  A packet of more
		// than a packet is given, in its descriptions or in one structure, reads as absent.
		// Shown with a ceiling of eight, as a subclass names it.
		$most = TFewPropertiesXMP::MaxProperties;
		$names = static fn (int $count, string $prefix): string => implode('', array_map(static fn (int $i): string => "<$prefix:p$i/>", range(1, $count)));
		$top = '<rdf:Description rdf:about="" xmlns:a="urn:a">' . $names($most, 'a') . '</rdf:Description>';
		$field = '<rdf:Description rdf:about="" xmlns:a="urn:a" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:source rdf:parseType="Resource">' . $names($most + 1, 'a') . '</dc:source></rdf:Description>';
		$rdf = static fn (string $descriptions): string => '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">' . $descriptions . '</rdf:RDF>';
		self::assertSame([true, false, false], [
			TFewPropertiesXMP::parse($rdf($top)) instanceof TXMP,
			TFewPropertiesXMP::parse($rdf($top . '<rdf:Description rdf:about="" xmlns:b="urn:b" b:one="1"/>')),
			TFewPropertiesXMP::parse($rdf($field)),
		]);
		// The items of a list are numbered, and as many as the packet holds are read.
		$items = '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:subject><rdf:Bag>' . str_repeat('<rdf:li>k</rdf:li>', $most + 1) . '</rdf:Bag></dc:subject></rdf:Description>';
		self::assertCount($most + 1, TFewPropertiesXMP::parse($rdf($items))->getKeywords());
		self::assertGreaterThanOrEqual(2 * TXMP::MaxAttributes, TXMP::MaxProperties, 'two descriptions full of attributes are read');
	}

	public function testTheNamespacesAndNamesXmlKeepsForItselfAreRefusedBeforeAnythingIsChanged()
	{
		// The asserts let through what the XML library then refused, with an exception of
		// its own and after the old value had been removed.
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'source', 'the value that was there');
		$xmp->setTitle('a title');
		$before = $xmp->toXml();
		$refused = static function (callable $edit) use ($xmp, $before): void {
			try {
				$edit();
				self::fail('nothing was refused');
			} catch (TInvalidDataValueException $e) {
				self::assertSame($before, $xmp->toXml(), $e->getMessage());
			}
		};
		foreach ([TXMP::NS_XML, TXMP::NS_XMLNS] as $reserved) {
			$refused(fn () => $xmp->setProperty($reserved, 'source', 'a new value'));
			$refused(fn () => $xmp->setLangAlt($reserved, 'title', ['x-default' => 'a new title']));
			$refused(fn () => $xmp->registerNamespace($reserved, 'mine'));
		}
		$refused(fn () => $xmp->registerNamespace(TXMP::NS_RDF, 'r'));
		$refused(fn () => $xmp->registerNamespace(TXMP::NS_X, 'meta'));
		foreach (['xmlns', 'xml', 'XMLthing', 'rdf', 'x', 'exif'] as $prefix) {
			$refused(fn () => $xmp->registerNamespace('urn:mine', $prefix));
		}
		$refused(fn () => $xmp->registerNamespace(TXMP::NS_DC, 'exif'));
		// A letter to the pattern, and no letter of a name to the XML library.
		foreach (["\u{AA}", "a\u{B2}"] as $name) {
			$refused(fn () => $xmp->setProperty(TXMP::NS_DC, $name, 'a new value'));
			$refused(fn () => $xmp->setProperty(TXMP::NS_DC, 'source', [$name => 'a field']));
			$refused(fn () => $xmp->setLangAlt(TXMP::NS_DC, $name, ['x-default' => 'a new title']));
			$refused(fn () => $xmp->registerNamespace('urn:mine', $name));
		}

		// What is not reserved is taken as before: a prefix of the caller's, the same one
		// again, another for a namespace this class knows, a name in another script.
		$xmp->registerNamespace('urn:mine', 'mine');
		$xmp->registerNamespace('urn:mine', 'mine');
		$xmp->registerNamespace(TXMP::NS_DC, 'dublin');
		$xmp->setProperty('urn:mine', "\u{4E2D}\u{6587}", 'a value');
		$xmp->setProperty(TXMP::NS_DC, 'source', 'a new value');
		$round = TXMP::parse($xmp->toPacketText());
		self::assertSame('a value', $round->getProperty('urn:mine', "\u{4E2D}\u{6587}"));
		self::assertSame('a new value', $round->getProperty(TXMP::NS_DC, 'source'));
		self::assertStringContainsString('<dublin:source ', $xmp->toXml());
	}

	public function testAPropertyThatIsKeptIsHeldToWhatItIsDefinedToHold()
	{
		// Kept by its name alone, a property that describes the picture was a place for
		// any text to outlast a scrub of everything.
		$sound = '<tiff:Orientation>1</tiff:Orientation><exif:FNumber>28/10</exif:FNumber><exif:ExposureBiasValue> -1/3 </exif:ExposureBiasValue>'
			. '<exif:ISOSpeedRatings><rdf:Seq><rdf:li>100</rdf:li></rdf:Seq></exif:ISOSpeedRatings>'
			. '<exif:Flash rdf:parseType="Resource"><exif:Fired>False</exif:Fired><exif:Mode>2</exif:Mode></exif:Flash>'
			. '<exif:OECF><rdf:Description exif:Columns="2" exif:Rows="1"><exif:Values><rdf:Seq><rdf:li>1/2</rdf:li><rdf:li>.5</rdf:li></rdf:Seq></exif:Values></rdf:Description></exif:OECF>'
			. '<exif:NativeDigest>256,257,258;0123456789ABCDEF0123456789abcdef</exif:NativeDigest>'
			. '<photoshop:LegacyIPTCDigest>0123456789ABCDEF0123456789ABCDEF</photoshop:LegacyIPTCDigest>'
			. '<photoshop:ICCProfile>sRGB IEC61966-2.1</photoshop:ICCProfile><dc:format>image/jpeg</dc:format>'
			. '<crs:WhiteBalance>As Shot</crs:WhiteBalance><crs:Exposure2012>+0.35</crs:Exposure2012><crs:HasSettings>True</crs:HasSettings>'
			. '<crs:ToneCurvePV2012><rdf:Seq><rdf:li>0, 0</rdf:li><rdf:li>255, 255</rdf:li></rdf:Seq></crs:ToneCurvePV2012>'
			. '<crs:PaintBasedCorrections><rdf:Seq><rdf:li rdf:parseType="Resource"><crs:What>Correction</crs:What><crs:CorrectionAmount>1.0</crs:CorrectionAmount>'
			. '<crs:CorrectionMasks><rdf:Seq><rdf:li crs:What="Mask/Paint" crs:MaskValue="1"><crs:Dabs><rdf:Seq><rdf:li>d 0.5 0.25</rdf:li><rdf:li>1e-3 2.5E+2</rdf:li></rdf:Seq></crs:Dabs></rdf:li></rdf:Seq></crs:CorrectionMasks>'
			. '</rdf:li></rdf:Seq></crs:PaintBasedCorrections><crs:Version></crs:Version>';
		$xmp = TXMP::parse(self::packetHolding($sound, ' tiff:ImageWidth="640" crs:ToneCurveName2012="Linear"'));
		self::assertSame([], $xmp->getUnreadData());
		self::assertSame(0, $xmp->clearPrivateData());
		self::assertCount(18, $xmp->getProperties());

		// One at a time: each is the only thing wrong with its packet.
		$overfull = [
			'free text where a number belongs' => '<tiff:Orientation>SECRET</tiff:Orientation>',
			'a word of another property' => '<tiff:Orientation>As Shot</tiff:Orientation>',
			'a word no definition lists' => '<crs:WhiteBalance>SECRET</crs:WhiteBalance>',
			'a format that is no format this library knows' => '<dc:format>SECRET/secret</dc:format>',
			'more numbers than any setting has' => '<crs:ToneCurvePV2012>' . str_repeat('1 ', 600) . '</crs:ToneCurvePV2012>',
			'a field of another vocabulary' => '<exif:Flash rdf:parseType="Resource"><q:note xmlns:q="urn:q">SECRET</q:note></exif:Flash>',
			'a field its own vocabulary does not define' => '<exif:Flash rdf:parseType="Resource"><exif:Names>SECRET</exif:Names></exif:Flash>',
			'an attribute of another vocabulary' => '<exif:Flash q:note="SECRET" xmlns:q="urn:q"/>',
			'an attribute in no vocabulary' => '<exif:Flash note="SECRET"/>',
			'text in a field given as an attribute' => '<exif:Flash exif:Fired="SECRET"/>',
			'a resource named in place of a value' => '<exif:FNumber rdf:resource="urn:SECRET"/>',
			'a node given a name' => '<exif:Flash rdf:parseType="Resource" rdf:nodeID="SECRET"><exif:Fired>True</exif:Fired></exif:Flash>',
			'a parse type that is not a structure' => '<exif:FNumber rdf:parseType="Literal">1</exif:FNumber>',
			'a language' => '<photoshop:ColorMode xml:lang="x-SECRET">3</photoshop:ColorMode>',
			'text beside the fields of a structure' => '<exif:Flash rdf:parseType="Resource">SECRET<exif:Fired>True</exif:Fired></exif:Flash>',
			'text in an item of a list' => '<exif:ISOSpeedRatings><rdf:Seq><rdf:li>SECRET</rdf:li></rdf:Seq></exif:ISOSpeedRatings>',
			'an element RDF does not build values of' => '<exif:ISOSpeedRatings><rdf:SECRET><rdf:li>100</rdf:li></rdf:SECRET></exif:ISOSpeedRatings>',
			'text in a section the parser does not read as markup' => '<exif:FNumber><![CDATA[SECRET]]></exif:FNumber>',
		];
		foreach ($overfull as $what => $property) {
			$xmp = TXMP::parse(self::packetHolding($property . '<exif:ExposureTime>1/60</exif:ExposureTime><photoshop:City>a city</photoshop:City>'));
			self::assertSame(
				['properties holding more than they are defined to' => '1 of the properties that describe the picture: text, fields or markup their definition has no place for'],
				$xmp->getUnreadData(),
				$what
			);
			self::assertSame(1, $xmp->clearPrivateData(TPrivacyCategory::Location), $what);
			self::assertCount(1, $xmp->getUnreadData(), "$what: another category leaves it");
			self::assertSame(1, $xmp->clearPrivateData(TPrivacyCategory::UnknownBlock), $what);
			self::assertStringNotContainsString('SECRET', $xmp->toXml(), $what);
			self::assertStringNotContainsString('As Shot', $xmp->toXml(), $what);
			self::assertSame('1/60', $xmp->getProperty(TXMP::NS_EXIF, 'ExposureTime'));
			self::assertSame([], $xmp->getUnreadData());
			self::assertSame(0, $xmp->clearPrivateData(), $what);
		}

		// In the attribute form, and stated in two descriptions of which one is sound.
		$xmp = TXMP::parse('<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:tiff="http://ns.adobe.com/tiff/1.0/">'
			. '<rdf:Description rdf:about="" tiff:Orientation="SECRET" tiff:ImageWidth="640"/><rdf:Description rdf:about="" tiff:Orientation="1"/></rdf:RDF>');
		self::assertCount(1, $xmp->getUnreadData());
		self::assertSame(1, $xmp->clearPrivateData());
		self::assertSame(['tiff:ImageWidth' => '640', 'tiff:Orientation' => '1'], $xmp->getProperties());

		// What a category removes is still found inside one, and removed by that category
		// whether the property around it is sound or not.
		foreach (['', '<exif:Names>SECRET</exif:Names>'] as $unsound) {
			$xmp = TXMP::parse(self::packetHolding('<crs:Look rdf:parseType="Resource"><crs:Name>a look</crs:Name><crs:UUID>0123</crs:UUID><crs:Amount>1.0</crs:Amount>'
				. '<crs:Parameters crs:CameraProfile="a camera"><rdf:Description><crs:LensProfileName>a lens</crs:LensProfileName><crs:Exposure2012>+0.35</crs:Exposure2012></rdf:Description></crs:Parameters>'
				. $unsound . '</crs:Look>'));
			self::assertSame($unsound === '' ? [] : ['properties holding more than they are defined to'], array_keys($xmp->getUnreadData()));
			self::assertSame(2, $xmp->clearPrivateData(TPrivacyCategory::CameraModel));
			self::assertStringNotContainsString('a camera', $xmp->toXml());
			self::assertStringNotContainsString('a lens', $xmp->toXml());
			self::assertStringContainsString('a look', $xmp->toXml());
			self::assertSame(1, $xmp->clearPrivateData(TPrivacyCategory::Description));
			self::assertSame(1, $xmp->clearPrivateData(TPrivacyCategory::SerialNumber));
			self::assertSame($unsound === '' ? 0 : 1, $xmp->clearPrivateData());
			self::assertSame($unsound === '' ? '+0.35' : null, $xmp->getProperty(TXMP::NS_CRS, 'Look')['Parameters']['Exposure2012'] ?? null);
		}
	}

	public function testAScrubLeavesNoMarkupThatSaysNothingOfThePicture()
	{
		// Text of the writer's choosing in places no property accounts for: the two
		// instructions that wrap the packet, an instruction named like them inside it, a
		// namespace declared and used by nothing, a prefix, an element around rdf:RDF, the
		// language and the base of a description.
		$text = "<?xpacket begin=\"\u{FEFF}\" id=\"W5M0MpCehiHzreSzNTczkc9d\" owner=\"SECRET-begin\"?>\n"
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/" x:xmptk="A toolkit 1.0"><?xpacket SECRET-in-meta?><SECRET-wrapper><x:other><x:xmpmeta>'
			. '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><?xpacket SECRET-in-rdf?>'
			. '<rdf:Description rdf:about="" xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:hid="urn:SECRET-declared"'
			. ' xmlns:stEvt="http://ns.adobe.com/xap/1.0/sType/ResourceEvent#" xml:lang="x-SECRET-lang" xml:base="urn:SECRET-base">'
			. '<?xpacket SECRET-in-description?><exif:ExposureTime>1/60</exif:ExposureTime>'
			. '<SECRET-prefix:Orientation xmlns:SECRET-prefix="http://ns.adobe.com/tiff/1.0/">1</SECRET-prefix:Orientation>'
			. '<dc:creator><rdf:Seq><rdf:li xmlns:SECRET-deep="urn:deep" xml:lang="en">a creator<!-- kept with it --><bare plain="yes" v:of="theirs" xmlns:v="urn:vendor">text</bare><w:also xmlns:w="urn:other"/></rdf:li></rdf:Seq></dc:creator>'
			. '</rdf:Description></rdf:RDF></x:xmpmeta></x:other></SECRET-wrapper></x:xmpmeta>' . str_repeat(' ', 300) . '<?xpacket end="w" SECRET-end?>';
		$xmp = TXMP::parse($text);
		// Two wrapping instructions, three inside, the language and the base; three
		// elements around rdf:RDF, the namespace nothing uses, the one under a prefix that
		// is not its own and the one declared for nothing where the creator is.
		self::assertSame(['properties of unknown purpose' => '13 items: properties this library does not know, or markup that is no property'], $xmp->getUnreadData());
		self::assertSame(299, $xmp->getPacketPadding(), 'one of the three hundred being the end of the line');

		// Another category leaves all of it, and says so.
		self::assertSame(0, $xmp->clearPrivateData(TPrivacyCategory::Location));
		self::assertStringContainsString('SECRET-wrapper', $xmp->toXml());

		// Asked for, it goes, and the packet is written afresh around what it holds.
		$xmp->registerNamespace('urn:registered', 'ns1');
		$before = strlen($xmp->toXml());
		self::assertSame(13, $xmp->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $xmp->toPacketText();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringStartsWith("<?xpacket begin=\"\u{FEFF}\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n<x:xmpmeta xmlns:x=\"adobe:ns:meta/\" x:xmptk=\"A toolkit 1.0\"><rdf:RDF ", $out);
		self::assertStringEndsWith('<?xpacket end="w"?>', $out);
		self::assertStringContainsString('<tiff:Orientation>1</tiff:Orientation>', $out, 'under the prefix that is its own');
		// What another category removes is written as it was, a namespace this class does
		// not know under a numbered prefix that is no one else's.
		self::assertStringContainsString('<rdf:li xml:lang="en">a creator<!-- kept with it --><bare plain="yes" ns2:of="theirs">text</bare><ns3:also/></rdf:li>', $out);
		self::assertSame(1, substr_count($out, 'xmlns:exif='), 'each namespace declared once');
		self::assertSame(0, substr_count($out, 'stEvt'), 'and only those in use');
		self::assertSame(299 - max(0, strlen($xmp->toXml()) - $before), $xmp->getPacketPadding(), 'the padding gives up what the packet grew by');
		$round = TXMP::parse($out);
		self::assertSame(['exif:ExposureTime' => '1/60', 'tiff:Orientation' => '1', 'dc:creator' => ['a creator']], array_map(fn ($value) => is_array($value) ? ['a creator'] : $value, $round->getProperties()));
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($out, $round->toPacketText(), 'a second scrub changes nothing');
		self::assertSame(2, $round->clearPrivateData(), 'the creator, with the two namespaces only it used, and the toolkit');
		self::assertSame(0, $round->clearPrivateData());

		// Everything at once: what was declared where the creator was goes with it.
		$xmp = TXMP::parse($text);
		self::assertSame(13 + 2, $xmp->clearPrivateData(), 'what was reported, the creator and the toolkit');
		self::assertSame('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:tiff="http://ns.adobe.com/tiff/1.0/">'
			. '<rdf:Description rdf:about=""><exif:ExposureTime>1/60</exif:ExposureTime><tiff:Orientation>1</tiff:Orientation></rdf:Description></rdf:RDF></x:xmpmeta>', $xmp->toXml());
		self::assertSame(0, TXMP::parse($xmp->toPacketText())->clearPrivateData());

		// A packet with no wrapper element is as sound as one with it, and a packet that
		// needs nothing is not written afresh: it keeps the padding and the layout it had.
		$bare = '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:dc="http://purl.org/dc/elements/1.1/" rdf:about="" exif:FNumber="28/10"/></rdf:RDF>';
		$xmp = TXMP::parse($bare);
		self::assertSame([], $xmp->getUnreadData());
		self::assertSame(0, $xmp->clearPrivateData());
		self::assertSame($bare, $xmp->toXml());
		// The wrapping instructions with the quotes of another writer, and a read-only end.
		$xmp = TXMP::parse("<?xpacket begin='' id='W5M0MpCehiHzreSzNTczkc9d' ?>" . $bare . "<?xpacket end='r'?>");
		self::assertSame([], $xmp->getUnreadData());
		self::assertFalse($xmp->getIsWritable());
		// A packet longer for being written afresh, with no padding to give up.
		$xmp = TXMP::parse(str_replace(['xmlns:exif', 'exif:FNumber'], ['xmlns:e', 'e:FNumber'], $bare));
		self::assertSame(1, $xmp->clearPrivateData());
		self::assertSame(0, $xmp->getPacketPadding());
		self::assertSame('28/10', $xmp->getProperty(TXMP::NS_EXIF, 'FNumber'));
	}

	public function testAPacketOfManyNamespacesIsWrittenAfreshInTimeToTheirNumber()
	{
		// Written afresh, each namespace with no prefix of its own was numbered by
		// searching the prefixes taken, and all were declared on one element that the XML
		// library then searched for each element written under it: 8,000 took a second.
		// Past the first few, a namespace is declared on the element that uses it, and the
		// prefixes taken are a set.
		$fields = implode('', array_map(static fn (int $i): string => "<a:a xmlns:a=\"urn:$i\"/>", range(1, 12)));
		$packet = self::packetHolding('<dc:title><rdf:Description>' . $fields . '</rdf:Description></dc:title>', ' xmlns:zz="urn:zz"');
		$written = static function (TFewSharedXMP $xmp): array {
			$xmp->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::Description);
			$text = $xmp->toPacketText();
			preg_match_all('/<(?![\/?!])([^\s>]+)[^>]*>/', $text, $tags, PREG_SET_ORDER);
			$declared = [];
			foreach ($tags as [$tag, $name]) {
				preg_match_all('/xmlns:([^=]+)="([^"]*)"/', $tag, $pairs);
				$declared[] = [$name, array_combine($pairs[1], $pairs[2])];
			}
			return $declared;
		};
		$declared = $written(TFewSharedXMP::parse($packet));
		$rdf = array_values(array_filter($declared, static fn (array $tag): bool => $tag[0] === 'rdf:RDF'))[0][1];
		$others = array_filter($declared, static fn (array $tag): bool => $tag[0] !== 'rdf:RDF');
		// rdf:RDF declares the namespaces this class knows and four numbered ones; the
		// wrapper declares its own, and each of the other eight is declared where it is used.
		self::assertSame(
			[['rdf' => TXMP::NS_RDF, 'dc' => TXMP::NS_DC], 4, 1, 9],
			[array_diff($rdf, array_map(static fn (int $i): string => "urn:$i", range(1, 12))), count($rdf) - 2, max(array_map(static fn (array $tag): int => count($tag[1]), $others)), count(array_filter($others, static fn (array $tag): bool => $tag[1] !== []))]
		);

		// The prefixes a caller registered are taken, and the numbering goes on past them.
		$xmp = TFewSharedXMP::parse($packet);
		foreach (range(1, 50) as $i) {
			$xmp->registerNamespace("urn:registered:$i", "ns$i");
		}
		$prefixes = array_merge(...array_map(static fn (array $tag): array => array_keys($tag[1]), $written($xmp)));
		self::assertSame(array_map(static fn (int $i): string => "ns$i", range(51, 62)), array_values(preg_grep('/^ns\d+$/', $prefixes)));
	}

	/** Returns a packet of an exact length in bytes, as it is stored: a prefix, then text that begins with the bytes given. */
	private static function packetOfLength(int $length, string $prefix = '', string $text = ''): string
	{
		$shell = strlen($prefix . self::packetHolding('<dc:source>' . $text . '</dc:source>'));
		return $prefix . self::packetHolding('<dc:source>' . $text . str_repeat('e', $length - $shell) . '</dc:source>');
	}

	/** Returns a JPEG of one pixel around the segments given, made by hand. */
	private static function jpegAround(string ...$payloads): string
	{
		$segments = '';
		foreach ($payloads as $payload) {
			$segments .= "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
		}
		return "\xFF\xD8" . $segments
			. "\xFF\xDB" . pack('n', 67) . "\0" . str_repeat("\x01", 64)
			. "\xFF\xC0" . pack('nCnnC', 11, 8, 1, 1, 1) . "\x01\x11\x00"
			. "\xFF\xDA" . pack('nC', 8, 1) . "\x01\x00\x00\x3F\x00" . "\x00\xFF\xD9";
	}

	public function testAPacketIsOpenedOnlyWhereTheBudgetHasRoomForWhatItGrowsBy()
	{
		// A packet in Latin-1 or UTF-16 is rewritten as UTF-8, and was rewritten uncounted:
		// a file under the file ceiling ran the process out of memory, which nothing
		// catches.  What a packet grows by is now paid for out of the one budget, beside
		// the bytes held, before any of it is rewritten.
		$this->pinBudget(40000);   // which holds 10,000 bytes of file
		$latin = '<?xml version="1.0" encoding="ISO-8859-1"?>';
		$high = static fn (int $bytes): string => str_repeat("\xE9", $bytes);

		// UTF-8 is as long as it is, and is opened wherever a file of its length is.
		self::assertTrue(TXMP::allowsOpening(self::packetOfLength(10000)));
		self::assertFalse(TXMP::allowsOpening(self::packetOfLength(10001)));
		self::assertFalse(TXMP::parse(self::packetOfLength(10001)));
		self::assertTrue(TXMP::allowsOpening(self::packetOfLength(10000, '<?xml version="1.0" encoding="UTF-8"?>', str_repeat("\u{E9}", 3000))), 'bytes over 127 that are UTF-8 already');
		self::assertTrue(TXMP::allowsOpening(self::packetOfLength(10000, '<?xml version="1.0" ', $high(3000))), 'a declaration that is none says nothing of the bytes');
		self::assertFalse(TXMP::parse(self::packetOfLength(10000, '<?xml version="1.0" ', $high(3000))), 'and the text is no packet');

		// Latin-1 grows by a byte for each byte over 127, at four bytes of budget a byte:
		// 6,000 bytes of file leave room for 4,000 of them.
		$fits = self::packetOfLength(6000, $latin, $high(4000));
		$over = self::packetOfLength(6000, $latin, $high(4001));
		self::assertTrue(TXMP::allowsOpening($fits));
		self::assertFalse(TXMP::allowsOpening($over));
		TOpenXMP::$normalized = 0;
		self::assertFalse(TOpenXMP::parse($over));
		self::assertSame(0, TOpenXMP::$normalized, 'refused before any of it is rewritten');
		$xmp = TOpenXMP::parse($fits);
		self::assertSame(1, TOpenXMP::$normalized);
		self::assertSame(4000, substr_count($xmp->getProperty(TXMP::NS_DC, 'source'), "\u{E9}"), 'and read as the characters it holds');
		// The bytes of a byte order mark are bytes over 127 like any others.
		self::assertTrue(TXMP::allowsOpening(self::packetOfLength(6000, "\xEF\xBB\xBF" . $latin, $high(3997))));
		self::assertFalse(TXMP::allowsOpening(self::packetOfLength(6000, "\xEF\xBB\xBF" . $latin, $high(3998))));

		// A packet is opened beside the bytes it was read out of, and never beside fewer
		// than its own.
		self::assertTrue(TXMP::allowsOpening($fits, 6000));
		self::assertTrue(TXMP::allowsOpening($fits, 100));
		self::assertFalse(TXMP::allowsOpening($fits, 6001));
		self::assertNotFalse(TXMP::parse($fits, 6000));
		self::assertFalse(TXMP::parse($fits, 6001));

		// UTF-16 is taken to be of the characters that grow, a byte for every two it has;
		// UTF-32 never grows.
		$sixteen = "\xFE\xFF" . self::encodeUnits(self::packetOfLength(3332), 'n');
		self::assertSame(6666, strlen($sixteen));
		self::assertTrue(TXMP::allowsOpening($sixteen));
		self::assertNotFalse(TXMP::parse($sixteen));
		self::assertFalse(TXMP::allowsOpening($sixteen . "\0\0"));
		self::assertFalse(TXMP::parse($sixteen . "\0\0"));
		$thirtyTwo = "\x00\x00\xFE\xFF" . self::encodeUnits(self::packetOfLength(2499), 'N');
		self::assertTrue(TXMP::allowsOpening($thirtyTwo));
		self::assertFalse(TXMP::allowsOpening($thirtyTwo . "\0\0\0\0"), 'longer than a file may be');

		// The reckoning itself: the bytes held are paid for first, and the cost out of
		// what is left; a length or a cost that no budget pays for overflows nothing.
		self::assertTrue(TImageFile::allowsCost(0, 10000));
		self::assertFalse(TImageFile::allowsCost(0, 10001));
		self::assertFalse(TImageFile::allowsCost(1, 10000));
		self::assertTrue(TImageFile::allowsCost(40000));
		self::assertFalse(TImageFile::allowsCost(40001));
		self::assertFalse(TImageFile::allowsCost(0, PHP_INT_MAX));
		self::assertFalse(TImageFile::allowsCost(PHP_INT_MAX, 1));

		// A caller who set the file ceiling has answered for the bytes held, and only the
		// growth is held to the budget.
		TImageFile::setMaxFileSize(1 << 20);
		self::assertTrue(TXMP::allowsOpening(self::packetOfLength(20000)));
		self::assertTrue(TXMP::allowsOpening(self::packetOfLength(12000, $latin, $high(10000))));
		self::assertFalse(TXMP::allowsOpening(self::packetOfLength(12000, $latin, $high(10001))));
		TImageFile::setMaxFileSize(null);

		// And a process with no memory limit has no budget: every packet is opened.
		TImageFile::setMemoryBudget(null);
		self::assertTrue(TXMP::allowsOpening(self::packetOfLength(12000, $latin, $high(10001))));
		self::assertTrue(TImageFile::allowsCost(PHP_INT_MAX, PHP_INT_MAX));
	}

	public function testAPacketThatIsNotOpenedIsReportedAndRemovedAsACarrierNotRead()
	{
		// The file is under the file ceiling either way: what differs is what its packet
		// grows by.  One that is not opened is a carrier that was not read -- reported as
		// that, left by a scrub of a category, removed by one of what is unread.
		$latin = '<?xml version="1.0" encoding="ISO-8859-1"?>';
		$grows = self::packetOfLength(3000, $latin, str_repeat("\xE9", 2500));
		$hardly = self::packetOfLength(3000, $latin, str_repeat("\xE9", 100));
		$file = ContainerFixtures::jxl(ContainerFixtures::box('xml ', $grows));
		$this->pinBudget(4 * strlen($file) + 4 * 1000);

		$opened = TImageFile::fromString(ContainerFixtures::jxl(ContainerFixtures::box('xml ', $hardly)));
		self::assertNotNull($opened->getXMP());
		self::assertSame([], $opened->getUnreadData());

		$jxl = TImageFile::fromString($file);
		self::assertNull($jxl->getXMP());
		self::assertSame($grows, $jxl->getXmpText());
		self::assertSame(['XMP packet not read' => '3000 bytes of a packet the memory budget has no room to open'], $jxl->getUnreadData());
		self::assertSame(0, $jxl->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnreadCarrier));
		self::assertSame($grows, $jxl->getXmpText());
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertNull($jxl->getXmpText());
		self::assertStringNotContainsString("\xE9\xE9", $jxl->toBinary());

		// A JPEG's extension is opened beside the file as well: one that would grow past
		// the budget is not read, stays the segments it is and is reported as those.
		$main = TJPEG::XMP_IDENTIFIER . self::packetHolding('', ' xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="%s"');
		$jpeg = static function (string $extension) use ($main): string {
			$digest = strtoupper(md5($extension));
			return self::jpegAround(sprintf($main, $digest), TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('N2', strlen($extension), 0) . $extension);
		};
		$this->pinBudget(4 * strlen($jpeg($grows)) + 4 * 1000);
		$merged = TImageFile::fromString($jpeg($hardly));
		self::assertSame(100, substr_count($merged->getXMP()->getProperty(TXMP::NS_DC, 'source'), "\u{E9}"));
		self::assertSame([], $merged->getUnreadData());
		$left = TImageFile::fromString($jpeg($grows));
		self::assertNull($left->getXMP()->getProperty(TXMP::NS_DC, 'source'));
		self::assertSame(['XMP segments not read'], array_keys($left->getUnreadData()));
		self::assertSame(bin2hex($jpeg($grows)), bin2hex($left->toBinary()), 'written back as it was read');
		self::assertSame(1, $left->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString("\xE9\xE9", $left->toBinary());

		// The caller who answers for the bytes has the same file opened.
		TImageFile::setMaxFileSize(1 << 20);
		self::assertNotNull(TImageFile::fromString($file)->getXMP());
	}

	public function testThePaddingOfAPacketIsMeasuredWhereverItsTrailerLies()
	{
		$body = self::packetHolding('<dc:source>kept</dc:source>');
		// A trailer with nothing before it, and one with nothing but white space before it.
		$first = TXMP::parse('<?xpacket end="w"?>' . $body);
		self::assertSame(0, $first->getPacketPadding());
		self::assertTrue($first->getIsWritable());
		$spaced = TXMP::parse("  \n" . '<?xpacket end="r"?>' . $body);
		self::assertSame(2, $spaced->getPacketPadding());
		self::assertFalse($spaced->getIsWritable());
		self::assertSame('kept', $spaced->getProperty(TXMP::NS_DC, 'source'));
		self::assertSame([3, 0, 70000], [TOpenXMP::spaceBefore("ab \n\t", 5), TOpenXMP::spaceBefore('ab', 2), TOpenXMP::spaceBefore('a' . str_repeat(' ', 70000), 70001)]);
	}

	public function testANamespaceIsWrittenAsItWasRead()
	{
		// The XML library writes the text of an element and the value of an attribute
		// escaped, and a namespace declaration as it holds it: a packet that declared
		// `urn:&lt;x&gt;` was written back with `urn:<x>` by a scrub of anything, and
		// nothing read it again -- the creator and the rest with it.
		$text = self::packetHolding(
			'<a:p>kept</a:p><q:p>quoted</q:p><g:p>greater</g:p><!-- a < b --><?vendor a < b?><dc:source><![CDATA[a < b]]></dc:source>',
			' xmlns:a="urn:&lt;x&gt;" xmlns:q="urn:&quot;q&apos;" xmlns:g="urn:a&gt;b" exif:GPSLatitude="48,51.5N"',
		);
		$xmp = TXMP::parse($text);
		self::assertSame('kept', $xmp->getProperty('urn:<x>', 'p'));
		self::assertSame(1, $xmp->clearPrivateData(TPrivacyCategory::Location));
		$out = $xmp->toPacketText();
		$round = TXMP::parse($out);
		self::assertNotFalse($round, 'the packet reads again');
		self::assertSame(['kept', 'quoted', 'greater', 'a < b'], [$round->getProperty('urn:<x>', 'p'), $round->getProperty('urn:"q\'', 'p'), $round->getProperty('urn:a>b', 'p'), $round->getProperty(TXMP::NS_DC, 'source')]);
		self::assertStringContainsString('<!-- a < b --><?vendor a < b?>', $out, 'a comment and an instruction are not declarations');
		self::assertStringContainsString('<![CDATA[a < b]]>', $out);
		self::assertSame($out, $round->toPacketText(), 'and is written the same again');
		self::assertNotFalse(TXMP::parse($xmp->toXml()), 'the body alone as well');

		// An ampersand is read by that library as the reference it was written as: whatever
		// it is read as, it is that again after a write.
		$amp = TXMP::parse(self::packetHolding('<m:p>kept</m:p>', ' xmlns:m="urn:a&amp;b"'));
		$again = TXMP::parse($amp->toPacketText());
		self::assertNotFalse($again);
		self::assertSame([$amp->toXml(), ['kept']], [$again->toXml(), array_values($again->getProperties())]);

		// A namespace that reaches a packet through a setter is written the same way, or
		// is refused before anything is changed where it would not be read back.
		foreach (['urn:<x>' => true, 'urn:a>b' => true, 'urn:"q\'' => true, 'urn:a&b' => false, 'urn:a&amp;b' => false, 'urn:a&#38;b' => false] as $namespace => $always) {
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_DC, 'source', 'there before');
			$before = $xmp->toXml();
			try {
				$xmp->setProperty($namespace, 'p', 'a value');
			} catch (TInvalidDataValueException $e) {
				self::assertFalse($always, $namespace);
				self::assertSame($before, $xmp->toXml(), $namespace);
				continue;
			}
			$round = TXMP::parse($xmp->toPacketText());
			self::assertNotFalse($round, $namespace);
			self::assertSame('a value', $round->getProperty($namespace, 'p'), $namespace);
		}

		// The same with a library that stands in for one: a declaration that does not
		// read back, and one that reads back as another namespace, are refused.
		$stand = TMisreadXMP::blank();
		$stand->setProperty('urn:one', 'p', 'a value');
		$before = $stand->toXml();
		foreach (['unreadable' => 'urn:mine', 'another' => 'urn:one', 'nothing reads' => TXMP::NS_DC] as $mode => $namespace) {
			TMisreadXMP::$mode = $mode;
			try {
				$stand->setProperty($namespace, 'q', 'a value');
				self::fail("$mode: nothing was refused");
			} catch (TInvalidDataValueException $e) {
				TMisreadXMP::$mode = '';
				self::assertSame($before, $stand->toXml(), $mode);
			}
		}

		// What is handed back is read first.  Where it does not read, its declarations are
		// escaped and it is read again; and a packet that still does not read is not
		// written, since a file given it holds metadata nothing can open.
		$stand->setProperty(TXMP::NS_DC, 'source', 'needs-escaping');
		TMisreadXMP::$mode = 'escape';
		self::assertStringContainsString('<dc:source>escaped</dc:source>', $stand->toXml());
		self::assertStringContainsString('<dc:source>escaped</dc:source>', $stand->toPacketText());
		TMisreadXMP::$mode = '';
		foreach (['toXml', 'toPacketText'] as $write) {
			try {
				$stand->$write();
				self::fail("$write handed back text that does not read");
			} catch (TIOException $e) {
				self::assertSame('xmp_packet_unreadable', $e->getErrorCode());
			}
		}
		// The text is gone through by its ends and not by a pattern, so no limit a pattern
		// library sets on its work stops it: under one, the packet that read was no text.
		$limit = [ini_set('pcre.jit', '0'), ini_set('pcre.backtrack_limit', '1')];
		$escaped = TOpenXMP::escaped('<a:p xmlns:a="urn:<x>"><!-- a < b --></a:p>');
		ini_set('pcre.backtrack_limit', (string) $limit[1]);
		if ($limit[0] !== false) {
			ini_set('pcre.jit', (string) $limit[0]);
		}
		self::assertSame(['<a:p xmlns:a="urn:&lt;x>"><!-- a < b --></a:p>', true], [$escaped, TOpenXMP::readable($escaped)]);
	}


	public function testALongCommentDoesNotStopTheEscapingOfTheDeclarations()
	{
		// The declarations were found with one expression that went through a comment a
		// character at a time, and gave up at PHP's backtracking limit: a packet with a
		// comment of a million bytes, a namespace holding '<' and a place could not be
		// written once the place was scrubbed.
		$text = self::packetHolding('<!--' . str_repeat('a', 1100000) . '--><a:p>kept</a:p>', ' xmlns:a="urn:&lt;x&gt;" exif:GPSLatitude="59,54N"');
		$xmp = TXMP::parse($text);
		self::assertSame(1, $xmp->clearPrivateData(TPrivacyCategory::Location));
		$round = TXMP::parse($xmp->toPacketText());
		self::assertSame(['kept', null], [$round->getProperty('urn:<x>', 'p'), $round->getProperty(TXMP::NS_EXIF, 'GPSLatitude')]);
		// Only the values in a start tag are escaped: a section, an instruction, an
		// unended comment and a tag that is not ended are written as they were.
		foreach (['<a b="<"/>', '<![CDATA[ xmlns:a="<" ]]>', '<?p xmlns:a="<"?>', '<!-- xmlns:a="<"', '<a xmlns:b="<', '<a xmlns:b=\'<\'>', '<a/>', '<a xmlns:b="<" <c>'] as $xml) {
			$escaped[] = TOpenXMP::escaped($xml);
		}
		self::assertSame(['<a b="&lt;"/>', '<![CDATA[ xmlns:a="<" ]]>', '<?p xmlns:a="<"?>', '<!-- xmlns:a="<"', '<a xmlns:b="<', '<a xmlns:b=\'&lt;\'>', '<a/>', '<a xmlns:b="<" <c>'], $escaped);
		self::assertFalse(TOpenXMP::readable(''), 'no text at all is not XML');
	}

	public function testAFieldOfAStructureIsRemovedByItsOwnCategoryWhereverItLies()
	{
		// The history of a document is an identifier's and goes whole as one; but the
		// program an event names is software and its time a time, and a scrub of either
		// left both in a property it had no reason to remove, and reported neither.
		$text = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:exif="http://ns.adobe.com/exif/1.0/"'
			. ' xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/"'
			. ' xmlns:stEvt="http://ns.adobe.com/xap/1.0/sType/ResourceEvent#" xmlns:stRef="http://ns.adobe.com/xap/1.0/sType/ResourceRef#"'
			. ' xmlns:v="http://vendor.example/ns/">'
			. '<xmpMM:History><rdf:Seq>'
			. '<rdf:li rdf:parseType="Resource"><stEvt:action>saved</stEvt:action><stEvt:when>2026-01-02T03:04:05Z</stEvt:when>'
			. '<stEvt:softwareAgent>An editor 1.0</stEvt:softwareAgent><stEvt:instanceID>xmp.iid:1</stEvt:instanceID></rdf:li>'
			. '<rdf:li stEvt:action="converted" stEvt:when="2026-01-03T03:04:05Z" stEvt:softwareAgent="Another editor" bare="plain" xml:lang="en"/>'
			. '</rdf:Seq></xmpMM:History>'
			. '<xmpMM:DerivedFrom rdf:parseType="Resource"><stRef:documentID>xmp.did:2</stRef:documentID>'
			. '<stRef:lastModifyDate>2026-01-04T00:00:00Z</stRef:lastModifyDate><stRef:filePath>/home/someone/a.psd</stRef:filePath></xmpMM:DerivedFrom>'
			. '<v:Custom rdf:parseType="Resource"><photoshop:City>a city</photoshop:City>'
			. '<dc:creator><rdf:Seq><rdf:li rdf:parseType="Resource"><photoshop:Country>a country</photoshop:Country></rdf:li></rdf:Seq></dc:creator>'
			. '<v:Own>its own</v:Own></v:Custom>'
			. '<exif:Flash rdf:parseType="Resource"><exif:Fired>True</exif:Fired>'
			. '<dc:rights rdf:parseType="Resource"><stEvt:when>2026-01-05T00:00:00Z</stEvt:when></dc:rights></exif:Flash>'
			. '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$all = ['An editor 1.0', 'Another editor', '2026-01-02', '2026-01-03', '2026-01-04', '2026-01-05', 'a.psd', 'a city', 'a country', 'xmp.iid:1', 'xmp.did:2', 'its own', 'saved', 'converted', '<dc:creator>', '<dc:rights '];
		$gone = static function (int $flags) use ($text, $all): array {
			$xmp = TXMP::parse($text);
			$count = $xmp->clearPrivateData($flags);
			$out = $xmp->toPacketText();
			return [$count, array_values(array_filter($all, static fn (string $value): bool => !str_contains($out, $value))), TXMP::parse($out)->clearPrivateData($flags)];
		};
		$history = ['An editor 1.0', 'Another editor', '2026-01-02', '2026-01-03', 'xmp.iid:1', 'saved', 'converted'];
		$derived = ['2026-01-04', 'a.psd', 'xmp.did:2'];
		self::assertSame([
			'software' => [2, ['An editor 1.0', 'Another editor'], 0],
			'time' => [4, ['2026-01-02', '2026-01-03', '2026-01-04', '2026-01-05'], 0],
			'description' => [1, ['a.psd'], 0],
			'place, in a property of no known purpose and in a creator there' => [2, ['a city', 'a country'], 0],
			'author, each with what it holds' => [2, ['2026-01-05', 'a country', '<dc:creator>', '<dc:rights '], 0],
			'identifiers: the history and the reference, each whole and each once' => [2, [...array_slice($history, 0, 4), '2026-01-04', 'a.psd', 'xmp.iid:1', 'xmp.did:2', 'saved', 'converted'], 0],
			'software with the history it lies in is the history' => [2, [...array_slice($history, 0, 4), '2026-01-04', 'a.psd', 'xmp.iid:1', 'xmp.did:2', 'saved', 'converted'], 0],
			'a time in an author\'s property with the author is the property' => [5, ['2026-01-02', '2026-01-03', '2026-01-04', '2026-01-05', 'a country', '<dc:creator>', '<dc:rights '], 0],
		], [
			'software' => $gone(TPrivacyCategory::Software),
			'time' => $gone(TPrivacyCategory::Timestamp),
			'description' => $gone(TPrivacyCategory::Description),
			'place, in a property of no known purpose and in a creator there' => $gone(TPrivacyCategory::Location),
			'author, each with what it holds' => $gone(TPrivacyCategory::Author),
			'identifiers: the history and the reference, each whole and each once' => $gone(TPrivacyCategory::SerialNumber),
			'software with the history it lies in is the history' => $gone(TPrivacyCategory::SerialNumber | TPrivacyCategory::Software),
			'a time in an author\'s property with the author is the property' => $gone(TPrivacyCategory::Author | TPrivacyCategory::Timestamp),
		]);
		// A field of no category of its own goes with what it lies in and not before, and
		// a field is not reported: the property is known, and so is what removes each.
		$xmp = TXMP::parse($text);
		self::assertSame(['properties of unknown purpose' => '1 item: properties this library does not know, or markup that is no property'], $xmp->getUnreadData());
		[$count, $removed] = $gone(TPrivacyCategory::UnknownBlock);
		self::assertSame(['a city', 'a country', 'its own', '<dc:creator>'], $removed);
		// Everything: each property once, however much of it another category would take.
		[$every, $removed, $second] = $gone(TPrivacyCategory::All);
		self::assertSame([$count + 3, $all, 0], [$every, $removed, $second], 'the unknown property, the history, the reference and the rights');
	}

	public function testEveryNameAddedToACategoryIsRemovedByThatCategoryAlone()
	{
		// The properties of video and of the newer Exif that were of no known purpose, or
		// were in no list at all, each under the one category that removes it.
		$added = [
			TPrivacyCategory::Location => [[TXMP::NS_DM, 'shotLocation']],
			TPrivacyCategory::Author => [[TXMP::NS_DM, 'artist'], [TXMP::NS_DM, 'composer'], [TXMP::NS_DM, 'director'], [TXMP::NS_DM, 'directorPhotography'],
				[TXMP::NS_DM, 'engineer'], [TXMP::NS_DM, 'client'], [TXMP::NS_DM, 'copyright'], [TXMP::NS_STVER, 'modifier']],
			TPrivacyCategory::Description => [[TXMP::NS_EXIFEX, 'ImageTitle'], [TXMP::NS_DM, 'logComment'], [TXMP::NS_DM, 'comment'], [TXMP::NS_DM, 'album'],
				[TXMP::NS_DM, 'genre'], [TXMP::NS_DM, 'scene'], [TXMP::NS_DM, 'shotName'], [TXMP::NS_DM, 'shotDay'], [TXMP::NS_DM, 'projectName'],
				[TXMP::NS_DM, 'projectRef'], [TXMP::NS_DM, 'tapeName'], [TXMP::NS_DM, 'altTapeName'], [TXMP::NS_DM, 'lyrics'], [TXMP::NS_DM, 'cameraLabel'],
				[TXMP::NS_DM, 'instrument'], [TXMP::NS_DM, 'absPeakAudioFilePath'], [TXMP::NS_DM, 'relativePeakAudioFilePath'],
				[TXMP::NS_STVER, 'comments'], [TXMP::NS_STREF, 'filePath']],
			TPrivacyCategory::CameraModel => [[TXMP::NS_DM, 'cameraModel']],
			TPrivacyCategory::SerialNumber => [[TXMP::NS_EXIFEX, 'ImageUniqueID'], [TXMP::NS_IPTC_EXT, 'DigImageGUID'], [TXMP::NS_STEVT, 'instanceID'],
				[TXMP::NS_STREF, 'instanceID'], [TXMP::NS_STREF, 'documentID'], [TXMP::NS_STREF, 'originalDocumentID']],
			TPrivacyCategory::Timestamp => [[TXMP::NS_DM, 'shotDate'], [TXMP::NS_DM, 'releaseDate'], [TXMP::NS_DM, 'videoModDate'], [TXMP::NS_DM, 'audioModDate'],
				[TXMP::NS_DM, 'metadataModDate'], [TXMP::NS_STEVT, 'when'], [TXMP::NS_STREF, 'lastModifyDate'], [TXMP::NS_STVER, 'modifyDate']],
			TPrivacyCategory::Software => [[TXMP::NS_STEVT, 'softwareAgent']],
		];
		$prefixes = [];
		$properties = '';
		$declarations = '';
		foreach ($added as $flag => $names) {
			foreach ($names as [$namespace, $name]) {
				if (!isset($prefixes[$namespace])) {
					$prefixes[$namespace] = TXMP::blank()->prefixFor($namespace);   // under any other, the declaration is markup of the writer's choosing
					$declarations .= ' xmlns:' . $prefixes[$namespace] . '="' . $namespace . '"';
				}
				$properties .= sprintf('<%1$s:%2$s>SECRET-%3$d-%1$s-%2$s;</%1$s:%2$s>', $prefixes[$namespace], $name, $flag);
			}
		}
		$text = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about=""' . $declarations . '>' . $properties . '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$wrong = [];
		foreach ($added as $flag => $names) {
			$xmp = TXMP::parse($text);
			$count = $xmp->clearPrivateData($flag);
			preg_match_all('/SECRET-(\d+)-/', $xmp->toXml(), $left);
			$expected = [];
			foreach ($added as $other => $kept) {
				$expected = array_merge($expected, $other === $flag ? [] : array_fill(0, count($kept), (string) $other));
			}
			if ($count !== count($names) || $left[1] !== $expected) {
				$wrong[] = $flag;
			}
		}
		self::assertSame([], $wrong, 'the categories that removed more or less than their own');
		// None of them is reported as unknown any more, and the other names of the video
		// namespace still are: no namespace is kept whole.
		self::assertSame([], TXMP::parse($text)->getUnreadData());
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenXMP::category(TXMP::NS_DM, 'videoFrameRate'));
	}

	public function testASetterRefusesWhatItCannotWrite()
	{
		// Each of these was an error of PHP's own, or its warning, after the old value had
		// gone -- or, for the padding, a fatal error at the next write.
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'source', 'there before');
		$xmp->setTitle('a title');
		$xmp->setKeywords(['one']);
		$before = $xmp->toPacketText();
		$long = str_repeat("\u{4E2D}", 30);
		$said = [];
		foreach ([
			'padding no packet has room for' => fn () => $xmp->setPacketPadding(PHP_INT_MAX),
			'a byte more padding than a packet is given' => fn () => $xmp->setPacketPadding(TXMP::MaxPacketPadding + 1),
			'an array where a language has its text' => fn () => $xmp->setLangAlt(TXMP::NS_DC, 'title', ['x-default' => ['nested']]),
			'an object where a language has its text' => fn () => $xmp->setLangAlt(TXMP::NS_DC, 'title', ['x-default' => new \stdClass()]),
			'an object as an item' => fn () => $xmp->addArrayItem(TXMP::NS_DC, 'subject', new \stdClass()),
			'an object in a list' => fn () => $xmp->setKeywords(['fine', new \stdClass()]),
			'a number that is none' => fn () => $xmp->setProperty(TXMP::NS_DC, 'source', NAN),
			'a number without end' => fn () => $xmp->setProperty(TXMP::NS_DC, 'source', -INF),
			'such a number in a list' => fn () => $xmp->setProperty(TXMP::NS_DC, 'subject', ['fine', NAN]),
			'such a number as a title' => fn () => $xmp->setProperty(TXMP::NS_DC, 'title', NAN),
			'such a number as a title given a form' => fn () => $xmp->setProperty(TXMP::NS_DC, 'title', [INF], 'Alt'),
			'a long name that is none' => fn () => $xmp->setProperty(TXMP::NS_DC, $long . ' ', 'a value'),
		] as $what => $write) {
			try {
				$write();
				self::fail("$what was written");
			} catch (TInvalidDataValueException $e) {
				$said[$what] = [$e->getErrorCode(), $e->getMessage()];
			}
		}
		self::assertSame($before, $xmp->toPacketText(), 'nothing was changed by any of them');
		self::assertCount(12, $said);
		self::assertSame('xmp_padding_too_long', $said['a byte more padding than a packet is given'][0]);
		self::assertSame('xmp_alternative_invalid', $said['an array where a language has its text'][0]);
		self::assertSame('xmp_value_invalid', $said['a number that is none'][0]);
		// A name too long to print is cut at a whole character.
		self::assertSame('xmp_name_invalid', $said['a long name that is none'][0]);
		self::assertStringContainsString("'" . str_repeat("\u{4E2D}", 21) . "...'", $said['a long name that is none'][1]);

		// A name the XML library would not read back is refused as one it would not make:
		// which names those are is the library's to say, so either it is refused before
		// anything is changed or it is read back.
		foreach ([str_repeat('n', 50001), str_repeat("\u{E9}", 25001)] as $name) {
			try {
				$xmp->setProperty(TXMP::NS_DC, $name, 'a value');
			} catch (TInvalidDataValueException $e) {
				self::assertSame($before, $xmp->toPacketText());
				self::assertLessThan(200, strlen($e->getMessage()));
				continue;
			}
			self::assertSame('a value', TXMP::parse($xmp->toPacketText())->getProperty(TXMP::NS_DC, $name));
			$xmp->removeProperty(TXMP::NS_DC, $name);
		}

		// What can be written still is: the most padding there is, none for a negative
		// number, a number that is one, a list of text for a language alternative.
		$xmp->setPacketPadding(TXMP::MaxPacketPadding);
		self::assertSame(strlen($xmp->toPacketText(false)) + TXMP::MaxPacketPadding, strlen($xmp->toPacketText()));
		$xmp->setPacketPadding(-5);
		self::assertSame(0, $xmp->getPacketPadding());
		$xmp->setProperty(TXMP::NS_XMP, 'Rating', 1.5);
		$xmp->setLangAlt(TXMP::NS_DC, 'title', ['plain']);
		self::assertSame(['1.5', 'plain'], [$xmp->getProperty(TXMP::NS_XMP, 'Rating'), $xmp->getTitle()]);
	}

	public function testAListIsWrittenAsItsValuesWhateverItIsKeyedBy()
	{
		// A list keyed by numbers that do not begin at zero was taken for a structure,
		// whose fields cannot be named by a number: the old keywords stayed and the new
		// ones were lost.  A structure with a field of no name is refused.
		$xmp = TXMP::parse(self::packetHolding('<dc:subject><rdf:Bag><rdf:li>old</rdf:li></rdf:Bag></dc:subject>'));
		$xmp->setProperty(TXMP::NS_DC, 'subject', [3 => 'new', 1 => 'newer']);
		self::assertSame(['new', 'newer'], TXMP::parse($xmp->toPacketText())->getKeywords());
		$before = $xmp->toPacketText();
		try {
			$xmp->setProperty(TXMP::NS_DC, 'source', ['field' => 'x', 7 => 'y']);
			self::fail('a field of no name was written');
		} catch (TInvalidDataValueException $refused) {
			self::assertSame('xmp_field_unnamed', $refused->getErrorCode());
		}
		self::assertSame($before, $xmp->toPacketText());
	}

	public function testAValueNestedDeeperThanAPacketIsReadToIsRefused()
	{
		// The XML library reads no deeper than 256 elements: a value nested past that was
		// written and the packet never read again.  A field of a structure is one element
		// inside what holds it and an item of a list two, the list and the item.  A value
		// that deep is written and read by calls nested deeper than the 512 Xdebug's
		// develop mode stops at, which is no limit of the library's.
		// Put back by tearDown(), which runs whether the test passed or not.
		$this->_nesting = ini_get('xdebug.max_nesting_level');
		if ($this->_nesting !== false) {
			ini_set('xdebug.max_nesting_level', '2048');
		}
		$nest = static function (int $levels, bool $list): mixed {
			$value = 'leaf';
			for ($level = 0; $level < $levels; $level++) {
				$value = $list ? [$value] : ['s' => $value];
			}
			return $value;
		};
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'source', 'kept');
		$refused = [];
		foreach ([[TXMP::MaxValueDepth + 1, false], [intdiv(TXMP::MaxValueDepth, 2) + 1, true]] as [$levels, $list]) {
			try {
				$xmp->setProperty(TXMP::NS_DC, 'source', $nest($levels, $list));
			} catch (TInvalidDataValueException $refusal) {
				$refused[] = $refusal->getMessage();
			}
		}
		self::assertSame(array_fill(0, 2, 'An XMP value lies at most ' . TXMP::MaxValueDepth . ' elements inside its property.'), $refused);
		self::assertSame('kept', $xmp->getProperty(TXMP::NS_DC, 'source'));

		// As deep as a packet that reads holds a value, it is taken and read back.
		$read = [];
		foreach ([[TXMP::MaxValueDepth, false], [intdiv(TXMP::MaxValueDepth, 2), true]] as [$levels, $list]) {
			$xmp->setProperty(TXMP::NS_DC, 'source', $nest($levels, $list));
			$read[] = TXMP::parse($xmp->toPacketText())->getProperty(TXMP::NS_DC, 'source') === $nest($levels, $list) ? 'read back' : 'lost';
		}
		self::assertSame(['read back', 'read back'], $read);
	}

	public function testADeclarationIsWrittenEscapedHoweverTheXmlLibraryWroteIt()
	{
		// A libxml before 2.14 writes a namespace as it holds it, and a later one escapes
		// it.  The text of the first is given here as it stands, so that what is made of it
		// is tested whichever is loaded; the text of the second is left as it is.
		$rewrite = new \ReflectionMethod(TXMP::class, 'rewriteDeclarations');
		$held = "<R xmlns:a=\"u:<1>\" xmlns:gone=\"u:gone\"><S xmlns:b='u:\t2\n3\r'/></R>";
		$escaped = "<R xmlns:a=\"u:&lt;1>\"><S xmlns:b='u:&#9;2&#10;3&#13;'/></R>";
		self::assertSame([$escaped, $escaped], [
			$rewrite->invoke(null, $held, [['gone' => true]]),
			$rewrite->invoke(null, $escaped, []),
		]);
		// A packet is written through it too, where what the library wrote holds a space
		// character as itself, and is handed back as it is where it holds none.
		$write = new \ReflectionMethod(TXMP::class, 'assertReadable');
		self::assertSame(["<S xmlns:b='u:&#9;2&#10;3&#13;'/>", "<S xmlns:b='u:&#9;2'/>"], [
			$write->invoke(null, "<S xmlns:b='u:\t2\n3\r'/>"),
			$write->invoke(null, "<S xmlns:b='u:&#9;2'/>"),
		]);
	}

	public function testTheStandardStructuresNeedNoNamespaceRegistered()
	{
		// The fields of the structures the XMP specification and the Metadata Working Group
		// define are named by the prefixes those standards give them, in a packet that has
		// never declared them: refused as prefixes of no namespace, MWG keywords and
		// regions, thumbnails, fonts, colorants and manifests needed registering first.
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_MWG_KW, 'Keywords', ['mwg-kw:Hierarchy' => [['mwg-kw:Keyword' => 'Places', 'mwg-kw:Applied' => 'True']]]);
		$xmp->setProperty(TXMP::NS_MWG_RS, 'Regions', ['mwg-rs:RegionList' => [['mwg-rs:Name' => 'Face', 'mwg-rs:Area' => ['stArea:x' => '0.5', 'stArea:unit' => 'normalized']]]]);
		$xmp->setProperty(TXMP::NS_XMP, 'Thumbnails', [['xmpGImg:format' => 'JPEG', 'xmpGImg:width' => '160']]);
		$xmp->setProperty(TXMP::NS_TPG, 'Fonts', [['stFnt:fontName' => 'Serif']]);
		$xmp->setProperty(TXMP::NS_TPG, 'Colorants', [['xmpG:swatchName' => 'Red', 'xmpG:mode' => 'RGB']]);
		$xmp->setProperty(TXMP::NS_MM, 'Manifest', [['stMfs:linkForm' => 'EmbedByReference']]);
		$xmp->setProperty(TXMP::NS_MWG_COLL, 'Collections', [['mwg-coll:CollectionName' => 'Trip']]);
		$xmp->setProperty(TXMP::NS_XMP, 'Identifier', [['xmpidq:Scheme' => 'ISBN']]);
		$read = TXMP::parse($xmp->toPacketText());
		$found = [];
		foreach (['mwg-kw' => 'Keyword', 'stArea' => 'x', 'xmpGImg' => 'format', 'stFnt' => 'fontName', 'xmpG' => 'swatchName', 'stMfs' => 'linkForm', 'mwg-coll' => 'CollectionName', 'xmpidq' => 'Scheme'] as $prefix => $field) {
			$namespace = (string) $read->namespaceFor($prefix);
			$found[$prefix] = [array_search($prefix, TXMP::Prefixes, true) === $namespace, $read->getDom()->getElementsByTagNameNS($namespace, $field)->length];
		}
		self::assertSame(array_fill_keys(array_keys($found), [true, 1]), $found);
	}

	public function testTheMwgKeywordsAndCollectionsGoWithTheDescription()
	{
		// They say what the picture is of, as dc:subject does: reported as properties of
		// unknown purpose, they were left by a scrub of the description.
		$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:mwg-kw="http://www.metadataworkinggroup.com/schemas/keywords/" xmlns:mwg-coll="http://www.metadataworkinggroup.com/schemas/collections/">'
			. '<mwg-kw:Keywords rdf:parseType="Resource"><mwg-kw:Hierarchy><rdf:Bag><rdf:li rdf:parseType="Resource"><mwg-kw:Keyword>SECRET-place</mwg-kw:Keyword>'
			. '<mwg-kw:Applied>True</mwg-kw:Applied><mwg-kw:Children><rdf:Bag><rdf:li rdf:parseType="Resource"><mwg-kw:Keyword>SECRET-child</mwg-kw:Keyword></rdf:li></rdf:Bag></mwg-kw:Children>'
			. '</rdf:li></rdf:Bag></mwg-kw:Hierarchy></mwg-kw:Keywords><mwg-coll:Collections><rdf:Bag><rdf:li rdf:parseType="Resource">'
			. '<mwg-coll:CollectionName>SECRET-trip</mwg-coll:CollectionName><mwg-coll:CollectionURI>urn:trip</mwg-coll:CollectionURI></rdf:li></rdf:Bag></mwg-coll:Collections>'
			. '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$found = [TXMP::parse($packet)->getUnreadData()];
		foreach ([TPrivacyCategory::All & ~TPrivacyCategory::Description, TPrivacyCategory::Description] as $types) {
			$xmp = TXMP::parse($packet);
			$found[] = [$xmp->clearPrivateData($types), substr_count($xmp->toPacketText(), 'SECRET-')];
		}
		self::assertSame([[], [0, 3], [2, 0]], $found);
	}

	public function testAValueReadFromAPacketCanBeSetBack()
	{
		// A structure two hundred deep reads; refused when it was set back, a value counted
		// as arrays in arrays took a packet as read for one that could not be written.
		$open = $close = '';
		for ($level = 0; $level < 200; $level++) {
			$open .= '<dc:s rdf:parseType="Resource">';
			$close = '</dc:s>' . $close;
		}
		$xmp = TXMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:source rdf:parseType="Resource">'
			. $open . '<dc:leaf>deep</dc:leaf>' . $close . '</dc:source></rdf:Description></rdf:RDF></x:xmpmeta>');
		$value = $xmp->getProperty(TXMP::NS_DC, 'source');
		$xmp->setProperty(TXMP::NS_DC, 'source', $value);
		self::assertSame($value, TXMP::parse($xmp->toPacketText())->getProperty(TXMP::NS_DC, 'source'));
	}
}

/** A packet written afresh that declares no more than four numbered namespaces on its root. */
class TFewSharedXMP extends TXMP
{
	public const MaxSharedDeclarations = 4;
}

/** A packet that reads no more than eight properties. */
class TFewPropertiesXMP extends TXMP
{
	public const MaxProperties = 8;
}

/** A packet that reads no tag with more than seven attributes. */
class TFewAttributesXMP extends TXMP
{
	public const MaxAttributes = 7;
}

/** Stands in for an installation without ext-simplexml, which is suggested and not required. */
class TNoSimpleXmlXMP extends TXMP
{
	protected static function hasSimpleXml(): bool
	{
		return false;
	}
}

/** A packet that shows what it takes each property for. */
class TOpenXMP extends TXMP
{
	public const PrivacyProperties = parent::PrivacyProperties;

	public const PictureProperties = parent::PictureProperties;

	public const PictureWords = parent::PictureWords;

	/** @var int How many packets have been rewritten as UTF-8 to be read. */
	public static int $normalized = 0;

	public static function category(?string $namespace, string $name): int
	{
		return static::propertyCategory($namespace, $name);
	}

	public static function spaceBefore(string $xml, int $end): int
	{
		return static::countSpaceBefore($xml, $end);
	}

	public static function escaped(string $xml): string
	{
		return static::escapeDeclarations($xml);
	}

	public static function readable(string $xml): bool
	{
		return static::isReadable($xml);
	}

	protected static function normalizeText(string $xml): ?string
	{
		self::$normalized++;
		return parent::normalizeText($xml);
	}
}

/**
 * A packet over an XML library that reads back something other than it wrote: text that
 * does not read at all, a namespace that comes back another, a name it will not read, and
 * a packet that reads only once its declarations are escaped, or not even then.
 */
class TMisreadXMP extends TXMP
{
	/** @var string Which of those it is; none of them when empty. */
	public static string $mode = '';

	protected static function escapeDeclarations(string $xml): string
	{
		return match (self::$mode) {
			'unreadable' => '<' . $xml,
			'another' => str_replace('urn:one', 'urn:two', parent::escapeDeclarations($xml)),
			'escape' => str_replace('needs-escaping', 'escaped', parent::escapeDeclarations($xml)),
			default => parent::escapeDeclarations($xml),
		};
	}

	protected static function readXml(string $xml): ?\DOMDocument
	{
		return self::$mode === 'unreadable' ? null : parent::readXml($xml);
	}

	protected static function isReadable(string $xml): bool
	{
		return self::$mode !== 'nothing reads' && !str_contains($xml, 'needs-escaping') && parent::isReadable($xml);
	}
}
