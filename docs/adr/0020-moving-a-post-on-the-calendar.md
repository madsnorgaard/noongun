# 0020 - Moving a post to another day on the calendar

Date: 2026-12-05. Status: accepted.

## Context

A post was moved by opening it and typing a new time. The calendar already
lays the week out, so issue #51 asks for the obvious thing: pick a post up
and put it down on another day.

Three rules are close by. Nothing publishes without approval (rule 1). All
times are stored in UTC and shown on the clock of the workspace (rule 7).
And ADR 0004 gives a post one firing time with one set of checks on it.

## Decision

### A move changes the day and nothing else

A drop carries a day, not an instant. The server keeps the time of day the
post has on the clock of its workspace and puts it on that day
(`MovePostToDay`). Across a change of the clocks the stored instant shifts
by the hour and the time on the wall stays. A time that does not exist on
the new day, in the hour the clocks skip, becomes the same minute one hour
later, which is what the same typed time would give.

The state never changes. A draft stays a draft, an approved post stays
approved and unscheduled, a scheduled post stays scheduled. There is no way
to approve, schedule or unschedule by dragging.

### The approval is kept

`SchedulePost` has always moved a scheduled post to another time without a
new approval: the approval is a sign-off of the texts, the links and the
images, and those cannot change while the post is approved. A move on the
calendar is the same act with a smaller input, so it keeps the approval
too. Asking for a new approval after every drag would also teach the owner
to approve without reading.

### One road for a firing time

A scheduled post is moved by calling `SchedulePost`, so the checks on a
firing time exist once: every channel can still publish, the time has not
passed, is not more than a year ahead and is not after the access to a
channel ends. A draft and an approved post have a planned time only; for
them the move checks the time and writes it. A refusal comes back with the
sentence the editor gives for the same problem, and the post stays where it
was.

### What can move

A draft with a time, an approved post and a scheduled post. A post that is
being published, is published, has failed or was rejected does not lift. A
failed post is sent again with "Try again" on its page, which is a decision
about a failure and not about a day.

### A move names what the page showed

The request carries the fingerprint of the post that the calendar was given
(`PostPresenter::version()`, the same mark an approval sends back). A post
that was edited or moved in another window is not moved from an old page;
the calendar reloads and says so.

### Dragging is never the only way

HTML drag and drop does not work on a touch screen and is closed to a
keyboard. Every post that can move has a Move button that lists the days of
the view. Both ways send the same request.

## Consequences

- Moving a post costs one request and no visit to the editor.
- The page draws the post on its new day at once and puts it back when the
  server refuses. What the server says is what holds.
- A post can only be moved to a day that is on the page. Moving it to
  another week is done in the month view or in the editor.
- A draft without a time is not on the calendar and cannot be dragged in.
  A tray of unplanned drafts is a later step.
- A draft can no longer be given a time that has passed by moving it. The
  editor still accepts such a time for a draft and refuses it at approval.
