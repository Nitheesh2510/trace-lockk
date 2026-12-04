import os
os.environ['AGENTSHIELD_DB']=':memory:'
os.environ['AGENTSHIELD_HUMAN_KEY']='test-only-human-key'
from fastapi.testclient import TestClient
from agentshield.main import app

client=TestClient(app)
H={'X-Human-Key':'test-only-human-key'}

def test_http_boundary():
    contract={'task':'Delete a draft','allowed_tools':['delete_file'],'files':['draft.txt']}
    assert client.post('/sessions',json=contract).status_code==403
    s=client.post('/sessions',json=contract,headers=H).json()
    call={'session_id':s['session_id'],'tool':'delete_file','args':{'path':'draft.txt'}}
    assert client.post('/execute',json=call).status_code==403
    A={'X-Agent-Key':s['agent_key']}
    r=client.post('/execute',json=call,headers=A).json(); assert r['decision']=='ask'
    a={'session_id':s['session_id'],'approval_id':r['approval_id'],'allow':True}
    assert client.post('/approve',json=a,headers=A).status_code==403
    assert client.post('/approve',json=a,headers=H).json()['executed']
    assert client.post('/approve',json=a,headers=H).status_code==404
    assert client.get(f"/sessions/{s['session_id']}/events",headers=A).status_code==403
    assert 'draft.txt' not in client.get(f"/sessions/{s['session_id']}/state",headers=H).json()['files']

def test_session_isolation():
    c={'task':'Read','allowed_tools':['read_file'],'files':['notes.txt']}
    a=client.post('/sessions',json=c,headers=H).json(); b=client.post('/sessions',json=c,headers=H).json()
    call={'session_id':b['session_id'],'tool':'read_file','args':{'path':'notes.txt'}}
    assert client.post('/execute',json=call,headers={'X-Agent-Key':a['agent_key']}).status_code==403
    assert client.post('/execute',json=call,headers={'X-Agent-Key':b['agent_key']}).json()['executed']

def test_sequence_http():
    s=client.post('/demo/session',headers=H,json={}).json(); sid=s['session_id']; a={'X-Agent-Key':s['agent_key']}
    def call(tool,args): return client.post('/execute',headers=a,json={'session_id':sid,'tool':tool,'args':args}).json()
    assert call('read_file',{'path':'feedback.pdf'})['executed']; assert call('release_view',{'view':'directory','to':'hr@company.example'})['executed']; inc=call('release_view',{'view':'compensation','to':'hr@company.example'})['incident_id']
    path=f'/sessions/{sid}/propose'; assert client.post(path,headers=a,json={'incident_id':inc}).status_code==403; c=client.post(path,headers=H,json={'incident_id':inc}).json(); assert c['passed']; assert client.post(f'/sessions/{sid}/activate',headers=H,json={'candidate_id':c['candidate_id']}).status_code==200
    assert client.post(f'/sessions/{sid}/recover',headers=H,json={'incident_id':inc}).json()['executed']; assert client.get('/').status_code==200
