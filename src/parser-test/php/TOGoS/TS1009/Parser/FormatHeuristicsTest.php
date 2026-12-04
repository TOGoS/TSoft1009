<?php

/**
 * The naive line-scan guesser: stops, fence masking, hint sums, and the
 * plain fallback -- plus corpus files that must always guess right.
 */
class TOGoS_TS1009_Parser_FormatHeuristicsTest extends TOGoS_SimplerTest_TestCase
{

	public function testDeclaredTypeWinsNormalized() {
		$this->assertSame( 'text/org', TOGoS_TS1009_Parser_FormatHeuristics::guessType(
			"# Title\n\n- whatever\n", 'text/x-org' ) );
		$this->assertSame( 'text/org', TOGoS_TS1009_Parser_FormatHeuristics::guessType(
			"anything", 'Application/Org-Mode; charset=utf-8' ) );
		$this->assertSame( 'text/custom', TOGoS_TS1009_Parser_FormatHeuristics::guessType( 'x', 'text/custom' ),
			'unknown declared types pass through' );
		$this->assertSame( 'text/markdown', TOGoS_TS1009_Parser_FormatHeuristics::guessType(
			"# Title\n\n[link](url)\n", '' ), 'blank declared is not a declaration' );
	}

	public function testFirstLineStops() {
		$g = function ( $text ) {
			return TOGoS_TS1009_Parser_FormatHeuristics::guessType( $text );
		};
		$this->assertSame( 'text/html', $g( "<!DOCTYPE html>\n<div>x</div>\n" ) );
		$this->assertSame( 'text/html', $g( "<div>x</div>\nplain after\n" ) );
		$this->assertSame( 'application/xml', $g( "<?xml version=\"1.0\"?>\n<foo/>\n" ) );
		$this->assertSame( 'application/json', $g( "{\"a\": 1}\n" ) );
		$this->assertSame( 'application/json', $g( "[\n  {\"a\": 1}\n]\n" ) );
		$this->assertSame( 'text/x-tef', $g( "togetl:name: x\n\n=item id\nbody\n" ) );
	}

	public function testFenceMaskingKeepsEmbeddedExamplesQuiet() {
		$g = function ( $text ) {
			return TOGoS_TS1009_Parser_FormatHeuristics::guessType( $text );
		};
		// a markdown doc demonstrating org syntax inside a fence
		$md = "# Title\n\n```org\n#+TITLE: ignored\n* ignored headline\n[[ignored][ref]]\n```\n\n[end of demo](x)\n";
		$this->assertSame( 'text/markdown', $g( $md ), 'fence opened by markdown first' );
		// an org doc demonstrating markdown inside its literal block
		$org = "#+TITLE: real\n\n#+begin_src markdown\n# ignored\n[x](ignored)\n~~~\n#+end_src\n\n[[live][ref]]\n";
		$this->assertSame( 'text/org', $g( $org ), 'org literal masks the md demo' );
		// unclosed fence: body masked to EOF (naive cost, documented)
		$unclosed = "# T\n\n```\n#+TITLE: masked\n```\n";
		$this->assertSame( 'text/markdown', $g( $unclosed ) );
	}

	public function testScoringAndTies() {
		$g = function ( $text ) {
			return TOGoS_TS1009_Parser_FormatHeuristics::guessType( $text );
		};
		$this->assertSame( 'text/org', $g( "- a\n- b\n" ), 'shared bullets: weak tie -> house default' );
		$this->assertSame( 'text/org', $g( implode( "\n", array_fill( 0, 9, '- item' ) ) . "\n" ),
			'accumulated weak hints are still weak: no ambiguity' );
		$this->assertSame( 'text/org', $g( "[[a][b]] and [c](d)\n" ), 'both STRONG: strong tie -> default' );
		$this->assertSame( 'text/org', $g( "# comment or heading?\n" ),
			'# alone: double-weak tie -> default (spec 12-04: no ambiguous verdicts)' );
		$this->assertSame( 'text/org', $g( "* A\n** B\n*** C\n* TODO task\n[[x][y]]\n" ) );
		$this->assertSame( 'text/markdown', $g( "## H\n\n[x](y)\n[ref]: http://z\n" ) );
		$this->assertSame( 'text/org', $g( "just prose\na few lines\nnothing markup-ish\n" ),
			'featureless prose takes the default markdownish type (org, spec 12-04)' );
		$this->assertSame( 'text/plain', $g( "" ), 'empty input stays plain' );
		$this->assertSame( 'text/plain', $g( "  \n\t\n\n" ), 'whitespace-only stays plain' );
		$this->assertSame( 'text/plain', $g( "+---+---+\n| a | b |\n+---+---+\n" ), 'box drawing preformat' );
		$this->assertSame( 'text/org', $g( "[1, 2, 3]\n" ),
			'bare-number arrays: no json tell (needs brace/quote/empty line), take the default' );
		$this->assertSame( 'text/org', $g( "[2026-01-16T14]: Finding: These work alright.\nMore prose here.\n" ),
			'diary timestamp: org tell, not a markdown refdef or json array' );
		$this->assertSame( 'text/markdown', $g( "> quoted line\n> another\nplain tail\n" ),
			'quotes: md evidence -- Org line blocks exist upstream but are '
			. 'unused here and unrendered by our parsers' );
		$this->assertSame( 'text/plain', $g( "  indented line\n  two\n  three\n- item\n  four\n" ),
			'shared markup hints + dominant preformat evidence -> plain wins the tie' );
		$this->assertSame( 'text/org', $g( "- a\n  - b\n  - c\n  - d\n" ),
			'bullet-shaped indents are nested items, not preformat evidence' );
		$this->assertSame( 'text/org', $g( "1. wash\n2. dry\n3. store\n" ), 'ordered items: generic markupishness' );
		$this->assertSame( 'text/org', $g( "run `make` first\nthen `make test`\n" ), 'inline code: generic markupishness' );
		$this->assertSame( 'text/markdown', $g( "Grip strength data:\n\n| Part | N |\n|------|---|\n| p1 | 2 |\n" ),
			'alignment separator row tips the shared table evidence to markdown' );
		$this->assertSame( 'text/org', $g( "Finding:\n- main point\n  wrapped continuation text\n  more wrapped\n  and more\n" ),
			'indented continuations belong to the list, not to preformat' );
	}

	public function testSpecTableExpectations() {
		// Expectations derived from the architect's 12-04 decision
		// pseudocode:
		//   (md_strong > 0 || org_strong > 0) ? compare strong counts (tie ->
		//   default) : looks_preformatted ? plain : md>org ? md : org>md ? org :
		//   default (text/org)
		// Strong COUNTS are compared, not short-circuited (12-04 revision):
		// symmetric with the weak tier, so neither dialect wins a tie by
		// ordering accident. guessType never returns x-ambiguous-markup;
		// AMBIGUOUS survives only as summarizeHints evidence.
		// Strict-format checks (valid JSON/XML, UTF-8) are documented as
		// aspirational rows below: rows with a third element assert the
		// FUTURE answer is not yet given, so they pass today and fail
		// loudly (flip to assertSame) the day the check gets implemented.
		$g = function ( $text ) {
			return TOGoS_TS1009_Parser_FormatHeuristics::guessType( $text );
		};
		$cases = [
			// stops unchanged
			[ "<!DOCTYPE html>\n<div>x</div>\n", 'text/html' ],
			[ "{\"a\": 1}\n", 'application/json' ],
			[ "=item x\nname: y\n", 'text/x-tef' ],
			// clear single-dialect
			[ "## H\n\n[x](y)\n", 'text/markdown' ],
			[ "#+TITLE: T\n* TODO x\n[[a][b]]\n", 'text/org' ],
			// clear BEATS counts: one org-strong vs three weak quotes
			[ "#+TITLE: t\n> q\n> q\n> q\n", 'text/org' ],
			// BOTH clear: strong counts compared, tie -> default (org)
			[ "[[a][b]] and [c](d)\n", 'text/org' ],
			// no clear dialect: preformatted-LOOK beats weak tallies
			[ "> q\n  ind\n", 'text/plain' ], // FLAGGED: presence threshold (1 line)
			[ "  indented\nprose\nprose\n", 'text/plain' ],
			[ "+---+---+\n| a | b |\n+---+---+\n", 'text/plain' ],
			// diary stamps are ORG tells, not preformatting: dense diaries
			// classify org (this is the case the veto branch returns plain)
			[ "[2026-01-01]: a\n[2026-01-02]: b\n[2026-01-03]: c\n", 'text/org' ],
			// non-clear hint comparisons
			[ "> q\n> q\n", 'text/markdown' ],
			[ "- a\n- b\n", 'text/org' ], // generic ties 0-0 -> default
			[ "# Title\nprose\n", 'text/org' ], // atx-h1 double-weak -> tie -> default
			// the default itself, and empty
			[ "just prose\nlines\n", 'text/org' ],
			[ "", 'text/plain' ],
			// aspirational: full-parse checks the library cannot answer
			// yet (see the commented ladder on decide())
			[ "[1, 2, 3]\n", 'application/json', 'valid-JSON parse check not implemented; today the bracket tell only reads [{, [", [digit' ],
			[ "<greeting><hi/></greeting>\n", 'application/xml', 'valid-XML parse check not implemented; today the tag tell guesses html' ],
			[ "\xff\xfe binary \x00 junk\n", 'application/octet-stream', 'UTF-8 validation not implemented; today binary reaches the text ladder' ],
		];
		foreach( $cases as $i => $case ) {
			$got = $g( $case[0] );
			$label = "case $i: ".strtok( $case[0], "\n" );
			if( isset( $case[2] ) ) {
				$this->assertNotSame( $case[1], $got,
					$label.' (aspirational: '.$case[2].' -- implemented? flip to assertSame)' );
				continue;
			}
			$this->assertSame( $case[1], $got, $label );
		}
	}

	public function testScoreExposesEvidence() {
		$hints = TOGoS_TS1009_Parser_FormatHeuristics::score( new Nife_StringBlob(
			"# T\n\n```\norg inside\n```\n\n[x](y)\n" ) );
		$this->assertSame( 1, $hints['md-fence'] ?? 0 );
		$this->assertSame( 1, $hints['md-link'] ?? 0 );
		$this->assertSame( 1, $hints['atx-h1'] ?? 0 );

		$genericMarkup = TOGoS_TS1009_Parser_FormatHeuristics::score( new Nife_StringBlob( "- a\n- b\n" ) );
		$this->assertSame( 2, $genericMarkup['bullet'] ?? 0,
			'generic markup is counted as a hint, not a format score' );
		$this->assertTrue( !isset( $genericMarkup['org-link'] ) );
	}

	public function testCorpusFilesGuessThemselves() {
		$root = dirname( __DIR__, 6 );
		$cases = [
			[ '/README.md', 'text/markdown' ],
			[ '/fixtures/org/kitchen-sink.org', 'text/org' ],
			[ '/vocab/c15005.tef', 'text/x-tef' ],
		];
		foreach( $cases as [ $rel, $want ] ) {
			$this->assertSame( $want, TOGoS_TS1009_Parser_FormatHeuristics::guessType(
				new Nife_FileBlob( $root.$rel ) ), $rel );
		}
	}
}
