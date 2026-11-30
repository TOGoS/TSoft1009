<?php

/**
 * Tests for the org-tree -> HTML emitter.
 *
 * Format decisions pinned here: block-per-line layout joined by newlines,
 * consecutive sibling Items grouped into <ul> (v1: all lists are bullets),
 * nested content rides inside its <li>, unknown node types degrade to
 * <div data-classref="...">, headline levels clamp to h1..h6, and the
 * Document-vs-Fragment root decides whether document chrome appears.
 *
 * @see TOGoS_TS1009_Emitter_HTMLEmitter
 */
class TOGoS_TS1009_Emitter_HTMLEmitterTest extends TOGoS_SimplerTest_TestCase
{
	private const T = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';

	public function testLineBreakRendersAsBr() {
		// Relocated from LineBreakTest (parser tests stay parser-only).
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob( "first\\\nsecond\n" ), 'b.org' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc );
		$this->assertTrue( strpos( $html, "<p>first<br>\nsecond</p>" ) !== false,
			'hard break becomes <br> inside the paragraph: '.str_replace( "\n", '\\n', $html ) );
	}

	public function testWarningRendersVisiblyInHtml() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob(
			":PROPERTIES:\nbad line\n:END:\n" ), 'w.org' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc );
		$this->assertTrue( strpos( $html, '<div class="c15005-warning"' ) !== false,
			'warning visible: '.str_replace( "\n", '\\n', $html ) );
		$this->assertTrue( strpos( $html, 'data-location="L2C1...L2C9"' ) !== false, 'span shown' );
		$this->assertTrue( strpos( $html, 'bad line' ) !== false, 'message shown' );
	}

	public function testDrawerRendersAsDefinitionList() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			":PROPERTIES:\n:CUSTOM_ID: abc\n:STATUS:\n:END:\n", 'd.org' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc );
		$this->assertTrue( strpos( $html,
			'<dl class="org-metadata" data-flavor="propertiesDrawer"><dt>CUSTOM_ID</dt><dd>abc</dd>'.
			'<dt>STATUS</dt><dd></dd></dl>' ) !== false,
			'drawer becomes a visible definition list: '.str_replace( "\n", '\\n', $html ) );
	}

	public function testAssociatedDirectivesRenderAsProse() {
		$assoc = TOGoS_TS1009_Parser_OrgTransform::associate( TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"#+TITLE: Doc\n\n#+NAME: t1\n| a |\n#+TBLFM: x\n", 'h.org' ) ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $assoc );
		$this->assertTrue( strpos( $html,
			'<dl class="org-metadata" data-flavor="orgHeader"><dt>TITLE</dt><dd>Doc</dd></dl>' ) !== false,
			'wrapper becomes a definition list: '.str_replace( "\n", '\\n', $html ) );
		$this->assertTrue( strpos( $html, '<p class="org-directive">NAME: t1</p>' ) !== false, 'before-run visible' );
		$this->assertTrue( strpos( $html, '<p class="org-directive">TBLFM: x</p>' ) !== false, 'after-run visible' );
		$this->assertTrue( strpos( $html, 'NAME: t1</p>' . "\n" . '<table' ) !== false, 'before-run adjacent' );
		$this->assertTrue( strpos( $html, '</table>' . "\n" . '<p class="org-directive">TBLFM' ) !== false, 'after-run adjacent' );
	}

	public function testGoldenFromParsedOrg() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob(
			"* Top\n\nBody.\n\n- one\n  * two\n- three\n\n** Sub\n\nx\n" ), 'g.org' ) );
		$this->assertSame(
			"<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n</head>\n<body>\n"
			."<section>\n"
			."<h1>Top</h1>\n"
			."<p>Body.</p>\n"
			."<ul>\n"
			."<li>one\n<ul>\n<li>two</li>\n</ul>\n</li>\n"
			."<li>three</li>\n"
			."</ul>\n"
			."<section>\n<h2>Sub</h2>\n<p>x</p>\n</section>\n"
			."</section>\n"
			."</body>\n</html>",
			(string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc ) );
	}

	public function testDocumentRootAddsChrome() {
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [
			'classRef' => self::T.'Document',
			'children' => [ [ 'classRef' => self::T.'Paragraph', 'children' => [
				[ 'classRef' => self::T.'Text', 'text' => 'hi' ] ] ] ],
		] );
		$this->assertTrue( strpos( $html, '<!DOCTYPE html>' ) === 0, 'doctype first' );
		$this->assertTrue( strpos( $html, '<meta charset="utf-8">' ) !== false, 'charset' );
		$this->assertTrue( strpos( $html, "<body>\n<p>hi</p>\n</body>" ) !== false, 'body wrap' );
		$this->assertTrue( strpos( $html, '</html>' ) !== false );
	}

	public function testFragmentRootHasNoChrome() {
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [
			'classRef' => self::T.'Fragment',
			'children' => [ [ 'classRef' => self::T.'Paragraph', 'children' => [
				[ 'classRef' => self::T.'Text', 'text' => 'frag' ] ] ] ],
		] );
		$this->assertSame( '<p>frag</p>', $html );
		$this->assertFalse( strpos( $html, '<html' ) !== false, 'no document chrome' );
	}

	public function testEscaping() {
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [
			'classRef' => self::T.'Fragment',
			'children' => [ [ 'classRef' => self::T.'Paragraph', 'children' => [
				[ 'classRef' => self::T.'Text', 'text' => '<script> & "q"' ] ] ] ],
		] );
		$this->assertSame( '<p>&lt;script&gt; &amp; &quot;q&quot;</p>', $html );
	}

	public function testEmitterHoldsNoUrlSchemePolicy() {
		// policy lives in Transform_RefRewriting; the emitter renders
		// exactly what the tree says (only attribute-escaping)
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob(
			"[[javascript:alert(1)][click]] [[http://ok.example/x][fine]]\n" ), 's.org' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc );
		$this->assertTrue( strpos( $html, '<a href="javascript:alert(1)">click</a>' ) !== false,
			'verbatim: '.$html );
		$this->assertTrue( strpos( $html, '<a href="http://ok.example/x">fine</a>' ) !== false );
	}

	public function testNaughtyTargetsRenderAsDataAttributes() {
		$tree = [ 'classRef' => self::T.'Document', 'children' => [
			[ 'classRef' => self::T.'Paragraph', 'children' => [
				[ 'classRef' => self::T.'Link', 'naughty' => 'javascript:alert(1)', 'children' => [
					[ 'classRef' => self::T.'Text', 'text' => 'click' ] ] ],
				[ 'classRef' => self::T.'Image', 'url' => 'https://proxy/img', 'naughty' => 'data:text/html,x', 'children' => [
					[ 'classRef' => self::T.'Text', 'text' => 'i' ] ] ],
			] ],
		] ];
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $tree );
		$this->assertTrue( strpos( $html, '<a data-naughty-href="javascript:alert(1)">click</a>' ) !== false,
			'no url renders no href: '.$html );
		$this->assertTrue( strpos( $html,
			'<img src="https://proxy/img" data-naughty-src="data:text/html,x" alt="i">' ) !== false,
			'replacement keeps both: '.$html );
	}

	public function testUrlControlCharactersArePercentEncodedInAttributes() {
		// WHATWG strips tab/LF/CR inside urls at any position, so a raw
		// 'java<TAB>script:' href would resolve to javascript: in a
		// browser; the percent form cannot (policy blocking itself is
		// Transform_RefRewriting's job, not the emitter's)
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [
			'classRef' => self::T.'Document', 'children' => [
				[ 'classRef' => self::T.'Paragraph', 'children' => [
					[ 'classRef' => self::T.'Link', 'url' => "java\tscript:alert(1)", 'children' => [
						[ 'classRef' => self::T.'Text', 'text' => 'x' ] ] ] ] ] ],
		] );
		$this->assertTrue( strpos( $html, '<a href="java%09script:alert(1)">x</a>' ) !== false, $html );
	}

	public function testTransformPipelineProducesSafeHtml() {
		// the advertised end-to-end story: parse -> block -> untaint -> emit
		$tree = TOGoS_TS1009_Transform_RefRewriting::blockScriptSchemes(
			TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob(
				"[[javascript:alert(1)][x]] [[elisp:(y)][z]] [[data:image/png;base64,A][i]] ![[javascript:bad][j]]\n" ), 'p.org' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( TOGoS_TS1009_Common_Taint::untaint( $tree ) );
		$this->assertTrue( strpos( $html, ' href="javascript' ) === false, 'no live script href: '.$html );
		$this->assertTrue( strpos( $html, ' src="javascript' ) === false, 'no live script src' );
		$this->assertTrue( strpos( $html, 'data-naughty-href="javascript:alert(1)"' ) !== false );
		$this->assertTrue( strpos( $html, 'data-naughty-src="javascript:bad"' ) !== false, 'images too' );
		$this->assertTrue( strpos( $html, 'href="elisp:(y)"' ) !== false, 'notes-app scheme survives' );
		$this->assertTrue( strpos( $html, 'href="data:image/png;base64,A"' ) !== false, 'data: stays live' );
	}

	public function testUnknownTypeDegradesToDiv() {
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [
			'classRef' => self::T.'Widget',
			'children' => [ [ 'classRef' => self::T.'Text', 'text' => 'stuff' ] ],
		] );
		$this->assertSame( '<div data-classref="'.self::T.'Widget">stuff</div>', $html,
			'lossy but visible and debuggable' );
	}

	public function testHeadlineLevelClamps() {
		$sect = function( $level ) {
			return [ 'classRef' => self::T.'Section', 'children' => [
				[ 'classRef' => self::T.'Headline', 'level' => $level, 'children' => [] ] ] ];
		};
		$frag = function( $kids ) { return [ 'classRef' => self::T.'Fragment', 'children' => $kids ]; };
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $frag( [ $sect( 9 ), $sect( 0 ) ] ) );
		$this->assertTrue( strpos( $html, '<h6></h6>' ) !== false, '9 clamps to h6' );
		$this->assertTrue( strpos( $html, '<h1></h1>' ) !== false, '0 floors to h1' );
	}

	public function testHtmlInlineRendering() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob(
			"* A *bold* title\n\nx [[http://u1][one]] & <i>y</i>\n" ), 'h.org' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc );
		$this->assertTrue( strpos( $html, '<h1>A <strong>bold</strong> title</h1>' ) !== false,
			'headline inline' );
		$this->assertTrue( strpos( $html,
			'<p>x <a href="http://u1">one</a> &amp; &lt;i&gt;y&lt;/i&gt;</p>' ) !== false,
			'link plus escaping of surrounding text' );
	}

	public function testTableRendersAsTbodyGroupedTable() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob(
			"| h | k |\n|---|---|\n| 1 | x y |\n" ), 't.org' ) );
		$this->assertSame(
			"<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n</head>\n<body>\n"
			."<table>\n<tbody>\n<tr><td>h</td><td>k</td></tr>\n</tbody>\n"
			."<tbody>\n<tr><td>1</td><td>x y</td></tr>\n</tbody>\n</table>\n"
			."</body>\n</html>",
			(string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc ) );
	}

	public function testOrgExtrasRenderAsCommentsAndPre() {
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse(
			"# hi\n#+NAME: t1\n\n#+begin_example\n<raw>\n#+end_example\n", 'e.org' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc );
		$this->assertTrue( strpos( $html, '<!-- hi -->' ) !== false, 'comment' );
		$this->assertTrue( strpos( $html, '<p class="org-directive">NAME: t1</p>' ) !== false, 'directive as prose' );
		$this->assertTrue( strpos( $html, "<div data-classref=\"tag:nuke24.net,2026-11:s46c15005:NodeType:OrgLiteral\"><!-- #+begin_example -->\n<pre>&lt;raw&gt;</pre><!-- #+end_example --></div>" ) !== false,
			'literal block as annotated pre' );
	}

	public function testDirectiveValueIsEscapedInProse() {
		// Pickle round-4 H1 lineage: a value containing '-->' must not be
		// able to fabricate markup -- escaping covers it now that values
		// render as element text instead of comment bodies.
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "#+NAME: a-->b\n", 'd.org' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc );
		$this->assertTrue( strpos( $html, '<p class="org-directive">NAME: a--&gt;b</p>' ) !== false,
			'escaped: '.str_replace( "\n", '\\n', $html ) );
		$this->assertTrue( strpos( $html, '-->' ) === false, 'no markup forged' );
	}

	public function testTableWithoutSeparatorIsSingleTbody() {
		// Pickle round-4 L1: the no-separator shape had no golden.
		$type = self::T;
		$row = function ( $a, $b ) use ( $type ) {
			return [ 'classRef' => $type.'TableRow', 'children' => [
				[ 'classRef' => $type.'TableCell', 'text' => $a ],
				[ 'classRef' => $type.'TableCell', 'text' => $b ] ] ];
		};
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [
			'classRef' => $type.'Fragment',
			'children' => [ [ 'classRef' => $type.'Table', 'children' => [ $row( 'h', 'k' ), $row( '1', '2' ) ] ] ],
		] );
		$this->assertSame( "<table>\n<tbody>\n<tr><td>h</td><td>k</td></tr>\n<tr><td>1</td><td>2</td></tr>\n</tbody>\n</table>", $html );
		$this->assertSame( 1, substr_count( $html, '<tbody>' ) );
		// leading separator must not mint an empty tbody either
		$leadSep = [ 'classRef' => $type.'Table', 'children' => [
			[ 'classRef' => $type.'TableSeparator', 'text' => '|---|' ], $row( 'x', 'y' ) ] ];
		$html2 = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [ 'classRef' => $type.'Fragment', 'children' => [ $leadSep ] ] );
		$this->assertSame( 1, substr_count( $html2, '<tbody>' ), 'no empty leading group' );
	}

	public function testStrayBlockLevelTextNotSwallowedByDiv() {
		// Review M5: a bare Text child of the root must render its own text,
		// not an empty data-classref shell.
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [
			'classRef' => self::T.'Fragment',
			'children' => [ [ 'classRef' => self::T.'Text', 'text' => 'loose <&>' ] ],
		] );
		$this->assertSame( 'loose &lt;&amp;&gt;', $html );
	}

	public function testCodeBlockRendersAsPre() {
		$type = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( [
			'classRef' => $type.'Fragment', 'children' => [
				[ 'classRef' => $type.'CodeBlock', 'language' => 'php', 'children' => [
					[ 'classRef' => $type.'Text', 'text' => "echo '<x>';" ] ] ] ],
		] );
		$this->assertSame( '<pre><code class="language-php">echo &#039;&lt;x&gt;&#039;;</code></pre>', $html );
	}

	public function testItemCodeBlockRendersOnceAsPre() {
		// Pickle 3 H2: Item > CodeBlock must not appear both glued into the
		// marker line AND as <pre> (third sighting of the blacklist bug).
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_MarkdownParser::parse( new Nife_StringBlob(
			"- item\n  ```\ncode\n  ```\n" ), 'g.md' ) );
		$html = (string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc );
		$this->assertFalse( strpos( $html, 'itemcode' ) !== false, 'no glued code text' );
		$this->assertSame( 1, substr_count( $html, '<pre>' ), 'exactly one pre block' );
		$this->assertTrue( strpos( $html, "<li>item\n<pre><code>code</code></pre>\n</li>" ) !== false,
			'structure: text then pre inside li' );
	}

	public function testItemInlineRendersOnce() {
		// Pickle 2 H1: inline children of Items used to render twice (once
		// via inline(), once as div shells) because the block filter only
		// knew Text.
		$doc = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( new Nife_StringBlob(
			"- a *b* and [[u1]]\n" ), 'i.org' ) );
		$this->assertSame(
			"<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n</head>\n<body>\n"
			."<ul>\n<li>a <strong>b</strong> and <a href=\"u1\">u1</a></li>\n</ul>\n"
			."</body>\n</html>",
			(string)TOGoS_TS1009_Emitter_HTMLEmitter::format( $doc ) );
	}
}
