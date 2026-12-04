<script setup lang="ts">
import { router, usePage, usePoll } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { voice } from '@/lib/voice';
import {
    dismiss as dismissRewrite,
    store as storeRewrite,
    take as takeRewrite,
} from '@/routes/posts/rewrites';
import type { RewriteOptions, RewriteOfText } from '@/types/posts';

/**
 * Rewrites of one saved text of a draft: asking for another version in a
 * direction, waiting for it, and taking it or keeping the text as it is.
 * A rewrite is written from the saved text, so it is asked for with
 * nothing unsaved on the page. Taking one only puts it in the text field:
 * the page saves it, as any edit.
 */
const props = defineProps<{
    postId: number;
    variantId: number;
    channelName: string;
    /** The most characters the channel takes, or null without a limit. */
    maxLength: number | null;
    options: RewriteOptions;
    text: RewriteOfText;
    /** Whether the page holds changes that are not saved. */
    unsaved: boolean;
    /** Whether the text that a taken version replaced can be put back. */
    restorable: boolean;
}>();

const emit = defineEmits<{
    /** The person takes the proposal: put it in the text field. */
    take: [body: string];
    /** Put back the text that the taken version replaced. */
    restore: [];
}>();

const POLL_MILLISECONDS = 2500;

const open = ref(false);
const line = ref('');
const sending = ref<string | null>(null);

const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);

const { start, stop } = usePoll(
    POLL_MILLISECONDS,
    { only: ['rewrites'] },
    { autoStart: false },
);

const writing = computed(() => props.text.state === 'writing');

onMounted(() => {
    if (writing.value) {
        start();
    }
});

watch(writing, (now) => (now ? start() : stop()));

const proposal = computed(() => props.text.proposal);

const proposalLength = computed(() =>
    proposal.value ? Array.from(proposal.value.body).length : 0,
);

const tooLong = computed(
    () => props.maxLength !== null && proposalLength.value > props.maxLength,
);

const only = ['rewrites', 'errors', 'flash'];

function ask(direction: string | null): void {
    if (sending.value !== null) {
        return;
    }

    sending.value = direction ?? 'line';

    router.post(
        storeRewrite.url({ post: props.postId, variant: props.variantId }),
        {
            direction,
            line: line.value.trim() === '' ? null : line.value,
            seen: props.text.seen,
        },
        {
            preserveState: true,
            preserveScroll: true,
            only,
            onSuccess: () => {
                line.value = '';
                open.value = false;
            },
            onFinish: () => (sending.value = null),
        },
    );
}

function settle(action: 'take' | 'dismiss'): void {
    if (!proposal.value || sending.value !== null) {
        return;
    }

    const address = (action === 'take' ? takeRewrite : dismissRewrite).url({
        post: props.postId,
        rewrite: proposal.value.id,
    });
    const body = proposal.value.body;

    sending.value = action;

    router.post(
        address,
        {},
        {
            preserveState: true,
            preserveScroll: true,
            only,
            onSuccess: () => {
                if (action === 'take') {
                    emit('take', body);
                }
            },
            onFinish: () => (sending.value = null),
        },
    );
}
</script>

<template>
    <div class="grid gap-2" :data-test="`rewrite-${variantId}`">
        <div
            v-if="text.state === 'writing'"
            class="grid gap-0.5 rounded-lg border border-border px-4 py-3"
            role="status"
            :data-test="`rewrite-writing-${variantId}`"
        >
            <p class="flex items-center gap-2 text-base">
                <span
                    class="size-2 shrink-0 animate-ng-pulse rounded-full bg-primary"
                    aria-hidden="true"
                ></span>
                {{ voice.reloading }}
            </p>
            <p class="text-sm text-muted-foreground">
                Another version of this text is being written<template
                    v-if="text.asked"
                    >: {{ text.asked }}</template
                >. It appears here when it is done. Your text stays as it is.
            </p>
        </div>

        <div
            v-else-if="proposal"
            class="grid gap-3 rounded-lg border border-border px-4 py-3.5"
            :data-test="`rewrite-proposal-${variantId}`"
        >
            <div class="flex flex-wrap items-baseline justify-between gap-x-4">
                <h3 class="text-base font-semibold">
                    Another version<template v-if="proposal.asked"
                        >: {{ proposal.asked }}</template
                    >
                </h3>
                <p
                    v-if="maxLength !== null"
                    class="font-mono text-sm"
                    :class="
                        tooLong ? 'text-destructive' : 'text-muted-foreground'
                    "
                >
                    {{ proposalLength }} / {{ maxLength }}
                </p>
            </div>

            <p
                class="max-w-[72ch] text-lg leading-normal break-words whitespace-pre-line"
                :data-test="`rewrite-body-${variantId}`"
            >
                {{ proposal.body }}
            </p>

            <p
                v-if="proposal.what_changed"
                class="text-sm text-muted-foreground"
            >
                What changed: {{ proposal.what_changed }}
            </p>
            <p v-if="tooLong" class="text-sm text-destructive">
                This version is longer than {{ channelName }} takes. Shorten it
                after you take it, or keep your own.
            </p>
            <p v-if="proposal.stale" class="text-sm">
                Your text was edited after this version was asked for, so it
                was written from the earlier text.
            </p>
            <p v-if="unsaved" class="text-sm">
                Taking it replaces what is in the text field now, including
                what you have not saved.
            </p>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    size="sm"
                    :disabled="sending !== null"
                    :data-test="`rewrite-take-${variantId}`"
                    @click="settle('take')"
                >
                    Use this text
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="sending !== null"
                    :data-test="`rewrite-dismiss-${variantId}`"
                    @click="settle('dismiss')"
                >
                    Keep mine
                </Button>
                <p class="text-sm text-muted-foreground">
                    {{ voice.secondShot }}
                </p>
            </div>
        </div>

        <template v-else-if="options.can">
            <p
                v-if="restorable"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm"
                :data-test="`rewrite-taken-${variantId}`"
            >
                The new version is in the text field. Save the draft to keep
                it.
                <button
                    type="button"
                    class="font-semibold underline underline-offset-4"
                    :data-test="`rewrite-restore-${variantId}`"
                    @click="emit('restore')"
                >
                    Put my text back
                </button>
            </p>
            <p
                v-if="text.state === 'failed'"
                class="text-sm text-destructive"
                role="alert"
                :data-test="`rewrite-failed-${variantId}`"
            >
                The rewrite<template v-if="text.asked">
                    ({{ text.asked }})</template
                >
                was not written. {{ text.failure }}
            </p>

            <div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :aria-expanded="open"
                    :aria-controls="`rewrite-form-${variantId}`"
                    :data-test="`rewrite-open-${variantId}`"
                    @click="open = !open"
                >
                    Rewrite this text
                </Button>
            </div>

            <div
                v-if="open"
                :id="`rewrite-form-${variantId}`"
                class="grid gap-3 rounded-lg border border-border px-4 py-3.5"
            >
                <p v-if="unsaved" class="text-base">
                    Save the draft first. A rewrite is written from the saved
                    text.
                </p>
                <template v-else>
                    <div class="grid gap-1.5">
                        <p class="text-sm text-muted-foreground">
                            Pick a direction. You get another version next to
                            your text and keep the one you prefer.
                        </p>
                        <div class="flex flex-wrap gap-1.5">
                            <Button
                                v-for="direction in options.directions.filter(
                                    (one) => one.offered,
                                )"
                                :key="direction.value"
                                type="button"
                                size="sm"
                                variant="outline"
                                :disabled="sending !== null"
                                :data-test="`rewrite-${direction.value}-${variantId}`"
                                @click="ask(direction.value)"
                            >
                                {{ direction.label }}
                            </Button>
                        </div>
                        <p
                            v-if="options.serious_pillar"
                            class="text-sm text-muted-foreground"
                        >
                            "Cheekier" is not offered: the pillar
                            {{ options.serious_pillar }} is marked as serious.
                        </p>
                    </div>

                    <form
                        class="grid gap-1.5"
                        @submit.prevent="line.trim() !== '' && ask(null)"
                    >
                        <Label :for="`rewrite-line-${variantId}`">
                            Or say it in one line
                        </Label>
                        <div class="flex flex-wrap gap-2">
                            <Input
                                :id="`rewrite-line-${variantId}`"
                                v-model="line"
                                class="min-w-0 flex-[1_1_14rem]"
                                :maxlength="options.max_line"
                                placeholder="Lead with the picture"
                                autocomplete="off"
                            />
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                :disabled="
                                    sending !== null || line.trim() === ''
                                "
                                :data-test="`rewrite-line-submit-${variantId}`"
                            >
                                Rewrite
                            </Button>
                        </div>
                        <p class="text-sm text-muted-foreground">
                            To send a direction and a line together, type the
                            line and press the direction.
                        </p>
                    </form>

                    <InputError
                        :message="
                            errors.rewrite ?? errors.direction ?? errors.line
                        "
                    />
                </template>
            </div>
        </template>
    </div>
</template>
