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
		$this->assertSame( 'text/x-ambiguous-markup', $g( "[[a][b]] and [c](d)\n" ), 'both STRONG: ambiguous' );
		$this->assertSame( 'text/x-ambiguous-markup', $g( "# comment or heading?\n" ),
			'# alone is ambiguous: org comment or markdown heading' );
		$this->assertSame( 'text/org', $g( "* A\n** B\n*** C\n* TODO task\n[[x][y]]\n" ) );
		$this->assertSame( 'text/markdown', $g( "## H\n\n[x](y)\n[ref]: http://z\n" ) );
		$this->assertSame( 'text/markdown', $g( "just prose\na few lines\nnothing markup-ish\n" ),
			'featureless prose defaults to the general format' );
		$this->assertSame( 'text/plain', $g( "" ), 'empty input stays plain' );
		$this->assertSame( 'text/plain', $g( "  \n\t\n\n" ), 'whitespace-only stays plain' );
		$this->assertSame( 'text/plain', $g( "+---+---+\n| a | b |\n+---+---+\n" ), 'box drawing preformat' );
		$this->assertSame( 'text/markdown', $g( "[1, 2, 3]\n" ), 'bare-number arrays: json tell needs brace/quote/empty line' );
		$this->assertSame( 'text/org', $g( "[2026-01-16T14]: Finding: These work alright.\nMore prose here.\n" ),
			'diary timestamp: org tell, not a markdown refdef or json array' );
		$this->assertSame( 'text/org', $g( "> quoted line\n> another\nplain tail\n" ),
			'quotes alone: shared weak hints tie to house default' );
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

	public function testScoreExposesEvidence() {
		$report = TOGoS_TS1009_Parser_FormatHeuristics::score( new Nife_StringBlob(
			"# T\n\n```\norg inside\n```\n\n[x](y)\n" ) );
		$this->assertSame( null, $report['stop'] );
		$this->assertSame( [ 'kind' => 'md-fence', 'line' => 3 ], $report['firstFence'], 'first fence position exposed' );
		$this->assertSame( 1, $report['hints']['md-fence'] ?? 0 );
		$this->assertSame( 1, $report['hints']['md-link'] ?? 0 );
		$this->assertSame( 1, $report['hints']['atx-h1'] ?? 0 );

		$genericMarkup = TOGoS_TS1009_Parser_FormatHeuristics::score( new Nife_StringBlob( "- a\n- b\n" ) );
		$this->assertSame( 2, $genericMarkup['hints']['bullet'] ?? 0,
			'generic markup is counted as a hint, not a format score' );
		$this->assertTrue( !isset( $genericMarkup['hints']['org-link'] ) );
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
