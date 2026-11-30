<?php

/**
 * Tests for the simplified markdown parser (GFM-ish subset).
 *
 * v1 grammar: ATX headings (#..######, up to 3 leading spaces, optional
 * trailing hash fences), paragraphs with single-space soft-break folding,
 * unordered lists (-/+/ *) nested by indentation with marker preserved,
 * fenced code (``` or ~~~, info string first word = language), and inline
 * **bold** and __bold__, *em* and _em_, `code`, ~~del~~,
 * [t](u "optional title"), ![alt](u). Not handled (carried as text): indented code blocks, setext
 * headings, blockquotes, tables, reference links, autolinks, raw HTML.
 *
 * @see TOGoS_TS1009_Parser_MarkdownParser
 */
class TOGoS_TS1009_Parser_MarkdownParserTest extends TOGoS_SimplerTest_TestCase
{
	private const T = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';

	private function parse( $md ) {
		return TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( $md ), 'test.md' ) );
	}

	private function refs( $nodes ) {
		return array_map( function ( $n ) { return str_replace( self::T, '', $n['classRef'] ); }, $nodes );
	}

	public function testHeadingsNestLikeOrg() {
		$doc = $this->parse( "# A\n\ntext\n\n## B\n\nmore\n\n# C\n" );
		$this->assertSame( [ 'Section', 'Section' ], $this->refs( $doc['children'] ) );
		$innerA = $doc['children'][0]['children'];
		$this->assertSame( [ 'Headline', 'Paragraph', 'Section' ], $this->refs( $innerA ) );
		$this->assertSame( 2, $innerA[2]['children'][0]['level'], 'B is level 2 under A' );
	}

	public function testHeadingTrailingHashesStripped() {
		$doc = $this->parse( "## Title ##\n" );
		$this->assertSame( 'Title', $doc['children'][0]['children'][0]['children'][0]['text'] );
	}

	public function testParagraphsFoldSoftBreaks() {
		$doc = $this->parse( "one\ntwo\n\nthree\n" );
		$this->assertSame( [ 'Paragraph', 'Paragraph' ], $this->refs( $doc['children'] ) );
		$this->assertSame( 'one two', $doc['children'][0]['children'][0]['text'] );
	}

	public function testListsMarkersAndNesting() {
		$doc = $this->parse( "- a\n  + b\n- c\n" );
		$this->assertSame( [ 'Item', 'Item' ], $this->refs( $doc['children'] ) );
		$a = $doc['children'][0];
		$this->assertSame( '-', $a['marker'] );
		$this->assertSame( [ 'Text', 'Item' ], $this->refs( $a['children'] ) );
		$this->assertSame( '+', $a['children'][1]['marker'], 'nested marker preserved' );
	}

	public function testFencedCodeBlock() {
		$doc = $this->parse( "```php\n<?php\necho 1;\n```\n" );
		$this->assertSame( [ 'CodeBlock' ], $this->refs( $doc['children'] ) );
		$block = $doc['children'][0];
		$this->assertSame( 'php', $block['language'] );
		$this->assertSame( "<?php\necho 1;", $block['children'][0]['text'], 'interior verbatim, newlines kept' );
		$this->assertSame( [ 0, 24 ], [ $block['sourceLocation']['startByte'], $block['sourceLocation']['endByte'] ],
			'span covers both fences' );
	}

	public function testTildeFenceAndBlankInterior() {
		$doc = $this->parse( "~~~\na\n\nb\n~~~\n" );
		$this->assertSame( [ 'CodeBlock' ], $this->refs( $doc['children'] ) );
		$this->assertSame( "a\n\nb", $doc['children'][0]['children'][0]['text'],
			'blank lines inside a fence are code, not block breaks' );
		$this->assertFalse( isset( $doc['children'][0]['language'] ), 'bare fence has no language key' );
	}

	public function testUnclosedFenceFlushesAtEof() {
		$doc = $this->parse( "```\nx\n" );
		$this->assertSame( [ 'CodeBlock' ], $this->refs( $doc['children'] ) );
		$this->assertSame( 'x', $doc['children'][0]['children'][0]['text'] );
	}

	public function testInlineMdForms() {
		$doc = $this->parse( "a **b** _c_ `d` ~~e~~ [f](http://g) ![i](j.png) end\n" );
		$kids = $doc['children'][0]['children'];
		$this->assertSame(
			[ 'Text', 'Strong', 'Text', 'Emphasis', 'Text', 'CodeSpan', 'Text',
				'StrikeThrough', 'Text', 'Link', 'Text', 'Image', 'Text' ],
			$this->refs( $kids ) );
		$this->assertSame( 'http://g', $kids[9]['url'] );
		$this->assertSame( 'f', $kids[9]['children'][0]['text'] );
		$this->assertSame( 'j.png', $kids[11]['url'], 'image url verbatim' );
	}

	public function testInlineLinkTitleIgnoredButUrlClean() {
		$doc = $this->parse( "[t](http://u \"the title\")\n" );
		$this->assertSame( 'http://u', $doc['children'][0]['children'][0]['url'] );
	}

	public function testBalancedParensInDestinations() {
		// CommonMark rule: parens are URL chars; the destination ends at
		// the BALANCED close, not the first one (javascript:alert(1) et al)
		$doc = $this->parse( "[x](javascript:alert(1)) and [y](foo(bar)baz)\n" );
		$kids = $doc['children'][0]['children'];
		$this->assertSame( [ 'Link', 'Text', 'Link' ], $this->refs( $kids ) );
		$this->assertSame( 'javascript:alert(1)', $kids[0]['url'] );
		$this->assertSame( 'foo(bar)baz', $kids[2]['url'] );
	}

	public function testEscapesAndAngleDestinations() {
		$doc = $this->parse( "[z](a\\)b) [q](<a b>) [w](x\\)y(z))\n" );
		$kids = $doc['children'][0]['children'];
		$this->assertSame( 'a)b', $kids[0]['url'], 'escaped paren, balanced close' );
		$this->assertSame( 'a b', $kids[2]['url'], 'angle-bracket form allows spaces' );
		$this->assertSame( 'x)y(z)', $kids[4]['url'], 'escape then balanced pair' );
	}

	public function testNestedBracketsInLinkLabel() {
		$doc = $this->parse( "[a [b] c](u) and [d\\]e](v)\n" );
		$kids = $doc['children'][0]['children'];
		$this->assertSame( 'a [b] c', $kids[0]['children'][0]['text'] );
		$this->assertSame( 'd]e', $kids[2]['children'][0]['text'], 'escaped ] in label' );
	}

	public function testMultiLevelLabelNesting() {
		$doc = $this->parse( "[a [b [c] d] e](u)\n" );
		$this->assertSame( 'a [b [c] d] e', $doc['children'][0]['children'][0]['children'][0]['text'] );
	}

	public function testDeepUnbalancedBracketsScanCleanly() {
		// Nesting is unrolled, not recursive: a huge bracket run must not
		// trip a PCRE resource abort (which once silently truncated
		// tokenization, losing every construct after it in the paragraph)
		$doc = $this->parse( "see [ok](http://x.example/) then ".str_repeat( '[', 60000 )." done\n" );
		$kids = $doc['children'][0]['children'];
		$links = array_values( array_filter( $kids, function ( $k ) {
			return substr( $k['classRef'], -4 ) === 'Link';
		} ) );
		$this->assertSame( 1, count( $links ), 'the valid link survives the run' );
		$this->assertSame( 'http://x.example/', $links[0]['url'] );
		$this->assertTrue( substr( end( $kids )['text'], -4 ) === 'done', 'tail text intact' );
	}

	public function testMalformedAngleDestinationIsNotALink() {
		// CommonMark: a destination starting with '<' must use (and
		// close) the angle form; otherwise the construct is not a link
		$doc = $this->parse( "[x](<a>b<c>) [y](<a>b) end\n" );
		$refs = array_map( function ( $k ) {
			return substr( $k['classRef'], strrpos( $k['classRef'], ':' ) + 1 );
		}, $doc['children'][0]['children'] );
		$this->assertSame( [ 'Text' ], array_unique( $refs ), 'no links forged: '.json_encode( $refs ) );
		$this->assertSame( "[x](<a>b<c>) [y](<a>b) end", $doc['children'][0]['children'][0]['text'] );
	}

	public function testUnderscoreSnakeCaseUntouched() {
		$doc = $this->parse( "snake_case_word and **bold_word**\n" );
		$this->assertSame( [ 'Text', 'Strong' ], $this->refs( $doc['children'][0]['children'] ) );
		$this->assertSame( 'bold_word', $doc['children'][0]['children'][1]['children'][0]['text'] );
	}

	public function testEmptyHeadingIsClean() {
		// Pickle 3 M1: bare "###" must parse without warnings (trailing
		// non-participating groups are truncated under PREG_OFFSET_CAPTURE).
		$warnings = [];
		set_error_handler( function ( $no, $msg ) use ( &$warnings ) {
			$warnings[] = $msg; return true;
		}, E_ALL );
		try {
			$doc = $this->parse( "###\n" );
		} finally {
			restore_error_handler();
		}
		$this->assertSame( [], $warnings, 'no undefined-key noise' );
		$headline = $doc['children'][0]['children'][0];
		$this->assertSame( 3, $headline['level'] );
		$this->assertSame( [], $headline['children'], 'empty title means no Text child' );
	}

	public function testFenceNestsInsideItem() {
		$doc = $this->parse( "- item\n  ```\n  code\n  ```\n" );
		$item = $doc['children'][0];
		$this->assertSame( [ 'Text', 'CodeBlock' ], $this->refs( $item['children'] ),
			'fence nested inside an item' );
		$this->assertSame( 'code', $item['children'][1]['children'][0]['text'], 'fence indent stripped' );
	}
}
