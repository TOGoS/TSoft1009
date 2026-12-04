<?php

/**
 * Naive line-by-line content-type guessing for markup-ish text.
 *
 * Model: a chain of push-sink stages (each __constructs with a
 * downstream callable, each __invokes its payload) -- LineSplitter ->
 * region parser (masks fenced regions, emits content-line/hint/line
 * events) -> hint scanner (applies line rules, emits hint names) ->
 * counting closure. score() assembles the chain and returns ONLY the
 * count map -- pure evidence, no policy. decide() owns classification
 * (HINT_INFO) and every threshold.
 *
 * Some shapes are obvious and stop the scan (first non-blank
 * HTML/XML/JSON, or a column-zero TEF `=word` entry marker): they emit
 * a stop hint and mask the rest of the input. Fence-like openers
 * (```/~~~, #+begin_, :DRAWER:) mask their body until the closer --
 * embedded examples are content, never evidence -- and emit a fence
 * hint.
 *
 * guessType() is the full verb; score()/decide() are exposed so a
 * client (C15004) can apply its own tail policy to the same evidence.
 */
class TOGoS_TS1009_Parser_FormatHeuristics
{
	/** Hint classification for decide(): name => [targets[], isStrong]. */
	private const HINT_INFO = [
		'content-line'         => [ [ 'contentLines' ], false ],
		'org-directive'        => [ [ 'org' ], true ],
		'org-headline'         => [ [ 'org' ], true ],
		'org-todo'             => [ [ 'org' ], true ],
		'org-link'             => [ [ 'org' ], true ],
		'org-description-list' => [ [ 'org' ], true ],
		'org-diary-timestamp'  => [ [ 'org' ], true ],
		'org-planning'         => [ [ 'org' ], false ],
		'org-datestamp'        => [ [ 'org' ], false ],
		'org-table-separator'  => [ [ 'org' ], false ],
		'org-literal'          => [ [ 'org' ], true ],
		'org-drawer'           => [ [ 'org' ], true ],
		'md-atx-heading'       => [ [ 'md' ], true ],
		'md-link'              => [ [ 'md' ], true ],
		'md-refdef'            => [ [ 'md' ], true ],
		'md-fence'             => [ [ 'md' ], true ],
		'md-setext'            => [ [ 'md' ], false ],
		'md-table-separator'   => [ [ 'md' ], false ],
		'md-bold'              => [ [ 'md' ], false ],
		// Org line blocks (`>` lines) exist upstream, but this house
		// neither writes them nor renders them (no line-block support in
		// either parser), so bare '>' counts as md blockquote evidence
		// instead of dialect-generic (architect ruling).
		'md-quote'             => [ [ 'md' ], false ],
		'atx-h1'               => [ [ 'org', 'md' ], false ], // org comment or md heading
		'bullet'               => [ [ 'markdownishGeneric' ], false ],
		'ordered-item'         => [ [ 'markdownishGeneric' ], false ],
		'table-row'            => [ [ 'markdownishGeneric' ], false ],
		'inline-code'          => [ [ 'markdownishGeneric' ], false ],
		'preformat-line'       => [ [ 'preformattedLook' ], false ],
	];

	/** Obvious-shape hints decide outright, short-circuiting the sums. */
	private const STOPS = [
		'stop-html' => TOGoS_TS1009_Common_ContentTypes::HTML,
		'stop-xml' => TOGoS_TS1009_Common_ContentTypes::XML,
		'stop-json' => TOGoS_TS1009_Common_ContentTypes::JSON,
		'stop-tef' => TOGoS_TS1009_Common_ContentTypes::TEF,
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
	 * One pass over the lines: LineSplitter -> RegionParser ->
	 * HintScanner -> accumulating closure, each stage a push sink.
	 * @return array<string,int> hint counts
	 */
	public static function score( Nife_Blob $source ) {
		$hints = [];
		$scanner = new TOGoS_TS1009_Parser_FormatHeuristicsHintScanner(
			static function ( $name ) use ( &$hints ) {
				$hints[$name] = ( $hints[$name] ?? 0 ) + 1;
			}
		);
		$parser = new TOGoS_TS1009_Parser_FormatHeuristicsRegionParser( $scanner );
		$lineSplitter = new TOGoS_TS1009_Common_LineSplitter( 'guess', $parser );
		$source->writeTo( $lineSplitter );
		$lineSplitter( null );
		return $hints;
	}

	/**
	 * Policy over a hint-count map (score()'s output).
	 *
	 * The full intended ladder, including checks this library cannot
	 * yet answer (strict-format parsing, UTF-8 validation) -- when those
	 * land, they slot in BEFORE the tiers below, e.g.:
	 *
	 *     entire_document_is_valid_json ? "application/json" :
	 *     entire_document_is_valid_xml ? "application/xml" :
	 *     ...other full-parse checks we choose to implement... :
	 *     !is_utf8 ? "application/octet-stream" : // unrecognized_non_text
	 *     (the tier ladder below)
	 *
	 * (a valid JSON doc would arrive here already parsed, and the parse
	 * result could ride along in the hints object -- the count map is
	 * deliberately open-ended.) The syntactic stop tells below are a
	 * conservative approximation of the full checks: they only fire on
	 * shapes other formats are unlikely to start with.
	 *
	 * @param array<string,int> $hints
	 * @return string canonical MIME type
	 */
	public static function decide( array $hints ) {
		foreach( self::STOPS as $hint => $type ) {
			if( ( $hints[$hint] ?? 0 ) > 0 ) return $type;
		}
		$c = self::summarizeHints( $hints );
		if( $c['contentLines'] == 0 ) return TOGoS_TS1009_Common_ContentTypes::PLAIN; // empty input

		// Tier 1: ANY strong markdownish evidence outranks everything else,
		// including a preformatted look (a strong hint means dialect
		// structure worth reflowing; stronger counts win, and ties --
		// including strong multi-target hints -- resolve to the default).
		if( $c['markdownishStrong'] > 0 ) {
			if( $c['mdStrong'] > $c['orgStrong'] ) return TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
			if( $c['orgStrong'] > $c['mdStrong'] ) return TOGoS_TS1009_Common_ContentTypes::ORG;
			return TOGoS_TS1009_Common_ContentTypes::DEFAULT_MARKDOWNISH;
		}

		// Tier 2: only weak hints reached here; if the text LOOKS
		// preformatted, keeping its line breaks is the whole point: plain.
		if( $c['preformattedLook'] > 0 ) return TOGoS_TS1009_Common_ContentTypes::PLAIN;

		// Tier 3: weak dialectish counts; ties go to the default.
		// x-ambiguous-markup is no longer a verdict -- it survives only
		// as summarizeHints() evidence.
		if( $c['md'] > $c['org'] ) return TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
		if( $c['org'] > $c['md'] ) return TOGoS_TS1009_Common_ContentTypes::ORG;
		return TOGoS_TS1009_Common_ContentTypes::DEFAULT_MARKDOWNISH;
	}

	/**
	 * Group raw hint counts into the buckets decide() reasons over.
	 * Multi-target hints (atx-h1) sum into each dialect target AND the
	 * dialectAmbiguous bucket, so a lone one forces a tier-3 tie and
	 * lands on the default. guessType never returns x-ambiguous-markup;
	 * these buckets are evidence for consumers, not verdicts.
	 * @return array<string,int>
	 */
	public static function summarizeHints( array $hints ) {
		$out = [
			'org' => 0, 'md' => 0, 'markdownishGeneric' => 0, 'preformattedLook' => 0, 'contentLines' => 0,
			'markdownishStrong' => 0, 'orgStrong' => 0, 'mdStrong' => 0, 'dialectAmbiguous' => 0,
		];
		foreach( $hints as $name => $count ) {
			if( !isset( self::HINT_INFO[$name] ) ) continue;
			[ $targets, $strong ] = self::HINT_INFO[$name];
			if( $strong ) $out['markdownishStrong'] += $count; // any-dialect, gates tier 1
			if( count( $targets ) > 1 ) $out['dialectAmbiguous'] += $count;
			foreach( $targets as $target ) {
				$out[$target] += $count;
				if( $strong ) {
					if( $target === 'org' ) $out['orgStrong'] += $count;
					elseif( $target === 'md' ) $out['mdStrong'] += $count;
				}
			}
		}
		return $out;
	}

	private function __construct() {}
}

/**
 * Line sink from LineSplitter; tracks masking state and emits events:
 *   {type:'content-line'}                     every non-blank line
 *   {type:'hint', name:'...'}                 stops, fences, regions
 *   {type:'line', text:'...'}                 unmasked content for the scanner's rules
 *
 * Masking is one variable: $closer, a function of (line) returning
 * true when the region ends. A stop sets a never-closing closer to
 * swallow the remainder; openers set their own fence/drawer matchers.
 */
class TOGoS_TS1009_Parser_FormatHeuristicsRegionParser
{
	/** @var callable|null mask state; null = scanning openly */
	private $closer = null;
	private $seenContent = false;
	/** @var callable(event) */
	private $downstreamEventSink;

	public function __construct( callable $downstreamEventSink ) {
		$this->downstreamEventSink = $downstreamEventSink;
	}

	/** Push-sink entry: line tokens from the LineSplitter (null = EOF). */
	public function __invoke( $token ) {
		if( $token === null ) {
			call_user_func( $this->downstreamEventSink, null );
			return;
		}
		$line = $token['text'];
		if( trim( $line ) === '' ) return;

		$isFirst = !$this->seenContent;
		$this->seenContent = true;
		$this->emit( [ 'type' => 'content-line' ] );

		if( $this->closer !== null ) {
			if( call_user_func( $this->closer, $line ) ) $this->closer = null;
			return; // masked (or stopped) region body
		}
		if( $isFirst ) {
			$stopHint = self::firstLineStopHint( trim( $line ) );
			if( $stopHint !== null ) return $this->stop( $stopHint );
		}
		if( preg_match( '/^=[a-zA-Z]/', $line ) ) return $this->stop( 'stop-tef' );
		if( $this->openRegion( $line ) ) return;
		$this->emit( [ 'type' => 'line', 'text' => $line ] );
	}

	/** Emit the stop hint and mask everything until EOF. */
	private function stop( $hintName ) {
		$this->emit( [ 'type' => 'hint', 'name' => $hintName ] );
		$this->closer = static function ( $line ) { return false; };
	}

	/** Obvious-on-sight verdict for the first non-blank line, else null. */
	private static function firstLineStopHint( $trim ) {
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

	/** Fence-like openers: emit the fence hint and install a closer. */
	private function openRegion( $line ) {
		if( preg_match( '/^\s{0,3}(```|~~~)/', $line, $m ) ) {
			$c = $m[1][0];
			$this->beginRegion( 'md-fence', self::regexCloser( '/^\s{0,3}'.$c.'{3,}\s*$/' ) );
			return true;
		}
		if( preg_match( '/^\s*#\+begin_(\w+)\b/i', $line, $m ) ) {
			$this->beginRegion( 'org-literal', self::regexCloser(
				'/^\s*#\+end_'.preg_quote( $m[1], '/' ).'\b/i' ) );
			return true;
		}
		if( preg_match( '/^\s*:[A-Za-z][A-Za-z0-9_-]*:\s*$/', $line ) ) {
			$this->beginRegion( 'org-drawer', self::regexCloser( '/^\s*:END:\s*$/i' ) );
			return true;
		}
		return false;
	}

	private function beginRegion( $hintName, callable $closer ) {
		$this->emit( [ 'type' => 'hint', 'name' => $hintName ] );
		$this->closer = $closer;
	}

	private static function regexCloser( $re ) {
		return static function ( $line ) use ( $re ) { return preg_match( $re, $line ); };
	}

	private function emit( array $event ) {
		call_user_func( $this->downstreamEventSink, $event );
	}
}

/**
 * Sink stage: events in, hint names out (one emission per occurrence,
 * so repeated hits on a line emit the same name repeatedly and the
 * leaf's accumulator counts them). Line rules are uniform functions of
 * (state, line): simple ones built by pregRule(), and the one stateful
 * rule (preformat vs list-continuation) a closure setting
 * $state->inListRun.
 */
class TOGoS_TS1009_Parser_FormatHeuristicsHintScanner
{
	/** @var callable(string $hintName):void */
	private $downstream;
	/** @var bool in a bullet/list-continuation run (preformat immunity) */
	private $inListRun = false;
	/** @var callable[] memoized rule list */
	private static $rules = null;

	public function __construct( callable $downstreamHintSink ) {
		$this->downstream = $downstreamHintSink;
	}

	public function __invoke( $event ) {
		if( $event === null ) return; // end-of-input
		switch( $event['type'] ) {
		case 'content-line':
			$this->emitHint( 'content-line' );
			return;
		case 'hint':
			$this->emitHint( $event['name'] );
			return;
		case 'line':
			$this->scanLine( $event['text'] );
			return;
		}
	}

	private function emitHint( $name ) {
		($this->downstream)( $name );
	}

	private function scanLine( $line ) {
		if( self::$rules === null ) self::$rules = self::buildRules();
		foreach( self::$rules as $rule ) $rule( $this, $line );
	}

	/** Rule factory for the common case: pattern fires, hint emitted. */
	private static function pregRule( $hintName, $re ) {
		return static function ( $state, $line ) use ( $hintName, $re ) {
			if( preg_match( $re, $line ) ) $state->emitHint( $hintName );
		};
	}

	private static function buildRules() {
		return [
			// org-specific
			self::pregRule( 'org-directive', '/^\s*#\+\w/' ),
			self::pregRule( 'org-headline', '/^\s*\*{2,}\s/' ),
			self::pregRule( 'org-todo', '/^\s*\*+\s+(?:TODO|DONE|WAITING|CANCELLED|REPEAT)\b/' ),
			self::pregRule( 'org-link', '/\[\[.*?\]\]/' ),
			self::pregRule( 'org-description-list', '/^\s*(?:[-*+]\s+)?\S.*\s::(\s|$)/' ),
			self::pregRule( 'org-diary-timestamp', '/^\s*\[\d{4}-\d{2}-\d{2}[^\]]*\]/' ),
			self::pregRule( 'org-planning', '/^\s*(?:SCHEDULED|DEADLINE):/' ),
			self::pregRule( 'org-datestamp', '/<\d{4}-\d{2}-\d{2}/' ),
			self::pregRule( 'org-table-separator', '/^\s*\|[-+ |]*\+[-+ |]*\|?\s*$/' ),
			// markdown-specific
			self::pregRule( 'md-atx-heading', '/^\s{0,3}#{2,6}\s/' ),
			self::pregRule( 'md-link', '/\[[^\]\[]*\]\([^)]*\)/' ),
			self::pregRule( 'md-refdef', '/^[ ]{0,3}\[(?!\d{4}-)[^\]]+\]:\s/' ), // dates are diary lines
			self::pregRule( 'md-setext', '/^\s*=+\s*$/' ),
			self::pregRule( 'md-table-separator', '/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?\s*$/' ),
			self::pregRule( 'md-bold', '/(?<![*\s])\*\*[^\s*][^*]*\*\*(?!\*)/' ),
			self::pregRule( 'md-quote', '/^\s{0,3}>\s/' ), // bare > blockquotes lean md
			// could be either dialect
			self::pregRule( 'atx-h1', '/^\s{0,3}#\s/' ),
			self::pregRule( 'bullet', '/^\s*[-*+]\s/' ),
			self::pregRule( 'ordered-item', '/^\s*\d+[.)]\s/' ),
			self::pregRule( 'table-row', '/^\s*\|/' ),
			self::pregRule( 'inline-code', '/`[^`\n]+`/' ),
			// the one stateful rule: indented lines outside a list run,
			// and dense ruled-box characters, mean preformatting --
			// EXCEPT on pipe-started lines, which read as tables (either
			// dialect's markup), not ASCII art (ruling 12-04)
			static function ( $state, $line ) {
				$indented = preg_match( '/^([ \t]{2,}|\t)\S/', $line );
				$listish = preg_match( '/^\s*[-*+]\s/', $line )
					|| ( $state->inListRun && preg_match( '/^[ \t]+\S/', $line ) );
				if( $indented && !$listish ) $state->emitHint( 'preformat-line' );
				$state->inListRun = (bool)$listish;
				if( !preg_match( '/^\s*\|/', $line )
					&& preg_match( '/[+|\/\\\\_=~-]{6,}/', trim( $line ) ) ) $state->emitHint( 'preformat-line' );
			},
		];
	}
}
