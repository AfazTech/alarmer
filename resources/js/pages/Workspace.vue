<script setup lang="ts">
import Shell from '../components/Shell.vue';
interface Key {id:string;name:string;expires_at:string;revoked_at:string|null}
interface Entry {action:string;created_at:string}
interface Page<T> {data:T[];prev_page_url:string|null;next_page_url:string|null}
defineProps<{space:{id:string;name:string};role:string;manage:boolean;keys:Page<Key>|[];audit:Page<Entry>|[];csrf:string}>();
</script>
<template><Shell signed-in><h1>{{ space.name }}</h1><p>Role: {{ role }}</p><template v-if="manage && !Array.isArray(keys) && !Array.isArray(audit)">
<section><h2>API keys</h2><p>Scope: workspace:read. Keys expire and are displayed only once.</p><form method="post" :action="'/workspaces/'+space.id+'/keys'"><input type="hidden" name="_token" :value="csrf"><label>Name <input name="name" required maxlength="100"></label><label>Validity (days) <input name="days" type="number" min="1" max="365" value="30" required></label><button>Create key</button></form><div class="table-wrap"><table><thead><tr><th>Name</th><th>Expires</th><th>Action</th></tr></thead><tbody><tr v-if="!keys.data.length"><td colspan="3">No API keys.</td></tr><tr v-for="key in keys.data" :key="key.id"><td>{{key.name}}</td><td>{{key.expires_at}}</td><td><span v-if="key.revoked_at">Revoked</span><form v-else method="post" :action="'/workspaces/'+space.id+'/keys/'+key.id"><input type="hidden" name="_token" :value="csrf"><input type="hidden" name="_method" value="DELETE"><button>Revoke</button></form></td></tr></tbody></table></div><nav class="pagination"><a v-if="keys.prev_page_url" :href="keys.prev_page_url">Previous</a><a v-if="keys.next_page_url" :href="keys.next_page_url">Next</a></nav></section>
<section><h2>Audit history</h2><p v-if="!audit.data.length">No audit entries.</p><p v-for="(entry,i) in audit.data" :key="i">{{entry.created_at}} — {{entry.action}}</p><nav class="pagination"><a v-if="audit.prev_page_url" :href="audit.prev_page_url">Previous</a><a v-if="audit.next_page_url" :href="audit.next_page_url">Next</a></nav></section>
</template></Shell></template>
