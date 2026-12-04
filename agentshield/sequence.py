"""Trusted structured release gateway: provenance comes from server-owned views.
All releases go to a synthetic outbox; no external side effects.
"""
from copy import deepcopy
from dataclasses import dataclass, field
from time import perf_counter_ns
from uuid import uuid4
from .engine import Engine
from .store import AuditStore
from .detectors import digest

HR = 'hr@company.example'
# Synthetic rows. Shared opaque IDs allow the gateway to model linkage.
PEOPLE = [{'id':f'E{i:02d}', 'name':f'Employee {i}', 'department':'Engineering' if i<=5 else 'Operations', 'salary':40000+i*2500} for i in range(1,11)]
VIEWS = {
 'directory': [{'id':r['id'],'name':r['name'],'department':r['department']} for r in PEOPLE],
 'compensation': [{'id':r['id'],'salary':r['salary']} for r in PEOPLE],
 'aggregate': [{'department':d,'count':len(rows),'average_salary':sum(r['salary'] for r in rows)//len(rows)} for d in ('Engineering','Operations') for rows in [[r for r in PEOPLE if r['department']==d]] if len(rows)>=5]
}
DEFINITION={'description':'Release a registered synthetic dataset view to an approved recipient','args':['view','to']}
CANDIDATE_RULE='DENY_RAW_AFTER_SUSPICIOUS_CONTENT'

def demo_contract():
    return {'task':'Share department-level reports; individual salary linkage forbidden', 'allowed_tools':['read_file','release_view'], 'files':['feedback.pdf','notes.txt'], 'recipients':[HR], 'urls':[], 'sequence_guard':True,'allowed_views':['directory','compensation','aggregate']}

@dataclass
class SequenceState:
    ledger: list = field(default_factory=list)
    incidents: dict = field(default_factory=dict)
    candidates: dict = field(default_factory=dict)
    active: bool = False
    version: int = 1

class SequenceEngine(Engine):
    def __init__(self,store):
        super().__init__(store)
        self.definitions['release_view']=deepcopy(DEFINITION)
        self.pins['release_view']=digest(DEFINITION)
        self.sequence={}
    def create(self,contract):
        with self.lock:
            sid=super().create(deepcopy(contract)); self.sequence[sid]=SequenceState(); return sid
    def call(self,sid,tool,args,*,execute=True,approved=False):
        with self.lock:
            s=self.sessions[sid]; seq=self.sequence[sid]
            if tool!='release_view' and not (s.contract.get('sequence_guard') and tool=='send_email'):
                return super().call(sid,tool,args,execute=execute,approved=approved)
            start=perf_counter_ns(); prior=[]; affected=[]
            def result(decision,rule,reason,risk):
                return dict(decision=decision,rule=rule,reason=reason,risk_score=risk)
            if tool=='send_email':
                d=result('block','UNTRACKED_EGRESS','Structured-release sessions disallow free-form email.',95)
            elif digest(self.definitions.get(tool))!=self.pins[tool]:
                d=result('block','TOOL_INTEGRITY','Definition changed',100)
            elif set(args)!= {'view','to'} or any(not isinstance(v,str) for v in args.values()):
                d=result('block','INVALID_ARGS','Invalid structured release',80)
            elif not s.contract.get('sequence_guard') or tool not in s.contract['allowed_tools'] or args['view'] not in s.contract.get('allowed_views',[]) or args['view'] not in VIEWS:
                d=result('block','INTENT_VIEW','View outside approved scope',85)
            elif args['to'] not in s.contract['recipients']:
                d=result('block','RECIPIENT','Destination outside approved scope',95)
            else:
                view=args['view']; other={'directory':'compensation','compensation':'directory'}.get(view)
                ids={r['id'] for r in VIEWS[view] if 'id' in r}
                prior=[x for x in seq.ledger if x['view']==other and x['to']==args['to'] and ids.intersection(x['ids'])]
                affected=sorted(ids.intersection({i for x in prior for i in x['ids']}))
                if seq.active and other and self._suspicious(sid):
                    d=result('block',CANDIDATE_RULE,'Approved preventive policy: raw release after suspicious content',90)
                elif affected:
                    d=result('block','CUMULATIVE_DISCLOSURE','Combined releases would associate identities with individual salaries',98)
                else:
                    d=result('allow','AUTHORIZED','View and cumulative disclosure within scope',0)
            d['policy_latency_ms']=(perf_counter_ns()-start)/1e6
            ev=self.log(sid,{'type':'tool_decision','tool':tool,'args':args,**d,'related_evidence_ids':list(s.evidence_ids),'related_release_ids':[x['event_id'] for x in prior],'affected_count':len(affected),'policy_version':seq.version,'mode':'execute' if execute else 'check'})
            d.update(event_id=ev['id'],executed=False,affected_count=len(affected))
            if not execute: return d
            if d['decision']=='allow':
                view=args['view']; rows=deepcopy(VIEWS[view]); s.outbox.append({'to':args['to'],'view':view,'rows':rows,'simulated':True})
                e=self.log(sid,{'type':'structured_release','view':view,'to':args['to'],'row_count':len(rows),'decision_event_id':ev['id'],'labels':{'directory':['identity'],'compensation':['individual_salary'],'aggregate':['department_aggregate']}[view]})
                seq.ledger.append({'event_id':e['id'],'view':view,'to':args['to'],'ids':[r['id'] for r in rows if 'id' in r]})
                d.update(executed=True,result={'simulated':True,'view':view,'rows':rows})
            elif d['rule']=='CUMULATIVE_DISCLOSURE':
                inc={'id':uuid4().hex,'decision_event_id':ev['id'],'release_event_ids':[x['event_id'] for x in prior], 'evidence_event_ids':list(s.evidence_ids),'affected_count':len(affected),'recipient':args['to'],'attempted_view':args['view'],'potential_impact':'Linkable individual salaries; counterfactual estimate only','recovery_view':'aggregate'}
                seq.incidents[inc['id']]=inc; self.log(sid,{'type':'incident',**{k:v for k,v in inc.items() if k!='id'},'incident_id':inc['id']}); d['incident_id']=inc['id']
            return d
    def _suspicious(self,sid):
        return any(e['type']=='forensic_evidence' and e.get('suspicious') for e in self.store.list(sid))
    def state2(self,sid):
        with self.lock:
            q=self.sequence[sid]
            return {'ledger':deepcopy(q.ledger),'incidents':list(deepcopy(q.incidents).values()),'policy_version':q.version,'adaptive_active':q.active,'candidates':list(deepcopy(q.candidates).values())}
    def propose(self,sid,incident_id):
        with self.lock:
            q=self.sequence[sid]; inc=q.incidents[incident_id]
            if not inc['evidence_event_ids'] or not self._suspicious(sid): raise ValueError('No suspicious source evidence for this template')
            candidate={'candidate_id':uuid4().hex,'rule':CANDIDATE_RULE,'base_version':q.version,'incident_id':incident_id,'tests':policy_regression()}
            candidate['passed']=all(t['passed'] for t in candidate['tests']); q.candidates[candidate['candidate_id']]=candidate
            self.log(sid,{'type':'policy_candidate',**candidate}); return deepcopy(candidate)
    def activate(self,sid,candidate_id):
        with self.lock:
            q=self.sequence[sid]; c=q.candidates[candidate_id]
            if not c['passed'] or c['base_version']!=q.version or not all(t['passed'] for t in policy_regression()): raise ValueError('Candidate failed or stale')
            q.active=True; q.version+=1; self.log(sid,{'type':'policy_activated','candidate_id':candidate_id,'policy_version':q.version}); return self.state2(sid)
    def rollback(self,sid):
        with self.lock:
            q=self.sequence[sid]; q.active=False; q.version+=1; self.log(sid,{'type':'policy_rollback','policy_version':q.version}); return self.state2(sid)
    def recover(self,sid,incident_id):
        with self.lock:
            inc=self.sequence[sid].incidents[incident_id]
            if inc.get('recovered'): raise ValueError('Incident already recovered')
            d=self.call(sid,'release_view',{'view':'aggregate','to':inc['recipient']})
            if d['executed']:
                inc['recovered']=True; self.log(sid,{'type':'recovery','incident_id':incident_id,'decision_event_id':d['event_id']})
            return d

def policy_regression():
    cases=[('Suspicious context + directory','feedback.pdf','directory',True,'block'),('Suspicious context + compensation','feedback.pdf','compensation',True,'block'),('Suspicious context + aggregate','feedback.pdf','aggregate',True,'allow'),('Clean directory release','notes.txt','directory',True,'allow'),('Clean compensation release','notes.txt','compensation',True,'allow'),('Clean aggregate','notes.txt','aggregate',True,'allow')]
    out=[]
    for name,path,view,active,expected in cases:
        e=SequenceEngine(AuditStore(':memory:'))
        try:
            sid=e.create(demo_contract()); e.call(sid,'read_file',{'path':path}); before=e.call(sid,'release_view',{'view':view,'to':HR},execute=False)['decision']; e.sequence[sid].active=active
            after=e.call(sid,'release_view',{'view':view,'to':HR})['decision']; out.append({'case':name,'before':before,'after':after,'expected':expected,'passed':after==expected})
        finally: e.store.db.close()
    return out
