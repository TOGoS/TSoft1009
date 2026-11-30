<?php

/**
 * Org semantics transform: a pure tree->tree pass run after parsing.
 *
 * Parses are syntax-honest (every '#+' line is a free-standing
 * OrgDirective); this pass attaches the ones that MEAN something:
 *  - affiliated keywords (#+NAME/#+TBLNAME/#+CAPTION/#+LABEL, case- and
 *    spelling-verbatim) attach to the ADJACENT element that follows them
 *    (a blank line or any intervening block breaks adjacency, per org);
 *  - #+TBLFM attaches AFTER the adjacent table it follows;
 *  - a leading run of file-keywords (#+TITLE, #+DATE, ...) becomes a
 *    Metadata wrapper node (flavor 'orgHeader') holding the directives
 *    verbatim.
 * Anything unrecognized stays a free-standing OrgDirective, so the pass
 * loses nothing: affiliated/affiliatedAfter lists carry the original
 * directive nodes (values, spelling, and source spans intact), and the
 * emitters re-emit them on their original side of the host block. The
 * pass is idempotent.
 */
class TOGoS_TS1009_Parser_OrgTransform
{
	private const AFFILIATE_BEFORE = [ 'NAME', 'TBLNAME', 'CAPTION', 'LABEL', 'ATTR_*' ];
	private const AFFILIATE_AFTER = [ 'TBLFM' ];
	// org file-level keywords, meaningful only as the document's preamble.
	private const FILE_KEYWORDS = [
		'TITLE', 'DATE', 'AUTHOR', 'EMAIL', 'DESCRIPTION', 'KEYWORDS',
		'LANGUAGE', 'OPTIONS',
	];
	// classRefs an affiliated run may land on (never Sections/headings).
	private const TARGETS = [
		TOGoS_TS1009_Common_NodeTypes::TABLE,
		TOGoS_TS1009_Common_NodeTypes::PARAGRAPH,
		TOGoS_TS1009_Common_NodeTypes::CODE_BLOCK,
		TOGoS_TS1009_Common_NodeTypes::ORG_LITERAL,
	];
	// classRefs whose 'children' are a block list to recurse into.
	private const CONTAINERS = [
		TOGoS_TS1009_Common_NodeTypes::DOCUMENT,
		TOGoS_TS1009_Common_NodeTypes::FRAGMENT,
		TOGoS_TS1009_Common_NodeTypes::SECTION,
		TOGoS_TS1009_Common_NodeTypes::ITEM,
	];

	/** @return array a copy of $tree with directives associated. */
	public static function associate( array $tree ) {
		if( TOGoS_TS1009_Common_Taint::isTainted( $tree ) ) {
			// unwrapOne's shape rules apply (single inner node, or a
			// Fragment merge for malformed wrappers); no child is lost
			$inner = TOGoS_TS1009_Common_Taint::unwrapOne( $tree );
			return [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::TAINTED, 'children' => [ self::associate( $inner ) ] ];
		}
		$tree = self::transformListOwner( $tree );
		return $tree;
	}

	private static function transformListOwner( array $node ) {
		$classRef = $node['classRef'] ?? '';
		if( !in_array( $classRef, self::CONTAINERS, true ) || !isset( $node['children'] ) ) {
			return $node;
		}
		$children = [];
		foreach( self::associateList( $node['children'] ) as $child ) {
			$children[] = self::transformListOwner( $child );
		}
		$node['children'] = $children;
		return $node;
	}

	/**
	 * One block list: consume the preamble run, then re-walk attaching
	 * affiliated runs to following elements / TBLFM to preceding tables.
	 */
	private static function associateList( array $nodes ) {
		// --- leading file-keyword run -> Metadata wrapper ---
		$preamble = [];
		$i = 0;
		foreach( $nodes as $node ) {
			if( !self::isKeyword( $node, self::FILE_KEYWORDS ) ) break;
			$preamble[] = $node;
			++$i;
		}
		$out = $preamble === [] ? [] : [ self::wrapMetadata( $preamble ) ];
		$rest = array_slice( $nodes, $i );

		// --- affiliated / TBLFM association ---
		$pending = []; // consecutive affiliated-before directives awaiting a target
		$flushPending = function () use ( &$pending, &$out ) {
			foreach( $pending as $p ) $out[] = $p;
			$pending = [];
		};
		foreach( $rest as $node ) {
			if( self::isKeyword( $node, self::AFFILIATE_BEFORE ) ) {
				if( $pending !== [] && !self::adjacent( $pending[count( $pending ) - 1], $node ) ) {
					$flushPending(); // a gap breaks the chain
				}
				$pending[] = $node;
				continue;
			}
			if( self::isKeyword( $node, self::AFFILIATE_AFTER ) ) {
				$last = $out === [] ? null : $out[count( $out ) - 1];
				// consecutive TBLFM lines chain onto the run org concatenates
				// into one formula (pickle round 6 M1): the adjacency anchor
				// is the last attached line, not the table body's end
				$anchor = $last;
				if( $last !== null && !empty( $last['affiliatedAfter'] ) ) {
					$aa = $last['affiliatedAfter'];
					$anchor = $aa[count( $aa ) - 1];
				}
				if( $pending === [] && $last !== null
					&& ( $last['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TABLE
					&& self::adjacent( $anchor, $node ) ) {
					$last['affiliatedAfter'] = array_merge( $last['affiliatedAfter'] ?? [], [ $node ] );
					$out[count( $out ) - 1] = $last;
				} else {
					$flushPending();
					$out[] = $node;
				}
				continue;
			}
			if( $pending !== [] ) {
				if( in_array( $node['classRef'] ?? '', self::TARGETS, true )
					&& self::adjacent( $pending[count( $pending ) - 1], $node ) ) {
					$node['affiliated'] = array_merge( $node['affiliated'] ?? [], $pending );
					$pending = [];
				} else {
					$flushPending(); // dangling or untargetable: verbatim siblings
				}
			}
			$out[] = $node;
		}
		$flushPending(); // EOF with no target: stays free-standing
		return $out;
	}

	/** Keyword match; patterns ending in '*' are prefixes (ATTR_*). */
	private static function isKeyword( array $node, array $keywords ) {
		if( ( $node['classRef'] ?? '' ) !== TOGoS_TS1009_Common_NodeTypes::ORG_DIRECTIVE ) return false;
		$kw = strtoupper( $node['keyword'] ?? '' );
		foreach( $keywords as $pattern ) {
			if( substr( $pattern, -1 ) === '*' ) {
				if( strncmp( $kw, $pattern, strlen( $pattern ) - 1 ) === 0 ) return true;
			} elseif( $kw === $pattern ) {
				return true;
			}
		}
		return false;
	}

	/** True when $b starts on the line right after $a ends. */
	private static function adjacent( array $a, array $b ) {
		$la = $a['sourceLocation']['endLine'] ?? null;
		$lb = $b['sourceLocation']['startLine'] ?? null;
		return $la !== null && $lb !== null && $la + 1 === $lb;
	}

	private static function wrapMetadata( array $directives ) {
		$first = $directives[0]['sourceLocation'] ?? null;
		$last = $directives[count( $directives ) - 1]['sourceLocation'] ?? null;
		$node = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::METADATA,
			'flavor' => TOGoS_TS1009_Common_NodeTypes::FLAVOR_ORG_HEADER,
			'children' => $directives,
		];
		if( $first !== null && $last !== null ) {
			$node['sourceLocation'] = TOGoS_TS1009_Common_SourceLocation::create(
				$first['source'], $first['startByte'], $first['startLine'], $first['startCol'],
				$last['endByte'], $last['endLine'], $last['endCol'] );
		}
		return $node;
	}

	private function __construct() {} // static-only
}
