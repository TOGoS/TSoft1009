<?php

/**
 * Tree-editing pass: displaces or replaces Link/Image targets according
 * to a caller-supplied policy callback.
 *
 * Emitters serialize; this (or a pass like it) is where url policy
 * EDITS the tree. rewrite() is general — it walks every Link/Image node
 * in the whole node graph (children and off-children lists alike, via
 * Common_NodeWalk's definition) and lets the policy see and change the
 * pair of {actual target, parked original}. The shipped convenience
 * policy (blockScriptSchemes) moves dangerous-scheme urls out of
 * 'url' and into Attr:naughty, which the HTML renderer exposes as
 * data-naughty-href/data-naughty-src.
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
	 *        shape. Returned 'actual' becomes the node's url, returned
	 *        'naughty' becomes the parked-original attribute; null (or
	 *        absent) removes the respective key. Non-string non-null
	 *        values throw. The callback may go either direction —
	 *        block, restore (read naughty, write it back as actual), or
	 *        replace wholesale. 'type' is informational: a returned
	 *        'type' is ignored (href-vs-src follows the node's classRef
	 *        at emit time).
	 * @return array rewritten copy
	 */
	public static function rewrite( array $tree, callable $policy ) {
		$classRef = $tree['classRef'] ?? '';
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::LINK
			|| $classRef === TOGoS_TS1009_Common_NodeTypes::IMAGE ) {
			$tree = self::rewriteRefNode( $tree, $classRef, $policy );
		}
		foreach( $tree as $key => $value ) {
			if( !is_array( $value ) || $key === 'sourceLocation' || $key === 'xmlAttrs' ) continue;
			if( TOGoS_TS1009_Common_NodeWalk::isNode( $value ) ) {
				$tree[$key] = self::rewrite( $value, $policy );
				continue;
			}
			foreach( $value as $i => $item ) {
				if( TOGoS_TS1009_Common_NodeWalk::isNode( $item ) ) $tree[$key][$i] = self::rewrite( $item, $policy );
			}
		}
		return $tree;
	}

	/**
	 * Default policy: a LIVE url (Attr:url) whose scheme can execute
	 * scripts loses its url — removed entirely, no innocent sentinel is
	 * invented — and the displaced target lands in Attr:naughty. A live
	 * url always wins the park slot: a node arriving with both an
	 * executable url and an already-parked value gets that url blocked
	 * (the old parked value is data that was never a live target).
	 * Nodes whose url is already absent pass through, so the transform
	 * is idempotent on its own output. data: urls are not blocked:
	 * browsers refuse top-level data: navigation, and inline data:image
	 * srcs are legitimate.
	 */
	public static function blockScriptSchemes( array $tree ) {
		return self::rewrite( $tree, function ( $ref ) {
			$url = $ref['actual'] ?? null;
			if( $url !== null && self::isScriptSchemeUrl( $url ) ) {
				return [ 'type' => $ref['type'], 'actual' => null, 'naughty' => $url ];
			}
			return $ref;
		} );
	}

	/**
	 * @return bool whether $url resolves to a scheme that can execute
	 * scripts (the classic browser set) once a browser would have
	 * cleaned it: tab/LF/CR are stripped EVERYWHERE (WHATWG url parsing
	 * ignores them at any position), other leading whitespace/control
	 * characters are trimmed.
	 */
	public static function isScriptSchemeUrl( $url ) {
		return in_array( self::schemeOf( $url ), [ 'javascript', 'vbscript', 'livescript', 'mocha' ], true );
	}

	private static function rewriteRefNode( array $node, $classRef, callable $policy ) {
		$out = $policy( [
			'type' => $classRef === TOGoS_TS1009_Common_NodeTypes::LINK ? 'href' : 'src',
			'actual' => $node['url'] ?? null,
			'naughty' => $node['naughty'] ?? null,
		] );
		foreach( [ 'actual' => 'url', 'naughty' => 'naughty' ] as $field => $key ) {
			$value = $out[$field] ?? null;
			if( $value !== null && !is_string( $value ) ) {
				throw new RuntimeException(
					'RefRewriting: policy returned non-string '.$field.' (use null to remove Attr:'.$key.')' );
			}
			if( $value === null ) unset( $node[$key] ); else $node[$key] = $value;
		}
		return $node;
	}

	/**
	 * Lowercased scheme of a browser-cleaned url, or '' for
	 * relative/fragment forms.
	 */
	private static function schemeOf( $url ) {
		$url = preg_replace( '/[\x09\x0a\x0d]/', '', (string)$url );
		$url = ltrim( $url, " \x00\x0b\x0c" );
		if( preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $url, $mm ) ) return strtolower( $mm[1] );
		return '';
	}
}
