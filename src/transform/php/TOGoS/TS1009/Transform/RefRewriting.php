<?php

/**
 * Tree-editing pass: displaces or replaces Link/Image targets according
 * to a caller-supplied policy callback.
 *
 * This is the shape the architect asked for instead of emitter-side
 * "magic quotes": emitters serialize, transforms edit. rewrite() is
 * general — it walks every Link/Image node and lets the callback see
 * and change the pair of {actual target, parked original}. The shipped
 * convenience policy (blockScriptSchemes) moves dangerous-scheme urls
 * out of 'url' and into Attr:naughty, which the HTML renderer exposes
 * as data-naughty-href/data-naughty-src; nothing is ever silently
 * rewritten into an escaped/mangled value.
 *
 * Pure: returns a copy; taint wrappers and all other node fields are
 * preserved untouched.
 */
class TOGoS_TS1009_Transform_RefRewriting
{
	private function __construct() {} // static-only

	/**
	 * @param array $tree any node (typically a tainted root — preserved)
	 * @param callable $policy function( array {type:'href'|'src',
	 *        actual:?string, naughty:?string} ) => array of the same
	 *        shape. Returned 'actual' becomes the node's url (null or
	 *        absent: the url is removed); returned 'naughty' becomes
	 *        the parked-original attribute (null/absent: removed). The
	 *        callback may go either direction — block, restore (read
	 *        naughty, write it back as actual), or replace wholesale.
	 * @return array rewritten copy
	 */
	public static function rewrite( array $tree, callable $policy ) {
		$classRef = $tree['classRef'] ?? '';
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::LINK
			|| $classRef === TOGoS_TS1009_Common_NodeTypes::IMAGE ) {
			$tree = self::rewriteRefNode( $tree, $classRef, $policy );
		}
		if( isset( $tree['children'] ) && is_array( $tree['children'] ) ) {
			$kids = [];
			foreach( $tree['children'] as $child ) {
				$kids[] = is_array( $child ) ? self::rewrite( $child, $policy ) : $child;
			}
			$tree['children'] = $kids;
		}
		return $tree;
	}

	/**
	 * Default policy: url whose scheme is in SCRIPT_SCHEMES loses its
	 * url (removed entirely — no innocent sentinel is invented) and
	 * keeps the original in Attr:naughty. Already-parked refs pass
	 * through, so the transform is idempotent. data: urls are NOT
	 * blocked (browsers refuse top-level data: navigation anyway; the
	 * architect's ruling).
	 */
	public static function blockScriptSchemes( array $tree ) {
		return self::rewrite( $tree, function ( $ref ) {
			if( isset( $ref['naughty'] ) ) return $ref; // already decided
			$url = $ref['actual'] ?? null;
			if( $url !== null && in_array( self::schemeOf( $url ), self::SCRIPT_SCHEMES, true ) ) {
				return [ 'type' => $ref['type'], 'actual' => null, 'naughty' => $url ];
			}
			return $ref;
		} );
	}

	/** Schemes that can execute scripts in browsers (classic set). */
	private const SCRIPT_SCHEMES = [ 'javascript', 'vbscript', 'livescript', 'mocha' ];

	private static function rewriteRefNode( array $node, $classRef, callable $policy ) {
		$out = $policy( [
			'type' => $classRef === TOGoS_TS1009_Common_NodeTypes::LINK ? 'href' : 'src',
			'actual' => $node['url'] ?? null,
			'naughty' => $node['naughty'] ?? null,
		] );
		if( isset( $out['actual'] ) ) $node['url'] = $out['actual']; else unset( $node['url'] );
		if( isset( $out['naughty'] ) ) $node['naughty'] = $out['naughty']; else unset( $node['naughty'] );
		return $node;
	}

	/**
	 * Lowercased scheme of a url, or '' for relative/fragment forms.
	 * Leading whitespace and control characters are ignored (browsers
	 * ignore them there too).
	 */
	private static function schemeOf( $url ) {
		$url = ltrim( $url, " \t\r\n\x00\x0b\x0c" );
		if( preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $url, $mm ) ) return strtolower( $mm[1] );
		return '';
	}
}
