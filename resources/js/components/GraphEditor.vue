<script setup lang="ts">
import {computed,ref,watch} from 'vue';
import {parseGraph,patchGraph,patchNode,renameNode,addNode,removeNode,edges,type GraphNode,type PolicyGraph} from '../lib/policyGraph';
const props=defineProps<{sources:{id:string;name:string}[];destinations:{id:string;name:string}[]}>();
const model=defineModel<string>({required:true});
const emit=defineEmits<{valid:[boolean]}>();
const mode=ref('json'),selected=ref(''),kind=ref('notification'),error=ref('');
const graph=computed(()=>parseGraph(model.value));
const active=computed(()=>graph.value?.nodes.find(n=>n.id===selected.value)||graph.value?.nodes[0]);
watch(graph,g=>{if(g&&!g.nodes.some(n=>n.id===selected.value))selected.value=g.nodes[0]?.id||'';},{immediate:true});
watch([graph,error],()=>emit('valid',!!graph.value&&!error.value),{immediate:true});
function update(g:PolicyGraph){model.value=JSON.stringify(g,null,2);error.value='';}
function field(key:string,value:unknown){if(graph.value)update(patchGraph(graph.value,{[key]:value}));}
function nodeField(id:string,key:string,value:unknown){if(graph.value)update(patchNode(graph.value,id,{[key]:value}));}
function jsonField(event:Event,key:string,id?:string){const value=(event.target as HTMLTextAreaElement).value;try{const parsed=value.trim()?JSON.parse(value):undefined;if(id)nodeField(id,key,parsed);else field(key,parsed);}catch{error.value='Invalid JSON in '+key+'; correct it or explicitly discard the invalid edit.';}}
function scalar(event:Event){return (event.target as HTMLInputElement).value;}
function rename(id:string,event:Event){if(!graph.value)return;try{const to=scalar(event);update(renameNode(graph.value,id,to));selected.value=to;}catch(e){error.value=String(e);}}
function add(){if(!graph.value)return;try{const next=addNode(graph.value,kind.value);update(next);selected.value=next.nodes.at(-1)?.id||'';}catch(e){error.value=String(e);}}
function remove(id:string){if(graph.value)update(removeNode(graph.value,id));}
function switchMode(next:string){if(error.value){return;}mode.value=next;}
function discard(){error.value='';mode.value='json';}
const layout=computed(()=>{
    const nodes=graph.value?.nodes||[];
    const depths=new Map<string,number>(),seen=new Set<string>();let budget=256;
    const visit=(id:string,d:number)=>{if(--budget<0||d>24||seen.has(id)||(depths.has(id)&&(depths.get(id)??0)>=d))return;const n=nodes.find(x=>x.id===id);if(!n)return;depths.set(id,Math.max(depths.get(id)||0,d));seen.add(id);for(const edge of edges(n))visit(edge.target,d+1);seen.delete(id);};
    if(graph.value)visit(graph.value.entry,0);
    const rows=new Map<number,number>();const positions=new Map<string,{x:number;y:number}>();
    for(const n of nodes){const d=depths.get(n.id)??0;const r=rows.get(d)||0;rows.set(d,r+1);positions.set(n.id,{x:20+d*190,y:20+r*100});}
    return {positions,width:Math.max(360,...Array.from(positions.values(),p=>p.x+165)),height:Math.max(140,...Array.from(positions.values(),p=>p.y+80))};
});
const visibleNodes=computed<GraphNode[]>(()=>mode.value==='visual'?(active.value?[active.value]:[]):graph.value?.nodes||[]);
function position(id:string){return layout.value.positions.get(id)||{x:0,y:0};}
function text(value:unknown){return value===undefined?'':JSON.stringify(value,null,2);}
function list(value:unknown){return Array.isArray(value)?value.join(', '):'';}
function names(value:string){return value.split(',').map(s=>s.trim()).filter(Boolean);}
function object(value:unknown):Record<string,unknown>{return value&&typeof value==='object'&&!Array.isArray(value)?value as Record<string,unknown>:{};}
</script>
<template>
<div class="graph-editor">
<div class="tabs"><button v-for="m in ['form','visual','json']" :key="m" type="button" :class="{active:mode===m}" :disabled="!!error" @click="switchMode(m)">{{m==='json'?'JSON':m==='form'?'Form builder':'Visual builder'}}</button></div>
<p v-if="error" role="alert">{{error}} <button type="button" @click="discard">Discard invalid field edit</button></p>
<textarea v-if="mode==='json'" v-model="model" rows="20" maxlength="65536" aria-label="Rule JSON"></textarea>
<p v-else-if="!graph">Invalid graph JSON. Return to JSON and repair it.</p>
<template v-else>
<p>All views edit the same graph. Unknown references remain visible until repaired; switching modes does not rewrite JSON.</p>
<div class="fields">
<label>Source ID <select :value="(graph?.sources as string[]|undefined)?.[0]||''" @change="field('sources',[scalar($event)])"><option v-if="!(props.sources.some(s=>s.id===(graph?.sources as string[]|undefined)?.[0]))" :value="(graph?.sources as string[]|undefined)?.[0]||''">{{(graph?.sources as string[]|undefined)?.[0]||'Choose source'}}</option><option v-for="s in sources" :key="s.id" :value="s.id">{{s.name}}</option></select></label>
<label>Identity paths (comma-separated) <input :value="list(graph.identity)" @change="field('identity',names(scalar($event)))"></label>
<label>Match expression (JSON) <textarea :value="text(graph.match)" rows="4" @change="jsonField($event,'match')"></textarea></label>
<label>Entry node <select :value="graph.entry" @change="field('entry',scalar($event))"><option v-if="!graph.nodes.some(n=>n.id===graph!.entry)" :value="graph.entry">{{graph.entry}} (missing)</option><option v-for="n in graph.nodes" :key="n.id" :value="n.id">{{n.id}}</option></select></label>
<label>Priority <input type="number" min="0" max="100" :value="graph.priority??0" @change="field('priority',Number(scalar($event)))"></label>
<details><summary>Resolution, retry, actions, grouping and storm policies</summary><label v-for="key in ['resolve','retry','actions','grouping','storm']" :key="key">{{key}} (JSON) <textarea :value="text(graph[key])" rows="4" @change="jsonField($event,key)"></textarea></label></details>
</div>
<div v-if="mode==='visual'" class="canvas"><svg :width="layout.width" :height="layout.height" :viewBox="'0 0 '+layout.width+' '+layout.height" role="img" aria-label="Rule graph">
<defs><marker id="arrow" markerWidth="7" markerHeight="7" refX="6" refY="3" orient="auto"><path d="M0,0 L6,3 L0,6" fill="#758294"/></marker></defs>
<template v-for="n in graph.nodes" :key="n.id"><template v-for="edge in edges(n)" :key="edge.label"><g v-if="layout.positions.has(edge.target)"><line :x1="position(n.id).x+140" :y1="position(n.id).y+27" :x2="position(edge.target).x" :y2="position(edge.target).y+27" stroke="#758294" stroke-width="1.5" marker-end="url(#arrow)"/><text :x="(position(n.id).x+140+position(edge.target).x)/2" :y="(position(n.id).y+position(edge.target).y)/2+20" font-size="10" text-anchor="middle" fill="#526070">{{edge.label}}</text></g></template></template>
<g v-for="n in graph.nodes" :key="n.id" role="button" tabindex="0" :aria-label="'Edit '+n.id" @click="selected=n.id" @keydown.enter="selected=n.id" @keydown.space.prevent="selected=n.id" style="cursor:pointer"><rect :x="position(n.id).x" :y="position(n.id).y" width="140" height="54" rx="6" :fill="n.id===active?.id?'#e1edff':'#fff'" :stroke="n.id===graph.entry?'#2864b5':'#8291a3'"/><text :x="position(n.id).x+8" :y="position(n.id).y+20" font-size="12" font-weight="600" fill="#182538">{{n.id.slice(0,19)}}</text><text :x="position(n.id).x+8" :y="position(n.id).y+38" font-size="11" fill="#526070">{{n.kind}}</text></g>
</svg></div>
<div class="node-toolbar"><select v-model="kind"><option>notification</option><option>delay</option><option>condition</option><option>finish</option></select><button type="button" @click="add">Add node</button></div>
<section v-for="n in visibleNodes" :key="n.id" class="node"><h3>{{n.kind}} / {{n.id}}</h3>
<label>ID <input :value="n.id" @change="rename(n.id,$event)"></label>
<label v-for="edge in (n.kind==='condition'?['true','false']:n.kind==='finish'?[]:['next'])" :key="edge">{{edge}} <select :value="String(n[edge]??'')" @change="nodeField(n.id,edge,scalar($event))"><option v-if="!graph.nodes.some(x=>x.id===n[edge])" :value="String(n[edge]??'')">{{n[edge]||'Choose target'}} (missing)</option><option v-for="target in graph.nodes" :key="target.id" :value="target.id">{{target.id}}</option></select></label>
<label v-if="n.kind==='delay'">Seconds <input type="number" min="1" max="604800" :value="n.seconds" @change="nodeField(n.id,'seconds',Number(scalar($event)))"></label>
<label v-if="n.kind==='condition'">Expression (JSON) <textarea :value="text(n.expression)" rows="5" @change="jsonField($event,'expression',n.id)"></textarea></label>
<template v-if="n.kind==='notification'">
<label>Recipient mode <select :value="n.recipient?'directory':'direct'" @change="nodeField(n.id,'recipient',scalar($event)==='directory'?{kind:'contact',id:''}:undefined);nodeField(n.id,'destinations',scalar($event)==='directory'?undefined:[]);if(scalar($event)==='directory')nodeField(n.id,'fallback',undefined)"><option value="direct">Direct destinations</option><option value="directory">Contact / group / rotation</option></select></label><template v-if="n.recipient"><label>Recipient kind <select :value="object(n.recipient).kind" @change="nodeField(n.id,'recipient',{...object(n.recipient),kind:scalar($event)})"><option>contact</option><option>group</option><option>rotation</option></select></label><label>Directory entry ID <input :value="object(n.recipient).id" @change="nodeField(n.id,'recipient',{...object(n.recipient),id:scalar($event)})"></label></template><template v-else><label>Destination IDs (comma-separated) <input :value="list(n.destinations)" @change="nodeField(n.id,'destinations',names(scalar($event)))"></label><details><summary>Available destination IDs</summary><p v-for="d in destinations" :key="d.id">{{d.name}}: <code>{{d.id}}</code></p></details></template>
<label><input type="checkbox" :checked="n.interactive===true" @change="nodeField(n.id,'interactive',($event.target as HTMLInputElement).checked)"> Include signed acknowledgement link (supported channels)</label><label><input type="checkbox" :checked="n.stop_on_ack===true" @change="nodeField(n.id,'stop_on_ack',($event.target as HTMLInputElement).checked)"> Stop on acknowledgement</label>
<label><input type="checkbox" :checked="n.respect_silence!==false" @change="nodeField(n.id,'respect_silence',($event.target as HTMLInputElement).checked)"> Respect silence / maintenance</label>
<label v-if="!n.recipient">Fallback ID (optional) <input :value="n.fallback??''" @change="nodeField(n.id,'fallback',scalar($event)||undefined)"></label>
<label>Repeat (JSON; blank disables) <textarea :value="text(n.repeat)" rows="3" @change="jsonField($event,'repeat',n.id)"></textarea></label>
<label>Library template revision ID <input :value="n.template_version_id??''" @change="nodeField(n.id,'template_version_id',scalar($event)||undefined)"></label>
<label>Inline template JSON (blank if using library) <textarea :value="text(n.template)" rows="4" @change="jsonField($event,'template',n.id)"></textarea></label>
</template>
<button type="button" @click="remove(n.id)">Remove node</button>
</section>
</template>
</div>
</template>
<style scoped>.tabs,.node-toolbar{display:flex;gap:6px;flex-wrap:wrap;margin:8px 0}.tabs button.active{background:#1d497e;color:white}.fields,.node{border:1px solid #c8d0db;border-radius:6px;padding:12px;margin:10px 0}.canvas{overflow:auto;border:1px solid #c8d0db;border-radius:6px;background:#f5f7fa}.graph-editor textarea{display:block;width:100%;font:13px monospace;box-sizing:border-box}.node label,.fields label{display:block;margin:8px 0}</style>
