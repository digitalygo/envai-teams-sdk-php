"""Bounded PHP refinement of the frozen v3 waiter's observation checkpoints."""

import hashlib
import json
from collections import deque
from pathlib import Path

import waiter_model_check_v3 as base

ROOT = Path(__file__).parent
SPEC = ROOT / 'waiter-model.php.v1.json'
MODEL = ROOT / 'waiter-model.v3.json'


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def transitions(model, state, mutant):
    for action, target in base.transitions(model, state, mutant):
        if action in ('expire', 'caller_cancel'):
            order = 'timeout-first' if action == 'expire' else 'cancel-first'
            target.update(order=order, stage=state['phase'])
        if action.startswith('late:') and mutant == 'replace_with_late_response':
            target.update(outcome='terminal', returned_status='completed', phase='returned')
        yield action, target

    if state['phase'] not in ('failed', 'returned'):
        reason = 'timeout' if mutant == 'timeout_on_tie' else 'cancelled'
        target = base.stop(state, reason, None)
        yield 'both', dict(target, elapsed=base.DEADLINE, order='tie', stage=state['phase'], both=True)
    elif state['order'] and not state['both']:
        # Unwinding may expose the other signal before or after a late delivery.
        action = 'expire' if state['order'] == 'cancel-first' else 'caller_cancel'
        reason = {'always_timeout': 'timeout', 'always_cancel': 'cancelled'}.get(mutant, state['stopped'])
        yield action, dict(state, elapsed=base.DEADLINE, both=True, stopped=reason, error_kind=reason)


def explore(model, spec, mutant=None):
    queue = deque()
    seen = set()
    failures = {}
    witnesses = {}
    edges = depth = 0

    def enqueue(state, path):
        key = tuple(sorted(state.items()))
        if key in seen:
            return
        if len(seen) >= model['bounds']['max_states'] or len(path) > model['bounds']['max_depth']:
            raise RuntimeError('incomplete PHP exploration')
        seen.add(key)
        queue.append((state, path))

    for start in base.initial_states():
        enqueue(dict(start, order=None, stage=None, both=False), [])
    while queue:
        state, path = queue.popleft()
        depth = max(depth, len(path))
        for action, target in transitions(model, state, mutant):
            edges += 1
            trace = path + [action]
            order = target['order']
            if target['deadline'] != base.DEADLINE or target['elapsed'] < state['elapsed']:
                failures.setdefault('original_deadline', trace)
            if order:
                expected = spec['expected_stop'][order]
                if target['stopped'] != expected or target['error_kind'] != expected:
                    failures.setdefault(order, trace)
                if (target['phase'] != 'failed' or target['outcome'] != 'unknown'
                        or target['returned_status'] != 'none' or target['polls'] != state['polls']
                        or target['remote_cancel_sent'] or target['resubmitted']):
                    failures.setdefault('local_only', trace)
                if target['both'] and action in ('late:capability', 'late:completed_ok'):
                    samples = [a for a in trace if a in ('expire', 'caller_cancel', 'both')]
                    if samples == spec['samples'][order]:
                        key = f"{target['mode']} {target['stage']} {order}"
                        witnesses.setdefault(key, trace)
            enqueue(target, trace)
    return dict(states=len(seen), edges=edges, depth=depth, failures=failures, witnesses=witnesses)


def main():
    spec = json.loads(SPEC.read_bytes())
    if (digest(MODEL) != spec['base_model_sha256']
            or digest(Path(base.__file__)) != spec['base_checker_sha256']):
        raise ValueError('shared v3 input drift')
    model = json.loads(MODEL.read_bytes())
    canonical = explore(model, spec)
    required = {f'{mode} {stage} {order}' for mode in base.MODES for stage in ('capability', 'poll')
                for order in ('timeout-first', 'cancel-first', 'tie')}
    controls = {}
    ok = not canonical['failures'] and required == canonical['witnesses'].keys()
    for name, expected in spec['mutants'].items():
        result = explore(model, spec, name)
        result.pop('witnesses')
        controls[name] = result
        ok = ok and bool(expected) and sorted(result['failures']) == sorted(expected)
    ok = ok and {p for run in controls.values() for p in run['failures']} == {
        'original_deadline', 'local_only', 'timeout-first', 'cancel-first', 'tie'}
    print(json.dumps(dict(version=spec['version'], checker_sha256=digest(Path(__file__)),
                          model_sha256=digest(SPEC), canonical=canonical, mutants=controls, ok=ok),
                     indent=2, sort_keys=True))
    return 0 if ok else 1


if __name__ == '__main__':
    raise SystemExit(main())
