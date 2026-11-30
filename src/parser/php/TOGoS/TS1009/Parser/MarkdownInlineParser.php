<?php

/**
 * Markdown inline tokenizer: **strong** and __strong__, *emphasis* and
 * _emphasis_ (spaced here to avoid an early comment close), `code`,
 * ~~strike~~, [label](url "optional title"), ![alt](url).
 *
 * Extends the shared Inline base; group names are chosen to match what the
 * base's markNode/linkish helpers expect (LURL/LDESC, IURL/IDESC, CD/CBODY,
 * ED/EBODY), so only the pattern and delimiter mapping are local.
 * Underscore emphasis requires non-word flanking on both sides, which is
 * what keeps snake_case_word plain text.
 *
 * Destinations follow CommonMark: the simple form ends at the balanced
 * ')', may contain backslash-escaped punctuation, and excludes a leading
 * '<' (a destination starting with '<' must use the angle form to be a
 * link at all); the '<...>' form carries spaces. Label content allows
 * balanced nested brackets. Nesting is UNROLLED to NEST_DEPTH levels
 * rather than using recursive subpatterns: PCRE recursion/JIT-stack
 * limits are machine-dependent, and a mid-paragraph abort would silently
 * truncate tokenization; deeper nesting simply stays literal text.
 */
class TOGoS_TS1009_Parser_MarkdownInlineParser extends TOGoS_TS1009_Parser_InlineParser
{
	/** bracket/paren nesting levels honored inside labels/destinations. */
	private const NEST_DEPTH = 6;

	protected static function re() {
		return self::alternation( true );
	}

	/**
	 * The nesting-free variant: labels/destinations stop at the first
	 * ']' / ')' with no balanced-paren or nested-bracket support. Only
	 * used if the unrolled scan somehow still fails the engine.
	 */
	protected static function flatRe() {
		return self::alternation( false );
	}

	/**
	 * @param bool $nest whether labels/destinations honor balanced
	 *        nesting (unrolled NEST_DEPTH levels) or stop at first closer
	 */
	private static function alternation( $nest ) {
		$label = $nest ? self::nestingLabel() : '[^\]]*';
		$dest = $nest
			?'<(?:[^>\\\\]|\\\\.)*>|(?![<])' . self::nestingDest()
			:'<[^>]*>|(?![<])[^()\\s\\\\]*';
		$tail = '(?:[ \\t]+"[^"]*")?\\))';
		return '/(?<IMAGE>!\\[(?<IDESC>' . $label . ')\\]\\((?<IURL>' . $dest . ')' . $tail
			.'|(?<LINK>\[(?<LDESC>' . $label . ')\]\\((?<LURL>' . $dest . ')' . $tail
			.'|(?<CODE>(?<CD>`)(?<CBODY>[^`\n]+)\k<CD>)'
			.'|(?<!\w)(?<EM>(?<ED>\*\*|__|~~|\*|_)(?<EBODY>\S(?:.*?\S)?)\k<ED>)(?!\w)/';
	}

	/** '(?:char|escaped|\[inner\])*' chained NEST_DEPTH times. */
	private static function nestingLabel() {
		$body = '(?:[^][\\\\]|\\\\.)*';
		for( $i = 0; $i < self::NEST_DEPTH; ++$i ) {
			$body = '(?:[^][\\\\]|\\\\.|\\[' . $body . '\\])*';
		}
		return $body;
	}

	/** same chaining for '(' pairs in a destination. */
	private static function nestingDest() {
		$body = '(?:[^()\\s\\\\]|\\\\.)*';
		for( $i = 0; $i < self::NEST_DEPTH; ++$i ) {
			$body = '(?:[^()\\s\\\\]|\\\\.|\\(' . $body . '\\))*';
		}
		return $body;
	}

	protected static function decodeUrl( $raw ) {
		if( strlen( $raw ) >= 2 && $raw[0] === '<' && substr( $raw, -1 ) === '>' ) $raw = substr( $raw, 1, -1 );
		return self::unescapePunctuation( $raw );
	}

	protected static function decodeLabel( $raw ) { return self::unescapePunctuation( $raw ); }

	/** CommonMark: backslash escapes an ASCII punctuation char only. */
	private static function unescapePunctuation( $s ) {
		return preg_replace_callback( '/\\\\(.)/', function ( $mm ) {
			return ctype_punct( $mm[1] ) ? $mm[1] : $mm[0];
		}, $s );
	}

	protected static function emType( $delim ) {
		return [
			'**' => TOGoS_TS1009_Common_NodeTypes::STRONG,
			'__' => TOGoS_TS1009_Common_NodeTypes::STRONG,
			'~~' => TOGoS_TS1009_Common_NodeTypes::STRIKE_THROUGH,
			'*' => TOGoS_TS1009_Common_NodeTypes::EMPHASIS,
			'_' => TOGoS_TS1009_Common_NodeTypes::EMPHASIS,
		][$delim];
	}
}
