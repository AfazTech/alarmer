<script setup lang="ts">
import Shell from '../components/Shell.vue';
interface Source {id:string;name:string;transport:string;enabled:boolean|number}
interface EventRow {id:string;source_id:string;external_event_id:string;state:string;received_at:string}
interface Page<T> {data:T[];prev_page_url:string|null;next_page_url:string|null}
defineProps<{workspace:string;manage:boolean;sources:Page<Source>;events:Page<EventRow>;csrf:string}>();
</script>
<template>
<Shell signed-in>
<p><a :href="'/workspaces/'+workspace">Back to workspace</a></p>
<h1>Sources</h1>
<section v-if="manage"><h2>Create source</h2><form method="post" :action="'/workspaces/'+workspace+'/sources'"><input type="hidden" name="_token" :value="csrf"><label>Name <input name="name" maxlength="100" required></label><label>Transport <select name="transport"><option value="native">Native API</option><option value="webhook">Webhook (canonical JSON)</option></select></label><button>Create source</button></form></section>
<section><h2>Configured sources</h2><div class="table-wrap"><table><thead><tr><th>Name</th><th>Transport</th><th>Endpoint</th><th>Status</th><th v-if="manage">Actions</th></tr></thead><tbody><tr v-if="!sources.data.length"><td colspan="5">No sources configured.</td></tr><tr v-for="source in sources.data" :key="source.id"><td>{{source.name}}</td><td>{{source.transport}}</td><td><code>/api/v1/{{source.transport==='native'?'events':'webhooks'}}/{{source.id}}</code></td><td>{{source.enabled?'Enabled':'Disabled'}}</td><td v-if="manage"><form method="post" :action="'/workspaces/'+workspace+'/sources/'+source.id+'/toggle'"><input type="hidden" name="_token" :value="csrf"><button>{{source.enabled?'Disable':'Enable'}}</button></form><form method="post" :action="'/workspaces/'+workspace+'/sources/'+source.id+'/rotate'"><input type="hidden" name="_token" :value="csrf"><button>Rotate token</button></form></td></tr></tbody></table></div><nav class="pagination"><a v-if="sources.prev_page_url" :href="sources.prev_page_url">Previous</a><a v-if="sources.next_page_url" :href="sources.next_page_url">Next</a></nav></section>
<section><h2>Event receipts</h2><p>Normalized does not mean delivered.</p><div class="table-wrap"><table><thead><tr><th>Event ID</th><th>Source</th><th>State</th><th>Received (UTC)</th></tr></thead><tbody><tr v-if="!events.data.length"><td colspan="4">No events received.</td></tr><tr v-for="event in events.data" :key="event.id"><td>{{event.external_event_id}}</td><td>{{event.source_id}}</td><td>{{event.state}}</td><td>{{event.received_at}}</td></tr></tbody></table></div><nav class="pagination"><a v-if="events.prev_page_url" :href="events.prev_page_url">Previous</a><a v-if="events.next_page_url" :href="events.next_page_url">Next</a></nav></section>
</Shell>
</template>
