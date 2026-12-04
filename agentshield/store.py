import sqlite3, json, threading
from datetime import datetime, timezone

class AuditStore:
    def __init__(self,path):
        self.db=sqlite3.connect(path,check_same_thread=False)
        self.lock=threading.RLock()
        with self.db:
            self.db.execute('CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id TEXT NOT NULL, ts TEXT NOT NULL, payload TEXT NOT NULL)')
    def append(self,sid,event):
        ts=datetime.now(timezone.utc).isoformat()
        with self.lock, self.db:
            cur=self.db.execute('INSERT INTO events(session_id,ts,payload) VALUES(?,?,?)',(sid,ts,json.dumps(event)))
            return {'id':cur.lastrowid,'session_id':sid,'timestamp':ts,**event}
    def list(self,sid,after=0):
        with self.lock:
            rows=self.db.execute('SELECT id,ts,payload FROM events WHERE session_id=? AND id>? ORDER BY id',(sid,after)).fetchall()
        return [{'id':i,'session_id':sid,'timestamp':ts,**json.loads(p)} for i,ts,p in rows]
