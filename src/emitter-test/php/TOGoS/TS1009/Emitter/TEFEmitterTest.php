<?php

/**
 * TEF emission round-trips: canonical text survives parse->emit
 * byte-identically and parse->emit->parse is a fixpoint, including the
 * tricky content-boundary and '=='-escape shapes.
 *
 * @see TOGoS_TS1009_Emitter_TEFEmitter
 */
class TOGoS_TS1009_Emitter_TEFEmitterTest extends TOGoS_SimplerTest_TestCase
{
	/** @return array [emitText, byteIdentical, fixpoint] */
	private function roundTrip( $src ) {
		$t1 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $src, 'r.tef' ) );
		$e1 = (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t1 );
		$t2 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $e1, 'r.tef' ) );
		$e2 = (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t2 );
		return [ $e1, $e1 === $src, $e1 === $e2 ];
	}

	public function testCanonicalRoundTripsByteIdentically() {
		// canonical continuation prefix is a TAB (see testSpaceContinuationNormalizesToTab)
		$src = "#!usr/bin/env tef\ntitle: An example\ntef:content-type: text/plain\n\nfile content here\n\n"
			."=journal-entry 2021-11-04\ntitle: Feeling gr8!\nnote: split\n\tacross lines\n\nWow today is amazing.\n\n"
			."=note\n==escaped: leading equals stays\n\nbody\n== <- equals\nlast\n";
		list( $e1, $same, $fix ) = $this->roundTrip( $src );
		$this->assertTrue( $same, 'canonical TEF re-emits byte-identically: '.var_export( $e1, true ) );
		$this->assertTrue( $fix, 'and is a fixpoint' );
	}

	public function testSpaceContinuationNormalizesToTab() {
		// architect's call: values are spec-exact (one ws char stripped),
		// emission always prefixes a tab; space-indented input drifts on
		// FIRST emit, then freezes
		$src = "note: split\n  across lines\n"; // two-space indent
		$t = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $src, 's.tef' ) );
		$e1 = (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t );
		$this->assertSame( "note: split\n\t across lines\n", $e1,
			'tab replaces one space; the value keeps the other' );
		list( $e2, , $fix ) = $this->roundTrip( $e1 );
		$this->assertSame( $e1, $e2, 'and the tab form is the fixpoint' );
	}

	public function testContentWithoutFinalNewlineRoundTrips() {
		$src = "=e\n\nno trailing newline body";
		list( $e1, $same, $fix ) = $this->roundTrip( $src );
		$this->assertTrue( $same, 'EOF-without-LF content preserved exactly' );
		$this->assertTrue( $fix );
	}

	public function testCompactHeaderNormalizesToSpaced() {
		$src = "x-rdf-subject:http://example.org\nnext: ok\n";
		$t = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $src, 'c.tef' ) );
		$e1 = (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t );
		$this->assertSame( "x-rdf-subject: http://example.org\nnext: ok\n", $e1,
			'compact header canonicalized (and warned at parse)' );
		$t2 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $e1, 'c.tef' ) );
		$this->assertSame( [], TOGoS_TS1009_Common_Diagnostics::collect( $t2 ), 'canonical text is clean' );
		$this->assertSame( $e1, (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t2 ) );
	}

	public function testEmptyEntryFollowedByEntryBoundary() {
		$src = "=a\n=b\n\ncontent\n";
		list( $e1, $same, $fix ) = $this->roundTrip( $src );
		$this->assertTrue( $same, 'empty-header entry keeps immediate boundary: '.str_replace( "\n", '\\n', $e1 ) );
		$this->assertTrue( $fix );
	}

	public function testWarningsInvisibleInTefText() {
		// TEF is a data language (architect ruling): demotion keeps the
		// DATA as content, and the emitted canonical form fixes the
		// FORMATTING -- the separator blank is invented, the one-shot
		// warning will not reappear. Byte-reproducing malformed input is
		// explicitly NOT a goal (unlike org/md document markup).
		$src = "just prose, not a header\n";
		$t = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $src, 'w.tef' ) );
		$this->assertSame( 1, count( TOGoS_TS1009_Common_Diagnostics::collect( $t ) ), 'bad header line warns' );
		$e = (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t );
		$this->assertSame( "\njust prose, not a header\n", $e, 'canonical form: separator blank added' );
		$t2 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $e, 'w.tef' ) );
		$this->assertSame( [], TOGoS_TS1009_Common_Diagnostics::collect( $t2 ), 'warning is one-shot on irregular input' );
		$this->assertSame( $e, (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t2 ), 'output byte-stable from there' );
	}

	public function testJsonTransportLosslessForTefTrees() {
		$src = "=e x\nk: v\n\nbody\n";
		$t = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $src, 'j.tef' ) );
		$back = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Common_JSON::parse( (string)TOGoS_TS1009_Common_JSON::format( $t ) ) );
		$this->assertSame( (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t ), (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $back ) );
	}

	public function testKitchenSinkFixtureRoundTrips() {
		// pickle round-8 M2: the fixture must be LOADED by the suite, not
		// just exist -- claims about it cannot rot unpinned
		$src = file_get_contents( dirname( __DIR__, 6 ) . '/fixtures/tef/kitchen-sink.tef' );
		$t1 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $src, 'ks.tef' ) );
		$e1 = (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t1 );
		$this->assertSame( $src, $e1, 'fixture re-emits byte-identically' );
		$t2 = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_TEFParser::parse( $e1, 'ks.tef' ) );
		$this->assertSame( $e1, (string)TOGoS_TS1009_Emitter_TEFEmitter::format( $t2 ), 'and is a fixpoint' );
		$this->assertSame( [], TOGoS_TS1009_Common_Diagnostics::collect( $t1 ), 'zero warnings' );
		$kinds = [];
		$tally = function ( $n ) use ( &$tally, &$kinds ) {
			$k = str_replace( 'tag:nuke24.net,2026-11:s46c15005:NodeType:', '', $n['classRef'] );
			$kinds[$k] = ( $kinds[$k] ?? 0 ) + 1;
			foreach( $n['children'] ?? [] as $c ) $tally( $c );
		};
		$tally( $t1 );
		$this->assertSame( 5, $kinds['TEFEntry'] ?? 0, 'fileHeader + 4 entries' );
		$this->assertSame( 4, $kinds['TEFContent'] ?? 0 );
		$this->assertSame( 1, $kinds['TEFDirective'] ?? 0, '#format line' );
		$this->assertSame( 1, $kinds['Comment'] ?? 0, 'shebang comment' );
		// valueless 'key:' header present and byte-exact (pickle M2 gap)
		$this->assertTrue( strpos( $src, "\nflag:\n" ) !== false, 'fixture contains a valueless header' );
		// entry bodies are the org-parser feed: spot-check one fixes there
		foreach( $t1['children'] as $e ) {
			foreach( $e['children'] ?? [] as $c ) {
				if( ( $c['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TEF_CONTENT
					&& strpos( $c['text'], 'Wow today' ) !== false ) {
					$o = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( $c['text'], 'ks.tef#body' ) );
					$x = (string)TOGoS_TS1009_Emitter_OrgEmitter::format( $o );
					$this->assertSame( $x, (string)TOGoS_TS1009_Emitter_OrgEmitter::format(
						TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( $x, 'ks.tef#body' ) ) ), 'body feed fixpoints' );
					$this->assertTrue( strpos( $x, '= <- an equal sign' ) !== false,
						'decoded content survives the org round-trip (re-escaping is Emitter_TEFEmitter\'s job, proven by the byte-identity above)' );
				}
			}
		}
	}
}
