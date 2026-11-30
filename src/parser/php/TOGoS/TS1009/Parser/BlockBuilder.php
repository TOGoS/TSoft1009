<?php

/**
 * Shared block-assembly machinery for line-token parsers (org, markdown):
 * the Section stack, Item stack, Paragraph accumulation, Document lifecycle,
 * and byte-span bookkeeping are format-agnostic. Subclasses supply
 * dispatchLine() -- the per-line classification that decides which primitive
 * to call (and may emit their own node types directly, e.g. fenced code) --
 * plus parseInline() for the format's inline layer.
 *
 * Push-sink discipline per push-sinks.md: invokable stages, downstream
 * stored at construction, null end-of-input forwarded exactly once after
 * flushing all buffers.
 */
abstract class TOGoS_TS1009_Parser_BlockBuilder
{
	protected const BLANK_RE = '/^[ \t]*$/';

	/** @var callable(array|null $event):void */
	private $sink;

	/** @var bool whether the Document node has been opened */
	private $docStarted = false;

	/** @var array stack of open sections: {level, startLoc, endLoc} */
	private $sections = [];

	/** @var array pending paragraph lines as inline parts, [] if none */
	private $paraParts = [];

	/** @var array stack of open items: {indent, marker, parts, startLoc, endLoc} */
	private $items = [];

	/** @var array|null first and last non-blank line locations, for the Document span */
	private $firstContentLoc = null;
	private $lastContentLoc = null;

	/** @var array|null first and last line locations of any kind (blank-only docs) */
	private $firstLineLoc = null;
	private $lastLineLoc = null;

	/** @var array|null pending table: {rows: node[], startLoc, lastLoc} */
	private $table = null;

	public function __construct( callable $sink ) {
		$this->sink = $sink;
	}

	/**
	 * Parse a whole source document; returns the root Document node array.
	 * The canonical interface is Nife_Blob ($source plays the role of the
	 * source itself); a plain string is accepted as a convenience.
	 * $sourceRef is merely its name/URI, stamped into every produced
	 * sourceLocation.
	 */
	public static function parse( $source, $sourceRef ) {
		if( is_string( $source ) ) $source = new Nife_StringBlob( $source );
		$sink = new TOGoS_TS1009_Common_TreeSink();
		$parser = new static( $sink );
		$splitter = new TOGoS_TS1009_Common_LineSplitter( $sourceRef, $parser );
		$source->writeTo( $splitter );
		$splitter( null );
		return TOGoS_TS1009_Common_Taint::taint( $sink->getRoot() );
	}

	/** Feed one line token, or null for end-of-input. */
	public function __invoke( $lineToken ) {
		if( $lineToken === null ) {
			$this->finalizeOpenBlocks();
			$this->finishLineContent();
			$this->closeAll();
			$this->endDocument();
			($this->sink)( null );
			return;
		}
		$this->startDocumentIfNeeded();
		$text = $lineToken['text'];
		$loc = $lineToken['sourceLocation'];
		if( $this->table !== null && !self::isTableLine( $text ) ) $this->flushTable();
		if( $this->firstLineLoc === null ) $this->firstLineLoc = $loc;
		$this->lastLineLoc = $loc;
		$blank = $this->dispatchLine( $text, $loc );
		if( !$blank ) {
			if( $this->firstContentLoc === null ) $this->firstContentLoc = $loc;
			$this->lastContentLoc = $loc;
			$this->touchOpenStructures( $loc );
		}
	}

	/**
	 * Classify and apply one line; returns true if it was a blank line.
	 * Implementations may call the protected primitives below in any
	 * combination, and may emit nodes directly for constructs the shared
	 * primitives don't cover (fenced code, tables, ...).
	 */
	abstract protected function dispatchLine( $text, array $loc );

	/** EOF hook for subclasses with open constructs to flush (e.g. fences). */
	protected function finalizeOpenBlocks() {}

	/** Inline tokenizer for this format (e.g. OrgInline::parse). */
	abstract protected function parseInline( $folded, array $regions, $sourceRef );

	// --- primitives ---

	protected function startDocumentIfNeeded() {
		if( $this->docStarted ) return;
		$this->docStarted = true;
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN, [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::DOCUMENT ] );
	}

	protected function endDocument() {
		if( !$this->docStarted ) $this->startDocumentIfNeeded(); // empty input still yields a Document
		// Blank-only documents still span their lines; truly empty input (no
		// lines at all) is the sole documented sourceLocation exception.
		$start = $this->firstContentLoc ?? $this->firstLineLoc;
		$end = $this->lastContentLoc ?? $this->lastLineLoc;
		$this->emitClose( $start === null ? null : $this->mergeLoc( $start, $end ) );
	}

	protected function openSection( $level, array $titlePart, array $loc ) {
		while( $this->sections !== [] && $this->sections[count( $this->sections ) - 1]['level'] >= $level ) {
			$this->closeSection();
		}
		$this->sections[] = [ 'level' => $level, 'startLoc' => $loc, 'endLoc' => $loc ];
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN, [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::SECTION ] );
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::HEADLINE,
			'level' => $level,
			'children' => $titlePart['text'] === '' ? [] : $this->inlineNodes( [ $titlePart ] ),
			'sourceLocation' => $loc,
		] );
	}

	protected function closeSection() {
		$frame = array_pop( $this->sections );
		$this->emitClose( $this->mergeLoc( $frame['startLoc'], $frame['endLoc'] ) );
	}

	/**
	 * Emit a HorizontalRule node if $text matches $re (each format owns
	 * its rule grammar: org wants 5+ dashes; markdown any three-or-more
	 * run of dash, star, or underscore with optional spacing).
	 * Verbatim text keeps the exact spelling.
	 */
	protected function tryRule( $text, array $loc, $re ) {
		if( !preg_match( $re, $text ) ) return false;
		$this->finishLineContent();
		$this->closeItems();
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::HORIZONTAL_RULE,
			'text' => $text,
			'sourceLocation' => $loc,
		] );
		return true;
	}

	protected function openItem( $indent, $marker, array $contentPart, array $loc ) {
		// checkbox/task state: '[ ]' '[x]' '[X]' '[-]' leading the content
		// (970 corpus instances); becomes Attr:checked on the Item, the box
		// is removed from the text, and the text span advances past it
		$checkbox = null;
		if( preg_match( '/^\[([ xX-])\](?:[ \t]+|$)/', $contentPart['text'], $cm ) ) {
			$checkbox = $cm[1];
			$contentPart['text'] = substr( $contentPart['text'], strlen( $cm[0] ) );
			$contentPart['absStart'] += strlen( $cm[0] );
		}
		while( $this->items !== [] && $indent <= $this->items[count( $this->items ) - 1]['indent'] ) {
			$this->closeItem();
		}
		if( $this->items !== [] ) $this->finishItemText(); // parent's text ends where a child begins
		$this->items[] = [
			'indent' => $indent, 'marker' => $marker,
			'parts' => ( $contentPart['text'] === '' && empty( $contentPart['breakAfter'] ) )
				? [] : [ $contentPart ],
			'startLoc' => $loc, 'endLoc' => $loc,
		];
		$attrs = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::ITEM,
			'marker' => $marker,
			'sourceLocation' => $loc,
		];
		if( $checkbox !== null ) $attrs['checkbox'] = $checkbox;
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN, $attrs );
	}

	protected function closeItem() {
		$frame = array_pop( $this->items );
		$this->emitPendingText( $frame );
		$this->emitClose( $this->mergeLoc( $frame['startLoc'], $frame['endLoc'] ) );
	}

	protected function closeItems() {
		while( $this->items !== [] ) $this->closeItem();
	}

	protected function contentLine( $raw, array $loc ) {
		$part = $this->contentPart( $raw, $loc, 0 );
		if( $part['text'] === '' && empty( $part['breakAfter'] ) ) return;
		if( $this->items !== [] ) {
			$top = count( $this->items ) - 1;
			$this->items[$top]['parts'][] = $part;
		} else {
			$this->paraParts[] = $part;
		}
	}

	/**
	 * A text segment plus org's hard-line-break marker: raw text ending in
	 * '\' (after trailing-space trim) yields a part flagged breakAfter with
	 * the backslash's absolute byte, so inlineNodes() can emit a LineBreak.
	 */
	protected function contentPart( $raw, array $loc, $lineOffset ) {
		$p = $this->part( $raw, $loc, $lineOffset );
		$body = rtrim( $raw );
		if( substr( $body, -1 ) === '\\' ) {
			$p['text'] = rtrim( substr( $body, 0, -1 ) );
			$p['breakAfter'] = true;
			$p['breakByte'] = $loc['startByte'] + $lineOffset + strlen( $body ) - 1;
		}
		return $p;
	}

	protected function finishLineContent() {
		$this->finishParagraph();
		$this->finishItemText();
	}

	protected function finishItemText() {
		if( $this->items === [] ) return;
		$top = count( $this->items ) - 1;
		$this->emitPendingText( $this->items[$top] );
		$this->items[$top]['parts'] = [];
	}

	protected function emitPendingText( array $frame ) {
		if( $frame['parts'] === [] ) return;
		foreach( $this->inlineNodes( $frame['parts'] ) as $node ) {
			$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, $node );
		}
	}

	protected function finishParagraph() {
		if( $this->paraParts === [] ) return;
		$first = $this->paraParts[0];
		$last = $this->paraParts[count( $this->paraParts ) - 1];
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::PARAGRAPH,
			'children' => $this->inlineNodes( $this->paraParts ),
			'sourceLocation' => $this->mergeLoc( $this->partLoc( $first ), $this->partLoc( $last ) ),
		] );
		$this->paraParts = [];
	}

	protected function closeAll() {
		$this->flushTable();
		$this->finishLineContent();
		$this->closeItems();
		while( $this->sections !== [] ) $this->closeSection();
	}

	protected function isBlank( $text ) {
		return (bool) preg_match( self::BLANK_RE, $text );
	}

	// --- tables (org rule: first non-blank char '|' starts a table line;
	//     separator cells are only -/+/ :/space, with at least one dash) ---

	protected static function isTableLine( $text ) {
		// org rule: first NON-BLANK character is '|' (spaces or tabs)
		return preg_match( '/^[ \t]*\|/', $text ) === 1;
	}

	/** Whether a list item is currently open (subclass-safe accessor). */
	protected function insideItem() {
		return $this->items !== [];
	}

	/** Consume one table line (rows/separator), opening a Table if needed. */
	protected function tableLine( $text, array $loc ) {
		$this->finishParagraph();
		if( $this->items !== [] ) $this->closeItems(); // v1: tables live at block level, not in items
		if( $this->table === null ) $this->table = [ 'rows' => [], 'startLoc' => $loc ];
		$raw = trim( $text );
		$lead = strlen( $text ) - strlen( ltrim( $text, " \t" ) );
		$body = substr( $raw, 1 ); // strip the guaranteed leading pipe
		if( substr( $body, -1 ) === '|' ) $body = substr( $body, 0, -1 ); // closing pipe is optional
		// Split into cells with their offsets, then decide row-vs-separator
		// per-cell: separators allow only -, +, : and spaces per slot, with
		// at least one dash somewhere ("|---|---|" AND "|-----+-----|").
		$slots = [];
		$pos = 0;
		while( ( $pipe = strpos( $body, '|', $pos ) ) !== false ) {
			$slots[] = [ substr( $body, $pos, $pipe - $pos ), $lead + 1 + $pos ];
			$pos = $pipe + 1;
		}
		$slots[] = [ substr( $body, $pos ), $lead + 1 + $pos ];
		$isSeparator = strpos( $body, '-' ) !== false;
		foreach( $slots as $slot ) {
			if( preg_match( '/^[-+: ]*$/', $slot[0] ) !== 1 ) { $isSeparator = false; break; }
		}
		if( $isSeparator ) {
			$this->table['rows'][] = [
				'classRef' => TOGoS_TS1009_Common_NodeTypes::TABLE_SEPARATOR,
				'text' => $raw, 'sourceLocation' => $loc,
			];
		} else {
			$cells = [];
			foreach( $slots as $slot ) $cells[] = $this->cell( $slot[0], $loc, $slot[1] );
			$this->table['rows'][] = [
				'classRef' => TOGoS_TS1009_Common_NodeTypes::TABLE_ROW,
				'children' => $cells, 'sourceLocation' => $loc,
			];
		}
		$this->table['lastLoc'] = $loc;
	}

	private function cell( $rawCell, array $loc, $lineOffset ) {
		// lead-skip and text-trim must use the SAME char class (pickle M2's
		// tab lesson, applied inside cells too)
		$lead = strlen( $rawCell ) - strlen( ltrim( $rawCell, " \t" ) );
		$abs = $loc['startByte'] + $lineOffset + $lead;
		$text = trim( $rawCell, " \t" );
		return [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TABLE_CELL,
			'text' => $text,
			'sourceLocation' => TOGoS_TS1009_Common_SourceLocation::create(
				$loc['source'], $abs, $loc['startLine'], $abs - $loc['startByte'],
				$abs + strlen( $text ), $loc['startLine'], $abs + strlen( $text ) - $loc['startByte'] ),
		];
	}

	protected function flushTable() {
		if( $this->table === null ) return;
		$table = $this->table;
		$this->table = null;
		$this->emitNode( TOGoS_TS1009_Common_Events::OPEN_CLOSE, [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TABLE,
			'children' => $table['rows'],
			'sourceLocation' => $this->mergeLoc( $table['startLoc'], $table['lastLoc'] ),
		] );
	}

	/**
	 * One pending inline source segment: trimmed text plus the absolute byte
	 * where that text begins. $lineOffset locates $raw within its line
	 * (regex capture offset, or 0 to start at the line beginning).
	 */
	protected function part( $raw, array $loc, $lineOffset ) {
		// ltrim()'s default class matches trim()'s, so absStart skips exactly
		// what `text` lost to trimming (strspn of " \t" would undercount
		// exotic-but-legal trimmables like a lone leading CR).
		return [
			'text' => trim( $raw ),
			'absStart' => $loc['startByte'] + $lineOffset + ( strlen( $raw ) - strlen( ltrim( $raw ) ) ),
			'loc' => $loc,
		];
	}

	protected function partLoc( array $part ) {
		$loc = $part['loc'];
		// Pickle M1: an ancestor span must cover its LineBreak child's byte,
		// so the stripped backslash still counts as part of the part.
		$endAbs = $part['absStart'] + strlen( $part['text'] );
		if( !empty( $part['breakAfter'] ) ) $endAbs = max( $endAbs, $part['breakByte'] + 1 );
		return TOGoS_TS1009_Common_SourceLocation::create(
			$loc['source'], $part['absStart'], $loc['startLine'], $part['absStart'] - $loc['startByte'],
			$endAbs, $loc['startLine'], $endAbs - $loc['startByte'] );
	}

	/** Fold parts with single spaces and run the format's inline parser,
	 *  splitting at hard-break parts and emitting LineBreak nodes between. */
	protected function inlineNodes( array $parts ) {
		$nodes = [];
		$segment = [];
		foreach( $parts as $p ) {
			$segment[] = $p;
			if( empty( $p['breakAfter'] ) ) continue;
			$nodes = array_merge( $nodes, $this->parseSegment( $segment ) );
			$b = $p['breakByte'];
			$loc = $p['loc'];
			$nodes[] = [
				'classRef' => TOGoS_TS1009_Common_NodeTypes::LINE_BREAK,
				'sourceLocation' => TOGoS_TS1009_Common_SourceLocation::create(
					$loc['source'], $b, $loc['startLine'], $b - $loc['startByte'],
					$b + 1, $loc['startLine'], $b + 1 - $loc['startByte'] ),
			];
			$segment = [];
		}
		if( $segment !== [] ) $nodes = array_merge( $nodes, $this->parseSegment( $segment ) );
		return $nodes;
	}

	/** Fold+tokenize one segment; parts whose text is empty (pure-break
	 *  lines, pickle H2) carry no content — skipping them keeps fold spaces
	 *  out of adjacent Text and lets break-only segments vanish cleanly. */
	private function parseSegment( array $parts ) {
		$parts = array_values( array_filter( $parts, function ( $p ) { return $p['text'] !== ''; } ) );
		if( $parts === [] ) return [];
		$folded = '';
		$regions = [];
		foreach( $parts as $p ) {
			if( $regions !== [] ) $folded .= ' '; // the fold space, in no region
			$regions[] = [
				'foldStart' => strlen( $folded ),
				'foldLen' => strlen( $p['text'] ),
				'absStart' => $p['absStart'],
				'line' => $p['loc']['startLine'],
				'lineStartByte' => $p['loc']['startByte'],
			];
			$folded .= $p['text'];
		}
		return $this->parseInline( $folded, $regions, $parts[0]['loc']['source'] );
	}

	protected function emitNode( $kind, array $node ) {
		($this->sink)( [ 'event' => $kind, 'node' => $node ] );
	}

	protected function emitClose( $sourceLocation ) {
		($this->sink)( [ 'event' => TOGoS_TS1009_Common_Events::CLOSE, 'sourceLocation' => $sourceLocation ] );
	}

	private function touchOpenStructures( array $loc ) {
		foreach( $this->sections as $i => $frame ) {
			$this->sections[$i]['endLoc'] = $loc;
		}
		foreach( $this->items as $i => $frame ) {
			$this->items[$i]['endLoc'] = $loc;
		}
	}

	protected function mergeLoc( array $start, array $end ) {
		return TOGoS_TS1009_Common_SourceLocation::create(
			$start['source'], $start['startByte'], $start['startLine'], $start['startCol'],
			$end['endByte'], $end['endLine'], $end['endCol'] );
	}
}
