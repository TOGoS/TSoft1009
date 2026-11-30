<?php

/**
 * The taint contract: parsers hand out wrapped trees, renderers refuse
 * them, untaint() is the explicit consumer-side safening declaration,
 * and the JSON transport preserves the wrapper.
 */
class TOGoS_TS1009_Common_TaintTest extends TOGoS_SimplerTest_TestCase
{
	public function testParsersReturnTaintedTrees() {
		$parsers = [
			[ 'TOGoS_TS1009_Parser_OrgParser', "hi\n", 'a.org' ],
			[ 'TOGoS_TS1009_Parser_MarkdownParser', "hi\n", 'a.md' ],
			[ 'TOGoS_TS1009_Parser_TEFParser', "=entry id\n", 'a.tef' ],
		];
		foreach( $parsers as [ $class, $src, $ref ] ) {
			$tree = $class::parse( $src, $ref );
			$this->assertSame( TOGoS_TS1009_Common_NodeTypes::TAINTED, $tree['classRef'], $class );
			$this->assertSame( 1, count( $tree['children'] ), $class.' wraps exactly one root' );
			$this->assertSame( TOGoS_TS1009_Common_NodeTypes::DOCUMENT, $tree['children'][0]['classRef'], $class );
		}
		$json = TOGoS_TS1009_Common_Taint::untaint( TOGoS_TS1009_Parser_OrgParser::parse( "hi\n", 'a.org' ) );
		$tainted = TOGoS_TS1009_Common_JSON::parse( TOGoS_TS1009_Common_JSON::format( $json ) );
		$this->assertSame( TOGoS_TS1009_Common_NodeTypes::TAINTED, $tainted['classRef'], 'json import taints' );
	}

	public function testTaintUntaintRoundTrip() {
		$doc = [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::DOCUMENT, 'children' => [] ];
		$t = TOGoS_TS1009_Common_Taint::taint( $doc );
		$this->assertTrue( TOGoS_TS1009_Common_Taint::isTainted( $t ) );
		$this->assertSame( $doc, TOGoS_TS1009_Common_Taint::untaint( $t ) );
		$this->assertSame( $t, TOGoS_TS1009_Common_Taint::taint( $t ), 'taint is idempotent' );
		$this->assertSame( $doc, TOGoS_TS1009_Common_Taint::untaint( $doc ), 'untaint passes clean trees' );
	}

	public function testRenderersRefuseTaintedInput() {
		$tainted = TOGoS_TS1009_Common_Taint::taint(
			[ 'classRef' => TOGoS_TS1009_Common_NodeTypes::DOCUMENT, 'children' => [] ] );
		foreach( [
			'TOGoS_TS1009_Emitter_OrgEmitter', 'TOGoS_TS1009_Emitter_MarkdownEmitter',
			'TOGoS_TS1009_Emitter_HTMLEmitter', 'TOGoS_TS1009_Emitter_TEFEmitter',
		] as $class ) {
			$threw = false;
			try { $class::format( $tainted ); }
			catch( RuntimeException $e ) {
				$threw = strpos( $e->getMessage(), 'tainted' ) !== false;
			}
			$this->assertTrue( $threw, $class.' must refuse tainted trees' );
		}
	}

	public function testNestedTaintedNodeAlsoRefused() {
		$tree = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::DOCUMENT,
			'children' => [ [
				'classRef' => TOGoS_TS1009_Common_NodeTypes::TAINTED,
				'children' => [ [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::PARAGRAPH, 'children' => [] ] ],
			] ],
		];
		$threw = false;
		try { TOGoS_TS1009_Emitter_MarkdownEmitter::format( $tree ); }
		catch( RuntimeException $e ) { $threw = true; }
		$this->assertTrue( $threw, 'a wrapper anywhere in the tree blocks rendering' );
	}

	public function testWrapperHiddenInAffiliatedListAlsoRefused() {
		// pickle r9 H1: renderers emit off-'children' node lists, so the
		// refusal scan must cover them too (single shared NodeWalk)
		$tree = [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::DOCUMENT, 'children' => [
			[ 'classRef' => TOGoS_TS1009_Common_NodeTypes::PARAGRAPH,
				'children' => [ [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::TEXT, 'text' => 'x' ] ],
				'affiliated' => [ [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::TAINTED, 'children' => [
					[ 'classRef' => TOGoS_TS1009_Common_NodeTypes::ORG_DIRECTIVE, 'keyword' => 'NAME', 'value' => 'hidden' ],
				] ] ],
			],
		] ];
		foreach( [ 'OrgEmitter', 'MarkdownEmitter', 'HTMLEmitter' ] as $class ) {
			$full = 'TOGoS_TS1009_Emitter_'.$class;
			$threw = false;
			try { $full::format( $tree ); }
			catch( RuntimeException $e ) { $threw = strpos( $e->getMessage(), 'tainted' ) !== false; }
			$this->assertTrue( $threw, $class.' must refuse wrappers in affiliated runs' );
		}
	}

	public function testMalformedWrappersMergeNotForge() {
		$kids = [
			[ 'classRef' => TOGoS_TS1009_Common_NodeTypes::PARAGRAPH, 'children' => [] ],
			[ 'classRef' => TOGoS_TS1009_Common_NodeTypes::PARAGRAPH, 'children' => [] ],
		];
		$two = TOGoS_TS1009_Common_Taint::untaint( [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TAINTED, 'children' => $kids,
		] );
		$this->assertSame( TOGoS_TS1009_Common_NodeTypes::FRAGMENT, $two['classRef'], '0/2+ children merge' );
		$this->assertSame( 2, count( $two['children'] ), 'no child lost' );
		$zero = TOGoS_TS1009_Common_Taint::untaint( [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::TAINTED ] );
		$this->assertSame( TOGoS_TS1009_Common_NodeTypes::FRAGMENT, $zero['classRef'] );
		$this->assertSame( [], $zero['children'] );
		$garbage = [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::TAINTED, 'children' => 'not-a-list' ];
		$threw = false;
		try { TOGoS_TS1009_Common_Taint::untaint( $garbage ); }
		catch( RuntimeException $e ) { $threw = true; }
		$this->assertTrue( $threw, 'non-array children throw, not TypeError' );
	}

	public function testJsonTransportPreservesTaint() {
		$parsed = TOGoS_TS1009_Parser_OrgParser::parse( "hi\n", 'a.org' );
		$json = (string)TOGoS_TS1009_Common_JSON::format( $parsed );
		$this->assertTrue( strpos( $json, 'NodeType:Tainted' ) !== false, 'wrapper serialized' );
		$back = TOGoS_TS1009_Common_JSON::parse( $json );
		$this->assertSame( TOGoS_TS1009_Common_NodeTypes::TAINTED, $back['classRef'] );
		$this->assertSame( $parsed, $back, 'lossless both ways' );
	}

	public function testAssociatePreservesTaintAndWorks() {
		$tainted = TOGoS_TS1009_Parser_OrgParser::parse( "#+NAME: t1\n| a |\n| 1 |\n", 'a.org' );
		$assoc = TOGoS_TS1009_Parser_OrgTransform::associate( $tainted );
		$this->assertSame( TOGoS_TS1009_Common_NodeTypes::TAINTED, $assoc['classRef'], 'still tainted' );
		$doc = TOGoS_TS1009_Common_Taint::untaint( $assoc );
		$table = $doc['children'][0];
		$this->assertSame( TOGoS_TS1009_Common_NodeTypes::TABLE, $table['classRef'] );
		$this->assertTrue( isset( $table['affiliated'] ) && count( $table['affiliated'] ) === 1,
			'association happened through the wrapper' );
	}

	public function testDiagnosticsWalkThroughWrapper() {
		$parsed = TOGoS_TS1009_Parser_OrgParser::parse( ":PROPERTIES:\nbad\n:END:\n", 'w.org' );
		$warnings = TOGoS_TS1009_Common_Diagnostics::collect( $parsed );
		$this->assertSame( 1, count( $warnings ), 'collect sees through the wrapper' );
	}
}
