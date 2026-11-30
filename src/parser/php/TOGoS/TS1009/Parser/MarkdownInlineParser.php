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
 */
class TOGoS_TS1009_Parser_MarkdownInlineParser extends TOGoS_TS1009_Parser_InlineParser
{
	protected const RE =
		'/(?<IMAGE>!\[(?<IDESC>(?:[^][\\\\]|\\\\.|\\[(?&IDESC)\\])*)\\]'
		.'\\((?<IURL><(?:[^>\\\\]|\\\\.)*>|(?:[^()\\s\\\\]|\\\\.|\\((?&IURL)\\))*)(?:[ \\t]+"[^"]*")?\\))'
		.'|(?<LINK>\[(?<LDESC>(?:[^][\\\\]|\\\\.|\[(?&LDESC)\])*)\]'
		.'\\((?<LURL><(?:[^>\\\\]|\\\\.)*>|(?:[^()\\s\\\\]|\\\\.|\\((?&LURL)\\))*)(?:[ \\t]+"[^"]*")?\\))'
		.'|(?<CODE>(?<CD>`)(?<CBODY>[^`\n]+)\k<CD>)'
		.'|(?<!\w)(?<EM>(?<ED>\*\*|__|~~|\*|_)(?<EBODY>\S(?:.*?\S)?)\k<ED>)(?!\w)/';

	protected static function decodeUrl( $raw ) {
		if( strlen( $raw ) >= 2 && $raw[0] === '<' && substr( $raw, -1 ) === '>' ) $raw = substr( $raw, 1, -1 );
		return self::unescapePunct( $raw );
	}

	protected static function decodeLabel( $raw ) { return self::unescapePunct( $raw ); }

	/** CommonMark: backslash escapes an ASCII punctuation char only. */
	private static function unescapePunct( $s ) {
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
