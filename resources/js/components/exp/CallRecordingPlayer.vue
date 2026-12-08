<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Play, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { recording } from '@/routes/calls';

defineProps<{ interactionId: number }>();

const page = usePage();
const canListen = computed(() => {
    const permissions = page.props.auth.permissions;

    return permissions.includes('view pbx')
        || (permissions.includes('view cases') && permissions.includes('view call history'));
});

const open = ref(false);
const failed = ref(false);

function openRecording(): void {
    failed.value = false;
    open.value = true;
}
</script>

<template>
    <div v-if="canListen" class="mt-1.5">
        <Button v-if="!open" type="button" variant="outline" size="sm" @click="openRecording">
            <Play class="size-3.5" aria-hidden="true" />
            Play recording
        </Button>

        <div v-else class="flex flex-wrap items-center gap-2">
            <audio
                v-if="!failed"
                :src="recording.url(interactionId)"
                class="h-9 w-64 max-w-full"
                controls
                autoplay
                aria-label="Call recording"
                @error="failed = true"
            />
            <p v-else class="text-xs text-muted-foreground" role="status">
                Recording unavailable.
            </p>
            <Button type="button" variant="ghost" size="icon-sm" aria-label="Close recording player" @click="open = false">
                <X class="size-4" aria-hidden="true" />
            </Button>
        </div>
    </div>
</template>
