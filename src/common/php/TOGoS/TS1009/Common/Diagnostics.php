<?php

/**
 * Tree-wide diagnostic collection: walks any node tree (format-agnostic —
 * only the classRef convention is known here) and gathers Warning nodes
 * wherever they sit: block lists, section bodies, and the transformation
 * pass's affiliated/affiliatedAfter property lists.
 *
 * Consumers decide policy — render them (the html emitter does), escalate
 * to errors (a caller-side `if( $warnings ) throw ...`), or ignore.
 */
class TOGoS_TS1009_Common_Diagnostics
{
	/** @return array Warning nodes (each still carries message+sourceLocation). */
	public static function collect( array $tree ) {
		$found = [];
		self::walk( $tree, $found );
		return $found;
	}

	/** @return string one-line-per-warning rendering, TOGETLTSV-style locations. */
	public static function summarize( array $warnings ) {
		$lines = [];
		foreach( $warnings as $w ) {
			$lines[] = TOGoS_TS1009_Common_SourceLocation::toString( $w['sourceLocation'] ?? [] )
				.': '.( $w['message'] ?? 'warning' );
		}
		return implode( "\n", $lines );
	}

	private static function walk( array $node, array &$found ) {
		if( ( $node['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::WARNING ) {
			$found[] = $node;
			return;
		}
		foreach( $node as $key => $value ) {
			if( !is_array( $value ) || $key === 'sourceLocation' || $key === 'xmlAttrs' ) continue;
			foreach( $value as $v ) if( is_array( $v ) ) self::walk( $v, $found );
		}
	}

	private function __construct() {} // static-only
}
