<?php

/**
 * Base for the inline-markup tokenizers (org, markdown, ...).
 *
 * Format-agnostic machinery lives here: the folded-text scan loop, the
 * region map translating folded offsets to absolute source positions, and
 * the node builders. Subclasses supply only the match pattern (static::re(),
 * normally their RE constant, with these named groups when present:
 * IMAGE/IURL/IDESC, LINK/LURL/LDESC, CODE/CD/CBODY, EM/ED/EBODY) and an
 * emType() delimiter mapping.
 *
 * Shared conventions: code content verbatim; link urls and labels pass
 * through decodeUrl/decodeLabel hooks (default verbatim; subclasses decode
 * their format's escape mechanism there); flanking guards for
 * emphasis/code delimiters; regions must not be empty.
 */
abstract class TOGoS_TS1009_Parser_InlineParser
{
	private function __construct() {} // static-only base

	/** Match pattern; subclass default is its RE constant. */
	protected static function re() { return static::RE; }

	/**
	 * Non-nesting variant of re(), used when the primary scan cannot run
	 * (engine resource limits); default assumes RE is already linear.
	 */
	protected static function flatRe() { return static::RE; }

	/**
	 * @param string $folded joined text to tokenize
	 * @param array $regions one per source line: {foldStart, foldLen, absStart, line, lineStartByte}
	 * @param string $sourceRef label stamped into every sourceLocation
	 * @return array inline nodes (Text plus any markup spans), never empty
	 */
	public static function parse( $folded, array $regions, $sourceRef ) {
		if( $regions === [] ) {
			throw new InvalidArgumentException( 'Inline::parse: regions must not be empty' );
		}
		$nodes = [];
		$pos = 0;
		$sets = [];
		if( preg_match_all( static::re(), $folded, $sets, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) === false ) {
			// pattern exceeded an engine limit; a resource-limited abort
			// must never silently truncate the rest of the paragraph, so
			// re-scan linearly (and give up scanning entirely only if
			// even that fails)
			$sets = [];
			if( preg_match_all( static::flatRe(), $folded, $sets, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) === false ) {
				$sets = [];
			}
		}
		foreach( $sets as $m ) {
			$start = $m[0][1];
			$end = $start + strlen( $m[0][0] );
			if( $start > $pos ) $nodes[] = self::textNode( $folded, $pos, $start, $regions, $sourceRef );
			$nodes[] = self::markNode( $m, $regions, $sourceRef );
			$pos = $end;
		}
		if( $pos < strlen( $folded ) || $nodes === [] ) {
			$nodes[] = self::textNode( $folded, $pos, strlen( $folded ), $regions, $sourceRef );
		}
		return $nodes;
	}

	protected static function markNode( array $m, array $regions, $sourceRef ) {
		if( self::hit( $m, 'IMAGE' ) ) return self::linkish( TOGoS_TS1009_Common_NodeTypes::IMAGE, $m, 'IURL', 'IDESC', $regions, $sourceRef );
		if( self::hit( $m, 'LINK' ) ) return self::linkish( TOGoS_TS1009_Common_NodeTypes::LINK, $m, 'LURL', 'LDESC', $regions, $sourceRef );
		if( self::hit( $m, 'CODE' ) ) return self::spanNode( TOGoS_TS1009_Common_NodeTypes::CODE_SPAN, $m, 'CBODY', $regions, $sourceRef );
		return self::spanNode( static::emType( $m['ED'][0] ), $m, 'EBODY', $regions, $sourceRef );
	}

	/** Delimiter string -> emphasis-ish classRef; subclass-defined. */
	protected static function emType( $delim ) {
		throw new RuntimeException( 'Inline subclass must implement emType()' );
	}

	/** True when the named group participated in this match. */
	protected static function hit( array $m, $name ) {
		return isset( $m[$name] ) && is_array( $m[$name] ) && $m[$name][1] !== -1;
	}

	/** Emphasis/code forms: span covers the markers; body is the one Text child. */
	protected static function spanNode( $classRef, array $m, $bodyKey, array $regions, $sourceRef ) {
		return [
			'classRef' => $classRef,
			'children' => [ self::groupNode( $m[$bodyKey], $regions, $sourceRef ) ],
			'sourceLocation' => self::matchSpan( $m[0], $regions, $sourceRef ),
		];
	}

	/** Link/Image: url prop; label = description when present, else the
	 *  (decoded) url itself -- so escaped-path self-labels still compare
	 *  equal at emit time. */
	protected static function linkish( $classRef, array $m, $urlKey, $descKey, array $regions, $sourceRef ) {
		$hasDesc = self::hit( $m, $descKey );
		$url = static::decodeUrl( $m[$urlKey][0] );
		$labelGroup = $hasDesc ? $m[$descKey] : $m[$urlKey];
		$labelText = $hasDesc ? static::decodeLabel( $labelGroup[0] ) : $url;
		return [
			'classRef' => $classRef,
			'url' => $url,
			'children' => [ self::textNode( null, $labelGroup[1],
				$labelGroup[1] + strlen( $labelGroup[0] ), $regions, $sourceRef,
				$labelText ) ],
			'sourceLocation' => self::matchSpan( $m[0], $regions, $sourceRef ),
		];
	}

	/** Format hooks: decode the captured url/label (default verbatim). */
	protected static function decodeUrl( $raw ) { return $raw; }
	protected static function decodeLabel( $raw ) { return $raw; }

	protected static function groupNode( array $capture, array $regions, $sourceRef ) {
		return self::textNode( null, $capture[1], $capture[1] + strlen( $capture[0] ), $regions, $sourceRef, $capture[0] );
	}

	protected static function textNode( $folded, $from, $to, array $regions, $sourceRef, $literal = null ) {
		$text = $literal !== null ? $literal : substr( $folded, $from, $to - $from );
		return [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TEXT,
			'text' => $text,
			'sourceLocation' => self::span( $regions, $sourceRef, $from, $to ),
		];
	}

	protected static function matchSpan( array $match, array $regions, $sourceRef ) {
		return self::span( $regions, $sourceRef, $match[1], $match[1] + strlen( $match[0] ) );
	}

	/** Folded-offset range -> absolute sourceLocation (end-exclusive bytes). */
	protected static function span( array $regions, $sourceRef, $from, $to ) {
		$s = self::map( $regions, $from );
		$e = self::map( $regions, $to );
		return TOGoS_TS1009_Common_SourceLocation::create(
			$sourceRef, $s['abs'], $s['line'], $s['col'], $e['abs'], $e['line'], $e['col'] );
	}

	/**
	 * Folded position -> absolute {abs, line, col}. A position at a region
	 * boundary (fold space, which belongs to no region) resolves against the
	 * region ending there; past-the-end resolves against the last region.
	 */
	protected static function map( array $regions, $foldedPos ) {
		foreach( $regions as $r ) {
			if( $foldedPos <= $r['foldStart'] + $r['foldLen'] ) {
				$abs = $r['absStart'] + ( $foldedPos - $r['foldStart'] );
				return [ 'abs' => $abs, 'line' => $r['line'], 'col' => $abs - $r['lineStartByte'] ];
			}
		}
		$r = $regions[count( $regions ) - 1];
		$abs = $r['absStart'] + $r['foldLen'];
		return [ 'abs' => $abs, 'line' => $r['line'], 'col' => $abs - $r['lineStartByte'] ];
	}
}
