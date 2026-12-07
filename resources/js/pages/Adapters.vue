<script setup lang="ts">
import {ref} from 'vue';
import Shell from '../components/Shell.vue';
interface Version {id:string;adapter_id:string;revision:number;created_at:string;name:string}
const props = defineProps<{workspace:string;versions:{data:Version[];prev_page_url:string|null;next_page_url:string|null};preset:string;sample:string;csrf:string}>();
const name=ref('Zabbix');
const family=ref('');
const definition=ref(JSON.stringify(JSON.parse(props.preset),null,2));
const payload=ref(JSON.stringify(JSON.parse(props.sample),null,2));
const result=ref('');
const busy=ref(false);
async function preview(){
    busy.value=true; result.value='';
    try {
        const response=await fetch('/workspaces/'+props.workspace+'/adapters/preview',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':props.csrf},body:JSON.stringify({definition:definition.value,payload:payload.value})});
        const data=await response.json();
        result.value=JSON.stringify(response.ok?data.data:(data.errors||data.message||data),null,2);
    } catch { result.value='Preview request failed.'; }
    finally {busy.value=false;}
}
function preset(){name.value='Zabbix';family.value='';definition.value=JSON.stringify(JSON.parse(props.preset),null,2);payload.value=JSON.stringify(JSON.parse(props.sample),null,2);result.value='';}
async function load(file:Event){
    const target=file.target as HTMLInputElement;
    const selected=target.files?.[0];
    if(!selected)return;
    if(selected.size>65536){result.value='Definition exceeds 64 KiB.';return;}
    try {definition.value=JSON.stringify(JSON.parse(await selected.text()),null,2);result.value='';}
    catch {result.value='Invalid JSON file.';}
}
</script>
<template>
<Shell signed-in>
<p><a :href="'/workspaces/'+workspace+'/sources'">Back to sources</a></p>
<h1>Adapters</h1>
<section><h2>Publish immutable revision</h2><p>Configure a mapping or import an exported JSON definition. Preview does not create events or jobs. Existing sources keep their selected revision.</p>
<button type="button" @click="preset">Load Zabbix template</button>
<label>Import JSON <input type="file" accept=".json,application/json" @change="load"></label>
<form method="post" :action="'/workspaces/'+workspace+'/adapters'">
<input type="hidden" name="_token" :value="csrf">
<label>Adapter name <input v-model="name" name="name" maxlength="100" required></label>
<label>Existing family ID (optional for new revision) <input v-model="family" name="adapter_id" maxlength="26"></label>
<label>Definition <textarea v-model="definition" name="definition" rows="16" maxlength="65536" required></textarea></label>
<label>Sample payload <textarea v-model="payload" rows="10" maxlength="65536"></textarea></label>
<button type="button" :disabled="busy" @click="preview">{{busy?'Previewing...':'Preview mapping'}}</button>
<pre v-if="result" aria-live="polite">{{result}}</pre>
<button type="submit">Publish revision</button>
</form></section>
<section><h2>Published versions</h2><p>Copy a revision ID to bind it to a webhook source. Publishing a new revision never replaces an existing version.</p>
<div class="table-wrap"><table><thead><tr><th>Adapter</th><th>Family ID</th><th>Revision ID</th><th>Export</th></tr></thead><tbody><tr v-if="!versions.data.length"><td colspan="4">No adapters published.</td></tr><tr v-for="version in versions.data" :key="version.id"><td>{{version.name}} v{{version.revision}}</td><td><code>{{version.adapter_id}}</code></td><td><code>{{version.id}}</code></td><td><a :href="'/workspaces/'+workspace+'/adapters/'+version.id+'/export'">JSON</a></td></tr></tbody></table></div>
<nav class="pagination"><a v-if="versions.prev_page_url" :href="versions.prev_page_url">Previous</a><a v-if="versions.next_page_url" :href="versions.next_page_url">Next</a></nav></section>
</Shell>
</template>
<style scoped>textarea{display:block;width:100%;font:13px monospace;padding:10px;border:1px solid #bdc5d0;border-radius:5px}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#f6f7f9;padding:12px}button{margin:4px}</style>
