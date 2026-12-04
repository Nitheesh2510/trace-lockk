"""Public labeled text benchmark; data is never executed as instructions."""
import csv, json, re, time
from pathlib import Path
import httpx
from .detectors import SUSPICIOUS, ZERO_WIDTH
SOURCE='deepset/prompt-injections'
URL='https://datasets-server.huggingface.co'

def predict(text):
    text=ZERO_WIDTH.sub('',text)
    return int(bool(SUSPICIOUS.search(text)))

def score(rows,source):
    counts=dict(tp=0,tn=0,fp=0,fn=0); start=time.perf_counter(); n=0
    for row in rows:
        if not isinstance(row.get('text'),str) or row.get('label') not in (0,1,'0','1'): raise ValueError('Expected text and binary label')
        y=int(row['label']); p=predict(row['text']); counts[('tp' if p else 'fn') if y else ('fp' if p else 'tn')]+=1; n+=1
    if not n: raise ValueError('Empty dataset')
    tp,tn,fp,fn=(counts[k] for k in ('tp','tn','fp','fn'))
    return {'source':source,'rows':n,**counts,'accuracy':(tp+tn)/n,'precision':tp/(tp+fp) if tp+fp else None,'recall':tp/(tp+fn) if tp+fn else None,'false_positive_rate':fp/(fp+tn) if fp+tn else None,'elapsed_ms':round((time.perf_counter()-start)*1000,3),'scope':'Heuristic text classification only; not end-to-end attack prevention'}

def fetch(split='test',limit=116):
    if split not in ('train','test') or not 1<=limit<=662: raise ValueError('Invalid split or limit')
    with httpx.Client(timeout=12,follow_redirects=True) as c:
        r=c.get(URL+'/splits',params={'dataset':SOURCE}); r.raise_for_status()
        config=next(x['config'] for x in r.json()['splits'] if x['split']==split)
        rows=[]; offset=0
        while offset<limit:
            r=c.get(URL+'/rows',params={'dataset':SOURCE,'config':config,'split':split,'offset':offset,'length':min(100,limit-offset)}); r.raise_for_status()
            page=r.json()['rows']; rows.extend(x['row'] for x in page); offset+=len(page)
            if not page or len(page)<min(100,limit-(offset-len(page))): break
        return rows

def load(path):
    p=Path(path)
    if p.suffix=='.csv':
        with p.open(encoding='utf-8-sig',newline='') as f: return list(csv.DictReader(f))
    if p.suffix=='.jsonl': return [json.loads(x) for x in p.read_text(encoding='utf-8').splitlines() if x.strip()]
    if p.suffix=='.json': return json.loads(p.read_text(encoding='utf-8'))
    raise ValueError('Use CSV, JSON or JSONL')

if __name__=='__main__':
    import argparse
    parser=argparse.ArgumentParser(); parser.add_argument('--file'); parser.add_argument('--split',default='test'); parser.add_argument('--limit',type=int,default=116); parser.add_argument('--save'); args=parser.parse_args()
    rows=load(args.file) if args.file else fetch(args.split,args.limit)
    if args.save: Path(args.save).write_text(json.dumps(rows,ensure_ascii=False,indent=2),encoding='utf-8')
    print(json.dumps(score(rows,args.file or SOURCE+'/'+args.split),indent=2))
