<?php

/**
 * RefRewriting: the generic policy walk plus the shipped
 * script-scheme default. Tree-shape assertions only (the HTML
 * rendering of Attr:naughty is emitter's test).
 */
class TOGoS_TS1009_Transform_RefRewritingTest extends TOGoS_SimplerTest_TestCase
{
	private const T = 'tag:nuke24.net,2026-11:s46c15005:NodeType:';

	public function testBlockScriptSchemesDisplacesUrl() {
		$tree = [ 'classRef' => self::T.'Document', 'children' => [
			[ 'classRef' => self::T.'Paragraph', 'children' => [
				[ 'classRef' => self::T.'Link', 'url' => 'javascript:alert(1)', 'children' => [
					[ 'classRef' => self::T.'Text', 'text' => 'click' ] ] ],
				[ 'classRef' => self::T.'Link', 'url' => 'http://fine.example/', 'children' => [
					[ 'classRef' => self::T.'Text', 'text' => 'ok' ] ] ],
			] ],
		] ];
		$out = TOGoS_TS1009_Transform_RefRewriting::blockScriptSchemes( $tree );
		$links = $out['children'][0]['children'];
		$this->assertSame( 'javascript:alert(1)', $links[0]['naughty'], 'original parked' );
		$this->assertFalse( array_key_exists( 'url', $links[0] ), 'url removed, no sentinel invented' );
		$this->assertSame( 'http://fine.example/', $links[1]['url'], 'normal link untouched' );
		$this->assertFalse( isset( $links[1]['naughty'] ), 'nothing parked for safe refs' );
		$this->assertSame( 'click', $links[0]['children'][0]['text'], 'label preserved' );
		$this->assertTrue( array_key_exists( 'classRef', $links[0] ) && !isset( $tree['children'][0]['children'][0]['naughty'] ),
			'input tree not mutated' );
	}

	public function testDefaultPolicyEvasionsAndIdempotence() {
		$urls = [ 'JaVaScRiPt:alert(1)', " javascript:x", "\tvbscript:x", 'livescript:x', 'mocha:x',
			"java\tscript:alert(1)", "java\nscript:x", "java\rscript:x", "java\tscript\t:x" ];
		// pickle r9 H2: WHATWG url parsing ignores tab/LF/CR at ANY
		// position, so the classic internal-tab trick must not pass
		foreach( $urls as $u ) {
			$blocked = TOGoS_TS1009_Transform_RefRewriting::blockScriptSchemes(
				$this->para( [ 'classRef' => self::T.'Link', 'url' => $u, 'children' => [] ] ) );
			$this->assertSame( $u, $blocked['children'][0]['children'][0]['naughty'], json_encode( $u ) );
			$twice = TOGoS_TS1009_Transform_RefRewriting::blockScriptSchemes( $blocked );
			$this->assertSame( $blocked, $twice, 'idempotent' );
		}
		// data: stays live (architect ruling)
		$kept = TOGoS_TS1009_Transform_RefRewriting::blockScriptSchemes(
			$this->para( [ 'classRef' => self::T.'Link', 'url' => 'data:text/html,x', 'children' => [] ] ) );
		$this->assertSame( 'data:text/html,x', $kept['children'][0]['children'][0]['url'], 'data: not blocked' );
		// relative and fragment refs untouched
		$kept = TOGoS_TS1009_Transform_RefRewriting::blockScriptSchemes(
			$this->para( [ 'classRef' => self::T.'Link', 'url' => 'images/pic.png', 'children' => [] ] ) );
		$this->assertSame( 'images/pic.png', $kept['children'][0]['children'][0]['url'] );
	}

	public function testLiveUrlWinsTheParkSlot() {
		// a smuggled pre-set naughty must not disable blocking of a live
		// executable url (JSON transport can set both keys)
		$blocked = TOGoS_TS1009_Transform_RefRewriting::blockScriptSchemes(
			$this->para( [ 'classRef' => self::T.'Link', 'url' => 'javascript:alert(1)', 'naughty' => 'whatever', 'children' => [] ] ) );
		$link = $blocked['children'][0]['children'][0];
		$this->assertFalse( array_key_exists( 'url', $link ), 'live js url blocked despite pre-set naughty' );
		$this->assertSame( 'javascript:alert(1)', $link['naughty'], 'park slot overwritten with the blocked url' );
	}

	public function testPolicyWritebackValidated() {
		$boom = false;
		try { TOGoS_TS1009_Transform_RefRewriting::rewrite(
			$this->para( [ 'classRef' => self::T.'Link', 'url' => 'u', 'children' => [] ] ),
			function ( $ref ) { return [ 'type' => $ref['type'], 'actual' => [ 'not', 'a', 'string' ] ]; } );
		} catch( RuntimeException $e ) { $boom = strpos( $e->getMessage(), 'non-string' ) !== false; }
		$this->assertTrue( $boom, 'garbage policy return throws at the seam, not Array-to-string at emit' );
	}

	public function testCallbackSeesTypeAndCanGoBothWays() {
		$seen = [];
		$tree = [ 'classRef' => self::T.'Document', 'children' => [
			[ 'classRef' => self::T.'Paragraph', 'children' => [
				[ 'classRef' => self::T.'Link', 'url' => 'javascript:x', 'naughty' => 'http://real/', 'children' => [] ],
				[ 'classRef' => self::T.'Image', 'url' => 'http://img/', 'children' => [] ],
			] ],
		] ];
		$out = TOGoS_TS1009_Transform_RefRewriting::rewrite( $tree, function ( $ref ) use ( &$seen ) {
			$seen[] = $ref;
			// restore direction: parked original becomes the live url
			if( isset( $ref['naughty'] ) ) return [ 'type' => $ref['type'], 'actual' => $ref['naughty'], 'naughty' => null ];
			return $ref;
		} );
		$this->assertSame( [ 'href', 'src' ], array_column( $seen, 'type' ), 'link=href image=src' );
		$this->assertSame( 'http://real/', $out['children'][0]['children'][0]['url'], 'restored' );
		$this->assertFalse( array_key_exists( 'naughty', $out['children'][0]['children'][0] ), 'park cleared' );
		// wholesale replacement is expressible too
		$proxied = TOGoS_TS1009_Transform_RefRewriting::rewrite( $tree, function ( $ref ) {
			return [ 'type' => $ref['type'], 'naughty' => $ref['actual'], 'actual' => 'https://proxy/'.rawurlencode( $ref['actual'] ?? '' ) ];
		} );
		$this->assertSame( 'https://proxy/javascript%3Ax', $proxied['children'][0]['children'][0]['url'] );
	}

	public function testRewalksNestedPositionsAndKeepsTaint() {
		// (table cells are raw text in this model, so the nested spots
		// with real inline Links are headings, items, and paragraphs)
		$tainted = TOGoS_TS1009_Parser_OrgParser::parse(
			"* H with [[javascript:x][label]]\n\n- item [[vbscript:y][c]]\n\np [[mocha:z][d]]\n", 'r.org' );
		$out = TOGoS_TS1009_Transform_RefRewriting::blockScriptSchemes( $tainted );
		$this->assertSame( TOGoS_TS1009_Common_NodeTypes::TAINTED, $out['classRef'], 'wrapper preserved' );
		$json = (string)TOGoS_TS1009_Common_JSON::format( $out );
		$this->assertSame( 3, substr_count( $json, '"naughty"' ), 'headline, item, and paragraph refs all found: '.$json );
		$this->assertSame( 0, preg_match_all( '/"url": "(javascript|vbscript|mocha)/', $json ), 'no live script urls left' );
	}

	private function para( array $inline ) {
		return [ 'classRef' => self::T.'Document', 'children' => [
			[ 'classRef' => self::T.'Paragraph', 'children' => [ $inline ] ],
		] ];
	}
}
