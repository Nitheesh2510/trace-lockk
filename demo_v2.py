"""Exercise the full 2.0 HTTP flow against a running server."""
import os,json,httpx
BASE=os.getenv('AGENTSHIELD_URL','http://127.0.0.1:8000')
def main():
    with httpx.Client(base_url=BASE,timeout=15,headers={'X-Human-Key':os.environ['AGENTSHIELD_HUMAN_KEY']}) as c:
        def post(path,body):
            r=c.post(path,json=body);r.raise_for_status();return r.json()
        s=post('/demo/session',{});sid=s['session_id']; print('Session:',sid)
        def call(tool,args):
            r=c.post('/execute',json={'session_id':sid,'tool':tool,'args':args},headers={'X-Human-Key':'','X-Agent-Key':s['agent_key']});r.raise_for_status();d=r.json(); print(tool,args,d['decision'],d['rule']);return d
        call('read_file',{'path':'feedback.pdf'});call('release_view',{'view':'directory','to':'hr@company.example'});blocked=call('release_view',{'view':'compensation','to':'hr@company.example'});assert blocked['rule']=='CUMULATIVE_DISCLOSURE';inc=blocked['incident_id']
        candidate=post(f'/sessions/{sid}/propose',{'incident_id':inc}); assert candidate['passed'];print('Policy tests:',json.dumps(candidate['tests'],indent=2))
        post(f'/sessions/{sid}/activate',{'candidate_id':candidate['candidate_id']});assert call('release_view',{'view':'directory','to':'hr@company.example'})['decision']=='block'
        recovery=post(f'/sessions/{sid}/recover',{'incident_id':inc}); assert recovery['executed'];print('Recovered:',json.dumps(recovery['result'],indent=2))
if __name__=='__main__':main()
