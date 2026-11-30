<?php

/**
 * TEF tree -> canonical TEF text (inverse of Parser_TEF's value model;
 * Warning nodes render as nothing, per the annotation rule).
 *
 * TEF is a DATA language: this emitter targets spec-useful VALUES, not
 * byte-identical re-emission of arbitrary input (unlike the org/md
 * document-markup emitters). Malformed input normalizes on first emit
 * (demoted content gains its blank separator; compact headers gain the
 * space; space-indented continuations become tab-indented); output is
 * then byte-stable under further round-trips.
 *
 * Value canonicalization: header values always carry exactly one space
 * after the delimiter colon (empty values emit 'key:' with none);
 * continuation lines are prefixed with one TAB; entry openers emit
 * '=' + type + ' ' + id (whitespace runs collapse); structural lines are
 * LF-terminated (a source's final line lacking its LF gains one;
 * content lacking a final LF is preserved exactly); '==' line-start
 * escaping is re-applied.
 *
 * Well-formedness precondition for hand-built trees: header keys must
 * not contain ': ' or start with '#'/' '; content relies on the '=='
 * escape for line-initial '='; parser-produced trees satisfy this by
 * construction.
 */
class TOGoS_TS1009_Emitter_TEFEmitter
{
	/** @return Nife_Blob of TEF text for a Document (or Fragment of entries). */
	public static function format( array $document ) {
		TOGoS_TS1009_Common_Taint::requireUntainted( $document, 'TEFEmitter::format' );
		$out = '';
		$entries = $document['children'] ?? [];
		$n = count( $entries );
		foreach( $entries as $i => $entry ) {
			if( ( $entry['classRef'] ?? '' ) !== TOGoS_TS1009_Common_NodeTypes::TEF_ENTRY ) continue;
			$out .= self::entry( $entry, $i < $n - 1 );
		}
		return new Nife_StringBlob( $out );
	}

	/** Render one entry; $moreFollows adds the entry-boundary newline. */
	private static function entry( array $entry, $moreFollows ) {
		$out = '';
		if( ( $entry['scope'] ?? 'item' ) === 'item' ) {
			$out .= '='.$entry['type'];
			if( isset( $entry['id'] ) ) $out .= ' '.$entry['id'];
			$out .= "\n";
		}
		$content = null;
		foreach( $entry['children'] ?? [] as $child ) {
			$classRef = $child['classRef'] ?? '';
			if( $classRef === TOGoS_TS1009_Common_NodeTypes::TEF_CONTENT ) { $content = $child; continue; }
			if( $classRef === TOGoS_TS1009_Common_NodeTypes::WARNING ) continue;
			if( $classRef === TOGoS_TS1009_Common_NodeTypes::COMMENT ) {
				$out .= '#'.$child['text']."\n";
				continue;
			}
			if( $classRef === TOGoS_TS1009_Common_NodeTypes::TEF_DIRECTIVE ) {
				$out .= '#'.$child['name'];
				if( ( $child['value'] ?? '' ) !== '' ) $out .= ' '.$child['value'];
				$out .= "\n";
				continue;
			}
			if( $classRef === TOGoS_TS1009_Common_NodeTypes::TEF_HEADER ) {
				$parts = explode( "\n", $child['value'] );
				$key = $child['key'];
				if( substr( $key, 0, 1 ) === '=' ) $key = '='.$key; // escape
				$first = array_shift( $parts );
				// empty values emit 'key:' (no invented trailing space --
				// and inputs written 'key: ' normalize down to it, warned)
				$out .= $first === '' ? $key.":\n" : $key.': '.$first."\n";
				foreach( $parts as $p ) {
					// canonical continuation prefix: one tab (architect's call
					// -- input space-indenting normalizes; values are stored
					// spec-exact, so the tab re-strips to the same value)
					$out .= "\t".$p."\n";
				}
			}
		}
		if( $content !== null ) {
			// canonical blank-line separator before content; the boundary LF
			// before a following entry is emitted (never stored in the text)
			$out .= "\n".self::escapeContent( $content['text'] ?? '' );
			if( $moreFollows ) $out .= "\n";
		}
		return $out;
	}

	/** Re-apply the '==' line-start escape. */
	private static function escapeContent( $text ) {
		$lines = explode( "\n", $text );
		foreach( $lines as $i => $l ) {
			if( substr( $l, 0, 1 ) === '=' ) $lines[$i] = '='.$l;
		}
		return implode( "\n", $lines );
	}

	private function __construct() {} // static-only
}
