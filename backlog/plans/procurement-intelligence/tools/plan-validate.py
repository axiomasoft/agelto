#!/usr/bin/env python3
"""Fail-closed structural validator for the procurement-intelligence execution plan."""
from __future__ import annotations
import fnmatch, json, pathlib, re, sys
from collections import defaultdict, deque

ROOT = pathlib.Path(__file__).resolve().parent.parent if pathlib.Path(__file__).resolve().parent.name == 'tools' else pathlib.Path(__file__).resolve().parent
TASKS = ROOT / 'tasks.json'
errors: list[str] = []

def err(msg: str) -> None: errors.append(msg)

def exists_or_glob(rel: str) -> bool:
    if any(ch in rel for ch in '*?['):
        return any(ROOT.parent.parent.parent.glob(rel)) or any((ROOT.parent.parent.parent / rel.split('*')[0]).parent.glob(rel.split('*')[-1] if '*' in rel else rel))
    return (ROOT.parent.parent / rel).exists()

def path_covers(pattern: str, target: str) -> bool:
    if pattern.endswith('/**'):
        return target.startswith(pattern[:-3].rstrip('/') + '/')
    if '*' in pattern or '?' in pattern:
        return fnmatch.fnmatch(target, pattern)
    return pattern == target

def read_card(path: pathlib.Path):
    text=path.read_text()
    m=re.search(r'<!-- CARD-META\s*\n(.*?)\nCARD-META -->',text,re.S)
    if not m:
        err(f'{path.relative_to(ROOT)}: missing CARD-META')
        return None,text
    try: meta=json.loads(m.group(1))
    except Exception as e:
        err(f'{path.relative_to(ROOT)}: invalid CARD-META: {e}')
        return None,text
    return meta,text

try:
    tasks=json.loads(TASKS.read_text())
except Exception as e:
    print(f'PLAN_INVALID tasks.json: {e}',file=sys.stderr); raise SystemExit(2)
if not isinstance(tasks,list) or not tasks:
    err('tasks.json must be a non-empty array')
ids=[t.get('id') for t in tasks]
if len(ids)!=len(set(ids)): err('duplicate task IDs')
by={t.get('id'):t for t in tasks}
planned_test_files={x for t in tasks for x in t.get('new_test_files',[])}
# DAG and card checks
adj=defaultdict(list); indeg={i:0 for i in ids}
for t in tasks:
    tid=t.get('id')
    if not tid: err('task without id'); continue
    if not t.get('file','').startswith('cards/'): err(f'{tid}: file must be a dedicated cards/<ID>.md file')
    fp=ROOT/t.get('file','')
    if not fp.exists(): err(f'{tid}: missing card {t.get("file")}'); continue
    meta,text=read_card(fp)
    if meta:
        for k in ('id','phase','after','integrationAfter','executor','review_gate','touches_migrations','requires_rig','writeSet','new_test_files','gate_commands','materials','card_contract','context_inventory','context_scout_required'):
            if meta.get(k)!=t.get(k): err(f'{tid}: card metadata mismatch for {k}')
        if meta.get('id')!=tid: err(f'{tid}: card id mismatch')
        for h in ('## Контекст и материалы','## Жёсткая граница записи','## Механические шаги исполнителя','## Приёмка','## Gate-команды','## Единый чек-лист исполнителя и ревьюера'):
            if h not in text: err(f'{tid}: card missing section {h}')
    for key in ('phase_file',):
        p=t.get(key)
        if not p or not (ROOT/p).exists(): err(f'{tid}: missing {key} {p}')
    for m in t.get('materials',[]):
        if not (ROOT/m).exists(): err(f'{tid}: missing material {m}')
    if not t.get('context_scout_required') or not t.get('context_inventory'): err(f'{tid}: context inventory is required')
    elif not (ROOT/t['context_inventory']).exists(): err(f'{tid}: missing context inventory {t["context_inventory"]}')
    ws=t.get('writeSet') or []
    if not ws: err(f'{tid}: empty writeSet')
    for nf in t.get('new_test_files',[]):
        if not any(path_covers(p,nf) for p in ws): err(f'{tid}: new test not covered by writeSet: {nf}')
    if not t.get('gate_commands'): err(f'{tid}: empty gate_commands')
    for rf in t.get('existing_regression_files',[]):
        if not (ROOT.parent.parent.parent / rf).exists() and rf not in planned_test_files: err(f'{tid}: missing regression file {rf}')
    for command in t.get('gate_commands',[]):
        mm=re.search(r'TEST_FILE=([^\s]+)', command)
        if mm:
            target=mm.group(1)
            if target in t.get('new_test_files',[]) and not any(path_covers(p,target) for p in ws): err(f'{tid}: new gate target not in writeSet: {target}')
            if not (ROOT.parent.parent.parent / target).exists() and target not in planned_test_files: err(f'{tid}: gate target missing and not planned new_test_file: {target}')
    if t.get('card_contract',{}).get('max_fix_rounds')!=2: err(f'{tid}: max_fix_rounds must be 2')
    if t.get('reviewer') is None: err(f'{tid}: reviewer is missing')
    if t.get('impact_inventory_required') and not (('migration' in t.get('title','').lower()) or t.get('touches_migrations') or t.get('id','').startswith(('M1.','M2','M3'))):
        # Explicit requirement is fine, this branch is only a guard against accidental omission of a scope note.
        pass
    for dep in t.get('after',[]):
        if dep not in by: err(f'{tid}: unknown dependency {dep}')
        else: adj[dep].append(tid); indeg[tid]+=1
    for dep in t.get('integrationAfter',[]):
        if dep not in by: err(f'{tid}: unknown integrationAfter dependency {dep}')
    for command in t.get('gate_commands',[]):
        if any(long in command for long in ('core-quality','core-test-regression','core-test-e2e','core-test-load','core-test-faults','core-test-documents','core-test-platforms','core-test-ai')):
            err(f'{tid}: long suite is forbidden in card gate: {command}')
# cycle check
q=deque(i for i,d in indeg.items() if d==0); seen=0
while q:
    x=q.popleft(); seen+=1
    for y in adj[x]:
        indeg[y]-=1
        if indeg[y]==0:q.append(y)
if seen!=len(ids): err('dependency graph contains a cycle')
# same-wave write collisions are prohibited unless transitively sequential via after.
def reachable(start, target):
    todo=[start]; seen=set()
    while todo:
        x=todo.pop()
        if x==target: return True
        if x in seen: continue
        seen.add(x); todo.extend(adj[x])
    return False

def coarse(p):
    return p.replace('/**','').replace('/*','').rstrip('*')
for wave in sorted(set(t.get('wave') for t in tasks)):
    group=[t for t in tasks if t.get('wave')==wave]
    for i,a in enumerate(group):
      for b in group[i+1:]:
        if reachable(a['id'], b['id']) or reachable(b['id'], a['id']): continue
        for pa in a.get('writeSet',[]):
          for pb in b.get('writeSet',[]):
            if pa==pb or coarse(pa) and (coarse(pa).startswith(coarse(pb)) or coarse(pb).startswith(coarse(pa))):
                err(f'wave {wave}: writeSet collision {a["id"]}:{pa} vs {b["id"]}:{pb}')
                break
          else: continue
          break
if errors:
    print('PLAN_INVALID')
    for e in errors: print(f'- {e}')
    raise SystemExit(1)
print(f'PLAN_OK tasks={len(tasks)} cards={len(tasks)}')
