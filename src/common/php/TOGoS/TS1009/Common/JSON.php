<?php

/**
 * JSON view of the document model (org->JSON MVP).
 *
 * Node arrays are designed to be JSON-encodable directly: classRef carries
 * the type, children are always lists (sequential keys -> JSON arrays), and
 * understood properties are plain sibling keys. So there's little to do --
 * wrap the tree in the EarthIT pretty-printing blob (itself a push-sink) and
 * decode back through EarthIT_JSON, which restores plain arrays. (An empty
 * map that must serialize {} rather than [] would need EarthIT_JSON's
 * JSON_TYPE marker; no current node type does.)
 */
class TOGoS_TS1009_Common_JSON
{
	/** @return EarthIT_JSON_PrettyPrintedJSONBlob the tree encoded as JSON. */
	public static function format( array $document ) {
		return new EarthIT_JSON_PrettyPrintedJSONBlob( $document );
	}

	/** @return array the (tainted) document tree from a JSON blob/string (throws on garbage). */
	public static function parse( $jsonThing ) {
		$decoded = EarthIT_JSON::decode( $jsonThing );
		if( !is_array( $decoded ) ) {
			throw new RuntimeException( 'Common_JSON: decoded value is not an object/array' );
		}
		return TOGoS_TS1009_Common_Taint::taint( $decoded );
	}
}
