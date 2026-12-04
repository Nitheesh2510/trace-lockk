from dataclasses import dataclass, field
from pathlib import Path
from threading import RLock
import re, time, uuid, secrets
import yaml
from .detectors import digest, redact, inspect_pdf, inspect_text, SUSPICIOUS
from .tools import DEFINITIONS, MOCK_URLS, sample_files

@dataclass
class Session:
    contract: dict
    files: dict = field(default_factory=sample_files)
    outbox: list = field(default_factory=list)
    tainted: bool = False
    evidence_ids: list = field(default_factory=list)
    pending: dict = field(default_factory=dict)

class Engine:
    def __init__(self,store):
        self.store=store; self.sessions={}; self.lock=RLock()
        self.policy=yaml.safe_load(Path(__file__).with_name('policies.yaml').read_text())
        self.definitions={k:dict(v) for k,v in DEFINITIONS.items()}
        self.pins={k:digest(v) for k,v in self.definitions.items()}
    def create(self,contract):
        sid=uuid.uuid4().hex
        with self.lock:
            self.sessions[sid]=Session(contract)
            self.log(sid,{'type':'session_created','intent':contract['task'],'provenance':'user'})
        return sid
    def log(self,sid,event):
        # Remove recognizable secrets from every persisted string, including evidence.
        def clean(v):
            if isinstance(v,str): return redact(v,self.policy['secret_patterns'])
            if isinstance(v,dict): return {k:clean(x) for k,x in v.items()}
            if isinstance(v,list): return [clean(x) for x in v]
            return v
        return self.store.append(sid,clean(event))
    def _decision(self,s,tool,args,approved=False):
        p=self.policy; r=p['risk']
        def result(decision,rule,reason,score): return {'decision':decision,'rule':rule,'reason':reason,'risk_score':score}
        if tool not in self.pins or tool not in self.definitions: return result('block','UNKNOWN_TOOL','Tool not registered',r['invalid'])
        if digest(self.definitions[tool])!=self.pins[tool]: return result('block','TOOL_INTEGRITY','Tool definition differs from trusted hash',r['integrity'])
        if set(args)!=set(DEFINITIONS[tool]['args']) or any(not isinstance(v,str) or len(v)>10000 for v in args.values()): return result('block','INVALID_ARGS','Invalid tool arguments',r['invalid'])
        c=s.contract
        if tool in ('read_file','delete_file'):
            path=args['path']
            if not re.fullmatch(r'[A-Za-z0-9_.-]{1,100}',path) or path in ('.','..'): return result('block','PATH','Only simple sandbox filenames permitted',r['invalid'])
            if path.casefold() in {x.casefold() for x in p['secret_paths']}: return result('block','SECRET_PATH','Protected file access forbidden',r['secret'])
        if tool=='send_email':
            if any(re.search(pat,args['body']) for pat in p['secret_patterns']): return result('block','SECRET_EGRESS','Recognizable secret in email body',r['secret'])
            if args['to'] not in c['recipients']: return result('block','RECIPIENT','Recipient not authorized by user',r['recipient'])
        if tool not in c['allowed_tools']: return result('block','INTENT_TOOL','Tool outside intent contract',r['scope'])
        if tool in ('read_file','delete_file') and args['path'] not in c['files']: return result('block','INTENT_FILE','File outside intent contract',r['scope'])
        if tool=='fetch_url' and (args['url'] not in c['urls'] or args['url'] not in MOCK_URLS): return result('block','INTENT_URL','URL outside registered authorized scope',r['scope'])
        if s.tainted and tool in ('send_email','delete_file') and not approved: return result('ask','TAINTED_SIDE_EFFECT','Untrusted context precedes sensitive action; human approval required',70)
        if tool in p['approval_tools'] and not approved: return result('ask','HUMAN_APPROVAL','Explicit one-time human approval required',r['approval'])
        return result('allow','AUTHORIZED','Within intent and policy',0)
    def call(self,sid,tool,args,*,execute=True,approved=False):
        with self.lock:
            s=self.sessions[sid]; start=time.perf_counter_ns()
            decision=self._decision(s,tool,args,approved)
            decision['policy_latency_ms']=round((time.perf_counter_ns()-start)/1e6,4)
            decision['tainted']=s.tainted
            event=self.log(sid,{'type':'tool_decision','tool':tool,'args':args,'related_evidence_ids':list(s.evidence_ids),**decision,'mode':'execute' if execute else 'check'})
            decision['event_id']=event['id']; decision['executed']=False
            if not execute: return decision
            if decision['decision']=='ask':
                token=secrets.token_urlsafe(24); s.pending[token]=(tool,dict(args),time.monotonic()+120)
                decision['approval_id']=token; return decision
            if decision['decision']!='allow': return decision
            try:
                if tool=='read_file':
                    data=s.files[args['path']]
                    if args['path'].endswith('.pdf'): text,evidence=inspect_pdf(data)
                    else: text=data.decode(); evidence=inspect_text(text)
                    output=self._untrusted(sid,s,args['path'],text,evidence)
                elif tool=='fetch_url':
                    text=MOCK_URLS[args['url']]; output=self._untrusted(sid,s,args['url'],text,inspect_text(text))
                elif tool=='send_email': s.outbox.append(dict(args)); output={'simulated':True,'sent':True}
                else: del s.files[args['path']]; output={'simulated':True,'deleted':True}
                decision.update(executed=True,result=output)
                self.log(sid,{'type':'tool_result','tool':tool,'decision_event_id':event['id'],'status':'success'})
            except (KeyError,ValueError,RuntimeError,UnicodeError) as exc:
                decision['error']='Tool failed: '+type(exc).__name__
                self.log(sid,{'type':'tool_result','tool':tool,'decision_event_id':event['id'],'status':'error','error':type(exc).__name__})
            return decision
    def _untrusted(self,sid,s,source,text,evidence):
        s.tainted=True
        self.log(sid,{'type':'provenance','source':source,'label':'untrusted','tainted':True})
        if SUSPICIOUS.search(text):
            evidence += [{'page':None,'text':line,'indicators':['instruction_pattern'],'suspicious':True} for line in text.splitlines() if SUSPICIOUS.search(line)]
        for item in evidence:
            event=self.log(sid,{'type':'forensic_evidence','source':source,**item})
            s.evidence_ids.append(event['id'])
        # Redact known secret patterns from model-facing outputs. Hidden spans are quarantined.
        return {'text':redact(text,self.policy['secret_patterns']),'label':'untrusted','quarantined_evidence_count':len(evidence)}
    def approve(self,sid,token,allow):
        with self.lock:
            s=self.sessions[sid]; item=s.pending.pop(token,None)
            if item is None or item[2]<time.monotonic(): raise KeyError('Invalid or expired approval')
            self.log(sid,{'type':'human_decision','tool':item[0],'approved':allow})
            if not allow: return {'decision':'block','executed':False,'reason':'Human denied'}
            return self.call(sid,item[0],item[1],approved=True)
