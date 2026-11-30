<?php

/**
 * Tests for Warning nodes: recoverable malformed input keeps its
 * syntax-honest fallback AND leaves a visible diagnostic in the tree
 * (org/md emission ignores warnings; html shows them; consumers can
 * collect or escalate).
 *
 * @see TOGoS_TS1009_Parser_OrgParser
 * @see TOGoS_TS1009_Common_Diagnostics
 */
class TOGoS_TS1009_Parser_WarningTest extends TOGoS_SimplerTest_TestCase
{
	private function parse( $org ) {
		return TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $org ), 'w.org' ) );
	}

	private function refs( $nodes ) {
		return array_map( function ( $n ) {
			return str_replace( TOGoS_TS1009_Common_NodeTypes::SPACE.'NodeType:', '', $n['classRef'] );
		}, $nodes );
	}

	public function testBogusDrawerLineWarnsButRecovers() {
		$doc = $this->parse( ":PROPERTIES:\n:CUSTOM_ID: abc\nZ_OFFSET: -0.1mm\n:END:\n" );
		$this->assertSame( [ 'Warning', 'Paragraph' ], $this->refs( $doc['children'] ),
			'warning precedes the recovered block' );
		$warn = $doc['children'][0];
		$this->assertTrue( strpos( $warn['message'], 'Z_OFFSET' ) !== false,
			'message names the offending line: '.$warn['message'] );
		// span: the bogus line (bytes 29..45 in this source)
		$this->assertSame( [ 29, 45 ], [ $warn['sourceLocation']['startByte'], $warn['sourceLocation']['endByte'] ] );
	}

	public function testBlankBeforeEndWarns() {
		$doc = $this->parse( ":PROPERTIES:\n:k: v\n\nafter\n" );
		$this->assertSame( [ 'Warning', 'Paragraph', 'Paragraph' ], $this->refs( $doc['children'] ) );
		$warn = $doc['children'][0];
		// span covers the unterminated drawer run (open line through last entry)
		$this->assertSame( 0, $warn['sourceLocation']['startByte'] );
		$this->assertSame( 18, $warn['sourceLocation']['endByte'], 'through the :k: v line end' );
	}

	public function testEofWithoutEndWarns() {
		$doc = $this->parse( ":PROPERTIES:\n:k: v\n" );
		$this->assertSame( [ 'Warning', 'Paragraph' ], $this->refs( $doc['children'] ) );
	}

	public function testUnclosedLiteralAtEofWarns() {
		$doc = $this->parse( "#+begin_example\nraw\n" );
		$refs = $this->refs( $doc['children'] );
		$this->assertSame( [ 'OrgLiteral', 'Warning' ], $refs,
			'literal flushes (pre-existing behavior), warning appended' );
		$this->assertTrue( strpos( $doc['children'][1]['message'], 'begin_example' ) !== false );
	}

	public function testStrayBlockEndWarns() {
		$doc = $this->parse( "#+end_example\n" );
		// the line is still kept (as a directive: '#+end_example' parses as
		// keyword+empty value) -- the warning only annotates the oddity
		$this->assertSame( [ 'Warning', 'OrgDirective' ], $this->refs( $doc['children'] ) );
		$this->assertTrue( strpos( $doc['children'][0]['message'], 'without' ) !== false );
	}

	public function testValidInputProducesNoWarnings() {
		$doc = $this->parse( "* H\n:PROPERTIES:\n:k: v\n:END:\n\n#+NAME: t\n| a |\n#+TBLFM: x\n" );
		$this->assertSame( [], TOGoS_TS1009_Common_Diagnostics::collect( $doc ) );
	}

	public function testCollectFindsNestedWarnings() {
		// a bogus drawer under a heading nests the Warning inside Section
		$doc = $this->parse( "* H\n:PROPERTIES:\nbad\n:END:\n" );
		$ws = TOGoS_TS1009_Common_Diagnostics::collect( $doc );
		$this->assertSame( 1, count( $ws ) );
		$this->assertSame( [ 'Headline', 'Warning', 'Paragraph' ], $this->refs( $doc['children'][0]['children'] ) );
	}

	public function testWarningSpanUsesDisplayGrammar() {
		$doc = $this->parse( ":PROPERTIES:\n:CUSTOM_ID: abc\nZ_OFFSET: -0.1mm\n:END:\n" );
		$disp = TOGoS_TS1009_Common_SourceLocation::toString( $doc['children'][0]['sourceLocation'] );
		$this->assertSame( 'L3C1...L3C17', $disp, 'offending line rendered: '.$disp );
	}
}
