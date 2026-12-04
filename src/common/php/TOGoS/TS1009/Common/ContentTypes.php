<?php

/**
 * Content-type vocabulary: canonical MIME strings for the formats this
 * library speaks, plus pure-string utilities (normalization of declared
 * types, extension mapping).
 */
class TOGoS_TS1009_Common_ContentTypes
{
	public const ORG = 'text/org';
	public const MARKDOWN = 'text/markdown';
	public const TEF = 'text/x-tef';
	public const HTML = 'text/html';
	public const XML = 'application/xml';
	public const JSON = 'application/json';
	public const PLAIN = 'text/plain';
	// Featureless text, and ties at any evidence tier, resolve here: both
	// Org and Markdown are "markdownish" formats and the architect's house
	// default errs Org (renders identically to markdown for plain prose).
	public const DEFAULT_MARKDOWNISH = self::ORG;
	// Markdownish text of ambiguous exact format (could be Org, Markdown, ...)
	public const AMBIGUOUS = 'text/x-ambiguous-markup';

	/** Declared-type aliases seen in the wild that map to a canonical type. */
	private const ALIASES = [
		'text/x-org' => self::ORG,
		'text/org-mode' => self::ORG,
		'application/org-mode' => self::ORG,
		'text/x-markdown' => self::MARKDOWN,
		'text/md' => self::MARKDOWN,
		'application/x-tef' => self::TEF,
		'text/tef' => self::TEF,
	];

	/**
	 * Canonicalize a declared (not content-derived) type: trim, lowercase,
	 * strip ';'-parameters, map known aliases. Unknown types pass through
	 * -- normalization never invents or rejects a caller's declaration.
	 */
	public static function normalize( $declaredType ) {
		$t = trim( (string)$declaredType );
		$semi = strpos( $t, ';' );
		if( $semi !== false ) $t = rtrim( substr( $t, 0, $semi ) );
		$t = strtolower( $t );
		return isset( self::ALIASES[$t] ) ? self::ALIASES[$t] : $t;
	}

	/**
	 * @param string $extOrName extension ('org') or a dotted name ('a.md');
	 *        anything else returns null.
	 */
	public static function fromExtension( $extOrName ) {
		$e = strtolower( (string)$extOrName );
		if( strpos( $e, '.' ) !== false ) $e = pathinfo( $e, PATHINFO_EXTENSION );
		$map = [
			'org' => self::ORG,
			'md' => self::MARKDOWN, 'markdown' => self::MARKDOWN,
			'mdown' => self::MARKDOWN, 'mkd' => self::MARKDOWN,
			'tef' => self::TEF,
			'html' => self::HTML, 'htm' => self::HTML,
			'xml' => self::XML,
			'json' => self::JSON,
			'txt' => self::PLAIN, 'text' => self::PLAIN, 'log' => self::PLAIN,
		];
		return isset( $map[$e] ) ? $map[$e] : null;
	}

	private function __construct() {} // static-only
}
