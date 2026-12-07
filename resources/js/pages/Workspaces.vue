<script setup lang="ts">
import Shell from '../components/Shell.vue';
interface Space {id:string;name:string;role:string}
defineProps<{spaces:{data:Space[];prev_page_url:string|null;next_page_url:string|null}}>();
</script>
<template><Shell signed-in><h1>Workspaces</h1><section><p v-if="!spaces.data.length">No workspace memberships.</p><p v-for="space in spaces.data" :key="space.id"><a :href="'/workspaces/'+space.id">{{ space.name }}</a> — {{ space.role }}</p><nav class="pagination"><a v-if="spaces.prev_page_url" :href="spaces.prev_page_url">Previous</a><a v-if="spaces.next_page_url" :href="spaces.next_page_url">Next</a></nav></section></Shell></template>
