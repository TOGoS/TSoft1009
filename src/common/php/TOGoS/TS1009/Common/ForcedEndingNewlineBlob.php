<?php

/**
 * Nife_Blob decorator: streams an inner blob and writes one trailing
 * "\n" iff any bytes were written and the last wasn't already a newline.
 *
 * No end-of-stream signaling is needed inside the chunk callback: Nife
 * writeTo() drives the inner writeTo() synchronously, so when it returns
 * the data is done -- the last-byte check happens after. During
 * streaming the wrapper merely remembers the final byte it forwarded.
 *
 * An empty inner emits nothing: no unterminated line, no newline (an
 * empty document stays an empty blob).
 *
 * Policy note: the library's format() functions deliberately do NOT
 * take this as an option -- whether output should end with an LF
 * depends on context (file vs pipe, format semantics). Wrap at the
 * call site; util/convert applies it to ALL output including TEF,
 * acknowledging that for TEF that appends one LF to the final
 * entry's content value when it was unterminated (accepted for a
 * demo tool; tef:content-length is the spec's exactness hatch).
 */
class TOGoS_TS1009_Common_ForcedEndingNewlineBlob implements Nife_Blob
{
	private $inner;

	/** @return Nife_Blob the blob wrapped iff $force */
	public static function maybe( Nife_Blob $blob, bool $force ) {
		return $force ? self::of( $blob ) : $blob;
	}

	public static function of( Nife_Blob $inner ) {
		$b = new self();
		$b->inner = $inner;
		return $b;
	}

	/** Content length depends on streaming history; reported unknown. */
	public function getLength() { return null; }

	public function writeTo( $callback ) {
		$last = null;
		$this->inner->writeTo( function ( $chunk ) use ( $callback, &$last ) {
			$len = strlen( $chunk );
			if( $len > 0 ) $last = $chunk[$len - 1];
			$callback( $chunk );
		} );
		if( $last !== null && $last !== "\n" ) $callback( "\n" );
	}

	public function __toString() {
		$s = (string)$this->inner;
		return ( $s !== '' && substr( $s, -1 ) !== "\n" ) ? $s."\n" : $s;
	}

	private function __construct() {}
}
