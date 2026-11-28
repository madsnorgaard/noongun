# 0018 - The noon gun voice, noon as a choice and the record of a misfire

Date: 2026-11-28. Status: accepted.

## Context

The product is named after the gun on Signal Hill, which fires at 12:00 and has
a second gun loaded in case the first fails. Issue #36 asks for a small, dry
voice drawn from that, without the tool becoming a toy. `docs/design.md`
already rules that states keep their plain words.

Three of the requested places needed more than a string:

- "At noon" needs a rule for which noon is meant.
- "Days since the last misfire" needs a definition of a misfire and a record of
  it. Until now nothing kept the moment a post failed: the state of a post
  that is sent again and goes out is `published`, and the failure is gone.
- "Nothing on this hill." needs a page. A missing page was the plain page of
  the framework.

## Decision

### Where the voice may stand

Only where nothing is at stake: an empty state, a line of history about
something that went well, the page for a missing address, the label of a choice
nobody has to make. Never in an error, a warning, a control that approves,
schedules, publishes, sends again, rejects or deletes, a confirmation dialog or
the name of a state. One dry line in a place, never two. No contractions, no
emoji, short hyphens only, no exclamation marks.

Every line is in `resources/js/lib/voice.ts` and in the table in
`docs/design.md`. `tests/Feature/VoiceTest.php` holds the two together and
holds each line to the rule.

### Noon

`App\Domain\Scheduling\Noon::next()` gives the next 12:00 on the clock of the
workspace as an instant in UTC: today while it is before noon there, otherwise
tomorrow. At 12:00:00 it is tomorrow. The editor gets it as the `noon` prop, in
the format of the time field.

"At noon" only fills the time field: with 12:00 on the day the field holds, or
with `noon` when the field is empty or that noon has passed. The value then
takes the same road as a typed time: `Workspace::toUtc()` and
`PostPreconditions::assertSensibleTime()`. There is no second way to schedule,
and the choice approves nothing.

### A misfire

A misfire is a round of publishing that ended with the post in the `failed`
state. `Post::finishPublishing()` is the only place a post becomes `failed`,
and it now writes the moment to `posts.failed_at`.

- A post with one text out and one not is `failed`, so it counts.
- A text whose outcome is unknown counts. Nothing confirmed that it went out,
  and a person has to look. The gun may have fired; the record says it was not
  seen to.
- A failure that the automatic retry put right does not count. The post never
  left `publishing`.
- A post that a person sends again keeps its `failed_at`, also when it then
  goes out. A second failure overwrites it with the later moment.
- A post that is returned to draft and deleted takes its record with it.

`App\Domain\Scheduling\Misfires::daysSinceLast()` reads the latest `failed_at`
of the workspace in one query on the index `(workspace_id, failed_at)` and
counts whole calendar days on the clock of the workspace: a failure at 23:50 is
one day ago at 00:00. It returns null for a workspace without one, and the
dashboard then says "No misfire on record." The migration fills `failed_at`
from `updated_at` for posts that are `failed` when it runs. Earlier failures
that were already put right are not known and are not guessed.

### The second gun

The automatic retry of `PublishPostJob` was already shown under a text while
the post is `publishing`. That line now adds "The second gun is loaded." after
the plain sentence. It names no time: the wait is the delay of a queued job and
is stored nowhere. Storing it only to print it was not worth a change to the
publishing job.

### The missing page

`App\Http\NotFoundPage` answers a 404 with the Inertia page `errors/NotFound`
and status 404. A request that asks for JSON, and a route outside the `web`
middleware such as an image, keeps the plain answer. Other statuses are
unchanged.

An address that matches no route never reaches the `web` middleware. For it,
`NotFoundPage` applies `SecurityHeaders` and `HandleAppearance` itself. There
is no session, so the page is the same for everyone and carries no user and no
workspace. A fallback route was tried and dropped: it turns an unmatched POST
into a 405 and a GET on a POST-only route into a 404, and tests rely on both.

## Consequences

- `posts` has a new nullable column and index. `failed_at` is guarded like the
  state: it cannot be set by saving a post.
- The missing page cannot tell whether someone is signed in on an address that
  matches nothing. Its one link goes to the queue, which asks for a sign-in
  when there is none.
- A page that stays open across noon offers a noon that has passed. The server
  refuses it with the plain sentence it already had.
- The retry can run up to four times (`NOONGUN_PUBLISH_MAX_ATTEMPTS`), and each
  wait is called the second gun.
- If the time of the next attempt is wanted in the line, it has to be stored on
  the variant by the job first.
