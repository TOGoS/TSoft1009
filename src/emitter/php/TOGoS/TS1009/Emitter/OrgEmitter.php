<?php

/**
 * Simplified org emitter: root node tree -> canonical org text.
 *
 * Canonical layout (chosen so that parse(emit(parse(x))) is a fixpoint):
 *  - top-level blocks (all block types: Sections, Paragraphs, Items,
 *    Tables, literals, directives, comments) separated by one blank
 *    line, text ends with a final newline;
 *  - inside a Section: headline line, blank, then member blocks;
 *  - Items: marker preserved, two-space indent per nesting level, nested
 *    items on the next line without a blank separator;
 *  - inline spans re-emit their markup (code canonicalizes to ~t~;
 *    self-label links to [[url]]).
 */
class TOGoS_TS1009_Emitter_OrgEmitter
{
	/** @return Nife_Blob org text for the given root node array. */
	public static function format( array $document ) {
		TOGoS_TS1009_Common_Taint::requireUntainted( $document, 'OrgEmitter::format' );
		$blocks = [];
		foreach( $document['children'] as $child ) {
			$block = self::block( $child, 0 );
			if( $block !== null ) $blocks[] = $block;
		}
		return new Nife_StringBlob( $blocks === [] ? '' : implode( "\n\n", $blocks )."\n" );
	}

	/** Render one block-level node, or null if it renders to nothing. */
	private static function codeText( array $node ) {
		$out = '';
		foreach( $node['children'] ?? [] as $child ) {
			if( ( $child['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TEXT ) $out .= $child['text'];
		}
		return $out;
	}

	private static function block( array $node, $depth ) {
		// Warnings are tree annotations, not content: org/md text must not
		// change (byte-stability), consumers collect them instead.
		if( ( $node['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::WARNING ) return null;
		// Affiliated directives (set by Parser_OrgTransform) glue to the
		// body without a blank line: before-run above, after-run below.
		$body = self::blockBody( $node, $depth );
		$lines = [];
		foreach( $node['affiliated'] ?? [] as $d ) $lines[] = self::directiveLine( $d );
		if( $body !== null && $body !== '' ) $lines[] = $body;
		foreach( $node['affiliatedAfter'] ?? [] as $d ) $lines[] = self::directiveLine( $d );
		return $lines === [] ? null : implode( "\n", $lines );
	}

	/** OrgDirective verbatim: keyword spelling (TBLNAME synonym included) and value.
	 *  Public: the md emitter renders identical org-flavored directive lines (L5). */
	public static function directiveLine( array $node ) {
		return '#+'.$node['keyword'].( isset( $node['value'] ) ? ': '.$node['value'] : '' );
	}

	/** One drawer entry line: ':KEY: value' (empty value keeps the bare form). */
	public static function drawerEntryLine( array $property ) {
		$value = $property['value'] ?? '';
		return ':'.$property['key'].( $value === '' ? ':' : ': '.$value );
	}

	/**
	 * Metadata wrapper by flavor — the single renderer shared with the md
	 * emitter: property drawers re-emit with their (verbatim) delimiter
	 * lines and entry spelling; other flavors are directive-line lists.
	 */
	public static function metadataLines( array $node ) {
		if( ( $node['flavor'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::FLAVOR_PROPERTIES_DRAWER ) {
			$lines = [ $node['open'] ?? ':PROPERTIES:' ];
			foreach( $node['children'] ?? [] as $p ) $lines[] = self::drawerEntryLine( $p );
			$lines[] = $node['close'] ?? ':END:';
			return implode( "\n", $lines );
		}
		$lines = [];
		foreach( $node['children'] ?? [] as $d ) $lines[] = self::directiveLine( $d );
		return $lines === [] ? null : implode( "\n", $lines );
	}

	/** A propertiesDrawer Metadata whose source lines butted against the headline. */
	private static function isGluedDrawer( array $child, array $head ) {
		if( ( $child['classRef'] ?? '' ) !== TOGoS_TS1009_Common_NodeTypes::METADATA ) return false;
		if( ( $child['flavor'] ?? '' ) !== TOGoS_TS1009_Common_NodeTypes::FLAVOR_PROPERTIES_DRAWER ) return false;
		$a = $head['sourceLocation']['endLine'] ?? null;
		$b = $child['sourceLocation']['startLine'] ?? null;
		return $a !== null && $b !== null && $a + 1 === $b;
	}

	private static function blockBody( array $node, $depth ) {
		switch( $node['classRef'] ) {
			case TOGoS_TS1009_Common_NodeTypes::SECTION:
				$parts = [];
				foreach( $node['children'] as $child ) {
					if( $child['classRef'] === TOGoS_TS1009_Common_NodeTypes::HEADLINE ) {
						$parts[] = str_repeat( '*', (int)($child['level'] ?? 1) )
							.' '.self::inlineLine( $child );
					} else {
						$block = self::block( $child, 0 );
						if( $block === null ) continue;
						// A properties drawer that sat directly under the
						// headline in the source stays glued there (org's
						// own layout; the corpus has 487 of those); one
						// that had a blank line keeps the blank separator.
						$n = count( $parts );
						$head = $node['children'][0] ?? null;
						if( $n === 1 && $head !== null
							&& ( $head['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::HEADLINE
							&& self::isGluedDrawer( $child, $head ) ) {
							$parts[0] .= "\n".$block;
						} else {
							$parts[] = $block;
						}
					}
				}
				return $parts === [] ? null : implode( "\n\n", $parts );
			case TOGoS_TS1009_Common_NodeTypes::PARAGRAPH:
				$text = self::inlineLine( $node );
				return $text === '' ? null : $text;
			case TOGoS_TS1009_Common_NodeTypes::ITEM:
				$indent = str_repeat( '  ', $depth );
				$head = $indent.( $node['marker'] ?? '-' ).' ';
				if( isset( $node['checkbox'] ) ) $head .= '['.$node['checkbox'].'] ';
				$text = self::inlineLine( $node );
				$lines = [ $text === '' ? rtrim( $head ) : $head.$text ];
				foreach( $node['children'] as $child ) {
					if( $child['classRef'] === TOGoS_TS1009_Common_NodeTypes::ITEM ) {
						$lines[] = self::block( $child, $depth + 1 );
					}
				}
				return implode( "\n", $lines );
			case TOGoS_TS1009_Common_NodeTypes::HORIZONTAL_RULE:
				return $node['text']; // verbatim
			case TOGoS_TS1009_Common_NodeTypes::CODE_BLOCK:
				$text = self::codeText( $node );
				return '#+BEGIN_SRC'.( isset( $node['language'] ) ? ' '.$node['language'] : '' )
					."\n".$text."\n#+END_SRC";
			case TOGoS_TS1009_Common_NodeTypes::COMMENT:
				return '#'.$node['text'];
			case TOGoS_TS1009_Common_NodeTypes::ORG_DIRECTIVE:
				return '#+'.$node['keyword'].( isset( $node['value'] ) ? ': '.$node['value'] : '' );
			case TOGoS_TS1009_Common_NodeTypes::METADATA:
				return self::metadataLines( $node );
			case TOGoS_TS1009_Common_NodeTypes::ORG_LITERAL:
				$out = $node['open'];
				if( $node['text'] !== '' ) $out .= "\n".$node['text'];
				if( $node['close'] !== '' ) $out .= "\n".$node['close'];
				return $out;
			case TOGoS_TS1009_Common_NodeTypes::TABLE:
				$lines = [];
				foreach( $node['children'] as $row ) {
					if( ( $row['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TABLE_SEPARATOR ) {
						$lines[] = $row['text']; // verbatim: preserves column groups
					} else {
						$lines[] = '| '.implode( ' | ', array_map( function ( $c ) {
							return $c['text'];
						}, $row['children'] ?? [] ) ).' |';
					}
				}
				return implode( "\n", $lines );
			default: // Generic/unknown: inline only; v1 org has no generic
				// block syntax, so block children of unknown nodes are dropped
				// (the html emitter keeps them; revisit with NodeType:Generic).
				$text = self::inlineLine( $node );
				return $text === '' ? null : $text;
		}
	}

	/** Inline rendering whose trailing newline (from a block-final
	 *  LineBreak) is dropped — the inter-block joiner supplies the newline,
	 *  and an emitted blank line would close lists/items on reparse
	 *  (pickle round 5 H1). Interior breaks are untouched. */
	private static function inlineLine( array $node ) {
		return rtrim( self::inline( $node ), "\n" );
	}

	/** Inline rendering of the node's known-inline children; block children
	 *  (Item, CodeBlock, ...) are the caller's structural concern. */
	private static function inline( array $node ) {
		$out = '';
		foreach( $node['children'] ?? [] as $child ) {
			if( !TOGoS_TS1009_Common_NodeTypes::isInline( $child['classRef'] ?? '' ) ) continue;
			$out .= self::inlineChild( $child );
		}
		return $out;
	}

	/**
	 * One inline child. CodeSpan always re-emits as ~t~ (the =t= spelling
	 * canonicalizes; ~ parses back identically, so the fixpoint holds).
	 * Unknown inline types unwrap to their content rather than vanishing.
	 */
	private static function inlineChild( array $child ) {
		$classRef = $child['classRef'] ?? '';
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::TEXT ) return $child['text'] ?? '';
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::LINE_BREAK ) return "\\\n";
		$body = self::inline( $child );
		$url = $child['url'] ?? '';
		// org paths get the backslash escapes the parser decodes ('[',
		// ']', '\'); control characters are percent-encoded (a raw
		// newline cannot live inside one inline span); titles/descriptions
		// stay literal text with newlines folded to spaces
		$u = preg_replace( '/([\\\\\\[\\]])/', '\\\\$1', self::encodeControlChars( $url ) );
		$body = self::foldNewlines( $body );
		// Hand-built trees (JSON transport) may carry empty-description
		// links; they must re-emit stably even though org itself would
		// not parse '[[u][]]' as a link, so they escape the empty-body
		// drop that makes empty emphasis/code vanish.
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::LINK ) {
			return $body === $url && $body !== '' ? '[[' . $u . ']]' : '[[' . $u . '][' . $body . ']]';
		}
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::IMAGE ) {
			return $body === $url && $body !== '' ? '![[' . $u . ']]' : '![[' . $u . '][' . $body . ']]';
		}
		if( $body === '' ) return '';
		switch( $classRef ) {
			case TOGoS_TS1009_Common_NodeTypes::STRONG: return '*' . $body . '*';
			case TOGoS_TS1009_Common_NodeTypes::EMPHASIS: return '/' . $body . '/';
			case TOGoS_TS1009_Common_NodeTypes::UNDERLINE: return '_' . $body . '_';
			case TOGoS_TS1009_Common_NodeTypes::STRIKE_THROUGH: return '+' . $body . '+';
			case TOGoS_TS1009_Common_NodeTypes::CODE_SPAN: return '~' . $body . '~';
			default: return $body;
		}
	}

	private function __construct() {} // static-only

	/** Line-structure characters in urls are percent-encoded; tabs
	 *  survive (a tab is legal inside an org path; org keeps bytes). */
	private static function encodeControlChars( $url ) {
		return preg_replace_callback( '/[\x00\x0a\x0d]/', function ( $mm ) {
			return rawurlencode( $mm[0] );
		}, $url );
	}

	/** Newlines cannot appear inside an inline span; they fold to spaces. */
	private static function foldNewlines( $text ) {
		return strtr( $text, [ "\r\n" => ' ', "\r" => ' ', "\n" => ' ' ] );
	}
}
