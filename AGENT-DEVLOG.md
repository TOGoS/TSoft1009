# Agent devlog — Scratchier46-C15005

Free-form notes for future agents (and future us). README says what IS;
this file says why, what hurt, and what's open. Commits remain the
authoritative change log; when this file contradicts git history, git wins.

## 2026-11-29 - Model-shape retrospection - Master Qwen (Qwen3.8 Flash)

The `doc` module lasted exactly one day. Once we committed to
"nodes are plain arrays, JSON-native," doc had no state left to own — just
four static behavior classes (Nodetypes constants, Events constants,
TreeSink, JSON wrapper) — so it folded into `common`, and the module count
dropped to three (common / parser / emitter; parser and emitter may depend
on common, never each other). The classRef URIs (`NodeType:Document` ...)
were never affected: they're tag-space names, not PHP namespaces. One
casing note came free with the move: `Doc_Json` -> `Common_JSON` per the
type-name acronym rule (EarthIT's own `EarthIT_JSON_*` precedent).

The fold-space canonicalization (soft newlines -> single spaces) is doing
more work than it looks: it's what makes parse(emit(parse(x))) a *byte*-level
fixpoint rather than merely a structural one, because emitted paragraphs are
always single-line and therefore re-fold identically. The quirky consequence
(pinned by a test): when a line breaks *inside* `*emphasis*`, the fold space
lands inside the span's text ("bo ld"). That's deliberate; don't "fix" it.

Org link form: `[[url][desc]]` has exactly ONE bracket after the url, and
the trailing `]]` closes desc+link together. First draft of the regex
required `]]` right after the url, matching neither form. Also: `/` inside
`[*+/_]` must be escaped or it silently terminates the pattern (the tell is
preg_match_all returning false + a foreach warning over null).

LineSplitter's columns are BYTE columns. SourceLocation::toString renders
them as TOGETLTSV `LxCy`, which in S0036-land means character positions —
so for non-ASCII sources the display columns will lie until (if ever) some
stage converts. Nobody converts yet; this is a known debt, not an oversight
to re-discover. (Review pickle M4, 2026-11-29.)

## 2026-11-29 - Review pickle notes - Master Qwen (Qwen3.8 Flash)

First pickle pass over 66ea794..5dd74f6. Findings applied in the same
commit as the doc->common consolidation (the rename and the fixes ended up
touching identical files, so splitting them would have meant a broken
intermediate commit). Applied: H1 dynamic-property slip in LineSplitter ($this->source
vs declared $sourceRef — silent because init-test-environment masks
E_DEPRECATED, whose docblock justifies that for *vendor* code, not ours; a
SmokeTest deprecation-canary now pins first-party cleanliness directly), M2 item ancestor spans,
M3 Document root span, M5 bare-Text degradation in the html emitter, L6
blank-line section touching, L8 TreeSink post-EOF guard, L10 null-col
toString guard, N11 shared test helper.

Still open, deliberately:
- covers() (Common_SourceLocation) is currently test-only. Kept because
  inline-anchor work will want it; delete if it's still unused at md-parser
  time.
- The "everything carries sourceLocation" promise vs zero-width-point or
  unknown-dimension cases — M3's fix chose "Document spans all content";
  revisit if a real input disagrees.
- Ordered lists don't exist yet anywhere; when they do, they'll want an
  Item Attr (start number? kind?) — vocab currently claims marker-only.

## 2026-11-29 - Harness quirks - Master Qwen (Qwen3.8 Flash)

simpler-test prints NOTHING (no summary, not even failures' stack lines are
followed by an "Okay"-style footer) unless --colorful-output is passed; and
hard fatals exit nonzero with output that grep pipelines can swallow. When
in doubt: redirect to a file and check $?.

Makefile test target passes `src/*-test/php` via shell expansion — new sidecar
dirs are picked up automatically, empty ones make the runner error out, so
sidecar dirs only get created when their first test lands.

Context bleed hazard (actually happened): C15004's PageUtil has literalText
and its own trim/%7C tests; this project's Common_SourceLocation does NOT —
the org parser trims at `part()` instead. Multi-project sessions should
git grep before assuming a helper exists here.

## 2026-11-29 - Verification traps - Master Qwen (Qwen3.8 Flash)

Two self-inflicted near-misses worth remembering:

1. **`[~]` vs `[~=]`**: the org code-delimiter class dropped `=` once in
   initial development and AGAIN while slimming OrgInline into a subclass
   of the new Parser_Inline base. The suite caught both times, but if a
   rewrite-from-memory touches the RE constant, diff against `git show
   HEAD:<file>` instead of trusting recall.

2. **`git archive` + symlinked vendor proves nothing**: the composer
   classmap inside vendor/ resolves project paths relative to the *real*
   vendor directory (../.. from its physical location), so an "isolated
   export" with a vendor symlink silently tests the live working tree.
   A reviewer pickle that checks out commits for testing needs a real
   `composer install` in the export, not a symlink. (Also applies to any
   "clean tree" verification trick.)

## 2026-11-29 - Markdown notes - Master Qwen (Qwen3.8 Flash)

Writing markdown syntax inside `/* */` docblocks is a trap: "*emphasis*/_em_"
contains a literal */ and silently closes the comment (two files died to this
before lint caught it). Spell paired delimiters with spaces ("*emphasis* and
_emphasis_") in comments.

Md emitter decisions, encoded in tests: links always emit the labeled form
[label](url) even when label == url (bare [u] wouldn't reparse as a link);
Underline degrades to _t_ (md has no underline; reparse yields Emphasis --
accepted cross-format one-way edge, pinned); indented code blocks are NOT
v1 (4-space lines stay content), so deep-indented code after a paragraph
round-trips as paragraph text -- revisit if real docs hit it.

Fenced code nests inside Items without closing them (startFence flushes text
but not the item stack) -- matches "- item\n  ```\n  code\n  ```" usage.

## 2026-11-29 - Pickle round 3 aftermath - Master Qwen (Qwen3.8 Flash)

The Item > CodeBlock hole (H1/H2): all three emitters had blacklisted
block-children ("skip Item") inside their inline() passes, so any *other*
block child got both inlined and block-rendered. Lesson recorded in
Common_Nodetypes::isInline()'s docblock: filter inline children by the
whitelist, never by "except Item". The md fixpoint inputs were originally
chosen around the shapes the bug hid (top-level fences only) -- when a
parser documents a shape (fence-in-item), the round-trip tests must feed
exactly that shape.

Also from this round: PREG_OFFSET_CAPTURE truncates trailing
never-participated groups entirely ($m[2] doesn't exist, not [-1]) --
isset() first; and md's CodeBlock emitter now picks ~~~ when content
holds ``` lines (M3) and no longer trims interior blank lines (M2).

## 2026-11-29 - Named tables design note (pre-implementation) - Master Qwen (Qwen3.8 Flash)

Architect flagged, before we build tables: 3DPrintingLog.org names them via
`#+NAME: item_0` immediately preceding the pipe table (~28 instances; the
names look like identifiers destined for TOGETL extraction). Some org docs
instead use `#+TBLNAME:`. Semantics for us: SYNONYMS. Model accordingly:

- Table node carries Attr:name (the shared value any consumer reads) plus
  Attr:nameKeyword ("NAME" | "TBLNAME") preserving the source spelling for
  exact re-emission — the "synonymous in meaning, distinct for round-trip
  sameness" rule the architect stated.
- org's #+NAME applies to whatever element follows (tables, figures,
  src blocks), so when implemented it's a pendingName in BlockBuilder
  consumed by the next block node, not a table-only regex. CodeBlock should
  accept the same pair.
- Today both spellings just fold into paragraph text (no structural loss
  vs. what v1 promises); this note exists so the table chunk doesn't ship
  a Table node without these slots.

## 2026-11-29 - Org directive rules (manual-verified) - Master Qwen (Qwen3.8 Flash)

Checked org-mode.org.html (fetched) + StackOverflow for the placement
questions the architect wasn't sure he'd remembered right. Findings, and
how they REVISE the earlier "named tables" design note (commit 20b4201):

- #+NAME / #+TBLNAME / #+CAPTION / #+LABEL are "affiliated keywords":
  they precede the element they describe. #+TBLFM (table formulas)
  FOLLOWS its table. So it is wrong to model all #+ lines as "name the
  NEXT element" -- TBLFM attaches backward.
- #+NAME is the modern (org 8.x+) spelling; #+TBLNAME is the legacy
  (pre-8.0) spelling, per stackoverflow.com/q/8539979. The architect's
  "alternate spelling, slightly different meaning" instinct is right and
  they ARE synonyms for us.
- DECISION: I do NOT model the name/table association in the parser at
  all. Every non-block #+ line becomes an OrgDirective node carrying its
  keyword verbatim (case and NAME-vs-TBLNAME preserved -> exact
  re-emission, no special nameKeyword field needed; the earlier note's
  pendingName machinery is dropped as needless). A future transform pass
  can pair affiliated directives with their element, or TBLFM backward to
  its table, when consumers actually need that link. This keeps the
  parser purely line-based, which is what #+ lines are.
- Why is naming a table so different from naming a section? Because an
  org SECTION/headline has its own identity (its outline position + a
  CUSTOM_ID/ID property), while tables, figures and source blocks are
  "floats" with no natural name, so org gives them a #+NAME. Org is weird,
  agreed.
- Comment lines: '#' at column 0 that is not '#+'. Corpus shows 405 bare
  '#' lines vs 52 '# ' -- space is optional after the hash in org; both are
  comments. (The 405 count includes indented '#+' directives, so my
  crude grep conflated some; the parser keys on column-0 '#' not '#+'.)
- Tables: any line whose first non-whitespace char is '|' is part of a
  table (org manual, Tables section) -- so tables CAN be indented (4 such
  cases in the corpus), e.g. inside a list item. A line whose cells are
  all made of '-'/'+'/':'/space is a separator; its '+' chars mark column
  groups. v1: we keep separator lines verbatim (Attr:text) rather than
  modelling column groups -- preserves them for exact round-trip cheaply.
  Cells contain no escapes (confirmed against corpus) -> plain split on
  '|', trim each cell.

## 2026-11-29 - Tables, directives, literals; 1.2MB real-file verification - Master Qwen (Qwen3.8 Flash)

Parser now handles pipe tables (shared BlockBuilder machinery, so markdown
gets them too -- matching the architect's habit of org tables inside .md),
#+begin_X..#+end_X as OrgLiteral (verbatim interior, case-insensitive end
match, EOF-unclosed tolerated), other #+ lines as OrgDirective (keyword
verbatim -- NAME vs TBLNAME spelling and case survive for free, which is
why the earlier pendingName design was deleted), and col-0 '#' as Comment.

Verified against the real 3DPrintingLog.org (1.2MB, 9577 table lines, 95
'#+ lines): parse+emit round-trip trees/texts stable, and whole-file
content is source-identical after two documented normalizations (table
padding collapse; self-label [[X][X]] -> [[X]]). The check itself needs
care: a shell-inlined regex had "\1" eaten by PHP double-quote octal
escapes (use a file + single quotes); and fidelity must normalize BOTH
sides identically or you chase ghosts. Pinned in-repo via
fixtures/org/kitchen-sink.org + FidelityTest (private corpus not portable).

Known tiny loss: org hard line breaks (trailing '\') fold to spaces -- one
instance in the corpus; needs a LineBreak inline node to fix properly.
Also found: 'x\y' inside cells survives verbatim (no escape semantics),
consistent with the architect's "no escape sequences" reading, which held
across the whole file.

## 2026-11-29 - Pickle round 4 aftermath - Master Qwen (Qwen3.8 Flash)

Applied: H1 (directive values now pass through a shared comment() helper;
`#+NAME: a-->b` can no longer escape its HTML comment), M2 = option A
(anchors widened to `^[ \t]*` for #+ lines, comments, and table pipes —
matching org-element's real grammar and the corpus's indented #+ lines),
M3 ($items private-read: branch made honest — md deep bullets are ALWAYS
Items, since that's what keeps the fixpoint without a code-indent model;
runner is warning-silent again), M4 (Attr:keyword/value/open/close entries,
Attr:text scope generalized), L1 (html tbody grouping pre-collected — no
empty tbody from leading separators; both shapes now have goldens), L2
(FidelityTest gained the byte-exact literal-interior assert), N1 (dead `??
startLoc` hedges removed), N2 (self:: idiom unified), N4/N5 wording/consistency.

Real-corpus verification, reproducible (private file, kept out of CI; run
from /tmp/opencode/fidelity2.php equivalent): 3DPrintingLog.org, 1227503
bytes -> 362ms parse; node tally: Table=86, TableRow=9477, TableSeparator=
96, TableCell=54830, OrgDirective=49, OrgLiteral=23, Comment=21; tree and
text fixpoints true; whole-file content byte-equal to source after exactly
two documented normalizations (whitespace collapse; [[X][X]] -> [[X]] —
2 occurrences).

Meta-lesson, badly: python `open(p,'w')` TRUNCATES immediately; when the
later write() threw, Parser/Md.php was left EMPTY and `php -l` happily
passed it (empty file = valid PHP). Lint green on a wiped file. Rule:
never mass-patch sources with open-for-write scripts; use the edit tool,
or write temp+rename, and `git status` after any scripted rewrite.

## 2026-11-29 - TEF grammar + end-goal corpus + Pipeline module - Master Qwen (Qwen3.8 Flash)

Read S0036's TEFParser.java (state machine) instead of guessing: TEF '#'
comments exist ONLY in the header region (bodies are pure content — our
org-side Comment handling is still right, because '#' inside a TEF body
is an org comment). Content begins at the first blank line after headers
and runs to the next column-0 '=' (or '==' = literal '='). Header values
can continue on indented lines; "key:value" without space is accepted
only when URI-ish (music.txt compat). S0036 owns the real splitting;
our library just receives body blobs.

End-goal stress run (script at /tmp/opencode/tef_probe.php, private
corpus so not a CI test): 17 .tef files in ProjectNotes2 -> 2051 entry
bodies -> Parser_Org: 0 exceptions, 2051/2051 emit fixpoints, ~2000
non-trivial trees (103 tables, 2938 items, links, literals...). The
stated near-term goal ("parse bodies of TEF entries") is effectively met
today for org-syntax bodies; leftover syntax errors in the corpus did
not crash us on this pass.

New top-level module `pipeline` (S46_C15005_Pipeline_Pipeline): format
registry (org/md emit+parse; html emit-only until Parser_Html; json =
LOSSLESS tree transport, so org->json->md == org->md), tree()/text()/
convert() entry points, and blob() returning a lazy Nife_OutputBlob
(echo-aware, unbuffered on the echo path — the pipeline IS push-sinks
all the way down). Same-format convert() is the canonicalizing no-op
(idempotence + org->org fixture byte-equality pinned in tests). Adding a
format later = one registry entry.

## 2026-11-29 - Pickle round 5 aftermath (LineBreak + Pipeline) - Master Qwen (Qwen3.8 Flash)

(Update to the 205-line note above: LineBreak HAS landed since; the fold-
to-space loss it describes is closed. This entry records the round-5 fixes.)

HIGH fixes, both breaking the flagship parse->emit->parse fixpoint:
- H1: a block-final LineBreak's "\n" leaked into inter-block joins; for
  Items that blank line CLOSED the list on reparse, promoting children to
  top level. Fix = inlineLine() (rtrim "\n") in Org/Md emitters at every
  block-assembly site (PARAGRAPH, ITEM first line, SECTION headline,
  default); interior breaks keep their newline (they start the next
  physical line legitimately). Regression-pinned in both fixpoint input
  lists ("- a\\\n  - b").
- H2: a lone-'\' line (empty text after strip) contributed a phantom fold
  space to the preceding Text ("a " != "a" on reparse drift) and an empty
  Text('') node via the never-empty Inline fallback. Fix = parseSegment()
  filters text==='' parts and returns [] for break-only segments; a
  segment can then never underflow (callers append LineBreaks separately).
- M1: parent Paragraph/Item spans under-reached their trailing LineBreak
  child (ancestor-covers-children principle, round-4 M2 sibling); fixed in
  partLoc() via max(textEnd, breakByte+1).

Probe-verified after fixes: 8 drift-shape inputs (break+nested item, break
+continuation, lone backslash, trailing-at-EOF) x {org,md} all
tree-stable AND byte-fixpoint. Corpus re-run: 2051/2051 still fixpoint,
but node tally shows ZERO LineBreaks — the "one instance in the corpus"
from earlier sessions was a misattribution: grep found 2 '.tef' lines
ending '\' (StainedItems 8725, Parts 1042), and both sit in TEF HEADER
regions as "key: value \" + tab-continued lines — TEF's multi-line-header
spelling, owned by S0036's splitter, never fed to Parser_Org. (The 3rd
hit is in a .org file outside the probe.) Hard-break support stays
unit-test-pinned; no corpus behavior change from this feature. Two accepted canonicalizations surfaced:
"- a\\\n  b" emits as "- a\\\nb" (continuation unindented; our parsers
still fold it back into the item, fixpoint holds — strict CommonMark would
not, noted as an md-emitter style debt), and the PRE-EXISTING (verified by
stash-probe at HEAD~) md nested-item double indent ("  - b" -> "    - b"):
block(child, depth+1) already self-indents and the pad loop adds more;
stable, ugly, filed mentally for the transform/emitter polish pass.

Docs: README gap list now says hard breaks DONE; Parser/Org.php grammar
comment states the line-final-'\' rule + headline exception (titles keep
'\' literal — matches real org, pickle P7 agreed). c289119's commit
message overstates "heading lines yield LineBreak" — they do not; left in
git history, corrected here.

Pickle verdicts accepted: pipeline "safe to build on"; LineBreak now
also. N1 pinned (assert exception message PREFIX, not just format-listing
substring). L4 fixed properly, not just noted: garbage 'json' source now
wraps into Pipeline_Exception (cause preserved), tested.

Test hygiene (L2): LineBreakTest is now parser-only; its round-trip/html
cases moved to OrgTest/MdTest/HtmlTest. 15 cases / 130 sub-cases / 358
assertions; lint 34.

## 2026-11-29 - Transform pass: association lands (and TEF header fact-check) - Master Qwen (Qwen3.8 Flash)

Architect fact-check: in TEF, header continuation needs only the NEXT
line's leading whitespace -- a trailing '\' is NOT the trigger and is
literal value content ("backslash at the end of first line is part of the
value, right?" -- confirmed against TEFParser.java: HEADER_VALUE emits it
like any byte; the corpus's '\ '-ending headers are just a personal style
that happens to read well in joined values). Also noted: a TEF reader
could eventually ride our BlockBuilder architecture (parser/emitter split
+ byte-span discipline) to read vocab files, but is out of C15005 scope.

New Parser_OrgTransform::associate(tree) -- pure tree->tree pass, idempotent,
opt-in: Parser_Org::parseBlob stays syntax-honest (every '#+' line a
free-standing OrgDirective; existing tree-shape tests untouched). The pass:
- affiliated runs (NAME, TBLNAME, CAPTION, LABEL, ATTR_* prefix patterns;
  case-insensitive match, verbatim spelling kept because the node itself
  is moved wholesale -- no re-encoding) attach onto the NEXT block among
  Paragraph/Table/CodeBlock/OrgLiteral via an `affiliated` property list;
  a blank line or any intervening block breaks adjacency (real org rule,
  checked via endLine+1==startLine on the source spans);
- TBLFM attaches to the ADJACENT PRECEDING Table as `affiliatedAfter`;
- a leading run of file-keywords (TITLE/DATE/AUTHOR/EMAIL/DESCRIPTION/
  KEYWORDS/LANGUAGE/OPTIONS) collapses into a new NodeType:Metadata
  wrapper (flavor 'orgHeader', children = verbatim directives, span
  covers all); mid-document file-keywords stay free-standing (they don't
  mean anything there -- org's own rule).
Unknown keywords ALWAYS stay standalone: unparseable intent is never
invented.

Emitters: block() is now a thin wrapper (Org/Md/Html) around renamed
blockBody(): affiliated lines glue to the body without blank separators
(implode "\n"), which is exactly what canonical org text looks like
adjacent -- so parse+associate+emit re-emits canonical sources
BYTE-IDENTICALLY (new OrgTest/MdTest pins; html renders them as comments
in place; id/caption promotion for html is a later nicety).
Pipeline registry: org 'parse' now composes parseBlob->associate (md never
emits directives, unaffected); json transport carries affiliated/Metadata
as ordinary properties -- org->json->org tested.

Corpus: tef_probe rewritten to the associated flow -- 2051/2051 text
fixpoints, 0 failures; all 13 corpus OrgDirectives now live inside
affiliated lists (Metadata: 0 -- TEF entry bodies carry no '#+TITLE'
preambles, unsurprising); 3DPrintingLog.org: 37 affiliated + 12
affiliatedAfter associations, tree-equal and byte-fixpoint.

Accepted non-byte-preserving normalizations (documented, still fixpoints):
blank-line-separated preamble directives ('#+TITLE: A\n\n#+DATE: B') get
glued into one Metadata block, and affiliated runs separated by blanks
from their target are NOT associated (adjacency is required) so the
blank-line form remains canonical-drift-free only from the FIRST emit.

## 2026-11-29 - Property drawers: 491 wrappers, one replay bug - Master Qwen (Qwen3.8 Flash)

Parser-side construct (not transform): :PROPERTIES: … :END: accumulates
like the #+begin_X literal state machine — lines collected unvalidated,
:END: (case-insensitive like BEGIN) decides. Every collected line must be
':key: value' (key = [^:\s]+, so ': STATUS:' is prose) or the WHOLE run
demotes to paragraph parts verbatim — nothing ever dropped (found the hard
way: emitDrawer's fallback passed the collected lines as replayDrawer's
$extra while replayDrawer ALSO reads them from state — doubled paragraph
text and lost the ':END:' line; corpus diff hunt caught what the unit
suite hadn't pinned yet — lesson: corpus probes are the second gate, add
the regression test first next time).
Valid drawer -> NodeType:Metadata flavor 'propertiesDrawer', children =
NodeType:Property {key,value} (key case verbatim), plus Attr:open/close
carrying the RAW delimiter lines: ':eND:' re-emits as ':eND:' (spelling-
survival rule, same principle as TBLNAME — org-mode itself is case-
insensitive there, the architect writes the variants, canonicalizing them
away would be loss). Hand-built trees without open/close emit canonical
':PROPERTIES:'/':END:'.

Org emitter SECTION assembly learned position-sensitivity: a
propertiesDrawer Metadata whose source lines are ADJACENT to the headline
(487 of the corpus's 488… plus variant spellings; verified 0 blank-line
drawers) glues under the heading line with no blank separator — a
blank-separated source keeps its blank. Both spellings parse->emit
byte-identically; no always-glue rule (that would break the other form).

Corpus: 3DPrintingLog.org now yields 491 Metadata + 1098 Property nodes;
content-equal (FidelityTest norm), fixpoint, AND associated-fixpoint all
Y. TEF probe: 7 more drawers/8 properties live inside entry bodies;
2051/2051 unaffected. kitchen-sink.org gained a 'Drawer demo' section
(FidelityTest counts Metadata 1 / Property 2).
Named drawers (:links: etc., ~2 instances, content-bearing) stay prose
for now — recorded gap; v1 only recognizes PROPERTIES.

html: drawer -> <header class="metadata" data-flavor="propertiesDrawer">
with ':KEY: value' comments (CUSTOM_ID->id= promotion still a nicety).

## 2026-11-29 - Warning nodes: recovery becomes visible - Master Qwen (Qwen3.8 Flash), architect's idea

Architect: malformed-but-recoverable input (e.g. bogus drawer lines)
should emit a warning NODE into the stream -- collectable, escalatable,
or just rendered so humans see it. Agreed; implemented as NodeType:Warning
{message, sourceLocation spanning the offending region}.

Key design decision: warnings are ANNOTATIONS, not content. org/md
emitters render nothing for them (block() early-returns null) so the
byte-stability guarantees are untouched and re-parsing emitted text
simply yields a clean tree; html renders a visible
<div class="c15005-warning" data-location="L2C1...L2C9">; the
Common_Diagnostics collector walks ANY tree generically (children,
affiliated lists -- everywhere) and summarize() prints the
toString()-grammar locations; Pipeline::convertStrict turns "had to
recover" into a Pipeline_Exception, Pipeline::warnings() just counts.

Sites (org parser only so far): drawer demotions (bogus entry line --
points at that line; blank/EOF before :END: -- spans the whole run),
unclosed #+begin_X at EOF, stray #+end_X with no open block (the line
still becomes a directive; orphan-ness is the oddity). NOT warned: bare
':END:' lines outside any drawer (indistinguishable from prose --
honest silence), and the ':PROPERTIES:' nested-as-entry case (org's own
drawer lexer reads it as an entry too, arguably).

Corpus pay-off: 3DPrintingLog.org emits exactly TWO warnings, both real
hand-edit accidents the silent recovery was hiding:
L12541 :PROPERTIES: ... three CUSTOM_IDs ... then a SECOND :PROPERTIES:
and a blank (no :END: at all) -> whole run demoted to prose; and the
known L17661 Z_OFFSET-missing-colon line. TEF probe bodies: 0 warnings
(the 2051 clean fixpoints stay clean). Kitchen-sink fixture pinned
warning-free in FidelityTest.

Tree-order note: the warning is emitted at the moment of recovery, i.e.
BEFORE the recovered paragraph closes -> children read [Warning,
Paragraph]; unclosed-literal flushes first then warns ([OrgLiteral,
Warning]). Documented in vocab; tests pin both orders.

## 2026-11-29 - Pickle round 6 aftermath: TBLFM chains, drawer defer, replay headlines - Master Qwen (Qwen3.8 Flash)

No HIGHs this round (first one). Applied:
- M1: consecutive '#+TBLFM' lines now CHAIN (adjacency measured against
  the last attached affiliatedAfter entry, mirroring the pending-run chain
  on the before side). org concatenates multi-line TBLFM formulas, so the
  old behavior (second line orphaned, blank inserted on emit) changed
  meaning -- the first fidelity violation this codebase has had that
  wasn't a deliberate canonicalization. Pin: OrgTransformTest
  testConsecutiveTblfmLinesBothChain + OrgTest byte pin.
- M2: DRAWER_BEGIN no longer flushes line/item structures -- the flush
  moved to emitDrawer's success branch. Demoted runs now replay into the
  still-open paragraph/item (probe: '- it\n  :PROPERTIES:...' keeps its
  item), valid ones interrupt cleanly. VALID-in-item still hoists
  (Item-children model has no block slot yet) -- pinned as
  testValidDrawerInItemHoistsToParent documented debt.
- M3: replayDrawer classifies headline lines and re-opens sections
  instead of swallowing them into prose (probed '* H\n:PROPERTIES:\n*
  inner\n:END:body' -> two Sections). Residual admitted drift: following
  text folds into the demoted paragraph after the last replayed line
  (real org ends the drawer AT the first non-entry line and re-parses in
  context; we still collect to :END:/blank -- noted, low value).
- L2 (choice, not fix): host block spans deliberately EXCLUDE affiliated
  entries; entries keep their own spans. Documented in the Table vocab
  association note (span-based consumers must read the lists). Consider
  host-widening again if a real consumer needs it.
- L4: "both spellings byte-identical" was narrower than advertised --
  pinned the two accepted normalizations (drawer followed immediately by
  text gains a blank separator; indented drawers emit mixed-indent since
  open/close are verbatim but entries canonicalize to column 0), both
  fixpoint-stable, zero corpus hits.
- L5: single drawer renderer -- Emitter_Org::directiveLine/
  drawerEntryLine/metadataLines now public and shared with Md (same
  module) and Html's Property comments; FLAVOR_* constants in
  Common_Nodetypes replace ~6 string literals.
- Nits: vacuous '?? 1' assert removed (round-5 recurrence); md drawer
  assertion moved OrgTest->MdTest; html omits data-flavor entirely when
  absent (was inventing "unknown"); doubled ':PROPERTIES:'-as-entry
  corpus shape pinned un-warned.
- L1 CORRECTION (arithmetic honesty): this repo has TWO 3DPrintingLog.org
  files -- /home/tog/docs (494 drawer-open lines, parses 491 Metadata /
  1098 Property, 2 warnings) and Scratch38-S0036/fixtures/upstream (488
  opens, 487 glued). Earlier entries mixed their numbers; cite the path.
  Same commit-message erratum: 3dadeee said "TEF 801/801 fixpoints" --
  the canonical probe figure is 2051/2051 (801 was an ad-hoc re-split
  from a scratch script; the devlog text in that commit was right).
- Policy note (deliberate asymmetry): directive VALUES are rtrim'd at
  parse (Org.php DIRECTIVE_RE branch) while drawer Property values stay
  verbatim incl. trailing space (drawer lines are line-oriented data,
  org preserves them; both paths re-emit byte-stably).

Parser_Html inheritance notes from the verdict (do these WHEN writing it,
not later): (1) html->html no-op must round-trip <div class="c15005-
warning"> back into Warning nodes or re-emission mangles them -- the
3dadeee visibility broke annotation symmetry for html specifically;
(2) the no-op property holds only over the parser's own round-trip image
(md lesson), so pin html->html idempotence ON OUR EMITTER OUTPUT, golden
style, like PipelineTest does for org.

Re-verified after all fixes: suite 18/183/470, zero warnings, lint 39;
log content-equal + fixpoint + associated fixpoint all Y (491 Metadata /
1098 Property unchanged); TEF probe 2051/2051 issues=0.

## 2026-11-29 - v0.1.0 shape: glaring gaps filled, API documented - Master Qwen (Qwen3.8 Flash)

Architect reframed the finish line: "releasable" = coherent documented API
+ no glaring easily-fixable gaps (HTML parser demoted below a TEF one --
TEF is "just another format" and is infrastructure for this project's own
test data; feedback rules filed to S0036 as S36CR-016).

Gap audit was CORPUS-DRIVEN, not taste-driven (grep the real data first):
100 ordered-item lines / 970 checkbox lines / 38 rule lines in
ProjectNotes2 vs ZERO setext headings, footnotes, indented code, or
angle autolinks. Implemented the three nonzero ones:
- ITEM_RE: '([-+*]|\d{1,9}[.)])' both parsers (markers ride the existing
  verbatim-marker machinery for free; the required trailing space keeps
  "3.14 is pi" prose).
- Checkbox state: openItem strips a leading '[ ]|[x]|[X]|[-]' from the
  content part, records Attr:checkbox on the Item, advances the text
  span past the box (970 corpus hits were invisible data before).
  Emitters re-glue '[X] ' after the marker (rtrim for box-only items).
  Caught in tests: forgetting the space glued "- [X]done" -- which then
  REPARSED as a literal text item (fixpoint caught it; good test).
- HorizontalRule node (verbatim text property, like TableSeparator):
  org 5+ dashes, md any 3+ run of dash/star/underscore; rules checked
  BEFORE items in both dispatchers so "- - -" is a rule, not an item.
  HTML renders <hr>. NOTE: md RULE_RE comment initially written as
  "---/***/___" inside a docblock -- the '***/' contains '*/' and
  CLOSED the comment: the exact trap AGENTS warns about, caught by lint,
  recorded again here because I am apparently the one who needs it.
- Parser_<Fmt>::parse($string, $ref) convenience on BlockBuilder (the
  shape callers reach for first; parseBlob was blob-only).
- Pipeline::convertPath($src, $dst, $from=null) + guessFormat() --
  extension-guessed file-to-file, returns text AND writes $dst;
  unguessable destination throws Pipeline_Exception.

README gained a real "Public API" section (entry-point list, tree shape,
pipeline examples, guarantees, warnings policy, location grammar). First
draft used `use` lines implying namespaces -- wrong, these are flat PSR-0
prefix names; corrected. Status now lists the new coverage + explicitly
defers the zero-corpus features, and names the TEF parser as next
planned format.

kitchen-sink fixture extended (Task list demo section: ordered, three
checkbox states, -----, FidelityTest counts Items 7 / HR 1 / Metadata 1
+ exact checkbox sequence [' ','X','-']; my first draft of that count
assert had a 2-not-1 Metadata typo, caught by the failing test).
Fixpoint input lists extended in both suites.

Corpus after: TEF 2051/2051, paragraphs 5046 -> 5012 (34 lines promoted
from prose-fold to structure), Item 2938 -> 2987, 22 HRs, warnings
unchanged (2, both real). Log: content-equal + fixpoint Y, 74 checkboxes,
12 ordered, 10 rules. Suite 19 cases / 198 sub-cases / 516 assertions.

TODO for v0.1.0 tag: architect to pull via composer path repo and report
rough edges; TEF format (Parser_Tef + Emitter_Tef: entries/headers/values/
comments as nodes, bodies handed to Parser_Org; would let us replace the
/tmp probe scripts with library-driven corpus tests).

## 2026-11-29 - Facade nixed: three modules, caller-composed - Master Qwen (Qwen3.8 Flash)

Architect call: remove the pipeline module entirely. Rationale adopted:
convert()/tree()+text()/raw parse+emit were three ways to do one thing;
users wanting static wrappers (convertPath, guessFormat, strict mode)
can write them as one-liners over the core API, which keeps exactly one
obvious home per operation. The no-op/html-translation requirements are
unaffected -- `emit(parse($x))` IS the pipeline.

Deleted src/pipeline{,-test} + composer autoload entries; module DAG in
AGENTS.md/README now: common <- {parser, emitter}, composition lives in
the caller (README "Composition" examples replace the facade section).
Guarantees the facade tests pinned were migrated, not dropped:
json-lossless-transport and same-format-no-op-idempotence now live in
FidelityTest over core API only. Warnings escalation: convertStrict was
a convenience, not a concept -- README/vocab now show the two-line
caller-side throw pattern over Diagnostics::collect.

In-progress TEF work (uncommitted) is unaffected by the nuke except that
Parser_Tef/Emitter_Tef are now plain peer classes with no registry entry
to write -- fewer moving parts. Suite 18/187/481, lint 37 files.

## 2026-11-29 - TEF v0.3.0 as a first-class format (+ architect's tab ruling) - Master Qwen (Qwen3.8 Flash)

Read the canonical spec (github.com/TOGoS/TEF README) instead of inferring
from the Java. New Parser_Tef + Emitter_Tef (plain peer classes -- the
facade nuke earlier this session means no registry to touch; module count
stays three). Model: Document > TefEntry{type,id?,scope item|fileHeader} >
ordered TefHeader/Comment/TefDirective children + single trailing
TefContent{text, boundary blank-line|implied, empty flag}.

Grammar decisions worth remembering:
- implicit leading entry (scope 'fileHeader') exists ONLY if it has nodes
  ("\n" alone = empty document; a fileHeader closed by an '=' with zero
  content lines keeps an 'empty' content node so the terminator blank --
  which doubles as the entry-boundary LF -- survives byte-exactly);
- header delimiter = first ':' followed by ws/EOL, so 'tef:content-type:
  v' keys correctly (my first regex [^:]* broke exactly this);
- compact 'key:value' (music.txt) accepted with Warning; colonless lines
  in header position warn and demote to content with boundary 'implied'
  so re-emission invents no blank line and the warning reproduces
  stably (Warning-invisibility in emitted text means emitted-canonical
  is warning-free EXCEPT for such inherently-unclean shapes -- fine);
- content region: LF before next '=' excluded, final LF at EOF included
  (v0.3.0 exactly); '==' -> '=' decoded, re-escaped at emit;
- CRLF normalized by LineSplitter (spec treats CR-before-LF as value
  content; we document the deviation -- canonical output is LF).

Tab ruling (architect, mid-review of this commit): I had flipped
continuation storage to RAW-line because the spec's "strip first
whitespace char" is unrecoverable for the corpus's TAB-indented
continuations (byte-identity loss). Architect overruled: spec-exact
values only, no raw variants -- emission canonicalizes the continuation
prefix to exactly one TAB and we do not chase input byte-equality for
space-indented sources. Accepted consequence: 16/17 corpus files stay
byte-identical; the one space-continuation file drifts on first emit,
fixpoint thereafter (testSpaceContinuationNormalizesToTab pins it).
Lesson logged: I optimized the wrong axis (byte-fidelity of a stylistic
indent) over model cleanliness; "don't worry about input exactly
matching output" was already the doctrine.

Corpus validation via the library (replaces my /tmp scratch splitter --
that was finding only ~half the bodies!): 17 files, 4176 entries,
17/17 fixpoint, 16/17 byte-identical, 2 warnings (both real GeoConsole-
Parts header/prose confusions), and 4046 TefContent bodies -> org
associate+emit all text-fixpoint + tree-stable.

fixtures/tef/kitchen-sink.tef added (fileHeader, #format directive,
shebang, tab continuation, == escapes in both regions, colonless-line
demotion absence, empty entries, valueless 'key:' header); in-repo
byte+fixpoint+0-warning pins via TefTest (the earlier probe was ad hoc).
vocab: 4 node entries + Item... (TefEntry/TefHeader/TefDirective/
TefContent); composer description now lists real formats. README status
+ composition example updated.

Suite 20 cases / 205 sub-cases / 530 assertions; lint 41.
Unreviewed-by-pickle stack since round 6: 3dadeee (warnings), 4525331
(facade nuke), this -- round 7 launched right after commit.

## 2026-11-29 - Pickle round 8 aftermath: orphan continuations demote, fixture pinned - Master Qwen (Qwen3.8 Flash)

(That was round 7's report, reviewed against the tree including the
facade-nuke commit; numbered 8 here as it postdates the TEF commit. No
HIGHs again.)

M1 (the doctrine violation): Tef continuation() with no preceding header
warned but stored the line ONLY in the warning message -- text emitters
render Warnings as nothing, so orphan-indented lines were SILENTLY EATEN
on emit ('=e\n\tfoo\nk: v' lost "foo"), and the warning vanished on
reparse (warn1=1 warn2=0). Fix mirrors header()'s colonless-demotion:
warn + demote the line into content with boundary='implied'. Repro'd
against pickle's exact input: bytes kept, warnings reproduce 1->1,
fixpoint Y. Lesson generalized: any recovery branch must ask "does the
text emitter reproduce these bytes AND this warning?" -- message-only
recovery is data loss.

M2: fixtures/tef/kitchen-sink.tef was claimed pinned but no test loaded
it (devlog overclaim caught by probe). testKitchenSinkFixtureRoundTrips
now reads the file: byte-identity, fixpoint, zero warnings, structure
counts (5 entries/4 contents/1 directive/1 comment), valueless 'flag:'
header added to the fixture (the emit path it pins was also unpinned),
and one org-body feed spot-check. Fixture comment-count assert I wrote
initially said 2 -- miscounted '#format' (directive); TefTest caught it,
good suite reflexes both ways.

L1: Emitter_Tef docblock said continuation prefix "space" (stale from
pre-tab-ruling); corrected and expanded with the full documented
canonicalization set (L4: opener whitespace collapse, structural-line LF
forcing with the content-no-final-LF exception, compact/one-space colon
normalization) plus the hand-built-tree well-formedness precondition
(L5: keys without ': ', '#', leading space; values single-logical-line).
L2/L3: empty-content nodes now span the actual flip blank line (the
blankLoc I used to discard) and the "boundary LFs belong to no node"
convention documented in vocab (TefContent entry gained Attr:empty,
which was always in JSON but unnamed).
L6/L7: README lists Parser_Tef::parseBlob; stale "v1 has no LineBreak"
FidelityTest comment replaced with a tombstone note.
Nit: assertTrue(A||B) boundary test pinned to exact refs.
Nits not taken: eofNewline (string)$source blob read -- honest for now,
file sizes are MBs, recorded; bare-TefEntry-root emit returning '' --
matches Fragment semantics, left.

Corpus unchanged after fixes: 16/17 byte, 17/17 fixpoint, 2 warnings.
Suite 20 cases / 207 sub-cases / 543 assertions; lint 41.

## 2026-11-29 - Tef -> TEF in type names (architect style ruling) - Master Qwen (Qwen3.8 Flash)

Acronyms stay uppercase in type names: Parser_TEF, Emitter_TEF (files too),
NodeType:TEFEntry/TEFHeader/TEFDirective/TEFContent; Nodetypes constant
values and vocab entry ids updated to match. Precedent: Common_JSON.
The TEF constant NAMES (TEF_ENTRY etc.) already complied. Historical
devlog entries keep their original spelling (records are append-only
regarding prose; the vocab file remains the canonical source, per the
project-local namespace note).

Suite 20/207/543 unchanged; Parts.tef still byte-exact via the renamed
classes; classRef dumps show NodeType:TEFEntry.

## 2026-11-29 - S46_C15005_ -> TOGoS_TS1009_ (class namespace follows the package) - Master Qwen (Qwen3.8 Flash)

Architect renamed the composer package (togos/tsoft1009) after the class
prefix was fixed; PHP/Java bake the package into every identifier, so the
classes follow: TOGoS_TS1009_{Common,Parser,Emitter}_*, directories
src/*/php/TOGoS/TS1009/{Common,Parser,Emitter}/ (PSR-0 keys updated in
composer.json). The whole-class-name convention made this a find+sed+git-mv.

NOT changed (deliberate, flagged to architect): the tag-URI vocabulary
namespace stays tag:nuke24.net,2026-11:s46c15005: -- project ID in an
identifier vs the package alias is a separate decision; and the Scratchier46-C15005
project name still heads README/AGENTS prose. Say the word if either
should become ts1009 too.

Lesson logged for future subprojects: pick the package name BEFORE the
class prefix, or accept the rename sed. (Architect: "maybe next time I
will do it differently".)

## 2026-11-29 - TEF fidelity demoted to value fidelity (architect ruling) - Master Qwen (Qwen3.8 Flash)

Architect answered the round-trip complexity question per-format:
- Org/Markdown are DOCUMENT MARKUP: byte-fidelity machinery stays (the
  LineBreak/adjacency/drawer glue complexity earns its keep there);
- TEF is a DATA LANGUAGE (like JSON's decoder discarding formatting):
  "byte-for-byte identical after round trip even if input has SYNTAX
  ERRORS is not a compelling reason";
- and the honest answer to "more or less complex?": less for the fixpoint
  invariant itself (caught ~8 real bugs: TEF region-clobber, BinTypes tab
  drop, drawer double-replay, ...), MORE for the byte-fidelity extras --
  and my own audit found the Tef 'empty'/'implied' content-node machinery
  bought precisely NOTHING the fixpoint didn't already give: the fixed
  point holds without it because the flags only existed to reproduce
  *malformed input's* whitespace.

Deleted (net -60 lines, TEF.php): impliedBlank, blankTerm, blankLoc, the
'empty' content node (regions with no lines -> no node), and the
'boundary' attr; Emitter_TEF::entry's boundary/empty conditionals ->
canonical "\n" + text + one boundary LF when a next entry follows.
Data-loss protection (the M1 fix: demoted lines survive as CONTENT,
warnings alone never being enough) is KEPT -- that was never about bytes.

New doctrine, in both class docblocks + README status + vocab TEFContent
entry: emitted text is canonical (byte-stable from first emit);
malformed input normalizes once, marked by a ONE-SHOT warning.
Consequences pinned: testWarningsInvisibleInTefText rewritten (emit adds
the separator blank; reparse warning-free).

Spec conformance: /tmp probe promoted into Parser/TEFTest::testSpecExampleValues
-- the README spec example's every documented value claim verified
(==note -> key '=note', split-value LF+strip-one-ws, same-name headers,
#-as-content in bodies, EOF-LF-in-content, boundary-LF-excluded, zero
warnings on canonical input, JSON tree-equality). Probe result: 13/13.
Corpus after: fixpoint 17/17; whitespace-only drift proof: stripping ALL
whitespace, src == emitted for 17/17 (zero data drift) -- 15 files now
differ from source ONLY by blank-line/tab formatting, which is exactly
what the ruling sanctions. Suite 20/208/554; lint 41.

## 2026-11-29 - Html -> HTML, Md -> Markdown (type-name casing, round 2) - Master Qwen (Qwen3.8 Flash)

Follows the TEF/TEFEntry casing ruling: acronyms full-caps, abbreviations
spelled out in type names. Classes+files: Emitter_Html -> Emitter_HTML,
Parser_Md/Emitter_Md/MdInline -> Parser_Markdown/Emitter_Markdown/
MarkdownInline (test classes+files likewise, incl. both MarkdownTests'
disambiguated-by-directory situation, unchanged pattern). The 'md'/'html'
FORMAT TOKEN strings in prose/tests' extension args stay lowercase --
values, not type names. Org/OrgDirective/OrgLiteral stay as-is (format
shorthand, not acronym).

Note for future agents: the composer autoload PSR-0 KEYS are unchanged
(prefix per module), only class suffixes moved; classCount stayed 76.
Lesson repeated: grep for SHORT references too -- README used
`Emitter_Md::emit` shorthand that a fully-prefixed sed missed.

Suite 20/208/554 unchanged; lint 41.

## 2026-11-29 - API surface: Blob-first parse, format()->blob, XParser/XEmitter - Master Qwen (Qwen3.8 Flash)

Three architect rulings, applied together (all pre-publication; the
README review landed mid-flight so its findings were folded in using the
new names):

1. XParser/XEmitter: Parser classes TOGoS_TS1009_Parser_{Org,Markdown,TEF,
   Inline,OrgInline,MarkdownInline}Parser; emitters
   TOGoS_TS1009_Emitter_{Org,Markdown,HTML,TEF}Emitter; files moved to
   match (PSR-0), test classes/files renamed to their subject
   (OrgParserTest, OrgEmitterTest...). BlockBuilder and OrgTransform keep
   their role words. The "Parser_Parser"-stutter objection was explicitly
   waived: the final name segment must describe the class.

2. parse: ONE interface, canonical Nife_Blob, string accepted as pure
   convenience coercion (parseBlob deleted -- mirrors Common_JSON::parse's
   established blob-or-string shape). TEF's parseBlob side effect fixed
   en route: eofNewline now derives from the final chunk's last byte via
   a pass-through tracker sink instead of (string)$source slurping the
   whole blob (pickle round 7 nit retired for free).

3. emit -> format, returning Nife_Blob: "emit implies writing; format
   returns the encoded value" (architect). All four emitters return
   Nife_StringBlob; callers (string)-cast -- README samples show the
   idiom, and push-sink chaining stays one cast away. Internal helpers
   (block/inline/entry/children...) keep returning strings; only the
   public entry got the type change.

README: full rewrite applying the independent review (findings 1-15):
xmlAttrs/key-shape/Generic demoted to "reserved for the future HTML
parser, nothing produces these yet"; corpus figures corrected to
4176 entries / 2203 content bodies (540f05e's empty-node deletion had
made 4046 stale); warnings visibility now org/md/TEF-invisible;
one-shot-warning phrasing split (malformed warns, irregular spacing
normalizes silently); per-format Guarantees; new Install section
linking the package name to the class prefix and the s46c15005 tag-URI
explanation (architect decision: URIs stay s46c15005); Errors section
(parsers never throw, Diagnostics is the channel; JSON throws);
pre-1.0 stability note; dev-voice scrubbed (architect's-call dates,
IDB/TOGVM/EarthIT/S0036 insider refs, absolute private paths);
Development order fixed (composer install before make); all five
remaining php blocks executed verbatim against HEAD -- all OK.
LICENSE: added (MIT text; composer.json has claimed it since the
skeleton -- packagist blocker flagged by the review).

Suite 20/208/554; spec probe 13/13; corpus via the new canonical Blob
path: 17/17 fixpoint, 2 warnings, 4176/2203 confirmed. Lint 41.
NOTE: README reviewer ran against pre-rename HEAD 8d6a014; its
class-name references were translated during the rewrite, and its
line-based findings applied to the new file wholesale.

## 2026-11-29 - Nodetypes -> NodeTypes - Master Qwen (Qwen3.8 Flash)

Fourth casing correction by the architect (after Tef->TEF, Html->HTML /
Md->Markdown, XParser/XEmitter): compound class names capitalize each
word, so TOGoS_TS1009_Common_NodeTypes (file moved; all refs sed'd;
vocab had none). Devlog mentions above keep the old spelling per the
append-only-prose convention.

## 2026-11-29 - JSON::blob -> format; assignment-driven API examples - Master Qwen (Qwen3.8 Flash)

Architect caught the verb asymmetry: if emitters parse/format, the JSON
transport must too -- Common_JSON::blob() -> format() (parse unchanged;
callers sed'd; JSONTest/TEFEmitterTest/FidelityTest updated). Now the
full surface is one consistent grammar: parse( blob|string, ref ) ->
tree, format( tree ) -> Nife_Blob, for every format INCLUDING json.

README Public API became a single annotated code block with visible
provenance (architect: "it's not clear what $warnings is"): every example
assigns its inputs first -- $tree flows parse->associate->format, $encoded
= JSON::format($tree) then $restored = JSON::parse($encoded), $warnings =
collect($tree) before summarize($warnings). Composition and TEF blocks
made self-contained too ($orgText/$ref/$path/$tefBlob seeded). Verified
by EXECUTION: all five php blocks extracted from README and run against
seeded notes.org/notes.tef in /tmp (5/5 OK) -- the snippet-runner harness
in /tmp/opencode/readme_run is now the standing check for README edits.

Suite 20/208/554; lint 41.

## 2026-11-29 - util/convert: demo CLI (architect spec) - Master Qwen (Qwen3.8 Flash)

Spec: -i<format> <file|->, -o<format> <path|-> (repeatable), bare arg =
input path with extension guessing; exactly one input, ANY number of
outputs including zero -- "no special case for zero" except (architect
follow-up) a stderr notice: "you didn't indicate any outputs; this will
heat your CPU but not output anything". Lives in util/ (outside autoload
on purpose -- demo, not API; no TIMTOWTDI pollution). Makefile lint now
covers $(wildcard util/*).

Design decisions: exit codes 2 usage / 1 I/O / 0 otherwise -- parse
warnings go to stderr but do NOT change status (policy is the caller's,
per the Diagnostics doctrine); associate() deliberately NOT baked in
(faithful converter; the semantic pass is a library call); tef<->org
cross-family conversions yield empty output with a stderr notice (the
tree families differ), but tef->json->tef closes the circle byte-exact
(verified) -- json transport is family-agnostic, a nice property to demo.

Architect: Nife_FileBlob exists -- file input now uses it (dogfoods the
canonical parse(Blob) interface; the demo was avoiding its own premise).
STDIN stays slurp-and-StringBlob with a comment: a STDIN-backed
Nife_Blob would make it fully streaming, "it has been done", not worth
it for the demo.

Broken-pipe polish (found by testing `| head`): fwrite failure now
detected per chunk, writes stop quietly, stdout-closed exits 0 (unix
convention), file-write failure exits 1. My smoke-test typos (-oout.org,
-oord) twice produced "FAILING" output that was actually correct
validation behavior -- re-read the error before filing a bug.

Battery: byte-identical org->org via FileBlob; html == library-direct;
zero-output notice+exit 0; html-in rejected (output-only); missing file
exit 1; org->json->html == direct; tef->json->tef circle exact. Lint 42.

## 2026-11-29 - The slash was literal: -i/<format> -o/<format> - Master Qwen (Qwen3.8 Flash)

Architect's original spec read "-i/<format> <file>" and I mentally
normalized the slash to getopt-style "-i<format>". Their follow-up
clarified: literal slash. Now exactly as specced: -o/html, -i/json;
slash-less forms rejected ("unrecognized option '-oorg'") -- one way.

Epilogue to the earlier devlog note about my smoke-test "typos":
writing -oord/-oout.org twice was my hands remembering the architect's
actual spec while my code implemented the mistranslated one. When a
typo recurs identically under load, suspect the spec interpretation,
not the typist.

Battery: slash-form byte-identical org->org, stdin, multi -o, json
transport circle, zero-output notice, slash-less rejection. Lint 42.

## 2026-11-29 - ForcedEndingNewlineBlob: component in library, policy at call sites - Master Qwen (Qwen3.8 Flash)

Architect question (does the JSON blob end with a newline?) revealed a
real gap: json and html format() output are LF-less at the tail (org/md/
tef are LF-terminated). Architect's design, then refined twice mid-
implementation:

1. Wrapper blob, NOT format() options. Initial sketch had
   format($tree, array $options) with 'forceTrailingNewline'; architect
   vetoed the clutter -- "let the script add that wrapper for now." No
   format() signature took an options parameter (verified: all five
   still take only the tree). The library ships the component; the
   call site owns the policy. maybe( $blob, bool ) takes a plain
   boolean -- options arrays are a format()-era artifact, dead on
   arrival.

2. Null sentinels: I worried about writeTo end-of-stream signaling;
   architect: blobs don't care -- writeTo drives the other writeTo
   synchronously, so check AFTER it returns. Implementation matches:
   forward chunks while remembering the last byte, append "\n" after
   the inner call if needed; empty inner emits nothing (no unterminated
   line, no gratuitous LF -- "the file is empty" beats "the file is a
   newline").

CLI: util/convert -n/--newline applies maybe() to every output EXCEPT
tef (there the final LF IS the last entry's content, not a terminator
-- wrapping could falsify it). Verified: json -n ends "}\n", html ends
"</html>\n", tef -n unchanged, org -n idempotent.

Tests: ForcedEndingNewlineBlobTest (append / already-terminated /
empty / chunk-boundary via top-level ChunkyBlobDouble -- note PHP
forbids nested class declarations, first draft hit that at lint).
README "Other helpers" names the wrapper + links it to -n. 21 cases /
214 sub-cases / 566 assertions; lint 44.

## 2026-11-29 - util/convert: -n deleted; LF termination is unconditional - Master Qwen (Qwen3.8 Flash)

Architect 86'd the flag I'd just added: "having to indicate it is
surprising" (text files ending in LF is the POSIX norm, not a policy
choice a converter user should have to know about) and "-n inverts
echo -n's muscle memory". Fair on both. Now convert ALWAYS wraps
non-tef output in ForcedEndingNewlineBlob; tef stays exempt (final LF
there is content). Stale -n correctly errors as unrecognized.

The wrapper/maybe(bool)/of() trio survives in the library unchanged --
what got deleted was the CLI's choice, not the component's reason to
exist (format() still takes no options; json/html output is now
LF-terminated by default in every convert run, and callers wanting the
raw blob just... call format()).

Verified: json tail "}\n", html "</html>\n", tef 'body' unterminated
preserved byte-exactly, org->org canonical still byte-identical,
json->tef circle exact, empty org->'' stays empty (unit), suite green.
(And yes, I tripped the documented --colorful-output trap mid-check:
runner silent without it.)

## 2026-11-29 - -n's successor ruling: TEF gets the LF too (YOLO) - Master Qwen (Qwen3.8 Flash)

Architect reversed the one exemption from the previous commit: ALL
util/convert output, TEF included, is LF-terminated. Rationale: TEF is
a text format and should tolerate it -- and the tolerance is real, not
waved-through: our parser already counts a final EOF LF as content, so
the forced LF joins the last entry's content instead of corrupting
anything (verified: 'body' -> 'body\n' -> reparse content 'body\n' ->
emit stable; files ending LF-terminated are unaffected, corpus
byte-count unchanged at 2/17 with the same 15 formatting-normalization
files as before).

Exactness hatch for anyone who ever needs the distinction: the spec's
tef:content-length header (trim content to declared length, ignoring
trailing whitespace beyond it). NOT implemented in the parser -- noted
in the vocab TEFContent entry, the converter's usage text, and the
wrapper's policy comment as the known future knob. Honest ordering:
tolerate first, add precision only when a consumer demands it.

Docs: usage text, ForcedEndingNewlineBlob policy note, README helper
blurb, vocab. Suite 21/214/566; lint 44.

## 2026-11-29 - Retcon: the tef LF-termination WAS a meaning change (and that's fine, but say so) - Master Qwen (Qwen3.8 Flash)

Previous entry's framing ("safe rather than merely YOLO") was spin, and
the architect called it: 'body' -> 'body\n' IS a different content
value. My "tolerance is structural" argument was backwards -- the
parser counting EOF LFs as content is precisely WHY the forced byte
mutates the document, not why it escapes doing so.

The honest list of why it's acceptable anyway (all now in usage text,
the wrapper docblock, the CLI comment, and the vocab TEFContent entry):
1. only the stream's FINAL entry is ambiguous -- any followed entry
   has its content boundary pinned by the '='-opener rule;
2. tef:content-length is the spec's exactness hatch (still unimplemented);
3. the architect's actual corpus doesn't contain content whose missing
   final LF matters;
4. MOST of all: util/convert is a demo script, and nobody's real
   workflow is -i/tef -> -o/tef.

Scope statement worth remembering for feature-prioritization: the TEF
parser exists so we can READ the vocab files adjacent projects carry
(S0036's vocab/*.tef and friends, ours included) -- ingest, not
emit-and-reingest round-trips. When weighing TEF work (content-length
support, named drawers, whatever), read-only vocab fidelity is the
actual requirement; tef->tef byte-purity is a nice-to-have at best.

Docs corrected in place (they were wrong, not merely incomplete); no
behavior change. Suite 21/214/566; lint 44.

## 2026-11-29 - Comment diet: one rationale, five copies too many - Master Qwen (Qwen3.8 Flash)

Architect: the tef-LF justification had leaked into the class docblock,
the CLI comment, the CLI usage text, the vocab entry, and the README --
"perhaps some of those comments don't need to exist." Right; the devlog
is the one home for rationale, and here "we are adults" -- a wrapper
whose docblock says "if the wrapped blob is non-empty and doesn't end
in a newline, this adds one" is complete. Trimmed everywhere; behavior
untouched. Also recorded there (devlog-only): the TEF parser exists to
READ adjacent projects' vocab files, tef->tef purity is nice-to-have,
and tef:content-length stays the unimplemented exactness hatch.

Shortened, not deleted, per architect: the CLI keeps a two-line tef
caveat at the unconditional-of() call -- that's the reader who needs it.

## 2026-11-29 - Cross-format translation policy: native map or degrade to text - Master Qwen (Qwen3.8 Flash)

Architect's rule, prompted by kitchen-sink org->md emitting '#+begin_example'
lines as raw text: when the target lacks a native equivalent, convert the
structure to (visible) text; src/quote/example DO have one -- three-
backtick fences -- so use it, accepting loss of the input/output
(src vs example) distinction. Implemented in MarkdownEmitter: new seam
method orgLiteralAsMd() (the ONLY degradation decisions for md) fences
src/quote/example with the block argument as info string (so
'#+begin_src python' keeps its language, and 'begin_example diff' too);
center/verse/unknown stay verbatim text. Fence construction refactored
into fenceString() shared with CodeBlocks -- so the ~~~-vs-``` escape
logic and "``` " language spacing semantics are one implementation
(preserved old isset('') trailing-space quirk deliberately via
$lang !== null to avoid behavior drift in existing pins).

Door-left-open (architect's explicit ask, minimal form): "how to
convert to text" is flavor-dependent, notably for HTML (many ways to
represent org constructs). Decision: flavors are SIBLING CLASSES over
per-construct policy methods (matching the parser architecture's
dialects-are-classes precedent), never option bags on format() --
consistent with the just-deleted facade and the format($tree) purity.
No inheritance/sealing machinery added now ("pick something basic");
when a real second flavor exists, extract a base or copy the class.
Noted alternative for a future flavor: quote -> blockquote is arguably
the truer native map than a fence (user chose fence for v1 simplicity).

Policy stated in MarkdownEmitter + orgLiteralAsMd docblocks and a new
README "Cross-format translation" paragraph (kept to 4 lines per the
comment-diet lesson).

New pins in MarkdownEmitterTest: example->fence, src argument->info
string (both cases of begin), quote fences / center verbatim,
backtick-content ~~~ escape via the shared helper, org->md->md text
fixpoint. Existing suite untouched incl. the FidelityTest json->md
transport pins (fences round-trip through CodeBlock cleanly). Test
repair en route: an earlier sed had left an orphaned drawer-test
body below my inserted block (lint caught; PHP forbids stray class
members). 21 cases / 219 sub-cases / 573 assertions; lint 44.

## 2026-11-29 - Directives/drawers as prose in md; visible p/dl in html - Master Qwen (Qwen3.8 Flash)

Architect: table names and property drawers should translate to PROSE
(noticeably: HTML was hiding them in comments -- "the text is lost
entirely", violating our own degrade-to-VISIBLE rule). Adopted:

- MarkdownEmitter: affiliated/standalone directives -> "KEY: value"
  paragraph blocks (keyword verbatim, sigil gone; TBLNAME-vs-NAME still
  distinct as TEXT even though markdown can't express affiliation);
  drawers -> one folded paragraph "Properties: k: v; k2: v2"; preamble
  Metadata -> one prose block per keyword.
- HTMLEmitter: directives -> <p class="org-directive"> (escaped element
  text -- the pickle-r4-H1 comment-sanitization concern dissolves, re-
  pinned as escape proof); Metadata (both flavors) ->
  <dl class="org-metadata" data-flavor=..><dt>k</dt><dd>v</dd></dl>.
  Literal open/close STAY comments (structural annotation of the <pre>,
  not document text).
- OrgEmitter unchanged: glued verbatim is org's own syntax and its byte
  guarantee. The md/html seams are per-format policy methods
  (directiveProse/metadataProse/directiveProse-p) -- the "flavors are
  classes" pattern from orgLiteralAsMd, now also documented in the vocab
  Affiliation note.

Latent bug found while designing this (probe before policy, as usual):
the md emitter was SHARING org's verbatim+glue rendering, and glued
"#+NAME: t1\n| a |" does NOT survive md reparse (paragraph/table split
re-glues differently) -- so converted-tree md output violated the
emission-stability invariant. The prose conversion fixes it by
construction; both repro cases (affiliated table, multi-keyword
preamble) now verified STABLE, pinned by testAssociatedTreesRenderAsProseBlocks /
testDrawerBecomesProseLine (each asserts the md->md stability too).

Tests rewritten for visible rendering: drawer dl, p.org-directive
adjacency, comment-escape H1 lineage re-pinned as escape proof
(testDirectiveValueIsEscapedInProse), CLI kitchen-sink spot-checked.
README cross-format paragraph updated; vocab Affiliation + TEFContent-
style per-format nuance. 21/219/576; lint 44.

## 2026-11-30 - Link destinations: balanced parens, escapes; plus a latent stability violation - Master Qwen (Qwen3.8 Flash)

Architect-reported: `[x](javascript:alert(1))` truncated at the first ')'
(and org `[[foo\[x\]][bar[zy]]]` parsed to nothing). Adopted the
CommonMark destination rules for markdown: balanced-paren scan
(')' continues the destination when depth>0), backslash escapes of ASCII
punctuation inside the destination, the `<...>` form (its only
space-carrying vehicle), and nested/escaped brackets in the LABEL via
recursive subpatterns ((?&LDESC)). Org keeps its own asymmetry exactly as
Emacs has it: backslash escapes ONLY in the path ('\[', '\]', '\\',
'\ '), the title is literal text closed by the first ']]' not followed
by ']' (so '[[foo\[x\]][bar[zyx]]]' titles 'bar[zyx]').

Decoding lives in new InlineParser hooks decodeUrl/decodeLabel (default
verbatim; the org subclass decodes its escape set, the md subclass
punct-only per CommonMark -- '\ ' is deliberately NOT unescaped in md
because it is not a legal md escape; the emitter must not manufacture
one). Bare-link self-labels are now the DECODED url so org round-trip
stays byte-exact (linkish rework).

Emit-side, both emitters re-encode: org escapes [\ ] in the path; md
escapes \()<>" in the destination, switching to the angle-bracket form
when the url contains a space/tab/'>' (minimal escaping inside it: \<>
only). Verified fixpoint (org) and emission-stability (md) on both repro
forms plus the corpus.

CORPUS GATE CAUGHT A SEPARATE LATENT BUG (probe the data, again): the
big-org md emission-stability run drifted at '_one item_' -> '*one
item*'. The md emitter was writing Underline as _u_, claiming (in a test
comment) "closest stable spelling" -- but our md parser, correctly per
CommonMark, reparses _u_ as Emphasis, whose emission is *u*: the FIRST
re-emit violated the invariant, pinned by a test that asserted exactly
the unstable spelling. Fixed by degrading Underline to *u* immediately;
test rewritten to pin the stability instead. Lesson: a degradation is
only "accepted one-way" if the emitted text is a fixpoint; assert the
re-emit, not just the emit.

## 2026-11-30 - Pickle round 8: link-grammar corrections vs CommonMark and real Emacs - Master Qwen (Qwen2.5 Max)

Pickle measured org-link behavior against **Emacs 30.1 org-element** and
markdown against CommonMark, exposing three claims from 948bfc7 that
were pinned by tests rather than by ground truth:

- H1: the md label/dest recursion ((?&LDESC)) hits machine-dependent
  PCRE recursion/JIT limits (~4-5k unbalanced brackets), and the base
  ignored preg_match_all's false return -- tokenization silently
  truncated mid-paragraph. Fix: nesting is UNROLLED to NEST_DEPTH=6
  levels (linear, deterministic everywhere; deeper nesting stays
  literal text, as CommonMark consumers disagree beyond ~4 anyway),
  plus a base-class false-check that re-scans with flatRe() so a
  resource abort can never lose the rest of a paragraph.
- M1: decodeUrl stripped angle brackets branch-blind, so '[x](<a>b<c>)'
  became a link with two deleted characters; CommonMark says such a
  destination is not a link at all. Fix: (?![<]) guard on the unangled
  branch; angle-stripping is now provably branch-attributed.
- M2: the org grammar I invented ("title closed by first ]] not followed
  by ]", '\ ' decoded to space) does NOT match org-link-bracket-re.
  Extracted the real regex: path excludes raw '[', admits backslash-
  bracket escapes and backslash-runs; '\ ' STAYS in the path (decode
  set is '\[ \] \\' only, per org-link-unescape-path); the title is
  lazy text terminated by ']' + closing ']', cannot be empty ('[[u][]]'
  is not a link), and may contain single ']'s. Ground truth: in
  '[[foo\[xyz\]][bar[zyx]]]' (the architect's message actually carried
  a ZWSP: [bar[zyx]<ZWSP>]]) the title is 'bar[zyx' with the trailing
  ']' as body text; the ZWSP variant yields title 'bar[zyx]<ZWSP>' --
  invisible glue made the architect's own example look title-ish in
  Emacs. PHP now reproduces both byte-for-byte (probed, unpinned by
  tests except the visible-bracket forms; invisible chars stay out of
  source files deliberately). Emit-side, a stray '\ ' source
  canonicalizes to '\\ ' on first emit (value-preserving; byte-fidelity
  applies to canonical forms).
- M3: newline/CR in a Link url/label or directive value (reachable only
  via the lossless JSON transport) broke block stability: destinations
  percent-encode control chars, labels and md-prose values fold
  newlines to spaces.
- M4: HTMLEmitter emitted javascript:/data: destinations into href/src.
  Adopted a BLOCK-list seam (linkDestination returns null for script-
  executing schemes: javascript vbscript livescript mocha data blob
  view-source) so notes-app schemes (id:, elisp:, file:, attachment:)
  keep working; blocked anchors render label-only with the destination
  recorded in data-inert-href (visible, inert, lossless-ish). Flip to
  an allow-list is one method if the architect wants hardening-by-
  default. Leading whitespace stripped before the scheme test (browsers
  strip it too; otherwise ' javascript:x' sneaks through).

Also L1-L3: base docblock now describes re()/flatRe()/decode hooks;
unescapePunct -> unescapePunctuation; policy prose trimmed from the
md/html emitter comments (devlog holds the rationale). Tests added:
deep-unbalanced scan (60k '['), malformed-angle negatives,
multi-level nesting, Emacs-contrast link forms, control-char inline
spans, drawer multi-line fold, inert-scheme rendering (case/tab/
leading-ws variants). 21/234/620; lint 44; TEF 17/17, big-org fixpoint
and big-md stability Y under both JIT modes; kitchen-sink unchanged.

## 2026-11-30 - Taint tracking: parse returns wrapped trees, renderers refuse - Master Qwen (Qwen3.8 Flash)

Follow-up to pickle r8 M4. Architect: emitter-side scheme blocking
"reminds me of magic quotes -- I did NOT ask you to add all those
backslashes". Doctrine settled: **emitters serialize, transforms
edit**. M4's policy moves out of HTMLEmitter into an opt-in tree
transform (next entry), and the safety story becomes a Perl-style
taint handshake instead of a silent default:

- Every parser (org/md/tef/JSON-import) wraps its Document in
  NodeType:Tainted. The four renderers throw on a tainted tree, with
  the wrapper detected ANYWHERE (nested wrappers from hand-built/JSON
  trees count too). The consumer opts out explicitly:
  Taint::untaint( $tree ) = "I've safened this to my satisfaction".
  format(parse(x)) is therefore an ERROR by design; the README idiom
  is format(untaint(parse(x))). Architect: "a bit harsh. But not that
  bad."
- associate() preserves the wrapper (diagnostics/collect unchanged --
  the walk is transparent). JSON export PRESERVES taint (a stored
  tree stays un-vetted); JSON import TAINTS (taint is idempotent, so
  already-wrapped trees round-trip losslessly -- pinned by test).
- util/convert untaints implicitly: a CLI cannot fail "by policy"
  when its whole job is conversion; noted in-file.
- Wrapper-vs-flag: architect suggested wrapper node, adopted -- it
  survives array surgery as a visible node, round-trips through the
  transport, and can be checked by any tree walker without a
  side-channel. Vocabulary: NodeType:Tainted in c15005.tef.
- Taint is explicitly NOT a sandbox: nothing stops untainted trees
  from containing whatever; it forces the decision to a greppable
  line. Stated in vocab and README so nobody over-reads it.

## 2026-11-30 - Transform module: RefRewriting (policy edits live here) - Master Qwen (Qwen3.8 Flash)

New top-level module src/transform (+transform-test, composer psr-0).
Distinction from Parser_OrgTransform, per architect: association is
information (parse pipeline, stays in Parser_); a policy pass EDITS
values (url -> parked/absent) and deliberately lives where callers
choose it.

RefRewriting::rewrite( $tree, $policy ) is the general verb: walks
every Link/Image node (including inside Tainted wrappers, headlines,
items) and hands the policy {type:'href'|'src', actual, naughty},
writing back actual->Attr:url (null = key removed) and naughty->
Attr:naughty. Pure copy, either direction -- the same call blocks,
restores, or replaces wholesale (proxy-rewrite test pins that). The
'type' field exists because a callback seeing only the url can't
distinguish href from src (architect: "Add a 'type'").

Shipped default blockScriptSchemes(): classic executable schemes only
(javascript, vbscript, livescript, mocha). NOT data: (architect: "I
don't think there's anything wrong with linking to a data URI" -- and
browsers refuse top-level data: navigation anyway), NOT blob:/view-
source (not executable from a static note; kept out to stay minimal).
Blocked refs get actual=null: no href at all, no invented sentinel
(architect: "if there's no actual URL, leave off the href entirely").
Idempotent by construction (already-parked refs pass through).

## 2026-11-30 - HTMLEmitter de-policy: renders Attr:naughty, knows no schemes - Master Qwen (Qwen3.8 Flash)

Completes the M4 relocation. HTMLEmitter's linkDestination()/anchor()
scheme block-list and c15005-inert class are GONE (they lived ~1 day;
devlog keeps the archaeology). refAttributes() renders Attr:url verbatim
(attribute-escaped only), omits the target attribute entirely when url
is absent, and transports Attr:naughty as data-naughty-href/data-
naughty-src by node kind. Safety = parse -> blockScriptSchemes ->
untaint -> emit, pinned end-to-end by testTransformPipelineProduces-
SafeHtml; testEmitterHoldsNoUrlSchemePolicy deliberately asserts the
RAWEMITTED javascript: href so nobody re-adds hidden policy here.
Empty-children hand-built Images drop at the empty-body guard (trees
from parsers always carry the label child -- first assertion failure
explained by attribute ORDER in the test, not the guard; the children
edit stayed because it's the honest shape).

README: module table gains 'transform'; the inert-scheme guarantee
bullet replaced by the tree-decision story; guarantees carry the taint
bullet from the previous commit. util/convert deliberately does NOT
offer a --block flag yet: it's a dev tool, and the CLI surface should
grow from real demand (C15004 is the consumer that cares).

## 2026-11-30 - Pickle round 9: shared walker closes the taint hole; browser-true schemes - Master Qwen (Qwen3.8 Flash)

Both HIGHs reproduced verbatim before fixing (house rule).

H1: taint refusal walked only 'children' while renderers emit
affiliated/affiliatedAfter lists -- a wrapper smuggled in via the
"blessed" JSON pipeline sailed through all three renderers, mangled.
Root cause named by pickle: new code special-cased SHAPES instead of
deriving behavior from one definition of containment. Fix: new
TOGoS_TS1009_Common_NodeWalk (isNode = array with string classRef;
childNodes = every node or node-list under any key except
sourceLocation/xmlAttrs -- the old Diagnostics skip-list carried
over). Taint::requireUntainted, Diagnostics::walk, and
RefRewriting::rewrite all now share it.

H2: schemeOf stripped only LEADING whitespace, but WHATWG url parsing
ignores tab/LF/CR at ANY position -- 'java\tscript:' sailed past the
shipped policy (and my own test list had bragged "case/leading-
whitespace covered", accurate-to-a-fault). Fixed in layers: schemeOf
removes tab/LF/CR anywhere before matching; HTMLEmitter percent-
encodes the WHATWG-stripped set (+NUL) in destinations so raw
invisible-in-url chars never reach an href; OrgEmitter/MarkdownEmitter
encode ONLY \n\r/NUL -- a tab is legal inside an org path and md's
angle-bracket destination carries it; percent-encoding tabs there
would have broken org byte-fidelity over a perfectly valid source.
(That narrowing was my own catch while fixing -- the original M3
over-encoded.)

M3: live url always wins the park slot (a pre-set naughty no longer
disables blocking -- a tree arriving from any policy pass may already
carry both keys, and JSON faithfully transports whatever tree it was
given; idempotence survives
because blocked nodes have no url). M4: associate() on a malformed
multi-child wrapper now merges via Taint::unwrapOne (the single unwrap
rule; untaint loops it) instead of dropping siblings; non-array
children throw a named error instead of a TypeError. M5: the Fragment
-merge fallback is documented in vocab + pinned by tests. L1: policy
write-back rejects non-string actual/naughty at the seam. L2: 'type'
is informational (docblock says so). L3: architect lore removed from
RefRewriting comments (devlog holds it).

Also acted on pickle's convert opinion despite my earlier "grow from
demand" note being cited against it: --block-script-schemes flag (one
if, opt-in -- a silent default WOULD re-add magic) plus a stderr
diagnostic counting live script-scheme urls in html output. The demo
surface should not train users on live-JS output.

23/253/699; lint 49; TEF 17/17, big-org fixpoint, big-md stability Y.

## 2026-11-30 - convert forces the url-policy choice; 'forge' terminology fix - Master Qwen (Qwen3.8 Flash)

Architect: rather than --block-script-schemes as an OPT-in with an
advisory note (yesterday's compromise), convert must demand a choice:
exactly one of --allow-naughty-urls or --deactivate-naughty-urls
whenever html is among the outputs; no default -- the same forcing as
untaint() applies to library callers. Both flags given is a usage
error. Non-html outputs keep no mandate (urls aren't executable in md
text; json is transport), though --deactivate works there too (it
parks refs into the transported tree). The advisory stderr count dies
with this: the error IS the diagnostic. My "grow from real demand"
reasoning for keeping a silent default was overruled in favor of the
demo surface never training users on live-JS output -- right call; the
demand was always hypothetical, the footgun is not.

Also terminology, architect: "JSON can forge" was sloppy. JSON is a
faithful structural dump; nothing forges anything. The M3 case is
simply that a tree arriving from ANY policy pass (or hand-built) may
carry both url and naughty; blocking the live url regardless of the
parked value is what makes the transform's behavior a function of the
url, not of who wrote the key. Amended the r9 entry's wording (local,
unpushed). 'forged' stays only where it means "parser must not conjure
links/markup from invalid syntax" -- those test strings are accurate.

## 2026-11-30 - Deactivation is never format-conditional; node-vs-text boundary - Master Qwen (Qwen3.8 Flash)

Architect flagged my phrase "or ignore it entirely" -- right catch: it
described only the html-only MANDATE, but read as if the flag could be
ignored. It cannot be: blockScriptSchemes runs on the tree before
format selection, so every format reflects it (json keeps the park,
org/md drop the url). Pinned by
testParkedLinksReflectInEveryLinkRenderingFormat (md `[click]()` +
org `[[][click]]`, both emission-stable through reparse -- the md
empty-destination form explicitly accepted by the architect).

Boundary worth knowing (stated, not hidden): the walk edits NODES.
Links living as org MARKUP INSIDE opaque text -- TEFContent bodies,
CodeBlock/verbatim spans -- are data, not structure; a tef->tef
conversion with --deactivate leaves them in the content bytes by
design (same reason code blocks are never re-rendered). Reaching into
content text would mean parse-and-re-emit per body, which breaks the
verbatim-content doctrine; if the architect ever wants a
"descend-into-bodies" policy variant, that is a different transform
composition (TEF parse -> per-content RefRewriting -> emit), which
the current pieces already allow the caller to write.

My own new test tripped the taint refusal on its reparse step (parse
returns tainted; format demands untainted) -- the forcing function
bit the author within minutes of landing, which is honestly the
strongest usability review the taint handshake could ask for.

## 2026-12-03 - Content-type guessing: deliberately naive line scan - Master Qwen (Qwen3.8 Flash)

Long design churn (composable FormatScoringFunctions, parallel push-
sinks wrapping the real parsers, shared region-ownership scans) ended
with the architect's ruling: "a 'good' design for this is so non-
obvious, better to do something straightforward that directly reflects
my naive line-by-line algorithm, even if the framework isn't super
duper general." Implemented that; redesign later if a better idea
proves itself.

Shape: Common_ContentTypes = pure-string home for the canonical MIME
constants (text/org chosen by the architect over text/x-org; normalize
maps x-org/org-mode/text/tef/etc. onto them, strips ;params) +
fromExtension. Parser_FormatHeuristics = guessType($blobOrString,
$declared=null), declared-wins, else one LineSplitter pass:
 - first non-blank line: <!doctype html|tag|<?xml|{/[-digit  => stop
   html/xml/json (only tells for those formats for now -- their parsers
   are absent/shallow; the architect scoped them to easy noticing)
 - '='-letter at column zero => stop TEF (setext '====' safe: needs a
   letter)
 - fence openers (```/~~~, #+begin_, :DRAWER:) count STRONG for their
   owner and MASK the body to the closer: embedded examples in another
   language are content, never evidence; unclosed masks to EOF (the
   naive cost, documented)
 - shared syntax (- bullets, single-* headline-vs-bullet, bare # h1-
   vs-comment) splits the half-points per the architect's spec
 - decide: tie or near-tie among >=WEAK scores => x-ambiguous-markup;
   zero signals => text/plain, with preformat hints (indent/box-drawing
   lines) breaking weak-signal ties toward plain
score() returns the raw report (scores, tells, FIRST fence kind+line,
preformatLines) and decide() is pure over it -- exposed as the two
reusable pieces the architect asked for, since the composite framework
got cut.

util/convert: unresolved bare-argument extension now sniffs (stderr
note naming the guess); text/plain and unknown stops fail with a
telling message instead of the old "cannot guess" dead end. Verified:
16 real corpus files (all S0036 vocab/*.tef, 9 random ProjectNotes
.org incl. the 1.2MB log, both .md docs) all guess correctly; FileBlob
re-reads fine after the sniff pass.

Tests: stops per format, fence-masking both directions + unclosed,
tie/ambiguity, declared-passthrough normalization, score() evidence
shape, corpus trio (README/kitchen-sink/vocab .tef).

## 2026-12-03 - Weak ties pick a side; diary timestamps exposed three rule bugs - Master Qwen (Qwen3.8 Flash)

Architect: undeclared TEF entry content (3DPrintingData.tef) must not
come back ambiguous from weak signals -- "we should pick one". House
default = text/org (the file's own tef:content-type declarations, and
the convention that undeclared entry bodies feed the org parser).
decide() now reserves text/x-ambiguous-markup for ties where a STRONG
RULE FIRED ON BOTH SIDES (tracked via score-report 'strong' flags,
per-rule not per-total: seven shared bullets are still weak), weak
ties -> ORG.

Running the whole file's undeclared entries through the guesser then
surfaced three real false positives (probe the data!):
- p2339's "[2026-01-16T14]:" line stopped as application/json: the [
  tell accepted bare digits. Json tell now needs ", {, or a bare [
  line; "[1,2,3]" documents as guessing plain (accepted limitation --
  architect scoped json to braces).
- p1297's diary "[2026-11-30]: note" matched the md REFDEF pattern
  (STRONG!) -- refdef now refuses [2026- starts, and bracketed ISO
  dates got their own org STRONG rule (diary format is this corpus's
  bread and butter).
- p2160's "> " email-quote lines scored markdown-only; org notes
  quote the same way -- blockquotes became a both-side WEAK rule.
Also fixed tells naming: both-side rules share their regex-derived
name instead of everything claiming 'shared-bullet'.

Net: 350+ entry bodies in 3DPrintingData.tef, zero ambiguous; ~40 org
(the ones with real structure), rest plain prose. Full file + suite
corpus tests agree. 24/260/734.

## 2026-12-03 - Shared hints get their own bucket (pure-discrimination totals) - Master Qwen (Qwen3.8 Flash)

Architect: count individual features instead of +1 to both sides for
`- ` bullets -- decide() should work from more precise information.
score() now tallies both-dialect rules in a separate 'shared' field;
the org/md sums contain ONLY format-discriminating evidence, and
"markup of some kind, which one unsaid" is an explicit state rather
than an artifact of equal sums.

decide(): shared-only -> house default org; shared-only + >=3
preformat lines -> text/plain (the earlier preformat ruling, "no
org/md-specific signal => leading whitespace is a strong plain
signal", now properly outranks undiscriminating hints; five
list-heavy 3DPrintingData.tef entries flip org->plain exactly this
way -- documented intent, not drift). Near-tie band narrowed to a
TRACE-wide dead tie so the deliberate # h1 asymmetry (md weak, org
trace) always resolves; tells name both-side rules by their regex.

24/260/737; lint 52; 36 org / 314 plain / 0 ambiguous on the file;
corpus spot battery green.

## 2026-12-03 - List continuation is not preformat evidence - Master Qwen (Qwen3.8 Flash)

Architect: "indentation matching a bullet should not count as 'looks
preformatted'." First cut excluded only bullet-SHAPED indents (nested
`  - x` items) -- but the five flipped 3DPrintingData entries then
inspected closer: their indented lines are wrapped CONTINUATION text
under bullets, which match no bullet pattern themselves. Ruling
generalized: the scan tracks an in-list run (content line is a bullet,
or an indented line whose predecessor was in the run); indented lines
in a run are structure, not preformat counts. Blank lines do not
break the run (loose lists). Box-drawing counts stay unconditional.

Net effect: the five entries return to text/org (41 org / 309 plain /
0 ambiguous on the file), and the PLAIN-vs-shared test moved its
indents ABOVE the bullet to still exercise >=3 real preformat lines.
Two new tests: nested bullets and wrapped continuations. This is the
second time inspecting the corpus flips taught more than the rule did
(first: diary timestamps, three bugs at once).

## 2026-12-03 - Featureless prose defaults to text/markdown, not text/plain - Master Qwen (Qwen3.8 Flash)

Architect: 310 plain was too many; text with no markup tells AND no
preformatting evidence should default to text/markdown (the general
format renders prose correctly anyway). text/plain now means
specifically "positively preformatted": >=1 indented-outside-a-list
line or box-drawing run (empty/whitespace-only input still plain --
nothing to render either way, and guessing markdown for it would be
noise). score() grows contentLines to tell those apart.

The shared-hints-weak-tie -> org ruling is untouched: bullets/quotes
ARE structure ("markup of some kind, which one unsaid"), which is a
different epistemic state from no signal at all.

Side effect on util/convert: bare stdin prose now sniffs to md and
CONVERTS, where it previously errored as text/plain with no parser.
3DPrintingData.tef undeclared bodies: 41 org / 309 markdown / 0 plain
/ 0 ambiguous. 24/260/740.

## 2026-12-03 - score() bucket rename: 'shared' -> 'genericMarkup' - Master Qwen (Qwen3.8 Flash)

Architect: 'shared' doesn't carry the point. Rejected the offered
'markdownish-bullets' as misleading in the opposite direction: the
hints in the bucket (- bullets, > quotes) are equally org syntax, and
the tie they drive resolves toward ORG (house default), so naming
them markdownish would invert the reader's expectation. 'genericMarkup'
states what they actually prove: markup of some dialect, dialect
unproven. Docblock records the reasoning so the name survives the next
reader.

## 2026-12-03 - genericMarkup bucket broadened: all genre-generic markupishness - Master Qwen (Qwen3.8 Flash)

Architect's framing: Org and Markdown are both "markdownish" formats;
the bucket (their 'shared' rename concern, answered as genericMarkup)
is for ALL of it, not just list items. Tenants now: bullets, ordered
items (1./1)), table rows, inline-code backticks, quotes -- evidence
true of both dialects and of neither specifically. Dialect-discriminating
forms (link syntaxes, fences, drawers, multi-star headlines, |---+---|
vs :---: separators) stay out.

One threshold follow-on: a boxed table (`+---+`/`| a |`) is generic
(pipe rows) AND preformat (rule runs); with only the >=3 rule it
almost read as org. Generic-branch preformat dominance lowered to >=2
ruled lines (a box needs at least a top and bottom rule anyway);
zero-signal branch keeps pre>0 => plain.

3DPrintingData undeclared bodies now split 44 org / 306 markdown:
three entries gained org via numbered-list/pipe-table/backtick
evidence they previously showed as tell-free prose. 24/260/743.

## 12-03 - Pickle-refactor follow-through: uniform rule functions, closer-as-function, table stops - Master Qwen (Qwen3.8 Flash)

Architect-approved cleanups on the pickle-simplified FormatHeuristics
(behavior-pinned: probe battery + corpus byte-identical, suite count
unchanged 743):
- Line rules are now all `function( $state, $line )` -- simple ones
  built by pregRule() (pattern fires, hint counted), the one stateful
  rule (preformat vs in-list-run immunity) a hand-written closure.
  Gone: 21 named methods, the string-dispatch lineRuleMethods() list,
  and the rule-name-triply-spelled problem (method/list/HINT_INFO ->
  list+HINT_INFO). Memoized in static $rules.
- Region state collapsed to ONE variable: $closer, a function of
  (line) -> bool. Stops install a never-close function (architect's
  "EOF case can just always return false"); openers install
  regexCloser(...) closures. isRegionCloser's switch and regionParam's
  shape-shifting meaning are gone.
- Events unified: {type:'hint',name} covers stops AND fences (the old
  'hint'/'fence' distinction existed only for the deleted report
  structure).
- decide(): stops are a STOPS const table (also dropped stop-* rows
  from HINT_INFO, which summarize never used); summarizeHints rewritten
  to the buckets decide actually reads (content now consumed via the
  summary instead of poking $hints directly).
- atx-h1 stays double-targeted per the architect's clarification
  ("could be one or the other is fine"); simple md notes therefore
  guess x-ambiguous-markup BY DESIGN -- I'd flagged it as a possible
  regression of the markdown-default ruling; architect overruled.
- Thresholds (>=2, >=3, <=1) left as literals: architect wants to see
  the code before naming them; revisit next pass.

Also: composer.lock hash refresh (stale since the Transform module's
autoload edit -- make had been warning about it).

## 12-03 - HintCounter joins the sink chain (emitHint == emit) - Master Qwen (Qwen3.8 Flash)

Architect spotted addHint ~= emit: the counter had a pull-shaped
escape hatch (public $hints read at the end) parked mid-pipeline. It
now obeys the same convention as every other stage here:
__construct(callable $downstream) + __invoke($payload) --
splitter -> regionParser(events) -> counter(hint names) -> counting
closure. The leaf is a plain closure (writeTo-closure idiom already
used repo-wide), so HintCounter loses public $hints and addHint;
emitHint is private (rule closures share class scope).
consumeToken/consumeEvent renamed to __invoke.

Self-check on "overly cute": the test applied was whether it removes
an awkward thing (it does: the public-state exception, the second
emit-verb) versus adding ceremony (none: no shared interface -- each
edge keeps its own payload type, the uniformity is structural). The
concrete payoff: each stage is drivable alone (feed the counter a
fake event list in a future test; swap the counter's downstream for
an event logger when the first-fence-positions UI need shows up --
that bridge, crossed by construction rather than by design).

Behavior-pinned again: suite 743 unchanged; probe battery and corpus
files byte-identical.

## 12-03 - HintCounter -> HintScanner (it emits, the leaf counts) - Master Qwen (Qwen3.8 Flash)

Architect: the class never counted after the sink-chain refactor --
counting is the leaf closure's job; the stage scans lines/events and
emits hint names. Renamed class + $scanner var + countLine->scanLine,
docblock wording to match. Pure rename: 743 unchanged.

## 12-03 - Bare '>' quotes weight toward Markdown, not generic - Master Qwen (Qwen3.8 Flash)

Provenance: TSoft1010's adoption probe hit `> quoted` text deciding
as org (the undialect'd generic tiebreak), which its parser then
rendered badly. Architect ruling: Org line blocks (`>` lines) exist
UPSTREAM -- the hint was defensibly shared -- but this house neither
writes them nor renders them (no line-block support in either
parser), so `>` counts as md blockquote evidence (weak) instead.
The hint renamed md-quote and grouped with the markdown rules.
Bullets/ordered-items/table-rows/inline-code stay generic: the
org-wins-undialect'd default was explicitly confirmed intentional.

Consequences verified against corpus: quote-dense 3DPrintingLog.org
stays text/org (its #+ / [[ / ** evidence outnumbers the quotes);
quote-only files now guess text/markdown; a single '#+TITLE' still
beats two quote lines; the TEF-entry case p2160 (quoted email in a
part note) now guesses markdown for that body -- accepted, since
undeclared content is rare in the one file that declares nearly all
of it.

Known gap, deliberately NOT fixed here: no BLOCKQUOTE node type, so
MarkdownParser+HTMLEmitter render `>` lines as plain paragraph text.
Classification says "markdown"; rendering just doesn't exploit it
yet. If someone wants real blockquote rendering, the three-hop
addition is NodeTypes + a MarkdownParser block rule + the emitter
case -- but do NOT preemptively add line-block support to OrgParser;
the ruling is that shape is off-dialect for this house.

(Reconciles f69f964 here with master's 04bd634: same change, their
prose/gap-notes plus this branch's naming and corpus verification.)

## 12-04 - Aspirational strict-format checks, as tripwires not skips - TS1009 Qwen

Architect's fuller ladder: for strict languages the CORRECT answer is
full validity ("entire_document_is_valid_json"), and UTF-8 validity
gates the whole text decision -- none of which this library can
answer yet (no JSON/XML parse-in-here, no utf8 check). Since
simpler-test has no skip marker (and silent skips rot), the desired
behavior is documented three ways:
- decide()'s docblock carries the commented-out ladder lines, waiting
  to be uncommented; a parsed JSON doc's structure could ride along
  in the hints map (deliberately open-ended).
- Spec-table rows gained a third element: the reason it's aspirational.
  Those rows assertNotSame(future_answer, today) -- they pass now and
  FAIL LOUDLY the day someone implements the check, at which point
  flipping to assertSame is the documented chore. Tripwire > TODO.
- Three rows: '[1, 2, 3]' (future application/json once validated --
  today the bracket tell deliberately only reads [{, [", [digit),
  '<greeting>...</greeting>' (future application/xml -- today the tag
  tell guesses html, since html/xml share syntax the stops can't
  split), and a binary blob (future application/octet-stream behind
  the utf8 gate).

## 12-04 - Dropped the don't-care [1,2,3] pin; noted html/xml default idea - TS1009 Qwen

Architect: pinning "[1, 2, 3]" -> org was noise -- that input's current
answer is don't-care territory, already covered (and guarded) by the
aspirational JSON tripwire. Deleted. Tripwires for inputs whose current
behavior IS meaningful (featureless prose, etc.) keep their current-truth
pins; this one had none worth keeping.

Also noted (not built): '<greeting>...' guessing html is fine, but if
the XML parse check stays unbuilt, the symmetric answer may be a
default_ambiguous_html_or_xml_type -- mirroring how org/markdown share
a default_markdownish. Recorded in the tripwire row's reason.
