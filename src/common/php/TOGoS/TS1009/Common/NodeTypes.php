<?php

/**
 * Canonical classRef URIs for v1 node types (vocab/c15005.tef documents
 * their meanings; type strings are the "class" in this classless data
 * model — arrays for data, per project convention).
 */
class TOGoS_TS1009_Common_NodeTypes
{
	public const SPACE = 'tag:nuke24.net,2026-11:s46c15005:';

	public const DOCUMENT = self::SPACE.'NodeType:Document';
	/** Wrapper marking un-vetted parse output; see Common_Taint. */
	public const TAINTED = self::SPACE.'NodeType:Tainted';
	public const FRAGMENT = self::SPACE.'NodeType:Fragment';
	public const SECTION = self::SPACE.'NodeType:Section';
	public const HEADLINE = self::SPACE.'NodeType:Headline';
	public const PARAGRAPH = self::SPACE.'NodeType:Paragraph';
	public const ITEM = self::SPACE.'NodeType:Item';
	public const TEXT = self::SPACE.'NodeType:Text';
	public const CODE_BLOCK = self::SPACE.'NodeType:CodeBlock';
	public const TABLE = self::SPACE.'NodeType:Table';
	public const TABLE_ROW = self::SPACE.'NodeType:TableRow';
	public const TABLE_CELL = self::SPACE.'NodeType:TableCell';
	public const TABLE_SEPARATOR = self::SPACE.'NodeType:TableSeparator';
	public const ORG_DIRECTIVE = self::SPACE.'NodeType:OrgDirective';
	public const ORG_LITERAL = self::SPACE.'NodeType:OrgLiteral';
	public const COMMENT = self::SPACE.'NodeType:Comment';
	public const LINE_BREAK = self::SPACE.'NodeType:LineBreak';
	public const METADATA = self::SPACE.'NodeType:Metadata';
	public const PROPERTY = self::SPACE.'NodeType:Property';
	public const WARNING = self::SPACE.'NodeType:Warning';
	public const HORIZONTAL_RULE = self::SPACE.'NodeType:HorizontalRule';
	public const TEF_ENTRY = self::SPACE.'NodeType:TEFEntry';
	public const TEF_HEADER = self::SPACE.'NodeType:TEFHeader';
	public const TEF_DIRECTIVE = self::SPACE.'NodeType:TEFDirective';
	public const TEF_CONTENT = self::SPACE.'NodeType:TEFContent';

	// Metadata wrapper flavors (which source syntax the wrapper came from).
	public const FLAVOR_ORG_HEADER = 'orgHeader';
	public const FLAVOR_PROPERTIES_DRAWER = 'propertiesDrawer';
	public const STRONG = self::SPACE.'NodeType:Strong';
	public const EMPHASIS = self::SPACE.'NodeType:Emphasis';
	public const UNDERLINE = self::SPACE.'NodeType:Underline';
	public const STRIKE_THROUGH = self::SPACE.'NodeType:StrikeThrough';
	public const CODE_SPAN = self::SPACE.'NodeType:CodeSpan';
	public const LINK = self::SPACE.'NodeType:Link';
	public const IMAGE = self::SPACE.'NodeType:Image';

	/**
	 * Whether a classRef denotes an INLINE node type. Emitters must filter
	 * children by this whitelist, not by "except Item" style blacklists:
	 * blacklists silently double-render every new block type (CodeBlock
	 * did exactly that; review pickle round 3).
	 */
	public static function isInline( $classRef ) {
		return in_array( $classRef, [
			self::TEXT, self::STRONG, self::EMPHASIS, self::UNDERLINE,
			self::STRIKE_THROUGH, self::CODE_SPAN, self::LINK, self::IMAGE,
			self::LINE_BREAK,
		], true );
	}

	private function __construct() {} // constants container
}
