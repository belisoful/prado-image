<?php

use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\Meta\TXMPSchemas;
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

		// A field prefix that resolves to no namespace stays in the structure's own.
		$xmp->setProperty(TXMP::NS_MM, 'DerivedFrom', ['zz:instanceID' => 'xmp.iid:7']);
		self::assertStringContainsString('xmpMM:instanceID', $xmp->toXml());
		self::assertSame(['instanceID' => 'xmp.iid:7'], TXMP::parse($xmp->toXml())->getProperty(TXMP::NS_MM, 'DerivedFrom'));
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
				self::assertArrayNotHasKey("$namespace $name", $private, 'a property is removed by one category');
				$private["$namespace $name"] = $flag;
				self::assertSame($flag, TOpenXMP::category($namespace, $name));
			}
		}
		foreach (TOpenXMP::PictureProperties as $namespace => $names) {
			foreach ($names === true ? ['AnyOfThem'] : $names as $name) {
				self::assertArrayNotHasKey("$namespace $name", $private, 'and is not kept as well');
				self::assertSame(0, TOpenXMP::category($namespace, $name), $name);
			}
		}
		self::assertSame(TPrivacyCategory::Description, TOpenXMP::category(TXMP::NS_CRS, 'RawFileName'), 'named in a namespace that is otherwise kept');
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
		$unknown = 19;   // three about the wrapper, four in it, one on rdf:RDF and three in it, seven in the description and one in a property
		$xmp = TXMP::parse($text);
		self::assertSame(['properties of unknown purpose' => "$unknown items: properties this library does not know, or markup that is no property"], $xmp->getUnreadData());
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
		self::assertSame($unknown, $count);
		foreach (['before', 'stray', 'in the wrapper', 'u:other', 'in rdf', 'a typed node', 'an id', 'an owner', 'in the description', 'vendor inside', 'a serial', 'in a property', 'after'] as $gone) {
			self::assertStringNotContainsString($gone, $out, $gone);
		}
		self::assertStringContainsString('its own', $out, 'what a property that is kept holds is its own');
		self::assertStringContainsString('a city', $out);

		// Everything: what describes the picture is what is left, and a second scrub finds nothing.
		$xmp = TXMP::parse($text);
		self::assertSame($unknown + 5, $xmp->clearPrivateData());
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
		foreach ([0, 1, 64, 100, 2048] as $padding) {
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
}

/** A packet that shows what it takes each property for. */
class TOpenXMP extends TXMP
{
	public const PrivacyProperties = parent::PrivacyProperties;

	public const PictureProperties = parent::PictureProperties;

	public static function category(?string $namespace, string $name): int
	{
		return static::propertyCategory($namespace, $name);
	}
}
