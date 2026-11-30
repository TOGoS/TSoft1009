<?php

/**
 * Tests for the simplified org parser: blob -> Document node tree.
 *
 * v1 subset: headlines (nesting content into Sections), paragraphs (soft
 * newlines folded to spaces), plain lists with '*'/'-'/'+' markers nested by
 * indentation, and item continuation lines. No inline emphasis, links,
 * tables, src blocks, drawers or keywords yet -- those lines arrive as
 * paragraph/text content and will be refined in later commits.
 *
 * @see TOGoS_TS1009_Parser_OrgParser
 */
class TOGoS_TS1009_Parser_OrgParserTest extends TOGoS_SimplerTest_TestCase
{
	private function parse( $orgText ) {
		return TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $orgText ), 'test.org' ) );
	}


	private function text( $s ) {
		return [ 'classRef' => 'tag:nuke24.net,2026-11:s46c15005:NodeType:Text', 'text' => $s ];
	}

	public function testHeadlineNestsContentIntoSection() {
		$doc = TOGoS_TS1009_Common_TestSupport::stripLocations( $this->parse( "* Top\nIntro text.\n" ) );
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$this->assertEquals( [
			'classRef' => $type.'Document',
			'children' => [
				[ 'classRef' => $type.'Section',
					'children' => [
						[ 'classRef' => $type.'Headline', 'level' => 1,
							'children' => [ $this->text( 'Top' ) ] ],
						[ 'classRef' => $type.'Paragraph',
							'children' => [ $this->text( 'Intro text.' ) ] ],
					] ],
			],
		], $doc, 'headline + following paragraph' );
	}

	public function testSectionNestingByLevel() {
		$parsed = $this->parse( "* A\na1\n** B\nb1\n* C\nc1\n" );
		$this->assertEquals( 2, count( $parsed['children'] ), 'C closes B and A as siblings' );
		$b = $parsed['children'][0]['children']; // A's children: Headline, para, Section(B)
		$this->assertEquals( 'tag:nuke24.net,2026-11:s46c15005:NodeType:Section', $b[2]['classRef'] );
		$this->assertEquals( 2, $b[2]['children'][0]['level'], 'B is level 2 inside A' );
	}

	public function testLeadingParagraphBeforeAnyHeadline() {
		$doc = $this->parse( "Preamble.\n* Later\n" );
		$this->assertEquals( 'tag:nuke24.net,2026-11:s46c15005:NodeType:Paragraph',
			$doc['children'][0]['classRef'], 'bare blocks may live directly under Document' );
	}

	public function testSoftNewlinesFoldIntoSpaces() {
		$doc = $this->parse( "one\ntwo\n\nthree\n" );
		$paras = $doc['children'];
		$this->assertEquals( 2, count( $paras ) );
		$this->assertEquals( 'one two', $paras[0]['children'][0]['text'],
			'canonicalization keeps Text single-line -> round-trip fixpoint' );
		$this->assertEquals( 'three', $paras[1]['children'][0]['text'] );
	}

	public function testListMarkersAndNesting() {
		$doc = TOGoS_TS1009_Common_TestSupport::stripLocations( $this->parse( "- a\n  + b\n  + c\n- d\n" ) );
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$this->assertEquals( [
			'classRef' => $type.'Document',
			'children' => [
				[ 'classRef' => $type.'Item', 'marker' => '-',
					'children' => [ $this->text( 'a' ),
						[ 'classRef' => $type.'Item', 'marker' => '+', 'children' => [ $this->text( 'b' ) ] ],
						[ 'classRef' => $type.'Item', 'marker' => '+', 'children' => [ $this->text( 'c' ) ] ],
					] ],
				[ 'classRef' => $type.'Item', 'marker' => '-', 'children' => [ $this->text( 'd' ) ] ],
			],
		], $doc );
	}

	public function testItemContinuationLinesFold() {
		$doc = $this->parse( "- a\n  still a\n- b\n" );
		$this->assertEquals( 'a still a', $doc['children'][0]['children'][0]['text'],
			'indented non-marker lines continue the innermost item' );
		$this->assertEquals( 'b', $doc['children'][1]['children'][0]['text'] );
	}

	public function testAncestorAndDocumentSpans() {
		// Review M2/M3: a parent Item's span must cover nested children, and
		// the Document root must carry a span over first..last content
		// (the blank line closes the list, so "x" is a sibling Paragraph).
		$doc = $this->parse( "- a\n  - b\n\nx\n" );
		$parentItem = $doc['children'][0];
		$this->assertEquals( [ 0, 9 ], [ $parentItem['sourceLocation']['startByte'],
			$parentItem['sourceLocation']['endByte'] ], 'parent spans through nested item' );
		$this->assertEquals( 'Paragraph',
			str_replace( 'tag:nuke24.net,2026-11:s46c15005:NodeType:', '', $doc['children'][1]['classRef'] ) );
		$this->assertEquals( [ 0, 12 ], [ $doc['sourceLocation']['startByte'],
			$doc['sourceLocation']['endByte'] ], 'document covers all content lines' );
	}

	public function testStarSpaceAtColumnZeroIsHeadlineNotList() {
		// Matches real org precedence: "* foo" (col 0, space) is a headline;
		// a list needs -, +, or an indented *.
		$doc = $this->parse( "* one\n* two\n" );
		$this->assertEquals( 2, count( $doc['children'] ) );
		$this->assertEquals( 'tag:nuke24.net,2026-11:s46c15005:NodeType:Section',
			$doc['children'][0]['classRef'] );
	}

	public function testIndentedStarIsList() {
		$doc = $this->parse( " * x\n" );
		$this->assertEquals( 'tag:nuke24.net,2026-11:s46c15005:NodeType:Item',
			$doc['children'][0]['classRef'] );
		$this->assertEquals( '*', $doc['children'][0]['marker'] );
	}

	public function testTodoKeywordStaysRawText() {
		$doc = $this->parse( "** TODO thing\n" );
		$headline = $doc['children'][0]['children'][0];
		$this->assertEquals( 'TODO thing', $headline['children'][0]['text'],
			'v1 records raw title; status classification comes with #+TODO handling' );
	}

	public function testEmptyInputYieldsEmptyDocument() {
		$doc = $this->parse( '' );
		$this->assertEquals( 'tag:nuke24.net,2026-11:s46c15005:NodeType:Document', $doc['classRef'] );
		$this->assertEquals( [], $doc['children'] );
	}

	public function testSourceLocationsSpanBlocks() {
		// "* Hi\nPara.\n" -- headline covers its whole line (stars included);
		// the section retroactively spans through its last content line.
		$doc = $this->parse( "* Hi\nPara.\n" );
		$section = $doc['children'][0];
		$headline = $section['children'][0];
		$para = $section['children'][1];
		$this->assertEquals( [0, 0, 4, 0], [
			$headline['sourceLocation']['startByte'], $headline['sourceLocation']['startLine'],
			$headline['sourceLocation']['endByte'], $headline['sourceLocation']['endLine'],
		], 'headline: "* Hi" = bytes 0..4, line 0' );
		$this->assertEquals( [5, 1, 10, 1], [
			$para['sourceLocation']['startByte'], $para['sourceLocation']['startLine'],
			$para['sourceLocation']['endByte'], $para['sourceLocation']['endLine'],
		], 'paragraph: "Para." after the LF' );
		$this->assertEquals( [0, 10], [
			$section['sourceLocation']['startByte'], $section['sourceLocation']['endByte'],
		], 'section end patched retroactively at close' );
		$this->assertEquals( 'test.org', $para['sourceLocation']['source'], 'sourceRef threaded through' );
	}
}
