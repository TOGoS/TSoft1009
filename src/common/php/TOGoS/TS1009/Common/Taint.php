<?php

/**
 * Taint tracking for parsed trees (Perl taint-mode idiom).
 *
 * Parsers return trees wrapped in a NodeType:Tainted node: freshly parsed
 * content has not been vetted by the consumer. Renderers
 * (org/markdown/HTML/TEF emitters) refuse tainted input outright; the
 * caller signals "I have made this tree safe to my satisfaction" by
 * calling untaint() after whatever transforms it wants (e.g.
 * TOGoS_TS1009_Transform_RefRewriting). The lossless JSON transport
 * carries taint through unchanged, so a tainted tree survives storage.
 */
class TOGoS_TS1009_Common_Taint
{
	private function __construct() {} // static-only

	/** @return array $tree wrapped in Tainted, unless it already is. */
	public static function taint( array $tree ) {
		if( ( $tree['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TAINTED ) return $tree;
		return [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::TAINTED, 'children' => [ $tree ] ];
	}

	/** @return array $tree with the (outermost) Tainted wrapper removed. */
	public static function untaint( array $tree ) {
		while( self::isTainted( $tree ) ) $tree = self::unwrapOne( $tree );
		return $tree;
	}

	/**
	 * Remove exactly one wrapper layer. A malformed wrapper's children
	 * are merged into a Fragment (keeping content is the model's
	 * standing preference); non-array children are unrecoverable garbage
	 * and throw.
	 */
	public static function unwrapOne( array $tree ) {
		if( !self::isTainted( $tree ) ) return $tree;
		if( !isset( $tree['children'] ) ) return [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::FRAGMENT, 'children' => [],
		];
		if( !is_array( $tree['children'] ) ) {
			throw new RuntimeException( 'Taint::unwrapOne: malformed Tainted wrapper, children must be an array' );
		}
		$kids = $tree['children'];
		return count( $kids ) === 1 ? $kids[0] : [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::FRAGMENT, 'children' => $kids,
		];
	}

	/** @return bool whether $tree's root is the Tainted wrapper. */
	public static function isTainted( array $tree ) {
		return ( $tree['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TAINTED;
	}

	/**
	 * @throws RuntimeException if a Tainted node appears ANYWHERE in the
	 * node graph reachable from $tree — including off-'children' keys
	 * like Attr:affiliated lists, which renderers emit. Renderers call
	 * this before touching content.
	 */
	public static function requireUntainted( array $tree, $who ) {
		if( self::isTainted( $tree ) ) {
			throw new RuntimeException(
				$who.': refusing to emit a tainted tree; declare it safe with '.
				'TOGoS_TS1009_Common_Taint::untaint() (after any policy transforms)' );
		}
		foreach( TOGoS_TS1009_Common_NodeWalk::childNodes( $tree ) as $child ) {
			self::requireUntainted( $child, $who );
		}
	}
}
