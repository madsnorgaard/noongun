# Facebook fixtures for reading metrics

Fixtures for `FacebookAdapter::fetchMetrics()`. Two kinds are kept apart:

- **Recorded from the real API on 2026-11-27** (Graph API `v27.0`, a Page token,
  read-only calls): every file whose name starts with `recorded_`. Ids are replaced by
  made-up ones and no token is in them. See the entry "the first real reads of post
  numbers" in `docs/platform-notes/meta.md`.
- **Still written by hand** from Meta's documentation as reviewed on 2026-11-26: every
  other file. Ids and trace ids are invented.

No value in this folder is, or was ever, a real credential. The `access_token` in the
paging addresses is the text `must-never-be-requested`.

When more real answers have been recorded with
`scripts/spike/facebook/read-metrics.sh`, add them as `recorded_` files (with ids and
tokens swapped for placeholder values) and delete the hand-written file they replace.

## Recorded on 2026-11-27

| File | Holds | What was not kept |
|---|---|---|
| `recorded_post_engagement.json` | The totals of reactions and comments of a post, read with `pages_read_user_content`: two reactions, no comments. There is no `shares` key in it. | Whether `shares` was among the fields of this very call. |
| `recorded_post_new.json` | A new post without engagement, read with `id`, `created_time`, `is_published` and the two totals: both 0, and no `shares` key. | The real time of the post; the one in the file is made up. |
| `recorded_post_shares_only.json` | `GET /{post-id}?fields=shares` for a post nobody shared: the id and nothing else. This is what a Page without `pages_read_user_content` is asked for. | - |
| `recorded_post_insights_without_read_insights.json` | `GET /{post-id}/insights?metric=post_clicks,post_total_media_view_unique&period=lifetime` without `read_insights`: HTTP 200, an empty `data` and a `paging` object. | What `paging` held. The two addresses in the file are made up. |
| `recorded_error_user_content_permission.json` | The refusal of reactions or comments without `pages_read_user_content`: HTTP 400, code 10. | `type`, `fbtrace_id`, and the words after the address at the end of the message, which are replaced by "for details.". |
| `recorded_error_post_not_loadable.json` | What a deleted post answers for any fields: HTTP 400, code 10, "Object does not exist ...", naming `pages_read_engagement`. | The same three things. |

## Written by hand

"Documented" means the shape is shown or described on a page of Meta's
documentation. "Assumed" means it is not, and is how the API is known to
answer.

| File | Holds | Documented | Assumed |
|---|---|---|---|
| `post_engagement.json` | `GET /{post-id}?fields=reactions.summary(total_count).limit(0),comments.filter(stream).summary(true).limit(0),shares` | `reactions.summary.total_count`; `comments.summary` with `total_count` and `order`; `shares` as a struct with `count`. | That `limit(0)` gives an empty `data` next to the summary. `can_comment` inside the summary. That the totals are readable with `pages_read_engagement`. |
| `post_engagement_no_shares.json` | The same for a post nobody shared. | - | That `shares` is left out, not sent as `{"count": 0}`. The adapter reads the absence as zero. |
| `post_engagement_malformed.json` | Numbers that cannot be right: negative, a fraction, a digit string. | - | Invented. It proves that only whole numbers from zero up are kept. |
| `post_insights.json` | `GET /{post-id}/insights?metric=post_clicks,post_total_media_view_unique&period=lifetime` | An entry with `name`, `period`, `values[0].value`, `title`, `description` and `id`; `paging` with `previous` and `next`. | The texts of `title` and `description`. |
| `post_insights_empty.json` | Insights without an entry. | An empty dataset is what a token without `read_insights` gets. | That a Page with fewer than 100 likes gets the same. |
| `post_insights_malformed.json` | Entries the adapter must skip: another period, a value that is a breakdown, no value, a metric that was not asked for. | - | Invented. |
| `error_insights_permission.json` | A permission error on the insights read. | Error 200 is listed for the insights edge. | The message. Whether it is ever sent, since the guide says an empty dataset is. |
| `error_invalid_metric.json` | A metric name that Meta has retired. | Error 100, "(#100) The value must be a valid insights metric". | - |
| `error_post_gone.json` | A post that was deleted on Facebook. | - | All of it: error 100 with subcode 33 and this message. |
| `batch_mixed.json` | A whole answer of the batch endpoint for three posts with insights: one read in full, one gone, one whose insights read was not finished. | The envelope: a list in the order of the requests, each entry with `code`, `headers` (name and value) and `body` as a JSON string; `null` for a request that was not finished. | That a deleted post answers with HTTP 400 inside the batch. |

Errors that are not specific to metrics (rate limit, expired token, service
error, a missing permission) are in the parent folder and are reused. The
other batch answers in the tests are put together from the files above by
`fakeGraphMetrics()` in `tests/Support/facebook.php`, in the same envelope.

## What a first real call must confirm

Each point is an assumption the adapter or its tests rely on. The numbers
refer to "What the documentation does not say" in the platform notes.

| Assumption | Note | Since 2026-11-27 |
|---|---|---|
| The totals of reactions and comments can be read with `pages_read_engagement`. | 5 | **Wrong.** They need `pages_read_user_content`, and the whole read is refused without it. |
| `shares` is absent, not `{"count": 0}`, for a post nobody shared. | 6 | Confirmed. |
| A deleted post answers with error 100 and subcode 33, error 803 or HTTP 404, for that post only. | 3 | Not seen. A deleted post answered with error 10, "Object does not exist ...", for that post only. |
| A Page with fewer than 100 likes gets an empty `data` or an error for insights, and still gets its reactions, comments and shares. | 4 | Open. |
| A token without `read_insights` gets an empty `data` or a permission error for insights, and the post itself can still be read. | - | Confirmed: an empty `data`, HTTP 200. |
| The batch endpoint accepts a version in its path and `appsecret_proof` as a top-level parameter. | 9 | Works in production. |
| The usage header of a read that was turned away is on its entry or on the batch. | 8 | Open. |
| The batch request itself is not counted as a call. | 7 | Open. |
| The insights of a post answer with entries for `post_clicks` and `post_total_media_view_unique` with `read_insights`. | - | Open: not read with the permission yet. |

Two things that would make reading cheaper are tried by the spike script and
are not used by the adapter: the `ids=` form (note 1) and insights nested as a
field of the post (note 2).
