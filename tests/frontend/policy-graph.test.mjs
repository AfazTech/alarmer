import {test} from 'node:test';
import assert from 'node:assert/strict';
import {parseGraph,patchGraph,patchNode,renameNode,addNode,removeNode,edges} from '../../resources/js/lib/policyGraph.ts';
test('advanced graph preserves all fields across model parsing and targeted edits',()=>{
    const definition={entry:'check',grouping:{paths:['labels.dc'],window_seconds:30},actions:{acknowledge:['owner']},nodes:[{id:'check',kind:'condition',expression:{path:'alert.acknowledged',op:'eq',value:false},true:'send',false:'end'},{id:'send',kind:'notification',destinations:['one'],next:'end',template:{telegram:'{{ event.title }}'},repeat:{count:2,interval_seconds:20},fallback:'two'},{id:'end',kind:'finish'}],resolve:{conditional:{op:'exists',path:'metadata.recovered'}}};
    const parsed=parseGraph(JSON.stringify(definition));
    assert.deepEqual(parsed,definition);
    assert.deepEqual(parseGraph(JSON.stringify(parsed)),definition);
    const changed=patchNode(parsed,'send',{stop_on_ack:true});
    assert.deepEqual(changed.nodes[1].template,definition.nodes[1].template);
    assert.deepEqual(changed.grouping,definition.grouping);
    assert.deepEqual(patchGraph(changed,{priority:90}).resolve,definition.resolve);
    const renamed=renameNode(changed,'send','escalate');
    assert.equal(renamed.nodes[0].true,'escalate');
    assert.deepEqual(edges(renamed.nodes[0]),[{label:'true',target:'escalate'},{label:'false',target:'end'}]);
    assert.deepEqual(removeNode(addNode(renamed,'delay'),'delay1'),renamed);
});
