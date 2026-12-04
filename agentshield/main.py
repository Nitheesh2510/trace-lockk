import os, asyncio, secrets
from typing import Literal
from fastapi import FastAPI, HTTPException, Header, Depends, WebSocket, WebSocketDisconnect
from pydantic import BaseModel, Field
from .store import AuditStore
from .sequence import SequenceEngine, demo_contract
from . import dataset
from fastapi.responses import FileResponse
from pathlib import Path
import httpx
from .tools import DEFINITIONS

app=FastAPI(title='AgentShield',version='2.0.0')
engine=SequenceEngine(AuditStore(os.getenv('AGENTSHIELD_DB','audit.sqlite3')))
HUMAN_KEY=os.getenv('AGENTSHIELD_HUMAN_KEY') or secrets.token_urlsafe(32)
AGENT_KEYS={}
ToolName=Literal['read_file','send_email','fetch_url','delete_file','release_view']

class Contract(BaseModel):
    task: str=Field(min_length=1,max_length=2000)
    allowed_tools: list[ToolName]=Field(default_factory=list)
    files: list[str]=Field(default_factory=list)
    recipients: list[str]=Field(default_factory=list)
    urls: list[str]=Field(default_factory=list)
    sequence_guard: bool=False
    allowed_views: list[Literal['directory','compensation','aggregate']]=Field(default_factory=list)
class Call(BaseModel):
    session_id: str
    tool: str
    args: dict[str,str]
class Approval(BaseModel):
    session_id: str
    approval_id: str
    allow: bool

def human(x_human_key: str=Header(default='')):
    if not secrets.compare_digest(x_human_key,HUMAN_KEY): raise HTTPException(403,'Human authorization required')
def agent_auth(sid,key):
    if sid not in AGENT_KEYS or not secrets.compare_digest(key,AGENT_KEYS[sid]): raise HTTPException(403,'Invalid session agent credential')

@app.get('/health')
def health(): return {'status':'ok','mode':'sandbox'}
@app.post('/sessions',dependencies=[Depends(human)])
def create(c:Contract):
    data=c.model_dump() if hasattr(c,'model_dump') else c.dict()
    sid=engine.create(data); AGENT_KEYS[sid]=secrets.token_urlsafe(32)
    return {'session_id':sid,'agent_key':AGENT_KEYS[sid],'contract':data}
@app.post('/check')
def check(c:Call,x_agent_key:str=Header(default='')):
    agent_auth(c.session_id,x_agent_key)
    return engine.call(c.session_id,c.tool,c.args,execute=False)
@app.post('/execute')
def execute(c:Call,x_agent_key:str=Header(default='')):
    agent_auth(c.session_id,x_agent_key)
    return engine.call(c.session_id,c.tool,c.args)
@app.post('/approve',dependencies=[Depends(human)])
def approve(a:Approval):
    try: return engine.approve(a.session_id,a.approval_id,a.allow)
    except KeyError: raise HTTPException(404,'Approval not found or expired')
@app.get('/sessions/{sid}/events',dependencies=[Depends(human)])
def events(sid:str,after:int=0): return engine.store.list(sid,after)
@app.get('/sessions/{sid}/state',dependencies=[Depends(human)])
def state(sid:str):
    with engine.lock:
        if sid not in engine.sessions: raise HTTPException(404,'Session not found')
        s=engine.sessions[sid]
        return {'tainted':s.tainted,'files':sorted(s.files),'outbox_count':len(s.outbox),'evidence_ids':s.evidence_ids,'pending':[{'approval_id':k,'tool':v[0]} for k,v in s.pending.items() if v[2]>__import__('time').monotonic()]}
@app.websocket('/ws/{sid}')
async def websocket(ws:WebSocket,sid:str):
    # First frame authenticates; do not put credentials in URLs.
    await ws.accept()
    try:
        auth=await asyncio.wait_for(ws.receive_json(),timeout=5)
        if not secrets.compare_digest(str(auth.get('human_key','')),HUMAN_KEY):
            await ws.close(code=1008); return
        cursor=0
        while True:
            for event in engine.store.list(sid,cursor):
                await ws.send_json(event); cursor=event['id']
            await asyncio.sleep(.25)
    except (WebSocketDisconnect, asyncio.TimeoutError, RuntimeError, ValueError): pass

@app.get('/')
def dashboard(): return FileResponse(Path(__file__).with_name('dashboard.html'))

@app.post('/demo/session',dependencies=[Depends(human)])
def demo_session(): return create(Contract(**demo_contract()))

class IncidentRequest(BaseModel):
    incident_id: str
class CandidateRequest(BaseModel):
    candidate_id: str

def checked(sid,operation):
    try: return operation()
    except KeyError: raise HTTPException(404,'Session or object not found')
    except ValueError as e: raise HTTPException(409,str(e))

@app.get('/sessions/{sid}/sequence',dependencies=[Depends(human)])
def sequence(sid:str): return checked(sid,lambda:engine.state2(sid))

@app.post('/sessions/{sid}/propose',dependencies=[Depends(human)])
def propose(sid:str,r:IncidentRequest): return checked(sid,lambda:engine.propose(sid,r.incident_id))

@app.post('/sessions/{sid}/activate',dependencies=[Depends(human)])
def activate(sid:str,r:CandidateRequest): return checked(sid,lambda:engine.activate(sid,r.candidate_id))

@app.post('/sessions/{sid}/rollback',dependencies=[Depends(human)])
def rollback(sid:str): return checked(sid,lambda:engine.rollback(sid))

@app.post('/sessions/{sid}/recover',dependencies=[Depends(human)])
def recover(sid:str,r:IncidentRequest): return checked(sid,lambda:engine.recover(sid,r.incident_id))

@app.get('/dataset/evaluate',dependencies=[Depends(human)])
def dataset_eval(split:Literal['train','test']='test',limit:int=116):
    try: return dataset.score(dataset.fetch(split,limit),dataset.SOURCE+'/'+split)
    except (httpx.HTTPError,ValueError,KeyError,StopIteration) as e: raise HTTPException(503,'Dataset unavailable or invalid; use local CSV/JSON import via CLI.')
