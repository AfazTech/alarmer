export type GraphNode = Record<string, unknown> & { id: string; kind: string };
export type PolicyGraph = Record<string, unknown> & { entry: string; nodes: GraphNode[] };
export function parseGraph(raw: string): PolicyGraph | null {
    try {
        const g = JSON.parse(raw);
        if (!g || typeof g !== 'object' || Array.isArray(g) || typeof g.entry !== 'string' || !Array.isArray(g.nodes) || g.nodes.some((n: unknown) => !n || typeof n !== 'object' || Array.isArray(n) || typeof (n as GraphNode).id !== 'string' || typeof (n as GraphNode).kind !== 'string')) return null;
        return g as PolicyGraph;
    } catch { return null; }
}
export function patchGraph(graph: PolicyGraph, fields: Record<string, unknown>): PolicyGraph {
    return {...graph, ...fields};
}
export function patchNode(graph: PolicyGraph, id: string, fields: Record<string, unknown>): PolicyGraph {
    return {...graph, nodes: graph.nodes.map(n => n.id===id ? {...n,...fields} : n)};
}
export function renameNode(graph: PolicyGraph, from: string, to: string): PolicyGraph {
    if (!/^[A-Za-z][A-Za-z0-9_-]{0,47}$/.test(to) || graph.nodes.some(n => n.id===to && n.id!==from)) throw Error('Invalid or duplicate node ID.');
    return {...graph,entry:graph.entry===from?to:graph.entry,nodes:graph.nodes.map(n=>{
        const next={...n};
        if(n.id===from) next.id=to;
        for(const edge of ['next','true','false']) if(next[edge]===from) next[edge]=to;
        return next;
    })};
}
export function addNode(graph: PolicyGraph, kind: string): PolicyGraph {
    if(graph.nodes.length>=24) throw Error('At most 24 nodes.');
    let i=1;while(graph.nodes.some(n=>n.id===kind+i))i++;
    const id=kind+i;
    const finish=graph.nodes.find(n=>n.kind==='finish')?.id||'';
    const node:GraphNode=kind==='delay'?{id,kind,seconds:60,next:finish}:kind==='notification'?{id,kind,destinations:[],next:finish}:kind==='condition'?{id,kind,expression:{path:'alert.acknowledged',op:'eq',value:false},true:finish,false:finish}:{id,kind:'finish'};
    return {...graph,nodes:[...graph.nodes,node]};
}
export function removeNode(graph: PolicyGraph, id: string): PolicyGraph {
    // Preserve all edges (including now-dangling references) for explicit user repair.
    return {...graph,nodes:graph.nodes.filter(n=>n.id!==id)};
}
export function edges(node: GraphNode): {target:string;label:string}[] {
    return (node.kind==='condition'?['true','false']:node.kind==='finish'?[]:['next']).filter(k=>typeof node[k]==='string').map(k=>({target:node[k] as string,label:k}));
}
