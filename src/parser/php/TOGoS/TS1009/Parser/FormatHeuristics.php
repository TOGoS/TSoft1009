<?php

/**
 * Naive line-by-line content-type guessing for markup-ish text.
 *
 * Model: scan lines once, count observed hints/features, then decide().
 * The scanner is dumb; decide() owns policy.
 *
 * Some shapes are obvious and stop the scan (first non-blank HTML/XML/JSON,
 * or a column-zero TEF `=word` entry marker). Fence-like openers
 * (```/~~~, #+begin_, :DRAWER:) mask their body until the closer -- embedded
 * examples are content, never evidence -- and count as a format-specific hint.
 *
 * Hint counts are unweighted observations keyed by hint name. decide()
 * classifies hints as org/md/generic and strong/weak, then picks a winner.
 * Generic markup (bullets, ordered items, table rows, inline code, quotes,
 * ambiguous ATX h1) proves "markup of some kind", not which dialect.
 *
 * guessType() is the full verb; score()/decide() are exposed so a
 * client (C15004) can apply its own tail policy to the same evidence.
 */
class TOGoS_TS1009_Parser_FormatHeuristics
{
	// Hint classification for decide(): [targets, strength].
	// targets: 'org', 'md', 'generic', or ['org','md'] for ambiguous.
	// strength: 'strong' or 'weak'.
	private const HINT_INFO = [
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
		'atx-h1'               => [['org', 'md'], 'weak'], // '# ' is ambiguous: org comment or md heading
		'quote'                => ['generic', 'weak'],
		'bullet'               => ['generic', 'weak'],
		'ordered-item'         => ['generic', 'weak'],
		'table-row'            => ['generic', 'weak'],
		'inline-code'          => ['generic', 'weak'],
		'preformat-line'       => ['preformat', 'weak'],
	];

	// Per-line scan rules: [regex, hint name]. Applied to unmasked content lines.
	private const LINE_RULES = [
		['/^\s*#\+\w/', 'org-directive'],
		['/^\s*\*{2,}\s/', 'org-headline'],
		['/^\s*\*+\s+(?:TODO|DONE|WAITING|CANCELLED|REPEAT)\b/', 'org-todo'],
		['/\[\[.*?\]\]/', 'org-link'],
		['/^\s*(?:[-*+]\s+)?\S.*\s::(\s|$)/', 'org-description-list'],
		['/^\s*(?:SCHEDULED|DEADLINE):/', 'org-planning'],
		['/<\d{4}-\d{2}-\d{2}/', 'org-datestamp'],
		['/^\s*\[\d{4}-\d{2}-\d{2}[^\]]*\]/', 'org-diary-timestamp'],
		['/^\s*\|[-+ |]*\+[-+ |]*\|?\s*$/', 'org-table-separator'],
		['/^\s{0,3}#{2,6}\s/', 'md-atx-heading'],
		['/\[[^\]\[]*\]\([^)]*\)/', 'md-link'],
		['/^[ ]{0,3}\[(?!\d{4}-)[^\]]+\]:\s/', 'md-refdef'],
		['/^\s*=+\s*$/', 'md-setext'],
		['/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?\s*$/', 'md-table-separator'],
		['/(?<![*\s])\*\*[^\s*][^*]*\*\*(?!\*)/', 'md-bold'],
		['/^\s{0,3}#\s/', 'atx-h1'],
		['/^\s{0,3}>\s/', 'quote'],
		['/^\s*[-*+]\s/', 'bullet'],
		['/^\s*\d+[.)]\s/', 'ordered-item'],
		['/^\s*\|/', 'table-row'],
		['/`[^`\n]+`/', 'inline-code'],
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
	 * @return array scan report: stop, hints, firstFence, lines, contentLines
	 */
	public static function score( Nife_Blob $source ) {
		$scanner = new self();
		$scanner->scan( $source );
		return $scanner->report();
	}

	/**
	 * @param array $report from score()
	 * @return string canonical MIME type
	 */
	public static function decide( array $report ) {
		if( $report['stop'] !== null ) return $report['stop'];

		$counts = self::summarizeHints( $report['hints'] ?? [] );
		$org = $counts['org'];
		$md = $counts['md'];
		$generic = $counts['generic'];
		$preformat = $counts['preformat'];

		if( $org == 0 && $md == 0 ) {
			if( ( $report['contentLines'] ?? 0 ) == 0 ) {
				return TOGoS_TS1009_Common_ContentTypes::PLAIN; // empty input
			}
			if( $generic > 0 ) {
				// list-ish/generic markup but undialect'd: house default,
				// unless ruled-box evidence says preformatted
				return $preformat >= 2
					? TOGoS_TS1009_Common_ContentTypes::PLAIN
					: TOGoS_TS1009_Common_ContentTypes::ORG;
			}
			// bare prose: any preformat hint means plain; otherwise markdown
			return $preformat > 0
				? TOGoS_TS1009_Common_ContentTypes::PLAIN
				: TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
		}

		if( $preformat >= 3 && max( $org, $md ) <= 1 ) {
			return TOGoS_TS1009_Common_ContentTypes::PLAIN;
		}

		if( $org == $md ) {
			// Genuine format-specific conflict, or ambiguous-only evidence like '# '.
			if( ($counts['orgStrong'] > 0 && $counts['mdStrong'] > 0) || $counts['ambiguous'] > 0 ) {
				return TOGoS_TS1009_Common_ContentTypes::AMBIGUOUS;
			}
			return TOGoS_TS1009_Common_ContentTypes::ORG;
		}

		return $org > $md
			? TOGoS_TS1009_Common_ContentTypes::ORG
			: TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
	}

	// ---- instance scan state ----

	private $stop = null;
	private $regionCloser = null; // regex, or true for skip-to-EOF
	private $inListRun = false;
	private $seenContent = false;
	private $lineNo = 0;
	private $lines = 0;
	private $contentLines = 0;
	private $firstFence = null;
	private $hints = [];

	private function __construct() {}

	private function report() {
		return [
			'stop' => $this->stop,
			'hints' => $this->hints,
			'firstFence' => $this->firstFence,
			'lines' => $this->lines,
			'contentLines' => $this->contentLines,
		];
	}

	private function scan( Nife_Blob $source ) {
		$splitter = new TOGoS_TS1009_Common_LineSplitter( 'guess', [ $this, 'consumeToken' ] );
		$source->writeTo( $splitter );
		$splitter( null );
	}

	/** @internal LineSplitter callback */
	public function consumeToken( $token ) {
		if( $token === null || $this->stop !== null ) return;
		$line = $token['text'];
		$this->lineNo = (int)$token['sourceLocation']['startLine'] + 1;
		$this->lines++;
		if( trim( $line ) === '' ) return;
		++$this->contentLines;

		if( $this->regionCloser !== null ) {
			if( $this->regionCloser !== true && preg_match( $this->regionCloser, $line ) ) {
				$this->regionCloser = null; // closer is content, not evidence
			}
			return; // masked body/skip region
		}

		if( !$this->seenContent ) {
			$this->seenContent = true;
			$stop = self::firstLineStop( trim( $line ) );
			if( $stop !== null ) {
				$this->stop = $stop;
				$this->regionCloser = true; // skip rest
				return;
			}
		}

		if( preg_match( '/^=[a-zA-Z]/', $line ) ) {
			$this->stop = TOGoS_TS1009_Common_ContentTypes::TEF;
			$this->regionCloser = true;
			return;
		}

		if( $this->openRegion( $line ) ) return;
		$this->applyLineRules( $line );
		$this->applyPreformatHeuristics( $line );
	}

	private static function firstLineStop( $trim ) {
		if( preg_match( '/^<!doctype\s+html\b/i', $trim )
			|| preg_match( '/^<!--|<\/?[a-zA-Z][a-zA-Z0-9-]*[\s>\/]/', $trim ) ) {
			return TOGoS_TS1009_Common_ContentTypes::HTML;
		}
		if( preg_match( '/^<\?xml\b/i', $trim ) ) return TOGoS_TS1009_Common_ContentTypes::XML;
		if( preg_match( '/^\{/', $trim ) || preg_match( '/^\[(?:\s*["{]|\s*$)/', $trim ) ) {
			return TOGoS_TS1009_Common_ContentTypes::JSON;
		}
		return null;
	}

	/** Fence-like openers: count hint, set regionCloser, return true if opened. */
	private function openRegion( $line ) {
		if( preg_match( '/^\s{0,3}(```|~~~)/', $line, $m ) ) {
			$this->addHint( 'md-fence' );
			if( $this->firstFence === null ) $this->firstFence = [ 'kind' => 'md-fence', 'line' => $this->lineNo ];
			$c = $m[1][0];
			$this->regionCloser = '/^\s{0,3}'.$c.'{3,}\s*$/';
			return true;
		}
		if( preg_match( '/^\s*#\+begin_(\w+)\b/i', $line, $m ) ) {
			$this->addHint( 'org-literal' );
			if( $this->firstFence === null ) $this->firstFence = [ 'kind' => 'org-literal', 'line' => $this->lineNo ];
			$this->regionCloser = '/^\s*#\+end_'.preg_quote( $m[1], '/' ).'\b/i';
			return true;
		}
		if( preg_match( '/^\s*:[A-Za-z][A-Za-z0-9_-]*:\s*$/', $line ) ) {
			$this->addHint( 'org-drawer' );
			if( $this->firstFence === null ) $this->firstFence = [ 'kind' => 'org-drawer', 'line' => $this->lineNo ];
			$this->regionCloser = '/^\s*:END:\s*$/i';
			return true;
		}
		return false;
	}

	private function applyLineRules( $line ) {
		foreach( self::LINE_RULES as [ $re, $hint ] ) {
			if( preg_match( $re, $line ) ) $this->addHint( $hint );
		}
	}

	private function applyPreformatHeuristics( $line ) {
		$trim = trim( $line );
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

	private static function summarizeHints( array $hints ) {
		$summary = [
			'org' => 0, 'md' => 0, 'generic' => 0, 'preformat' => 0,
			'orgStrong' => 0, 'mdStrong' => 0, 'ambiguous' => 0,
		];
		foreach( $hints as $name => $count ) {
			if( !isset( self::HINT_INFO[$name] ) ) continue;
			[ $targets, $strength ] = self::HINT_INFO[$name];
			$targetList = (array)$targets;
			if( count($targetList) > 1 ) $summary['ambiguous'] += $count;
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
}
