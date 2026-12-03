<?php

/**
 * Naive line-by-line content-type guessing for markup-ish text.
 *
 * The algorithm is deliberately simple (it generalizes poorly, per the
 * architect, and a fancier framework was not obviously better): walk the
 * lines; some shapes are OBVIOUS and stop the scan (a first non-blank
 * line starting with '<'/'<?xml'/'{'/'[', an '='-word entry line at
 * column zero => TEF); fence-like openers (```/~~~, #+begin_, :DRAWER:)
 * mask everything until their closer -- an embedded example in another
 * language is content, never evidence -- and add one STRONG hint for
 * their owning format; everything else adds weighted hints
 * (STRONG/WEAK/TRACE). Genre-generic markupishness -- bullets, ordered
 * items, table rows, inline code, quotes: valid in BOTH dialects --
 * tallies in a separate 'genericMarkup' bucket rather than inflating
 * both totals: Org and Markdown are both "markdownish" formats, so
 * this proves "markup of some kind", not which one (the tie it leaves
 * unresolved goes to the org house default).
 * decide() then picks the summed winner, reports text/x-ambiguous-markup
 * only when a STRONG rule fired on BOTH sides and the totals are a dead
 * tie (weak generic-markup hints, however accumulated, tie-break to the house
 * default text/org), and with nothing markup-specific seen: leading
 * whitespace outside list runs / box-drawing density make text/plain a
 * confident call, while featureless prose defaults to text/markdown --
 * the general format that renders it correctly anyway.
 *
 * guessType() is the full verb; score()/decide() are exposed so a
 * client (C15004) can apply its own tail policy to the same evidence.
 */
class TOGoS_TS1009_Parser_FormatHeuristics
{
	private const STRONG = 2.0;
	private const WEAK = 0.5;
	private const TRACE = 0.25;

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
	 * @return array {stop:?string, scores:{org:float, markdown:float},
	 *         genericMarkup:float (markup hints valid in every dialect),
	 *         tells:{rule:int}, strong:{mime:true},
	 *         firstFence: {kind,line}|null, preformatLines:int, lines:int}
	 */
	public static function score( Nife_Blob $source ) {
		$st = [
			'stop' => null,
			'scores' => [
				TOGoS_TS1009_Common_ContentTypes::ORG => 0.0,
				TOGoS_TS1009_Common_ContentTypes::MARKDOWN => 0.0,
			],
			'genericMarkup' => 0.0, // e.g. '- ' bullets: proves markup, not dialect
			'tells' => [],
			'strong' => [], // mimes with at least one fired STRONG rule
			'firstFence' => null,
			'preformatLines' => 0,
			'lines' => 0,
			'contentLines' => 0, // non-blank: distinguishes empty input from prose
		];
		$region = null; // [kind, closer regex]
		$seenContent = false;
		$inListRun = false; // previous content line was a bullet or its continuation

		$consume = function ( $token ) use ( &$st, &$region, &$seenContent, &$inListRun ) {
			if( $token === null || $st['stop'] !== null ) return;
			$line = $token['text'];
			$lineNo = (int)$token['sourceLocation']['startLine'] + 1;
			$st['lines']++;
			if( trim( $line ) === '' ) return;
			++$st['contentLines'];
			$trim = trim( $line );

			if( !$seenContent ) {
				$seenContent = true;
				$st['stop'] = self::firstLineStop( $trim, $lineNo );
				if( $st['stop'] !== null ) return;
			}
			if( $region !== null ) {
				if( preg_match( $region[1], $line ) ) $region = null; // closer: content, not evidence
				return; // masked body: content, not evidence
			}
			if( preg_match( '/^=[a-zA-Z]/', $line ) ) { // column-zero entry marker: TEF is obvious
				$st['stop'] = TOGoS_TS1009_Common_ContentTypes::TEF;
				return;
			}
			$region = self::openRegion( $line, $lineNo, $st );
			if( $region !== null ) return; // the opener already counted
			self::applyRules( $line, $st );
			// preformat evidence: leading whitespace, EXCEPT within a list
			// run (a bullet line, or an indented continuation of one --
			// nested items and wrapped list text are structure, not
			// preformatted prose) -- and dense ruled/box-drawing runs
			$indented = preg_match( '/^([ \t]{2,}|\t)\S/', $line );
			$listish = preg_match( '/^\s*[-*+]\s/', $line )
				|| ( $inListRun && preg_match( '/^[ \t]+\S/', $line ) );
			if( $indented && !$listish ) {
				++$st['preformatLines'];
			}
			$inListRun = (bool)$listish;
			if( preg_match( '/[+|\/\\\\_=~-]{6,}/', $trim ) ) {
				++$st['preformatLines'];
			}
		};

		$splitter = new TOGoS_TS1009_Common_LineSplitter( 'guess', $consume );
		$source->writeTo( $splitter );
		$splitter( null );
		return $st;
	}

	/**
	 * @param array $report from score()
	 * @return string canonical MIME type
	 */
	public static function decide( array $report ) {
		if( $report['stop'] !== null ) return $report['stop'];
		$org = $report['scores'][TOGoS_TS1009_Common_ContentTypes::ORG];
		$md = $report['scores'][TOGoS_TS1009_Common_ContentTypes::MARKDOWN];
		$genericMarkup = $report['genericMarkup'] ?? 0.0;
		if( $org == 0.0 && $md == 0.0 ) {
			if( ( $report['contentLines'] ?? 0 ) == 0 ) {
				return TOGoS_TS1009_Common_ContentTypes::PLAIN; // empty input
			}
			if( $genericMarkup > 0.0 ) { // list-ish but undialect'd: house default,
				// unless ruled-box evidence (2+ rule lines) says preformatted
				return $report['preformatLines'] >= 2
					? TOGoS_TS1009_Common_ContentTypes::PLAIN
					: TOGoS_TS1009_Common_ContentTypes::ORG;
			}
			// bare lines of text: any preformatting hint means text/plain;
			// with nothing to indicate preformatting, the general-format
			// default text/markdown wins (it renders plain prose correctly)
			return $report['preformatLines'] > 0
				? TOGoS_TS1009_Common_ContentTypes::PLAIN
				: TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
		}
		$markup = max( $org, $md );
		if( $report['preformatLines'] >= 3 && $markup <= self::WEAK ) {
			return TOGoS_TS1009_Common_ContentTypes::PLAIN;
		}
		if( abs( $org - $md ) < self::TRACE ) { // effectively tied
			// shared evidence no longer reaches this branch (it is tallied
			// separately); a tie here means format-specific hints genuinely
			// conflict -- ambiguous when STRONG rules fired on both sides,
			// house-default org otherwise
			$strong = $report['strong'] ?? [];
			if( !empty( $strong[TOGoS_TS1009_Common_ContentTypes::ORG] )
				&& !empty( $strong[TOGoS_TS1009_Common_ContentTypes::MARKDOWN] ) ) {
				return TOGoS_TS1009_Common_ContentTypes::AMBIGUOUS;
			}
			return TOGoS_TS1009_Common_ContentTypes::ORG;
		}
		return $org > $md
			? TOGoS_TS1009_Common_ContentTypes::ORG
			: TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
	}

	/** Obvious-on-sight verdict for the first non-blank line, else null. */
	private static function firstLineStop( $trim, $lineNo ) {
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

	/**
	 * Fence-like openers: count ONE strong hint for the owning format and
	 * return [kind, closer-pattern] to mask the body; null if not one.
	 */
	private static function openRegion( $line, $lineNo, array &$st ) {
		if( preg_match( '/^\s{0,3}(```|~~~)/', $line, $m ) ) {
			self::hint( $st, TOGoS_TS1009_Common_ContentTypes::MARKDOWN, 'md-fence', self::STRONG );
			if( $st['firstFence'] === null ) $st['firstFence'] = [ 'kind' => 'md-fence', 'line' => $lineNo ];
			$c = $m[1][0]; // same char, 3+ at line start closes
			return [ 'md-fence', '/^\s{0,3}'.$c.'{3,}\s*$/' ];
		}
		if( preg_match( '/^\s*#\+begin_(\w+)\b/i', $line, $m ) ) {
			self::hint( $st, TOGoS_TS1009_Common_ContentTypes::ORG, 'org-literal', self::STRONG );
			if( $st['firstFence'] === null ) $st['firstFence'] = [ 'kind' => 'org-literal', 'line' => $lineNo ];
			return [ 'org-literal', '/^\s*#\+end_'.preg_quote( $m[1], '/' ).'\b/i' ];
		}
		if( preg_match( '/^\s*:[A-Za-z][A-Za-z0-9_-]*:\s*$/', $line ) ) {
			self::hint( $st, TOGoS_TS1009_Common_ContentTypes::ORG, 'org-drawer', self::STRONG );
			if( $st['firstFence'] === null ) $st['firstFence'] = [ 'kind' => 'org-drawer', 'line' => $lineNo ];
			return [ 'org-drawer', '/^\s*:END:\s*$/i' ];
		}
		return null;
	}

	/** Per-line hint rules ([regex, type (or 'both' => genericMarkup bucket), weight]). */
	private static function applyRules( $line, array &$st ) {
		$org = TOGoS_TS1009_Common_ContentTypes::ORG;
		$md = TOGoS_TS1009_Common_ContentTypes::MARKDOWN;
		$rules = [
			// org-specific
			[ '/^\s*#\+\w/', $org, self::STRONG ],
			[ '/^\s*\*{2,}\s/', $org, self::STRONG ],      // multi-star headline: never a md bullet
			[ '/^\s*\*+\s+(?:TODO|DONE|WAITING|CANCELLED|REPEAT)\b/', $org, self::STRONG ],
			[ '/\[\[.*?\]\]/', $org, self::STRONG ],        // [[target][desc]]
			[ '/^\s*(?:[-*+]\s+)?\S.*\s::(\s|$)/', $org, self::STRONG ], // description lists
			[ '/^\s*(?:SCHEDULED|DEADLINE):/', $org, self::WEAK ],
			[ '/<\d{4}-\d{2}-\d{2}/', $org, self::WEAK ],
			[ '/^\s*\[\d{4}-\d{2}-\d{2}[^\]]*\]/', $org, self::STRONG ], // diary timestamps
			[ '/^\s*\|[-+ |]*\+[-+ |]*\|?\s*$/', $org, self::WEAK ], // |---+---| separator
			// markdown-specific
			[ '/^\s{0,3}#{2,6}\s/', $md, self::STRONG ],
			[ '/\[[^\]\[]*\]\([^)]*\)/', $md, self::STRONG ],
			[ '/^[ ]{0,3}\[(?!\d{4}-)[^\]]+\]:\s/', $md, self::STRONG ], // refdef (dates are diary lines)
			[ '/^\s*=+\s*$/', $md, self::WEAK ],
			[ '/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?\s*$/', $md, self::WEAK ],
			[ '/(?<![*\s])\*\*[^\s*][^*]*\*\*(?!\*)/', $md, self::WEAK ],
			[ '/^\s{0,3}>\s/', 'both', self::WEAK ],               // quotes
			// genre-generic markupishness: true of both dialects, of
			// neither specifically (the architect's 'markdownish' sense)
			[ '/^\s*[-*+]\s/', 'both', self::WEAK ],               // bullets
			[ '/^\s*\d+[.)]\s/', 'both', self::WEAK ],             // ordered items
			[ '/^\s*\|/', 'both', self::WEAK ],                    // table rows
			[ '/`[^`\n]+`/', 'both', self::WEAK ],                 // inline code
			[ '/^\s{0,3}#\s/', $md, self::WEAK ],           // ATX h1 vs org comment
			[ '/^\s{0,3}#\s/', $org, self::TRACE ],
		];
		foreach( $rules as [ $re, $type, $w ] ) {
			if( !preg_match( $re, $line ) ) continue;
			if( $type === 'both' ) {
				$st['genericMarkup'] += $w;
				$tellName = self::ruleName( $re );
				$st['tells'][$tellName] = ( $st['tells'][$tellName] ?? 0 ) + 1;
			} else {
				self::hint( $st, $type, self::ruleName( $re ), $w );
			}
		}
	}

	private static function ruleName( $re ) {
		return 'rule:'.substr( $re, 1, 24 );
	}

	private static function hint( array &$st, $mime, $name, $weight ) {
		$st['scores'][$mime] += $weight;
		$st['tells'][$name] = ( $st['tells'][$name] ?? 0 ) + 1;
		if( $weight >= self::STRONG ) $st['strong'][$mime] = true;
	}

	private function __construct() {} // static-only
}
