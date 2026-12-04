<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ChevronLeft } from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    watch,
} from 'vue';
import PostNumbers from '@/components/insights/PostNumbers.vue';
import InputError from '@/components/InputError.vue';
import PostStateBadge from '@/components/posts/PostStateBadge.vue';
import PostTexts from '@/components/posts/PostTexts.vue';
import RewritePanel from '@/components/posts/RewritePanel.vue';
import VariantColumn from '@/components/posts/VariantColumn.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { usePostActions } from '@/composables/usePostActions';
import { imageCount } from '@/lib/media';
import { formatDateTime, problemList, useWorkspaceTimezone } from '@/lib/posts';
import { atNoon, voice } from '@/lib/voice';
import { index as channelsIndex } from '@/routes/channels';
import {
    approve,
    create,
    destroy,
    reject,
    reopen,
    retry,
    schedule,
    store,
    unschedule,
    update,
} from '@/routes/posts';
import { index as queue } from '@/routes/queue';
import type {
    ChannelOption,
    CopyKind,
    MediaInput,
    MediaItem,
    Post,
    PostOrigin,
    UploadRules,
    RewriteOfText,
    RewriteOptions,
} from '@/types/posts';
import type { PostInsights, Reading } from '@/types/insights';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Queue',
                href: queue(),
            },
            {
                title: 'Post',
                href: '#',
            },
        ],
    },
});

/**
 * What is true of the examples a draft was written with: how many there
 * were, how many of them were chosen for how they did, whether the model
 * was told which, and how many more did not fit.
 */
function examplesLine(origin: PostOrigin): string {
    const chosen = origin.examples_by_performance;
    const leftOut = origin.examples_performance_left_out;
    const parts = [
        `Written with ${
            origin.examples === 1
                ? '1 earlier post as an example'
                : `${origin.examples} earlier posts as examples`
        }${
            chosen > 0
                ? `, ${chosen} of them chosen because they did well.`
                : ' of your voice.'
        }`,
    ];

    if (chosen > 0 && !origin.examples_performance_marked) {
        parts.push(
            chosen === 1
                ? 'The model was not told which one.'
                : 'The model was not told which ones.',
        );
    }

    if (leftOut > 0) {
        parts.push(
            leftOut === 1
                ? '1 more that was chosen for doing well was left out, because of the character limit for examples.'
                : `${leftOut} more that were chosen for doing well were left out, because of the character limit for examples.`,
        );
    }

    return parts.join(' ');
}

const props = defineProps<{
    post: Post | null;
    channels: ChannelOption[];
    /** A planned time to start a new post with, on the workspace clock. */
    planned: string | null;
    /** The next 12:00 on the workspace clock, for the choice of noon. */
    noon: string;
    /** Where an image is uploaded to and what this instance takes. */
    uploads: UploadRules;
    /** How the texts that are on a platform did. Null before that. */
    insights: PostInsights | null;
    reading: Reading | null;
    /** Rewrites of the texts of this post. Null for a new post. */
    rewrites: RewriteOptions | null;
}>();

type VariantFields = {
    channel_id: number;
    body: string;
    link: string;
    link_title: string;
    link_description: string;
    /** The images in order. Always sent: an empty list takes them all off. */
    media: MediaInput[];
};

const timezone = useWorkspaceTimezone();
const { busy, errors: refused, run } = usePostActions();

const post = computed(() => props.post);
const isNew = computed(() => props.post === null);
const editable = computed(() => props.post === null || props.post.can.update);

// Variants that are already on their platform stay as they are, also when
// the rest of the post is a draft again.
const lockedVariants = computed(() =>
    (props.post?.variants ?? []).filter((variant) => variant.published),
);
const lockedChannelIds = computed(() =>
    lockedVariants.value.map((variant) => variant.channel_id),
);
const usedChannelIds = computed(() =>
    (props.post?.variants ?? []).map((variant) => variant.channel_id),
);

const offered = computed(() =>
    props.channels.filter(
        (channel) => !lockedChannelIds.value.includes(channel.id),
    ),
);

function selectable(channel: ChannelOption): boolean {
    return channel.can_publish || usedChannelIds.value.includes(channel.id);
}

function fieldsFromServer(): {
    scheduled_at: string;
    variants: VariantFields[];
} {
    if (props.post === null) {
        const usable = props.channels.filter((channel) => channel.can_publish);

        return {
            scheduled_at: props.planned ?? '',
            // With a single channel there is nothing to choose.
            variants:
                usable.length === 1
                    ? [
                          {
                              channel_id: usable[0].id,
                              body: '',
                              link: '',
                              link_title: '',
                              link_description: '',
                              media: [],
                          },
                      ]
                    : [],
        };
    }

    return {
        scheduled_at: props.post.scheduled_local ?? '',
        variants: props.post.variants
            .filter((variant) => !variant.published)
            .map((variant) => ({
                channel_id: variant.channel_id,
                body: variant.body,
                link: variant.link ?? '',
                link_title: variant.link_title ?? '',
                link_description: variant.link_description ?? '',
                media: variant.media.map((image) => ({
                    id: image.id,
                    alt_text: image.alt_text ?? '',
                })),
            })),
    };
}

const form = useForm(fieldsFromServer());

// Every image this page has seen, by id: those on the post and those
// uploaded since. A text names its images by id, so that the same file can
// be on several channels.
const library = reactive<Record<number, MediaItem>>({});

function rememberImage(image: MediaItem): void {
    library[image.id] = {
        id: image.id,
        url: image.url,
        thumb_url: image.thumb_url,
        mime: image.mime,
        byte_size: image.byte_size,
        width: image.width,
        height: image.height,
    };
}

function rememberServerImages(): void {
    props.post?.variants.forEach((variant) =>
        variant.media.forEach(rememberImage),
    );
}

rememberServerImages();

// How many uploads are under way, by channel. A draft is not saved or
// approved while a file is still on its way.
const uploadsRunning = reactive<Record<number, number>>({});
const uploading = computed(() =>
    Object.values(uploadsRunning).some((count) => count > 0),
);

// What the server holds changed (saved, approved, edited by someone else):
// show that. A refused save changes nothing there, so typing is kept.
const serverKey = computed(() =>
    props.post
        ? `${props.post.id}:${props.post.state}:${props.post.version}`
        : 'new',
);

const scheduleAt = ref(props.post?.scheduled_local ?? '');

watch(serverKey, () => {
    rememberServerImages();
    form.defaults(fieldsFromServer());
    form.reset();
    form.clearErrors();
    scheduleAt.value = props.post?.scheduled_local ?? '';
});

function channel(id: number): ChannelOption | undefined {
    return props.channels.find((candidate) => candidate.id === id);
}

function isChosen(id: number): boolean {
    return form.variants.some((variant) => variant.channel_id === id);
}

// A text whose outcome on its platform is unknown stays on the post
// whatever is sent (ADR 0009), so the page does not offer to take it off.
const keptChannelIds = computed(() =>
    (props.post?.variants ?? [])
        .filter((variant) => !variant.published && variant.outcome_unknown)
        .map((variant) => variant.channel_id),
);

function removable(id: number): boolean {
    return !keptChannelIds.value.includes(id);
}

// The errors of a refused save are keyed by the position of a text. Once
// a column is added or taken off they would point at another column.
function clearVariantErrors(): void {
    const keys = Object.keys(form.errors).filter((key) =>
        key.startsWith('variants'),
    );

    if (keys.length) {
        form.clearErrors(...(keys as never[]));
    }
}

function maxImages(channelId: number): number {
    return channel(channelId)?.media.max_items ?? 0;
}

// The images of another text as this channel can take them: the same
// files, each with the description typed so far, as many as it takes.
function imagesFor(channelId: number, images: MediaInput[]): MediaInput[] {
    return images
        .slice(0, maxImages(channelId))
        .map((image) => ({ id: image.id, alt_text: image.alt_text }));
}

function sameImages(a: MediaInput[], b: MediaInput[]): boolean {
    return (
        a.length === b.length &&
        a.every(
            (image, index) =>
                image.id === b[index].id &&
                image.alt_text === b[index].alt_text,
        )
    );
}

function addChannel(id: number): void {
    if (isChosen(id)) {
        return;
    }

    // A further channel starts from the first text and its images, to be
    // adjusted. The card of a link is only for a platform that shows one,
    // and the images only for one that takes them, as many as it takes.
    const first = form.variants[0];
    const card = (channel(id)?.link_title_length ?? null) !== null;

    form.variants.push({
        channel_id: id,
        body: first?.body ?? '',
        link: first?.link ?? '',
        link_title: card ? (first?.link_title ?? '') : '',
        link_description: card ? (first?.link_description ?? '') : '',
        media: imagesFor(id, first?.media ?? []),
    });

    clearVariantErrors();
}

// Where the keyboard goes when a dialog of this page closes.
const focusAfterDialog = ref<string | null>(null);

function focusElement(id: string): void {
    void nextTick(() => document.getElementById(id)?.focus());
}

function removeChannel(id: number): void {
    form.variants = form.variants.filter(
        (variant) => variant.channel_id !== id,
    );

    delete uploadsRunning[id];
    clearVariantErrors();
    // The column is gone. Its tick box is where it can be brought back.
    focusElement(`channel-option-${id}`);
}

// The images of a column are lost with it when no other column has the
// same ones with the same descriptions. The files stay stored for a day,
// but this page has no list to pick them from again.
function losesImages(variant: VariantFields): boolean {
    return (
        variant.media.length > 0 &&
        !form.variants.some(
            (other) =>
                other.channel_id !== variant.channel_id &&
                sameImages(other.media, variant.media),
        )
    );
}

// Taking a column off throws its text away. That is asked about when the
// text is nowhere else: no other column holds the same, or it was changed
// since it was saved.
function losesText(variant: VariantFields): boolean {
    if (variant.body.trim() === '') {
        return false;
    }

    const elsewhere = form.variants.some(
        (other) =>
            other.channel_id !== variant.channel_id &&
            other.body === variant.body,
    );
    const saved = props.post?.variants.find(
        (candidate) => candidate.channel_id === variant.channel_id,
    );

    return !elsewhere || (saved !== undefined && saved.body !== variant.body);
}

const removing = ref<number | null>(null);
// What goes with the column that is being taken off.
const removingLoses = ref<CopyKind>('text');

function requestRemoval(id: number): void {
    const variant = form.variants.find(
        (candidate) => candidate.channel_id === id,
    );

    if (!variant || !removable(id)) {
        return;
    }

    const text = losesText(variant);
    const images = losesImages(variant);

    if (text || images) {
        removing.value = id;
        removingLoses.value =
            text && images ? 'both' : text ? 'text' : 'images';
        confirming.value = 'remove-channel';

        return;
    }

    removeChannel(id);
}

function onChannelTicked(id: number, event: Event): void {
    const box = event.target as HTMLInputElement;

    if (box.checked) {
        addChannel(id);

        return;
    }

    // The box follows the post, not the click: it stays ticked until the
    // column is really taken off.
    box.checked = true;
    requestRemoval(id);
}

const copying = ref<{ from: number; into: number; what: CopyKind } | null>(
    null,
);

function variantFor(channelId: number): VariantFields | undefined {
    return form.variants.find(
        (candidate) => candidate.channel_id === channelId,
    );
}

function copyInto(into: number, from: number, what: CopyKind): void {
    const target = variantFor(into);
    const source = variantFor(from);

    if (!target || !source) {
        return;
    }

    if (what !== 'images') {
        target.body = source.body;
    }

    if (what !== 'text') {
        target.media = imagesFor(into, source.media);
    }
}

const copiedWords = computed(() => {
    switch (copying.value?.what) {
        case 'images':
            return 'images';
        case 'both':
            return 'text and images';
        default:
            return 'text';
    }
});

// Where the keyboard goes after a copy: to what was copied in.
function copiedInto(into: number, what: CopyKind): string {
    return what === 'images' ? `images-${into}` : `body-${into}`;
}

function requestCopy(into: number, from: number, what: CopyKind): void {
    const target = variantFor(into);
    const source = variantFor(from);

    if (!target || !source) {
        return;
    }

    const text = what !== 'images' && target.body !== source.body;
    const images =
        what !== 'text' &&
        !sameImages(target.media, imagesFor(into, source.media));

    if (!text && !images) {
        return;
    }

    // Asked about when something typed or added would be replaced.
    if (
        (text && target.body.trim() !== '') ||
        (images && target.media.length > 0)
    ) {
        copying.value = { from, into, what };
        confirming.value = 'copy-text';

        return;
    }

    copyInto(into, from, what);
    focusElement(copiedInto(into, what));
}

// The same image on another channel is the same file: only its id is
// added there, with the description typed so far as a start.
function shareImage(from: number, mediaId: number, targets: number[]): void {
    const image = variantFor(from)?.media.find(
        (candidate) => candidate.id === mediaId,
    );

    if (!image) {
        return;
    }

    targets.forEach((channelId) => {
        const target = variantFor(channelId);

        if (
            target &&
            target.media.length < maxImages(channelId) &&
            !target.media.some((candidate) => candidate.id === mediaId)
        ) {
            target.media = [
                ...target.media,
                { id: mediaId, alt_text: image.alt_text },
            ];
        }
    });
}

function channelName(id: number | null | undefined): string {
    return (id != null ? channel(id)?.display_name : undefined) ?? '';
}

function fieldError(key: string): string | undefined {
    return (form.errors as Record<string, string | undefined>)[key];
}

// One column per chosen channel, in the order the channels were chosen.
const columns = computed(() =>
    form.variants.flatMap((variant, position) => {
        const option = channel(variant.channel_id);

        return option ? [{ variant, position, option }] : [];
    }),
);

function othersFor(channelId: number): {
    channel_id: number;
    name: string;
    body: string;
    media: MediaInput[];
    max_items: number;
}[] {
    return columns.value
        .filter((column) => column.variant.channel_id !== channelId)
        .map((column) => ({
            channel_id: column.variant.channel_id,
            name: column.option.display_name,
            body: column.variant.body,
            media: column.variant.media,
            max_items: column.option.media.max_items,
        }));
}

// The text of a channel as it is saved, to tell what is new in its column.
// The rewrites of the saved text of a channel: there are none for a text
// that is not saved yet or that is already on its platform.
function rewriteFor(
    channelId: number,
): { variantId: number; text: RewriteOfText } | null {
    const saved = savedVariant(channelId);
    const text = saved ? props.rewrites?.texts[saved.id] : undefined;

    if (!saved || !text) {
        return null;
    }

    return text.state === 'idle' && !props.rewrites?.can
        ? null
        : { variantId: saved.id, text };
}

// The text a taken rewrite replaced in the field, by channel, so that it
// can be put back while the new one is still what the field holds.
const replacedByRewrite = ref<
    Record<number, { earlier: string; taken: string }>
>({});

function takeRewrite(variant: VariantFields, body: string): void {
    replacedByRewrite.value[variant.channel_id] = {
        earlier: variant.body,
        taken: body,
    };
    variant.body = body;
}

function restoreText(variant: VariantFields): void {
    const replaced = replacedByRewrite.value[variant.channel_id];

    if (replaced) {
        variant.body = replaced.earlier;
        delete replacedByRewrite.value[variant.channel_id];
    }
}

function savedVariant(channelId: number) {
    return props.post?.variants.find(
        (variant) => variant.channel_id === channelId && !variant.published,
    );
}

function savedLinkFor(
    channelId: number,
): { typed: string; sent: string } | null {
    const saved = savedVariant(channelId);

    return saved?.link != null && saved.link_as_sent !== null
        ? { typed: saved.link, sent: saved.link_as_sent }
        : null;
}

// What the readiness check said about the images of a saved text, keyed
// as VariantImages reads it. It was said about what is saved, so it is
// left out while the draft has changes.
function imageProblemsFor(channelId: number): Record<string, string> {
    const saved = savedVariant(channelId);

    if (!props.post || !saved || form.isDirty) {
        return {};
    }

    const prefix = `variants.${saved.id}.media`;
    const found: Record<string, string> = {};

    Object.entries(props.post.problems).forEach(([key, messages]) => {
        if (key === prefix) {
            found[''] = messages.join(' ');
        } else if (key.startsWith(`${prefix}.`)) {
            found[key.slice(prefix.length + 1)] = messages.join(' ');
        }
    });

    return found;
}

// One description for an image on several channels. What is typed in one
// column is typed in every other column where the description of the same
// image is still empty or still the same. A column whose description was
// changed on its own keeps its own.
function describeImage(from: number, mediaId: number, text: string): void {
    const before = variantFor(from)?.media.find(
        (image) => image.id === mediaId,
    )?.alt_text;

    if (before === undefined) {
        return;
    }

    form.variants.forEach((variant) => {
        variant.media = variant.media.map((image) =>
            image.id === mediaId &&
            (variant.channel_id === from ||
                image.alt_text === '' ||
                image.alt_text === before)
                ? { id: image.id, alt_text: text }
                : image,
        );
    });
}

// Brings every column back in step with the description of one.
function describeImageEverywhere(from: number, mediaId: number): void {
    const text = variantFor(from)?.media.find(
        (image) => image.id === mediaId,
    )?.alt_text;

    if (text === undefined) {
        return;
    }

    form.variants.forEach((variant) => {
        variant.media = variant.media.map((image) =>
            image.id === mediaId ? { id: image.id, alt_text: text } : image,
        );
    });
}

// The order is kept per channel. This puts the images the other channels
// share with one channel in its order; what only they have keeps its place
// after those.
function orderImagesEverywhere(from: number): void {
    const order = (variantFor(from)?.media ?? []).map((image) => image.id);

    form.variants.forEach((variant) => {
        if (variant.channel_id === from) {
            return;
        }

        const place = (id: number, own: number): number =>
            order.includes(id) ? order.indexOf(id) : order.length + own;

        variant.media = variant.media
            .map((image, own) => ({ image, at: place(image.id, own) }))
            .sort((a, b) => a.at - b.at)
            .map((entry) => entry.image);
    });
}

// The images a refused save said no longer exist, by channel. An upload
// that is on no saved post is removed after a day, so a draft left open
// over a weekend can name images that are gone. The refusal names them by
// their place in what was sent, which is read here before anything moves.
const goneImages = ref<Record<number, number[]>>({});

watch(
    () => form.errors,
    (errors) => {
        const found: Record<number, number[]> = {};

        Object.keys(errors).forEach((key) => {
            const match = /^variants\.(\d+)\.media\.(\d+)\.id$/.exec(key);
            const variant = match ? form.variants[Number(match[1])] : undefined;
            const image = match ? variant?.media[Number(match[2])] : undefined;

            if (variant && image) {
                (found[variant.channel_id] ??= []).push(image.id);
            }
        });

        goneImages.value = found;
    },
    { deep: true },
);

// A file dropped beside a column would be opened by the browser, and the
// page with its draft would be gone. Nothing is dropped outside a column,
// and while files are held over the page it says where they go.
const filesOverPage = ref(0);

function carriesFiles(event: DragEvent): boolean {
    return Array.from(event.dataTransfer?.types ?? []).includes('Files');
}

function onPageDragEnter(event: DragEvent): void {
    if (carriesFiles(event)) {
        filesOverPage.value++;
    }
}

function onPageDragLeave(event: DragEvent): void {
    if (carriesFiles(event)) {
        filesOverPage.value = Math.max(0, filesOverPage.value - 1);
    }
}

function onPageDragOver(event: DragEvent): void {
    // A column that takes the files has said so already.
    if (carriesFiles(event) && !event.defaultPrevented) {
        event.preventDefault();

        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'none';
        }
    }
}

function onPageDrop(event: DragEvent): void {
    filesOverPage.value = 0;

    if (carriesFiles(event) && !event.defaultPrevented) {
        event.preventDefault();
    }
}

// What a refused save said about the images of the text at a position.
function mediaErrors(position: number): string[] {
    const prefix = `variants.${position}.media`;

    return Object.entries(form.errors as Record<string, string>)
        .filter(([key]) => key === prefix || key.startsWith(`${prefix}.`))
        .map(([, message]) => message);
}

// With more than one text the columns take the width of the page, and the
// status and the actions follow below them until the screen is very wide.
const sideBySide = computed(
    () =>
        (editable.value
            ? form.variants.length
            : (props.post?.variants.length ?? 0)) > 1,
);

function save(): void {
    if (!editable.value || uploading.value) {
        return;
    }

    if (props.post) {
        form.put(update.url({ post: props.post.id }), { preserveScroll: true });
    } else {
        form.post(store.url());
    }
}

const problems = computed(() => (props.post ? problemList(props.post) : []));
const advice = computed(() =>
    props.post ? Object.values(props.post.advice).flat() : [],
);

// A refusal about the time is shown at the time field. Every other refusal,
// and the one about the time when the page has no time field, goes in the
// list under the status, so that no refusal is ever silent.
const hasTimeField = computed(
    () => editable.value || (props.post?.can.schedule ?? false),
);
const refusedMessages = computed(() =>
    Object.entries(refused.value)
        .filter(([key]) => !(key === 'scheduled_at' && hasTimeField.value))
        .map(([, message]) => message),
);

type Confirmation =
    | 'delete'
    | 'reopen'
    | 'publish-now'
    | 'retry'
    | 'remove-channel'
    | 'copy-text';

const confirming = ref<Confirmation | null>(null);
// What the dialog shows. Kept while it closes, so its text does not change
// on the way out.
const dialog = ref<Confirmation>('reopen');
// Sending again needs this ticked: the user has looked at the channel.
const checkedChannel = ref(false);

watch(confirming, (kind) => {
    if (kind !== null) {
        dialog.value = kind;
        checkedChannel.value = false;
    }
});

// A refusal is shown on the page, so the dialog must not stay in front of it.
watch(refused, (messages) => {
    if (Object.keys(messages).length > 0) {
        confirming.value = null;
    }
});

// The channels a publish or a retry would send to: every one that does not
// have the post yet.
const pending = computed(() =>
    (props.post?.variants ?? []).filter((variant) => !variant.published),
);
const pendingNames = computed(() =>
    pending.value.map((variant) => variant.channel_name).join(', '),
);
// Sending again can make a second copy only where a platform was called
// and nothing says how that ended. Where the attempt stopped before a post
// was made, for example on an image that could not be uploaded, nothing is
// in doubt and nothing has to be looked at first.
const unsure = computed(() =>
    pending.value.filter((variant) => variant.outcome_unknown),
);
const unsureNames = computed(() =>
    unsure.value.map((variant) => variant.channel_name).join(', '),
);
const certainNames = computed(() =>
    pending.value
        .filter((variant) => !variant.outcome_unknown)
        .map((variant) => variant.channel_name)
        .join(', '),
);
const pendingHasImages = computed(() =>
    pending.value.some((variant) => variant.media.length > 0),
);

function act(
    key: string,
    url: string,
    data: Record<string, string | boolean> = {},
): void {
    run(key, 'post', url, data, () => (confirming.value = null));
}

function approveNow(): void {
    if (props.post) {
        act('approve', approve.url({ post: props.post.id }), {
            version: props.post.version,
        });
    }
}

function requestReopen(): void {
    if (!props.post) {
        return;
    }

    if (props.post.state === 'rejected') {
        act('reopen', reopen.url({ post: props.post.id }));
    } else {
        confirming.value = 'reopen';
    }
}

// A dialog gives the keyboard back to what opened it. When that is gone,
// or the work goes on elsewhere, it is sent there instead.
function onDialogClosed(event: Event): void {
    const id = focusAfterDialog.value;
    const element = id !== null ? document.getElementById(id) : null;

    focusAfterDialog.value = null;

    if (element) {
        event.preventDefault();
        element.focus();
    }
}

function confirm(): void {
    if (confirming.value === 'remove-channel') {
        if (removing.value !== null) {
            focusAfterDialog.value = `channel-option-${removing.value}`;
            removeChannel(removing.value);
        }

        confirming.value = null;

        return;
    }

    if (confirming.value === 'copy-text') {
        if (copying.value !== null) {
            focusAfterDialog.value = copiedInto(
                copying.value.into,
                copying.value.what,
            );
            copyInto(
                copying.value.into,
                copying.value.from,
                copying.value.what,
            );
        }

        confirming.value = null;

        return;
    }

    if (!props.post) {
        return;
    }

    if (confirming.value === 'delete') {
        run('delete', 'delete', destroy.url({ post: props.post.id }));
    } else if (confirming.value === 'reopen') {
        act('reopen', reopen.url({ post: props.post.id }));
    } else if (confirming.value === 'publish-now') {
        act('publish-now', schedule.url({ post: props.post.id }), {
            now: true,
        });
    } else if (
        confirming.value === 'retry' &&
        (checkedChannel.value || unsure.value.length === 0)
    ) {
        act('retry', retry.url({ post: props.post.id }));
    }
}

// Leaving with text or images that are not saved asks first, and so does
// leaving while a file is still being uploaded. Saving and the state
// changes are not GET requests and pass.
const unsaved = computed(
    () => editable.value && (form.isDirty || uploading.value),
);

const stopGuard = router.on('before', (event) => {
    if (!unsaved.value || event.detail.visit.method !== 'get') {
        return;
    }

    return window.confirm(
        'This post has changes that are not saved. Leave without saving them?',
    );
});

function warnOnUnload(event: BeforeUnloadEvent): void {
    if (unsaved.value) {
        event.preventDefault();
    }
}

onMounted(() => {
    window.addEventListener('beforeunload', warnOnUnload);
    window.addEventListener('dragenter', onPageDragEnter);
    window.addEventListener('dragleave', onPageDragLeave);
    window.addEventListener('dragover', onPageDragOver);
    window.addEventListener('drop', onPageDrop);
});

onBeforeUnmount(() => {
    stopGuard();
    window.removeEventListener('beforeunload', warnOnUnload);
    window.removeEventListener('dragenter', onPageDragEnter);
    window.removeEventListener('dragleave', onPageDragLeave);
    window.removeEventListener('dragover', onPageDragOver);
    window.removeEventListener('drop', onPageDrop);
});

const status = computed(() => {
    const current = props.post;

    if (!current) {
        return 'A new draft. Nothing is published until it is approved.';
    }

    const when = current.scheduled_at
        ? formatDateTime(current.scheduled_at, timezone.value)
        : null;

    switch (current.state) {
        case 'draft':
            return 'A draft. Nothing is published until it is approved.';
        case 'approved':
            return 'Approved, but not on the schedule. It is not sent until it has a firing time.';
        case 'scheduled':
            return `Approved and scheduled. It fires ${when}.`;
        case 'publishing':
            return 'It is being published now.';
        case 'published':
            return 'Published on every channel.';
        case 'failed':
            return 'It was not published on every channel. Each channel says why.';
        case 'rejected':
            return 'Rejected. It is kept for reference and can be returned to draft.';
        default:
            return '';
    }
});

const locked = computed(() => {
    switch (props.post?.state) {
        case 'approved':
        case 'scheduled':
            return 'The text is locked, because what was approved is exactly what is published. To change it, return the post to draft. That removes the approval, and the post must be approved again.';
        case 'failed':
            return 'The text is locked. You can send it again as it is, or return it to draft to change it. A draft must be approved again.';
        case 'rejected':
            return 'Return the post to draft to work on it again.';
        default:
            return null;
    }
});
</script>

<template>
    <Head :title="isNew ? 'New post' : 'Post'" />

    <form
        class="flex flex-1 flex-col gap-5.5 px-4 pt-2 pb-12 md:px-8 lg:px-11"
        @submit.prevent="save"
    >
        <header class="flex flex-wrap items-center justify-between gap-3.5">
            <div class="flex flex-wrap items-center gap-3.5">
                <Button size="sm" variant="outline" as-child>
                    <Link :href="queue()" aria-label="Back to the queue">
                        <ChevronLeft />
                        Queue
                    </Link>
                </Button>
                <h1 class="text-title">
                    {{ isNew ? 'New post' : 'Post' }}
                </h1>
            </div>
            <PostStateBadge v-if="post" :state="post.state" size="large" />
        </header>

        <div
            class="grid items-start gap-5.5"
            :class="
                sideBySide
                    ? '2xl:grid-cols-[minmax(0,1fr)_22rem]'
                    : 'lg:grid-cols-[minmax(0,1fr)_22rem]'
            "
        >
            <div class="grid content-start gap-4">
                <template v-if="editable">
                    <section
                        v-if="channels.length === 0"
                        class="rounded-2xl bg-card p-5.5 shadow-xs"
                        data-test="no-channels"
                    >
                        <h2 class="text-heading">No channel is connected</h2>
                        <p class="mt-1 text-muted-foreground">
                            A post is written for a channel. Connect one first.
                        </p>
                        <Button class="mt-4" variant="outline" as-child>
                            <Link :href="channelsIndex()">Go to Channels</Link>
                        </Button>
                    </section>

                    <fieldset
                        v-else
                        class="grid min-w-0 gap-2 rounded-2xl bg-card p-5.5 shadow-xs"
                    >
                        <legend class="sr-only">Channels</legend>
                        <p
                            class="text-sm text-muted-foreground"
                            aria-hidden="true"
                        >
                            Channels
                        </p>
                        <div class="grid divide-y divide-border">
                            <label
                                v-for="option in offered"
                                :key="option.id"
                                class="-mx-2 flex min-h-11 items-start gap-3 rounded-md px-2 py-2.5"
                                :class="
                                    selectable(option)
                                        ? 'cursor-pointer hover:bg-accent/50'
                                        : 'text-muted-foreground'
                                "
                            >
                                <input
                                    :id="`channel-option-${option.id}`"
                                    type="checkbox"
                                    class="mt-0.5 size-5 shrink-0 accent-primary"
                                    :checked="isChosen(option.id)"
                                    :disabled="
                                        !selectable(option) ||
                                        (isChosen(option.id) &&
                                            !removable(option.id))
                                    "
                                    :data-test="`channel-${option.id}`"
                                    @change="onChannelTicked(option.id, $event)"
                                />
                                <span class="grid gap-0.5">
                                    <span>
                                        {{ option.display_name }}
                                        <span class="text-muted-foreground">
                                            - {{ option.platform_label }}
                                        </span>
                                    </span>
                                    <span
                                        v-if="option.problem"
                                        class="text-sm"
                                        :class="
                                            isChosen(option.id)
                                                ? 'text-destructive'
                                                : ''
                                        "
                                    >
                                        {{ option.problem }}
                                    </span>
                                    <span
                                        v-if="!removable(option.id)"
                                        class="text-sm text-muted-foreground"
                                        :data-test="`channel-kept-${option.id}`"
                                    >
                                        This channel was called for this post
                                        and may hold it, so its text stays on
                                        the post.
                                    </span>
                                </span>
                            </label>
                        </div>
                        <p
                            v-if="offered.length > 1"
                            class="text-sm text-muted-foreground"
                            data-test="channels-hint"
                        >
                            One post, a text for each channel you tick. A
                            channel you add starts from the first text and its
                            images, and each is then changed by itself.
                        </p>
                        <InputError :message="fieldError('variants')" />
                    </fieldset>

                    <p
                        v-if="columns.length && filesOverPage > 0"
                        class="rounded-lg bg-secondary px-4 py-3 text-base"
                        role="status"
                        data-test="drop-hint"
                    >
                        Drop images on the column of the channel they are for.
                        Nothing is added outside a column.
                    </p>

                    <div
                        v-if="columns.length"
                        class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,20rem),1fr))] items-start gap-4"
                        data-test="variant-columns"
                    >
                        <VariantColumn
                            v-for="column in columns"
                            :key="column.variant.channel_id"
                            v-model:body="column.variant.body"
                            v-model:link="column.variant.link"
                            v-model:link-title="column.variant.link_title"
                            v-model:link-description="
                                column.variant.link_description
                            "
                            v-model:media="column.variant.media"
                            :channel="column.option"
                            :others="othersFor(column.variant.channel_id)"
                            :uploads="uploads"
                            :library="library"
                            :saved-media-ids="
                                savedVariant(
                                    column.variant.channel_id,
                                )?.media.map((image) => image.id) ?? []
                            "
                            :saved-link="
                                savedLinkFor(column.variant.channel_id)
                            "
                            :campaign="
                                savedVariant(column.variant.channel_id)
                                    ?.link_campaign ?? null
                            "
                            :gone-media-ids="
                                goneImages[column.variant.channel_id] ?? []
                            "
                            :suggested-alt-text="post?.origin?.alt_text ?? null"
                            :image-problems="
                                imageProblemsFor(column.variant.channel_id)
                            "
                            :errors="{
                                media: mediaErrors(column.position),
                                body: fieldError(
                                    `variants.${column.position}.body`,
                                ),
                                channel: fieldError(
                                    `variants.${column.position}.channel_id`,
                                ),
                                link: fieldError(
                                    `variants.${column.position}.link`,
                                ),
                                linkTitle: fieldError(
                                    `variants.${column.position}.link_title`,
                                ),
                                linkDescription: fieldError(
                                    `variants.${column.position}.link_description`,
                                ),
                            }"
                            :removable="removable(column.variant.channel_id)"
                            :data-test="`text-${column.variant.channel_id}`"
                            @remove="requestRemoval(column.variant.channel_id)"
                            @copy="
                                (from: number, what: CopyKind) =>
                                    requestCopy(
                                        column.variant.channel_id,
                                        from,
                                        what,
                                    )
                            "
                            @uploaded="rememberImage"
                            @share="
                                (mediaId: number, targets: number[]) =>
                                    shareImage(
                                        column.variant.channel_id,
                                        mediaId,
                                        targets,
                                    )
                            "
                            @describe="
                                (mediaId: number, text: string) =>
                                    describeImage(
                                        column.variant.channel_id,
                                        mediaId,
                                        text,
                                    )
                            "
                            @describe-all="
                                (mediaId: number) =>
                                    describeImageEverywhere(
                                        column.variant.channel_id,
                                        mediaId,
                                    )
                            "
                            @order-all="
                                orderImagesEverywhere(column.variant.channel_id)
                            "
                            @uploading="
                                (count: number) =>
                                    (uploadsRunning[column.variant.channel_id] =
                                        count)
                            "
                        >
                            <template
                                v-if="
                                    post &&
                                    rewrites &&
                                    rewriteFor(column.variant.channel_id)
                                "
                                #rewrite
                            >
                                <RewritePanel
                                    :post-id="post.id"
                                    :variant-id="
                                        rewriteFor(column.variant.channel_id)!
                                            .variantId
                                    "
                                    :channel-name="column.option.display_name"
                                    :max-length="column.option.max_body_length"
                                    :options="rewrites"
                                    :text="
                                        rewriteFor(column.variant.channel_id)!
                                            .text
                                    "
                                    :unsaved="form.isDirty"
                                    :restorable="
                                        replacedByRewrite[
                                            column.variant.channel_id
                                        ] !== undefined &&
                                        replacedByRewrite[
                                            column.variant.channel_id
                                        ]?.taken === column.variant.body
                                    "
                                    @take="
                                        (body: string) =>
                                            takeRewrite(column.variant, body)
                                    "
                                    @restore="restoreText(column.variant)"
                                />
                            </template>
                        </VariantColumn>
                    </div>

                    <section
                        v-if="post && lockedVariants.length"
                        class="grid gap-3 rounded-2xl bg-card p-5.5 shadow-xs"
                    >
                        <div>
                            <h2 class="text-heading">Already published</h2>
                            <p class="mt-1 text-muted-foreground">
                                These stay as they are and are not sent again.
                            </p>
                        </div>
                        <PostTexts
                            :post="{ ...post, variants: lockedVariants }"
                            side-by-side
                            describe-images
                        />
                    </section>
                </template>

                <template v-else-if="post">
                    <section
                        v-if="locked && post.can.return_to_draft"
                        class="flex flex-wrap items-center justify-between gap-x-5 gap-y-3 rounded-xl bg-card px-5.5 py-4 shadow-xs"
                        data-test="locked-notice"
                    >
                        <p class="max-w-[72ch] flex-[1_1_20rem] text-base">
                            {{ locked }}
                        </p>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            :disabled="busy !== null"
                            data-test="return-to-draft"
                            @click="requestReopen"
                        >
                            Return to draft
                        </Button>
                    </section>

                    <section class="rounded-2xl bg-card p-5.5 shadow-xs">
                        <PostTexts :post="post" side-by-side describe-images />
                    </section>
                </template>

                <PostNumbers
                    v-if="insights && reading"
                    :insights="insights"
                    :reading="reading"
                />
            </div>

            <aside
                class="grid content-start items-start gap-4"
                :class="sideBySide ? 'md:grid-cols-2 2xl:grid-cols-1' : ''"
            >
                <section
                    class="grid gap-2 rounded-xl p-5.5"
                    :class="
                        post?.state === 'scheduled'
                            ? 'bg-panel text-panel-foreground'
                            : 'bg-card shadow-xs'
                    "
                >
                    <h2
                        class="text-sm"
                        :class="
                            post?.state === 'scheduled'
                                ? 'text-panel-muted'
                                : 'text-muted-foreground'
                        "
                    >
                        Status
                    </h2>
                    <p
                        :class="
                            post?.state === 'scheduled' ? 'font-semibold' : ''
                        "
                        data-test="post-status"
                    >
                        {{ status }}
                    </p>
                    <p
                        v-if="post?.approval"
                        class="text-sm"
                        :class="
                            post.state === 'scheduled'
                                ? 'text-panel-muted'
                                : 'text-muted-foreground'
                        "
                        data-test="post-approval"
                    >
                        Approved
                        <template v-if="post.approval.by">
                            by {{ post.approval.by }}
                        </template>
                        on
                        <span class="font-mono">{{
                            formatDateTime(post.approval.at, timezone)
                        }}</span
                        >.
                    </p>
                </section>

                <ul
                    v-if="refusedMessages.length"
                    class="grid gap-1 rounded-lg border-2 border-destructive bg-card px-4 py-3 text-base text-destructive"
                    role="alert"
                    data-test="post-errors"
                >
                    <li v-for="message in refusedMessages" :key="message">
                        {{ message }}
                    </li>
                </ul>

                <section
                    v-if="editable"
                    class="grid gap-2 rounded-xl bg-card p-5.5 shadow-xs"
                >
                    <Label for="scheduled_at">
                        Planned time, {{ timezone }}
                    </Label>
                    <div class="flex flex-wrap gap-2">
                        <Input
                            id="scheduled_at"
                            v-model="form.scheduled_at"
                            type="datetime-local"
                            class="min-w-0 flex-1 basis-52 font-mono"
                        />
                        <Button
                            type="button"
                            variant="outline"
                            data-test="planned-at-noon"
                            @click="
                                form.scheduled_at = atNoon(
                                    form.scheduled_at,
                                    noon,
                                )
                            "
                        >
                            {{ voice.atNoon }}
                        </Button>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        Leave it empty to decide after approval. A post with a
                        planned time is scheduled the moment it is approved.
                    </p>
                    <InputError
                        :message="
                            fieldError('scheduled_at') ?? refused.scheduled_at
                        "
                        data-test="planned-time-error"
                    />
                </section>

                <section
                    v-else-if="post?.can.schedule"
                    class="grid gap-2 rounded-xl bg-card p-5.5 shadow-xs"
                >
                    <Label for="schedule_at">
                        {{
                            post.state === 'scheduled'
                                ? 'Move to another time'
                                : 'Firing time'
                        }}, {{ timezone }}
                    </Label>
                    <div class="flex flex-wrap gap-2">
                        <Input
                            id="schedule_at"
                            v-model="scheduleAt"
                            type="datetime-local"
                            class="min-w-0 flex-1 basis-52 font-mono"
                        />
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="busy !== null"
                            data-test="schedule-at-noon"
                            @click="scheduleAt = atNoon(scheduleAt, noon)"
                        >
                            {{ voice.atNoon }}
                        </Button>
                    </div>
                    <InputError :message="refused.scheduled_at" />
                    <div class="mt-1 grid gap-2">
                        <!-- Giving an approved post its time is what moves
                             the week forward, so it is the red action here.
                             Moving a post that already has a time is not. -->
                        <Button
                            type="button"
                            :variant="
                                post.state === 'scheduled'
                                    ? 'default'
                                    : 'signal'
                            "
                            :size="
                                post.state === 'scheduled' ? 'default' : 'lg'
                            "
                            :disabled="busy !== null || scheduleAt === ''"
                            data-test="schedule"
                            @click="
                                act(
                                    'schedule',
                                    schedule.url({ post: post.id }),
                                    { scheduled_at: scheduleAt },
                                )
                            "
                        >
                            <Spinner v-if="busy === 'schedule'" />
                            {{
                                post.state === 'scheduled' ? 'Move' : 'Schedule'
                            }}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="busy !== null"
                            data-test="publish-now"
                            @click="confirming = 'publish-now'"
                        >
                            Publish at the next minute
                        </Button>
                        <Button
                            v-if="post.can.unschedule"
                            type="button"
                            variant="ghost"
                            class="text-muted-foreground"
                            :disabled="busy !== null"
                            data-test="unschedule"
                            @click="
                                act(
                                    'unschedule',
                                    unschedule.url({ post: post.id }),
                                )
                            "
                        >
                            Take off schedule
                        </Button>
                    </div>
                </section>

                <section
                    v-if="post && post.state === 'draft'"
                    class="grid gap-2 rounded-xl bg-card p-5.5 shadow-xs"
                    data-test="readiness"
                >
                    <h2 class="text-sm text-muted-foreground">
                        Before it can be approved
                    </h2>
                    <p v-if="form.isDirty" class="text-base">
                        Save the draft to check it again.
                    </p>
                    <ul v-else-if="problems.length" class="grid gap-1.5">
                        <li
                            v-for="problem in problems"
                            :key="problem"
                            class="text-base text-destructive"
                        >
                            {{ problem }}
                        </li>
                    </ul>
                    <p
                        v-else
                        class="flex items-baseline gap-2.5 rounded-md bg-secondary px-3.5 py-2.5 text-sm"
                    >
                        <span
                            class="rounded-sm bg-success-fill px-2 py-0.5 text-xs font-bold text-white"
                        >
                            OK
                        </span>
                        <span>
                            Nothing is missing. It is ready for approval.
                        </span>
                    </p>
                    <!-- Advice is worth a look and holds nothing back. It
                         carries the Check tag, a problem is a red sentence. -->
                    <ul
                        v-if="!form.isDirty && advice.length"
                        class="grid gap-1.5"
                        data-test="post-advice"
                    >
                        <li
                            v-for="note in advice"
                            :key="note"
                            class="rounded-md bg-warning-surface px-3.5 py-2.5 text-sm"
                        >
                            <span
                                class="mr-1.5 rounded-sm bg-warning-fill px-2 py-0.5 text-xs font-bold text-white"
                            >
                                Check
                            </span>
                            {{ note }}
                        </li>
                    </ul>
                    <p
                        v-if="!form.isDirty && advice.length"
                        class="text-sm text-muted-foreground"
                    >
                        What is marked Check does not hold the post back.
                    </p>
                </section>

                <section
                    v-else-if="post && problems.length"
                    class="grid gap-2 rounded-xl bg-card p-5.5 shadow-xs"
                >
                    <h2 class="text-sm text-muted-foreground">
                        Cannot go out as it stands
                    </h2>
                    <ul class="grid gap-1.5">
                        <li
                            v-for="problem in problems"
                            :key="problem"
                            class="text-base text-destructive"
                        >
                            {{ problem }}
                        </li>
                    </ul>
                </section>

                <section
                    v-if="
                        isNew || (post && Object.values(post.can).some(Boolean))
                    "
                    class="grid gap-2 rounded-xl bg-card p-5.5 shadow-xs"
                >
                    <!-- One approval covers every text that is still to
                         be sent. This says which, and when they go. -->
                    <div
                        v-if="post?.can.approve && !form.isDirty"
                        class="grid gap-1.5 pb-1 text-base"
                        data-test="approval-covers"
                    >
                        <p>
                            <template v-if="pending.length === 1">
                                {{
                                    pendingHasImages
                                        ? 'Approving covers the text and the images for:'
                                        : 'Approving covers the text for:'
                                }}
                            </template>
                            <template v-else>
                                One approval covers all
                                {{ pending.length }} texts of this post{{
                                    pendingHasImages ? ' and their images' : ''
                                }}:
                            </template>
                        </p>
                        <ul class="grid gap-1">
                            <li v-for="variant in pending" :key="variant.id">
                                {{ variant.channel_name }}
                                <span class="text-muted-foreground">
                                    - {{ variant.platform_label }}
                                </span>
                                <template v-if="variant.media.length">
                                    , with
                                    <span class="font-mono">{{
                                        imageCount(variant.media.length)
                                    }}</span>
                                </template>
                                <template v-else-if="pendingHasImages">
                                    , without images
                                </template>
                            </li>
                        </ul>
                        <p v-if="post.scheduled_at">
                            {{
                                pending.length === 1
                                    ? 'Once approved it fires'
                                    : 'Once approved they fire together,'
                            }}
                            <span class="font-mono">{{
                                formatDateTime(post.scheduled_at, timezone)
                            }}</span
                            >.
                        </p>
                        <p v-else>
                            Nothing is sent until the post has a firing time.
                        </p>
                    </div>

                    <!-- Approving is the one red action of this page. -->
                    <Button
                        v-if="post?.can.approve"
                        type="button"
                        variant="signal"
                        size="lg"
                        :disabled="
                            form.isDirty ||
                            uploading ||
                            problems.length > 0 ||
                            busy !== null
                        "
                        data-test="approve"
                        @click="approveNow"
                    >
                        <Spinner v-if="busy === 'approve'" />
                        {{
                            post.scheduled_at
                                ? 'Approve and schedule'
                                : 'Approve'
                        }}
                    </Button>

                    <Button
                        v-if="editable"
                        type="submit"
                        :variant="post && !form.isDirty ? 'outline' : 'default'"
                        :disabled="
                            form.processing ||
                            uploading ||
                            form.variants.length === 0
                        "
                        :aria-describedby="
                            uploading ? 'save-waits-for-upload' : undefined
                        "
                        data-test="save-draft"
                    >
                        <Spinner v-if="form.processing" />
                        Save draft
                    </Button>
                    <p
                        v-if="editable && uploading"
                        id="save-waits-for-upload"
                        class="text-sm"
                        role="status"
                        data-test="save-waits-for-upload"
                    >
                        An image is still being uploaded. The draft can be saved
                        when it is done.
                    </p>

                    <template v-if="post">
                        <Button
                            v-if="post.can.retry"
                            type="button"
                            :disabled="problems.length > 0 || busy !== null"
                            data-test="retry"
                            @click="confirming = 'retry'"
                        >
                            <Spinner v-if="busy === 'retry'" />
                            Send again
                        </Button>
                        <div
                            v-if="post.can.reject || post.can.delete"
                            class="flex flex-wrap gap-2"
                        >
                            <Button
                                v-if="post.can.reject"
                                type="button"
                                size="sm"
                                variant="ghost"
                                class="text-muted-foreground"
                                :disabled="busy !== null"
                                data-test="reject"
                                @click="
                                    act('reject', reject.url({ post: post.id }))
                                "
                            >
                                Reject
                            </Button>
                            <Button
                                v-if="post.can.delete"
                                type="button"
                                size="sm"
                                variant="ghost"
                                class="ml-auto text-destructive hover:text-destructive"
                                :disabled="busy !== null"
                                data-test="delete"
                                @click="confirming = 'delete'"
                            >
                                Delete
                            </Button>
                        </div>
                    </template>

                    <p
                        v-if="post?.can.approve && form.isDirty"
                        class="text-sm text-muted-foreground"
                    >
                        Save the draft before you approve it, so that you
                        approve what is saved.
                    </p>

                    <p
                        v-if="
                            post &&
                            post.state === 'failed' &&
                            post.can.retry &&
                            unsure.length
                        "
                        class="text-sm text-muted-foreground"
                        data-test="retry-caution"
                    >
                        Before you send it again, look at
                        {{ unsureNames }} itself. If the post is there, leave
                        this post as it is: sending it again publishes a second
                        copy. If it is not there, send it again.
                    </p>
                    <p
                        v-else-if="
                            post && post.state === 'failed' && post.can.retry
                        "
                        class="text-sm text-muted-foreground"
                        data-test="retry-certain"
                    >
                        Nothing was published: the attempt stopped before a post
                        was made. Sending it again cannot make a second copy.
                    </p>
                </section>

                <p
                    v-if="
                        post &&
                        !Object.values(post.can).some(Boolean) &&
                        post.state !== 'published' &&
                        post.state !== 'publishing'
                    "
                    class="px-1 text-sm text-muted-foreground"
                >
                    Owners and editors of this workspace can change posts.
                </p>

                <!-- What a model wrote about its own draft. Shown as text
                     only, never as markup or a link. -->
                <section
                    v-if="post?.origin"
                    class="grid gap-3 rounded-xl bg-card p-5.5 shadow-xs"
                    data-test="post-origin"
                >
                    <div class="grid gap-1">
                        <h2 class="text-sm text-muted-foreground">
                            Where this draft came from
                        </h2>
                        <p class="text-base">
                            Drafted from your brief
                            <template v-if="post.origin.drafted_at">
                                on
                                <span class="font-mono">{{
                                    formatDateTime(
                                        post.origin.drafted_at,
                                        timezone,
                                    )
                                }}</span>
                            </template>
                            by
                            <span class="font-mono">{{
                                post.origin.model
                            }}</span>
                            ({{ post.origin.provider }}). Nobody has checked it
                            yet: read it before you approve it.
                        </p>
                    </div>
                    <dl class="grid gap-3 text-base">
                        <div v-if="post.origin.pillar" class="grid gap-0.5">
                            <dt class="text-sm text-muted-foreground">
                                Pillar
                            </dt>
                            <dd>{{ post.origin.pillar }}</dd>
                        </div>
                        <div v-if="post.origin.idea" class="grid gap-0.5">
                            <dt class="text-sm text-muted-foreground">Idea</dt>
                            <dd class="break-words">{{ post.origin.idea }}</dd>
                        </div>
                        <div v-if="post.origin.rationale" class="grid gap-0.5">
                            <dt class="text-sm text-muted-foreground">
                                Why it was drafted this way, in the words of the
                                model
                            </dt>
                            <dd class="break-words whitespace-pre-line">
                                {{ post.origin.rationale }}
                            </dd>
                        </div>
                        <div v-if="post.origin.alt_text" class="grid gap-0.5">
                            <dt class="text-sm text-muted-foreground">
                                Suggested alternative text for an image
                            </dt>
                            <dd class="break-words whitespace-pre-line">
                                {{ post.origin.alt_text }}
                            </dd>
                        </div>
                        <div
                            v-if="post.origin.link_dropped"
                            class="grid gap-0.5"
                            data-test="post-origin-link-dropped"
                        >
                            <dt class="text-sm text-muted-foreground">Link</dt>
                            <dd>
                                The draft suggested a link that was not in the
                                idea or the brief. It was left out.
                            </dd>
                        </div>
                        <div
                            v-if="post.origin.left_out.length"
                            class="grid gap-0.5"
                            data-test="post-origin-left-out"
                        >
                            <dt class="text-sm text-muted-foreground">
                                Left out
                            </dt>
                            <dd class="break-words">
                                {{ post.origin.left_out.join(', ') }} could not
                                publish when this was drafted, so there is no
                                text for
                                {{
                                    post.origin.left_out.length === 1
                                        ? 'it. Its slot is'
                                        : 'them. Their slots are'
                                }}
                                open again: connect the channel and propose the
                                week again.
                            </dd>
                        </div>
                        <div
                            v-if="post.origin.examples > 0"
                            class="grid gap-0.5"
                            data-test="post-origin-examples"
                        >
                            <dt class="text-sm text-muted-foreground">
                                Examples
                            </dt>
                            <dd>
                                {{ examplesLine(post.origin) }}
                            </dd>
                        </div>
                        <div
                            v-if="post.origin.input_tokens !== null"
                            class="grid gap-0.5"
                            data-test="post-origin-cost"
                        >
                            <dt class="text-sm text-muted-foreground">
                                What this draft used
                            </dt>
                            <dd>
                                <template v-if="post.origin.cost">
                                    About
                                    <span class="font-mono">
                                        {{ post.origin.currency }}
                                        {{ post.origin.cost }}
                                    </span>
                                    by the price table,
                                </template>
                                <span class="font-mono">{{
                                    post.origin.input_tokens
                                }}</span>
                                tokens in and
                                <span class="font-mono">{{
                                    post.origin.output_tokens
                                }}</span>
                                out.
                            </dd>
                        </div>
                    </dl>
                </section>

                <p v-if="post" class="px-1 text-base">
                    <Link
                        :href="create()"
                        class="inline-flex min-h-11 items-center font-semibold underline underline-offset-4"
                    >
                        Write another post
                    </Link>
                </p>
            </aside>
        </div>
    </form>

    <Dialog
        :open="confirming !== null"
        @update:open="(open: boolean) => !open && (confirming = null)"
    >
        <DialogContent @close-auto-focus="onDialogClosed">
            <DialogHeader class="space-y-3">
                <DialogTitle>
                    <template v-if="dialog === 'delete'">
                        Delete this post?
                    </template>
                    <template v-else-if="dialog === 'publish-now'">
                        Publish this post within a minute?
                    </template>
                    <template v-else-if="dialog === 'retry'">
                        Send this post again?
                    </template>
                    <template v-else-if="dialog === 'remove-channel'">
                        Take {{ channelName(removing) }} off this post?
                    </template>
                    <template v-else-if="dialog === 'copy-text'">
                        Replace the {{ copiedWords }} for
                        {{ channelName(copying?.into) }}?
                    </template>
                    <template v-else>Return this post to draft?</template>
                </DialogTitle>
                <DialogDescription class="text-base">
                    <template v-if="dialog === 'delete'">
                        The post and its texts are removed for good. It was
                        never published, so nothing changes on any channel.
                    </template>
                    <template v-else-if="dialog === 'publish-now'">
                        It becomes public on {{ pendingNames }} at the next run
                        of the scheduler, which is within a minute. Once it is
                        out, it cannot be taken back from here.
                    </template>
                    <template v-else-if="dialog === 'retry' && unsure.length">
                        Look at {{ unsureNames }} first. Noon Gun cannot see
                        whether the post arrived there. If the post is there,
                        choose Cancel and leave this post as it is. It stays
                        listed as failed here, and that is all right. If the
                        post is not there, tick the box and send it again.
                        <template v-if="certainNames">
                            Nothing was published on {{ certainNames }}.
                        </template>
                    </template>
                    <template v-else-if="dialog === 'retry'">
                        Nothing was published on {{ pendingNames }}: the attempt
                        stopped before a post was made. Sending it again cannot
                        make a second copy.
                    </template>
                    <template v-else-if="dialog === 'remove-channel'">
                        <template v-if="removingLoses === 'text'">
                            The text for {{ channelName(removing) }} is not in
                            any other column as it stands. It is removed from
                            this post when you save. The other texts stay as
                            they are.
                        </template>
                        <template v-else-if="removingLoses === 'images'">
                            The images for {{ channelName(removing) }} and their
                            descriptions are not in any other column as they
                            stand. They are removed from this post when you
                            save. The other texts stay as they are.
                        </template>
                        <template v-else>
                            The text and the images for
                            {{ channelName(removing) }} are not in any other
                            column as they stand. They are removed from this
                            post when you save. The other texts stay as they
                            are.
                        </template>
                    </template>
                    <template v-else-if="dialog === 'copy-text'">
                        <template v-if="copying?.what === 'images'">
                            The images for {{ channelName(copying?.into) }} are
                            replaced with the images for
                            {{ channelName(copying?.from) }} and their
                            descriptions. The text and the link stay as they
                            are.
                        </template>
                        <template v-else-if="copying?.what === 'both'">
                            The text and the images for
                            {{ channelName(copying?.into) }} are replaced with
                            those for {{ channelName(copying?.from) }}. The link
                            stays as it is.
                        </template>
                        <template v-else>
                            The text for {{ channelName(copying?.into) }} is
                            replaced with the text for
                            {{ channelName(copying?.from) }}. The link and the
                            images stay as they are.
                        </template>
                    </template>
                    <template v-else-if="post?.state === 'failed'">
                        The approval is removed and the post must be approved
                        again. Channels where it is already published keep their
                        post and are not sent again.
                    </template>
                    <template v-else>
                        The approval is removed and the post leaves the
                        schedule. It is not published until it is approved
                        again.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <div v-if="dialog === 'retry'" class="grid gap-3 text-base">
                <ul class="grid gap-1" data-test="retry-errors">
                    <li v-for="variant in pending" :key="variant.id">
                        {{ variant.channel_name }}:
                        <span class="text-destructive">
                            {{ variant.error ?? 'No result was recorded.' }}
                        </span>
                    </li>
                </ul>
                <label
                    v-if="unsure.length"
                    class="flex min-h-11 cursor-pointer items-start gap-3"
                >
                    <input
                        v-model="checkedChannel"
                        type="checkbox"
                        class="mt-0.5 size-5 shrink-0 accent-primary"
                        data-test="checked-channel"
                    />
                    <span>
                        I have looked at {{ unsureNames }} and the post is not
                        there.
                    </span>
                </label>
            </div>

            <DialogFooter class="gap-2">
                <Button
                    type="button"
                    variant="secondary"
                    @click="confirming = null"
                >
                    Cancel
                </Button>
                <Button
                    type="button"
                    :variant="
                        dialog === 'delete' || dialog === 'remove-channel'
                            ? 'destructive'
                            : 'default'
                    "
                    :disabled="
                        busy !== null ||
                        (dialog === 'retry' &&
                            unsure.length > 0 &&
                            !checkedChannel)
                    "
                    data-test="confirm"
                    @click="confirm"
                >
                    <Spinner v-if="busy !== null" />
                    <template v-if="dialog === 'delete'">Delete</template>
                    <template v-else-if="dialog === 'publish-now'">
                        Publish now
                    </template>
                    <template v-else-if="dialog === 'retry'">
                        Send again
                    </template>
                    <template v-else-if="dialog === 'remove-channel'">
                        Take it off
                    </template>
                    <template v-else-if="dialog === 'copy-text'">
                        Replace the {{ copiedWords }}
                    </template>
                    <template v-else>Return to draft</template>
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
