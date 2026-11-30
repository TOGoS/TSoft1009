<?php

/**
 * Tests for the JSON view of the document model: org in, pretty JSON out,
 * and back to an equal tree (proving the array shape is JSON-native).
 *
 * @see TOGoS_TS1009_Common_JSON
 */
class TOGoS_TS1009_Common_JSONTest extends TOGoS_SimplerTest_TestCase
{
	public function testOrgToJsonRoundTrip() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			new Nife_StringBlob( "* Top\n\nBody.\n\n- one\n  * two\n" ), 'rt.org' ) );
		$blob = TOGoS_TS1009_Common_JSON::format( $doc );
		$json = (string)$blob;
		$this->assertTrue( strpos( $json, 'tag:nuke24.net,2026-11:s46c15005:NodeType:Section' ) !== false,
			'classRef URIs appear verbatim' );
		$this->assertTrue( strpos( $json, '"startByte"' ) !== false, 'sourceLocations included' );
		$this->assertTrue( strpos( $json, "\n" ) !== false, 'pretty-printed multiline' );
		$round = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Common_JSON::parse( $blob ) );
		$this->assertEquals( $doc, $round, 'tree -> JSON -> tree is exact' );
	}

	public function testChildrenSerializeAsLists() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "para\n" ), 'l.org' ) );
		$json = (string)TOGoS_TS1009_Common_JSON::format( $doc );
		// children must be JSON arrays, never objects with integer-string keys.
		$this->assertTrue( preg_match( '/"children"\s*:\s*\[/', $json ) === 1,
			'children encoded as list syntax' );
	}

	public function testEmptyDocumentChildrenStayLists() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( '' ), 'e.org' ) );
		$round = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Common_JSON::parse( TOGoS_TS1009_Common_JSON::format( $doc ) ) );
		$this->assertSame( [], $round['children'], 'empty children survives as empty list' );
	}

	public function testParseRejectsNonContainers() {
		$threw = false;
		try {
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Common_JSON::parse( '5' ) );
		} catch( Exception $e ) {
			$threw = true;
		}
		$this->assertTrue( $threw, 'scalar JSON is not a document' );
	}
}
