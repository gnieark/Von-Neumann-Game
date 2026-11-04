const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

function loadMannies() {
    const source = readFileSync(join(__dirname, '../public/assets/mannies.js'), 'utf8');
    const end = source.lastIndexOf('\n}');
    const calls = [];
    const window = {VNG: {t: (_i,k,f) => f, escapeHtml: (v) => String(v).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('"','&quot;'),
        numberValue: String, formatText:(s)=>s, probeApiPath: (p) => '/api/probe' + p, apiJson: async (path, options) => {calls.push({path,...options}); return {transfer: {status:'queued'}};}}};
    const document = {body:{dataset:{authenticated:'0'}},addEventListener(){}};
    runInNewContext(source.slice(0,end) + '\nwindow.testPage={state,sectorObjectInspectionTargetsFromObjects,sectorStorageTargets,renderSectorStorageTransferForm,renderExternalDeuteriumRefuelForm,renderProbeInspectionReport,storageFailureReason,submitMannyForm,updateProbeStorageDirection};' + source.slice(end), {window,document,crypto:{randomUUID:()=> 'key'}});
    return {...window.testPage,calls};
}
function loadStorage() {
    const source = readFileSync(join(__dirname, '../public/assets/sector-storage.js'), 'utf8');
    const end = source.lastIndexOf('\n}');
    const nodes = {'sector-storage-status':{textContent:''},'sector-storage-select':{innerHTML:'',disabled:false},'sector-storage-inventory':{innerHTML:''}};
    const window = {addEventListener(){}};
    const document = {getElementById: (id) => nodes[id] || null};
    runInNewContext(source.slice(0,end) + '\nwindow.testPage={state,accessibleStorageTargets,storageKindLabel,renderInventory,loadInventory,submitRetrievalForm};' + source.slice(end), {window,document,URLSearchParams,crypto:{randomUUID:()=> 'key'},FormData:class {get(k){return ({mannyId:'mny',amount:'0.01',containerId:'probe-core'})[k] || null;}}});
    window.VNG = {t: (_i,k,f)=>f,escapeHtml:(v)=>String(v).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('"','&quot;'),numberValue:String,apiJson:async()=>({}),probeApiPath:()=>'/api/probe/1'};
    return {...window.testPage,window,nodes};
}

test('local foreign probes become inspection targets while their storage and remote probes do not', () => {
    const p=loadMannies();
    p.state.currentProbeId=1;
    p.state.currentSectorObjects=[{id:'probe-2-container-probe-core',type:'probe_storage',inventoryAccessible:true},{id:'rock',type:'asteroid'}];
    p.state.currentSectorProbes=[{id:1,owned:true},{id:2,owned:false,name:'Victime'},{id:3,owned:true}];
    const local=p.sectorObjectInspectionTargetsFromObjects(p.state.currentSectorObjects);
    assert.deepEqual(Array.from(local,x=>x.id),['rock','probe-2']);
    assert.deepEqual(Array.from(p.sectorObjectInspectionTargetsFromObjects([{id:'rock',type:'asteroid'}]),x=>x.id),['rock']);
    assert.deepEqual(Array.from(p.sectorStorageTargets(),x=>x.id),['probe-2-container-probe-core']);
    assert.match(p.renderSectorStorageTransferForm(), /probe-2-container-probe-core/);
    assert.doesNotMatch(p.renderExternalDeuteriumRefuelForm(), /probe-2-container-probe-core/);
    assert.match(p.renderProbeInspectionReport({lastTask:'inspecting_sector_object',target:{type:'probe'},probeReport:{activityStatus:'inactive'}}),/inactive/);
    assert.doesNotMatch(p.renderProbeInspectionReport({lastTask:'inspecting_sector_object',target:{type:'probe'},probeReport:{activityStatus:'active'}}),/inactive/);
    assert.match(p.storageFailureReason('technical_failure'),/erreur technique/);
});

test('probe source selection enforces withdrawal and submits the opaque composite ID', async () => {
    const p=loadMannies();p.state.currentProbeId=1;
    const option={dataset:{probeStorage:'true'}}; const deposit={disabled:false};
    const form={classList:{contains:(name)=>name==='manny-sector-storage-form'},dataset:{},elements:{objectId:{selectedOptions:[option]},direction:{value:'to_storage',querySelector:()=>deposit}},querySelectorAll:()=>[{value:'0.01',dataset:{storageResource:'metals'}}]};
    const data=new Map([['objectId','probe-2-container-probe-core'],['direction','to_storage'],['containerId','probe-core'],['kind','resources']]);
    await p.submitMannyForm(form,'mny',data);
    assert.equal(deposit.disabled,true);
    assert.equal(form.elements.direction.value,'from_storage');
    assert.equal(p.calls[0].path,'/api/probe/1/mannies/mny/storage-transfers');
    assert.deepEqual(JSON.parse(p.calls[0].body),{objectId:'probe-2-container-probe-core',direction:'from_storage',containerId:'probe-core',kind:'resources',resources:{metals:0.01}});
    assert.equal(p.calls[0].headers['Idempotency-Key'],'key');
});

test('inventory and POST revocation remove selected stock and explain refusal', async () => {
    const p=loadStorage(); const id='probe-2-container-probe-core';
    p.state.targets=[{id,type:'probe_storage',name:'Sonde / Container'}]; p.state.selectedId=id; p.state.probeId=1;
    p.state.resources=[{type:'metals',amount:0.1}]; p.state.items=[{id:'item'}]; p.state.nextCursor='next';
    assert.match(p.storageKindLabel(p.state.targets[0]),/Inspected probe container/);
    p.window.VNG.apiJson=async()=>{const error=new Error('raw'); error.errorCode='target_reactivated'; throw error;};
    await p.loadInventory(false);
    assert.equal(p.state.selectedId,''); assert.equal(p.state.resources.length,0); assert.equal(p.state.items.length,0);
    assert.equal(p.state.nextCursor,''); assert.match(p.nodes['sector-storage-status'].textContent,/réveillée/);
    p.state.targets=[{id,type:'probe_storage'},{id:'other-depot',type:'depot'}];p.state.selectedId=id;
    const button={disabled:false};const form={dataset:{retrieveKind:'resources',retrieveId:'metals',retrieveAvailable:'0.1'},querySelector:()=>button};
    await p.submitRetrievalForm(form);
    assert.equal(p.state.selectedId,'');assert.match(p.nodes['sector-storage-status'].textContent,/réveillée/);
    assert.match(p.nodes['sector-storage-select'].innerHTML,/value="" selected/);
    p.state.targets=[{id,type:'probe_storage'}];p.state.selectedId=id;p.state.resources=[{type:'metals',amount:0.1}];
    let requests=0;
    p.window.VNG.apiJson=async()=>{ if (++requests===1) {const e=new Error('raw');e.errorCode='insufficient_resources';throw e;} return {resources:[],items:[],nextCursor:null};};
    await p.submitRetrievalForm(form);
    assert.equal(p.state.selectedId,id);
    assert.equal(p.state.resources.length,0);
    assert.match(p.nodes['sector-storage-status'].textContent,/contenu a changé/);
});
