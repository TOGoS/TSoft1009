<?php

/**
 * Simplified markdown parser (MdTest header lists the v1 subset; block
 * assembly is inherited from BlockBuilder, inline from MdInline).
 *
 * Format-local state: fenced code. An opening fence (``` or ~~~, up to
 * 3 leading spaces, info string whose first word becomes Attr:language)
 * flushes pending text but NOT the enclosing item, accumulates interior
 * lines verbatim minus the opening fence's own indent, and closes on a
 * matching run of the same character or at EOF. Blank lines inside a
 * fence are code, not block breaks.
 *
 * Known v1 deviations from CommonMark: no indented code blocks (4-space
 * lines outside items stay content), no setext headings, no reference
 * links, no bracket balancing inside link labels, lists nest by any
 * deeper indentation rather than marker-width alignment.
 */
class TOGoS_TS1009_Parser_MarkdownParser extends TOGoS_TS1009_Parser_BlockBuilder
{
	private const HEADING_RE = '/^ {0,3}(#{1,6})(?:[ \t]+(.*?))?[ \t]*$/';
	private const ITEM_RE = '/^([ \t]*)([-+*]|\d{1,9}[.)])[ \t]+(.*)$/';
	// markdown's three spellings, spaces optional/allowed between marks
	private const RULE_RE = '/^[ \t]*([-*_])[ \t]*(?:\1[ \t]*){2,}$/';
	private const FENCE_RE = '/^( {0,3})(`{3,}|~{3,})[ \t]*(.*)$/';

	/** @var array|null open fence: {char, len, indent, lang, lines, startLoc} */
	private $fence = null;

	protected function dispatchLine( $text, array $loc ) {
		if( $this->fence !== null ) return $this->fenceLine( $text, $loc );

		// Org-style pipe tables appear inside the architect's markdown files.
		if( self::isTableLine( $text ) ) { // inherited protected static from BlockBuilder
			$this->tableLine( $text, $loc );
			return false;
		}

		if( preg_match( self::FENCE_RE, $text, $m ) ) {
			$char = $m[2][0];
			$info = trim( $m[3] );
			if( $info === '' || strpos( $info, $char ) === false ) {
				$this->startFence( $char, strlen( $m[2] ), strlen( $m[1] ), $info, $loc );
				return false;
			}
		}
		if( preg_match( self::HEADING_RE, $text, $m, PREG_OFFSET_CAPTURE ) ) {
			$this->finishLineContent();
			$this->closeItems();
			// PREG_OFFSET_CAPTURE truncates never-participated trailing
			// groups, so a bare "###" has no $m[2] at all (pickle M1).
			$title = isset( $m[2] ) && $m[2][1] !== -1
				? $this->part( $m[2][0], $loc, $m[2][1] )
				: $this->part( '', $loc, strlen( $m[1][0] ) );
			$title['text'] = $this->stripTrailingHashes( $title['text'] );
			$this->openSection( strlen( $m[1][0] ), $title, $loc );
			return false;
		}
		if( $this->isBlank( $text ) ) {
			$this->finishLineContent();
			$this->closeItems();
			return true;
		}
		if( $this->tryRule( $text, $loc, self::RULE_RE ) ) return false;
		if( preg_match( self::ITEM_RE, $text, $m, PREG_OFFSET_CAPTURE ) ) {
			// v1 deviation: 4+ leading spaces would be indented code (or a
			// paragraph continuation) in CommonMark; a bullet is ALWAYS an
			// Item here — keeping such lines out of paragraphs is what makes
			// the md fixpoint hold without any code-indent model. (The old
			// `$indent < 4 || items` guard read parent-PRIVATE state, warned
			// on every run, and was dead: pickle round-4 M3.)
			$indent = strlen( $m[1][0] );
			$this->finishParagraph();
			$this->openItem( $indent, $m[2][0],
				$this->contentPart( $m[3][0], $loc, $m[3][1] ), $loc );
			return false;
		}
		$this->contentLine( $text, $loc );
		return false;
	}

	private function stripTrailingHashes( $title ) {
		return trim( preg_replace( '/[ \t]+#+[ \t]*$/', '', $title ) );
	}

	// --- fenced code ---

	private function startFence( $char, $len, $indent, $info, array $loc ) {
		$this->finishLineContent(); // closes paragraph / pending item text, not the items
		$words = $info === '' ? [] : preg_split( '/\s+/', $info );
		$this->fence = [
			'char' => $char, 'len' => $len, 'indent' => $indent,
			'lang' => $words === [] ? null : $words[0],
			'lines' => [], 'startLoc' => $loc,
		];
	}

	/** Consume one line while a fence is open. */
	private function fenceLine( $text, array $loc ) {
		$fence = $this->fence;
		$closeRe = '/^ {0,3}' . preg_quote( $fence['char'], '/' ) . '{' . $fence['len'] . ',}[ \t]*$/';
		if( preg_match( $closeRe, $text ) ) {
			$this->emitCodeBlock( $loc );
			return false;
		}
		$cut = min( strspn( $text, ' ' ), $fence['indent'] );
		$this->fence['lines'][] = [
			'text' => substr( $text, $cut ),
			'absStart' => $loc['startByte'] + $cut,
			'loc' => $loc,
		];
		return false;
	}

	private function emitCodeBlock( array $endLoc ) {
		$fence = $this->fence;
		$this->fence = null;
		$sourceRef = $fence['startLoc']['source'];
		$node = [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::CODE_BLOCK ];
		if( $fence['lang'] !== null && $fence['lang'] !== '' ) $node['language'] = $fence['lang'];

		$text = implode( "\n", array_column( $fence['lines'], 'text' ) );
		$lines = $fence['lines'];
		if( $lines === [] ) {
			$s = $fence['startLoc'];
			$textLoc = TOGoS_TS1009_Common_SourceLocation::create( $sourceRef,
				$s['endByte'], $s['endLine'], $s['endCol'], $s['endByte'], $s['endLine'], $s['endCol'] );
		} else {
			$first = $lines[0];
			$last = $lines[count( $lines ) - 1];
			$endAbs = $last['absStart'] + strlen( $last['text'] );
			$textLoc = TOGoS_TS1009_Common_SourceLocation::create( $sourceRef,
				$first['absStart'], $first['loc']['startLine'], $first['absStart'] - $first['loc']['startByte'],
				$endAbs, $last['loc']['startLine'], $endAbs - $last['loc']['startByte'] );
		}
		$node['children'] = [ [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TEXT,
			'text' => $text,
			'sourceLocation' => $textLoc,
		] ];
		$node['sourceLocation'] = TOGoS_TS1009_Common_SourceLocation::create( $sourceRef,
			$fence['startLoc']['startByte'], $fence['startLoc']['startLine'], $fence['startLoc']['startCol'],
			$endLoc['endByte'], $endLoc['endLine'], $endLoc['endCol'] );
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, $node );
	}

	protected function finalizeOpenBlocks() {
		if( $this->fence === null ) return;
		$lines = $this->fence['lines'];
		$endLoc = $lines === [] ? $this->fence['startLoc'] : $lines[count( $lines ) - 1]['loc'];
		$this->emitCodeBlock( $endLoc );
	}

	protected function parseInline( $folded, array $regions, $sourceRef ) {
		return TOGoS_TS1009_Parser_MarkdownInlineParser::parse( $folded, $regions, $sourceRef );
	}
}
