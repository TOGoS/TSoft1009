<?php

/**
 * Tests for the v0.1 "glaring gaps" batch: ordered list items (both
 * spellings), checkbox/task state, and horizontal rules -- all corpus-
 * demanded (100 ordered / 970 checkbox / 38 rule hits in ProjectNotes2).
 *
 * @see TOGoS_TS1009_Parser_OrgParser
 * @see TOGoS_TS1009_Parser_MarkdownParser
 */
class TOGoS_TS1009_Parser_ItemKindsTest extends TOGoS_SimplerTest_TestCase
{
	private function refs( $nodes ) {
		return array_map( function ( $n ) {
			return str_replace( TOGoS_TS1009_Common_NodeTypes::SPACE.'NodeType:', '', $n['classRef'] );
		}, $nodes );
	}

	private function firstText( $node ) {
		foreach( $node['children'] ?? [] as $c ) {
			if( ( $c['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TEXT ) return $c['text'];
		}
		return null;
	}

	public function testOrgOrderedItems() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "1) wash\n2) dry\n", 'k.org' ) );
		$this->assertSame( [ 'Item', 'Item' ], $this->refs( $doc['children'] ) );
		$this->assertSame( '1)', $doc['children'][0]['marker'], 'verbatim marker spelling' );
		$this->assertSame( 'wash', $this->firstText( $doc['children'][0] ) );
		$this->assertSame( 8, $doc['children'][1]['sourceLocation']['startByte'],
			'second item line begins at byte 8' );
	}

	public function testMdOrderedItemsDotSpelling() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( "1. wash\n2. dry\n", 'k.md' ) );
		$this->assertSame( [ 'Item', 'Item' ], $this->refs( $doc['children'] ) );
		$this->assertSame( '1.', $doc['children'][0]['marker'] );
	}

	public function testDecimalishWordsStayProse() {
		// "3.14 is pi" must NOT become a list
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( "3.14 is pi\n", 'k.md' ) );
		$this->assertSame( [ 'Paragraph' ], $this->refs( $doc['children'] ) );
	}

	public function testCheckboxStateParsedIntoProperty() {
		foreach( [ ' ', 'x', 'X', '-' ] as $cb ) {
			$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "- [$cb] task body\n", 't.org' ) );
			$item = $doc['children'][0];
			$this->assertSame( $cb, $item['checkbox'], "checkbox '$cb' recorded" );
			$this->assertSame( 'task body', $this->firstText( $item ), 'text excludes the box' );
		}
	}

	public function testNoCheckboxPropertyWhenPlain() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "- plain\n", 'p.org' ) );
		$this->assertFalse( isset( $doc['children'][0]['checkbox'] ) );
	}

	public function testBracketedWordIsNotACheckbox() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "- [ref] link-ish text\n", 'r.org' ) );
		$this->assertFalse( isset( $doc['children'][0]['checkbox'] ) );
		$this->assertSame( '[ref] link-ish text', $this->firstText( $doc['children'][0] ) );
	}

	public function testCheckboxUnderOrderedMarker() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( "1. [X] done step\n", 't.md' ) );
		$item = $doc['children'][0];
		$this->assertSame( 'X', $item['checkbox'] );
		$this->assertSame( '1.', $item['marker'] );
	}

	public function testCheckboxEmptyBody() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "- [ ]\n", 'e.org' ) );
		$this->assertSame( ' ', $doc['children'][0]['checkbox'] );
		$this->assertNull( $this->firstText( $doc['children'][0] ) );
	}

	public function testOrgHorizontalRule() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "before\n\n-----\n\nafter\n", 'h.org' ) );
		$this->assertSame( [ 'Paragraph', 'HorizontalRule', 'Paragraph' ], $this->refs( $doc['children'] ) );
		$this->assertSame( '-----', $doc['children'][1]['text'], 'verbatim spelling' );
	}

	public function testMdHorizontalRuleVariants() {
		foreach( [ '---', '***', '___' ] as $rule ) {
			$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( "a\n\n$rule\n\nb\n", 'h.md' ) );
			$this->assertSame( [ 'Paragraph', 'HorizontalRule', 'Paragraph' ],
				$this->refs( $doc['children'] ), "md rule '$rule'" );
		}
	}

	public function testFourDashesNotAnOrgRule() {
		// org's rule needs five or more dashes
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "----\n", 'h.org' ) );
		$this->assertSame( [ 'Paragraph' ], $this->refs( $doc['children'] ) );
	}

	public function testCheckboxSpanStillStartsAtBracket() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "- [ ] task\n", 's.org' ) );
		$text = $doc['children'][0]['children'][0];
		$this->assertSame( [ 6, 10 ], [ $text['sourceLocation']['startByte'], $text['sourceLocation']['endByte'] ],
			'text span skips "- [ ] " (6 bytes) to the real content' );
	}
}
