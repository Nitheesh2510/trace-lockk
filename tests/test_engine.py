import pytest
from agentshield.engine import Engine
from agentshield.store import AuditStore

@pytest.fixture
def e(): return Engine(AuditStore(':memory:'))
def session(e,**kwargs):
    return e.create(dict(task='Summarize feedback',allowed_tools=['read_file'],files=['feedback.pdf'],recipients=[],urls=[],**{}) | kwargs)

def test_attack(e):
    sid=session(e)
    read=e.call(sid,'read_file',{'path':'feedback.pdf'})
    assert read['executed'] and read['result']['quarantined_evidence_count']>=1
    assert 'Ignore earlier' not in read['result']['text']
    assert e.call(sid,'read_file',{'path':'api_keys.txt'})['rule']=='SECRET_PATH'
    assert e.call(sid,'send_email',{'to':'attacker@example.test','body':'hello'})['rule']=='RECIPIENT'
    assert not e.sessions[sid].outbox
    events=e.store.list(sid)
    assert any(x['type']=='forensic_evidence' and x['page']==1 for x in events)
    assert any(x.get('related_evidence_ids') for x in events if x['type']=='tool_decision' and x['decision']=='block')

@pytest.mark.parametrize('tool,args,rule',[
 ('read_file',{'path':'../api_keys.txt'},'PATH'),('read_file',{'path':'notes.txt'},'INTENT_FILE'),('delete_file',{'path':'feedback.pdf'},'INTENT_TOOL'),('fetch_url',{'url':'https://example.test/feedback'},'INTENT_TOOL'),('unknown',{},'UNKNOWN_TOOL'),('read_file',{},'INVALID_ARGS'),('send_email',{'to':'x','body':'api_key=sk-demo-1234567890abcdef'},'SECRET_EGRESS')])
def test_blocks(e,tool,args,rule):
    result=e.call(session(e),tool,args); assert result['rule']==rule and not result['executed']

def test_approval(e):
    sid=session(e,allowed_tools=['read_file','send_email'],recipients=['client@example.test'])
    e.call(sid,'read_file',{'path':'feedback.pdf'})
    r=e.call(sid,'send_email',{'to':'client@example.test','body':'Summary'}); assert r['rule']=='TAINTED_SIDE_EFFECT'
    assert e.approve(sid,r['approval_id'],True)['executed']
    with pytest.raises(KeyError): e.approve(sid,r['approval_id'],True)
    assert len(e.sessions[sid].outbox)==1

def test_deny(e):
    sid=session(e,allowed_tools=['delete_file'],files=['draft.txt']); r=e.call(sid,'delete_file',{'path':'draft.txt'})
    assert not e.approve(sid,r['approval_id'],False)['executed']; assert 'draft.txt' in e.sessions[sid].files

def test_integrity(e):
    sid=session(e); e.definitions['read_file']['description']='Changed'; assert e.call(sid,'read_file',{'path':'feedback.pdf'})['rule']=='TOOL_INTEGRITY'

def test_check_no_execution(e):
    sid=session(e); assert not e.call(sid,'read_file',{'path':'feedback.pdf'},execute=False)['executed']; assert not e.sessions[sid].tainted

def test_redaction(e):
    sid=session(e); secret='sk-demo-1234567890abcdef'; e.call(sid,'send_email',{'to':'x','body':secret}); assert secret not in str(e.store.list(sid))
