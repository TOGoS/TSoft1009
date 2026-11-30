<?php

/**
 * Tests for the markdown emitter and md round-trip fixpoints.
 *
 * Canonical markdown: '#' * level headings, single-space folded paragraphs,
 * list markers preserved with two-space nesting indent, fenced code keeping
 * the language word, bold '**', emphasis '*', code '`', strike '~~',
 * links [label](url) (always labeled form — stable across reparse),
 * images ![alt](url).
 *
 * @see TOGoS_TS1009_Emitter_MarkdownEmitter
 */
class TOGoS_TS1009_Emitter_MarkdownEmitterTest extends TOGoS_SimplerTest_TestCase
{
	public function testRoundTripFixpointOnTrees() {
		$inputs = [
			"# A\n\ntext\n\n## B\n\nmore\n",
			"- a\n  + b\n  + c\n- d\n",
			"para with **strong**, *em*, `code`, ~~gone~~, [t](http://u) and ![i](p.png)\n",
			"```php\n<?php\necho 1;\n```\n",
			"",
			"# H\n\n```js\nconst a = 1\n\nconst b = 2\n```\n\n- item\n  - nested\n",
			"- item\n  ```\ncode\n  ```\n",
			"[](u) and ![](p.png) and [x](y)\n",
			"~~~\na\n```\nb\n~~~\n",
			"```\nx\n\n```\n",
			"| a | b |\n|---+---|\n| 1 | 2 |\n",
			"- a\\\n  - b\n", // pickle H1: break-final item line above a nested item
			"a\n\\\nc\n",     // pickle H2: lone-backslash line
			"1. first\n\n3) third\n\n- [x] done\n\n---\n\n***\n\n___\n",
		];
		foreach( $inputs as $i => $sourceText ) {
			$doc1 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( $sourceText ), "in$i.md" ) );
			$text = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc1 );
			$doc2 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( $text ), "in$i.md" ) );
			$this->assertEquals( TOGoS_TS1009_Common_TestSupport::stripLocations( $doc1 ),
				TOGoS_TS1009_Common_TestSupport::stripLocations( $doc2 ),
				"md trees stable across reparse for #{$i}" );
			$this->assertSame( $text, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc2 ),
				"md text fixpoint for #{$i}" );
		}
	}

	public function testCanonicalFromCanonicalizedOrgStyleHeading() {
		$canonical = "# A *b* c\n\ntext\n";
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( $canonical ), 'c.md' ) );
		$this->assertSame( $canonical, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc ) );
	}

	public function testCodeBlockInItemKeepsStructure() {
		// Pickle 3 H1: the md parser documents Item > CodeBlock; the emitter
		// must keep it a fenced block (indented), never glue "itemcode".
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob(
			"- item\n  ```\ncode\n  ```\n" ), 'f.md' ) );
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc );
		$this->assertFalse( strpos( $md, 'itemcode' ) !== false, 'no glued text' );
		$this->assertSame( "- item\n  ```\n  code\n  ```\n", $md );
		$again = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( $md ), 'f.md' ) );
		$this->assertEquals(
			TOGoS_TS1009_Common_TestSupport::stripLocations( $doc ),
			TOGoS_TS1009_Common_TestSupport::stripLocations( $again ), 'reparse stable' );
	}

	public function testFenceCharChosenForBacktickContent() {
		// Pickle 3 M3: interior ``` lines must not terminate the fence.
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob(
			"~~~\na\n```\nb\n~~~\n" ), 't.md' ) );
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc );
		$this->assertTrue( strpos( $md, '~~~' ) === 0, 'tilde fence selected' );
		$again = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( $md ), 't.md' ) );
		$this->assertSame( [ 'CodeBlock' ], array_map( function ( $n ) {
			return str_replace( 'tag:nuke24.net,2026-11:s46c15005:NodeType:', '', $n['classRef'] );
		}, $again['children'] ), 'reparses as exactly one CodeBlock' );
	}

	public function testFourSpaceBulletStillAnItem() {
		// Pickle round-4 M3: the branch that used to reference parent-private
		// state (warning + dead) is now honest — deep bullets are ALWAYS
		// items (documented CommonMark deviation; keeps the fixpoint).
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob(
			"text\n\n    - deep\n" ), 'd.md' ) );
		$this->assertSame( [ 'Paragraph', 'Item' ], array_map( function ( $n ) {
			return str_replace( 'tag:nuke24.net,2026-11:s46c15005:NodeType:', '', $n['classRef'] );
		}, $doc['children'] ) );
		$text = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc );
		$this->assertSame( $text, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( $text ), 'd.md' ) ) ), 'fixpoint holds' );
	}

	public function testEmptyLinkLabelStaysEmpty() {
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob( "[](u)\n" ), 'e.md' ) );
		$this->assertSame( '[](u)', trim( (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc ) ) );
	}

	public function testUnderlineDegradesToEmphasisMarker() {
		// md has no underline syntax. Emitting _u_ WOULD re-parse as
		// emphasis (CommonMark), whose emission is *u* -- so the '_'
		// spelling broke emission-stability on the first re-emit (found
		// by the big-org md gate). Degrade to emphasis immediately.
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( [
			'classRef' => $type.'Document', 'children' => [
				[ 'classRef' => $type.'Paragraph', 'children' => [
					[ 'classRef' => $type.'Underline', 'children' => [
						[ 'classRef' => $type.'Text', 'text' => 'u' ] ] ] ] ] ],
		] );
		$this->assertSame( "*u*\n", $md );
		$this->assertSame( $md, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $md, 'u.md' ) ) ), 'stable through reparse' );
	}

	public function testHardBreakSameSpellingAsOrg() {
		// Relocated from LineBreakTest: md uses the same ' \' hard-break idiom.
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "first\\\nsecond\n" ), 'r.org' ) );
		$this->assertSame( "first\\\nsecond\n", (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc ) );
	}

	public function testUrlParenStabilityRoundTrips() {
		// emit escapes parens/spaces; reparse unescapes; second emit stable
		$tree = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::DOCUMENT,
			'children' => [ [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::PARAGRAPH, 'children' => [
				[ 'classRef' => TOGoS_TS1009_Common_NodeTypes::LINK, 'url' => 'a)b c',
					'children' => [ [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::TEXT, 'text' => 'x' ] ] ] ] ] ],
		];
		$md1 = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $tree );
		$this->assertSame( "[x](<a)b c>)\n", $md1, 'space forces angle form' );
		$rt = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $md1, 'u.md' ) );
		$this->assertSame( 'a)b c', $rt['children'][0]['children'][0]['url'] );
		$this->assertSame( $md1, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $rt ) );
		// hand-written balanced-paren url: parses whole (canonicalizes to
		// escaped form on emit, stable from there)
		$t2 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( "[y](foo(bar)baz)\n", 'u.md' ) );
		$this->assertSame( 'foo(bar)baz', $t2['children'][0]['children'][0]['url'] );
		$m2 = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $t2 );
		$this->assertSame( "[y](foo\\(bar\\)baz)\n", $m2 );
		$this->assertSame( $m2, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $m2, 'u.md' ) ) ) );
	}

	public function testParkedLinksReflectInEveryLinkRenderingFormat() {
		// --deactivate is a tree edit, never format-conditional: a url-less
		// Link must read as deactivated in md and org alike (json keeps the
		// park -- pinned in the transform suite; tef has no link nodes)
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$tree = [ 'classRef' => $type.'Document', 'children' => [
			[ 'classRef' => $type.'Paragraph', 'children' => [
				[ 'classRef' => $type.'Link', 'children' => [
					[ 'classRef' => $type.'Text', 'text' => 'click' ] ] ],
			] ],
		] ];
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $tree );
		$this->assertSame( "[click]()\n", $md );
		$this->assertSame( $md, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $md, 'p.md' ) ) ), 'md-stable' );
		$org = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $tree );
		$this->assertSame( "[[][click]]\n", $org, 'url omitted, label kept' );
		$this->assertSame( $org, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( $org, 'p.org' ) ) ), 'org re-parses as text, stays put' );
	}

	public function testControlCharactersCannotBreakOutOfInlineSpans() {
		// reachable only via hand-built trees (JSON transport): a newline
		// in a url percent-encodes, in a label folds -- neither may end
		// up starting new blocks and breaking emission-stability
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$tree = [ 'classRef' => $type.'Document', 'children' => [
			[ 'classRef' => $type.'Paragraph', 'children' => [
				[ 'classRef' => $type.'Link', 'url' => "a\nb", 'children' => [
					[ 'classRef' => $type.'Text', 'text' => "x\ny" ] ] ] ] ] ],
		];
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $tree );
		$this->assertSame( "[x y](a%0Ab)\n", $md );
		$this->assertSame( $md, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $md, 'c.md' ) ) ) );
	}

	public function testDrawerMultilineValueFoldsInProse() {
		// org drawer continuations legitimately produce multi-line values;
		// the one-line prose rendering must be fold-stable
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob(
			":PROPERTIES:\n:K: v1\n  v2\n:END:\n" ), 'd.org' ) );
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc );
		$this->assertTrue( strpos( $md, "\n" ) === false || substr_count( $md, "\n" ) === 1,
			'prose stays one paragraph line: '.json_encode( $md ) );
		$this->assertSame( $md, (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $md, 'd.md' ) ) ) );
	}

	public function testAssociatedTreesRenderAsProseBlocks() {
		// Markdown has no affiliation syntax: attached directives become
		// their own prose blocks (keyword verbatim, no '#+'), which is also
		// what keeps the output emission-stable through markdown reparse.
		$src = "#+TITLE: Doc\n\n#+NAME: t1\n| a |\n| 1 |\n#+TBLFM: x\n";
		$assoc = TOGoS_TS1009_Parser_OrgTransform::associate(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( $src, 'a.org' ) ) );
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $assoc );
		$this->assertSame( "TITLE: Doc\n\nNAME: t1\n\n| a |\n| 1 |\n\nTBLFM: x\n", $md );
		$again = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $md, 'a.md' ) ) );
		$this->assertSame( $md, $again, 'prose form is markdown-stable' );
	}

	public function testDrawerBecomesProseLine() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"* H\n:PROPERTIES:\n:CUSTOM_ID: abc\n:STATUS: go\n:END:\n\nbody\n", 'd.org' ) );
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc );
		$this->assertTrue(
			strpos( $md, "Properties: CUSTOM_ID: abc; STATUS: go" ) !== false,
			'drawer folds into prose: '.str_replace( "\n", '\\n', $md ) );
		$this->assertTrue( strpos( $md, ':PROPERTIES:' ) === false, 'no org sigils leak' );
		$again = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $md, 'd.md' ) ) );
		$this->assertSame( $md, $again, 'and the prose is md-stable' );
	}

	// --- org-specific structures in markdown (cross-format policy) ---

	public function testOrgExampleBecomesFence() {
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"#+begin_example\nverbatim |not| a table\n\nmore\n#+end_example\n", 'x.org' ) ) );
		$this->assertSame( "```\nverbatim |not| a table\n\nmore\n```\n", $md );
	}

	public function testOrgSrcCarriesArgumentAsInfoString() {
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"#+BEGIN_SRC sh\necho hi\n#+END_SRC\n", 'x.org' ) ) );
		$this->assertSame( "``` sh\necho hi\n```\n", $md );
		$md2 = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"#+begin_example diff\n--- a\n+++ b\n#+end_example\n", 'x.org' ) ) );
		$this->assertSame( "``` diff\n--- a\n+++ b\n```\n", $md2 );
	}

	public function testQuoteAlsoFencesAndCenterStaysVerbatimText() {
		// policy: native equivalent -> map (src/quote/example -> fence);
		// no native equivalent -> degrade to visible verbatim text
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"#+begin_quote\nwise words\n#+end_quote\n\n#+begin_center\ncentered\n#+end_center\n", 'x.org' ) ) );
		$this->assertTrue( strpos( $md, "```\nwise words\n```" ) !== false, 'quote fences: '.str_replace( "\n", '\\n', $md ) );
		$this->assertTrue( strpos( $md, "#+begin_center\ncentered\n#+end_center" ) !== false, 'center degrades to text' );
	}

	public function testFenceEscapesBacktickContent() {
		$md = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"#+begin_example\n```\nnested\n#+end_example\n", 'x.org' ) ) );
		$this->assertSame( "~~~\n```\nnested\n~~~\n", $md, 'fence char logic shared with CodeBlocks' );
	}

	public function testOrgLiteralMdEmissionIsFixpoint() {
		// org->md once, then md->md forever
		$md1 = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"#+begin_example\nraw |stuff|\n#+end_example\n", 'x.org' ) ) );
		$md2 = (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( $md1, 'x.md' ) ) );
		$this->assertSame( $md1, $md2 );
	}
}
