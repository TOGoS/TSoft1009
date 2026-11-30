<?php

/**
 * Tests for the org emitter (Document tree -> canonical org text) and the
 * round-trip fixpoint contracts:
 *
 *   parse(emit(parse(x))) === parse(x)      -- trees stable
 *   emit(parse(emit(x)))  === emit(x)       -- canonical text stable
 *
 * (for x already in canonical emitted form, both hold byte-identically).
 *
 * @see TOGoS_TS1009_Emitter_OrgEmitter
 */
class TOGoS_TS1009_Emitter_OrgEmitterTest extends TOGoS_SimplerTest_TestCase
{
	public function testEmitHandbuiltTree() {
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$tree = [
			'classRef' => $type.'Document',
			'children' => [
				[ 'classRef' => $type.'Section', 'children' => [
					[ 'classRef' => $type.'Headline', 'level' => 2, 'children' => [
						['classRef' => $type.'Text', 'text' => 'Sub'] ] ],
					[ 'classRef' => $type.'Paragraph', 'children' => [
						['classRef' => $type.'Text', 'text' => 'Body.'] ] ],
				] ],
				[ 'classRef' => $type.'Item', 'marker' => '-', 'children' => [
					['classRef' => $type.'Text', 'text' => 'one'],
					[ 'classRef' => $type.'Item', 'marker' => '+', 'children' => [
						['classRef' => $type.'Text', 'text' => 'deep'] ] ],
				] ],
			],
		];
		$this->assertEquals(
			"** Sub\n\nBody.\n\n- one\n  + deep\n",
			(string)TOGoS_TS1009_Emitter_OrgEmitter::format( $tree ) );
	}

	public function testRoundTripFixpointOnTrees() {
		$inputs = [
			"* Top\nIntro text.\n",
			"** A\nx\n*** B\ny\n** C\nz\n",
			"- a\n  - b\n- c\n",
			"Leading para\n\n* H\nItem list:\n- one\n  two cont\n- three\n",
			"",
			"* H\n\nText with *bold*, /it/, ~code~, and [[http://ex.org][a link]].\n\n- [[http://u]]\n",
			"[[u][]]\n",
			"# a comment\n#+TITLE: Doc\n\n| a | b |\n|---+---|\n| 1 | 2 |\n\n"
			."#+begin_example\nraw |not| a table\n#+end_example\n",
			"- a\\\n  - b\n",   // pickle H1: break-final item line above a nested item
			"a\n\\\nc\n",        // pickle H2: lone-backslash line
			"1) first\n\n2. second\n\n- [X] done\n\n- [ ] todo\n\n- [-] partial\n\n-----\n",
		];
		foreach( $inputs as $i => $sourceText ) {
			$doc1 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $sourceText ), "in$i.org" ) );
			$text = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc1 );
			$doc2 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $text ), "in$i.org" ) );
			$this->assertEquals( TOGoS_TS1009_Common_TestSupport::stripLocations( $doc1 ), TOGoS_TS1009_Common_TestSupport::stripLocations( $doc2 ),
				"trees stable across reparse for input #{$i}: ".str_replace("\n", '\\n', $sourceText) );
			$text2 = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc2 );
			$this->assertSame( $text, $text2, "canonical text is a fixpoint for input #{$i}" );
		}
	}

	public function testEmitOfParseByteIdenticalWhenInputAlreadyCanonical() {
		$canonical = "* Top\n\nBody line.\n\n- item\n  - nested\n";
		$this->assertSame( $canonical, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $canonical ), 'c.org' ) ) ),
			'a canonical doc survives untouched' );
	}

	public function testLocationsSurViveRoundTripByteExact() {
		// Canonical input: emit preserves line layout, so even sourceLocations
		// (compared without the sourceRef label) should match exactly.
		$canonical = "* A\n\nx\n\n* B\n\ny\n";
		$doc1 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $canonical ), 'a.org' ) );
		$text = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc1 );
		$this->assertSame( $canonical, $text, 'layout identical' );
		$doc2 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $text ), 'a.org' ) );
		$this->assertEquals( $doc1, $doc2, 'full trees incl. sourceLocations match' );
	}

	public function testInlineReemission() {
		$canonical = "* A *bold* title\n\nplain *b* /i/ ~c~ [[u]] [[u2][two]]\n";
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $canonical ), 'i.org' ) );
		$this->assertSame( $canonical, (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc ),
			'markup spellings round-trip byte-identically (= code spelling canonicalizes to ~)' );
	}

	public function testEmptyLinkDescriptionSurvivesEmission() {
		// Pickle 2 M2 / round-8 M2: '[[u][]]' is NOT an org link (Emacs
		// 30.1: the description cannot be empty); it stays plain text and
		// must re-emit unchanged rather than vanishing under the
		// empty-body guard.
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "[[u][]]\n" ), 'e.org' ) );
		$this->assertSame( "[[u][]]\n", (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc ) );
	}

	public function testCodeBlockRendersAsSrcBlock() {
		// CodeBlocks arrive via md/html trees (org input v1 has none); the
		// org rendering is #+BEGIN_SRC; the org PARSER does not yet read it
		// back -- documented asymmetry, pinned here so it stays visible.
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$org = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( [
			'classRef' => $type.'Document', 'children' => [
				[ 'classRef' => $type.'CodeBlock', 'language' => 'sh', 'children' => [
					[ 'classRef' => $type.'Text', 'text' => "ls -la\ncd .." ] ] ] ],
		] );
		$this->assertSame( "#+BEGIN_SRC sh\nls -la\ncd ..\n#+END_SRC\n", $org );
	}

	public function testHardBreakReemitIsByteExact() {
		// Relocated from LineBreakTest (parser tests stay parser-only).
		$src = "first\\\nsecond\n";
		$this->assertSame( $src, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $src ), 'r.org' ) ) ),
			'backslash break re-emits byte-identically' );
	}

	public function testDrawerRoundTripIsByteIdentical() {
		$src = "* H\n:PROPERTIES:\n:CUSTOM_ID: abc\n:STATUS: go\n:END:\n\nbody\n";
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $src ), 'd.org' ) );
		$this->assertSame( $src, (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc ), 'drawer round-trips byte-identically' );
		$variant = "* H\n:PROPERTIEs:\n:k: v\n:eND:\n\nbody\n"; // corpus has these; spelling survives
		$this->assertSame( $variant, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $variant ), 'd.org' ) ) ) );
	}

	public function testWarningsAreInvisibleInOrgAndMdText() {
		// 'bad line' is not ':key: value': recovery (paragraph replay) plus
		// a Warning node -- but emitted text must not change one byte
		$src = ":PROPERTIES:\nbad line\n:END:\n";
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $src ), 'w.org' ) );
		$org = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc );
		$this->assertSame( ":PROPERTIES: bad line :END:\n", $org );
		$this->assertTrue( strpos( $org, 'arning' ) === false, 'no warning trace in org' );
		$this->assertTrue( strpos( (string)TOGoS_TS1009_Emitter_MarkdownEmitter::format( $doc ), 'arning' ) === false,
			'none in md either' );
	}

	public function testConsecutiveTblfmEmitIsByteIdentical() {
		// pickle round-6 M1: org concatenates multi-line TBLFM formulas --
		// both must stay glued to the table (a blank would de-mean them)
		$src = "| a |\n| 1 |\n#+TBLFM: $1=1\n#+TBLFM: $2=2\n";
		$assoc = TOGoS_TS1009_Parser_OrgTransform::associate(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $src ), 'f.org' ) ) );
		$this->assertSame( $src, (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $assoc ) );
	}

	public function testGluedDrawerFollowedByTextGainsBlankSeparator() {
		// pickle round-6 L4, scoped claim: byte-identity holds for the two
		// drawer placements tested; text IMMEDIATELY after :END: is not
		// paragraph-continuation-compatible (block join adds the blank) --
		// fixpoint from the first emit, pinned as accepted normalization
		$src = "* H\n:PROPERTIES:\n:k: v\n:END:\nbody\n";
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $src ), 'g.org' ) );
		$out = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc );
		$this->assertSame( "* H\n:PROPERTIES:\n:k: v\n:END:\n\nbody\n", $out );
		$this->assertSame( $out, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $out ), 'g.org' ) ) ) );
	}

	public function testIndentedDrawerEmitsMixedIndent() {
		// pickle round-6 L4: open/close verbatim (indent included), entry
		// lines canonicalized to column 0 -- stable, zero corpus hits
		$src = "* H\n  :PROPERTIES:\n  :k: v\n  :END:\n";
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $src ), 'i.org' ) );
		$out = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc );
		$this->assertSame( "* H\n  :PROPERTIES:\n:k: v\n  :END:\n", $out );
		$this->assertSame( $out, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $out ), 'i.org' ) ) ) );
	}

	public function testLinkPathEscapingRoundTrips() {
		// org's reference-part escapes (Emacs 30.1 org-link-unescape-path):
		// '\[' and '\]' decode; '\ ' stays verbatim in the url. The emit
		// re-encodes the surviving backslash, so the first re-emit
		// canonicalizes the (org-valid, our-decode-set-invalid) '\ ' and
		// is a fixpoint from there on.
		$src = "[[foo\\[bar\\]\\ baz]]\n";
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( $src, 'p.org' ) );
		$this->assertSame( 'foo[bar]\\ baz', $doc['children'][0]['children'][0]['url'] );
		$emit = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc );
		$this->assertSame( "[[foo\\[bar\\]\\\\ baz]]\n", $emit, 'stray backslash canonicalized' );
		$this->assertSame( $emit, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( $emit, 'p.org' ) ) ), 'fixpoint' );
	}

	public function testLinkBracketEscapesRoundTripByteExactly() {
		$src = "[[foo\\[bar\\]baz]]\n";
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( $src, 'p.org' ) );
		$this->assertSame( 'foo[bar]baz', $doc['children'][0]['children'][0]['url'] );
		$this->assertSame( $src, (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $doc ) );
	}

	public function testTaskOrderedAndRuleCanonicalByteIdentity() {
		$src = "1) wash\n\n2. dry\n\n- [X] done\n\n- [ ]\n\n-----\n";
		$this->assertSame( $src, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( $src, 'k.org' ) ) ),
			'ordered markers, checkbox states, and rule spelling all survive' );
	}

	public function testAssociatedTreeEmitsByteIdentically() {
		// The transform pass is emission-invisible for canonical input: a
		// named/captioned table with adjacent directive lines (the natural
		// org spelling, and now the canonical emit form) survives
		// parse->associate->emit byte-identically, and reparsing returns
		// the same associated tree. (Raw parse WITHOUT the transform would
		// drift adjacent lines to blank-line-separated blocks — pre-existing
		// behavior; the transform is what lets canonical form keep org's
		// adjacency.)
		$src = "#+TITLE: Doc\n\nintro\n\n#+CAPTION: c\n#+NAME: t1\n| a |\n| 1 |\n#+TBLFM: x\n\noutro\n";
		$assoc = TOGoS_TS1009_Parser_OrgTransform::associate(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $src ), 'a.org' ) ) );
		$text = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $assoc );
		$this->assertSame( $src, $text, 'associated tree re-emits canonically, byte-identical' );
		$again = TOGoS_TS1009_Parser_OrgTransform::associate(
			TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( $text ), 'a.org' ) ) );
		$this->assertEquals(
			TOGoS_TS1009_Common_TestSupport::stripLocations( $assoc ),
			TOGoS_TS1009_Common_TestSupport::stripLocations( $again ), 'reparse fixpoint keeps association' );
	}

}
