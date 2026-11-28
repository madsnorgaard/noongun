<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import TextLink from '@/components/TextLink.vue';
import { voice } from '@/lib/voice';
import { index as queue } from '@/routes/queue';

defineOptions({
    layout: {
        title: voice.notFound,
        description: 'This address does not lead to a page.',
    },
});
</script>

<template>
    <Head title="Page not found" />

    <p class="text-base">
        <TextLink :href="queue()" data-test="back-to-queue">
            Back to the queue
        </TextLink>
    </p>
</template>
