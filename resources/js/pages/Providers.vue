<script setup lang="ts">
import {ref} from 'vue';
import Shell from '../components/Shell.vue';
const channel=ref('telegram');
const channels=['telegram','bale','sms','call','push'];
const gateway=(value:string)=>['sms','call','push'].includes(value);
interface Provider{id:string;name:string;channel:string;revision:number;enabled:boolean|number;interval_seconds:number;next_send_at:string|null;destination_count:number}
defineProps<{workspace:string;csrf:string;instances:{data:Provider[];prev_page_url:string|null;next_page_url:string|null}}>();
</script>
<template><Shell signed-in>
<p><a :href="'/workspaces/'+workspace+'/alerts'">Back to destinations</a> | <a :href="'/workspaces/'+workspace+'/channels'">Communication channels</a></p>
<h1>Shared providers</h1><p>Store credentials once and select the provider when creating a destination. A shared interval applies across all its destinations. Stored credentials are never displayed. Pausing a provider defers pending work; it cannot cancel an in-flight call.</p>
<section><h2>Create provider</h2><form method="post" :action="'/workspaces/'+workspace+'/providers'"><input type="hidden" name="_token" :value="csrf"><label>Name <input name="name" required maxlength="100"></label><label>Channel <select name="channel" v-model="channel"><option v-for="c in channels" :key="c">{{c}}</option></select></label><label v-if="gateway(channel)">Gateway HTTPS URL <input name="endpoint" required maxlength="2048"></label><label>Credential <input name="token" type="password" required maxlength="256" autocomplete="new-password"></label><label>Shared minimum interval (seconds) <input name="interval_seconds" type="number" min="1" max="3600" value="5" required></label><button>Create provider</button></form></section>
<section v-for="p in instances.data" :key="p.id"><h2>{{p.name}} <small>{{p.channel}} / revision {{p.revision}}</small></h2><p>{{p.enabled?'Enabled':'Paused'}} | {{p.destination_count}} destinations | Next permitted claim: {{p.next_send_at||'Now'}} UTC</p><p><code>{{p.id}}</code></p>
<form method="post" :action="'/workspaces/'+workspace+'/providers/'+p.id+'/toggle'"><input type="hidden" name="_token" :value="csrf"><button>{{p.enabled?'Pause':'Resume'}}</button></form>
<details><summary>Settings</summary><form method="post" :action="'/workspaces/'+workspace+'/providers/'+p.id+'/configure'"><input type="hidden" name="_token" :value="csrf"><label>Name <input name="name" :value="p.name" required maxlength="100"></label><label>Interval (seconds) <input name="interval_seconds" type="number" :value="p.interval_seconds" min="1" max="3600" required></label><button>Save settings</button></form></details>
<details><summary>Replace credentials</summary><p>New claims use the new credential revision. Existing in-flight work may still use the old one.</p><form method="post" :action="'/workspaces/'+workspace+'/providers/'+p.id+'/rotate'"><input type="hidden" name="_token" :value="csrf"><label v-if="gateway(p.channel)">Gateway HTTPS URL <input name="endpoint" maxlength="2048" required></label><label>New credential <input type="password" name="token" maxlength="256" required autocomplete="new-password"></label><button>Rotate credentials</button></form></details>
</section><p v-if="!instances.data.length">No shared providers.</p><nav class="pagination"><a v-if="instances.prev_page_url" :href="instances.prev_page_url">Previous</a><a v-if="instances.next_page_url" :href="instances.next_page_url">Next</a></nav></Shell></template>
