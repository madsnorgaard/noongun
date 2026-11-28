<?php

return [

    /*
    | How this instance runs. "self_hosted": one workspace, created on first
    | run, registration closed, billing inactive. "saas": open registration
    | and one workspace per customer (not built yet).
    */

    'mode' => env('NOONGUN_MODE', 'self_hosted'),

    /*
    | Timezones offered on the setup screen. Any valid identifier is accepted;
    | this list only decides what is shown first.
    */

    'timezones' => [
        'Europe/Copenhagen',
        'Africa/Johannesburg',
        'UTC',
        'Europe/London',
        'Europe/Berlin',
        'Europe/Amsterdam',
        'Europe/Stockholm',
        'Europe/Oslo',
        'Africa/Lagos',
        'Africa/Nairobi',
        'America/New_York',
        'America/Chicago',
        'America/Los_Angeles',
        'Asia/Singapore',
        'Australia/Sydney',
    ],

    /*
    | Who may open the Horizon dashboard: the email addresses of the people
    | who run this instance, comma separated. The account must have a verified
    | email address. When the list is empty, a self-hosted instance falls back
    | to the owners of its first workspace, and a saas instance lets nobody in.
    */

    'operators' => array_values(array_filter(array_map(
        fn (string $email): string => mb_strtolower(trim($email)),
        explode(',', (string) env('NOONGUN_OPERATOR_EMAILS', '')),
    ))),

    'default_timezone' => env('NOONGUN_DEFAULT_TIMEZONE', 'Europe/Copenhagen'),

    'locales' => [
        'en' => 'English',
    ],

    /*
    | Plan limits per workspace. null means unlimited. Self-hosted instances
    | are always unlimited; the saas plans will override these.
    */

    'limits' => [
        'channels' => null,
        'posts_per_month' => null,
        'ai_drafts_per_month' => null,
        'members' => null,
    ],

    'features' => [
        'registration' => env('NOONGUN_MODE', 'self_hosted') === 'saas',
        'billing' => false,
    ],

    /*
    | Platforms that can be connected. The key is the platform name stored on
    | each channel. "adapter" is the ChannelAdapter class; every other key is
    | passed to that adapter as its settings. Adding a platform means one
    | adapter folder and one entry here. API versions and scopes are set here
    | and nowhere else.
    */

    'channels' => [
        'facebook' => [
            'adapter' => 'App\\Domain\\Channels\\Adapters\\Facebook\\FacebookAdapter',
            'app_id' => env('FACEBOOK_APP_ID'),
            'app_secret' => env('FACEBOOK_APP_SECRET'),
            'api_version' => env('FACEBOOK_GRAPH_VERSION', 'v27.0'),
            'graph_url' => env('FACEBOOK_GRAPH_URL', 'https://graph.facebook.com'),
            'dialog_url' => env('FACEBOOK_DIALOG_URL', 'https://www.facebook.com'),
            'scopes' => array_values(array_filter(array_map(
                trim(...),
                explode(',', (string) env('FACEBOOK_SCOPES', 'pages_show_list,pages_read_engagement,pages_manage_posts,pages_read_user_content')),
            ))),
            // Longest post body in characters. The Graph API documentation
            // gives no limit; this is the one Facebook has stated for posts.
            // See docs/platform-notes/meta.md.
            'max_body_length' => 63206,
            // Images on a Page post. The types, the size of one file and the
            // time an unpublished photo is kept are from the Page Photos
            // reference; the count and the length of a description are not
            // documented and are careful assumptions. An empty list of
            // types, or a count of 0, turns images off for Facebook.
            // See docs/platform-notes/meta.md, 2026-11-26.
            'media_types' => array_values(array_filter(array_map(
                fn (string $type): string => strtolower(trim($type)),
                explode(',', (string) env('FACEBOOK_MEDIA_TYPES', 'image/jpeg,image/png')),
            ))),
            // An assumption, not a fact: Meta names no number. When
            // Facebook refuses a post that may be over its real limit,
            // the failure says so and names this setting.
            'max_media_items' => (int) env('FACEBOOK_MAX_MEDIA_ITEMS', 10),
            // "Files can not exceed 10MB."
            'max_media_bytes' => (int) env('FACEBOOK_MAX_MEDIA_BYTES', 10_000_000),
            // Meta names no limit in pixels. Empty means none.
            'max_media_pixels' => env('FACEBOOK_MAX_MEDIA_PIXELS'),
            // An assumption as well: Meta names no length for a description.
            'alt_text_length' => (int) env('FACEBOOK_ALT_TEXT_LENGTH', 1000),
            // in_text: the link of a post with images is sent as the last
            // line of its text. Meta does not document "link" together
            // with "attached_media", so the two are never sent together.
            'media_link_rule' => env('FACEBOOK_MEDIA_LINK_RULE', 'in_text'),
            // Seconds an uploaded photo may wait for its post. Facebook
            // deletes an unpublished photo after "about 24 hours".
            'media_upload_lifetime' => (int) env('FACEBOOK_MEDIA_UPLOAD_LIFETIME', 20 * 3600),
            // An upload younger than this is taken as still held by
            // Facebook: when Facebook refuses the post, its photos are
            // not blamed and not sent again.
            'media_upload_trusted' => (int) env('FACEBOOK_MEDIA_UPLOAD_TRUSTED', 900),
            // The permission that reach and clicks of a post need. It is not
            // requested unless it is added to FACEBOOK_SCOPES.
            'insights_scope' => 'read_insights',
            // The permission that reactions and comments of a post need.
            // Facebook refuses a read that asks for either without it, so a
            // Page connected without it is asked for shares only. It is
            // requested by default and can be taken out of FACEBOOK_SCOPES.
            // Neither of the two is needed to connect or to publish. See
            // docs/platform-notes/meta.md, 2026-11-27.
            'engagement_scope' => 'pages_read_user_content',
            // The permission without which Facebook leaves the Pages of a
            // business portfolio out of the list of Pages. It is named in
            // the hint under that list and is not requested unless it is
            // added to FACEBOOK_SCOPES.
            'portfolio_scope' => 'business_management',
            // Calls a Page token may make in 24 hours: Meta allows 4800 for
            // each user who engaged with the Page, and this is that limit at
            // one such user. Reading metrics uses a share of it.
            'rate_limit_calls_per_day' => 4800,
            // How the numbers of a post are read. "post_fields" is asked of
            // every post and needs no permission beyond the ones a Page is
            // connected with. "engagement_fields" is asked of the post as
            // well, only for a Page that holds "engagement_scope": totals
            // only (limit(0) keeps the people and their words out of the
            // answer), comments counted with their replies (filter
            // "stream"). "clicks" and "reach" are the names of the insights
            // metrics; Meta renames these from time to time, and an empty
            // name means the number is not asked for. "batch_size" is the
            // most reads in one batch request, at most 50.
            'metrics' => [
                'post_fields' => 'shares',
                'engagement_fields' => 'reactions.summary(total_count).limit(0),comments.filter(stream).summary(true).limit(0)',
                'clicks' => env('FACEBOOK_METRIC_CLICKS', 'post_clicks'),
                'reach' => env('FACEBOOK_METRIC_REACH', 'post_total_media_view_unique'),
                'period' => 'lifetime',
                'batch_size' => 50,
            ],
        ],

        // A member's own profile, through the self-serve products "Share on
        // LinkedIn" and "Sign In with LinkedIn using OpenID Connect". See
        // docs/platform-notes/linkedin.md and docs/adr/0007.
        'linkedin' => [
            'adapter' => 'App\\Domain\\Channels\\Adapters\\LinkedIn\\LinkedInAdapter',
            'client_id' => env('LINKEDIN_CLIENT_ID'),
            'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
            // Sent as the Linkedin-Version header, YYYYMM. LinkedIn supports
            // a version for at least a year and refuses it after that.
            'api_version' => env('LINKEDIN_API_VERSION', '202611'),
            'api_url' => env('LINKEDIN_API_URL', 'https://api.linkedin.com'),
            // Where the sign-in, the token endpoints and the posts live.
            'web_url' => env('LINKEDIN_WEB_URL', 'https://www.linkedin.com'),
            'scopes' => array_values(array_filter(array_map(
                trim(...),
                explode(',', (string) env('LINKEDIN_SCOPES', 'openid,profile,w_member_social')),
            ))),
            // The one scope that allows posting. A sign-in whose answer
            // names its scopes without this one is refused.
            'publish_scope' => 'w_member_social',
            // Longest post text in characters. The Posts API documentation
            // names no number; this is the limit of the LinkedIn composer.
            'max_body_length' => 3000,
            // Requests per member per day that Share on LinkedIn allows.
            'rate_limit_per_day' => 150,
            // Images. A stored image is a JPEG or a PNG, and LinkedIn takes
            // both. The numbers are LinkedIn's where it documents one, see
            // docs/platform-notes/linkedin.md. It names no size in bytes, so
            // none is enforced unless LINKEDIN_MAX_IMAGE_BYTES is set: an
            // image LinkedIn finds too large fails when it is uploaded.
            'max_images' => (int) env('LINKEDIN_MAX_IMAGES', 20),
            'max_image_bytes' => env('LINKEDIN_MAX_IMAGE_BYTES'),
            'max_image_pixels' => (int) env('LINKEDIN_MAX_IMAGE_PIXELS', 36152319),
            'alt_text_length' => (int) env('LINKEDIN_ALT_TEXT_LENGTH', 4086),
            // Seconds an uploaded image is used for a later attempt before
            // it is sent again. LinkedIn does not say how long it keeps an
            // image that is on no post.
            'image_lifetime' => (int) env('LINKEDIN_IMAGE_LIFETIME', 86400),
            // Hosts an image may be uploaded to, comma separated. Each name
            // allows itself and every name below it, and must have at least
            // two parts (linkedin.com, not com). LinkedIn names the address
            // in a response, and the image and the token are sent only to
            // an https address on one of these. A list that is empty or
            // holds anything else allows nothing.
            'upload_hosts' => array_values(array_filter(array_map(
                trim(...),
                explode(',', (string) env('LINKEDIN_UPLOAD_HOSTS', 'linkedin.com')),
            ))),
        ],
    ],

    /*
    | How PublishPostJob behaves. "backoff" is the wait in seconds before each
    | retry of a retryable failure, comma separated; the last value repeats.
    | "lock_seconds" is how long the lock on one variant is held at most, and
    | must be longer than "timeout", the limit for one platform call.
    | "calls_per_job" is how many variants one run of the job sends before it
    | hands the rest to a successor. It bounds the time limit of a job, which
    | is timeout x calls_per_job + 15 seconds and must stay below the
    | "retry_after" of the queue connection.
    | "stuck_after_minutes" is how long a post may stay in the publishing
    | state without a sign of life from its job before it is treated as
    | failed. The largest backoff is added to it.
    | "media_timeout" is the limit in seconds for sending one image to a
    | platform, all calls for that image together. "media_uploads_per_job" is
    | how many images one run of the job sends before it hands the rest to a
    | successor. The time limit of a job grows by media_timeout x
    | media_uploads_per_job when its post has images.
    */

    'publishing' => [
        'queue' => env('NOONGUN_PUBLISH_QUEUE', 'default'),
        'max_attempts' => (int) env('NOONGUN_PUBLISH_MAX_ATTEMPTS', 5),
        'backoff' => array_map(intval(...), explode(',', (string) env('NOONGUN_PUBLISH_BACKOFF', '60,300,900,3600'))),
        'timeout' => (int) env('NOONGUN_PUBLISH_TIMEOUT', 30),
        'calls_per_job' => (int) env('NOONGUN_PUBLISH_CALLS_PER_JOB', 3),
        'lock_seconds' => (int) env('NOONGUN_PUBLISH_LOCK_SECONDS', 120),
        'stuck_after_minutes' => (int) env('NOONGUN_PUBLISH_STUCK_AFTER_MINUTES', 30),
        'media_timeout' => (int) env('NOONGUN_PUBLISH_MEDIA_TIMEOUT', 60),
        'media_uploads_per_job' => (int) env('NOONGUN_PUBLISH_MEDIA_UPLOADS_PER_JOB', 2),
    ],

    /*
    | Images on posts. See docs/adr/0017-images-on-posts.md.
    |
    | "disk" names a disk in config/filesystems.php. Files are private: they
    | are read through the application and never through a public address,
    | so the "public" disk is refused.
    |
    | "engine" is what decodes an upload and writes it again: "vips" runs
    | the vips program of libvips and converts colours to sRGB with the
    | profile of the file; "gd" is the GD extension of PHP, which cannot.
    | Anything else is taken as "vips". "vips_concurrency" is how many
    | threads one run of libvips works with.
    |
    | "max_bytes" is the largest file one upload may be. PHP must allow it as
    | well: upload_max_filesize and post_max_size in docker/app/php.ini, and
    | the request_body limit of the web server in docker-compose.yml. The
    | smallest of them is what applies.
    | "max_megapixels" and "max_side" are checked from the header of the
    | file, before the image is decoded: decoding takes four bytes of memory
    | for every pixel. "memory_limit" is the PHP memory limit while GD
    | processes one image and must cover max_megapixels x 4 MB plus a margin
    | of about 150 MB; libvips works outside the memory of PHP.
    | An image with a longer side than "stored_side" is scaled down to it.
    | "thumbnail_side" is the longest side of the small copy the lists show.
    | "jpeg_quality" is the quality a JPEG is stored with at most: a JPEG
    | that was sent at a lower quality and is not scaled down is stored at
    | about the quality it came with, so that it does not grow.
    | An image without transparency that was sent in a lossless format and
    | has at most "lossless_choice_megapixels" is encoded as PNG and as JPEG,
    | and the smaller file is kept: a screenshot stays a sharp PNG, a
    | photograph becomes a JPEG. Above that it becomes a JPEG.
    |
    | Decoding is what costs memory, so only a few images are processed at
    | once: "concurrent_uploads" on the whole instance, and one per user. A
    | request waits up to "slot_wait_seconds" for its turn and is then
    | answered with 429. A turn that is never given back, because the
    | process died, ends by itself after "slot_lease_seconds".
    |
    | "quota_bytes" is the most all stored images of one workspace may take
    | together; 0 means no limit. Left unset, a self-hosted instance has no
    | limit and a saas instance has "saas_quota_bytes". "uploads_per_minute"
    | is per user. "max_per_variant" is the most images one text may carry,
    | whatever its platform would take.
    | An image that no post uses is deleted "unused_grace_hours" after the
    | clean-up first saw it unused. A file on the media disk that no row
    | points to is deleted when it is older than "orphan_file_hours".
    */

    'media' => [
        'engine' => env('NOONGUN_MEDIA_ENGINE', 'vips'),
        'vips_concurrency' => (int) env('NOONGUN_MEDIA_VIPS_CONCURRENCY', 2),
        'disk' => env('NOONGUN_MEDIA_DISK', 'media'),
        'max_bytes' => (int) env('NOONGUN_MEDIA_MAX_BYTES', 20 * 1024 * 1024),
        'max_megapixels' => (float) env('NOONGUN_MEDIA_MAX_MEGAPIXELS', 50),
        'max_side' => (int) env('NOONGUN_MEDIA_MAX_SIDE', 16000),
        'memory_limit' => env('NOONGUN_MEDIA_MEMORY_LIMIT', '512M'),
        'stored_side' => (int) env('NOONGUN_MEDIA_STORED_SIDE', 4096),
        'thumbnail_side' => (int) env('NOONGUN_MEDIA_THUMBNAIL_SIDE', 480),
        'jpeg_quality' => (int) env('NOONGUN_MEDIA_JPEG_QUALITY', 90),
        'lossless_choice_megapixels' => (float) env('NOONGUN_MEDIA_LOSSLESS_CHOICE_MEGAPIXELS', 9),
        'concurrent_uploads' => (int) env('NOONGUN_MEDIA_CONCURRENT_UPLOADS', 2),
        'slot_wait_seconds' => (int) env('NOONGUN_MEDIA_SLOT_WAIT_SECONDS', 5),
        'slot_lease_seconds' => (int) env('NOONGUN_MEDIA_SLOT_LEASE_SECONDS', 120),
        'quota_bytes' => env('NOONGUN_MEDIA_QUOTA_BYTES'),
        'saas_quota_bytes' => 2 * 1024 * 1024 * 1024,
        'uploads_per_minute' => (int) env('NOONGUN_MEDIA_UPLOADS_PER_MINUTE', 30),
        'max_per_variant' => (int) env('NOONGUN_MEDIA_MAX_PER_VARIANT', 10),
        'unused_grace_hours' => (int) env('NOONGUN_MEDIA_UNUSED_GRACE_HOURS', 24),
        'orphan_file_hours' => (int) env('NOONGUN_MEDIA_ORPHAN_FILE_HOURS', 48),
    ],

    /*
    | Asking each platform whether the token of a connected channel is still
    | good, and recording the permissions and the expiry it reports. Every
    | active channel is checked once in "every_hours"; the scheduler queues
    | at most "channels_per_run" checks each hour. A channel is marked as
    | needing a reconnect only when the platform says so in so many words.
    | "queue" is the queue of the checks: the one for reading metrics, which
    | has a worker of its own, so a check never stands in front of a post.
    */

    'token_check' => [
        'enabled' => filter_var(env('NOONGUN_TOKEN_CHECK_ENABLED', true), FILTER_VALIDATE_BOOL),
        'every_hours' => (int) env('NOONGUN_TOKEN_CHECK_EVERY_HOURS', 24),
        'channels_per_run' => 50,
        'queue' => env('NOONGUN_INSIGHTS_QUEUE', 'insights'),
    ],

    /*
    | Reading the numbers of published posts (reactions, comments, shares,
    | clicks, reach). Only platforms whose adapter reads metrics are asked;
    | see docs/adr/0016-insights.md.
    |
    | "cadence" says how often a published post is read, by its age, as
    | "hours:minutes" pairs, comma separated: until the post is that many
    | hours old, read it every that many minutes. A post older than the last
    | pair is not read any more. The default reads every hour during the
    | first day, then once a day until the post is three weeks old.
    | "variants_per_run" is the most posts of one channel that one run of
    | the job reads. "rate_limit_percent" is the share of the platform's
    | rate limit for a channel that reading may use, so that publishing
    | always has calls left. "pause_minutes" is how long a channel is left
    | alone after the platform refused a read; a longer wait the platform
    | asks for is respected. "timeout" is the limit in seconds for one run
    | of the job. "queue" is the queue the job runs on; it has a supervisor
    | of its own in config/horizon.php. "gone_after" is how many times in a
    | row a platform must answer that a post is gone before it is not asked
    | about any more.
    |
    | "score" holds the weights of the engagement score, the one number
    | posts are compared by: each count times its weight, added up. Reach is
    | not part of it, so the score also works where reach is not available.
    |
    | "min_age_hours" is how long a post must have been out before it is
    | compared with other posts, and "min_measured_posts" is how many
    | measured posts of that age a channel needs before any of them is said
    | to have done well. Below either, drafting takes its examples by
    | recency alone. See docs/adr/0011-drafting-contract.md.
    */

    'insights' => [
        'enabled' => filter_var(env('NOONGUN_INSIGHTS_ENABLED', true), FILTER_VALIDATE_BOOL),
        'queue' => env('NOONGUN_INSIGHTS_QUEUE', 'insights'),
        'cadence' => env('NOONGUN_INSIGHTS_CADENCE', '24:60,504:1440'),
        'variants_per_run' => (int) env('NOONGUN_INSIGHTS_VARIANTS_PER_RUN', 25),
        // The most posts handed to a platform in one call; what came back
        // is stored after each call. A post that was never read is read
        // once when it is older than the cadence reaches but not older than
        // "backfill_days"; 0 turns that off.
        'variants_per_call' => 25,
        'backfill_days' => (int) env('NOONGUN_INSIGHTS_BACKFILL_DAYS', 365),
        'rate_limit_percent' => (int) env('NOONGUN_INSIGHTS_RATE_LIMIT_PERCENT', 20),
        'pause_minutes' => (int) env('NOONGUN_INSIGHTS_PAUSE_MINUTES', 60),
        'timeout' => (int) env('NOONGUN_INSIGHTS_TIMEOUT', 45),
        'gone_after' => (int) env('NOONGUN_INSIGHTS_GONE_AFTER', 3),
        'min_age_hours' => env('NOONGUN_INSIGHTS_MIN_AGE_HOURS', 48),
        'min_measured_posts' => env('NOONGUN_INSIGHTS_MIN_MEASURED_POSTS', 5),

        'score' => [
            'reactions' => env('NOONGUN_INSIGHTS_WEIGHT_REACTIONS', 1),
            'comments' => env('NOONGUN_INSIGHTS_WEIGHT_COMMENTS', 2),
            'shares' => env('NOONGUN_INSIGHTS_WEIGHT_SHARES', 3),
            'clicks' => env('NOONGUN_INSIGHTS_WEIGHT_CLICKS', 1),
        ],
    ],

    /*
    | Drafting with an LLM. "provider" is the provider a workspace uses until
    | its owner chooses another one. "offered" lists the providers an owner
    | may choose from, comma separated in NOONGUN_DRAFT_PROVIDERS; the
    | default provider is always among them, and a name without an entry
    | under "providers" is ignored. Each entry under "providers" names the
    | DraftGenerator class, the instance API key and the model; adding a
    | provider means one entry here. Model names, limits and prices are set
    | here and nowhere else. See docs/adr/0013-provider-per-workspace.md.
    |
    | "api_key" is the instance key of that provider, set by the operator. A
    | key stored for the instance in the database goes before it, and a
    | workspace's own key for that provider goes before both. A key is only
    | ever used with the provider it was stored for. "key_prefix" is how the
    | keys of a provider start; the key form uses it to refuse a key that
    | was pasted under the wrong provider. See
    | docs/adr/0011-drafting-contract.md.
    |
    | "max_tokens" limits one answer, including the tokens a model spends on
    | thinking. "timeout" is the limit in seconds for one call.
    | "prompt_version" names a folder under resources/prompts/draft/ and is
    | stored on every draft run. "effort" of a provider is how much work the
    | model puts into one answer (low, medium, high and so on); empty leaves
    | it to the provider's default.
    |
    | "prices" is in "currency" per million tokens, per provider and model,
    | and is only used to estimate the cost of a run. NOONGUN_DRAFT_PRICES
    | adds or replaces entries, as JSON in the same shape:
    | {"anthropic":{"some-model":{"input":1.5,"output":7.5}}}
    | A model without a price gives a run without a cost estimate.
    | "cached_input" and "cache_write" are optional prices for input tokens
    | a provider read from or wrote to its prompt cache; without them such
    | tokens are counted at the "input" price.
    |
    | "limits" bounds what "Propose a week" may spend. "posts_per_proposal"
    | is the most posts one proposal drafts, "runs_per_day" the most draft
    | runs a workspace may open in 24 hours, and "instance_runs_per_day" the
    | most all workspaces together may open on the instance key. Only runs
    | that reached a provider or are still open count. "max_attempts" is how many times
    | one planned post is asked for when the provider fails in a way worth
    | trying again, and "backoff" the wait in seconds before each retry,
    | comma separated; the last value repeats. "stuck_after_minutes" is how
    | long a draft run may stay unfinished before it is marked as failed.
    | "expected_output_tokens" is the size of a usual answer, thinking
    | included, for the expected cost shown before a proposal starts.
    | "lead_minutes" is how far ahead a slot time must be to get a draft, so
    | that it can be read and approved in time. "weeks_ahead" is how far
    | ahead a week can be proposed.
    |
    | "examples" sends texts the workspace approved along with a draft
    | request, so that a draft matches the voice and does not repeat what
    | was said. "per_channel" is how many for each target channel, at most
    | 10; 0 sends none. "max_characters" is the most characters the examples
    | of one target channel may hold together; a text is never cut. "top_share" is
    | the share of the examples of a channel, in percent, that goes to the
    | approved posts that did best instead of the most recent ones; 0 takes
    | only the most recent. "top_days" is how many days back a post may have
    | been published to be taken for how it did; 0 takes none. See
    | docs/adr/0011-drafting-contract.md.
    */

    'drafting' => [
        'provider' => env('NOONGUN_DRAFT_PROVIDER', 'anthropic'),
        'offered' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('NOONGUN_DRAFT_PROVIDERS', ''))))),
        'max_tokens' => (int) env('NOONGUN_DRAFT_MAX_TOKENS', 16000),
        'timeout' => (int) env('NOONGUN_DRAFT_TIMEOUT', 120),
        'prompt_version' => env('NOONGUN_DRAFT_PROMPT_VERSION', 'v3'),
        'currency' => env('NOONGUN_DRAFT_PRICE_CURRENCY', 'USD'),

        'providers' => [
            'anthropic' => [
                'label' => 'Anthropic',
                'generator' => 'App\\Domain\\Drafting\\Generators\\PrismDraftGenerator',
                'api_key' => env('ANTHROPIC_API_KEY'),
                'model' => env('NOONGUN_DRAFT_ANTHROPIC_MODEL', 'claude-opus-5-5'),
                'effort' => env('NOONGUN_DRAFT_ANTHROPIC_EFFORT'),
                'key_prefix' => 'sk-ant-',
            ],
            'openai' => [
                'label' => 'OpenAI',
                'generator' => 'App\\Domain\\Drafting\\Generators\\PrismDraftGenerator',
                'api_key' => env('OPENAI_API_KEY'),
                'model' => env('NOONGUN_DRAFT_OPENAI_MODEL', 'gpt-6.2-sol'),
                'effort' => env('NOONGUN_DRAFT_OPENAI_EFFORT'),
                'key_prefix' => 'sk-',
            ],
        ],

        'prices' => array_replace_recursive(
            [
                'anthropic' => [
                    'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00],
                    'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00],
                    'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50],
                ],
                'openai' => [
                    'gpt-6.2-astra' => ['input' => 8.00, 'output' => 40.00, 'cached_input' => 0.40, 'cache_write' => 10.00],
                    'gpt-6.2-sol' => ['input' => 2.00, 'output' => 10.00, 'cached_input' => 0.10, 'cache_write' => 2.50],
                    'gpt-6.1-terra' => ['input' => 1.00, 'output' => 5.00, 'cached_input' => 0.05, 'cache_write' => 1.25],
                    'gpt-6-luna' => ['input' => 0.10, 'output' => 0.50, 'cached_input' => 0.01, 'cache_write' => 0.125],
                ],
            ],
            (array) json_decode((string) env('NOONGUN_DRAFT_PRICES', '{}'), true),
        ),

        'examples' => [
            'per_channel' => env('NOONGUN_DRAFT_EXAMPLES', 5),
            'max_characters' => env('NOONGUN_DRAFT_EXAMPLES_MAX_CHARS', 6000),
            'top_share' => env('NOONGUN_DRAFT_EXAMPLES_TOP_SHARE', 50),
            'top_days' => env('NOONGUN_DRAFT_EXAMPLES_TOP_DAYS', 90),
        ],

        'limits' => [
            'posts_per_proposal' => (int) env('NOONGUN_DRAFT_MAX_POSTS_PER_PROPOSAL', 14),
            'runs_per_day' => (int) env('NOONGUN_DRAFT_MAX_RUNS_PER_DAY', 50),
            'instance_runs_per_day' => (int) env('NOONGUN_DRAFT_MAX_INSTANCE_RUNS_PER_DAY', 200),
            'max_attempts' => (int) env('NOONGUN_DRAFT_MAX_ATTEMPTS', 3),
            'backoff' => array_map(intval(...), explode(',', (string) env('NOONGUN_DRAFT_BACKOFF', '30,120'))),
            'stuck_after_minutes' => (int) env('NOONGUN_DRAFT_STUCK_AFTER_MINUTES', 6),
            'expected_output_tokens' => (int) env('NOONGUN_DRAFT_EXPECTED_OUTPUT_TOKENS', 1500),
            'lead_minutes' => (int) env('NOONGUN_DRAFT_LEAD_MINUTES', 60),
            'weeks_ahead' => 8,
        ],
    ],

];
