#!/usr/bin/env python3
"""Preserve original 150-operation pin, replace only the PII-related blocks verbatim."""
import hashlib
import json
import re
import sys
from pathlib import Path
if len(sys.argv) != 4:
    raise SystemExit("usage: project-protected-context-contract.py base.yaml canonical.yaml canonical-commit")
base_path, source_path = map(Path, sys.argv[1:3])
commit = sys.argv[3]
if not re.fullmatch(r"[a-f0-9]{40}", commit):
    raise SystemExit("Canonical source commit must be a full Git commit SHA")
base, src = base_path.read_text(), source_path.read_text()
root = Path(__file__).resolve().parents[1]
def block(text, heading, indent):
    start = re.search(r'^' + ' '*indent + re.escape(heading) + r':\s*$', text, flags=re.M)
    if not start:
        raise ValueError(f"missing block {heading}")
    end = re.search(r'^ {0,'+str(indent)+r'}\S', text[start.end():], flags=re.M)
    tail = start.end() + end.start() if end else len(text)
    return start.start(), tail, text[start.start():tail]
paths = ['/atp/v3/chats/{chat_id}/messages', '/atp/v3/chats/{chat_id}/tool-output', '/atp/v3/capabilities', '/tools', '/tools/{name}']
for path in paths:
    a,b,_=block(base,path,2)
    _,_,new=block(src,path,2)
    base=base[:a]+new+base[b:]
newpath='/atp/v3/chats/{chat_id}/protected-context'
_,_,new=block(src,newpath,2)
a,_,_=block(base,'/atp/v3/chats/{chat_id}/events',2)
base=base[:a]+new+base[a:]
schemas=['ProtectedContextMessage','ProtectedContextInput','ProtectedContextResponse','ToolPIIFieldMode','ToolPIIFieldMap','ToolPIIPolicy','ToolPIISelection','ChatMessageRequest','ChatMessageAccepted','ToolOutputRequest','Capabilities','ProjectTool','ProjectToolCreateRequest','ProjectToolUpdateRequest','ModelDefaults']
for schema in schemas:
    _,_,new=block(src,schema,4)
    try:
        a,b,_=block(base,schema,4)
    except ValueError:
        a,_,_=block(base,'ChatMessageRequest',4)
        b=a
    base=base[:a]+new+base[b:]
if len(re.findall(r'^      operationId:',base,re.M))!=151:
    raise ValueError('incorrect operation count')
for file in ['docs/openapi.yaml','resources/http/openapi.yaml']:
    (root/file).write_text(base)
fixture=root/'tests/fixtures/current-server/operations.json'
operations=json.loads(fixture.read_text())
operations=[item for item in operations if item['id']!='recoverProtectedContext']
assert len(operations)==150
operations.append({'id':'recoverProtectedContext','method':'GET','path':newpath,'authenticated':True})
fixture.write_text(json.dumps(operations,indent=2,ensure_ascii=False)+'\n')
print('derived',hashlib.sha256(base.encode()).hexdigest(),'canonical',hashlib.sha256(src.encode()).hexdigest())

provenance_file = fixture.with_name('provenance.json')
provenance = json.loads(provenance_file.read_text())
projected_bytes, canonical_bytes = base.encode(), src.encode()
def blob_sha(data):
    return hashlib.sha1(b'blob ' + str(len(data)).encode() + b'\0' + data).hexdigest()
provenance['operations'] = 151
provenance['snapshot_status'] = 'pinned backend commit with protected-context HTTP projection'
provenance['sources']['openapi.yaml'].update({
    'bytes': len(projected_bytes),
    'sha256': hashlib.sha256(projected_bytes).hexdigest(),
    'git_blob_sha': blob_sha(projected_bytes),
    'origin': 'Derived 151-operation projection: original 150 operation ids, PII-related canonical operation/schema blocks, plus recoverProtectedContext. Derived Git blob, not backend blob.',
    'canonical_source_commit': commit,
    'canonical_source_sha256': hashlib.sha256(canonical_bytes).hexdigest(),
    'canonical_source_git_blob_sha': blob_sha(canonical_bytes),
})
provenance['generated_fixtures']['operations.json']['sha256'] = hashlib.sha256(fixture.read_bytes()).hexdigest()
provenance_file.write_text(json.dumps(provenance, indent=2, ensure_ascii=False) + '\n')
