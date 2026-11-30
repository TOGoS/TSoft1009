<?php

/**
 * Tests for the org hard line-break node: a paragraph line ending in '\'
 * yields a LineBreak inline child instead of a fold space. Round-trip and
 * html-render assertions live in the emitter test suites (parser tests
 * stay parser-only).
 *
 * @see TOGoS_TS1009_Parser_BlockBuilder
 */
class TOGoS_TS1009_Parser_LineBreakTest extends TOGoS_SimplerTest_TestCase
{
	private const T = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';

	private function para( $org ) {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $org ), 'l.org' ) );
		return $doc['children'][0]['children']; // Paragraph children
	}

	private function refs( $nodes ) {
		return array_map( function ( $n ) { return str_replace( self::T, '', $n['classRef'] ); }, $nodes );
	}

	public function testTrailingBackslashBecomesLineBreak() {
		$kids = $this->para( "first\\\nsecond\n" );
		$this->assertSame( [ 'Text', 'LineBreak', 'Text' ], $this->refs( $kids ) );
		$this->assertSame( 'first', $kids[0]['text'] );
		$this->assertSame( 'second', $kids[2]['text'] );
		// LineBreak spans the backslash itself (byte 5..6)
		$this->assertSame( [ 5, 6 ], [ $kids[1]['sourceLocation']['startByte'], $kids[1]['sourceLocation']['endByte'] ] );
	}

	public function testBackslashSpaceThenBreak() {
		// org idiom: ' \' (space before backslash). The space is dropped at
		// parse (canonical form keeps no trailing spaces before a break).
		$kids = $this->para( "up \\\ndown\n" );
		$this->assertSame( [ 'Text', 'LineBreak', 'Text' ], $this->refs( $kids ) );
		$this->assertSame( 'up', $kids[0]['text'] );
	}

	public function testMidWordBackslashNotABreak() {
		$kids = $this->para( "path\\name continues\n" );
		$this->assertSame( [ 'Text' ], $this->refs( $kids ) );
		$this->assertSame( 'path\\name continues', $kids[0]['text'] );
	}

	public function testBreakInsideItemText() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "- a\\\n  b\n" ), 'i.org' ) );
		$kids = $doc['children'][0]['children'];
		$this->assertSame( [ 'Text', 'LineBreak', 'Text' ], $this->refs( $kids ) );
		$this->assertSame( [ 3, 4 ], [ $kids[1]['sourceLocation']['startByte'], $kids[1]['sourceLocation']['endByte'] ],
			'the backslash byte at index 3 (after the "- ")' );
	}

	public function testTrailingBreakAboveNestedItemKeepsNesting() {
		// Pickle round-5 H1 (tree side): the nested item must stay a CHILD
		// of a break-ending item line; emit-side fixpoints live in the
		// Emitter OrgTest/MdTest input lists.
		$org = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "- a\\\n  - b\n" ), 'n.org' ) );
		$this->assertSame( [ 'Text', 'LineBreak', 'Item' ], $this->refs( $org['children'][0]['children'] ) );
		$md = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( "- a\\\n  - b\n" ), 'n.md' ) );
		$this->assertSame( [ 'Text', 'LineBreak', 'Item' ], $this->refs( $md['children'][0]['children'] ) );
	}

	public function testLoneBackslashLineIsBreakOnly() {
		// Pickle round-5 H2: a line that is just '\' contributes a LineBreak
		// and NO stray fold space to neighbors.
		$kids = $this->para( "a\n\\\nc\n" );
		$this->assertSame( [ 'Text', 'LineBreak', 'Text' ], $this->refs( $kids ) );
		$this->assertSame( 'a', $kids[0]['text'], 'no trailing fold space baked in' );
		$this->assertSame( 'c', $kids[2]['text'] );
	}

	public function testParentSpanCoversTrailingBreak() {
		// Pickle round-5 M1: the paragraph must span through its LineBreak.
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "first\\\n" ), 's.org' ) );
		$para = $doc['children'][0];
		$this->assertSame( [ 0, 6 ], [ $para['sourceLocation']['startByte'], $para['sourceLocation']['endByte'] ],
			'includes the backslash byte at 5..6' );
	}

	public function testBreakBeforeInlineStillParsesInline() {
		$kids = $this->para( "see *b*\\\nafter\n" );
		$this->assertSame( [ 'Text', 'Strong', 'LineBreak', 'Text' ], $this->refs( $kids ) );
	}
}
