<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ChevronLeft,
    ChevronRight,
    GripVertical,
    Image as ImageIcon,
    Plus,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { altFor, imageCount } from '@/lib/media';
import { formatDate, stateLabels, useWorkspaceTimezone } from '@/lib/posts';
import { stateDots } from '@/lib/postStates';
import { index } from '@/routes/calendar';
import { create, move, show } from '@/routes/posts';
import type { CalendarDay, CalendarEntry } from '@/types/posts';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Calendar',
                href: index(),
            },
        ],
    },
});

const props = defineProps<{
    view: 'week' | 'month';
    period: string;
    previous: string;
    next: string;
    today: string;
    days: CalendarDay[];
    can: { manage: boolean };
}>();

const timezone = useWorkspaceTimezone();

const title = computed(() => {
    if (props.view === 'month') {
        return formatDate(props.period, { month: 'long', year: 'numeric' });
    }

    const last = props.days[props.days.length - 1]?.date ?? props.period;

    return `${formatDate(props.period, { day: 'numeric', month: 'long' })} - ${formatDate(last, { day: 'numeric', month: 'long', year: 'numeric' })}`;
});

// Below the md width a month lists only the days that have posts, so a
// month without any would be an empty box.
const emptyMonth = computed(
    () =>
        props.view === 'month' &&
        shownDays.value.every((day) => day.posts.length === 0),
);

const weekdays = computed(() =>
    props.days
        .slice(0, 7)
        .map((day) => formatDate(day.date, { weekday: 'short' })),
);

function at(date: string, view: 'week' | 'month' = props.view) {
    return index({ query: { view, date } });
}

function dayLabel(day: CalendarDay): string {
    return props.view === 'week'
        ? formatDate(day.date, { weekday: 'short', day: 'numeric' })
        : formatDate(day.date, { day: 'numeric' });
}

function fullDate(date: string): string {
    return formatDate(date, {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
    });
}

// A draft or an approved post has a planned time only. It is drawn with a
// dashed outline, so that a plan is not read as something that will go out.
function isPlan(entry: CalendarEntry): boolean {
    return entry.state === 'draft' || entry.state === 'approved';
}

// A post and the day this page shows it on.
type Placed = { entry: CalendarEntry; from: string };

// The post that is being dragged, and the day it is held over.
const lifted = ref<Placed | null>(null);
const over = ref<string | null>(null);
// The move that is on its way to the server. The post is drawn on its new
// day at once and goes back by itself when the move is refused.
const moving = ref<(Placed & { to: string }) | null>(null);
const refusal = ref<(Placed & { to: string; reasons: string[] }) | null>(null);

const shownDays = computed<CalendarDay[]>(() => {
    const move = moving.value;

    if (move === null) {
        return props.days;
    }

    return props.days.map((day) => {
        const others = day.posts.filter((post) => post.id !== move.entry.id);

        return day.date === move.to
            ? {
                  ...day,
                  posts: [...others, move.entry].sort(
                      (a, b) => a.time.localeCompare(b.time) || a.id - b.id,
                  ),
              }
            : { ...day, posts: others };
    });
});

function mayMove(entry: CalendarEntry): boolean {
    return props.can.manage && entry.movable;
}

// A post goes to any other day of the view that has not passed. Whether its
// time on that day still lies ahead is for the server to say.
function takes(day: CalendarDay, placed: Placed | null): boolean {
    return (
        placed !== null && day.date !== placed.from && day.date >= props.today
    );
}

function targets(from: string): CalendarDay[] {
    return props.days.filter(
        (day) => day.date !== from && day.date >= props.today,
    );
}

function lift(event: DragEvent, entry: CalendarEntry, day: CalendarDay): void {
    if (!mayMove(entry) || moving.value !== null) {
        event.preventDefault();

        return;
    }

    lifted.value = { entry, from: day.date };
    refusal.value = null;

    if (event.dataTransfer) {
        // Firefox starts no drag without data.
        event.dataTransfer.setData('text/plain', String(entry.id));
        event.dataTransfer.effectAllowed = 'move';
    }
}

function hold(event: DragEvent, day: CalendarDay): void {
    if (!takes(day, lifted.value)) {
        over.value = null;

        return;
    }

    event.preventDefault();

    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move';
    }

    over.value = day.date;
}

function leaveGrid(event: DragEvent): void {
    const grid = event.currentTarget;
    const next = event.relatedTarget;

    if (
        !(grid instanceof HTMLElement) ||
        !(next instanceof Node) ||
        !grid.contains(next)
    ) {
        over.value = null;
    }
}

function putDown(): void {
    lifted.value = null;
    over.value = null;
}

function drop(event: DragEvent, day: CalendarDay): void {
    const placed = lifted.value;

    putDown();

    if (placed === null || !takes(day, placed)) {
        return;
    }

    event.preventDefault();
    moveTo(placed, day.date);
}

function moveTo(placed: Placed, to: string): void {
    refusal.value = null;

    router.post(
        move.url({ post: placed.entry.id }),
        { date: to, version: placed.entry.version },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (moving.value = { ...placed, to }),
            onError: (errors) =>
                (refusal.value = {
                    ...placed,
                    to,
                    reasons: Array.from(new Set(Object.values(errors))),
                }),
            onFinish: () => (moving.value = null),
        },
    );
}
</script>

<template>
    <Head title="Calendar" />

    <div class="flex flex-1 flex-col gap-5.5 px-4 pt-2 pb-12 md:px-8 lg:px-11">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div class="grid gap-1">
                <h1
                    class="text-title md:text-display"
                    data-test="calendar-title"
                >
                    {{ title }}
                </h1>
                <p class="text-muted-foreground">
                    Times in {{ timezone }}.
                    <template v-if="can.manage">
                        To move a post to another day, drag it there or use its
                        Move button.
                    </template>
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5">
                <div class="flex gap-1.5 rounded-lg bg-accent p-1">
                    <Link
                        :href="at(period, 'week')"
                        class="flex min-h-11 items-center rounded-[10px] px-4 text-base font-semibold"
                        :class="
                            view === 'week'
                                ? 'bg-card shadow-xs'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        :aria-current="view === 'week' ? 'page' : undefined"
                    >
                        Week
                    </Link>
                    <Link
                        :href="at(period, 'month')"
                        class="flex min-h-11 items-center rounded-[10px] px-4 text-base font-semibold"
                        :class="
                            view === 'month'
                                ? 'bg-card shadow-xs'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        :aria-current="view === 'month' ? 'page' : undefined"
                        data-test="calendar-month"
                    >
                        Month
                    </Link>
                </div>

                <div class="flex items-center gap-1.5">
                    <Button size="icon-sm" variant="outline" as-child>
                        <Link
                            :href="at(previous)"
                            :aria-label="`Previous ${view}`"
                            data-test="calendar-previous"
                        >
                            <ChevronLeft />
                        </Link>
                    </Button>
                    <Button size="sm" variant="outline" as-child>
                        <Link :href="at(today)">Today</Link>
                    </Button>
                    <Button size="icon-sm" variant="outline" as-child>
                        <Link
                            :href="at(next)"
                            :aria-label="`Next ${view}`"
                            data-test="calendar-next"
                        >
                            <ChevronRight />
                        </Link>
                    </Button>
                </div>

                <Button v-if="can.manage" size="sm" as-child>
                    <Link :href="create()">New post</Link>
                </Button>
            </div>
        </header>

        <p
            v-if="emptyMonth"
            class="text-muted-foreground md:hidden"
            data-test="calendar-empty"
        >
            No posts this month.
        </p>

        <div
            v-if="refusal"
            class="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-destructive/50 bg-card px-4 py-3"
            role="alert"
            data-test="move-refused"
        >
            <div class="grid gap-1">
                <p class="font-semibold">
                    The post of {{ refusal.entry.time }} stays on
                    {{ fullDate(refusal.from) }}. It was not moved to
                    {{ fullDate(refusal.to) }}.
                </p>
                <p
                    v-for="reason in refusal.reasons"
                    :key="reason"
                    class="text-muted-foreground"
                >
                    {{ reason }}
                </p>
            </div>
            <div class="flex items-center gap-2">
                <Button size="sm" variant="outline" as-child>
                    <Link :href="show({ post: refusal.entry.id })">
                        Open the post
                    </Link>
                </Button>
                <Button size="sm" variant="ghost" @click="refusal = null">
                    Close
                </Button>
            </div>
        </div>

        <div
            class="overflow-hidden rounded-xl bg-card text-sm shadow-xs"
            :class="emptyMonth ? 'hidden md:block' : ''"
        >
            <div
                v-if="view === 'month'"
                class="hidden grid-cols-7 border-b text-muted-foreground md:grid"
            >
                <div
                    v-for="weekday in weekdays"
                    :key="weekday"
                    class="border-l px-3 py-2 first:border-l-0"
                >
                    {{ weekday }}
                </div>
            </div>

            <div
                class="-mb-px grid grid-cols-1 md:grid-cols-7"
                @dragleave="leaveGrid"
            >
                <section
                    v-for="day in shownDays"
                    :key="day.date"
                    class="border-b md:border-l md:[&:nth-child(7n+1)]:border-l-0"
                    :class="[
                        view === 'week' ? 'md:min-h-96' : 'md:min-h-32',
                        view === 'month' && day.posts.length === 0
                            ? 'hidden md:block'
                            : '',
                        over === day.date
                            ? 'bg-accent ring-2 ring-ring ring-inset'
                            : day.in_period
                              ? ''
                              : 'bg-muted/60',
                        lifted !== null &&
                        day.date !== lifted.from &&
                        !takes(day, lifted)
                            ? 'opacity-50'
                            : '',
                    ]"
                    @dragover="hold($event, day)"
                    @drop="drop($event, day)"
                    :aria-label="fullDate(day.date)"
                    :data-test="`day-${day.date}`"
                >
                    <div class="flex items-center justify-between gap-1 pl-3">
                        <!-- Today carries the gunmetal pill. Brass alone
                             would not be seen on Paper. -->
                        <h2
                            :class="
                                day.today
                                    ? 'rounded-sm bg-primary px-2 py-0.5 font-semibold text-primary-foreground'
                                    : day.in_period
                                      ? 'text-foreground'
                                      : 'text-muted-foreground'
                            "
                        >
                            <span class="md:hidden">{{
                                fullDate(day.date)
                            }}</span>
                            <span class="hidden md:inline">
                                {{ dayLabel(day) }}
                            </span>
                        </h2>
                        <Link
                            v-if="can.manage"
                            :href="create({ query: { date: day.date } })"
                            class="flex size-11 items-center justify-center rounded-md text-muted-foreground hover:bg-accent hover:text-foreground"
                            :aria-label="`New post on ${fullDate(day.date)}`"
                        >
                            <Plus class="size-4" />
                        </Link>
                        <span v-else class="h-11"></span>
                    </div>

                    <ul class="grid grid-cols-1 gap-1.5 px-2 pb-2">
                        <li
                            v-for="entry in day.posts"
                            :key="entry.id"
                            class="relative transition-opacity"
                            :class="
                                lifted?.entry.id === entry.id
                                    ? 'opacity-40'
                                    : moving?.entry.id === entry.id
                                      ? 'opacity-70'
                                      : ''
                            "
                        >
                            <!-- A post that can no longer move does not
                                 lift, not even as a link. -->
                            <Link
                                :href="show({ post: entry.id })"
                                class="block min-h-11 rounded-sm border px-2 py-1.5 hover:bg-accent/60"
                                :class="[
                                    isPlan(entry)
                                        ? 'border-dashed border-input'
                                        : entry.state === 'failed'
                                          ? 'border-destructive'
                                          : 'border-transparent bg-secondary',
                                    mayMove(entry)
                                        ? 'cursor-grab active:cursor-grabbing'
                                        : '',
                                ]"
                                :draggable="mayMove(entry) ? 'true' : 'false'"
                                :data-test="`entry-${entry.id}`"
                                @dragstart="lift($event, entry, day)"
                                @dragend="putDown"
                            >
                                <!-- Room on the right for the Move button,
                                     which is 44px square. -->
                                <span
                                    class="flex flex-wrap items-center gap-x-2"
                                    :class="
                                        mayMove(entry) ? 'min-h-9.5 pr-9' : ''
                                    "
                                >
                                    <span class="font-mono font-medium">
                                        {{ entry.time }}
                                    </span>
                                    <span
                                        class="flex items-center gap-1.5 text-xs"
                                        :class="
                                            entry.state === 'failed'
                                                ? 'font-semibold text-destructive'
                                                : 'text-muted-foreground'
                                        "
                                    >
                                        <span
                                            class="size-2 shrink-0"
                                            :class="stateDots[entry.state]"
                                            aria-hidden="true"
                                        ></span>
                                        {{
                                            isPlan(entry)
                                                ? `${stateLabels[entry.state]}, planned`
                                                : stateLabels[entry.state]
                                        }}
                                    </span>
                                </span>
                                <span
                                    class="block break-words"
                                    :class="
                                        view === 'week'
                                            ? 'line-clamp-3'
                                            : 'line-clamp-1'
                                    "
                                >
                                    {{ entry.excerpt || 'No text yet' }}
                                </span>
                                <!-- The small copy in a week, where there
                                     is room. A month shows the mark and the
                                     count only. -->
                                <span
                                    v-if="entry.image_count > 0"
                                    class="mt-1 flex items-center gap-1.5 text-xs text-muted-foreground"
                                    :data-test="`entry-images-${entry.id}`"
                                >
                                    <img
                                        v-if="
                                            view === 'week' && entry.thumb_url
                                        "
                                        :src="entry.thumb_url"
                                        :alt="altFor(entry.thumb_alt)"
                                        width="36"
                                        height="36"
                                        loading="lazy"
                                        decoding="async"
                                        class="size-9 shrink-0 rounded-sm bg-accent object-cover"
                                    />
                                    <ImageIcon
                                        v-else
                                        class="size-4 shrink-0"
                                        aria-hidden="true"
                                    />
                                    <span class="font-mono">
                                        {{ imageCount(entry.image_count) }}
                                    </span>
                                </span>
                                <span
                                    v-if="
                                        view === 'week' && entry.channels.length
                                    "
                                    class="block truncate text-xs text-muted-foreground"
                                >
                                    {{ entry.channels.join(', ') }}
                                </span>
                            </Link>

                            <!-- The same move without a drag: from the
                                 keyboard and on a touch screen. -->
                            <DropdownMenu v-if="mayMove(entry)">
                                <DropdownMenuTrigger as-child>
                                    <button
                                        type="button"
                                        class="absolute top-0 right-0 flex size-11 items-center justify-center rounded-sm text-muted-foreground outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-50"
                                        :aria-label="`Move the post of ${entry.time} on ${fullDate(day.date)} to another day`"
                                        :disabled="moving !== null"
                                        :data-test="`move-${entry.id}`"
                                    >
                                        <GripVertical
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align="end"
                                    class="max-h-80 min-w-56"
                                >
                                    <DropdownMenuLabel>
                                        Move to, at {{ entry.time }}
                                    </DropdownMenuLabel>
                                    <DropdownMenuItem
                                        v-for="target in targets(day.date)"
                                        :key="target.date"
                                        class="min-h-11"
                                        :data-test="`move-${entry.id}-to-${target.date}`"
                                        @select="
                                            moveTo(
                                                { entry, from: day.date },
                                                target.date,
                                            )
                                        "
                                    >
                                        {{ fullDate(target.date) }}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        v-if="targets(day.date).length === 0"
                                        class="min-h-11"
                                        disabled
                                    >
                                        No day ahead in this {{ view }}.
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </li>

                        <!-- Where the post lands, and at what time, before
                             it is let go. -->
                        <li
                            v-if="lifted !== null && over === day.date"
                            class="pointer-events-none rounded-sm border border-dashed border-ring px-2 py-1.5"
                            aria-hidden="true"
                            data-test="drop-hint"
                        >
                            <span class="font-mono font-medium">
                                {{ lifted.entry.time }}
                            </span>
                            <span class="block text-muted-foreground">
                                Moves to
                                {{
                                    formatDate(day.date, {
                                        weekday: 'short',
                                        day: 'numeric',
                                        month: 'short',
                                    })
                                }}
                            </span>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </div>
</template>
