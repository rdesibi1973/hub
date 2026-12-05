#!/usr/bin/env python3
"""
tools/ai_program_cloud.py — cloud fallback of the "Create Program with AI" worker (5 Dec 2026).

Run by GitHub Actions (.github/workflows/ai_program_cloud.yml) every 15 minutes. Each run:
  1. asks the Hub whether the cloud should work a job (Agent API ai_program_cloud_gate: a job waited 20 min,
     no PC worker online, this month's cloud cost under the cap) — no AI, no cost;
  2. no → exits; yes → starts Claude Code headless on THAT job with the skill docs/skills/ai-program.md, in cloud mode
     (Dropbox through the Hub: Agent API ai_files), paid by ANTHROPIC_API_KEY (the monthly API credits);
  3. records the run's real cost (Claude Code total_cost_usd) with ai_program_cloud_cost, so the cap counts it.

Env: HUB_AGENT_KEY (required), ANTHROPIC_API_KEY (required to run Claude), AI_PROGRAM_MODEL (default opus),
     HUB_API_URL (default the live Hub), AI_PROGRAM_TIMEOUT (s, default 2400), AI_PROGRAM_MAX_TURNS (default 150),
     GITHUB_SERVER_URL / GITHUB_REPOSITORY / GITHUB_RUN_ID (the log link, set by Actions).
Options: --check (only print the gate), --dry (print the Claude command, do not run it).
"""
import base64, json, os, subprocess, sys, time, urllib.request, urllib.error
from datetime import datetime, timezone, timedelta

URL = os.environ.get('HUB_API_URL', 'https://hub.savannahexplorers.com/api/agent/index.php')
KEY = os.environ.get('HUB_AGENT_KEY', '').strip()
EAT = timezone(timedelta(hours=3))
UA = 'Mozilla/5.0 (compatible; SavannahHubAgent/1.0)'
REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


def hub(action, body=None, params=''):
    """GET (body None) or POST JSON (as {"b64": …}, the firewall refuses accents) to the Agent API."""
    req = urllib.request.Request(URL + '?action=' + action + params, headers={'X-Agent-Key': KEY, 'User-Agent': UA})
    if body is not None:
        raw = json.dumps(body, ensure_ascii=False).encode('utf-8')
        req.data = json.dumps({'b64': base64.b64encode(raw).decode()}).encode()
        req.add_header('Content-Type', 'application/json')
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return json.load(r)
    except urllib.error.HTTPError as e:
        txt = e.read().decode('utf-8', 'replace')[:400]
        raise SystemExit(f'Hub {action} failed: HTTP {e.code} {txt}')


def main():
    check = '--check' in sys.argv
    dry = '--dry' in sys.argv
    if not KEY:
        raise SystemExit('HUB_AGENT_KEY is not set (GitHub: Settings → Secrets → Actions).')

    gate = hub('ai_program_cloud_gate')
    m = gate.get('month', {})
    print(f"{datetime.now(EAT):%Y-%m-%d %H:%M} gate: go={gate.get('go')} — {gate.get('reason')} "
          f"(month ${m.get('cost_usd')} of ${m.get('cap_usd')}, {m.get('runs')} runs)")
    if check or not gate.get('go'):
        return 0
    if not os.environ.get('ANTHROPIC_API_KEY') and not dry:
        raise SystemExit('ANTHROPIC_API_KEY is not set (GitHub: Settings → Secrets → Actions).')

    job_id = int(gate['job_id'])
    run_id = os.environ.get('GITHUB_RUN_ID', str(int(time.time())))
    worker = f'cloud-gh-{run_id}'
    run_url = ''
    if os.environ.get('GITHUB_REPOSITORY'):
        run_url = f"{os.environ.get('GITHUB_SERVER_URL', 'https://github.com')}/{os.environ['GITHUB_REPOSITORY']}/actions/runs/{run_id}"
    model = os.environ.get('AI_PROGRAM_MODEL', 'opus')
    timeout = int(os.environ.get('AI_PROGRAM_TIMEOUT', '2400'))

    prompt = (
        'You are the Program-with-AI worker of the Savannah Hub, running in the CLOUD (GitHub Actions). '
        'Read docs/skills/ai-program.md in this folder and follow it exactly, with its section "Cloud mode": '
        f'claim job {job_id} with the Agent API action ai_program_claim (job_id: {job_id}, worker: {worker}), do it, and close it '
        f'with ai_program_update (done, needs_info or failed; worker: {worker}). If the claim answers 409 (a PC took it), stop. '
        'The agent key is in the environment variable HUB_AGENT_KEY (curl header X-Agent-Key: $HUB_AGENT_KEY). '
        'There is no C:\\Dropbox here: contracts and Calc files only through the Agent API action ai_files. '
        'Never send mail to agencies or clients; never touch other requests.'
    )
    tools = ('Bash(curl:*) Bash(python3:*) Bash(python:*) Bash(soffice:*) Bash(libreoffice:*) Bash(base64:*) '
             'Bash(unzip:*) Bash(zip:*) Bash(mkdir:*) Bash(cp:*) Bash(ls:*) Bash(cat:*) Read Write Edit Glob Grep')
    cmd = ['claude', '-p', prompt, '--model', model, '--allowedTools', tools, '--permission-mode', 'acceptEdits',
           '--max-turns', os.environ.get('AI_PROGRAM_MAX_TURNS', '150'), '--output-format', 'json']
    if dry:
        print('Would run:', json.dumps(cmd, ensure_ascii=False))
        return 0

    started = datetime.now(EAT).strftime('%Y-%m-%d %H:%M:%S')
    print(f'Starting Claude ({model}) on job #{job_id} as {worker}')
    cost, turns, outcome, note = 0.0, 0, '', ''
    try:
        p = subprocess.run(cmd, cwd=REPO, capture_output=True, text=True, timeout=timeout)
        out = p.stdout.strip()
        if p.stderr.strip():
            print('stderr:', p.stderr.strip()[-2000:])
        try:
            res = json.loads(out.splitlines()[-1] if out else '{}')
        except json.JSONDecodeError:
            res = {}
            note = 'Claude output not JSON: ' + out[-300:]
        cost = float(res.get('total_cost_usd') or 0)
        turns = int(res.get('num_turns') or 0)
        if res.get('is_error'):
            note = (note + ' ' + str(res.get('subtype', 'error'))).strip()
        print('Claude says:', str(res.get('result', ''))[-3000:])
    except subprocess.TimeoutExpired:
        note = f'TIMEOUT after {timeout} s — killed, cost unknown. The Hub puts the job back in the queue after 45 min without heartbeat.'
        print(note)

    job = hub('ai_program_jobs', params=f'&job_id={job_id}').get('job') or {}
    outcome = job.get('status', '?')
    if job.get('claimed_by') != worker and outcome != 'queued':
        note = (note + f" Job claimed by {job.get('claimed_by')}, not this run.").strip()
    rec = hub('ai_program_cloud_cost', {'job_id': job_id, 'cost_usd': round(cost, 4), 'turns': turns, 'model': model,
                                        'outcome': outcome, 'run_url': run_url, 'started_at': started,
                                        'note': note[:500], 'confirm': True})
    m = rec.get('month', {})
    print(f'Job #{job_id}: {outcome} · ${cost:.2f} · {turns} turns · month ${m.get("cost_usd")} of ${m.get("cap_usd")}')
    return 0


if __name__ == '__main__':
    sys.exit(main())
