<?php

/**
 * Tests for org's block-level specials: comments, #+ directives,
 * #+begin_X..#+end_X literals, and pipe tables with separator lines.
 *
 * @see TOGoS_TS1009_Parser_OrgParser
 */
class TOGoS_TS1009_Parser_OrgBlocksTest extends TOGoS_SimplerTest_TestCase
{
	private const T = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';

	private function parse( $org ) {
		return TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $org ), 'b.org' ) );
	}

	private function refs( $nodes ) {
		return array_map( function ( $n ) { return str_replace( self::T, '', $n['classRef'] ); }, $nodes );
	}

	public function testCommentLines() {
		$doc = $this->parse( "# hello\n#world\nplain\n" );
		$this->assertSame( [ 'Comment', 'Comment', 'Paragraph' ], $this->refs( $doc['children'] ) );
		$this->assertSame( ' hello', $doc['children'][0]['text'] );
		$this->assertSame( 'world', $doc['children'][1]['text'] );
		// Leading whitespace allowed (org-element grammar + real corpus,
		// pickle round 4 M2): an indented '#' is still a comment.
		$doc2 = $this->parse( "para\n  # a comment\n" );
		$this->assertSame( [ 'Paragraph', 'Comment' ], $this->refs( $doc2['children'] ) );
		$this->assertSame( ' a comment', $doc2['children'][1]['text'], 'text starts after the hash' );
	}

	public function testDirectivesAreLineBasedNodes() {
		$doc = $this->parse( "#+TITLE: My Doc\n#+OPTIONS\nbody\n" );
		$this->assertSame( [ 'OrgDirective', 'OrgDirective', 'Paragraph' ], $this->refs( $doc['children'] ) );
		$this->assertSame( 'TITLE', $doc['children'][0]['keyword'] );
		$this->assertSame( 'My Doc', $doc['children'][0]['value'] );
		$this->assertSame( 'OPTIONS', $doc['children'][1]['keyword'] );
		$this->assertFalse( isset( $doc['children'][1]['value'] ), 'no colon means no value key' );
	}

	public function testNameAndTblnameRoundTripSpellingPreserved() {
		// The architect's point: NAME and TBLNAME are semantic synonyms but
		// the spelling must survive re-emission -- storing them as directives
		// with verbatim keywords achieves that with zero special-casing.
		$doc = $this->parse( "#+NAME: item_0\n#+TBLNAME: legacy_0\n" );
		$this->assertSame( [ 'OrgDirective', 'OrgDirective' ], $this->refs( $doc['children'] ) );
		$this->assertSame( 'NAME', $doc['children'][0]['keyword'] );
		$this->assertSame( 'item_0', $doc['children'][0]['value'] );
		$this->assertSame( 'TBLNAME', $doc['children'][1]['keyword'] );
		$this->assertSame( 'legacy_0', $doc['children'][1]['value'] );
	}

	public function testBeginEndBlocksBecomeOrgLiterals() {
		$doc = $this->parse( "before\n\n#+begin_example diff\nline1\n\nline2\n#+end_example\n\nafter\n" );
		$this->assertSame( [ 'Paragraph', 'OrgLiteral', 'Paragraph' ], $this->refs( $doc['children'] ) );
		$lit = $doc['children'][1];
		$this->assertSame( '#+begin_example diff', $lit['open'] );
		$this->assertSame( '#+end_example', $lit['close'] );
		$this->assertSame( "line1\n\nline2", $lit['text'], 'interior verbatim including blank line' );
		$this->assertSame( [ 8, 55 ], [ $lit['sourceLocation']['startByte'], $lit['sourceLocation']['endByte'] ],
			'span covers open..close lines' );
	}

	public function testCaseInsensitiveBlockEndAndUnclosedAtEof() {
		$doc = $this->parse( "#+BEGIN_SRC sh\necho hi\n#+End_Src\n" );
		$lit = $doc['children'][0];
		$this->assertSame( self::T.'OrgLiteral', $lit['classRef'], 'mixed-case end matches' );
		$this->assertSame( "#+BEGIN_SRC sh", $lit['open'] );
		$this->assertSame( 'echo hi', $lit['text'] );
		$unclosed = $this->parse( "#+begin_quote\nq line\n" );
		$this->assertSame( [ 'OrgLiteral', 'Warning' ], $this->refs( $unclosed['children'] ),
			'EOF flush annotates the oddity now' );
		$this->assertSame( '', $unclosed['children'][0]['close'], 'EOF closes with empty close line' );
	}

	public function testOrphanEndIsPlainDirective() {
		$doc = $this->parse( "#+end_evil\n" );
		$this->assertSame( [ 'Warning', 'OrgDirective' ], $this->refs( $doc['children'] ) );
		$this->assertSame( 'end_evil', $doc['children'][1]['keyword'] );
	}

	public function testParsesPipeTableWithHeaderSeparator() {
		$doc = $this->parse( "| a | b |\n|---+---|\n| 11 | 2 |\n" );
		$this->assertSame( [ 'Table' ], $this->refs( $doc['children'] ) );
		$table = $doc['children'][0];
		$this->assertSame( [ 'TableRow', 'TableSeparator', 'TableRow' ], $this->refs( $table['children'] ) );
		$this->assertSame( [ 'a', 'b' ],
			array_map( function ( $c ) { return $c['text']; }, $table['children'][0]['children'] ) );
		$this->assertSame( [ '11', '2' ],
			array_map( function ( $c ) { return $c['text']; }, $table['children'][2]['children'] ) );
		$this->assertSame( '|---+---|', $table['children'][1]['text'], 'separator kept verbatim' );
	}

	public function testIndentedTableAndTermination() {
		$doc = $this->parse( "- item\n  | c | d |\ntail\n" );
		// indented '|' line still starts a table (org rule), which closes
		// the open item first (v1: tables never nest inside items)
		$this->assertSame( [ 'Item', 'Table', 'Paragraph' ], $this->refs( $doc['children'] ) );
		$this->assertSame( 'item', $doc['children'][0]['children'][0]['text'] );
		$this->assertSame( 'tail', $doc['children'][2]['children'][0]['text'] );
	}

	public function testEmptyCellsPreserved() {
		$doc = $this->parse( "| x |   | z |\n" );
		$cells = array_map( function ( $c ) { return $c['text']; }, $doc['children'][0]['children'][0]['children'] );
		$this->assertSame( [ 'x', '', 'z' ], $cells );
	}

	public function testTableSpansAndCellTextVerbatimInnerSpacing() {
		$doc = $this->parse( "| a  b | c |\n" );
		$this->assertSame( 'a  b', $doc['children'][0]['children'][0]['children'][0]['text'],
			'only outer whitespace trimmed' );
		$this->assertSame( [ 0, 12 ], [
			$doc['children'][0]['sourceLocation']['startByte'],
			$doc['children'][0]['sourceLocation']['endByte'],
		] );
	}

	public function testIndentedDirectivesAndTabTables() {
		// Pickle round-4 M2 option A: leading whitespace (spaces OR tabs) on
		// #+ lines and table pipes is structural, not prose.
		$doc = $this->parse( "- item\n  #+NAME: t1\n" );
		$this->assertSame( [ 'Item', 'OrgDirective' ], $this->refs( $doc['children'] ) );
		$this->assertSame( 'NAME', $doc['children'][1]['keyword'] );
		$tabbed = $this->parse( "\t| a | b |\n\t| 1 | 2 |\n" );
		$this->assertSame( [ 'Table' ], $this->refs( $tabbed['children'] ), 'tab-indented rows still one table' );
		$cells = array_map( function ( $c ) { return $c['text']; }, $tabbed['children'][0]['children'][0]['children'] );
		$this->assertSame( [ 'a', 'b' ], $cells );
		$indLit = $this->parse( "  #+begin_quote\n  hello\n  #+end_quote\n" );
		$this->assertSame( [ 'OrgLiteral' ], $this->refs( $indLit['children'] ) );
		$this->assertSame( "  hello", $indLit['children'][0]['text'], 'interior keeps its own indent' );
	}
}
