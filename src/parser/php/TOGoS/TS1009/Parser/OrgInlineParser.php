<?php

/**
 * Org inline-markup tokenizer (v1: no nesting inside spans).
 *
 * Format-agnostic scanning, region mapping, and node building live in
 * TOGoS_TS1009_Parser_InlineParser; this class supplies the org pattern and
 * delimiter mapping. Consumes FOLDED text (paragraph/item/title lines
 * joined with single spaces) plus the region map tying folded offsets back
 * to absolute source positions.
 *
 * Flanking is regex-enforced: an opening marker may not follow an ASCII
 * word character and a closing marker may not precede one -- "2 * 3 = 6"
 * and "a*b*c" therefore stay plain text, while "see *five*." matches.
 * (Byte-wise classes: non-ASCII word characters do not flank in v1,
 * consistent with the project's byte-column convention.)
 */
class TOGoS_TS1009_Parser_OrgInlineParser extends TOGoS_TS1009_Parser_InlineParser
{
	/** First-match-wins alternatives; \k backrefs pair emphasis delimiters.
	 *  The link grammar mirrors org-link-bracket-re of Emacs 30.1: the
	 *  path excludes raw brackets, admits '\['-style bracket escapes and
	 *  'backslash-run + non-bracket' (so '\ ' stays IN the path); the
	 *  title is lazy text terminated by ']' + the closing ']' and can be
	 *  neither empty (so '[[u][]]' is not a link) nor contain ']]'. */
	protected const RE =
		'/(?<IMAGE>!\\[\\[(?<IURL>(?:[^][\\\\]|\\\\(?:\\\\\\\\)*[][]|\\\\+[^][])+)\\](?:\\[(?<IDESC>.+?)\\])?\\])'
		.'|(?<LINK>\[\[(?<LURL>(?:[^][\\\\]|\\\\(?:\\\\\\\\)*[][]|\\\\+[^][])+)\](?:\[(?<LDESC>.+?)\])?\])'
		.'|(?<!\w)(?<CODE>(?<CD>[~=])(?<CBODY>\S(?:.*?\S)?)\k<CD>)(?!\w)'
		.'|(?<!\w)(?<EM>(?<ED>[*+\/_])(?<EBODY>\S(?:.*?\S)?)\k<ED>)(?!\w)/';

	/** org-link-unescape-path: '\[', '\]', and '\\' decode; '\ ' does not. */
	protected static function decodeUrl( $raw ) {
		return preg_replace_callback( '/\\\\(.)/', function ( $mm ) {
			return strpos( '[]\\', $mm[1] ) !== false ? $mm[1] : $mm[0];
		}, $raw );
	}

	protected static function emType( $delim ) {
		return [
			'*' => TOGoS_TS1009_Common_NodeTypes::STRONG,
			'/' => TOGoS_TS1009_Common_NodeTypes::EMPHASIS,
			'_' => TOGoS_TS1009_Common_NodeTypes::UNDERLINE,
			'+' => TOGoS_TS1009_Common_NodeTypes::STRIKE_THROUGH,
		][$delim];
	}
}

