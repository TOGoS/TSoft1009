<?php

/**
 * TEF (TOGoS's Entry Format) v0.3.0 parser -> the common array-node model.
 *
 * A Document whose children are TEFEntry nodes: {type, id?, scope,
 * children}. An implicit leading entry (scope 'fileHeader') covers content
 * before the first '=' line. Each entry's children are, in source order,
 * TEFHeader/Comment/TEFDirective nodes (header block) and at most one
 * trailing TEFContent node (the verbatim content region).
 *
 * Grammar notes (spec: https://github.com/TOGoS/TEF README):
 *  - a blank line ends the header block; content runs to the next
 *    LF+'=' (that LF is boundary, NOT content) or EOF (a final LF at EOF
 *    IS content);
 *  - '==' at line start escapes '='; in header position the line becomes
 *    a header whose key starts with '='; in content the line is literal;
 *  - header continuation lines (leading whitespace) append
 *    "\n" + (line minus its first whitespace char) to the last value
 *    (spec-exact); emission prefixes them with a canonical TAB;
 *  - comment lines: '#', '# '+ws, '#!'; other '#x' lines are sharp-format
 *    directives (name + value) per S0036's LLChunks convention;
 *  - 'key:value' with no space is accepted URI-ishly (music.txt) but
 *    warns so sources can be normalized (S0036 convention); a line with
 *    no usable colon at all warns and starts the content early.
 * Deviations: CRLF is normalized (LineSplitter drops CR before LF; the
 * spec treats such a CR as value content) -- canonical output is LF.
 */
class TOGoS_TS1009_Parser_TEFParser
{
	/** @var array completed entries */
	private $entries = [];
	/** @var array|null entry under construction */
	private $cur = null;
	/** @var string 'headers'|'content' */
	private $region = 'headers';
	/** @var array raw (unescaped) content lines of the current region */
	private $contentLines = [];
	/** @var array|null sourceLocation of the first content line */
	private $contentStart = null;
	/** @var array|null sourceLocation of the last content line */
	private $contentEnd = null;
	/** @var bool whether the source ended with a newline */
	private $eofNewline = true;
	/** @var string label stamped into every sourceLocation */
	private $sourceRef = '';

	/**
	 * Canonical interface: Nife_Blob (string accepted as convenience).
	 * $sourceRef is stamped into every produced sourceLocation.
	 */
	public static function parse( $source, $sourceRef ) {
		if( is_string( $source ) ) $source = new Nife_StringBlob( $source );
		$p = new self();
		$p->sourceRef = $sourceRef;
		$splitter = new TOGoS_TS1009_Common_LineSplitter( $sourceRef, function ( $token ) use ( $p ) {
			if( $token === null ) { $p->finish(); return; }
			$p->line( $token['text'], $token['sourceLocation'] );
		} );
		// eofNewline comes from the final CHUNK's last byte (keeps the
		// pipeline streaming: no (string)$source buffer of the whole blob)
		$tracker = function ( $chunk ) use ( $splitter, $p ) {
			if( $chunk === null ) { $splitter( null ); return; }
			$p->eofNewline = substr( $chunk, -1 ) === "\n";
			$splitter( $chunk );
		};
		$source->writeTo( $tracker );
		$tracker( null );
		$children = $p->entries;
		$first = $children === [] ? null : $children[0]['sourceLocation'];
		$last = $children === [] ? null : $children[count( $children ) - 1]['sourceLocation'];
		return TOGoS_TS1009_Common_Taint::taint( [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::DOCUMENT,
			'children' => $children,
			'sourceLocation' => $first === null ? TOGoS_TS1009_Common_SourceLocation::create( $sourceRef, 0, 0, 0, 0, 0, 0 )
				: TOGoS_TS1009_Common_SourceLocation::create( $sourceRef,
					$first['startByte'], $first['startLine'], $first['startCol'],
					$last['endByte'], $last['endLine'], $last['endCol'] ),
		] );
	}

	private function __construct() {}

	// --- state machine ---

	private function line( $text, array $loc ) {
		if( $this->region === 'content' ) {
			if( $this->isEntryStart( $text ) ) {
				$this->closeContent( false );
				$this->closeEntry();
				$this->openEntry( $text, $loc );
				return;
			}
			if( $this->contentStart === null ) $this->contentStart = $loc;
			$this->ensureCur( $loc ); // content-only fileHeader entry
			if( $text === '' ) { $this->contentLines[] = ''; $this->contentEnd = $loc; $this->remember( $loc ); return; }
			$this->contentLines[] = $this->unescape( $text );
			$this->contentEnd = $loc;
			$this->remember( $loc );
			return;
		}
		// header block
		if( $this->isEntryStart( $text ) ) {
			$this->closeEntry();
			$this->openEntry( $text, $loc );
			return;
		}
		if( $text === '' ) {
			$this->region = 'content';
			return;
		}
		if( substr( $text, 0, 1 ) === '#' ) {
			$this->headerLineNode( $this->commentOrDirective( $text, $loc ) );
			return;
		}
		if( substr( $text, 0, 1 ) === ' ' || substr( $text, 0, 1 ) === "\t" ) {
			$this->continuation( $text, $loc );
			return;
		}
		$this->header( $text, $loc );
	}

	private function isEntryStart( $text ) {
		return substr( $text, 0, 1 ) === '=' && substr( $text, 0, 2 ) !== '==';
	}

	private function unescape( $text ) {
		return substr( $text, 0, 2 ) === '==' ? substr( $text, 1 ) : $text;
	}

	private function openEntry( $text, array $loc ) {
		if( !preg_match( '/^=([^\s]*)(?:[ \t]+(.*))?$/', $text, $m ) ) { // unreachable; defensive
			$this->warn( 'malformed entry line: '.$text, $loc );
			$this->openImplicit( $loc );
			return;
		}
		$this->cur = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TEF_ENTRY,
			'type' => $m[1], 'children' => [], 'scope' => 'item',
			'startByte' => $loc['startByte'], 'startLine' => $loc['startLine'], 'startCol' => $loc['startCol'],
			'endByte' => $loc['endByte'], 'endLine' => $loc['endLine'], 'endCol' => $loc['endCol'],
		];
		if( isset( $m[2] ) ) $this->cur['id'] = $m[2];
		$this->region = 'headers';
		$this->resetContent();
	}

	private function openImplicit( array $loc ) {
		$this->cur = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TEF_ENTRY,
			'children' => [], 'scope' => 'fileHeader',
			'startByte' => $loc['startByte'], 'startLine' => $loc['startLine'], 'startCol' => $loc['startCol'],
			'endByte' => $loc['endByte'], 'endLine' => $loc['endLine'], 'endCol' => $loc['endCol'],
		];
		// region deliberately NOT reset: ensureCur fires mid-stream from the
		// content branch too (file starting with blank lines), and clobbering
		// region='headers' there replayed content as headers (corpus caught)
	}

	private function ensureCur( array $loc ) {
		if( $this->cur === null ) $this->openImplicit( $loc );
	}

	private function header( $text, array $loc ) {
		$line = $this->unescape( $text ); // '==key: v' -> header key '=key'
		// delimiter = first ':' followed by one space/tab (or EOL); colons
		// NOT followed by whitespace belong to the key (tef:content-type)
		$len = strlen( $line );
		for( $i = 0; $i < $len; $i++ ) {
			if( $line[$i] !== ':' ) continue;
			$after = $i + 1;
			if( $after === $len || $line[$after] === ' ' || $line[$after] === "\t" ) {
				if( $i === 0 ) continue; // leading colon is not a key
				$value = $after === $len ? '' : substr( $line, $after + 1 ); // strip exactly one ws
				$this->addHeader( substr( $line, 0, $i ), $value, $loc );
				return;
			}
		}
		// no 'colon+space' anywhere: music.txt-style compact header?
		$colon = strpos( $line, ':' );
		if( $colon !== false && $colon > 0 ) {
			$key = substr( $line, 0, $colon );
			if( strpos( $key, ' ' ) === false && strpos( $key, "\t" ) === false ) {
				$this->warn( 'compact header line (no space after colon): '.$line, $loc );
				$this->addHeader( $key, substr( $line, $colon + 1 ), $loc );
				return;
			}
		}
		// unusable header line: warn and treat this line and the rest as
		// content. The line's DATA survives (the warning alone would be
		// data loss); the missing blank separator is irregular FORMATTING
		// and gets normalized at emit (tef is a data language -- per the
		// architect, byte-exact re-emission of malformed input is not a goal)
		$this->warn( "header line has no 'key: value' colon; treating as content: ".$line, $loc );
		$this->region = 'content';
		$this->contentStart = $loc;
		$this->contentLines[] = $line;
		$this->contentEnd = $loc;
		$this->remember( $loc );
	}

	private function addHeader( $key, $value, array $loc ) {
		$this->ensureCur( $loc );
		$this->cur['children'][] = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TEF_HEADER,
			'key' => $key, 'value' => $value,
			'sourceLocation' => $loc,
		];
		$this->remember( $loc );
	}

	private function continuation( $text, array $loc ) {
		$n = $this->cur === null ? 0 : count( $this->cur['children'] );
		if( $n > 0 ) {
			$i = $n - 1;
			if( ( $this->cur['children'][$i]['classRef'] ?? '' ) === TOGoS_TS1009_Common_NodeTypes::TEF_HEADER ) {
				// spec v0.3.0 exact: newline + all-but-first whitespace char
				$this->cur['children'][$i]['value'] .= "\n".substr( $text, 1 );
				$s = &$this->cur['children'][$i]['sourceLocation'];
				$s['endByte'] = $loc['endByte']; $s['endLine'] = $loc['endLine']; $s['endCol'] = $loc['endCol'];
				unset( $s );
				$this->remember( $loc );
				return;
			}
		}
		// Orphan continuation: the line must survive as content (a warning
		// message alone would eat data); indentation normalizes at emit.
		$this->warn( 'indented continuation line with no preceding header: '.$text, $loc );
		$this->region = 'content';
		$this->contentStart = $loc;
		$this->contentLines[] = $text;
		$this->contentEnd = $loc;
		$this->remember( $loc );
	}

	private function commentOrDirective( $text, array $loc ) {
		$second = strlen( $text ) > 1 ? substr( $text, 1, 1 ) : '';
		if( $text === '#' || $second === ' ' || $second === "\t" || $second === '!' ) {
			return [
				'classRef' => TOGoS_TS1009_Common_NodeTypes::COMMENT,
				'text' => substr( $text, 1 ), 'sourceLocation' => $loc,
			];
		}
		if( !preg_match( '/^#([^\s]+)(?:[ \t]+(.*))?$/', $text, $m ) ) { // unreachable
			return [ 'classRef' => TOGoS_TS1009_Common_NodeTypes::COMMENT, 'text' => substr( $text, 1 ) ];
		}
		return [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TEF_DIRECTIVE,
			'name' => $m[1], 'value' => isset( $m[2] ) ? rtrim( $m[2] ) : '',
			'sourceLocation' => $loc,
		];
	}

	private function headerLineNode( array $node ) {
		$this->ensureCur( $node['sourceLocation'] );
		$this->cur['children'][] = $node;
		$this->remember( $node['sourceLocation'] );
	}

	private function warn( $message, array $loc ) {
		$this->ensureCur( $loc );
		$this->cur['children'][] = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::WARNING,
			'message' => $message, 'sourceLocation' => $loc,
		];
		$this->remember( $loc );
	}

	private function remember( array $loc ) {
		if( $this->cur === null ) return; // empty document
		$this->cur['endByte'] = $loc['endByte'];
		$this->cur['endLine'] = $loc['endLine'];
		$this->cur['endCol'] = $loc['endCol'];
	}

	/**
	 * Commit the content region: a node exists iff it has lines (an empty
	 * region is formatting noise, dropped -- emit re-inserts the blank
	 * separator canonically). Text value follows the v0.3.0 rules: the LF
	 * before the next '=' is boundary (excluded); a final LF at EOF is
	 * content (included).
	 */
	private function closeContent( $atEof ) {
		if( $this->cur === null || $this->contentLines === [] ) {
			$this->resetContent();
			return;
		}
		$trailing = $atEof && $this->eofNewline;
		$text = implode( "\n", $this->contentLines ).( $trailing ? "\n" : '' );
		$end = $this->contentEnd;
		$endByte = $trailing ? $end['endByte'] + 1 : $end['endByte'];
		$this->cur['children'][] = [
			'classRef' => TOGoS_TS1009_Common_NodeTypes::TEF_CONTENT,
			'text' => $text,
			'sourceLocation' => TOGoS_TS1009_Common_SourceLocation::create(
				$this->sourceRef, $this->contentStart['startByte'], $this->contentStart['startLine'], $this->contentStart['startCol'],
				$endByte, $end['endLine'], $end['endCol'] ),
		];
		$this->cur['endByte'] = $endByte;
		$this->cur['endLine'] = $end['endLine'];
		$this->cur['endCol'] = $end['endCol'];
		$this->resetContent();
	}

	private function resetContent() {
		$this->contentLines = [];
		$this->contentStart = null;
		$this->contentEnd = null;
	}

	private function closeEntry() {
		if( $this->cur === null ) return;
		$entry = array_merge( [
			'classRef' => $this->cur['classRef'],
		], $this->cur, [
			'sourceLocation' => TOGoS_TS1009_Common_SourceLocation::create(
				$this->sourceRef,
				$this->cur['startByte'], $this->cur['startLine'], $this->cur['startCol'],
				$this->cur['endByte'], $this->cur['endLine'], $this->cur['endCol'] ),
		] );
		// canonical key order: classRef, type?, id?, scope, children, sourceLocation
		$ordered = [ 'classRef' => $entry['classRef'] ];
		foreach( [ 'type', 'id', 'scope' ] as $k ) if( isset( $entry[$k] ) ) $ordered[$k] = $entry[$k];
		$ordered['children'] = $entry['children'];
		$ordered['sourceLocation'] = $entry['sourceLocation'];
		$this->entries[] = $ordered;
		$this->cur = null;
	}

	private function finish() {
		if( $this->cur !== null ) {
			if( $this->region === 'content' ) $this->closeContent( true );
			$this->closeEntry();
		}
		// an implicit file-header entry with nothing in it is not an entry
		if( isset( $this->entries[0] ) && $this->entries[0]['scope'] === 'fileHeader' && $this->entries[0]['children'] === [] ) {
			array_shift( $this->entries );
		}
	}
}
