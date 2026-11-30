<?php

/**
 * Tests for the TEF parser: entries (=type id), header blocks (multi-line
 * values, == escaping), comments vs sharp-directives, content regions with
 * the v0.3.0 boundary rules, and the implicit file-header entry.
 *
 * Grammar ground truth: https://github.com/TOGoS/TEF README (v0.3.0).
 *
 * @see TOGoS_TS1009_Parser_TEFParser
 */
class TOGoS_TS1009_Parser_TEFParserTest extends TOGoS_SimplerTest_TestCase
{
	private function parse( $tef ) {
		return TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $tef, 't.tef' ) );
	}

	private function refs( $nodes ) {
		return array_map( function ( $n ) {
			return str_replace( TOGoS_TS1009_Common_NodeTypes::SPACE.'NodeType:', '', $n['classRef'] );
		}, $nodes );
	}

	private function child( $node, $i ) {
		return $node['children'][$i];
	}

	public function testPlainEntryWithHeadersAndContent() {
		$doc = $this->parse( "=journal-entry 2021-11-04\ntitle: Feeling gr8!\ntef:content-type: text/plain\n\nWow today is amazing.\n" );
		$this->assertSame( [ 'TEFEntry' ], $this->refs( $doc['children'] ) );
		$e = $doc['children'][0];
		$this->assertSame( 'journal-entry', $e['type'] );
		$this->assertSame( '2021-11-04', $e['id'] );
		$this->assertSame( [ 'TEFHeader', 'TEFHeader', 'TEFContent' ], $this->refs( $e['children'] ) );
		$this->assertSame( 'Feeling gr8!', $this->child( $e, 0 )['value'] );
		$this->assertSame( 'Wow today is amazing.', rtrim( $this->child( $e, 2 )['text'] ) );
	}

	public function testFileHeaderEntryBeforeFirstEquals() {
		$doc = $this->parse( "#!usr/bin/env tef\n# a comment\ntitle: An example TEF file\n\nfile-level content\n\n=note x\nhi\n" );
		$this->assertSame( [ 'TEFEntry', 'TEFEntry' ], $this->refs( $doc['children'] ) );
		$fh = $doc['children'][0];
		$this->assertSame( 'fileHeader', $fh['scope'] );
		$this->assertSame( [ 'Comment', 'Comment', 'TEFHeader', 'TEFContent' ], $this->refs( $fh['children'] ) );
		$this->assertFalse( isset( $fh['type'] ), 'implicit entry has no type' );
	}

	public function testSharpDirectiveVersusComment() {
		$doc = $this->parse( "#format http://ns.nuke24.net/TEF/Formats/SyntaxV0.3\n# plain comment\n#!shebang\n" );
		$e = $doc['children'][0];
		$this->assertSame( [ 'TEFDirective', 'Comment', 'Comment' ], $this->refs( $e['children'] ) );
		$this->assertSame( 'format', $this->child( $e, 0 )['name'] );
		$this->assertSame( 'http://ns.nuke24.net/TEF/Formats/SyntaxV0.3', $this->child( $e, 0 )['value'] );
		$this->assertSame( ' plain comment', $this->child( $e, 1 )['text'] );
		$this->assertSame( '!shebang', $this->child( $e, 2 )['text'] );
	}

	public function testMultiLineHeaderValuePreservesNewlinesAndExtraIndent() {
		// v0.3.0 spec semantics: the value keeps the newline and everything
		// but the FIRST whitespace char of each continuation line. Emission
		// canonicalizes that first char to a TAB (architect's call: uniform
		// output, sources using space-indenting drift one canonicalization
		// on first emit -- fixpoint holds from there)
		$doc = $this->parse( "note: You can split header values\n  across multiple lines\n    with extra indent\nnext: 2\n" );
		$h = $this->child( $doc['children'][0], 0 );
		$this->assertSame( 'note', $h['key'] );
		$this->assertSame( "You can split header values\n across multiple lines\n   with extra indent", $h['value'] );
		$this->assertSame( 'next', $this->child( $doc['children'][0], 1 )['key'] );
	}

	public function testEqualEscapingInHeaders() {
		$doc = $this->parse( "==note: Two equal signs escape one.\nkey: v\n" );
		$this->assertSame( '=note', $this->child( $doc['children'][0], 0 )['key'] );
	}

	public function testEqualEscapingInContent() {
		$doc = $this->parse( "=e\n\nequals galore:\n== <- an equal sign.\nlast\n" );
		$content = $this->child( $doc['children'][0], 0 );
		$this->assertSame( "equals galore:\n= <- an equal sign.\nlast\n", $content['text'] );
	}

	public function testOrphanContinuationBecomesContentNotJustWarningText() {
		// pickle round-8 M1: an indented line with no header to continue
		// must survive as content (Warnings are invisible in text emitters;
		// warning-only storage would silently eat bytes)
		$doc = $this->parse( "=e\n\tfoo\nk: v\n" );
		$e = $doc['children'][0];
		$this->assertSame( [ 'Warning', 'TEFContent' ], $this->refs( $e['children'] ) );
		$this->assertSame( "\tfoo\nk: v\n", $this->child( $e, 1 )['text'] );
	}

	public function testContentBoundaryRules() {
		// LF before the next unescaped '=' is boundary (not content);
		// trailing LF at EOF IS content
		$doc = $this->parse( "=a\n\none\n\n\n=b\ntwo\n" );
		$this->assertSame( "one\n\n", $this->child( $doc['children'][0], 0 )['text'] );
		// entry b: 'two' line, then EOF without blank line: header region
		// never terminated -> 'two' is not valid header: demotion warns and
		// keeps the line as content (both shapes deterministic now)
		$this->assertSame( [ 'Warning', 'TEFContent' ], $this->refs( $doc['children'][1]['children'] ) );
		$this->assertSame( "two\n", $this->child( $doc['children'][1], 1 )['text'] );
	}

	public function testCompactHeaderWarns() {
		// music.txt-style 'key:value' (no space after colon): parsed (URI-ish
		// key heuristic aside) but flagged -- like S0036 wants sources fixed
		$doc = $this->parse( "x-rdf-subject:http://example.org\nnext: ok\n" );
		$e = $doc['children'][0];
		$found = false;
		foreach( $e['children'] as $c ) {
			if( ( $c['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::WARNING ) {
				$found = strpos( $c['message'], 'x-rdf-subject' ) !== false;
			}
		}
		$this->assertTrue( $found, 'compact header produces a Warning' );
		$this->assertSame( 'http://example.org', $this->child( $e, 1 )['value'] );
	}

	public function testEmptyTypeAndNoIdForms() {
		$doc = $this->parse( "= only-an-id\nk: v\n" );
		$e = $doc['children'][0];
		$this->assertSame( '', $e['type'] );
		$this->assertSame( 'only-an-id', $e['id'] );
		$doc2 = $this->parse( "=\nk: v\n" );
		$this->assertSame( '', $doc2['children'][0]['type'] );
		$this->assertFalse( isset( $doc2['children'][0]['id'] ) );
	}

	public function testHeaderSpanAndEntrySpan() {
		$doc = $this->parse( "=e x\nk: v\n\nbody\n" );
		$e = $doc['children'][0];
		$this->assertSame( 0, $e['sourceLocation']['startByte'] );
		$this->assertSame( 16, $e['sourceLocation']['endByte'], 'through the body line incl final newline' );
		$h = $this->child( $e, 0 );
		$this->assertSame( [ 5, 9 ], [ $h['sourceLocation']['startByte'], $h['sourceLocation']['endByte'] ] );
	}

	public function testSpecExampleValues() {
		// the TOGoS/TEF README's own example, checked against every value
		// claim the spec makes about it (architect: spec-useful values are
		// the goal; byte re-emission of TEF is not)
		$src = "#!/usr/bin/env some-tef-processor\n# ignored\ntitle: An example TEF file\n\n"
			."file-level content\n\n=journal-entry 2021-11-04\ntitle: Feeling gr8!\n"
			."# ignored header comment\ntef:content-type: text/plain\n\nWow today is amazing.\n\n\n"
			."=journal-entry 2021-11-11\nnote: You can split header values\n"
			."  across multiple lines\nnote: multiple same-name headers\n"
			."==note: escapes put = in the key\n\ncontent:\n== <- an equal sign.\n"
			."# still content\n";
		$d = $this->parse( $src );
		$this->assertSame( 3, count( $d['children'] ) );
		$this->assertSame( 'fileHeader', $d['children'][0]['scope'] );
		$this->assertSame( 'journal-entry', $d['children'][1]['type'] );
		$this->assertSame( '2021-11-04', $d['children'][1]['id'] );
		$heads = []; $content = null;
		foreach( $d['children'][2]['children'] as $c ) {
			$k = str_replace( TOGoS_TS1009_Common_NodeTypes::SPACE.'NodeType:', '', $c['classRef'] );
			if( $k === 'TEFHeader' ) $heads[] = $c;
			if( $k === 'TEFContent' ) $content = $c;
		}
		$this->assertSame( "You can split header values\n across multiple lines", $heads[0]['value'],
			'split values keep LF + all-but-first-whitespace (spec)' );
		$this->assertSame( 'note', $heads[1]['key'], 'same-name headers coexist' );
		$this->assertSame( '=note', $heads[2]['key'], '==note key is =note (spec)' );
		$this->assertTrue( strpos( $content['text'], "\n= <- an equal sign.\n" ) !== false, '== unescapes in content' );
		$this->assertTrue( strpos( $content['text'], '# still content' ) !== false, '# inside content is content' );
		$this->assertSame( "\n", substr( $content['text'], -1 ), 'final LF at EOF is content (v0.3.0)' );
		$this->assertSame( [], TOGoS_TS1009_Common_Diagnostics::collect( $d ), 'canonical input: no warnings' );
	}

	public function testEmptyInputYieldsEmptyDocument() {
		$doc = $this->parse( '' );
		$this->assertSame( [], $doc['children'] );
		$doc2 = $this->parse( "\n" );
		// lone newline: implicit entry with... content after empty headers?
		// blank line ends (empty) header block; content is empty-to-EOF: no node
		$this->assertSame( [], $this->refs( $doc2['children'] ), 'nothing but a blank line is nothing' );
	}
}
