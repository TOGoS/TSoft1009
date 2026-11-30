<?php

/**
 * Tests for org INLINE markup parsing (v1: no nesting inside inline spans).
 *
 * Grammar (org-style flanking rules, single pass, first match wins):
 *   *bold*, /italic/, _underline_, +strike+, ~code~, =verbatim=
 *   [[url]] and [[url][description]] (also [[url][desc]][[file]] form ignored)
 *   [[file:x.pdf][label]] -> same Link node (targets stay verbatim strings;
 *   URI percent-decoding is the consumer's job, v1)
 *
 * Plain runs between markup become Text nodes; the line-folding rule still
 * applies (new fold-spaces land in the first segment that spans a break,
 * including INSIDE a markup span's text -- pinned by testFoldSpaceInsideMarkup).
 *
 * @see TOGoS_TS1009_Parser_OrgParser
 */
class TOGoS_TS1009_Parser_OrgInlineParserTest extends TOGoS_SimplerTest_TestCase
{
	private const T = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';

	private function paraChildren( $line ) {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $line."\n" ), 'i.org' ) );
		return $doc['children'][0]['children']; // Paragraph
	}

	private function refs( $nodes ) {
		return array_map( function ( $n ) { return str_replace( self::T, '', $n['classRef'] ); }, $nodes );
	}

	public function testEmphasisWithPlainTextRuns() {
		$kids = $this->paraChildren( 'Start *bold* end.' );
		$this->assertEquals( [ 'Text', 'Strong', 'Text' ], $this->refs( $kids ) );
		$this->assertSame( 'Start ', $kids[0]['text'] );
		$this->assertSame( 'bold', $kids[1]['children'][0]['text'] );
		$this->assertSame( ' end.', $kids[2]['text'] );
		// "Start *bold* end.": stars at bytes 6 and 11, so span is [6, 12).
		$this->assertSame( [ 6, 12 ], [
			$kids[1]['sourceLocation']['startByte'], $kids[1]['sourceLocation']['endByte'],
		], 'span covers markers' );
		$this->assertSame( [ 0, 6 ], [
			$kids[0]['sourceLocation']['startByte'], $kids[0]['sourceLocation']['endByte'],
		], 'text run ends where the marker starts' );
	}

	public function testAllInlineTypes() {
		$kids = $this->paraChildren( "/it/ _u_ +s+ ~c~ =v=" );
		$this->assertEquals(
			[ 'Emphasis', 'Text', 'Underline', 'Text', 'StrikeThrough', 'Text', 'CodeSpan', 'Text', 'CodeSpan' ],
			$this->refs( $kids ), 'markup spans interleaved with separator Text runs; both code spellings -> CodeSpan' );
		$bodies = [];
		foreach( $kids as $k ) if( ( $k['classRef'] ?? '' ) !== self::T.'Text' ) $bodies[] = $k['children'][0]['text'];
		$this->assertSame( [ 'it', 'u', 's', 'c', 'v' ], $bodies );
	}

	public function testCodeContentVerbatim() {
		$kids = $this->paraChildren( "~a *b* c~" );
		$this->assertSame( 'a *b* c', $kids[0]['children'][0]['text'],
			'no markup processing inside code spans' );
	}

	public function testFlankingGuards() {
		$this->assertEquals( [ 'Text' ], $this->refs( $this->paraChildren( '2 * 3 = 6' ) ),
			'operator stars never pair up (flanking rules)' );
		$this->assertEquals( [ 'Text' ], $this->refs( $this->paraChildren( 'a*b*c' ) ),
			'intra-word emphasis not v1' );
		$this->assertEquals( [ 'Text' ], $this->refs( $this->paraChildren( 'no close *here' ) ),
			'unpaired marker stays literal' );
		$this->assertEquals( [ 'Text', 'Strong', 'Text' ], $this->refs( $this->paraChildren( 'see *five*.' ) ),
			'control: flanked pairing still works' );
	}

	public function testLinks() {
		$kids = $this->paraChildren( 'see [[https://example.org/x][the site]] ok' );
		$this->assertEquals( [ 'Text', 'Link', 'Text' ], $this->refs( $kids ) );
		$this->assertSame( 'https://example.org/x', $kids[1]['url'], 'target verbatim' );
		$this->assertSame( 'the site', $kids[1]['children'][0]['text'], 'description as text' );
		$solo = $this->paraChildren( '[[https://a.b]]' );
		$this->assertSame( 'https://a.b', $solo[0]['url'] );
		$this->assertSame( 'https://a.b', $solo[0]['children'][0]['text'],
			'bare links self-label' );
	}

	public function testEscapedBracketsInPath() {
		// Emacs 30.1 org-link-bracket-re semantics: the path carries
		// backslash escapes; the title is lazy text terminated by ']'
		// then the closing ']', so in '[[foo\[xyz\]][bar[zyx]]]' the
		// title is 'bar[zyx' and a literal ']' follows the link.
		$kids = $this->paraChildren( '[[foo\\[xyz\\]][bar[zyx]]]' );
		$this->assertSame( 'Link', str_replace( self::T, '', $kids[0]['classRef'] ) );
		$this->assertSame( 'foo[xyz]', $kids[0]['url'], 'path escapes decoded' );
		$this->assertSame( 'bar[zyx', $kids[0]['children'][0]['text'], 'title to first ]]' );
		$this->assertSame( ']', $kids[1]['text'], 'trailing bracket is text' );
	}

	public function testEmacsContrastLinkForms() {
		// negative forms measured against org-element (Emacs 30.1)
		$kids = $this->paraChildren( '[[u][]]' );
		$this->assertSame( 'Text', str_replace( self::T, '', $kids[0]['classRef'] ), 'empty title: not a link' );
		$kids = $this->paraChildren( '[[a[b]]]' );
		$this->assertSame( 'Text', str_replace( self::T, '', $kids[0]['classRef'] ), 'raw [ in path: not a link' );
		$kids = $this->paraChildren( '[[u][a]]]b' );
		$this->assertSame( 'u', $kids[0]['url'] );
		$this->assertSame( 'a', $kids[0]['children'][0]['text'], 'title closes at first ]] like Emacs' );
	}

	public function testEscapedSpaceInPath() {
		// org-element keeps '\ ' verbatim in :path (org-link-unescape-path
		// decodes only '\[', '\]', '\\'), so the backslash survives
		$kids = $this->paraChildren( '[[a\\ b]]' );
		$this->assertSame( 'a\\ b', $kids[0]['url'] );
	}

	public function testImages() {
		$kids = $this->paraChildren( '![[pic.png][alt text]]' );
		$this->assertEquals( [ 'Image' ], $this->refs( $kids ) );
		$this->assertSame( 'pic.png', $kids[0]['url'] );
		$this->assertSame( 'alt text', $kids[0]['children'][0]['text'] );
	}

	public function testFoldSpaceInsideMarkup() {
		$kids = $this->paraChildren( "*bo\nld*" );
		$this->assertSame( 'Strong', $kids[0]['classRef'] === self::T.'Strong' ? 'Strong' : 'wrong' );
		$this->assertSame( 'bo ld', $kids[0]['children'][0]['text'],
			'the fold space lands inside the markup run' );
		$this->assertSame( [ 0, 7 ], [
			$kids[0]['sourceLocation']['startByte'], $kids[0]['sourceLocation']['endByte'],
		], 'span covers both lines; the newline byte is skipped, fold space not counted' );
	}

	public function testItemsGetInlineToo() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "- a *b* c\n" ), 'm.org' ) );
		$item = $doc['children'][0];
		$this->assertEquals( [ 'Text', 'Strong', 'Text' ], $this->refs( $item['children'] ) );
	}

	public function testHeadlineTitlesParseInline() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "* The *big* day\n" ), 'h.org' ) );
		$headline = $doc['children'][0]['children'][0];
		$this->assertEquals( [ 'Text', 'Strong', 'Text' ], $this->refs( $headline['children'] ) );
	}

	public function testLeadingCrKeepsSpansInLockstepWithTrim() {
		// Pickle 2 M3: strspn(" \t") and trim() disagree on lone CR; absStart
		// must skip exactly what trim skipped. "\rabc *d*": CR=0, a=1, *=5.
		$kids = $this->paraChildren( "\rabc *d*" );
		$strong = $kids[1] ?? null;
		$this->assertSame( self::T.'Strong', $strong['classRef'] ?? 'no strong' );
		$this->assertSame( [ 5, 8 ], [
			$strong['sourceLocation']['startByte'], $strong['sourceLocation']['endByte'],
		], 'the *d* at bytes 5..8; the old strspn math gave 4..7' );
		$this->assertSame( [ 1, 5 ], [
			$kids[0]['sourceLocation']['startByte'], $kids[0]['sourceLocation']['endByte'],
		], 'leading Text starts after the trimmed CR' );
	}

	public function testEmptyRegionsRejected() {
		// Pickle 2 L6: the parse() contract invites callers; empty regions
		// must throw, not fabricate a zero location.
		$threw = false;
		try {
			TOGoS_TS1009_Parser_OrgInlineParser::parse( 'x', [], 'z.org' );
		} catch( InvalidArgumentException $e ) {
			$threw = true;
		}
		$this->assertTrue( $threw, 'no regions means no positions' );
	}

	public function testBlankOnlyDocumentStillSpansItsLines() {
		// Pickle 2 L7: blank lines are the document's whole content here.
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "\n\n" ), 'b.org' ) );
		$this->assertSame( [ 0, 1 ], [
			$doc['sourceLocation']['startByte'], $doc['sourceLocation']['endByte'],
		], 'first line start .. last line content end (terminators always excluded)' );
	}
}
