# 0019 - Rewriting a text on demand, and where cheek may come from

Date: 2026-12-04. Status: accepted.

## Context

Brief-driven drafting is the first reason Noon Gun exists (brief, section 2).
A post could be drafted from an idea or as part of a week. Once the draft
existed, the only way to change it was to type. Issue #47 asks for another
version of a text on demand, in a direction, with a dry sense of humour
available, and without weakening rule 1: nothing publishes without approval.

The first long real post of the owner was about people moved to a temporary
settlement. A tool that can be asked for jokes has to know where they do not
belong.

## Decision

### A rewrite is a draft run

A rewrite is opened through `StartDraftRuns` with `request['source'] =
'rewrite'`, like a proposed week and a draft from an idea. The same setup is
needed, the run counts towards the same limits, records provider, model,
prompt version, tokens and cost, and is retried, recovered and stopped by the
same code. A second kind of run with its own limits and its own recovery was
not built.

The note of the run holds the variant, the direction and the line of the
person, which the job needs. It never holds the text. The pillar and the idea
are read from the post when the job runs and are not set on the run, so a
rewrite does not count as a draft made from the idea.

### One text at a time, with its siblings as context

The request has one target channel: that of the text. The texts of the same
post for its other channels go along as data, so that the new version stays
their sibling and does not become their copy. The output schema is unchanged.

### The result is a proposal, never an edit

`StoreRewrite` keeps what came back as a `Rewrite` row next to the variant.
The text, the post and its state are not touched by asking or by the answer.
The person takes the proposal, which settles the row and puts the text in the
field of the editor, where it is saved through `SaveDraft` like any edit, or
keeps their own text. At most one proposal is open for a text; a later one
replaces it.

Only a draft is rewritten. The text is read when the job runs: a text that is
gone, published, no longer part of a draft, or no longer the one the person
was looking at (`based_on`, a SHA-256 of the text) is not rewritten and
nothing is spent. A text edited while the provider answers keeps its
proposal, marked as written from the earlier text.

### Prompt version v4

`DraftRequest` carries an optional `RewriteOrder`. Version `v4` renders it and
is the new default. The sentence each direction sends is in the template, not
in code, so it is versioned with the prompt. `PromptRenderer` reports whether
a version makes anything of a rewrite, by rendering with and without it, and a
rewrite is refused on a version that does not: it would write a new post and
be paid for.

The text as it stands and the sibling texts are printed inside their elements
with `asData()`, and the line of the person on one line with
`asAttribute()`, as examples already are.

### Cheek has a safety catch

- "Cheekier" is a direction a person asks for each time. Nothing makes it a
  default, and a proposed week never asks for it.
- `pillars.serious` marks a pillar whose posts are never given humour. For
  its posts the direction is not offered, the start is refused, the job
  refuses it again in case the mark was set in between, and the template
  writes it plainly whatever is asked. Version `v4` also tells the model to
  write a serious pillar without humour in any draft.
- What "cheekier" means is written in the template: dry, one or two light
  touches, never at the cost of the people in the story or the reader.

### The voice of the interface

Two lines are added under ADR 0018: "Reloading." while a version is written,
and "Second shot. Keep the one that lands." beside the two plain buttons. The
places the voice may stand gain "a line of waiting, and a line beside a
choice between two things that are both fine". Buttons, errors and refusals
keep plain words.

## Alternatives

- **Create a second draft post with the new text.** It reuses
  `CreateDraftFromResult` unchanged, but leaves two posts that say the same in
  the queue, and approving both is the duplicate public post the brief calls
  the worst failure.
- **Write the new text over the old one.** One step less for the person, and
  no way back; it also makes a model the last editor of a text.
- **Rewrite all channels of a post in one call.** Cheaper for a post with many
  channels, but a direction is usually about one text, and the siblings would
  change when nobody asked.
- **A tone dial on the workspace.** A standing level of humour would reach
  every draft, including the ones where it does harm.

## Consequences

- A new table `rewrites` and a new column `pillars.serious`.
- A rewrite uses one of the draft runs of the day and waits while anything
  else is being drafted, because a workspace has one start at a time.
- An instance pinned to `v3` or earlier cannot rewrite until its operator
  moves the prompt version.
- The pages that show how a proposal comes along read only runs that draft
  posts (`DraftRun::draftingPosts()`).
- The guard test that kept `PostVariant` out of the drafting code now allows
  reading one and still forbids creating or writing one there.
- Story material on an idea (#48) builds on this: tell the story once, then
  shape it.
