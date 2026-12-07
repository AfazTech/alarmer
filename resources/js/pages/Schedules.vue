<script setup lang="ts">
import {ref} from 'vue';
import Shell from '../components/Shell.vue';
interface Page<T>{data:T[];prev_page_url:string|null;next_page_url:string|null}
interface Schedule{id:string;source_id:string;name:string;kind:string;timezone:string;definition:string;missed_policy:string;enabled:boolean|number;next_at:string|null}
interface Occurrence{id:string;name:string;scheduled_at:string;state:string;event_id:string|null}
defineProps<{workspace:string;manage:boolean;schedules:Page<Schedule>;occurrences:Page<Occurrence>;csrf:string}>();
const kind=ref('interval');
</script>
<template>
<Shell signed-in>
<p><a :href="'/workspaces/'+workspace">Back to workspace</a></p><h1>Scheduled sources</h1>
<section v-if="manage"><h2>Create a reminder source</h2><p>Each scheduled occurrence produces an independent canonical event. Create a routing rule for the generated source to send notifications.</p>
<form method="post" :action="'/workspaces/'+workspace+'/schedules'"><input type="hidden" name="_token" :value="csrf">
<label>Name <input name="name" maxlength="100" required></label>
<label>Schedule <select v-model="kind" name="kind"><option value="interval">Interval</option><option value="cron">Cron</option><option value="once">One time</option></select></label>
<label>Timezone (IANA) <input name="timezone" value="UTC" required maxlength="64"></label>
<label v-if="kind==='interval'">Interval seconds <input name="interval_seconds" type="number" min="60" max="31536000" value="300" required></label>
<label v-if="kind==='cron'">Cron (five fields) <input name="cron" value="0 9 * * *" required></label>
<label v-if="kind==='once'">Time with offset (RFC3339) <input name="once_at" placeholder="2027-01-01T09:00:00+01:00" required></label>
<label>Missed occurrence policy <select name="missed_policy"><option value="catch_up">Catch up</option><option value="skip">Skip if at least 60 seconds late</option></select></label>
<label>Alert title <input name="title" maxlength="255" required></label><label>Message <textarea name="message" rows="3" maxlength="8192"></textarea></label>
<label>Severity <select name="severity"><option value="info">Info</option><option value="warning">Warning</option><option value="error">Error</option><option value="critical">Critical</option><option value="unknown">Unknown</option></select></label><button>Create schedule</button>
</form></section>
<section><h2>Schedules</h2><div class="table-wrap"><table><thead><tr><th>Name / Source ID</th><th>Timing</th><th>Next (UTC)</th><th>Status</th></tr></thead><tbody><tr v-if="!schedules.data.length"><td colspan="4">No schedules.</td></tr><tr v-for="s in schedules.data" :key="s.id"><td>{{s.name}}<p><code>{{s.source_id}}</code></p></td><td>{{s.kind}} · {{s.timezone}}<p><code>{{s.definition}}</code></p>{{s.missed_policy}}</td><td>{{s.next_at||'—'}}</td><td>{{!s.next_at?'Completed':s.enabled?'Enabled':'Paused'}}<form v-if="manage && s.next_at" method="post" :action="'/workspaces/'+workspace+'/schedules/'+s.id+'/toggle'"><input type="hidden" name="_token" :value="csrf"><button>{{s.enabled?'Pause':'Resume'}}</button></form></td></tr></tbody></table></div><nav class="pagination"><a v-if="schedules.prev_page_url" :href="schedules.prev_page_url">Previous</a><a v-if="schedules.next_page_url" :href="schedules.next_page_url">Next</a></nav></section>
<section><h2>Occurrence history</h2><div class="table-wrap"><table><thead><tr><th>Schedule</th><th>Scheduled (UTC)</th><th>Outcome</th><th>Event</th></tr></thead><tbody><tr v-if="!occurrences.data.length"><td colspan="4">No occurrences.</td></tr><tr v-for="o in occurrences.data" :key="o.id"><td>{{o.name}}</td><td>{{o.scheduled_at}}</td><td>{{o.state}}</td><td><a v-if="o.event_id" :href="'/workspaces/'+workspace+'/events/'+o.event_id">View event</a></td></tr></tbody></table></div><nav class="pagination"><a v-if="occurrences.prev_page_url" :href="occurrences.prev_page_url">Previous</a><a v-if="occurrences.next_page_url" :href="occurrences.next_page_url">Next</a></nav></section>
</Shell></template>
