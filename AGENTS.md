# Agent instructions for Scratchier46-C15005

For general instructions
[/home/tog/docs/TSoft40/AGENT-STARTER.md](https://github.com/TOGoS/TSoft40/blob/master/AGENT-STARTER.md)
(if that path is missing locally, fetch the GitHub URL).

## This project

Structured document model: Org/Markdown/TEF parsers, Org/Markdown/HTML/TEF
emitters + JSON tree transport. See
[README.md](./README.md) for the design conventions; they were agreed with
the architect, so treat deviations as questions, not refactors.

Project-specific rules:

- **TDD.** Write the failing unit test first, then the implementation.
- **Keep going; no per-increment review pause needed** (architect's call).
  Every two or three commits, spawn a read-only "Reviewer Pickle" sub-agent
  over the accumulated commits (pinned to SHAs, not the working tree) to hunt
  over-verbosity, over-complexity, convention violations, and bugs; fix its
  findings in a dedicated commit.
- Node data is plain PHP arrays; do not introduce per-node-type classes.
  Behavior lives in static helper classes (all in `Common_*` now — the former
  `doc` module was folded into `common` once the data model went array-first).
- Three format-agnostic source modules: `common`, `parser`, `emitter`.
  `parser` and `emitter` may reference `common` but never each other;
  there is deliberately no facade module — composition is the caller's
  one-liner, so each thing has exactly one obvious home. `common` must
  stay self-contained (dependencies on boring libraries like Nife aside).
- `Parser_OrgTransform::associate` is the only semantic layer: parsers
  emit syntax-honest trees, transforms rewrite them (tree->tree,
  idempotent, information-preserving), emitters render whatever they are
  given. New association rules belong in the transform, never in a
  parser. (Structures whose DELIMITERS define their span -- drawers,
  literal blocks, fences -- are parsed as blocks: that is syntax, not
  the semantic layer.)
- Long-term notes and thoughts for future agents go in `AGENT-DEVLOG.md`
  (free-form, survives history squashing); README's status stays a short
  paragraph — change-by-change detail belongs in commit messages.
- **Descriptive class names** (architect ruling, applied across four
  renames): acronyms stay uppercase (`HTML`, `TEF`, `JSON`), words are not
  abbreviated (`Markdown`, not `Md`), every compound word capitalizes
  fully (`NodeTypes`, not `Nodetypes`), and role-bearing classes end in
  their role (`OrgParser`, `TEFEmitter`) — the package prefix alone is
  not considered descriptive.
- Streaming discipline: invokable stages, downstream stored at construction,
  `null` end-of-input forwarded exactly once after flushing buffers (see
  push-sinks.md).
- Do not push to remotes; the architect pushes.
- **Naming: encode the role, not the concrete type.** Names like
  `$sourceRef` ("the *name* of the source — the source itself would be a
  blob") and `$downstreamSink` communicate what a value is *for*, which no
  type declaration reveals: a string in the role "SQL fragment" and a string
  in the role "literal to be escaped" are completely different things that
  happen to share a PHP type -- that confusion is where injection bugs come
  from. Conversely `$itemsArray` is silly: the container type is obvious
  from static typing or the interpreter, and says nothing about role.
- **Naming casing:** method/property/variable names are lowerCamelCase with
  acronyms folded as words (`xmlHttpRequest`, `eofCount`, `testCrLfSplit...`);
  type names are UpperCamelCase keeping acronym uppercase
  (`TOGoS_TS1009_TOGETLTSVParser`-style, like `XMLHTTPRequest`). The agent's
  model doesn't "see" casing naturally — self-review diffs for this, and
  expect occasional cleanup commits.

## Build

    make            # lint + test (simpler-test via init-test-environment.php)
