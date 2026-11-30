<?php

/** test-only Nife_Blob double pushing preset chunks (top-level: PHP
 *  forbids nested class declarations) */
class TOGoS_TS1009_ChunkyBlobDouble implements Nife_Blob
{
	private $chunks;
	public function __construct( array $chunks ) { $this->chunks = $chunks; }
	public function getLength() { return strlen( implode( '', $this->chunks ) ); }
	public function writeTo( $callback ) {
		foreach( $this->chunks as $c ) $callback( $c );
	}
	public function __toString() { return implode( '', $this->chunks ); }
}

/**
 * Tests for the ForcedEndingNewlineBlob wrapper: streams an inner blob,
 * appending a single LF iff bytes were written and the last one wasn't
 * already a newline.
 *
 * @see TOGoS_TS1009_Common_ForcedEndingNewlineBlob
 */
class TOGoS_TS1009_Common_ForcedEndingNewlineBlobTest extends TOGoS_SimplerTest_TestCase
{
	private function collect( Nife_Blob $blob ) {
		$out = '';
		$blob->writeTo( function ( $chunk ) use ( &$out ) { $out .= $chunk; } );
		return $out;
	}

	public function testAppendsWhenLastByteIsNotNewline() {
		$w = TOGoS_TS1009_Common_ForcedEndingNewlineBlob::of( new Nife_StringBlob( 'abc' ) );
		$this->assertSame( "abc\n", $this->collect( $w ) );
		$this->assertSame( "abc\n", (string)$w, '__toString agrees with streaming' );
	}

	public function testIdempotentWhenAlreadyTerminated() {
		$w = TOGoS_TS1009_Common_ForcedEndingNewlineBlob::of( new Nife_StringBlob( "abc\n" ) );
		$this->assertSame( "abc\n", $this->collect( $w ) );
		$this->assertSame( "abc\n", (string)$w );
	}

	public function testEmptyStaysEmpty() {
		// nothing written = no unterminated line to close
		$w = TOGoS_TS1009_Common_ForcedEndingNewlineBlob::of( new Nife_StringBlob( '' ) );
		$this->assertSame( '', $this->collect( $w ) );
		$this->assertSame( '', (string)$w );
	}

	public function testDecidesOnTheGloballyLastByte() {
		// chunk boundaries must not confuse the check: it is decided after
		// the inner writeTo RETURNS, from the last byte seen anywhere
		$w = TOGoS_TS1009_Common_ForcedEndingNewlineBlob::of( new TOGoS_TS1009_ChunkyBlobDouble( [ 'a', "b\n" ] ) );
		$this->assertSame( "ab\n", $this->collect( $w ), 'last chunk ended in LF: none added' );
		$w2 = TOGoS_TS1009_Common_ForcedEndingNewlineBlob::of( new TOGoS_TS1009_ChunkyBlobDouble( [ "a\n", 'b' ] ) );
		$this->assertSame( "a\nb\n", $this->collect( $w2 ) );
		$w3 = TOGoS_TS1009_Common_ForcedEndingNewlineBlob::of( new TOGoS_TS1009_ChunkyBlobDouble( [] ) );
		$this->assertSame( '', $this->collect( $w3 ) );
	}

	public function testLengthUnknown() {
		$w = TOGoS_TS1009_Common_ForcedEndingNewlineBlob::of( new Nife_StringBlob( 'x' ) );
		$this->assertNull( $w->getLength(), 'the appended byte depends on streaming' );
	}

	public function testMaybeHonorsBoolean() {
		$inner = new Nife_StringBlob( 'x' );
		$this->assertSame( $inner,
			TOGoS_TS1009_Common_ForcedEndingNewlineBlob::maybe( $inner, false ), 'false passes through' );
		$this->assertSame( "x\n", $this->collect(
			TOGoS_TS1009_Common_ForcedEndingNewlineBlob::maybe( $inner, true ) ) );
	}
}
