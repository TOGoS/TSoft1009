<?php

/**
 * Node tree -> canonical markdown (see MarkdownEmitterTest for the
 * emitted forms). This is the basic flavor: structures markdown has
 * natively map over, org-specific ones degrade per the policy seams
 * below (orgLiteralAsMd); alternative flavors are sibling classes.
 *
 * Canonicalization notes: one blank line between blocks; list markers
 * preserved with two-space nesting indent; block children of Items are
 * indented continuation lines (a CodeBlock in an Item must STAY a fence —
 * NodeTypes::isInline is the filter, never an "except Item" blacklist);
 * fence character/length are chosen so interior fence-looking lines can't
 * terminate early (~~~ when content holds ```) and interior text is emitted
 * verbatim (no trimming — "```\nx\n\n```" must reparse identically); links
 * keep empty labels ([](u)) since the parser accepts them.
 */
class TOGoS_TS1009_Emitter_MarkdownEmitter
{
	public static function format( array $root ) {
		TOGoS_TS1009_Common_Taint::requireUntainted( $root, 'MarkdownEmitter::format' );
		$blocks = [];
		foreach( $root['children'] ?? [] as $child ) {
			$block = self::block( $child, 0 );
			if( $block !== null ) $blocks[] = $block;
		}
		return new Nife_StringBlob( $blocks === [] ? '' : implode( "\n\n", $blocks )."\n" );
	}

	private static function block( array $node, $depth ) {
		// Warnings are tree annotations, not content (see Emitter_OrgEmitter).
		if( ( $node['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::WARNING ) return null;
		// Cross-format policy (the md seam; org glues verbatim because
		// adjacency IS org's affiliation syntax): markdown has no
		// affiliated/directive syntax, so those lines become their own
		// prose blocks ("NAME: t1"). Gluing them verbatim would reparse
		// as fold/merge and break emission stability.
		$body = self::blockBody( $node, $depth );
		$blocks = [];
		foreach( $node['affiliated'] ?? [] as $d ) $blocks[] = self::directiveProse( $d );
		if( $body !== null && $body !== '' ) $blocks[] = $body;
		foreach( $node['affiliatedAfter'] ?? [] as $d ) $blocks[] = self::directiveProse( $d );
		return $blocks === [] ? null : implode( "\n\n", $blocks );
	}

	/** '#+KEY: value' -> plain text "KEY: value" (no sigil; keyword
	 *  verbatim so TBLNAME-vs-NAME spelling survives as data). Values
	 *  are single-line prose: newlines fold to spaces. */
	private static function directiveProse( array $node ) {
		$value = self::foldNewlines( $node['value'] ?? '' );
		return ( $node['keyword'] ?? '' ).( $value !== '' ? ': '.$value : '' );
	}

	/** Metadata -> prose: drawer entries fold into one "Properties:
	 *  k: v; k: v" paragraph; preamble keywords each get their own
	 *  (blank-separated) line. */
	private static function metadataProse( array $node ) {
		$entries = [];
		foreach( $node['children'] ?? [] as $c ) {
			$cr = $c['classRef'] ?? '';
			if( $cr === TOGoS_TS1009_Common_NodeTypes::ORG_DIRECTIVE ) {
				$entries[] = self::directiveProse( $c );
			} elseif( $cr === TOGoS_TS1009_Common_NodeTypes::PROPERTY ) {
				$v = self::foldNewlines( $c['value'] ?? '' );
				$entries[] = $v === '' ? ( $c['key'] ?? '' ) : ( $c['key'] ?? '' ).': '.$v;
			}
		}
		if( $entries === [] ) return null;
		if( ( $node['flavor'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::FLAVOR_PROPERTIES_DRAWER ) {
			return 'Properties: '.implode( '; ', $entries );
		}
		return implode( "\n\n", $entries );
	}

	private static function blockBody( array $node, $depth ) {
		switch( $node['classRef'] ?? '' ) {
			case TOGoS_TS1009_Common_NodeTypes::SECTION:
				$parts = [];
				foreach( $node['children'] ?? [] as $child ) {
					if( ( $child['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::HEADLINE ) {
						$parts[] = self::headingLine( $child );
					} else {
						$block = self::block( $child, 0 );
						if( $block !== null ) $parts[] = $block;
					}
				}
				return $parts === [] ? null : implode( "\n\n", $parts );
			case TOGoS_TS1009_Common_NodeTypes::PARAGRAPH:
				$text = self::inlineLine( $node );
				return $text === '' ? null : $text;
			case TOGoS_TS1009_Common_NodeTypes::ITEM:
				$head = str_repeat( '  ', $depth ).( $node['marker'] ?? '-' ).' ';
				if( isset( $node['checkbox'] ) ) $head .= '['.$node['checkbox'].'] ';
				$text = self::inlineLine( $node );
				$lines = [ $text === '' ? rtrim( $head ) : $head.$text ];
				foreach( $node['children'] ?? [] as $child ) {
					if( TOGoS_TS1009_Common_NodeTypes::isInline( $child['classRef'] ?? '' ) ) continue;
					$block = ( $child['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::ITEM
						? self::block( $child, $depth + 1 )
						: self::block( $child, 0 );
					if( $block === null ) continue;
					$pad = str_repeat( '  ', $depth + 1 );
					foreach( explode( "\n", $block ) as $l ) $lines[] = $pad.$l;
				}
				return implode( "\n", $lines );
			case TOGoS_TS1009_Common_NodeTypes::HORIZONTAL_RULE:
				return $node['text']; // verbatim
			case TOGoS_TS1009_Common_NodeTypes::CODE_BLOCK:
				return self::fence( $node );
			case TOGoS_TS1009_Common_NodeTypes::TABLE:
				$lines = [];
				foreach( $node['children'] as $row ) {
					if( ( $row['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TABLE_SEPARATOR ) {
						$lines[] = $row['text'];
					} else {
						$lines[] = '| '.implode( ' | ', array_map( function ( $c ) {
							return $c['text'];
						}, $row['children'] ?? [] ) ).' |';
					}
				}
				return implode( "\n", $lines );
			// Org-only constructs (possible via cross-format conversion):
			// tables pass through unchanged (org syntax is the corpus habit in
			// md files); comments become HTML comments; #+ lines stay literal.
			// Indented padding when nested in items is fine: the org parser
			// accepts leading whitespace on #+ lines (pickle round 4).
			case TOGoS_TS1009_Common_NodeTypes::COMMENT:
				return '<!--'.trim( $node['text'] ).'-->';
			case TOGoS_TS1009_Common_NodeTypes::ORG_DIRECTIVE:
				return self::directiveProse( $node );
			case TOGoS_TS1009_Common_NodeTypes::METADATA:
				return self::metadataProse( $node );
			case TOGoS_TS1009_Common_NodeTypes::ORG_LITERAL:
				return self::orgLiteralAsMd( $node );
			default:
				$text = self::inlineLine( $node );
				return $text === '' ? null : $text;
		}
	}

	/** Trailing-soft-newline normalization for block assembly: a block-final
	 *  LineBreak must not introduce a blank line (which would close lists or
	 *  violate the single-final-newline canonical form). Pickle round 5 H1. */
	private static function inlineLine( array $node ) {
		return rtrim( self::inline( $node ), "\n" );
	}

	private static function headingLine( array $headline ) {
		$hashes = str_repeat( '#', max( 1, min( 6, (int)( $headline['level'] ?? 1 ) ) ) );
		$title = self::inlineLine( $headline );
		return $title === '' ? $hashes : $hashes.' '.$title; // no trailing space on empty headings
	}

	private static function fence( array $node ) {
		return self::fenceString( self::codeText( $node ), $node['language'] ?? null );
	}

	/**
	 * Cross-format policy seam: org literals WITH a markdown equivalent
	 * (src/quote/example -> fence; the block argument -> info string, so
	 * '#+begin_src python' keeps its language) get it; everything else
	 * (center, verse, unknown) degrades to visible verbatim text.
	 * Different-flavor markdown is a different class over these seams,
	 * never a flag on format().
	 */
	private static function orgLiteralAsMd( array $node ) {
		if( preg_match( '/^[ \t]*#\+begin_([A-Za-z0-9_]+)(?:[ \t]+(.*))?$/i', $node['open'] ?? '', $m )
			&& in_array( strtolower( $m[1] ), [ 'src', 'quote', 'example' ], true ) ) {
			$arg = isset( $m[2] ) ? trim( $m[2] ) : '';
			return self::fenceString( $node['text'] ?? '', $arg === '' ? null : $arg );
		}
		$out = $node['open'];
		if( ( $node['text'] ?? '' ) !== '' ) $out .= "\n".$node['text'];
		if( ( $node['close'] ?? '' ) !== '' ) $out .= "\n".$node['close'];
		return $out;
	}

	/** Fence construction shared by CodeBlocks and fenced org literals. */
	private static function fenceString( $text, $lang ) {
		$char = preg_match( '/^ {0,3}`{3,}/m', $text ) ? '~' : '`';
		$len = 3;
		if( preg_match_all( '/^ {0,3}('.preg_quote( $char, '/' ).'{3,})/m', $text, $mm ) ) {
			$len = max( array_map( 'strlen', $mm[1] ) ) + 1;
		}
		$open = str_repeat( $char, $len ).( $lang !== null ? ' '.$lang : '' );
		return $open."\n".$text."\n".str_repeat( $char, $len );
	}

	private static function codeText( array $node ) {
		$out = '';
		foreach( $node['children'] ?? [] as $child ) {
			if( ( $child['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TEXT ) $out .= $child['text'];
		}
		return $out;
	}

	/** Render only known-inline children; block children are the caller's job. */
	private static function inline( array $node ) {
		$out = '';
		foreach( $node['children'] ?? [] as $child ) {
			if( TOGoS_TS1009_Common_NodeTypes::isInline( $child['classRef'] ?? '' ) ) {
				$out .= self::inlineChild( $child );
			}
		}
		return $out;
	}

	private static function inlineChild( array $child ) {
		$classRef = $child['classRef'] ?? '';
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::TEXT ) return $child['text'] ?? '';
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::LINE_BREAK ) return "\\\n";
		$body = self::inline( $child );
		// control characters cannot sit inside one inline span: they are
		// percent-encoded in destinations and folded to spaces in labels
		$url = self::encodeControlChars( $child['url'] ?? '' );
		$body = self::foldNewlines( $body );
		// destination escaping for stable markdown: spaces/tabs or a
		// literal '>' force the angle-bracket form (CommonMark's only
		// legal way to carry spaces in a destination); otherwise parens,
		// angle brackets, quotes and backslashes get backslash escapes so
		// the balanced-paren scan can never mis-close
		if( preg_match( '/[ \t>]/', $url ) ) {
			$uo = '<'.preg_replace( '/([\\\\<>])/', '\\\\$1', $url ).'>';
		} else {
			$uo = preg_replace( '/([\\\\()<>"])/', '\\\\$1', $url );
		}
		$bo = preg_replace( '/([\\\\[\]])/', '\\\\$1', $body );
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::LINK ) return '['.$bo.']('.$uo.')';
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::IMAGE ) return '!['.$bo.']('.$uo.')';
		if( $body === '' ) return '';
		switch( $classRef ) {
			case TOGoS_TS1009_Common_NodeTypes::STRONG: return '**'.$body.'**';
			case TOGoS_TS1009_Common_NodeTypes::EMPHASIS: return '*'.$body.'*';
			case TOGoS_TS1009_Common_NodeTypes::UNDERLINE: return '*'.$body.'*'; // '_' would re-parse as emphasis anyway
			case TOGoS_TS1009_Common_NodeTypes::STRIKE_THROUGH: return '~~'.$body.'~~';
			case TOGoS_TS1009_Common_NodeTypes::CODE_SPAN: return '`'.$body.'`';
			default: return $body;
		}
	}

	private function __construct() {} // static-only

	/** Line-structure characters in urls are percent-encoded (the same
	 *  characters that would otherwise end the block holding the link).
	 *  Tabs stay raw: the angle-bracket destination form admits them. */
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
