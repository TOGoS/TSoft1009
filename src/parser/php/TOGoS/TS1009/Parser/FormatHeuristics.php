<?php

/**
 * Naive line-by-line content-type guessing for markup-ish text.
 *
 * Model: scan lines once, count observed hints/features, then decide().
 * The parser minds fenced/masked regions and emits semantic events; the
 * counter counts hints from those events. score() wires them and returns
 * only hint counts. decide() owns policy.
 *
 * Some shapes are obvious and stop the scan (first non-blank HTML/XML/JSON,
 * or a column-zero TEF `=word` entry marker). They are recorded as stop
 * hints and the parser skips to EOF. Fence-like openers (```/~~~, #+begin_,
 * :DRAWER:) mask their body until the closer -- embedded examples are
 * content, never evidence -- and emit a fence event.
 *
 * Hint counts are unweighted observations keyed by hint name. decide()
 * classifies hints as org/md/generic/preformat and strong/ambiguous, then
 * picks a winner. Generic markup (bullets, ordered items, table rows,
 * inline code, quotes, ambiguous ATX h1) proves "markup of some kind", not
 * which dialect.
 *
 * guessType() is the full verb; score()/decide() are exposed so a
 * client (C15004) can apply its own tail policy to the same evidence.
 */
class TOGoS_TS1009_Parser_FormatHeuristics
{
	// Hint classification for decide(): [targets, strength].
	private const HINT_INFO = [
		'stop-html'            => ['stop', 'strong'],
		'stop-xml'             => ['stop', 'strong'],
		'stop-json'            => ['stop', 'strong'],
		'stop-tef'             => ['stop', 'strong'],
		'content-line'         => ['content', 'weak'],
		'org-directive'        => ['org', 'strong'],
		'org-headline'         => ['org', 'strong'],
		'org-todo'             => ['org', 'strong'],
		'org-link'             => ['org', 'strong'],
		'org-description-list' => ['org', 'strong'],
		'org-diary-timestamp'  => ['org', 'strong'],
		'org-planning'         => ['org', 'weak'],
		'org-datestamp'        => ['org', 'weak'],
		'org-table-separator'  => ['org', 'weak'],
		'org-literal'          => ['org', 'strong'],
		'org-drawer'           => ['org', 'strong'],
		'md-atx-heading'       => ['md', 'strong'],
		'md-link'              => ['md', 'strong'],
		'md-refdef'            => ['md', 'strong'],
		'md-setext'            => ['md', 'weak'],
		'md-table-separator'   => ['md', 'weak'],
		'md-bold'              => ['md', 'weak'],
		'md-fence'             => ['md', 'strong'],
		'atx-h1'               => [['org', 'md'], 'weak'],
		'quote'                => ['generic', 'weak'],
		'bullet'               => ['generic', 'weak'],
		'ordered-item'         => ['generic', 'weak'],
		'table-row'            => ['generic', 'weak'],
		'inline-code'          => ['generic', 'weak'],
		'preformat-line'       => ['preformat', 'weak'],
	];

	/**
	 * @param Nife_Blob|string $source
	 * @param string|null $declared if non-blank, wins outright (normalized)
	 * @return string a canonical MIME type
	 */
	public static function guessType( $source, $declared = null ) {
		if( is_string( $source ) ) $source = new Nife_StringBlob( $source );
		if( $declared !== null && trim( $declared ) !== '' ) {
			return TOGoS_TS1009_Common_ContentTypes::normalize( $declared );
		}
		return self::decide( self::score( $source ) );
	}

	/**
	 * One pass over the lines.
	 * @return array<string,int> hint counts
	 */
	public static function score( Nife_Blob $source ) {
		$counter = new TOGoS_TS1009_Parser_FormatHeuristicsHintCounter();
		$parser = new TOGoS_TS1009_Parser_FormatHeuristicsRegionParser( [ $counter, 'consumeEvent' ] );
		$parser->scan( $source );
		return $counter->hints;
	}

	/**
	 * @param array<string,int> $hints
	 * @return string canonical MIME type
	 */
	public static function decide( array $hints ) {
		if( ($hints['stop-html'] ?? 0) > 0 ) return TOGoS_TS1009_Common_ContentTypes::HTML;
		if( ($hints['stop-xml'] ?? 0) > 0 ) return TOGoS_TS1009_Common_ContentTypes::XML;
		if( ($hints['stop-json'] ?? 0) > 0 ) return TOGoS_TS1009_Common_ContentTypes::JSON;
		if( ($hints['stop-tef'] ?? 0) > 0 ) return TOGoS_TS1009_Common_ContentTypes::TEF;

		$counts = self::summarizeHints( $hints );
		$org = $counts['org'];
		$md = $counts['md'];
		$generic = $counts['generic'];
		$preformat = $counts['preformat'];

		if( $org == 0 && $md == 0 ) {
			if( ($hints['content-line'] ?? 0) == 0 ) {
				return TOGoS_TS1009_Common_ContentTypes::PLAIN; // empty input
			}
			if( $generic > 0 ) {
				return $preformat >= 2
					? TOGoS_TS1009_Common_ContentTypes::PLAIN
					: TOGoS_TS1009_Common_ContentTypes::ORG;
			}
			return $preformat > 0
				? TOGoS_TS1009_Common_ContentTypes::PLAIN
				: TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
		}

		if( $preformat >= 3 && max( $org, $md ) <= 1 ) {
			return TOGoS_TS1009_Common_ContentTypes::PLAIN;
		}

		if( $org == $md ) {
			if( ($counts['orgStrong'] > 0 && $counts['mdStrong'] > 0) || $counts['ambiguous'] > 0 ) {
				return TOGoS_TS1009_Common_ContentTypes::AMBIGUOUS;
			}
			return TOGoS_TS1009_Common_ContentTypes::ORG;
		}

		return $org > $md
			? TOGoS_TS1009_Common_ContentTypes::ORG
			: TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
	}

	public static function summarizeHints( array $hints ) {
		$summary = [
			'org' => 0, 'md' => 0, 'generic' => 0, 'preformat' => 0, 'content' => 0, 'stop' => 0,
			'orgStrong' => 0, 'mdStrong' => 0, 'ambiguous' => 0,
		];
		foreach( $hints as $name => $count ) {
			if( !isset( self::HINT_INFO[$name] ) ) continue;
			[ $targets, $strength ] = self::HINT_INFO[$name];
			$targetList = (array)$targets;
			if( count( $targetList ) > 1 ) $summary['ambiguous'] += $count;
			foreach( $targetList as $target ) {
				if( !isset( $summary[$target] ) ) continue;
				$summary[$target] += $count;
				if( $strength === 'strong' ) {
					if( $target === 'org' ) $summary['orgStrong'] += $count;
					if( $target === 'md' ) $summary['mdStrong'] += $count;
				}
			}
		}
		return $summary;
	}

	private function __construct() {}
}

class TOGoS_TS1009_Parser_FormatHeuristicsRegionParser
{
	private $scanEnd = null; // null, 'eof', 'md-fence', 'org-literal', 'org-drawer'
	private $regionParam = null; // fence char or org block name
	private $contentLineCount = 0;
	private $downstreamEventSink;

	public function __construct( callable $downstreamEventSink ) {
		$this->downstreamEventSink = $downstreamEventSink;
	}

	public function scan( Nife_Blob $source ) {
		$splitter = new TOGoS_TS1009_Common_LineSplitter( 'guess', [ $this, 'consumeToken' ] );
		$source->writeTo( $splitter );
		$splitter( null );
		$this->emit( [ 'type' => 'eof' ] );
	}

	/** @internal LineSplitter callback */
	public function consumeToken( $token ) {
		if( $token === null ) return;
		$line = $token['text'];
		if( trim( $line ) === '' ) return;
		++$this->contentLineCount;
		$this->emit( [ 'type' => 'content-line' ] );

		if( $this->scanEnd !== null ) {
			if( $this->isRegionCloser( $line ) ) {
				$this->scanEnd = null;
				$this->regionParam = null;
			}
			return; // masked region or obvious-stop tail
		}

		$trim = trim( $line );
		if( $this->contentLineCount === 1 ) {
			$stopHint = $this->firstLineStopHint( $trim );
			if( $stopHint !== null ) {
				$this->emit( [ 'type' => 'hint', 'hint' => $stopHint ] );
				$this->scanEnd = 'eof';
				return;
			}
		}

		if( preg_match( '/^=[a-zA-Z]/', $line ) ) {
			$this->emit( [ 'type' => 'hint', 'hint' => 'stop-tef' ] );
			$this->scanEnd = 'eof';
			return;
		}

		if( $this->openRegion( $line ) ) return;
		$this->emit( [ 'type' => 'line', 'text' => $line, 'trim' => $trim ] );
	}

	private function firstLineStopHint( $trim ) {
		if( preg_match( '/^<!doctype\s+html\b/i', $trim )
			|| preg_match( '/^<!--|<\/?[a-zA-Z][a-zA-Z0-9-]*[\s>\/]/', $trim ) ) {
			return 'stop-html';
		}
		if( preg_match( '/^<\?xml\b/i', $trim ) ) return 'stop-xml';
		if( preg_match( '/^\{/', $trim ) || preg_match( '/^\[(?:\s*["{]|\s*$)/', $trim ) ) {
			return 'stop-json';
		}
		return null;
	}

	private function isRegionCloser( $line ) {
		switch( $this->scanEnd ) {
		case 'md-fence':
			$c = $this->regionParam;
			return preg_match( '/^\s{0,3}'.$c.'{3,}\s*$/', $line );
		case 'org-literal':
			return preg_match( '/^\s*#\+end_'.preg_quote( $this->regionParam, '/' ).'\b/i', $line );
		case 'org-drawer':
			return preg_match( '/^\s*:END:\s*$/i', $line );
		default:
			return false;
		}
	}

	private function openRegion( $line ) {
		if( preg_match( '/^\s{0,3}(```|~~~)/', $line, $m ) ) {
			$this->emit( [ 'type' => 'fence', 'hint' => 'md-fence' ] );
			$this->scanEnd = 'md-fence';
			$this->regionParam = $m[1][0];
			return true;
		}
		if( preg_match( '/^\s*#\+begin_(\w+)\b/i', $line, $m ) ) {
			$this->emit( [ 'type' => 'fence', 'hint' => 'org-literal' ] );
			$this->scanEnd = 'org-literal';
			$this->regionParam = $m[1];
			return true;
		}
		if( preg_match( '/^\s*:[A-Za-z][A-Za-z0-9_-]*:\s*$/', $line ) ) {
			$this->emit( [ 'type' => 'fence', 'hint' => 'org-drawer' ] );
			$this->scanEnd = 'org-drawer';
			return true;
		}
		return false;
	}

	private function emit( array $event ) {
		call_user_func( $this->downstreamEventSink, $event );
	}
}

class TOGoS_TS1009_Parser_FormatHeuristicsHintCounter
{
	public $hints = [];
	private $inListRun = false;

	public function consumeEvent( array $event ) {
		$type = $event['type'];
		if( $type === 'content-line' ) {
			$this->addHint( 'content-line' );
			return;
		}
		if( $type === 'hint' || $type === 'fence' ) {
			$this->addHint( $event['hint'] );
			return;
		}
		if( $type === 'line' ) {
			$this->applyLineRules( $event['text'], $event['trim'] );
			return;
		}
		// eof: nothing to count
	}

	private function applyLineRules( $line, $trim ) {
		foreach( $this->lineRuleMethods() as $method ) {
			$this->$method( $line, $trim );
		}
		$this->rulePreformatLine( $line, $trim );
	}

	private function lineRuleMethods() {
		return [
			'ruleOrgDirective', 'ruleOrgHeadline', 'ruleOrgTodo', 'ruleOrgLink',
			'ruleOrgDescriptionList', 'ruleOrgPlanning', 'ruleOrgDatestamp',
			'ruleOrgDiaryTimestamp', 'ruleOrgTableSeparator', 'ruleMdAtxHeading',
			'ruleMdLink', 'ruleMdRefdef', 'ruleMdSetext', 'ruleMdTableSeparator',
			'ruleMdBold', 'ruleAtxH1', 'ruleQuote', 'ruleBullet',
			'ruleOrderedItem', 'ruleTableRow', 'ruleInlineCode',
		];
	}

	private function ruleOrgDirective( $line, $trim ) { if( preg_match( '/^\s*#\+\w/', $line ) ) $this->addHint( 'org-directive' ); }
	private function ruleOrgHeadline( $line, $trim ) { if( preg_match( '/^\s*\*{2,}\s/', $line ) ) $this->addHint( 'org-headline' ); }
	private function ruleOrgTodo( $line, $trim ) { if( preg_match( '/^\s*\*+\s+(?:TODO|DONE|WAITING|CANCELLED|REPEAT)\b/', $line ) ) $this->addHint( 'org-todo' ); }
	private function ruleOrgLink( $line, $trim ) { if( preg_match( '/\[\[.*?\]\]/', $line ) ) $this->addHint( 'org-link' ); }
	private function ruleOrgDescriptionList( $line, $trim ) { if( preg_match( '/^\s*(?:[-*+]\s+)?\S.*\s::(\s|$)/', $line ) ) $this->addHint( 'org-description-list' ); }
	private function ruleOrgPlanning( $line, $trim ) { if( preg_match( '/^\s*(?:SCHEDULED|DEADLINE):/', $line ) ) $this->addHint( 'org-planning' ); }
	private function ruleOrgDatestamp( $line, $trim ) { if( preg_match( '/<\d{4}-\d{2}-\d{2}/', $line ) ) $this->addHint( 'org-datestamp' ); }
	private function ruleOrgDiaryTimestamp( $line, $trim ) { if( preg_match( '/^\s*\[\d{4}-\d{2}-\d{2}[^\]]*\]/', $line ) ) $this->addHint( 'org-diary-timestamp' ); }
	private function ruleOrgTableSeparator( $line, $trim ) { if( preg_match( '/^\s*\|[-+ |]*\+[-+ |]*\|?\s*$/', $line ) ) $this->addHint( 'org-table-separator' ); }
	private function ruleMdAtxHeading( $line, $trim ) { if( preg_match( '/^\s{0,3}#{2,6}\s/', $line ) ) $this->addHint( 'md-atx-heading' ); }
	private function ruleMdLink( $line, $trim ) { if( preg_match( '/\[[^\]\[]*\]\([^)]*\)/', $line ) ) $this->addHint( 'md-link' ); }
	private function ruleMdRefdef( $line, $trim ) { if( preg_match( '/^[ ]{0,3}\[(?!\d{4}-)[^\]]+\]:\s/', $line ) ) $this->addHint( 'md-refdef' ); }
	private function ruleMdSetext( $line, $trim ) { if( preg_match( '/^\s*=+\s*$/', $line ) ) $this->addHint( 'md-setext' ); }
	private function ruleMdTableSeparator( $line, $trim ) { if( preg_match( '/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?\s*$/', $line ) ) $this->addHint( 'md-table-separator' ); }
	private function ruleMdBold( $line, $trim ) { if( preg_match( '/(?<![*\s])\*\*[^\s*][^*]*\*\*(?!\*)/', $line ) ) $this->addHint( 'md-bold' ); }
	private function ruleAtxH1( $line, $trim ) { if( preg_match( '/^\s{0,3}#\s/', $line ) ) $this->addHint( 'atx-h1' ); }
	private function ruleQuote( $line, $trim ) { if( preg_match( '/^\s{0,3}>\s/', $line ) ) $this->addHint( 'quote' ); }
	private function ruleBullet( $line, $trim ) { if( preg_match( '/^\s*[-*+]\s/', $line ) ) $this->addHint( 'bullet' ); }
	private function ruleOrderedItem( $line, $trim ) { if( preg_match( '/^\s*\d+[.)]\s/', $line ) ) $this->addHint( 'ordered-item' ); }
	private function ruleTableRow( $line, $trim ) { if( preg_match( '/^\s*\|/', $line ) ) $this->addHint( 'table-row' ); }
	private function ruleInlineCode( $line, $trim ) { if( preg_match( '/`[^`\n]+`/', $line ) ) $this->addHint( 'inline-code' ); }

	private function rulePreformatLine( $line, $trim ) {
		$indented = preg_match( '/^([ \t]{2,}|\t)\S/', $line );
		$listish = preg_match( '/^\s*[-*+]\s/', $line )
			|| ( $this->inListRun && preg_match( '/^[ \t]+\S/', $line ) );
		if( $indented && !$listish ) {
			$this->addHint( 'preformat-line' );
		}
		$this->inListRun = (bool)$listish;
		if( preg_match( '/[+|\/\\\\_=~-]{6,}/', $trim ) ) {
			$this->addHint( 'preformat-line' );
		}
	}

	private function addHint( $name ) {
		$this->hints[$name] = ( $this->hints[$name] ?? 0 ) + 1;
	}
}