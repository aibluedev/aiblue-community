"""Controlled host upgrade transaction. No builds, downloads, AI retries or volume removal.

Durable transaction kernel used by the separately verified Docker backend.
Package approval, compatibility and release authorization remain separate gates.
"""
import fcntl
import json
import os
from pathlib import Path
import tempfile


def write(path, value):
    fd, name = tempfile.mkstemp(dir=path.parent, prefix='.transaction-')
    try:
        with os.fdopen(fd, 'w') as out:
            json.dump(value, out, sort_keys=True)
            out.flush()
            os.fsync(out.fileno())
        os.replace(name, path)
        directory = os.open(path.parent, os.O_RDONLY)
        try: os.fsync(directory)
        finally: os.close(directory)
    finally:
        if os.path.exists(name): os.unlink(name)


def transition(private, identity, backend, *, fresh_only=False):
    """Durable steps; backend owns fixed operations, never commands from a manifest.

    Failed migration is deliberately NOT retried automatically. Resume requires
    explicit operator reconciliation before backend.resume_migration returns.
    """
    private = Path(private)
    if private.is_symlink() or not private.is_dir(): raise ValueError('Private installation directory required')
    with (private / 'upgrade.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        path = private / 'upgrade.json'
        journal = json.loads(path.read_text()) if path.exists() else {'identity': identity, 'steps': [], 'inflight': None}
        if journal.get('recovery') and not journal.get('recovered'):
            raise ValueError('Existing recovery requires reconciliation before forward execution')
        settled = bool(journal.get('recovered') or (journal.get('completed') and not journal.get('recovery')))
        if fresh_only:
            if path.exists() and (not settled or journal['identity'] == identity):
                raise ValueError('Independent update journal requires reconciliation or new approval')
            before_reference = backend.preflight()
        if journal['identity'] != identity:
            if not settled:
                raise ValueError('Another upgrade must be recovered first')
            import hashlib
            previous = hashlib.sha256(json.dumps(journal['identity'], sort_keys=True).encode()).hexdigest()
            write(private / ('upgrade-' + previous + '.json'), journal)
            journal = {'identity': identity, 'steps': [], 'inflight': None}
        if journal.get('recovered'):
            raise ValueError('Recovered transaction cannot resume forward')
        if journal.get('completed'): return journal
        if fresh_only:
            if before_reference is None:
                raise ValueError('Accepted predecessor observation required')
            journal['accepted_observations'] = {'before': before_reference}
            journal['steps'].append('preflight')
            write(path, journal)
        if journal['inflight'] == 'migrate':
            backend.resume_migration()
            journal['steps'].append('migrate')
            journal['inflight'] = None
            write(path, journal)
        for step in ('preflight', 'quiesce', 'backup', 'load', 'migrate', 'switch', 'health', 'reopen'):
            if step in journal['steps']: continue
            journal['inflight'] = step
            write(path, journal)
            if fresh_only and step == 'reopen':
                reference = backend.accept_reopen_observation()
                if reference is None:
                    raise ValueError('Accepted switched observation required')
                journal['accepted_observations']['after'] = reference
                write(path, journal)
                backend.reopen(reference)
            else:
                getattr(backend, step)()
            journal['steps'].append(step)
            journal['inflight'] = None
            write(path, journal)
        journal['completed'] = True
        write(path, journal)
        return journal


def recover(private, identity, backend, recovery_nonce):
    """Recover the recorded transaction under its existing lock and journal.

    The authenticated backend restores its coordinated checkpoint with ingress
    closed. An uncertain recovery requires operator reconciliation before a
    retry, preserving the original forward and recovery evidence.
    """
    private = Path(private)
    if private.is_symlink() or not private.is_dir():
        raise ValueError('Private installation directory required')
    with (private / 'upgrade.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        path = private / 'upgrade.json'
        journal = json.loads(path.read_text())
        if journal['identity'] != identity or 'backup' not in journal['steps']:
            raise ValueError('Exact backed-up transaction required for recovery')
        if journal.get('recovery') is not None:
            raise ValueError('Existing recovery requires reconciliation or new transaction')
        backend.recovery_preflight()
        journal['recovery'] = {'approval_nonce': recovery_nonce, 'steps': [], 'inflight': None}
        state = journal['recovery']
        for step in ('quiesce', 'restore', 'recovery_health', 'verify_recovery', 'reopen_recovery'):
            state['inflight'] = step
            write(path, journal)
            try:
                if step == 'reopen_recovery':
                    reference = backend.accept_recovery_reopen_observation()
                    if reference is None:
                        raise ValueError('Accepted restored observation required')
                    journal.setdefault('accepted_observations', {})['recovered'] = reference
                    write(path, journal)
                    backend.reopen_recovery(reference)
                else:
                    getattr(backend, step)()
            except Exception:
                # Do not serialize exception text, private output or arguments.
                # A failed inverse is never automatically repeated.
                state['failure'] = {'code': 'recovery_verification_failed', 'phase': step,
                                    'closure': 'unverified'}
                write(path, journal)
                try:
                    backend.failure_recovery(step)
                except Exception:
                    pass  # retain uncertain closure, never claim maintenance
                else:
                    state['failure']['closure'] = 'maintenance'
                    write(path, journal)
                raise
            state['steps'].append(step)
            state['inflight'] = None
            write(path, journal)
        journal['recovered'] = True
        write(path, journal)
        backend.complete_recovery()
        return journal
