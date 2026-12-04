# Noon Gun

Every day at 12:00 a cannon on Signal Hill in Cape Town fires. Noon Gun does the
same for social channels: posts go out on schedule, from hardware you control.

Noon Gun is a self-hosted social publishing hub. It drafts posts from a content
brief, holds them for human approval, and publishes them on schedule. See
`docs/BRIEF.md` for scope and milestones, and `docs/adr/` for decisions.

Status: milestone M2 (skeleton). There is a login, a first-run setup and a
workspace, but no channels or posts yet.

## Getting started

You need Docker with the Compose plugin (v2.24 or newer) and bash. Nothing else
runs on the host.

```sh
git clone git@github.com:madsnorgaard/noongun.git
cd noongun
./setup
```

`./setup` builds the image, creates `.env`, installs dependencies, builds the
frontend, starts the containers, waits until they are healthy and runs the
migrations. The first run takes a few minutes. It is safe to run again at any
time, for example after pulling changes.

When it finishes, open <http://localhost:8080>. A fresh instance shows the setup
screen: create the owner account and the workspace (name, timezone, language).
You land on the dashboard, logged in. After that the setup screen is gone and
registration is closed. The setup screen stays closed for as long as a
workspace exists, and the only owner of a workspace cannot delete their
account.

If port 8080 is taken, choose another before the first run:

```sh
NOONGUN_HTTP_PORT=8081 ./setup
```

The app is published on `127.0.0.1` only, so other machines on the network
cannot reach it. To open it to them, set `NOONGUN_HTTP_PORT` in `.env` to an
address and a port, for example `0.0.0.0:8080`, and run `./dev up`. Docker
bypasses host firewalls for published ports, so do this only on a network you
trust.

## Daily commands

```sh
./dev up           # start the stack
./dev down         # stop it (data is kept)
./dev logs app     # follow logs (app, horizon, scheduler, postgres, redis)
./dev shell        # shell in the app container

./dev test         # Pest
./dev lint         # Pint, check only
./dev fix          # Pint, apply fixes
./dev stan         # Larastan
./dev check        # lint, stan and test
./dev migrations   # migrations forwards, backwards and forwards (test database)
./dev smoke        # open the main pages in a browser (see "Browser smoke run")

./dev artisan ...  # any artisan command
./dev composer ... # any composer command
./dev npm ...      # any npm command
./dev build        # build frontend assets once
./dev vite         # Vite dev server with hot reload
```

Run `./dev help` for the full list.

## How it runs

`docker-compose.yml` defines five services:

| Service | Purpose |
|---|---|
| `app` | FrankenPHP serving Laravel on container port 8080 |
| `horizon` | Queue workers (Laravel Horizon) |
| `scheduler` | Laravel scheduler (`schedule:work`) |
| `postgres` | PostgreSQL, only reachable inside the compose network |
| `redis` | Redis for cache, sessions and queues, only reachable inside the compose network |

`app`, `horizon` and `scheduler` use the same image; only the command differs.
All three mount the `media` volume, which holds the images on posts.
`compose.override.yml` is picked up automatically in development: it builds the
`dev` image target and mounts the source code. To run the production image
without the override:

```sh
docker compose -f docker-compose.yml up -d --build
```

The health endpoint `/up` returns 200 only when PostgreSQL and Redis respond.

## Publishing

Nothing is published without a human approval. A post goes
`draft -> approved -> scheduled -> publishing -> published` (or `failed`), and
only a signed-in owner or editor can approve it. See
`docs/adr/0009-post-state-machine.md`.

The `scheduler` container runs two commands:

| Command | Runs | What it does |
|---|---|---|
| `noongun:dispatch-due-posts` | every minute | Finds scheduled posts whose time has come, claims each one and queues a `PublishPostJob` for it. A post is claimed once, however often the command runs. |
| `noongun:recover-stuck-posts` | every five minutes | Finds posts that have been in the publishing state with no sign of life from their job, and settles them: published if every variant is out, otherwise failed. It never sends anything. |

Both can be run by hand, for example `./dev artisan noongun:dispatch-due-posts`.

`PublishPostJob` runs in the `horizon` container. It sends each variant of
the post once, under a lock for that variant, and never sends a variant that
already has an id from its platform. It tries again by itself only when the
platform certainly made no post: it refused the call because of a rate limit,
or the connection to it was never made. It then waits as set in
`NOONGUN_PUBLISH_BACKOFF`. Every other error fails the post at once,
including a timeout or a server error after the request was sent, because
the post may be public by then. A failed post is only sent again when a
person chooses to retry it, and then only the variants that are still missing
are sent.

Four things to know when operating it:

- **Never retry a `PublishPostJob` by hand** with `queue:retry` or the retry
  button in Horizon. A job that failed may have reached the platform, and the
  way to send a post again is the retry button on the post, which a person
  presses after looking at the channel. If someone does retry the job, nothing
  happens: every run of the job takes a numbered step on the post row in the
  database, each step is given out once, and a job whose step is taken does
  nothing. Failed publishing jobs can be removed with `queue:flush` or
  `queue:forget`.
- The cache store holds the publishing locks, so it must be shared by all
  workers. Keep `CACHE_STORE=redis` (or `database`). With `array`, `file` or
  `null` the scheduler commands and the job refuse to run and say why, and
  nothing is published until the store is changed.
- `REDIS_QUEUE_RETRY_AFTER` (and `DB_QUEUE_RETRY_AFTER` for the database
  queue) must be greater than the longest time limit of a publishing job,
  which is `NOONGUN_PUBLISH_TIMEOUT` x `NOONGUN_PUBLISH_CALLS_PER_JOB` + 15
  seconds, and of a drafting job (see "Proposing a week"). The defaults are
  300 against 105 for publishing and 255 for drafting. If it is lower, the
  queue hands a job that is still running to a second worker; that copy does
  nothing, but it is listed as a failed job.
- If a worker dies in the middle of a platform call, or the platform does
  not answer, the post may be public without the app knowing. The variant is
  marked for that before the call is made, and the post ends as failed with
  a text that says to check the channel. Look at the channel before you retry
  the post, or it can appear twice. Such a post cannot be deleted, and the
  channel in doubt cannot be removed from it.

### Queue, calendar and editor

- **Queue** (`/queue`) is the working list: drafts that wait for approval,
  then approved and scheduled posts in time order, then posts that failed.
  A draft can be approved or rejected right there, one at a time or as a
  selection that you tick yourself. Nothing is ever ticked for you. Published
  and rejected posts are under History.
- **Calendar** (`/calendar`) shows a week or a month in the timezone of the
  workspace. A draft or an approved post with a planned time is drawn with a
  dashed outline: it is a plan and does not go out until it is scheduled.
  A draft with a time, an approved post and a scheduled post can be moved to
  another day: drag it there, or use its Move button, which works from the
  keyboard and on a phone. The post keeps its time of day and its state. A
  scheduled post stays scheduled and approved, and a draft is never approved
  by being moved. A day on which that time has passed, or lies after the end
  of the access to a channel, refuses the post with the reason, and the post
  stays where it was (ADR 0020).
- **Editor** (`/posts/{id}`) is where a post is written: one text per channel,
  an optional link and an optional planned time. Each channel is a column with
  its own count against the limit of its platform. The columns stand next to
  each other on a wide screen and under each other on a narrow one. A channel
  you add starts from the first text, and "Copy text from" brings the text of
  another column in at any time; each text is then changed by itself. One
  approval covers every text of the post, and they fire together. The page
  says what stands in the way of approval, per channel.

Times are entered and shown on the clock of the workspace and stored in UTC.

A post can only be edited while it is a draft. To change an approved or
scheduled post, return it to draft. That removes the approval, and the post
must be approved again. Approving is refused when the post was changed after
the page was opened, so that nobody approves a text they have not read.

Only drafts and rejected posts can be deleted, and only when none of their
texts is on a platform. Everything that is approved or later is kept, because
it is, or is about to become, the record of something public. Deleting a post
in Noon Gun never deletes anything from a platform. See
`docs/adr/0010-post-editing-and-deletion.md`.

Owners and editors write, approve, schedule and delete. Viewers can look.

### Images on posts

A text can carry images. An owner or editor uploads one image at a time; it
then belongs to the workspace and can be put on any text, also on several
texts of one post without a second upload.

In the editor each channel has its own images under its text. Add them with
"Add images", by dropping files on the column, or by pasting an image into
the text. Each image gets a description for that channel, can be moved
earlier or later and can be taken off. "Also add to" and "Add to all
channels" put the same file on other channels without a second upload, and
"Copy from another channel" copies the text, the images or both. A channel
whose platform takes no images says so and offers no upload.

An image on several channels normally needs one description. What is typed
for it in one column is typed in every other column where its description is
still empty or still the same. A column whose description was changed on its
own keeps its own, and "Use this description on all channels" brings them
back in step. The order of the images is kept per channel; "Use this order on
all channels" makes the others follow.

A file is stored the moment it is uploaded, but it is on the post only once
the draft is saved. An upload that is on no saved post is removed after a
day. One file is uploaded at a time for the whole page, and the same file is
not sent twice from one page. The limit for an upload is the limit of this
instance; what a platform takes is held against the stored image, which is
resized and encoded again and is usually much smaller than the file that was
sent. A post with images still needs a text.

What happens to an upload:

- JPEG, PNG and WebP are accepted. What a file is, is read from its content,
  not from its name. SVG, GIF, HEIC and everything else are refused, and so
  is an animated PNG or WebP, because only its first frame would be kept.
- The image is decoded and written again, and only that new file is kept. It
  holds pixels and nothing else: the place a photo was taken, the camera and
  every other piece of metadata are gone, and so is anything hidden in the
  file. A photo is turned upright first.
- It is stored as a JPEG or a PNG, the types both platforms take, and which
  of the two is decided from the picture, not from the file it came as. An
  image with transparency stays a PNG. A screenshot or a drawing stays a
  PNG as long as that is the smaller file, so its text stays sharp. A
  photograph becomes a JPEG, also when it was saved as PNG.
- Colours are converted to sRGB. A photo in a wide colour space (Display P3
  from a phone, Adobe RGB or ProPhoto from a camera) keeps its colours as
  far as sRGB can show them, a CMYK file comes out as the picture it was,
  and the colour profile itself is not kept. This is done by libvips, the
  default image engine; with `NOONGUN_MEDIA_ENGINE=gd` the profile is
  dropped without conversion and such a photo is stored a little duller.
- An image with a longer side above 4096 pixels is scaled down to that.
- A JPEG is stored at quality 90 at most, and at the quality it came with
  when that is lower, so a picture that was already made small for the web
  does not grow.
- The same picture uploaded twice in a workspace is stored once.

Images are private. They are shown to the members of their workspace through
the app, at `/media/{id}`, and there is no address that reaches a file
without signing in. A platform gets an image by upload from the server when
the post is published; it is never given an address to fetch from, so this
works on an instance that only a tailnet can reach.

The images of a text, their order and their descriptions are part of the
post like the text itself. They can only be changed while the post is a
draft, and an approval covers them: approving is refused when an image was
added, removed, moved or described differently after the page was opened.

Before a post can be approved, each text is checked against what its platform
takes: how many images, which types, how large. An image without a
description does not hold a post back, but the page points it out, because a
person who uses a screen reader gets nothing from such an image.

On a platform that shows either pictures or a link preview, the pictures win:
the link of such a text goes out as its last line, and the page says so. The
text with that line must fit the limit of the platform.

What a Facebook Page takes, with the defaults (each is a setting, see
"Environment and secrets"):

| | Facebook Page |
|---|---|
| Types | JPEG and PNG |
| Images on one post | 10 (assumed) |
| Size of one file | 10 MB |
| Description of an image | 1000 characters (assumed) |
| Image and link | The link is the last line of the text. No preview is shown. |

The size of a file is what Meta documents. The number of images and the
length of a description are not documented by Meta: the two figures are
assumptions, and nobody has tried them against Facebook yet. If Facebook
refuses a post that may be over its real limit, the post fails with a
message that says which of the two it may be and names the setting
(`FACEBOOK_MAX_MEDIA_ITEMS` or `FACEBOOK_ALT_TEXT_LENGTH`). The code Facebook
gave is in the application log, in the entry "Publishing a variant failed".
Lower the setting to what Facebook turned out to take. Meta also says that a PNG above 1 MB "may appear pixelated", so
a large photo is better uploaded as JPEG.

Each image goes to Facebook as a photo that is not published, and one call
then creates the post that shows them, in their order. Facebook keeps such a
photo for about a day. A post that waits longer than 20 hours between its
uploads and its publishing, which only happens after a failure, has its
images sent again first. A photo that is uploaded and never used is deleted
by Facebook after that day.

An image that is on no post is deleted a day after that was first noticed, so
an upload that was abandoned does not stay. An image that is on a post is
never deleted, and a published post keeps its images for as long as it
exists.

#### Images on LinkedIn

A LinkedIn text takes up to 20 images, as JPEG or PNG, each of fewer than
36,152,320 pixels, with a description of up to 4086 characters. LinkedIn
documents no size in bytes, so Noon Gun holds no image back for its size:
when LinkedIn finds a file too large, the post fails with a message that
names the image and says to put a smaller copy on. Set
`LINKEDIN_MAX_IMAGE_BYTES` to refuse large images before approval instead.

- A LinkedIn post shows images or a link card, never both. With images the
  link goes out as the last line of the text, and the title and description
  typed for the card are not sent.
- A link card has no picture. LinkedIn would take one, but an image on a
  text is always shown as an image, and there is no way yet to say "this one
  is the picture of the card". See
  `docs/adr/0015-linkedin-publishing-without-idempotency.md`.
- Each image is sent to LinkedIn before the post is created. LinkedIn names
  the address the file goes to. Noon Gun sends the file and the access token
  there only when it is a plain HTTPS address on a host in
  `LINKEDIN_UPLOAD_HOSTS`, and fails the post otherwise.
- LinkedIn allows 150 calls a day for one member. A text post is one call.
  An image costs two more, so a post with four images is nine calls and a
  post with twenty is 41. Noon Gun does not count the calls. When LinkedIn
  turns one away, the post waits and is tried again like after any rate
  limit, and what was already sent is not sent again.
- Noon Gun cannot ask LinkedIn whether it has finished with an image: the
  permission a personal profile gives does not allow it. The post is created
  straight after the upload. When LinkedIn refuses it and says an image is
  not ready, the post waits and is tried again, as after a rate limit.
- An image that was sent to LinkedIn is used for later attempts for a day
  (`LINKEDIN_IMAGE_LIFETIME`). When LinkedIn says it no longer has an image
  that was sent earlier, the images are sent again and the post is tried
  again. When LinkedIn refuses images that were only just sent, the post
  fails: return it to draft, take the images off and put them on again.

None of this has been run against LinkedIn yet. `docs/platform-notes/linkedin.md`
says what is documented and what is assumed.

The limits, all of them settings (see "Environment and secrets"):

| Limit | Default |
|---|---|
| Size of one file | 20 MB |
| Size of one image | 50 megapixels, 16000 pixels on a side |
| Images of one workspace together | No limit on a self-hosted instance |
| Uploads by one person | 30 a minute |
| Images processed at once | 2 on the instance, 1 for each person |
| Images on one text | 10, or fewer where the platform takes fewer |

See `docs/adr/0017-images-on-posts.md` for the reasons, and "Images, the
media volume and backups" below for what the person who runs the instance
needs to know.

## Brief, pillars and slots

Posts are drafted from what a workspace keeps on these pages.

- **Brief** (`/brief`) holds the title, the brief itself, the voice rules and
  the calls to action. The brief is plain text or markdown and is kept exactly
  as it is typed. Voice rules are lists: one for every channel and one for each
  platform. A new workspace is offered a set of house rules to start from.
  They are put in the form and are not saved until the brief is saved.
- Saving the brief always adds a version. Earlier versions are listed, can be
  read, and are never changed. There is no restore: to go back to an earlier
  version, copy its text into the brief and save it as a new version.
- **Pillars** (`/brief/pillars`) are the themes of the workspace, each with a
  number of posts per week. A pillar can be marked as serious, which keeps
  humour out of its posts (see "Rewriting a text of a draft"). Deleting a pillar keeps its ideas and posts and
  leaves them without a pillar. The page says how many before it happens.
- **Slots** (`/brief/slots`) are the preferred posting times of a channel: a
  weekday and a time on the clock of the workspace. A slot stays at the same
  time of day when the clocks change. It proposes a planned time for a draft
  and schedules nothing. Channels that are disconnected or not yet confirmed
  cannot be given slots.
- **Ideas** (`/ideas`) is a list of topics: a title, and optionally a pillar,
  a source and notes. The source is stored as an address and is given to a
  draft as text. Noon Gun never opens it.

Do not put passwords or private data about other people in the brief, an idea
or a pillar. This text is what is sent to the drafting service.

Owners and editors change these pages. Viewers can read them. See
`docs/adr/0011-drafting-contract.md`.

## Drafting with an LLM

Noon Gun can write drafts from the brief of a workspace with a language model.
A generated post is a draft like one you typed: nothing is approved, scheduled
or published until a person does so. Drafting is optional. Without an API key
the rest of the application works as before.

### The provider

Two providers are built in: Anthropic (`anthropic`) and OpenAI (`openai`).
`NOONGUN_DRAFT_PROVIDER` names the one a workspace drafts with until its owner
chooses another, and is `anthropic` unless you change it.

An owner can choose another provider under Settings, Drafting, but only among
those the operator offers. `NOONGUN_DRAFT_PROVIDERS` lists them, comma
separated; the default provider is always offered, and with the variable empty
it is the only one. To offer both:

```
NOONGUN_DRAFT_PROVIDERS=anthropic,openai
```

Offering a provider means that the brief, the voice rules, the pillar and the
idea of a workspace that chooses it are sent to that company. Decide that as
the operator before you list it. When a provider is taken off the list,
workspaces that chose it stop drafting until an owner chooses again; they are
not moved to the default provider, because their content would then go to a
company they did not choose.

A workspace follows `NOONGUN_DRAFT_PROVIDER` only until it is settled on a
provider: when an owner chooses one, when an owner stores a key for the
provider in use, or when its first draft is asked of a provider. From then on
changing `NOONGUN_DRAFT_PROVIDER` does not move it. Its brief has gone to one
company and goes to another only when an owner chooses that, with a
confirmation that says what is sent and who pays. There is no setting to
follow the default again.

Changing the provider opens no new allowance: the daily limits count draft
runs whatever provider wrote them. A draft that was asked for before the
change is not written with the new provider; it fails and says so, and
nothing is spent.

### The key

Drafting needs an API key of the provider in use. Each provider has its own
keys, and a key is only ever used with the provider it was stored for. There
are two places for a key:

- **The instance key** is set by the operator in `.env`: `ANTHROPIC_API_KEY`
  for Anthropic, `OPENAI_API_KEY` for OpenAI. Every workspace that has no key
  of its own for that provider uses it, and the operator's account is billed.
- **A workspace key** is stored by an owner of the workspace under Settings,
  Drafting, for one provider. It goes before the instance key of that
  provider, and the account it belongs to is billed. Removing it puts the
  workspace back on the instance key of that provider. A workspace can hold a
  key for each provider.

The key form refuses a key that looks like the key of another provider (an
Anthropic key pasted under OpenAI, or the reverse), so that it is not sent to
the wrong company.

A workspace key is stored encrypted with `APP_KEY` and is write-only: after it
is saved, the page shows the provider, the last four characters, when it was
stored and whose key drafting uses, and never the key. Editors and viewers see
whether drafting is available and nothing about keys. Each draft run records
whether the instance key or the workspace key paid for it.

Choosing the provider and storing, replacing or removing a key need a recently
confirmed password, like the security settings, so a session that someone else
got hold of cannot swap the key. The page asks for the password first: until
it is confirmed, it shows no key field and no buttons, only **Confirm your
password**, which leads to the password page and back to Settings, Drafting.
Then the form appears and the key is stored when you submit it. Paste the key
only after that, because a provider shows a key once. A confirmation holds for
`AUTH_PASSWORD_TIMEOUT` seconds (three hours unless set otherwise), and the
page says until when. If it runs out while the page is open, you are asked for
the password again and a key you had pasted must be pasted once more: Noon Gun
does not keep a key anywhere while it waits for a password.

To create an Anthropic key, sign in to the Claude Console at
`platform.claude.com`, add credit to the account and create an API key. To
create an OpenAI key, sign in at `platform.openai.com`, add credit and create
a key for a project. Set a spending limit for the account or the project
there: Noon Gun estimates cost, it does not cap what the provider charges.

### Settings

| Variable | Default | Meaning |
|---|---|---|
| `ANTHROPIC_API_KEY` | empty | The instance key for Anthropic. |
| `OPENAI_API_KEY` | empty | The instance key for OpenAI. |
| `NOONGUN_DRAFT_PROVIDER` | `anthropic` | The default provider. Must be listed under `drafting.providers` in `config/noongun.php`. |
| `NOONGUN_DRAFT_PROVIDERS` | empty | The providers an owner may choose from, comma separated. The default provider is always one of them. |
| `NOONGUN_DRAFT_ANTHROPIC_MODEL` | `claude-opus-5-5` | The Anthropic model. |
| `NOONGUN_DRAFT_ANTHROPIC_EFFORT` | empty | How much work the model puts into one answer: `low`, `medium`, `high`, `xhigh` or `max`. Empty leaves it to the default of the model. |
| `NOONGUN_DRAFT_OPENAI_MODEL` | `gpt-6.2-sol` | The OpenAI model. |
| `NOONGUN_DRAFT_OPENAI_EFFORT` | empty | The reasoning effort for OpenAI: `minimal`, `low`, `medium`, `high`, `xhigh` or `max`, as far as the model accepts it. Empty leaves it to the default of the model. |
| `NOONGUN_DRAFT_MAX_TOKENS` | `16000` | Most tokens one answer may use, including the tokens the model spends on thinking. |
| `NOONGUN_DRAFT_TIMEOUT` | `120` | Seconds allowed for one call. |
| `NOONGUN_DRAFT_PROMPT_VERSION` | `v4` | The folder under `resources/prompts/draft/` that holds the prompt. `v4` asks for a text written for each channel, tells the model which examples did well, can rewrite a text in a direction and writes no humour for a serious pillar; `v3`, `v2` and `v1` are kept for the runs that used them. A rewrite cannot be started on a version before `v4`. |
| `NOONGUN_DRAFT_PRICES`, `NOONGUN_DRAFT_PRICE_CURRENCY` | empty, `USD` | The price table for the cost estimate. |
| `NOONGUN_DRAFT_EXAMPLES` | `5` | How many texts the workspace approved are sent with a draft request as examples, for each target channel. `0` sends none. Never more than 10. |
| `NOONGUN_DRAFT_EXAMPLES_MAX_CHARS` | `6000` | The most characters the examples of one target channel hold together. Over that, the texts chosen for how they did are left out first, then the oldest; a text is never cut. `0` sends none. Never more than 40000, also for all channels of one request together. |
| `NOONGUN_DRAFT_EXAMPLES_TOP_SHARE` | `50` | The share of the examples of a channel, in percent, that goes to the approved posts that did best instead of the most recent ones. Rounded down, and one example always stays with the most recent post. `0` takes only the most recent. |
| `NOONGUN_DRAFT_EXAMPLES_TOP_DAYS` | `90` | How many days back a post may have been published to be taken as an example for how it did. `0` takes none that way. Never more than 365. |

### What is sent to the provider

One request is sent for each post. It holds the prompt and the format the
answer must have, and nothing else: no tools, no files, no earlier
conversation. The prompt is built in one place
(`App\Domain\Drafting\PromptRenderer`) from:

- the title and text of the brief, its voice rules and its calls to action;
- the name and description of the pillar and whether it is marked as serious,
  and the title and notes of the idea, when the draft is asked for from one;
- for a rewrite: the text as it stands, the direction, your line, and the
  texts of the same post for its other channels;
- a source address, when one is given. The address is sent as text. Noon Gun
  does not open it, and neither does the model;
- for each target channel its number, its platform and the limits of that
  platform, such as the longest text;
- texts the workspace approved, as examples of its voice and of what has
  already been said: for each target channel `NOONGUN_DRAFT_EXAMPLES` texts
  of that channel, the most recent ones and those that did best (see
  "Examples from approved posts" below). With each text goes the platform,
  the number of the channel when the draft is for that channel too, the name
  of the pillar the post had, and a mark when the text was chosen because it
  did well. `NOONGUN_DRAFT_EXAMPLES=0` sends none;
- a few words about the other posts of the same week, so that the same post
  is not written twice: for each at most 60 characters of the name of its
  pillar, of the title of its idea and of the first line of its text, for at
  most 12 posts. Never a whole text. A draft without a planned time gets no
  such list.

The Drafting settings page names the same parts to the owner who chooses a
provider; a test holds that list against the request.

Never sent: platform tokens, API keys, the names of your Pages and profiles,
the name of the workspace, names or email addresses of users, and anything
that belongs to another workspace. Of an earlier post the text is sent and
nothing else about it: not its link or the card of the link, not who wrote or
approved it, not when, not its address on the platform and no figures: of
how a post did, the provider learns only whether it was marked as one that did
well, never a score or a count. The API
key travels in a request header to the provider and nowhere else. It is not
written to logs, error messages, the queue or the draft run.

What the provider does with a request is set by its own terms. Do not put into
the brief what you would not send to it.

### Examples from approved posts

A draft is written from the brief, and from what you approved before. The
texts you approved most recently go along with each draft request, in the
form you approved them, so that an edit you made before approving is what the
next draft learns from. The model is told that they show your voice and what
has already been said, that it must not repeat their topics, openings or
phrases, and that it must never copy a sentence.

- A text counts when its post carries an approval: approved, scheduled, being
  published, published, or failed on the way to the platform. A draft that
  waits for approval, a rejected post and a post that was returned to draft
  do not count.
- For each channel a draft is for, `NOONGUN_DRAFT_EXAMPLES` texts of that
  channel are taken. Some of them are the posts that did best (see below),
  the rest are the most recent, newest approval first. A channel with fewer
  is topped up with the most recent texts of your other channels on the same
  platform. Nothing is taken from another platform.
- The examples of one channel hold at most `NOONGUN_DRAFT_EXAMPLES_MAX_CHARS`
  characters together, so a draft for two channels has room for both. Over
  that, the texts chosen for how they did are left out first, then the
  oldest. A text is never cut.
- They are chosen when the draft is written, not when it is asked for. The
  drafts of one proposed week therefore do not see each other as examples
  until you approve them. What they do get is the list of the other posts of
  the week described above.
- They go to the provider the workspace drafts with, like the brief.
- Only texts of your own workspace can be chosen.

The pages that start a draft say when examples are sent. The editor says on
a drafted post how many earlier posts it was written with and how many of
them were chosen because they did well; the draft run keeps the numbers of
those posts and no text.

#### Posts that did well

Once Noon Gun reads how your posts do (see "Insights"), some of the examples
are chosen for that:

- Of the examples of a channel, `NOONGUN_DRAFT_EXAMPLES_TOP_SHARE` percent
  (default 50, which is 2 of 5) go to posts that did well. The others stay
  with the most recent posts, and at least one always does, so a draft still
  sees what you said last.
- A post did well when its score on that channel is above the average of
  your approved posts on the same channel, among those published in the last
  `NOONGUN_DRAFT_EXAMPLES_TOP_DAYS` days (default 90). After that a post is no
  longer chosen for how it did, however well it did.
- For this comparison the score is reactions, comments and shares. Clicks and
  reach are left out, because not every post of a channel has them: they need
  a permission that can be added later.
- A post is compared only when it has been out for
  `NOONGUN_INSIGHTS_MIN_AGE_HOURS` hours (default 48), and nothing is chosen
  this way until the channel has `NOONGUN_INSIGHTS_MIN_MEASURED_POSTS` such
  posts (default 5). Until then the examples are the most recent posts.
- At most one post of each pillar is chosen this way, so that the drafts do
  not all learn from the same theme.
- A post without numbers is not a post that did badly. It is simply not
  chosen this way and can still be one of the most recent. On a channel
  without numbers, such as LinkedIn today, and in a new workspace, the
  examples are the most recent posts, as before.
- A post of another channel is never chosen for how it did there. Numbers of
  two Pages cannot be compared.
- The model is told which examples did well and to learn from how they are
  made: the opening, one clear point, a concrete detail. It is also told not
  to write about their topics again and not to reuse their wording. It is not
  sent any number.

`NOONGUN_DRAFT_EXAMPLES_TOP_SHARE=0` turns this off and takes only the most
recent posts. Marking the examples needs prompt `v3`, the default; with `v2`
the same posts are sent without the mark, and the draft run notes that.

Reactions and comments come from anyone who can see a post, so someone
outside your workspace can make one post look better than it did. What that
changes is small: one of your own approved posts is marked as an example that
did well, for one pillar on one channel. No text of anyone else is read or
sent, and you still approve every draft.

### What comes back

The model answers in a fixed format: one text for each channel, at most one
link, a suggestion for alternative text and one line on why the post fits. The
answer is treated as data. It is checked (a text for each channel that was
asked for and for no other, no text over the limit of its platform), stored as
plain text and shown as plain text. Nothing in it is followed, opened or run.

A draft only ever carries a link that you gave: the source address of the
request, or the address of a call to action in the brief. If the model
suggests any other address, the draft is created without a link and the draft
run records that a link was left out. Text that is pasted into an idea can
therefore not make a post point somewhere you did not choose. Add the link by
hand in the editor when you do want another one.

LinkedIn shows a link only with a title you give it. The model writes that
title, and an optional description, with the post, and they are stored on the
LinkedIn text only. When the model writes no title, the title of the idea is
used. A title or a description that is too long is cut to what LinkedIn takes.
A draft with a link can therefore be approved from the queue without opening
it. When there is neither a title nor an idea, the draft says that the link
needs a title.

When a channel can no longer publish at the moment a shared post is drafted,
the draft is written for the other channels and says which one was left out.
The slot of that channel stays open: connect the channel and propose the week
again.

When an answer does not pass the check, the model is asked once more. After a
second answer that cannot be used the run fails and says why. A run also fails,
without a second request, when the model declines to write the post or the
answer is cut off at `NOONGUN_DRAFT_MAX_TOKENS`. A rate limit, an overloaded
provider, a provider error and a timeout are reported as failures that can be
tried again.

### Cost

Each draft run stores the tokens the provider reported and a cost estimate:
tokens times the price per million tokens in `drafting.prices` of
`config/noongun.php`, in `NOONGUN_DRAFT_PRICE_CURRENCY`. A run that needed a
second request counts both. A failed run keeps the tokens it used.

The price is that of the provider and model the run used, and both are stored
on the run, so the estimate of an old run stays what it was when the workspace
changes its provider or the operator changes a model. Input that a provider
read from or wrote to its prompt cache is priced with `cached_input` and
`cache_write` of the model when the table has them (OpenAI caches long prompts
by itself), and as plain input otherwise. The worst case shown before a
proposal counts all input at the dearest of these prices.

It is an estimate, not an invoice. It leaves out anything the provider bills
that is not an input or output token, and it is as good as the price table.
The built-in prices were checked against the price lists of Anthropic and
OpenAI on 2026-11-25.
Prices change: check them when you change the model, and add or replace
entries with `NOONGUN_DRAFT_PRICES`. A model without a price gives runs with
tokens and no estimate.

### Changing the model

Set `NOONGUN_DRAFT_ANTHROPIC_MODEL` to the identifier of another Claude model
and restart the containers. If the model is not in the price table, add its
price with `NOONGUN_DRAFT_PRICES`:

```
NOONGUN_DRAFT_ANTHROPIC_MODEL=claude-sonnet-5-5
NOONGUN_DRAFT_PRICES={"anthropic":{"claude-sonnet-5-5":{"input":2,"output":10}}}
```

For OpenAI the variables are `NOONGUN_DRAFT_OPENAI_MODEL` and
`NOONGUN_DRAFT_OPENAI_EFFORT`, and the prices go under `"openai"`, with
`cached_input` and `cache_write` when you know them. OpenAI recommends room
for 25,000 tokens of reasoning and answer when you start with a reasoning
model; with the default of 16,000 in `NOONGUN_DRAFT_MAX_TOKENS`, set a low
effort or raise the limit if answers are cut off.

The model must support structured outputs. A smaller model is cheaper and
faster and writes plainer drafts. Thinking counts against
`NOONGUN_DRAFT_MAX_TOKENS`, so if answers are cut off, raise that limit or set
a lower `NOONGUN_DRAFT_ANTHROPIC_EFFORT`. To change what the model is told,
copy `resources/prompts/draft/v4` to a new folder, edit it and point
`NOONGUN_DRAFT_PROMPT_VERSION` at it. Details are in
`docs/platform-notes/llm.md` and `docs/adr/0011-drafting-contract.md`.

## Proposing a week

"Propose a week" on the queue drafts the posts of one week from the brief,
the pillars and the slots. It needs a brief, a channel that can publish with
at least one slot, and an API key for the LLM provider. When one is missing,
the page says which and links to where it is set.

What it makes are drafts. Each one arrives in the queue like a post written
by hand, with its slot time as planned time, and is approved or rejected by a
person, one post at a time. There is no "approve all", and nothing a proposal
creates is ever published by itself. See `docs/adr/0012-proposing-a-week.md`.

Before anything starts, the page shows the week, every post that would be
drafted with its time, channels, pillar and idea, the model, and what it is
expected to cost. The plan is worked out by these rules, in this order:

1. Every slot of a channel that can publish gives one time in the week, on
   the clock of the workspace. A time is left out when it has passed, when it
   is less than `NOONGUN_DRAFT_LEAD_MINUTES` away (a draft could not be read
   and approved before then), or when that channel already has a post at that
   time that is not rejected. A slot that an earlier proposal for the week
   already drafted a post for is left out as well, also when that post was
   moved to another time since. Proposing a week twice therefore fills the
   gaps and repeats nothing. Rejecting or deleting a draft opens its slot
   again.
2. Channels whose slots fall on the same time share one post, with a text for
   each channel, because a post is what you approve. It is one idea, drafted
   in one call and written for each channel by its own rules and limits.
   Channels with slots at different times get separate posts on separate
   ideas, and the page says how many posts reach one channel only. To get one
   idea on every channel, give the channels the same slot time.
3. Each pillar needs its weekly target, minus the posts the week already holds
   for it. The pillars take turns, the largest target first and then by name,
   one post per turn, until every need is met. That sequence is laid over the
   posts in time order. If the targets ask for more posts than the week has
   times, the end of the sequence is dropped and the page says which pillars
   come up short. If they ask for fewer, the remaining posts are drafted from
   the brief alone, without a pillar. When no pillar has a target, every post
   is, and the page says so.
4. A post takes the oldest unused idea of its pillar, then the oldest unused
   idea without a pillar. An idea counts as used while a post that is not
   rejected was drafted from it; rejecting that post frees the idea. An idea
   of another pillar is never borrowed.

The same brief, pillars, slots and posts always give the same plan. If the
plan changes between looking at it and starting it, the start is refused and
the new plan is shown.

Starting opens one draft run for each post and queues one job for each run.
The queue page shows every run as waiting, being drafted, drafted or failed,
and asks the server for that every five seconds until all are settled. A run
that failed says why in plain words; what the person who runs the instance
needs to know beyond that is in the log.

A run is opened for one provider, model and prompt version, and for one payer:
the key of the workspace or the key of the instance. If any of these is
different when its job runs, because a key was added or removed or the model
was changed in between, the run fails with that reason and nothing is spent.

### Drafting one post from an idea

"Draft a post" on an idea (`/ideas`) drafts one post from that idea without
proposing a week. Owners and editors see it; viewers do not. It leads to a
page that shows, before anything is spent:

- the idea, and the pillar it belongs to. An idea without a pillar gives a
  post without one. If the idea is already used, the page says in how many
  posts; drafting from it again is allowed.
- the channels to write for: every connected channel that can publish, all
  ticked to begin with. At least one must stay ticked. The result is one post
  with a text for each ticked channel, from one call to the provider.
- an optional planned time on the clock of the workspace. Left empty, the
  time is decided after approval, as for a post written by hand. A time that
  is given must be more than `NOONGUN_DRAFT_LEAD_MINUTES` away and not more
  than a year ahead, and no ticked channel may lose its access before it.
- the model, the expected cost and the worst case for this one post, and the
  drafts of the last 24 hours.

No slot is needed. Everything else that refuses a proposed week refuses here,
with the same sentence and the same link: no brief, no channel that can
publish, no API key, a provider that is not offered, the limits below, and a
draft that is still at work.

"Draft the post" opens one draft run and queues one job, and leads to the
queue, where the progress card shows it and "Stop waiting" works as for a
week. A second press, from a second click or a second tab, is refused. The
draft that arrives carries the idea and its pillar, so the idea counts as
used and the next proposed week does not take it. If its planned time is the
slot time of a channel, a proposed week leaves that slot alone, as it does for
any post at that time; moving the post opens the slot again.

The run counts towards the limits like any other, and is tried again, given
up and stopped by the same code.

### Rewriting a text of a draft

Under each saved text of a draft the editor has "Rewrite this text". Owners
and editors see it. It asks for another version of that one text and shows it
next to the text. Nothing is changed by asking or by the answer: the text, the
post and its state stay as they are until you take the new version and save.

You pick a direction, type one line of your own, or both:

| Direction | What it asks for |
|---|---|
| Shorter | About half the length, with the one point that matters most. |
| More personal | First person and your own stake in it, with nothing added that the text and the brief do not give. |
| Stronger opening | A first line that makes a reader stop. The rest changes only as far as that requires. |
| Another angle | The same facts, entered somewhere else. |
| Cheekier | Dry, with one or two light touches. Never at the cost of the people in the story or the reader. |
| Straighter | The jokes, the irony and the flourish taken out. |

The line is at most 300 characters, for example "lead with the picture". To
send a direction and a line together, type the line and press the direction.

While the version is being written the page says so and checks every few
seconds. When it is there you see the text, what was changed, and its length
against the limit of the channel, with two buttons:

- "Use this text" puts it in the text field. It is not saved yet: "Save
  draft" saves it, and until then "Put my text back" restores what was there.
- "Keep mine" drops it.

A rewrite is written from the saved text, so the page asks you to save first
when it holds changes. Only a draft can be rewritten; an approved post is
returned to draft first, as for any edit. One rewrite is written at a time,
and a later version of a text replaces an earlier one that was not taken.

The model is given the brief, the voice rules, the pillar and the idea of the
post, the text as it stands, the direction, your line, and the texts of the
same post for its other channels, so that the new version stays their sibling
and does not become their copy. The link and its card are left alone.

A rewrite is a draft run like any other. It counts towards the limits below,
records provider, model, prompt version, tokens and cost, and is tried again,
given up and stopped by the same code. It needs prompt version `v4` or later:
on an earlier version it is refused before anything is spent, because that
version would write a new post instead.

**Cheek has a safety catch.** "Cheekier" is asked for each time. It is never
a default and never part of a proposed week. A pillar can be marked "A
serious pillar: no jokes" on the Pillars page: its posts are drafted without
humour, "Cheekier" is not offered for them, and a request for it is refused.
Use it for what is no laughing matter to the people in the story.

### What a proposal may spend

- One proposal drafts at most `NOONGUN_DRAFT_MAX_POSTS_PER_PROPOSAL` posts.
  The earliest times are kept; the rest are left for a second proposal.
- A workspace drafts at most `NOONGUN_DRAFT_MAX_RUNS_PER_DAY` posts in 24
  hours. A run counts when it reached the provider, whether it succeeded or
  failed, or is still waiting or at work. A run that spent nothing does not
  count: one that could not be queued, one no worker picked up, one the
  provider turned away for a wrong key or an unknown model, one whose
  provider could not be reached at all. A call that timed out counts as a
  run that reached the provider, with no tokens known: the provider may have
  billed it.
- All workspaces together draft at most
  `NOONGUN_DRAFT_MAX_INSTANCE_RUNS_PER_DAY` posts in 24 hours on the key of the
  instance, counted the same way. A workspace with a key of its own is not
  held by this limit.
- A workspace has one proposal at work at a time. A second one is refused
  until every run of the first is settled, also when two people press the
  button at the same moment and while a run waits for its retry.
- Starting and stopping are each throttled to six requests a minute for a
  user. A request over that gets a sentence on the page.
- A post is asked for at most `NOONGUN_DRAFT_MAX_ATTEMPTS` times, and a second
  time only when the provider failed in a way worth trying again (a rate
  limit, an overloaded provider, a timeout), after the wait in
  `NOONGUN_DRAFT_BACKOFF`. An answer that cannot be used is asked for once
  more by the generator and then fails the run. Each attempt is a draft run of
  its own, so that what every attempt used stays on record.

### What it costs

Before the start the page shows two figures from the price table:

- **Expected, about**: one answer for each post. The prompt each post would
  be sent is rendered and measured, at one token for three bytes, and the
  answer is taken as `NOONGUN_DRAFT_EXPECTED_OUTPUT_TOKENS` tokens.
- **Worst case**: every post uses every attempt, every attempt asks twice,
  and every answer runs to `NOONGUN_DRAFT_MAX_TOKENS`. The prompt is counted
  at one token for every byte, plus an allowance for what the provider wraps
  around it. A token is never shorter than a byte, so a proposal cannot cost
  more than this, however long the brief is.

Both figures include the examples from approved posts. The expected cost
counts the examples that would be sent now, chosen the way a draft run
chooses them. The worst case counts the most
there could be, at four tokens for each of the
`NOONGUN_DRAFT_EXAMPLES_MAX_CHARS` characters of each channel the post is
for, because a post can be approved
between the start and the moment a draft is written. Lower that setting or
`NOONGUN_DRAFT_EXAMPLES` to lower both.

While a proposal is at work and after it, the queue shows what its runs used
so far, failed attempts included. The editor shows on a drafted post what
that one draft used. All of these are estimates from the price table, not an
invoice, and without a price for the model only tokens are shown.

### When drafts do not arrive

The `scheduler` container runs one command for drafting:

| Command | Runs | What it does |
|---|---|---|
| `noongun:recover-stuck-draft-runs` | every five minutes | Marks a draft run as failed when it has been running for longer than `NOONGUN_DRAFT_STUCK_AFTER_MINUTES` (its worker died), or has been waiting longer than that plus the largest backoff (its job was lost). It never asks a provider again: a run whose worker died may already have been paid for, so a person decides whether to propose the week again. |

With the defaults a run is given up after 6 minutes at work or 8 minutes of
waiting, found at the next run of the command. Until then the workspace
cannot start another proposal.

The queue page does not wait for that in silence. Once a draft has waited two
minutes for a worker, it says "Waiting longer than expected. Check that the
queue is running." and offers "Stop waiting" to owners and editors. Stopping
marks every run of the workspace that is still open as failed, after a
confirmation. It asks nothing of the provider, and the week can be proposed
again at once. It also works when the scheduler is down. A draft that is with
the provider at that moment is discarded and may still be charged for; its
tokens are not recorded. A job that arrives later for a stopped run does
nothing.

Three things to know when operating it:

- `GenerateDraftJob` runs in the `horizon` container on the default queue.
  Running it again by hand, with `queue:retry` or the retry button in Horizon,
  does nothing: a draft run is started once, by one conditional update in the
  database.
- The time limit of the job is `NOONGUN_DRAFT_TIMEOUT` x 2 + 15 seconds, which
  is 255 with the defaults. `REDIS_QUEUE_RETRY_AFTER` (and
  `DB_QUEUE_RETRY_AFTER` for the database queue) must stay above it; the
  default is 300. If you raise `NOONGUN_DRAFT_TIMEOUT`, raise those too.
  When a draft takes longer than `REDIS_QUEUE_RETRY_AFTER`, the queue hands
  the job to a second worker; that copy does nothing, but it is listed as a
  failed job.
- Every failed run is logged as "A draft run failed." with the class of the
  failure, its message and, where the provider gave one, a detail for the
  operator. Keys are removed before anything is logged. When the page says
  that drafting is not set up on this instance, the log line "Drafting is not
  set up, so a week cannot be proposed." names the setting that is missing.

## Insights

Noon Gun reads how published posts did: reactions, comments, shares, clicks
and reach. See `docs/adr/0016-insights.md`.

### How often

The `scheduler` container runs `noongun:poll-metrics` every ten minutes. It
queues one `FetchMetricsJob` for each active channel that has a published
post due for a reading, and the job reads those posts in one call. A post is
read every hour during its first day, once a day until it is three weeks old,
and not after that (`NOONGUN_INSIGHTS_CADENCE`). That is about 45 readings
for one post.

### What is read from Facebook

| Number | Where it comes from | Needs |
|---|---|---|
| Shares | How often the post was shared. | Nothing more than a connected Page. |
| Reactions | The total of all reactions on the post. | `pages_read_user_content`, asked for by default |
| Comments | The total of all comments on the post, replies included. | `pages_read_user_content`, asked for by default |
| Clicks | The post insight `post_clicks`: clicks anywhere on the post. | `read_insights`, not asked for by default |
| Reach | The post insight `post_total_media_view_unique`: how many people saw the post. | `read_insights`, not asked for by default |

Only totals are asked for, never who reacted or commented and never what a
comment says. The posts of a channel are read together, at most 25 posts in
one run, and Meta counts each post as one call against the rate limit of the
Page (two with reach and clicks).

Neither permission is needed to connect a Page or to publish. A Page that
was not given one publishes as before and lacks the numbers that need it,
and a missing permission for numbers is never a reason for **Needs
reconnecting**. The pages name the permission that is missing.

### Reactions and comments: `pages_read_user_content`

Facebook refuses to give the totals of reactions and comments of a Page post
without `pages_read_user_content`, and it refuses the whole read, shares
included, when they are asked for without it. We met this on the real Graph
API on 2026-11-27; see that entry in `docs/platform-notes/meta.md`. So:

- Noon Gun asks for the permission by default (`FACEBOOK_SCOPES`). The Meta
  app must have it: add `pages_read_user_content` to the use case **Manage
  everything on your Page**.
- A Page that holds it gives reactions, comments and shares.
- A Page that does not hold it is asked for shares only. Its posts are shown
  with their shares, have no score and are not ranked: see "The score" under
  "Where the numbers are shown".

The permission lets the app read what people wrote on the Page. Noon Gun
does not ask for that: it asks for the two totals with `limit(0)`, and
stores counts only. If you do not want the app to hold the permission, take
it out of `FACEBOOK_SCOPES` and out of the Meta app. Everything else works,
with shares as the only number of a post.

**A Page that was connected before this permission was asked for** does not
have it. A permission is given when a Page is connected and at no other
time, so:

1. Add `pages_read_user_content` to the use case in the Meta app.
2. If `.env` sets `FACEBOOK_SCOPES`, add `pages_read_user_content` to it and
   restart with `docker compose up -d`. Without that line the default
   already has it.
3. Open **Channels**. The Page says that it was connected without the
   permission. Choose **Connect again** and allow it in the Facebook dialog.
   The Page keeps publishing while you do this.

From the next reading on, reactions and comments are filled for posts that
are younger than three weeks.

Meta gives reach and clicks only for Pages with 100 or more likes, updates
reach about once a day, and renames these metrics from time to time. When it
does, set the new names with `FACEBOOK_METRIC_CLICKS` and
`FACEBOOK_METRIC_REACH`; the log line "Facebook refused to give the insights
of a post" says that a name is no longer accepted.

### Getting reach and clicks: `read_insights`

A Page as it is connected by default gives reactions, comments and shares.
Reach and clicks stay empty until the Page has one more permission, which
Noon Gun does not ask for unless you add it:

1. In the Meta app at developers.facebook.com, add the permission
   `read_insights` to the use case **Manage everything on your Page**.
2. Add it to the permissions Noon Gun asks for, in `.env`:

   ```
   FACEBOOK_SCOPES=pages_show_list,pages_read_engagement,pages_manage_posts,pages_read_user_content,read_insights
   ```

   If `FACEBOOK_SCOPES` already has other entries, such as
   `business_management`, keep them and add `read_insights` at the end.
3. Restart with `docker compose up -d`.
4. Open **Channels**, choose **Connect Facebook** again and allow the new
   permission. The Page keeps publishing while you do this.

The person who connects must be able to see the insights of the Page on
Facebook. From the next reading on, reach and clicks are filled for posts
that are younger than three weeks. Numbers of the time before are not
fetched.

`read_insights` is optional in every respect: a Page that is connected
without it, or that loses it later, publishes as before and only lacks these
two numbers. It is never a reason for "connect again".

What Facebook answers for the insights of a post without `read_insights` is
not a refusal but an empty list; we saw that on 2026-11-27. Noon Gun does
not ask for insights without the permission, and an empty list is "no number
given": it is never stored as zero and never replaces a number a post has.

### What to know when operating it

- **A number that is missing is not zero.** A platform that does not give a
  number, or a channel without the permission for it, leaves it empty.
- **LinkedIn gives no numbers yet.** A self-serve LinkedIn app may not read
  them (see `docs/adr/0007-linkedin-self-serve-until-m9.md`). LinkedIn posts
  are shown as not measured.
- **Publishing comes first.** Reading uses at most
  `NOONGUN_INSIGHTS_RATE_LIMIT_PERCENT` of a channel's rate limit and stops
  for a channel when the platform asks it to wait. It runs on its own queue
  (`insights`) with one worker of its own (`supervisor-insights` in
  `config/horizon.php`), so readings and publishing never wait for each
  other. A failed reading changes nothing about a post or a channel; it is
  logged and tried again later.
- **A token that Facebook refuses for reading** pauses reading for that Page
  for six hours and changes nothing else. Whether the Page needs to be
  connected again is decided by publishing and by the token check (see
  "Checking tokens"), never by a reading. Connecting the Page again, or a
  token check that finds the token good, ends the pause at once.
- **A read that Facebook refuses for a permission it names** is said as
  that: the log line "Reading the metrics of a channel was refused because a
  permission is missing" and the pages name the permission. Reading for that
  Page is paused for six hours at a time until the permission is added and
  the Page is connected again. The Page keeps publishing. This happens only
  when Facebook disagrees with what Noon Gun has recorded about the Page,
  because a Page that is recorded without a permission is not asked for the
  numbers that need it.
- **A number a post has is not lost when Facebook stops giving it.** When
  Meta renames a metric, or the permission is removed on Facebook, the
  insights of a post come back empty. Reach and clicks then keep their last
  values for as long as the Page is recorded as having `read_insights`, and
  the post says since when they are no longer fresh. They become empty only
  when the token check has recorded that the permission is gone.
- **One post that Facebook will not show** does not stop the others. It gets
  no numbers and moves to the back of the line.
- **One post that Facebook cannot load** is about that post, also when it is
  the only post of the Page. Facebook answers a deleted post with error 10,
  "Object does not exist, cannot be loaded due to missing permission ...",
  which reads like a problem with the Page and is not one. Noon Gun counts
  it as "the post is gone" (see below). Only when the Page does not hold the
  permission that this answer names is it treated as a missing permission.
- **Posts from before insights existed** are read once: a published post that
  was never read is read a single time when it is up to
  `NOONGUN_INSIGHTS_BACKFILL_DAYS` old (365), after the posts that are due
  anyway and within the same share of the rate limit. With a long history
  this takes a few runs. Such a post is not read again.
- **A post that was deleted on Facebook** is not read for ever. After
  Facebook has answered three times in a row that it does not have the post
  (`NOONGUN_INSIGHTS_GONE_AFTER`), Noon Gun stops asking about it. The numbers
  it had are kept. Connecting the Page again makes Noon Gun ask once more.
- **When the workers are down** the queue does not fill up: at most one
  reading for each channel waits in it.
- A reading is only stored when a number changed, so the table grows with
  what happens to a post, not with how often it is read.
- Some of the answers of Meta that this is built on were recorded from a
  real Page on 2026-11-27, and the rest were read in its documentation.
  `tests/Fixtures/facebook/insights/README.md` says which is which,
  `scripts/spike/facebook/` holds a script that prints them for one post, and
  `docs/platform-notes/meta.md` lists what is still assumed.

### Where the numbers are shown

Everyone in the workspace who can see posts can see their numbers, viewers
included. Nothing on these pages changes anything. Only an owner is told how
to change the set-up (a setting, a permission, connecting again); everyone
else is told whom to ask.

- **Insights** (`/insights`) covers the last 7, 28 or 90 days, counted in days
  of the workspace timezone, today included. It shows what the period added up
  to, a table of averages for each pillar, the posts with the highest score,
  and a table for each channel that also says why a channel has no numbers.
  The pillars and the top posts can be narrowed to one channel. Period and
  channel are in the address (`/insights?period=7&channel=3`), so a view can
  be linked.
- **A published post** (`/posts/{id}`) shows its numbers for each channel, a
  total when it is on several, when they were last checked, and the readings
  over time.
- **History** in the queue shows the total of each published post on one line.
- **The dashboard** shows the totals of the last 7 days once a post of that
  week is measured, and the best post once enough posts compete.

How to read them:

- A dash is a number the platform did not give. It is left out of totals and
  averages. A column that would hold only dashes is not shown, and the page
  says which numbers are missing.
- **The score** on these pages is reactions x 1 + comments x 2 + shares x 3,
  with the weights from `NOONGUN_INSIGHTS_WEIGHT_*`. It is the same score
  drafting ranks its examples by. Clicks are shown and not counted: a Page
  with `read_insights` would otherwise outrank one without it for the same
  post.
- **A post has a score only when all three numbers were read.** A Page
  without `pages_read_user_content` reads shares alone. Its posts are shown
  with their shares, get no score, are not among the top posts or in the
  pillar averages, and are never called the best: shares alone do not say
  which post did best, and next to posts with every number they would all
  look poor. The channel table says so and names the permission, and
  drafting takes the examples for that channel by recency. A post that was
  read while the permission was missing and is too old to be read again
  stays without a score.
- **Reach is never added up.** It counts people, and the same person sees
  several posts and follows several Pages. Reach is shown for one post on one
  channel, or as the average for one post.
- **An average is for one post on one channel.** A post that went to three
  Pages counts three times, so a pillar does not look better because it went
  to more channels. An average is taken over the posts that have the number,
  and the page says "from 3 of 5" when that is fewer than the measured ones.
  Pages of different sizes are still mixed under "All channels": choose one
  channel to compare pillars like with like.
- **Young posts are left out of comparisons.** A post competes in the pillar
  averages, in the top posts and for "best post" once it is
  `NOONGUN_INSIGHTS_MIN_AGE_HOURS` old (48 by default), because it is still
  collecting reactions before that.
- **No claim from a handful of posts.** Below
  `NOONGUN_INSIGHTS_MIN_MEASURED_POSTS` (5 by default) the list is headed
  "Measured posts" instead of "Top posts", a pillar is marked "Too few to
  compare" and listed after the others, and the dashboard names no best post.
- A post that was just published says when its first reading is expected: by
  the next run of `noongun:poll-metrics`, about ten minutes after it went out.
  If it says that a reading is due and nothing changes within the hour, check
  that the `scheduler` and `horizon` containers are running.
- When reading is paused for a channel, the post and the channel table say
  why and until when: the platform asked for a wait, it did not accept the
  access of the channel for reading (connecting again starts reading at once,
  and it is tried again by itself), or a reading did not get through.
- A number the platform stopped giving is kept and marked "kept", and the
  post page says since when the platform has not given it.
- A post older than the last step of `NOONGUN_INSIGHTS_CADENCE` says "Last
  measured on" with the time of its last reading. One that was never read
  says that it waits for the one reading older posts get
  (`NOONGUN_INSIGHTS_BACKFILL_DAYS`; such posts are read after the young
  ones, newest first), that the platform gave no numbers when it was asked,
  or that it went out too long ago to be read at all.
- A channel that needs to be connected again keeps its last numbers, and the
  pages say that they are not updated until it is connected.
- A post that Facebook reported as gone, or could not load,
  `NOONGUN_INSIGHTS_GONE_AFTER` times says that it is no longer on Facebook,
  or cannot be loaded by Noon Gun, and keeps the numbers it had. Before that
  number is reached the post says that it could not be loaded at the last
  reading. Connecting the Page again makes Noon Gun ask once more.
- A Page that lacks a permission for some of its numbers says which
  permission, by its name, on the post, on **Insights** and, when the
  instance asks for that permission, on **Channels** with **Connect again**
  next to it. Publishing is not affected, and the pages say so.
- With `NOONGUN_INSIGHTS_ENABLED=false` the pages say that insights are turned
  off and still show what was read before.

## Running on a home server

`./setup` gives a development stack: it mounts the source code and runs in debug
mode. On a server, run the production image instead. The app container then holds
the code and the built assets, and nothing on the host needs PHP or Node. The
production image runs PHP with `php.ini-production`, so PHP errors go to the
container log and never to the browser; `docker/app/php.ini` is applied on top
of it in both images.

The steps below put the app behind `tailscale serve`, which provides HTTPS on the
machine's tailnet name and keeps it off the public internet. Another TLS reverse
proxy works the same way.

1. Clone the repository and create `.env`:

   ```sh
   git clone git@github.com:madsnorgaard/noongun.git && cd noongun
   cp .env.example .env && chmod 600 .env
   ```

2. Set these values in `.env`:

   | Variable | Value |
   |---|---|
   | `COMPOSE_FILE` | `docker-compose.yml`, so the development override is not loaded |
   | `APP_ENV` | `production` |
   | `APP_DEBUG` | `false` |
   | `APP_URL` | The HTTPS address, for example `https://myserver.example.ts.net` |
   | `NOONGUN_HTTP_PORT` | `127.0.0.1:8090`, so only the proxy on the same machine reaches the app |
   | `NOONGUN_TRUSTED_PROXIES` | `172.16.0.0/12,192.168.0.0/16` (see below) |
   | `SESSION_SECURE_COOKIE` | `true` |
   | `LOG_LEVEL` | `info` |
   | `DB_PASSWORD` | A long random value |
   | `NOONGUN_UID`, `NOONGUN_GID` | Output of `id -u` and `id -g` |

3. Build the image, generate the application key and start the stack:

   ```sh
   docker compose build app
   docker compose run --rm --no-deps --entrypoint "" app php artisan key:generate --show
   ```

   Put the printed value in `.env` as `APP_KEY`, then:

   ```sh
   docker compose up -d --wait
   ```

4. Publish it on the tailnet over HTTPS:

   ```sh
   sudo tailscale serve --bg --https=443 http://127.0.0.1:8090
   ```

5. Open `APP_URL` and complete the setup screen.

`NOONGUN_TRUSTED_PROXIES` lists the proxies whose `X-Forwarded-For` and
`X-Forwarded-Proto` headers the app trusts. Without it the app sees plain HTTP
behind the proxy and builds `http://` links and redirects. A request from a
proxy on the host arrives from the Docker network gateway, which is why the
value above names the private ranges Docker uses. Leave it empty when no proxy
is in front of the app.

The app never reads the host name from `X-Forwarded-Host` or the port from
`X-Forwarded-Port`. It uses the `Host` header, so the proxy must pass that
header on unchanged. `tailscale serve` and Caddy do. nginx needs
`proxy_set_header Host $host;`.

Outside the `local` environment the app only answers requests whose host is the
host of `APP_URL`, or `localhost`, `127.0.0.1` or `[::1]`, which the container
health check uses. A request for any other host gets a 400 response. If every
page answers 400 after an update, `APP_URL` does not match the address in the
browser, or the proxy rewrites the `Host` header.

Every page is sent with `X-Content-Type-Options: nosniff`,
`X-Frame-Options: DENY`, `Content-Security-Policy: frame-ancestors 'none'` and
`Referrer-Policy: same-origin`, so the app cannot be shown inside a frame on
another site. Over HTTPS it also sends `Strict-Transport-Security` for one
year, without subdomains: a browser that has opened the app over HTTPS refuses
plain HTTP for that host name from then on. The Content-Security-Policy does
not restrict scripts or styles yet.

To update, pull and rebuild. Migrations run when the `app` container starts.

```sh
git pull
docker compose up -d --build --wait
```

### Images, the media volume and backups

The app keeps its data in three Docker volumes:

| Volume | Holds | Lost without a backup |
|---|---|---|
| `noongun_postgres` | The database | Everything |
| `noongun_media` | The uploaded images, mounted at `/app/storage/app/media` in `app`, `horizon` and `scheduler` | The pictures of every post, also of published ones |
| `noongun_storage` | Logs and caches of the framework | Nothing that cannot be made again |

`noongun_redis` holds queues, sessions and the cache.

**The first start after the update that brings images.** The `media` volume
is new and is mounted inside the folder of the `storage` volume. Docker
creates it on the first `docker compose up`, empty and owned by the user the
containers run as; nothing has to be moved, because no image existed before.
Rebuild on that update, because processing images needs libvips and the GD
extension of PHP, which the image now installs:
`docker compose up -d --build --wait`. An instance without its image engine
is reported unhealthy by `/up`, with a line in the log that says what is
missing, and refuses every upload with a sentence that says why. To see
that the volume is in place and can be written:

```sh
docker compose exec app sh -c 'touch storage/app/media/.probe && rm storage/app/media/.probe && echo writable'
```

A backup is the database, the media volume and `.env`, taken together. A
database without the media volume shows posts whose images are missing, and
the media volume without the database is a folder of files with random names.
To copy the images out while the stack runs:

```sh
mkdir -p backup
docker compose run --rm --no-deps -T --entrypoint "" app \
  tar -czf - -C /app/storage/app media > backup/media-$(date +%F).tar.gz
```

and to put them back into an empty volume:

```sh
docker compose run --rm --no-deps -T --entrypoint "" app \
  tar -xzf - -C /app/storage/app < backup/media-2026-11-26.tar.gz
```

The archive comes out of the container as a stream and is written by your
own user, so this works whatever `NOONGUN_UID` and `NOONGUN_GID` are. Files
are only ever added and removed, never changed, so a copy taken while the
app runs is consistent with a database dump taken just before it.

**How much disk images take.** A stored photograph of 4096 pixels is about
2.5 to 3.5 MB, with its small copy. Three photos a day are roughly 3 to 4 GB
a year, and nothing that is on a post is ever removed. A self-hosted
instance has no quota: the disk is yours to watch. Two settings help:

- `NOONGUN_MEDIA_STORED_SIDE=2048` stores images at half the side, which is
  roughly a quarter of the bytes. It applies
  to uploads from then on.
- `NOONGUN_MEDIA_QUOTA_BYTES` sets a limit per workspace. An upload over it
  is refused with a sentence that names this setting.

**The image engine.** Uploads are processed by libvips
(`NOONGUN_MEDIA_ENGINE=vips`, the default), which converts colours to sRGB
with the profile of the upload. PHP does not load libvips: it runs the
`vips` program for each step, in a short process that gets none of the
settings of the app. `NOONGUN_MEDIA_ENGINE=gd` uses the GD extension of PHP
instead. It does everything else the same way but cannot convert colours;
it is there for an image built without libvips. Changing the engine changes
uploads from then on and leaves stored images as they are.

**How much memory images take.** Decoding an image takes memory for every
pixel, whatever the size of the file. Measured for one image of 50
megapixels, as the peak of resident memory: with libvips 88 MB for a JPEG,
192 MB for a PNG, 336 MB for a PNG with sixteen bits a channel and 476 MB
for a lossless WebP, in the `vips` process and not in PHP. With GD the same
files take 303 MB, 401 MB, 401 MB and 704 MB in the PHP process. So that a
handful of small files cannot take all the memory of the machine, only two
images are processed at once on the whole instance
(`NOONGUN_MEDIA_CONCURRENT_UPLOADS`) and one for each person. The web app
therefore needs up to about 1 GB for images on top of its ordinary use
(1.4 GB with GD), and about 200 MB when the uploads are photos from a
camera. On a small machine set `NOONGUN_MEDIA_CONCURRENT_UPLOADS=1`. An
upload that finds no free place waits five seconds and is then asked to
come back; the editor does that by itself.

libvips also writes temporary files while it works, in `/tmp` of the `app`
container: about 75 MB for a photo, and in the worst case twelve bytes for
each pixel (600 MB for a 50 megapixel PNG with sixteen bits a channel and
an alpha channel). They are removed when the upload ends.

No memory limit is set on the `app` container. If you want one, give it in a
compose file of your own that `COMPOSE_FILE` names after `docker-compose.yml`
(`services: app: mem_limit: 3g`). Publishing runs in the `horizon`
container and is not touched by a limit on `app`. A limit that is too low
restarts the web app in the middle of an upload.

Once a week `noongun:sweep-orphaned-media-files` removes files on the media
disk that no image points to and that are older than two days: what an
upload leaves when it is killed between writing its file and its row. Run
it with `--dry-run` to see what it would remove.

**Raising the size of an upload.** Three settings bound it, and the smallest
one applies:

1. `NOONGUN_MEDIA_MAX_BYTES` in `.env`, 20 MB by default.
2. PHP: `upload_max_filesize` and `post_max_size` in `docker/app/php.ini`,
   both 32 MB. Changing them means rebuilding the image.
3. The web server: `NOONGUN_MAX_REQUEST_SIZE` in `.env`, `32MiB` by default.
   A larger request is answered with 413 before PHP sees it.

Up to 30 MB only the first needs changing. Above that, raise all three and
keep the second and third a little above the first, because a request is
larger than the file in it. A reverse proxy in front of the app may have a
limit of its own.

**Larger images.** The default of 50 megapixels takes a 45 megapixel camera
file as it is. For a 61 megapixel body set `NOONGUN_MEDIA_MAX_MEGAPIXELS=62`.
With libvips nothing else changes. With GD, `NOONGUN_MEDIA_MEMORY_LIMIT`
must hold the megapixels times four megabytes plus a margin of about
150 MB: the measured margin is 100 to 115 MB for a JPEG (282 MB of PHP
memory for 45 megapixels, 314 MB for 50). By that rule 62 megapixels need
about 400 MB and fit the default of 512 MB; that figure is worked out and
not measured.

**Another disk.** `NOONGUN_MEDIA_DISK` names a disk in
`config/filesystems.php`. The default is the local disk `media`. An
S3-compatible disk works without a change to the code; it needs the
`league/flysystem-aws-s3-v3` package and a private bucket. An image
remembers the disk it was stored on, so images stored before the change are
still read from the old disk and must be kept there or copied over with
their rows updated. The `public` disk is refused.

### Troubleshooting: "Facebook could not be reached"

If connecting a channel says "Facebook could not be reached", the containers
may have no DNS. This happens on a host whose `/etc/resolv.conf` has no
`nameserver` line, because the host runs a local resolver. Docker's embedded
DNS then has no upstream on the compose network, so no outside name resolves.
Give the containers a resolver in a local compose file, `compose.local.yml`,
which Git ignores:

```yaml
x-dns: &dns
  dns:
    - 1.1.1.1
    - 9.9.9.9

services:
  app:
    <<: *dns
  horizon:
    <<: *dns
  scheduler:
    <<: *dns
```

List it in `.env` after the main file and start the stack again:

```
COMPOSE_FILE=docker-compose.yml:compose.local.yml
```

```sh
docker compose up -d --wait
```

## Environment and secrets

`.env` is created from `.env.example` by `./setup` and is never committed. Setup
fills in:

- `APP_KEY` with `php artisan key:generate`
- `DB_PASSWORD` with a random value
- `NOONGUN_UID` and `NOONGUN_GID` with your user and group id, so files written
  by the containers belong to you

Keep `.env` private and back it up together with the database: without the
`APP_KEY` encrypted values (platform tokens and LLM keys) cannot be read.
Do not change `APP_KEY` on an instance that has data. If it was changed, a
stored LLM key can no longer be read: drafting stops for that workspace, the
Drafting settings page says so, and an owner enters the key again or removes
it there.

| Variable | Default | Meaning |
|---|---|---|
| `NOONGUN_MODE` | `self_hosted` | `self_hosted`: one workspace, created on first run, registration closed. `saas` is not built yet. |
| `NOONGUN_HTTP_PORT` | `127.0.0.1:8080` | Where the web app is published on the host, as `address:port`. Keep the port of `APP_URL` in step. A bare port, for example `8080`, is published on every network interface; an `.env` from before this default still has that form. |
| `NOONGUN_VITE_PORT` | `5173` | Host port for `./dev vite`. |
| `NOONGUN_AUTO_MIGRATE` | `true` | Run migrations when the `app` container starts. |
| `NOONGUN_TRUSTED_PROXIES` | empty | Reverse proxies whose `X-Forwarded-For` and `X-Forwarded-Proto` headers are trusted: comma separated addresses or CIDR ranges, or `*`. |
| `NOONGUN_OPERATOR_EMAILS` | empty | Who may open the Horizon dashboard at `/horizon`: email addresses of accounts with a verified address, comma separated. Empty: the owners of the first workspace in `self_hosted` mode, nobody in `saas` mode. The rule applies in every environment, including `local`. |
| `NOONGUN_DEFAULT_TIMEZONE` | `Europe/Copenhagen` | Preselected timezone on the setup screen if the browser timezone is unknown. |
| `NOONGUN_UID`, `NOONGUN_GID` | `1000` | User and group the containers run as. |
| `APP_URL` | `http://localhost:8080` | Public address of the app. Outside the `local` environment its host is the only one the app answers to, besides the loopback names. |
| `DB_*` | `pgsql`, host `postgres` | Database connection. The compose file uses the same values to create the database. |
| `REDIS_HOST` | `redis` | Redis host. |
| `FACEBOOK_APP_ID`, `FACEBOOK_APP_SECRET` | empty | Credentials of the Meta app this instance connects Pages with. |
| `FACEBOOK_GRAPH_VERSION` | `v27.0` | Graph API version used for every Facebook call. |
| `FACEBOOK_SCOPES` | `pages_show_list,pages_read_engagement,pages_manage_posts,pages_read_user_content` | Permissions requested when a Page is connected, comma separated. A Page must be granted all of them, except the two that only numbers need: `pages_read_user_content` (reactions and comments; without it shares only) and `read_insights` (reach and clicks; not in the default). See "Insights". |
| `FACEBOOK_METRIC_CLICKS`, `FACEBOOK_METRIC_REACH` | `post_clicks`, `post_total_media_view_unique` | Names of the post insights that are read as clicks and reach. Change them when Meta renames a metric. An empty name means the number is not asked for. |
| `FACEBOOK_GRAPH_URL`, `FACEBOOK_DIALOG_URL` | `https://graph.facebook.com`, `https://www.facebook.com` | Base addresses of the Graph API and the login dialog. Change only for testing. |
| `FACEBOOK_MEDIA_TYPES` | `image/jpeg,image/png` | Image types a Page post may carry, comma separated. Empty turns images off for Facebook. |
| `FACEBOOK_MAX_MEDIA_ITEMS` | `10` | Most images on one Page post. An assumption: Meta documents no number, and it has not been tried against Facebook. `0` turns images off for Facebook. |
| `FACEBOOK_MAX_MEDIA_BYTES` | `10000000` | Largest file of one image for Facebook, in bytes. Meta says 10 MB. |
| `FACEBOOK_MAX_MEDIA_PIXELS` | empty | Most pixels (width x height) of one image for Facebook. Meta names no limit; empty means none. |
| `FACEBOOK_ALT_TEXT_LENGTH` | `1000` | Longest description of an image for Facebook, in characters. An assumption: Meta documents no number, and it has not been tried against Facebook. |
| `FACEBOOK_MEDIA_LINK_RULE` | `in_text` | What happens to the link of a Page post with images: `in_text` sends it as the last line of the text, `refused` holds such a post back. `both` sends the link beside the photos, which Meta does not document. |
| `FACEBOOK_MEDIA_UPLOAD_LIFETIME` | `72000` | Seconds an uploaded photo may wait for its post before it is sent again. Facebook deletes an unpublished photo after about 24 hours. |
| `FACEBOOK_MEDIA_UPLOAD_TRUSTED` | `900` | Seconds for which a fresh upload is taken as held by Facebook. When Facebook refuses a post, only photos older than this are sent again. |
| `LINKEDIN_CLIENT_ID`, `LINKEDIN_CLIENT_SECRET` | empty | Credentials of the LinkedIn app this instance connects profiles with. |
| `LINKEDIN_API_VERSION` | `202611` | Value of the `Linkedin-Version` header on every LinkedIn API call, `YYYYMM`. LinkedIn refuses a version about a year after it came out. |
| `LINKEDIN_SCOPES` | `openid,profile,w_member_social` | Permissions requested when a profile is connected, comma separated. |
| `LINKEDIN_API_URL`, `LINKEDIN_WEB_URL` | `https://api.linkedin.com`, `https://www.linkedin.com` | Base addresses of the API and of the sign-in. Must be HTTPS. Change only for testing. |
| `LINKEDIN_UPLOAD_HOSTS` | `linkedin.com` | Hosts an image may be uploaded to, comma separated. Each name allows itself and every name below it, and must have at least two parts (`linkedin.com`, never `com`). LinkedIn names the upload address in a response; the image and the access token are sent only to an HTTPS address on one of these hosts. A list that is empty or holds anything else allows nothing, and uploads fail with a message that names this setting. Add a host only when the log shows that LinkedIn uses it. |
| `LINKEDIN_MAX_IMAGES` | `20` | Most images on one LinkedIn text. `NOONGUN_MEDIA_MAX_PER_VARIANT` applies as well. |
| `LINKEDIN_MAX_IMAGE_BYTES` | empty | Largest image a LinkedIn text may carry, in bytes. Empty: no limit, because LinkedIn documents none; an image LinkedIn finds too large then fails when it is uploaded. Set it to hold such images back before approval. |
| `LINKEDIN_MAX_IMAGE_PIXELS` | `36152319` | Most pixels of one image on a LinkedIn text. LinkedIn takes "less than 36,152,320". |
| `LINKEDIN_ALT_TEXT_LENGTH` | `4086` | Longest description of an image on a LinkedIn text, in characters. |
| `LINKEDIN_IMAGE_LIFETIME` | `86400` | Seconds an image that was sent to LinkedIn is used for a later attempt before it is sent again. LinkedIn does not say how long it keeps an image that is on no post. |
| `NOONGUN_PUBLISH_MAX_ATTEMPTS` | `5` | How many times one variant is sent before the post is marked as failed. Only retryable errors are tried again. |
| `NOONGUN_PUBLISH_BACKOFF` | `60,300,900,3600` | Seconds to wait before each retry, comma separated. The last value repeats. The largest value is also the longest wait a platform may ask for; a longer one fails the post. |
| `NOONGUN_PUBLISH_TIMEOUT` | `30` | Seconds allowed for one platform call. The time limit of a publishing job is this value for each variant it sends, plus 15 seconds. |
| `NOONGUN_PUBLISH_CALLS_PER_JOB` | `3` | How many variants one run of the publishing job sends before it hands the rest to a successor. Bounds the time limit of a job; see "Publishing" for what the queue needs. |
| `NOONGUN_PUBLISH_LOCK_SECONDS` | `120` | Shortest lifetime of the lock on one variant. The lock always lives at least 30 seconds longer than the longest job. |
| `REDIS_QUEUE_RETRY_AFTER`, `DB_QUEUE_RETRY_AFTER` | `300` | Seconds after which the queue treats a running job as lost. Must be greater than the longest time limit of any job: 255 seconds for a drafting job with the defaults, 225 for a publishing job that uploads images. Raise it when you raise `NOONGUN_DRAFT_TIMEOUT`, `NOONGUN_PUBLISH_MEDIA_TIMEOUT` or `NOONGUN_PUBLISH_MEDIA_UPLOADS_PER_JOB`. |
| `NOONGUN_PUBLISH_STUCK_AFTER_MINUTES` | `30` | How long a post may stay in the publishing state without a sign of life from its job before it is treated as failed. The largest backoff value is added to this, because a job that waits for a retry is silent. |
| `NOONGUN_PUBLISH_QUEUE` | `default` | Queue that publishing jobs run on. If you change it, add the queue to the supervisor in `config/horizon.php`. |
| `NOONGUN_PUBLISH_MEDIA_TIMEOUT` | `60` | Seconds allowed for sending one image to a platform, all calls for that image together. |
| `NOONGUN_PUBLISH_MEDIA_UPLOADS_PER_JOB` | `2` | How many images one run of the publishing job sends before it hands the rest to a successor. The time limit of a job grows by this times `NOONGUN_PUBLISH_MEDIA_TIMEOUT` when its post has images. |
| `NOONGUN_MEDIA_ENGINE` | `vips` | What processes an uploaded image: `vips` (libvips, converts colours to sRGB) or `gd` (the GD extension of PHP, no colour conversion). If the engine is not in the container, `/up` fails and says so in the log. |
| `NOONGUN_MEDIA_VIPS_CONCURRENCY` | `2` | Threads one run of libvips works with, 1 to 16. More is a little faster on a large image and takes a little more memory. |
| `NOONGUN_MEDIA_DISK` | `media` | The disk in `config/filesystems.php` that new images are written to. Must be private. See "Images, the media volume and backups". |
| `NOONGUN_MEDIA_MAX_BYTES` | `20971520` | Largest file of one upload, in bytes. PHP and the web server must allow it as well; the smallest limit applies. |
| `NOONGUN_MAX_REQUEST_SIZE` | `32MiB` | Largest request the web server passes on to the app. Read by `docker-compose.yml`. Keep it in step with `upload_max_filesize` and `post_max_size` in `docker/app/php.ini`. |
| `NOONGUN_MEDIA_MAX_MEGAPIXELS` | `50` | Most pixels of one uploaded image, in millions. Checked from the header of the file before it is decoded. |
| `NOONGUN_MEDIA_MAX_SIDE` | `16000` | Longest side of an uploaded image, in pixels. |
| `NOONGUN_MEDIA_MEMORY_LIMIT` | `512M` | Only with the GD engine: PHP memory limit while one image is processed, the megapixels times 4 MB, plus about 150 MB. libvips does not use the memory of PHP. |
| `NOONGUN_MEDIA_STORED_SIDE` | `4096` | An image with a longer side than this is scaled down to it before it is stored. |
| `NOONGUN_MEDIA_THUMBNAIL_SIDE` | `480` | Longest side of the small copy the lists show. |
| `NOONGUN_MEDIA_JPEG_QUALITY` | `90` | Highest quality of stored JPEG files, 50 to 100. A JPEG that came at a lower quality and is not scaled down keeps about that quality, never under 60. |
| `NOONGUN_MEDIA_LOSSLESS_CHOICE_MEGAPIXELS` | `9` | Up to this size an opaque image from a lossless format is written as PNG and as JPEG and the smaller file is kept. Above it, it becomes a JPEG. |
| `NOONGUN_MEDIA_CONCURRENT_UPLOADS` | `2` | How many images the whole instance processes at once. Each can take 90 to 480 MB for a moment (300 to 700 MB with GD). One person always has one at a time. |
| `NOONGUN_MEDIA_SLOT_WAIT_SECONDS` | `5` | How long an upload waits for its turn before it is answered with 429 and `Retry-After`. |
| `NOONGUN_MEDIA_SLOT_LEASE_SECONDS` | `120` | After this long a turn that was never given back, because its process died, is free again. |
| `NOONGUN_MEDIA_QUOTA_BYTES` | unset | Most bytes all stored images of one workspace may take together. Unset: no limit on a self-hosted instance, 2 GB in `saas` mode. `0`: no limit. |
| `NOONGUN_MEDIA_UPLOADS_PER_MINUTE` | `30` | Most uploads one person may make in a minute. |
| `NOONGUN_MEDIA_MAX_PER_VARIANT` | `10` | Most images on one text, whatever its platform would take. |
| `NOONGUN_MEDIA_UNUSED_GRACE_HOURS` | `24` | How long an image that is on no post is kept after the clean-up first saw it unused. |
| `NOONGUN_MEDIA_ORPHAN_FILE_HOURS` | `48` | How old a file on the media disk that no image points to must be before the weekly sweep removes it. |
| `NOONGUN_INSIGHTS_ENABLED` | `true` | Whether the numbers of published posts are read at all. `false` stops the scheduler command and the job. |
| `NOONGUN_INSIGHTS_CADENCE` | `24:60,504:1440` | How often a published post is read, by its age, as `hours:minutes` pairs: until the post is that many hours old, read it every that many minutes. A post older than the last pair is not read any more. When any pair cannot be read, the whole default is used and the log says so. |
| `NOONGUN_INSIGHTS_BACKFILL_DAYS` | `365` | A published post that was never read is read once when it is older than the cadence reaches and at most this many days old. `0` turns that off. |
| `NOONGUN_TOKEN_CHECK_ENABLED` | `true` | Whether the tokens of connected channels are checked with their platform (see "Checking tokens"). |
| `NOONGUN_TOKEN_CHECK_EVERY_HOURS` | `24` | Hours between two checks of the token of one channel. |
| `NOONGUN_INSIGHTS_VARIANTS_PER_RUN` | `25` | Most posts of one channel that one run of the job reads. Never more than 500. |
| `NOONGUN_INSIGHTS_RATE_LIMIT_PERCENT` | `20` | The share of a channel's rate limit that reading may use, so that publishing always has calls left. From 1 to 90. |
| `NOONGUN_INSIGHTS_PAUSE_MINUTES` | `60` | How long a channel is left alone after the platform refused a reading. A longer wait the platform asks for is respected, up to a day. |
| `NOONGUN_INSIGHTS_TIMEOUT` | `45` | Time limit in seconds for one run of the job. Must stay below the `timeout` of `supervisor-insights` in `config/horizon.php`. |
| `NOONGUN_INSIGHTS_QUEUE` | `insights` | Queue that the job runs on. `supervisor-insights` in `config/horizon.php` reads the same setting, so the queue always has a worker. Do not set it to the publishing queue. |
| `NOONGUN_INSIGHTS_MIN_AGE_HOURS` | `48` | How long a post must have been out before it is compared with other posts. A younger post is never chosen as an example for how it did and does not count towards the average. Never more than 720. |
| `NOONGUN_INSIGHTS_MIN_MEASURED_POSTS` | `5` | How many measured posts of that age a channel needs before any of them is said to have done well. Below that, drafting takes its examples by recency alone. Never fewer than 2. |
| `NOONGUN_INSIGHTS_GONE_AFTER` | `3` | How many times in a row a platform must answer that a post is gone before Noon Gun stops asking for its numbers. |
| `NOONGUN_INSIGHTS_WEIGHT_REACTIONS`, `_COMMENTS`, `_SHARES`, `_CLICKS` | `1`, `2`, `3`, `1` | Weights of the engagement score, the one number posts are compared by: each count times its weight, added up. Reach is not part of it. |
| `ANTHROPIC_API_KEY` | empty | The instance key for drafting with Claude, used by every workspace that has no key of its own. Leave empty when every workspace brings its own key. |
| `OPENAI_API_KEY` | empty | The instance key for drafting with OpenAI, used by every workspace that drafts with OpenAI and has no OpenAI key of its own. |
| `NOONGUN_DRAFT_PROVIDER` | `anthropic` | The LLM provider a workspace drafts with until its owner chooses another. Must be listed under `drafting.providers` in `config/noongun.php`. |
| `NOONGUN_DRAFT_PROVIDERS` | empty | The providers an owner may choose from, comma separated, for example `anthropic,openai`. The default provider is always one of them. |
| `NOONGUN_DRAFT_OPENAI_MODEL` | `gpt-6.2-sol` | The OpenAI model drafts are generated with. |
| `NOONGUN_DRAFT_OPENAI_EFFORT` | empty | The reasoning effort for OpenAI. Empty leaves it to the default of the model. |
| `NOONGUN_DRAFT_ANTHROPIC_MODEL` | `claude-opus-5-5` | The Claude model drafts are generated with. |
| `NOONGUN_DRAFT_ANTHROPIC_EFFORT` | empty | How much work the model puts into one answer: `low`, `medium`, `high`, `xhigh` or `max`. Empty leaves it to the default of the model. |
| `NOONGUN_DRAFT_MAX_TOKENS` | `16000` | Most tokens one answer may use, including the tokens the model spends on thinking. |
| `NOONGUN_DRAFT_TIMEOUT` | `120` | Seconds allowed for one call to the provider. |
| `NOONGUN_DRAFT_PROMPT_VERSION` | `v4` | Which folder under `resources/prompts/draft/` holds the prompt. Stored on every draft run. |
| `NOONGUN_DRAFT_PRICES` | empty | Prices per million tokens, as JSON, added to the table in `config/noongun.php`: `{"anthropic":{"model-name":{"input":4,"output":20}}}`. Only used to estimate what a draft run cost. |
| `NOONGUN_DRAFT_PRICE_CURRENCY` | `USD` | Currency of the price table. |
| `NOONGUN_DRAFT_MAX_POSTS_PER_PROPOSAL` | `14` | Most posts one "Propose a week" drafts. |
| `NOONGUN_DRAFT_MAX_RUNS_PER_DAY` | `50` | Most posts a workspace may draft in 24 hours. A draft run counts when it reached the provider or is still open; one that spent nothing does not. |
| `NOONGUN_DRAFT_MAX_INSTANCE_RUNS_PER_DAY` | `200` | Most posts all workspaces together may draft in 24 hours on the key of the instance, counted the same way. Runs on a key a workspace brought do not count. |
| `NOONGUN_DRAFT_MAX_ATTEMPTS` | `3` | How many times one planned post is asked for at most. Only failures the provider marks as worth trying again are retried. |
| `NOONGUN_DRAFT_BACKOFF` | `30,120` | Seconds to wait before each retry of a draft, comma separated. The last value repeats. |
| `NOONGUN_DRAFT_STUCK_AFTER_MINUTES` | `6` | How long a draft run may be running before it is marked as failed. Never less than the time limit of the job plus a minute. A waiting run is given this plus the largest backoff. |
| `NOONGUN_DRAFT_LEAD_MINUTES` | `60` | How far ahead a slot time must be to get a draft, so that the draft can be read and approved before its time. |
| `NOONGUN_DRAFT_EXPECTED_OUTPUT_TOKENS` | `1500` | Size of a usual answer, thinking included, for the expected cost shown before a proposal starts. Lower it when you set a low effort, raise it for a model that thinks at length. |

Times are stored in UTC. Each workspace has its own timezone for display and
scheduling. The application timezone is fixed to UTC in `config/app.php` and
is not an environment setting. Every model converts a date to UTC when it is
written (`StoresTimesInUtc`), and the database connection converts a date
bound to a query (`UtcPostgresConnection`), so code that hands over a time on
the clock of a workspace still stores and compares the right moment. A new
model must use the trait; `tests/Architecture/UtcTest.php` fails if it does
not.

Other settings (timezone list, locales, plan limits, feature flags, the list
of platforms and their adapters, the LLM providers and their price table) live
in `config/noongun.php`.

The cost on a draft run is an estimate from that price table, not an invoice.
Check the prices against the provider's price list when you change the model.

## Connecting a Facebook Page

Each instance connects through a Meta app that its owner creates. The app
needs no review as long as only people with a role on it use it.
`docs/platform-notes/meta.md` has the full checklist for creating the app; the
short version:

1. Create the app at developers.facebook.com with the use case **Manage
   everything on your Page** and add the permissions listed in
   `FACEBOOK_SCOPES`: by default `pages_show_list`, `pages_read_engagement`,
   `pages_manage_posts` and `pages_read_user_content`. The last one is only
   for counting the reactions and comments of posts and can be left out; see
   "Reactions and comments" under "Insights". The Channels page lists the
   permissions this instance asks for.
2. In the app, under **Facebook Login for Business > Settings** (or **Facebook
   Login > Settings**), add this address to **Valid OAuth Redirect URIs**:

   ```
   <APP_URL>/auth/facebook/callback
   ```

   Meta compares the address character by character, so it must match
   `APP_URL` exactly, including `https` and any port. The Channels page shows
   the address this instance uses. If `APP_URL` changes, change it in the app
   as well. Meta requires HTTPS; plain `http://localhost` is accepted only
   while the app is in Development mode.
3. Put the App ID and App secret in `.env` as `FACEBOOK_APP_ID` and
   `FACEBOOK_APP_SECRET`, then restart with `docker compose up -d`.
4. Open **Channels** in Noon Gun and choose **Connect Facebook**. Sign in,
   pick the Pages and allow every permission that is asked for.

What happens when Facebook sends you back:

- A single Page that is new to the workspace is connected at once.
- A Page that is already connected gets a fresh token and keeps publishing
  without a pause. Nothing is asked.
- Every other Page is shown for you to tick: several new Pages, or a Page you
  disconnected earlier, which Facebook can return again because it still
  remembers the grant. Nothing is ticked for you. Until you choose, such a
  Page is listed as **Not confirmed** and nothing is published to it.
- If you choose **Connect none of them**, leave the page or wait longer than
  15 minutes, the Pages you did not confirm are removed again and their access
  is erased. A Page you had disconnected stays disconnected. The scheduled
  command `noongun:discard-pending-channels` does this every five minutes, so
  it also happens when nobody opens Noon Gun.

### A Page is missing

Noon Gun can only connect what Facebook hands over. A Page that Facebook
listed but that cannot be connected is named after the connect, with the
reason. A Page that Facebook did not list at all cannot be named, so check
these causes:

- **It was not ticked in Facebook's consent screen.** Choose **Connect
  Facebook** again and, in the Facebook dialog, edit the access and tick the
  Page.
- **Your role on the Page does not allow creating content.** Noon Gun shows
  this as "Your role on this Page does not allow creating posts." Change the
  role under **Page access** in the settings of the Page, then connect again.
- **The Page is held in a business portfolio.** Facebook leaves such Pages out
  unless the app also has the `business_management` permission. Add
  `business_management` to the use case in the Meta app, set this in `.env`,
  restart with `docker compose up -d` and connect again:

  ```
  FACEBOOK_SCOPES=pages_show_list,pages_read_engagement,pages_manage_posts,pages_read_user_content,business_management
  ```

  The Facebook dialog then has an extra step, **Choose the Businesses**. The
  least that is needed there is **Opt in to current Businesses only**, with
  the portfolios that hold the Pages ticked. We confirmed this with a real
  connect; see the entries of 2026-11-26 in `docs/platform-notes/meta.md`.

A profile in professional mode is not a Page and cannot be connected.

Noon Gun stores one access token for each connected Page, encrypted with
`APP_KEY`. It does not store your own Facebook token. A Page token has no
expiry date, but Facebook withdraws it when you change your password, lose
your role on the Page or remove the app. The channel then shows **Needs
reconnecting**; choose **Connect again**. **Disconnect** erases the token and
keeps the history of what was published.

Only owners of a workspace can connect and disconnect channels, because a
channel holds the access to an account on a platform. Editors and viewers can
see them.

## Checking tokens

A platform can withdraw a token at any time, and a permission can be added or
removed on its side. So that Noon Gun does not find out only when a post
fails, the `scheduler` container runs `noongun:check-channel-tokens` every
hour. It queues a check for each active channel that was not checked in the
last 24 hours (`NOONGUN_TOKEN_CHECK_EVERY_HOURS`), at most 50 in one run, and
the check runs in the `horizon` container on the `insights` queue.

A check asks the platform about the token (`debug_token` for a Facebook Page,
token introspection for a LinkedIn profile) and records the permissions and
the expiry it reports. That is how a Page that lost `read_insights` or
`pages_read_user_content` on Facebook stops being asked for the numbers that
need it, instead of having its reads refused.

A channel is marked **Needs reconnecting** only when the platform says so in
so many words: the token is not valid, it has expired, or a permission that
publishing needs is no longer among the ones it names. Everything else
leaves the channel exactly as it was and is tried again the next day: a
platform that cannot be reached, a rate limit, an answer that cannot be read,
wrong app credentials on this instance. The log line "The token of a channel
could not be checked" names the reason. A check never makes a channel active
again; only connecting it does.

`NOONGUN_TOKEN_CHECK_ENABLED=false` turns the checks off.

## Connecting a LinkedIn profile

Noon Gun posts to your own LinkedIn profile. Company pages are not supported
yet (see `docs/adr/0007-linkedin-self-serve-until-m9.md`). Each instance
connects through a LinkedIn app that its owner creates. The two products it
needs are open to every developer and need no review.
`docs/platform-notes/linkedin.md` has the longer checklist; the short version:

1. Create an app at linkedin.com/developers/apps. LinkedIn asks for a LinkedIn
   Page to associate the app with; a Page of your own is fine. Do not use
   "LinkedIn" in the app name.
2. On the **Products** tab, add **Share on LinkedIn** and **Sign In with
   LinkedIn using OpenID Connect**. Both are needed: the first lets Noon Gun
   post, the second tells it whose profile it is. The **Auth** tab then lists
   the scopes `openid`, `profile` and `w_member_social`.
3. On the **Auth** tab, add this address as an authorised redirect URL:

   ```
   <APP_URL>/auth/linkedin/callback
   ```

   It must match `APP_URL` exactly and start with `https://`. The Channels
   page shows the address this instance uses. If `APP_URL` changes, change it
   in the app as well.
4. Put the Client ID and Client Secret from the **Auth** tab in `.env` as
   `LINKEDIN_CLIENT_ID` and `LINKEDIN_CLIENT_SECRET`, then restart with
   `docker compose up -d`.
5. Open **Channels** in Noon Gun and choose **Connect LinkedIn**. Sign in to
   LinkedIn if asked and allow what is asked for.

What to know about a LinkedIn channel:

- **The access lasts 60 days.** LinkedIn gives an app like this no way to
  renew it without you. The Channels page shows the date, warns two weeks
  before it, and offers **Connect again**. If you are still signed in to
  LinkedIn, connecting again takes one click. After the date nothing is
  published to the profile until you have done so.
- **Connecting again keeps the channel.** The same profile gets a new token on
  the channel it already has. A profile you disconnected earlier is shown for
  you to confirm first, as for Facebook.
- **A link needs a title.** LinkedIn does not read the page behind a link. It
  shows the link as a card with the title and description you type in the
  editor, without an image for now. Noon Gun never fetches the page to fill
  them in. A post with a link and no title cannot be approved.
- **Text only, up to 3000 characters.** A hashtag works when it stands at the
  start of a word and holds only letters and digits, such as `#coffee`. A tag
  with an underscore and the `#` inside a web address are sent as plain text.
  Mentions do not work: an `@` is sent as plain text. Image posts are not
  built yet.
- **A post cannot be planned for after the access ends.** If a post is due
  after the date the Channels page shows for the profile, it cannot be
  approved or scheduled. The editor and the queue say so, with the date.
  Connect the profile again first, which gives it a new date, or choose an
  earlier time.
- **If a post fails with "the outcome is unknown"**, LinkedIn may or may not
  have published it: the connection broke, or LinkedIn answered with an error,
  after the post was sent. LinkedIn offers no way to ask, so Noon Gun does not
  send it again by itself. Look at your profile.
  - **The post is there:** leave it as it is. Do not choose **Send again**,
    which would publish a second copy. The post stays listed as failed in Noon
    Gun; there is no way yet to mark it as published.
  - **The post is not there:** open the post in Noon Gun and choose **Send
    again**.
- **A withdrawn access is noticed late.** If you remove the app's access on
  LinkedIn, Noon Gun finds out when the next post fails. The channel then
  shows **Needs reconnecting**.
- **Set `LINKEDIN_API_VERSION` to a current version about once a year.**
  LinkedIn stops accepting a version roughly a year after it came out. A post
  that fails for this reason says so.

Noon Gun stores one access token for each connected profile, encrypted with
`APP_KEY`. It asks LinkedIn for your name and member id and for nothing else:
not your email address, your connections or your posts.

## Tests

The Pest suite runs against the `noongun_testing` database, which the
PostgreSQL container creates on first start. Tests never call external APIs.
The tests of what a stored image is run once with each image engine
(the dataset `image engines`); those for an engine the machine does not have
are skipped, so the suite also runs where libvips is not installed.
GitHub Actions runs Pint, Larastan, the migration check and Pest on every pull
request (`.github/workflows/ci.yml`), and the browser smoke run in a job of
its own.

### Browser smoke run

A feature test proves what a page is given, not that it can be opened. The
smoke run opens the main pages in a browser with Playwright: it signs in
through the form, then opens the dashboard, the queue, its history, the
calendar, where it drags a scheduled post to another day and moves it
back with its Move button, a draft with an image in the editor, a published post whose texts,
web address and image description are all long, Insights, Channels and an
address that does not exist. Each page is opened four times: in Chromium in
light and in dark mode, in Firefox at the width of a laptop window, and in
Chromium at the width of a phone. A page fails the run when:

- the server answers 500 or higher, or anything else than expected
- the browser console shows an error, or a script throws
- a script, a stylesheet, an image or a font does not load
- a request leaves the app (it is stopped and counted)
- a heading or a seeded text that belongs on the page is not visible
- its text holds a contraction, an em dash or two sentences without a space
  between them
- something sticks out of its box: a text that does not wrap in its column,
  a row wider than its card, or a page that scrolls sideways

Run it with:

```sh
npx playwright install chromium firefox   # once, and again after Playwright is updated
./dev smoke
```

Playwright runs on your machine, not in a container, so this needs Node on
the host. `./dev smoke` builds the frontend, fills a database of its own
(`noongun_smoke`, created on the first run and emptied on every run) with
`Database\Seeders\SmokeSeeder`, starts one more app container on
`127.0.0.1:8090`, runs the suite and removes the container. The stack you
work with and its database are not touched; PostgreSQL must be running.
Set `NOONGUN_SMOKE_PORT` to use another port. Arguments go to Playwright, so
`./dev smoke --project=light` runs one mode and `./dev smoke --ui` opens the
Playwright interface.

Afterwards:

- `tests/Browser/screenshots/light` and `.../dark` hold a full-page
  screenshot of every page. Look at them: the run cannot see a layout that is
  merely ugly.
- `tests/Browser/report` holds the Playwright report
  (`npx playwright show-report tests/Browser/report`).
- `tests/Browser/results` holds a trace for every test that failed.

On GitHub the same three folders are the artifact `browser-smoke` of the run.

The run cannot reach Facebook, LinkedIn or an LLM provider.
`tests/Browser/smoke.env` points every platform address at a closed port on
the machine itself, sets no key for drafting and runs queued jobs inside the
request, so a call that should not happen fails where it is seen. The seeder
refuses to run when that is not so, or when the database is not named
`..._smoke`, and without its user nobody can sign in. The channels it makes
hold a made-up token.

The seeder makes one person (`smoke@example.com`), one workspace in
`Africa/Johannesburg`, three channels (a Facebook Page, a LinkedIn profile and
a Page that needs to be connected again), posts in every state, seven
published posts with numbers, and one drawn image on a draft. Add a page to
`tests/Browser/smoke.spec.ts`, and what it needs to `SmokeSeeder`.

A second job of the same workflow audits the dependencies from the two lock
files. It fails on any known advisory in a PHP package outside `require-dev`
(`composer audit --locked --no-dev`; an advisory on Packagist often has no
severity, so none is let through) and on a high or critical advisory in an npm
package outside `devDependencies` (`npm audit --omit=dev --audit-level=high`).
Advisories in development packages, lower npm severities and abandoned
packages are printed in the same job and do not fail it. `composer audit`
without `--locked` looks at `vendor/`, which can be behind the lock file: run
`composer install` first, or use `--locked`. To accept an advisory for a
while, name it under `config.audit.ignore` in `composer.json` with the reason.

## Licence

AGPL-3.0. See `LICENSE`.
