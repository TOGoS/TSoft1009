<?php

/**
 * Tests for :PROPERTIES: drawers parsing as Metadata wrapper nodes
 * (flavor 'propertiesDrawer') with Property entry children.
 *
 * @see TOGoS_TS1009_Parser_OrgParser
 */
class TOGoS_TS1009_Parser_DrawerTest extends TOGoS_SimplerTest_TestCase
{
	private function parse( $org ) {
		return TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $org ), 'd.org' ) );
	}

	private function refs( $nodes ) {
		return array_map( function ( $n ) {
			return str_replace( TOGoS_TS1009_Common_NodeTypes::SPACE.'NodeType:', '', $n['classRef'] );
		}, $nodes );
	}

	public function testDrawerUnderHeadingIsMetadataNode() {
		$doc = $this->parse( "* H\n:PROPERTIES:\n:CUSTOM_ID: abc\n:STATUS: go\n:END:\n\nbody\n" );
		$this->assertSame( [ 'Headline', 'Metadata', 'Paragraph' ], $this->refs( $doc['children'][0]['children'] ) );
		$meta = $doc['children'][0]['children'][1];
		$this->assertSame( 'propertiesDrawer', $meta['flavor'] );
		$this->assertSame( [ 'Property', 'Property' ], $this->refs( $meta['children'] ) );
		$this->assertSame( 'CUSTOM_ID', $meta['children'][0]['key'], 'verbatim case' );
		$this->assertSame( 'abc', $meta['children'][0]['value'] );
	}

	public function testTopLevelDrawer() {
		$doc = $this->parse( ":PROPERTIES:\n:k: v\n:END:\n\ntext\n" );
		$this->assertSame( [ 'Metadata', 'Paragraph' ], $this->refs( $doc['children'] ) );
	}

	public function testValueMayContainColons() {
		$doc = $this->parse( ":PROPERTIES:\n:CUSTOM_ID: 2025-01-22T21:36-E3\n:END:\n" );
		$this->assertSame( '2025-01-22T21:36-E3', $doc['children'][0]['children'][0]['value'] );
	}

	public function testEmptyValue() {
		$doc = $this->parse( ":PROPERTIES:\n:KEY:\n:END:\n" );
		$this->assertSame( 'KEY', $doc['children'][0]['children'][0]['key'] );
		$this->assertSame( '', $doc['children'][0]['children'][0]['value'] );
	}

	public function testCaseVariantsRecognized() {
		// corpus has ':PROPERTIEs:' / ':ENd:' spellings: recognized as
		// drawer delimiters case-insensitively, and re-emitted verbatim
		// (the spelling-survival rule; byte pin lives in OrgTest)
		$doc = $this->parse( ":PROPERTIEs:\n:k: v\n:ENd:\n" );
		$this->assertSame( [ 'Metadata' ], $this->refs( $doc['children'] ) );
	}

	public function testUnterminatedFallsBackToText() {
		// a blank line (or non-entry line) before :END: means it was not a
		// drawer after all: nothing is lost, the lines become paragraph text
		$doc = $this->parse( ":PROPERTIES:\nnot a prop line\n\nmore\n" );
		$this->assertSame( [ 'Warning', 'Paragraph', 'Paragraph' ], $this->refs( $doc['children'] ),
			'recovery now warns (see WarningTest)' );
		$this->assertTrue(
			strpos( $doc['children'][1]['children'][0]['text'] ?? '', ':PROPERTIES: not a prop line' ) !== false,
			'replayed text kept verbatim' );
	}

	public function testNoEndAtAllAtEofFallsBack() {
		$doc = $this->parse( ":PROPERTIES:\n:k: v\n" );
		$this->assertSame( [ 'Warning', 'Paragraph' ], $this->refs( $doc['children'] ), 'EOF without :END:' );
	}

	public function testPropertySpansCoverTheirLines() {
		$doc = $this->parse( ":PROPERTIES:\n:k: v\n:END:\n" );
		$meta = $doc['children'][0];
		$prop = $meta['children'][0];
		// ':k: v' occupies bytes 13..18 (open line 12 bytes + newline)
		$this->assertSame( [ 13, 18 ], [ $prop['sourceLocation']['startByte'], $prop['sourceLocation']['endByte'] ] );
		// wrapper covers open line through :END: line (19+5=24)
		$this->assertSame( 0, $meta['sourceLocation']['startByte'] );
		$this->assertSame( 24, $meta['sourceLocation']['endByte'] );
	}

	public function testBogusEntryLineReplaysOnceIncludingEnd() {
		// corpus shape: a Z_OFFSET line missing its leading colon
		$src = ":PROPERTIES:\n:CUSTOM_ID: abc\nZ_OFFSET: -0.1mm\n:END:\n";
		$doc = $this->parse( $src );
		$this->assertSame( [ 'Warning', 'Paragraph' ], $this->refs( $doc['children'] ) );
		$text = $doc['children'][1]['children'][0]['text'] ?? '';
		$this->assertSame( 1, substr_count( $text, ':PROPERTIES:' ), 'replayed exactly once' );
		$this->assertTrue( strpos( $text, ':END:' ) !== false, 'the END line is not dropped' );
		$this->assertSame( 1, substr_count( $text, ':CUSTOM_ID: abc' ) );
	}

	public function testDemotedRunStaysInsideItem() {
		// pickle round-6 M2: with the flush deferred to validity, a demoted
		// (bogus) run replays into the still-open item instead of orphaning
		// it and any continuation
		$doc = $this->parse( "- it\n  :PROPERTIES:\n  bad line here\n  :END:\n  continued text\n" );
		$this->assertSame( [ 'Item' ], $this->refs( $doc['children'] ), 'item survived' );
		$flat = json_encode( TOGoS_TS1009_Common_TestSupport::stripLocations( $doc ) );
		$this->assertTrue( strpos( $flat, 'continued text' ) !== false );
		$this->assertTrue( strpos( $flat, 'Warning' ) !== false, 'and still warned' );
	}

	public function testValidDrawerInItemHoistsToParent() {
		// documented debt (real org keeps drawers inside items; our Item
		// children model has no slot yet) -- pinned so the behavior cannot
		// silently change; the continuation folds at parent level too
		$doc = $this->parse( "- it\n  :PROPERTIES:\n  :k: v\n  :END:\n  continued\n" );
		$this->assertSame( [ 'Item', 'Metadata', 'Paragraph' ], $this->refs( $doc['children'] ) );
	}

	public function testReplayRestoresHeadlineStructure() {
		// pickle round-6 M3: a demoted run must not swallow a headline
		$doc = $this->parse( "* H\n:PROPERTIES:\n* inner\n:END:\nbody\n" );
		$this->assertSame( [ 'Section', 'Section' ], $this->refs( $doc['children'] ),
			'the inner headline still opens its section' );
		$inner = $doc['children'][1];
		$this->assertSame( 'inner', $inner['children'][0]['children'][0]['text'] ?? '' );
		$flat = json_encode( TOGoS_TS1009_Common_TestSupport::stripLocations( $inner ) );
		$this->assertTrue( strpos( $flat, ':END:' ) !== false, 'text survives' );
	}

	public function testDoubledPropertiesLineBecomesEntry() {
		// corpus shape (3DPrintingLog L12541 / fixture copy L12320): a second
		// ':PROPERTIES:' inside the run reads as an entry -- as org's own
		// drawer lexer does it -- and stays un-warned; pinned per pickle N5
		$doc = $this->parse( ":PROPERTIES:\n:a: 1\n:PROPERTIES:\n:b: 2\n:END:\n" );
		$meta = $doc['children'][0];
		$this->assertSame( 'propertiesDrawer', $meta['flavor'] );
		$keys = array_map( function ( $p ) { return $p['key']; }, $meta['children'] );
		$this->assertSame( [ 'a', 'PROPERTIES', 'b' ], $keys );
	}

	public function testTransformDoesNotTouchPropertyMetadata() {
		// a drawer-sourced Metadata node is opaque to the association pass
		$raw = $this->parse( ":PROPERTIES:\n:k: v\n:END:\n" );
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate( $raw );
		$this->assertSame( $raw, $tree );
	}
}
