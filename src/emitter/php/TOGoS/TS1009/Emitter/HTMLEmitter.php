<?php

/**
 * Document tree -> HTML. Consumes the same node arrays the parsers emit
 * (no intermediate model -- straight from OUR format).
 *
 * Layout: one block per line, blocks joined by newlines; consecutive
 * sibling Items group into <ul> (v1 has no ordered lists; when they arrive
 * the marker/order decides ul vs ol); nested block content rides inside its
 * <li>; Headline levels clamp to h1..h6; unrecognized node types degrade to
 * <div data-classref="..."> carrying their inline text (and any block
 * children) so nothing silently disappears.
 *
 * Document roots get doctype/head/body chrome; Fragment roots do not --
 * fragment-vs-document is a model-level decision (see vocab).
 */
class TOGoS_TS1009_Emitter_HTMLEmitter
{
	/** @return Nife_Blob HTML for the given root node array. */
	public static function format( array $root ) {
		TOGoS_TS1009_Common_Taint::requireUntainted( $root, 'HTMLEmitter::format' );
		$classRef = $root['classRef'] ?? '';
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::DOCUMENT ) {
			$inner = self::children( $root['children'] ?? [] );
			return new Nife_StringBlob( "<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n</head>\n<body>\n"
				.$inner."\n</body>\n</html>" );
		}
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::FRAGMENT ) {
			return new Nife_StringBlob( self::children( $root['children'] ?? [] ) );
		}
		// Any other root is just a node: same degradation rules as blocks.
		return new Nife_StringBlob( (string)self::block( $root ) );
	}

	/** Render a child list, grouping consecutive Items into <ul>. */
	private static function children( array $nodes ) {
		$out = [];
		$pendingItems = [];
		foreach( $nodes as $node ) {
			if( ( $node['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::ITEM ) {
				$pendingItems[] = self::item( $node );
				continue;
			}
			self::appendGroup( $out, $pendingItems );
			$block = self::block( $node );
			if( $block !== '' ) $out[] = $block;
		}
		self::appendGroup( $out, $pendingItems );
		return implode( "\n", $out );
	}

	private static function appendGroup( array &$out, array &$items ) {
		if( $items === [] ) return;
		$out[] = "<ul>\n".implode( "\n", $items )."\n</ul>";
		$items = [];
	}

	private static function item( array $node ) {
		$inner = self::inline( $node );
		$nested = self::children( self::blockChildren( $node ) );
		if( $nested !== '' ) $inner .= "\n".$nested."\n";
		$attr = isset( $node['checkbox'] )
			? ' class="task" data-checkbox="' . self::escape( $node['checkbox'] ) . '"' : '';
		return '<li'.$attr.'>'.$inner.'</li>';
	}

	private static function codeText( array $node ) {
		$out = '';
		foreach( $node['children'] ?? [] as $child ) {
			if( ( $child['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TEXT ) $out .= $child['text'];
		}
		return $out;
	}

	/**
	 * Children that are block-level concerns: everything except the known
	 * inline types (which inline() already rendered). Filtering only Text
	 * would double-render Strong/Link/etc. as div shells.
	 */
	private static function blockChildren( array $node ) {
		return array_values( array_filter( $node['children'] ?? [], function ( $child ) {
			return !TOGoS_TS1009_Common_NodeTypes::isInline( $child['classRef'] ?? '' );
		} ) );
	}

	private static function block( array $node ) {
		if( ( $node['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::WARNING ) {
			return '<div class="c15005-warning" data-location="'
				. self::escape( TOGoS_TS1009_Common_SourceLocation::toString( $node['sourceLocation'] ?? [] ) )
				. '">' . self::escape( $node['message'] ?? 'warning' ) . '</div>';
		}
		// Cross-format policy: affiliated directives and metadata render
		// as visible p/dl elements (promotion to semantic markup is a
		// later nicety).
		$parts = [];
		foreach( $node['affiliated'] ?? [] as $d ) $parts[] = self::directiveProse( $d );
		$body = self::blockBody( $node );
		if( $body !== null && $body !== '' ) $parts[] = $body;
		foreach( $node['affiliatedAfter'] ?? [] as $d ) $parts[] = self::directiveProse( $d );
		return $parts === [] ? null : implode( "\n", $parts );
	}

	/** '#+KEY: value' -> visible <p> prose (keyword verbatim). */
	private static function directiveProse( array $node ) {
		$value = $node['value'] ?? '';
		return '<p class="org-directive">' . self::escape( $node['keyword'] )
			. ( $value !== '' ? ': ' . self::escape( $value ) : '' ) . '</p>';
	}

	private static function blockBody( array $node ) {
		$classRef = $node['classRef'] ?? '';
		switch( $classRef ) {
			case TOGoS_TS1009_Common_NodeTypes::TEXT:
				return self::escape( $node['text'] ?? '' ); // stray block-level Text
			case TOGoS_TS1009_Common_NodeTypes::SECTION:
				return "<section>\n".self::children( $node['children'] ?? [] )."\n</section>";
			case TOGoS_TS1009_Common_NodeTypes::HEADLINE:
				$level = max( 1, min( 6, (int)( $node['level'] ?? 1 ) ) );
				return "<h$level>".self::inline( $node )."</h$level>";
			case TOGoS_TS1009_Common_NodeTypes::PARAGRAPH:
				return '<p>'.self::inline( $node ).'</p>';
			case TOGoS_TS1009_Common_NodeTypes::CODE_BLOCK:
				$cls = isset( $node['language'] ) && $node['language'] !== ''
					? ' class="language-'.self::escape( $node['language'] ).'"' : '';
				return '<pre><code'.$cls.'>'.self::escape( self::codeText( $node ) ).'</code></pre>';
			case TOGoS_TS1009_Common_NodeTypes::TABLE:
				// Group rows by separators; emit one <tbody> per NON-EMPTY
				// group (a leading/duplicate/trailing separator must not
				// create an empty <tbody>, which HTML disallows).
				$groups = [ [] ];
				foreach( $node['children'] as $row ) {
					if( ( $row['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TABLE_SEPARATOR ) {
						$groups[] = [];
						continue;
					}
					$cells = '';
					foreach( $row['children'] ?? [] as $cell ) {
						$cells .= '<td>' . self::escape( $cell['text'] ?? '' ) . '</td>';
					}
					$groups[count( $groups ) - 1][] = "<tr>$cells</tr>";
				}
				$tbodies = [];
				foreach( $groups as $g ) if( $g !== [] ) $tbodies[] = "<tbody>\n" . implode( "\n", $g ) . "\n</tbody>";
				return "<table>\n" . implode( "\n", $tbodies ) . "\n</table>";
			case TOGoS_TS1009_Common_NodeTypes::COMMENT:
				return self::comment( trim( $node['text'] ?? '' ) );
			case TOGoS_TS1009_Common_NodeTypes::HORIZONTAL_RULE:
				return '<hr>';
			case TOGoS_TS1009_Common_NodeTypes::ORG_DIRECTIVE:
				return self::directiveProse( $node );
			case TOGoS_TS1009_Common_NodeTypes::METADATA:
				$items = '';
				foreach( $node['children'] ?? [] as $d ) {
					$cr = $d['classRef'] ?? '';
					if( $cr === TOGoS_TS1009_Common_NodeTypes::PROPERTY ) {
						$k = $d['key'] ?? ''; $v = $d['value'] ?? '';
					} elseif( $cr === TOGoS_TS1009_Common_NodeTypes::ORG_DIRECTIVE ) {
						$k = $d['keyword'] ?? ''; $v = $d['value'] ?? '';
					} else {
						continue;
					}
					$items .= '<dt>' . self::escape( $k ) . '</dt><dd>' . self::escape( $v ) . '</dd>';
				}
				if( $items === '' ) return null;
				$attrs = ' class="org-metadata"';
				if( isset( $node['flavor'] ) ) {
					$attrs .= ' data-flavor="' . self::escape( $node['flavor'] ) . '"';
				}
				return '<dl' . $attrs . '>' . $items . '</dl>';
			case TOGoS_TS1009_Common_NodeTypes::ORG_LITERAL:
				$open = $node['open'] ?? '';
				$close = $node['close'] ?? '';
				$out = '<div data-classref="' . self::escape( TOGoS_TS1009_Common_NodeTypes::ORG_LITERAL ) . '">';
				if( $open !== '' ) $out .= self::comment( $open ) . "\n";
				$out .= '<pre>' . self::escape( $node['text'] ?? '' ) . '</pre>';
				if( $close !== '' ) $out .= self::comment( $close );
				return $out . '</div>';
			default:
				$inner = self::inline( $node );
				$blocks = self::children( self::blockChildren( $node ) );
				if( $blocks !== '' ) $inner .= "\n".$blocks;
				return '<div data-classref="'.htmlspecialchars( $classRef, ENT_QUOTES ).'">'.$inner.'</div>';
		}
	}

	/** Escaped inline rendering of the node's known-inline children. */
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
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::TEXT ) {
			return self::escape( $child['text'] ?? '' );
		}
		if( $classRef === TOGoS_TS1009_Common_NodeTypes::LINE_BREAK ) return "<br>\n";
		$body = self::inline( $child );
		switch( $classRef ) {
			case TOGoS_TS1009_Common_NodeTypes::STRONG: return '<strong>' . $body . '</strong>';
			case TOGoS_TS1009_Common_NodeTypes::EMPHASIS: return '<em>' . $body . '</em>';
			case TOGoS_TS1009_Common_NodeTypes::UNDERLINE: return '<u>' . $body . '</u>';
			case TOGoS_TS1009_Common_NodeTypes::STRIKE_THROUGH: return '<del>' . $body . '</del>';
			case TOGoS_TS1009_Common_NodeTypes::CODE_SPAN: return '<code>' . $body . '</code>';
			case TOGoS_TS1009_Common_NodeTypes::LINK:
				return '<a' . self::refAttributes( $child, 'href' ) . '>' . $body . '</a>';
			case TOGoS_TS1009_Common_NodeTypes::IMAGE:
				return '<img' . self::refAttributes( $child, 'src' ) . ' alt="' . $body . '">';
			default: return $body; // unknown inline unwraps rather than vanishing
		}
	}

	/**
	 * Ref targets render verbatim (attribute-escaped only) — the emitter
	 * holds no url scheme policy; TOGoS_TS1009_Transform_RefRewriting
	 * edits the tree before it gets here. Control characters are
	 * percent-encoded (browsers ignore tab/LF/CR inside urls, so a raw
	 * one would let 'java\tscript' resolve; %09 cannot). A node with no
	 * url renders without the target attribute; a displaced
	 * Attr:naughty becomes data-naughty-href/data-naughty-src.
	 */
	private static function refAttributes( array $child, $kind ) {
		$out = '';
		if( isset( $child['url'] ) ) $out .= ' '.$kind.'="'.self::escape( self::encodeControlChars( $child['url'] ) ).'"';
		if( isset( $child['naughty'] ) ) $out .= ' data-naughty-'.$kind.'="'.self::escape( self::encodeControlChars( $child['naughty'] ) ).'"';
		return $out;
	}

	/** WHATWG url parsing strips tab/LF/CR at any position, so raw ones
	 *  would make an invisible difference between source and resolved
	 *  url; they (and NUL) are percent-encoded in destinations. */
	private static function encodeControlChars( $url ) {
		return preg_replace_callback( '/[\x00\x09\x0a\x0d]/', function ( $mm ) {
			return rawurlencode( $mm[0] );
		}, $url );
	}

	private static function escape( $text ) {
		return htmlspecialchars( (string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/** HTML comment whose body cannot terminate itself early (H1). */
	private static function comment( $body ) {
		return '<!-- ' . str_replace( '--', '- -', $body ) . ' -->';
	}

	private function __construct() {} // static-only
}
