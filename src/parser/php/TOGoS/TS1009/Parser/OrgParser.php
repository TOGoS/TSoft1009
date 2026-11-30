<?php

/**
 * Simplified org-mode parser: consumes {sourceLocation, text} line tokens
 * (as produced by TOGoS_TS1009_Common_LineSplitter) and emits events
 * (TOGoS_TS1009_Common_Events) building a Document tree. All shared
 * block-assembly bookkeeping lives in TOGoS_TS1009_Parser_BlockBuilder; this
 * class is just the line classification and the inline hook.
 *
 * v1 grammar:
 *  - "*..****** Title" at column zero opens a Section (nesting by level);
 *    the title is inline-parsed (OrgInline) into a Headline node.
 *  - "- x", "+ x", indented "* x" are Items, nested by indentation; the
 *    marker character is preserved for re-emission.
 *  - Other non-blank lines fold into the innermost open Item, or into a
 *    Paragraph (soft line breaks become single spaces — canonical for the
 *    round-trip fixpoint; a line-final '\' instead ends the fold segment
 *    and yields a LineBreak inline node, except on headline lines, where
 *    the '\' stays literal text).
 *  - Blank lines close paragraphs and items.
 *  - Lines whose first non-blank char ('|', space or tab) start pipe Tables (rows split on
 *    '|'; separator rows all -/+/ :/space kept verbatim; cells trimmed plain
 *    text). Shared machinery in BlockBuilder (markdown may hold the same).
 *  - "#+begin_X..#+end_X" -> OrgLiteral (verbatim open/interior/close,
 *    case-insensitive); "#+KEY[: value]" (leading whitespace ok) -> OrgDirective
 *    (keyword verbatim;
 *    NAME/TBLNAME/CAPTION/LABEL/ATTR_* affiliation and TBLFM pairing happen
 *    in Parser_OrgTransform::associate, not here;
 *    "#..." (not "#+", any indent) -> Comment;
 *    ":PROPERTIES:…:END:" (case-insensitive, blank-free) -> Metadata
 *    flavor 'propertiesDrawer' with Property children, prose fallback if
 *    unterminated or a line isn't ':key: value'.
 */
class TOGoS_TS1009_Parser_OrgParser extends TOGoS_TS1009_Parser_BlockBuilder
{
	private const HEADLINE_RE = '/^(\*{1,6})[ \t]+(.*)$/';
	private const ITEM_RE = '/^([ \t]*)([-+*]|\d{1,9}[.)])[ \t]+(.*)$/';
	// org's horizontal rule: five or more dashes alone on a line
	private const RULE_RE = '/^[ \t]*-{5,}[ \t]*$/';
	// Leading whitespace allowed on all of these, matching org-element's
	// own rules and the real corpus (indented #+ lines exist). '-' in the
	// keyword class is a superset of real org keywords; it keeps garbage
	// like '#+foo-bar:' round-trippable as a directive rather than prose.
	private const BLOCK_BEGIN_RE = '/^[ \t]*#\+begin_([A-Za-z0-9_]+)(?:[ \t]+(.*))?$/i';
	private const BLOCK_END_RE = '/^[ \t]*#\+end_([A-Za-z0-9_]+)[ \t]*$/i';
	private const DIRECTIVE_RE = '/^[ \t]*#\+([A-Za-z0-9_-]+)(?:[ \t]*:[ \t]*(.*))?$/';
	private const COMMENT_RE = '/^[ \t]*#(?!\+)/'; // '#' (not '#+'), any indent
	// property drawers: the header line opens, ':END:' closes; every line
	// between must be ':key: value' or the whole thing is just prose again.
	private const DRAWER_BEGIN_RE = '/^[ \t]*:PROPERTIES:[ \t]*$/i';
	private const DRAWER_END_RE = '/^[ \t]*:END:[ \t]*$/i';
	private const DRAWER_PROP_RE = '/^[ \t]*:([^:\s]+):(?:[ \t](.*))?$/';

	/** @var array|null open #+begin_X block: {name, open, lines, startLoc, lastLoc} */
	private $block = null;

	/** @var array|null accumulating :PROPERTIES: drawer lines: {lines: [[text,loc],...]} */
	private $drawer = null;

	protected function dispatchLine( $text, array $loc ) {
		if( $this->block !== null ) return $this->blockLine( $text, $loc );
		if( $this->drawer !== null ) return $this->drawerLine( $text, $loc );
		if( preg_match( self::BLOCK_END_RE, $text ) ) {
			// reachable only with no open block: the line still becomes a
			// directive (nothing dropped), but the oddity is annotated
			$this->warn( 'block-end directive without matching begin: '.$text, $loc );
		}
		if( self::isTableLine( $text ) ) {
			$this->tableLine( $text, $loc );
			return false;
		}
		if( $this->tryRule( $text, $loc, self::RULE_RE ) ) return false;
		if( preg_match( self::DRAWER_BEGIN_RE, $text ) ) {
			// NO flushLineAndItems here (pickle round 6 M2): validity is not
			// known yet, and a demoted run must fall back into the still-open
			// paragraph/item verbatim; the success path flushes before
			// emitting. (Items still lose valid drawers to parent level --
			// documented debt, pinned in DrawerTest.)
			$this->drawer = [ 'lines' => [ [ $text, $loc ] ] ];
			return false;
		}
		if( preg_match( self::BLOCK_BEGIN_RE, $text, $m ) ) {
			$this->flushLineAndItems();
			$this->block = [ 'name' => strtolower( $m[1] ), 'open' => $text,
				'lines' => [], 'startLoc' => $loc, 'lastLoc' => $loc ];
			return false;
		}
		if( preg_match( self::DIRECTIVE_RE, $text, $m ) ) {
			$this->flushLineAndItems();
			$directive = [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::ORG_DIRECTIVE,
				'keyword' => $m[1], 'sourceLocation' => $loc ];
			if( isset( $m[2] ) && $m[2] !== '' ) $directive['value'] = rtrim( $m[2] );
			$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, $directive );
			return false;
		}
		if( preg_match( self::COMMENT_RE, $text, $cm ) ) {
			$this->flushLineAndItems();
			$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, [
				'classRef' => TOGoS_TS1009_Common_NodeTypes::COMMENT,
				'text' => substr( $text, strlen( $cm[0] ) ), // after the '#', indent dropped
				'sourceLocation' => $loc,
			] );
			return false;
		}
		if( preg_match( self::HEADLINE_RE, $text, $m, PREG_OFFSET_CAPTURE ) ) {
			$this->finishLineContent();
			$this->closeItems();
			$this->openSection( strlen( $m[1][0] ),
				$this->part( $m[2][0], $loc, $m[2][1] ), $loc );
			return false;
		}
		if( $this->isBlank( $text ) ) {
			$this->flushLineAndItems();
			return true;
		}
		if( preg_match( self::ITEM_RE, $text, $m, PREG_OFFSET_CAPTURE ) ) {
			$this->finishParagraph();
			$this->openItem( strlen( $m[1][0] ), $m[2][0],
				$this->contentPart( $m[3][0], $loc, $m[3][1] ), $loc );
			return false;
		}
		$this->contentLine( $text, $loc );
		return false;
	}

	private function flushLineAndItems() {
		$this->finishLineContent();
		$this->closeItems();
	}

	/** Consume a line while inside a #+begin_X..#+end_X block. */
	private function blockLine( $text, array $loc ) {
		if( preg_match( self::BLOCK_END_RE, $text, $m )
			&& strtolower( $m[1] ) === $this->block['name'] ) {
			$this->emitLiteral( $text, $loc );
			return false;
		}
		$this->block['lines'][] = $text;
		$this->block['lastLoc'] = $loc;
		return false;
	}

	private function emitLiteral( $close, array $endLoc ) {
		$block = $this->block;
		$this->block = null;
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::ORG_LITERAL,
			'open' => $block['open'],
			'close' => $close,
			'text' => implode( "\n", $block['lines'] ),
			'sourceLocation' => $this->mergeLoc( $block['startLoc'], $endLoc ),
		] );
	}

	protected function finalizeOpenBlocks() {
		if( $this->block !== null ) {
			$open = $this->block['open'];
			$span = $this->mergeLoc( $this->block['startLoc'], $this->block['lastLoc'] );
			$this->emitLiteral( '', $this->block['lastLoc'] );
			$this->warn( 'unclosed block, no matching #+end at end of file: '.$open, $span );
		}
		if( $this->drawer !== null ) {
			$this->warn( 'property drawer ended without :END: (end of file)', $this->drawerSpan() );
			$this->replayDrawer( [] ); // EOF without ':END:' was only prose
		}
	}

	/** Emit a recoverable-input diagnostic node (see vocab NodeType:Warning). */
	private function warn( $message, array $loc ) {
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::WARNING,
			'message' => $message,
			'sourceLocation' => $loc,
		] );
	}

	/**
	 * Consume a line while accumulating a :PROPERTIES: drawer. Lines are
	 * collected unvalidated (cheap, keeps replay trivial); the :END: (or
	 * an aborting blank) decides whether it was a drawer at all.
	 */
	private function drawerLine( $text, array $loc ) {
		if( preg_match( self::DRAWER_END_RE, $text ) ) {
			$this->emitDrawer( $text, $loc );
			return false;
		}
		if( $this->isBlank( $text ) ) {
			$this->warn( 'property drawer ended without :END:', $this->drawerSpan() );
			$this->replayDrawer( [ [ $text, $loc ] ] ); // unterminated: prose
			return true; // the blank still counts as a blank line
		}
		$this->drawer['lines'][] = [ $text, $loc ];
		return false;
	}

	/** Span over the drawer lines collected so far (open line .. last). */
	private function drawerSpan() {
		$lines = $this->drawer['lines'];
		return $this->mergeLoc( $lines[0][1], $lines[count( $lines ) - 1][1] );
	}

	/** Close the open drawer as a Metadata node, or demote it to prose. */
	private function emitDrawer( $closeText, array $endLoc ) {
		$lines = $this->drawer['lines'];
		$entries = [];
		foreach( array_slice( $lines, 1 ) as $i => $pair ) { // skip the ':PROPERTIES:' header
			if( !preg_match( self::DRAWER_PROP_RE, $pair[0], $m ) ) {
				// a bogus entry poisons the run: replay collects from
				// $this->drawer itself; $extra is only the current line
				$this->warn( "property drawer line is not ':key: value': ".$pair[0], $pair[1] );
				$this->replayDrawer( [ [ $closeText, $endLoc ] ] );
				return;
			}
			$entries[] = [
				'classRef' => TOGoS_TS1009_Common_NodeTypes::PROPERTY,
				'key' => $m[1], 'value' => $m[2] ?? '',
				'sourceLocation' => $pair[1],
			];
		}
		$this->drawer = null;
		// Validity proven (M2): now it's safe to close the structures the
		// drawer interrupts — the node lands after them in document order.
		$this->flushLineAndItems();
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::METADATA,
			'flavor' => TOGoS_TS1009_Common_NodeTypes::FLAVOR_PROPERTIES_DRAWER,
			// delimiter spelling (case, indent) survives verbatim, exactly
			// like OrgDirective keywords: ':eND:' re-emits as ':eND:'.
			'open' => $lines[0][0], 'close' => $closeText,
			'children' => $entries,
			'sourceLocation' => $this->mergeLoc( $lines[0][1], $endLoc ),
		] );
	}

	/** Throw the collected drawer lines (plus any pending line) back as prose. */
	private function replayDrawer( array $extra ) {
		$lines = $this->drawer['lines'];
		$this->drawer = null;
		foreach( array_merge( $lines, $extra ) as $pair ) {
			if( $this->isBlank( $pair[0] ) ) { $this->finishParagraph(); continue; }
			// pickle round 6 M3: a demoted run must not swallow structure --
			// a headline line still opens its section (real org ends the
			// drawer at the first non-entry line and re-parses in context;
			// other block kinds remain prose, folding is the drift we admit)
			if( preg_match( self::HEADLINE_RE, $pair[0], $m, PREG_OFFSET_CAPTURE ) ) {
				$this->finishLineContent();
				$this->closeItems();
				$this->openSection( strlen( $m[1][0] ),
					$this->part( $m[2][0], $pair[1], $m[2][1] ), $pair[1] );
				continue;
			}
			$this->contentLine( $pair[0], $pair[1] );
		}
	}

	protected function parseInline( $folded, array $regions, $sourceRef ) {
		return TOGoS_TS1009_Parser_OrgInlineParser::parse( $folded, $regions, $sourceRef );
	}
}
