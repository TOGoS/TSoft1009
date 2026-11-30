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
				return self::anchor( $child['url'] ?? '', $body );
			case TOGoS_TS1009_Common_NodeTypes::IMAGE:
				$src = self::linkDestination( $child['url'] ?? '' );
				return $src === null
					? '<img alt="' . $body . '" data-inert-src="' . self::escape( $child['url'] ?? '' ) . '">'
					: '<img src="' . self::escape( $src ) . '" alt="' . $body . '">';
			default: return $body; // unknown inline unwraps rather than vanishing
		}
	}

	/**
	 * Anchors whose scheme can execute scripts are rendered inert: the
	 * anchor keeps its label, loses the href, and records the blocked
	 * destination in data-inert-href.
	 */
	private static function anchor( $url, $body ) {
		$href = self::linkDestination( $url );
		return $href === null
			? '<a class="c15005-inert" data-inert-href="' . self::escape( $url ) . '">' . $body . '</a>'
			: '<a href="' . self::escape( $href ) . '">' . $body . '</a>';
	}

	/**
	 * Destination as emitted, or null when inert. Leading whitespace and
	 * controls are stripped (browsers ignore them there, so keeping them
	 * would only hide a scheme); a scheme (colon before any path char)
	 * matching the script-executing block-list yields null. Relative,
	 * fragment, and data-scheme-free urls pass through -- block-list
	 * rather than allow-list so notes-app schemes (id:, elisp:, file:,
	 * attachment:) survive.
	 */
	private static function linkDestination( $url ) {
		$url = ltrim( $url, " \t\r\n\x00\x0b\x0c" );
		if( preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $url, $mm ) ) {
			$blockedList = [ 'javascript', 'vbscript', 'livescript', 'mocha', 'data', 'blob', 'view-source' ];
			if( in_array( strtolower( $mm[1] ), $blockedList, true ) ) return null;
		}
		return $url;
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
