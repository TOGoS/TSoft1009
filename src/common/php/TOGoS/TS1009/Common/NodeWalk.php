<?php

/**
 * Generic node-graph traversal for model trees.
 *
 * Child nodes are not confined to the 'children' key: transform passes
 * park node lists in association attributes (Attr:affiliated,
 * Attr:affiliatedAfter), and a policy walk or safety scan that only
 * follows 'children' misses rendered content. Every whole-tree consumer
 * (taint refusal, warning collection, RefRewriting) must agree on what
 * "contained in a node" means; this class is that single definition.
 */
class TOGoS_TS1009_Common_NodeWalk
{
	private function __construct() {} // static-only

	/** Node-shaped = an array carrying a string 'classRef'. */
	public static function isNode( $value ) {
		return is_array( $value ) && isset( $value['classRef'] ) && is_string( $value['classRef'] );
	}

	/**
	 * @return array immediate child nodes of $node: node values and
	 * node lists held under any key except the non-node ones skipped
	 * below (the 'children' block list, affiliation lists, and any
	 * single-node attribute alike). Keys 'sourceLocation' and 'xmlAttrs'
	 * hold plain data, never nodes, and are skipped.
	 */
	public static function childNodes( array $node ) {
		$out = [];
		foreach( $node as $key => $value ) {
			if( !is_array( $value ) || $key === 'sourceLocation' || $key === 'xmlAttrs' ) continue;
			if( self::isNode( $value ) ) { $out[] = $value; continue; }
			foreach( $value as $item ) {
				if( self::isNode( $item ) ) $out[] = $item;
			}
		}
		return $out;
	}
}
