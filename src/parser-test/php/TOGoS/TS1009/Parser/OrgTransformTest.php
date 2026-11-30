<?php

/**
 * Tests for the transform pass: free-standing OrgDirective siblings get
 * ASSOCIATED with their target elements (affiliated keywords -> the next
 * block, TBLFM -> the preceding table, preamble file-keywords -> a
 * Metadata wrapper). Parser tests stay parser-only; emission byte-equality
 * is pinned in the emitter suites.
 *
 * @see TOGoS_TS1009_Parser_OrgTransform
 */
class TOGoS_TS1009_Parser_OrgTransformTest extends TOGoS_SimplerTest_TestCase
{
	private function parse( $org ) {
		return TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $org ), 't.org' ) );
	}

	private function refs( $nodes ) {
		return array_map( function ( $n ) {
			return str_replace( TOGoS_TS1009_Common_NodeTypes::SPACE.'NodeType:', '', $n['classRef'] );
		}, $nodes );
	}

	public function testAssociateKeepsAllWrapperChildren() {
		// pickle r9 M4: a (malformed) wrapper with 2+ children merges to a
		// Fragment instead of losing siblings — same rule as Taint::untaint
		$nt = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$para = function ( $text ) use ( $nt ) {
			return [ 'classRef' => $nt.'Paragraph', 'children' => [
				[ 'classRef' => $nt.'Text', 'text' => $text ] ] ];
		};
		$out = TOGoS_TS1009_Parser_OrgTransform::associate( [
			'classRef' => $nt.'Tainted', 'children' => [ $para( 'a' ), $para( 'b' ) ],
		] );
		$this->assertSame( $nt.'Tainted', $out['classRef'] );
		$this->assertSame( $nt.'Fragment', $out['children'][0]['classRef'], 'merged, not truncated' );
		$this->assertSame( 2, count( $out['children'][0]['children'] ) );
	}

	public function testAffiliatedNameAttachesToAdjacentTable() {
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+NAME: t1\n| a |\n| 1 |\n" ) );
		$this->assertSame( [ 'Table' ], $this->refs( $tree['children'] ), 'directive consumed' );
		$aff = $tree['children'][0]['affiliated'] ?? [];
		$this->assertSame( 1, count( $aff ) );
		$this->assertSame( 'NAME', $aff[0]['keyword'], 'verbatim spelling kept' );
		$this->assertSame( 't1', $aff[0]['value'] );
		// the moved node keeps its original span ("#+NAME: t1" is 10 bytes)
		$this->assertSame( [ 0, 10 ], [ $aff[0]['sourceLocation']['startByte'], $aff[0]['sourceLocation']['endByte'] ] );
	}

	public function testTblnameSynonymKeepsSpelling() {
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+TBLNAME: legacy\n| a |\n" ) );
		$this->assertSame( 'TBLNAME', $tree['children'][0]['affiliated'][0]['keyword'] );
	}

	public function testBlankLineBetweenBreaksAssociation() {
		// affiliation requires the directive to END on the line right above
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+NAME: t1\n\n| a |\n" ) );
		$this->assertSame( [ 'OrgDirective', 'Table' ], $this->refs( $tree['children'] ) );
		$this->assertFalse( isset( $tree['children'][1]['affiliated'] ) );
	}

	public function testCaptionThenNameChainOntoOneTable() {
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+CAPTION: the cap\n#+NAME: t1\n| a |\n" ) );
		$this->assertSame( [ 'Table' ], $this->refs( $tree['children'] ) );
		$aff = $tree['children'][0]['affiliated'];
		$this->assertSame( [ 'CAPTION', 'NAME' ], [ $aff[0]['keyword'], $aff[1]['keyword'] ],
			'source order preserved' );
	}

	public function testAffiliatedRunNotEndingOnElementStays() {
		// nothing follows the NAME line: it remains a free-standing directive
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate( $this->parse( "#+NAME: orphan\n" ) );
		$this->assertSame( [ 'OrgDirective' ], $this->refs( $tree['children'] ) );
	}

	public function testAffiliatedFollowedByHeadingStays() {
		// affiliated keywords target elements, never sections
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+NAME: x\n* Heading\n" ) );
		$this->assertSame( [ 'OrgDirective', 'Section' ], $this->refs( $tree['children'] ) );
	}

	public function testTblfmAttachesToPrecedingTable() {
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "| a |\n| 1 |\n#+TBLFM: $2=v(sum)\n" ) );
		$this->assertSame( [ 'Table' ], $this->refs( $tree['children'] ) );
		$after = $tree['children'][0]['affiliatedAfter'] ?? [];
		$this->assertSame( 'TBLFM', $after[0]['keyword'] );
	}

	public function testTblfmWithoutTableAboveStays() {
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "prose\n#+TBLFM: $2=v(sum)\n" ) );
		$this->assertSame( [ 'Paragraph', 'OrgDirective' ], $this->refs( $tree['children'] ) );
	}

	public function testPreambleWrapsIntoMetadata() {
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+TITLE: Doc\n#+DATE: today\n\ntext\n" ) );
		$this->assertSame( [ 'Metadata', 'Paragraph' ], $this->refs( $tree['children'] ) );
		$meta = $tree['children'][0];
		$this->assertSame( 'orgHeader', $meta['flavor'] );
		$this->assertSame( [ 'TITLE', 'DATE' ],
			[ $meta['children'][0]['keyword'], $meta['children'][1]['keyword'] ] );
		// wrapper span covers both directive lines (ancestor-covers-children)
		$this->assertSame( 0, $meta['sourceLocation']['startByte'] );
		$this->assertSame( $meta['children'][1]['sourceLocation']['endByte'],
			$meta['sourceLocation']['endByte'] );
	}

	public function testMidDocumentKeywordStaysStandalone() {
		// file keywords only mean something up front
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "text\n\n#+TITLE: late\n" ) );
		$this->assertSame( [ 'Paragraph', 'OrgDirective' ], $this->refs( $tree['children'] ) );
	}

	public function testUnknownKeywordAlwaysStandalone() {
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+FOO: bar\n| a |\n" ) );
		$this->assertSame( [ 'OrgDirective', 'Table' ], $this->refs( $tree['children'] ) );
	}

	public function testAssociationInsideSectionAndRecursion() {
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "* H\n#+NAME: t\n| a |\n" ) );
		$sec = $tree['children'][0];
		$this->assertSame( [ 'Headline', 'Table' ], $this->refs( $sec['children'] ) );
		$this->assertSame( 'NAME', $sec['children'][1]['affiliated'][0]['keyword'] );
	}

	public function testAttrKeywordChainsToo() {
		// vocab lists ATTR_* among affiliated keywords (org's own rule)
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+ATTR_HTML: :width 100\n| a |\n" ) );
		$this->assertSame( 'ATTR_HTML', $tree['children'][0]['affiliated'][0]['keyword'] );
	}

	public function testConsecutiveTblfmLinesBothChain() {
		// pickle round-6 M1: org concatenates multi-line TBLFM formulas;
		// adjacency must chain off the last attached line, not the table
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "| a |\n#+TBLFM: $1=1\n#+TBLFM: $2=2\n" ) );
		$this->assertSame( [ 'Table' ], $this->refs( $tree['children'] ) );
		$after = $tree['children'][0]['affiliatedAfter'] ?? [];
		$this->assertSame( 2, count( $after ), 'both TBLFM lines attach' );
		$this->assertSame( [ '$1=1', '$2=2' ], [ $after[0]['value'], $after[1]['value'] ] );
	}

	public function testTransformIsIdempotent() {
		$once = TOGoS_TS1009_Parser_OrgTransform::associate(
			$this->parse( "#+TITLE: Doc\n\n#+NAME: t\n| a |\n| 1 |\n#+TBLFM: x\n" ) );
		$twice = TOGoS_TS1009_Parser_OrgTransform::associate( $once );
		$this->assertEquals( $once, $twice, 'already-associated trees are untouched' );
	}

	public function testHeadlineLevelAndContentUntouched() {
		$src = "#+CAPTION: c\n| a |\n\n* H\nbody\n";
		$tree = TOGoS_TS1009_Parser_OrgTransform::associate( $this->parse( $src ) );
		$this->assertSame( [ 'Table', 'Section' ], $this->refs( $tree['children'] ) );
		$headline = $tree['children'][1]['children'][0];
		$this->assertSame( 'Headline', str_replace( TOGoS_TS1009_Common_NodeTypes::SPACE.'NodeType:', '', $headline['classRef'] ) );
		$this->assertSame( 1, $headline['level'], 'level pinned without a vacuous default' );
	}
}
