<?php

/**
 * Nife_Blob wrapper: if the wrapped blob is non-empty and doesn't end
 * in a newline, this adds one.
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
