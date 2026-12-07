<script setup lang="ts">
import {usePage} from '@inertiajs/vue3';
import {computed} from 'vue';
defineProps<{signedIn?: boolean}>();
const page = usePage<{csrf: string; errors: Record<string,string>}>();
const csrf = computed(() => page.props.csrf);
</script>
<template>
<header><strong>Alarmer</strong><a v-if="signedIn" href="/workspaces">Workspaces</a><form v-if="signedIn" method="post" action="/logout"><input type="hidden" name="_token" :value="csrf"><button>Sign out</button></form></header>
<main><section v-if="Object.keys(page.props.errors || {}).length" class="error" role="alert"><p v-for="(error,key) in page.props.errors" :key="key">{{ error }}</p></section><slot /></main>
</template>
