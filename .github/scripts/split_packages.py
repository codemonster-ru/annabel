#!/usr/bin/env python3
"""Preflight package splits and publish advertised refs without forcing updates."""


from __future__ import annotations

from base64 import b64encode
from concurrent.futures import ThreadPoolExecutor
from dataclasses import asdict, dataclass
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from tempfile import TemporaryDirectory


SHA = re.compile(r"[0-9a-f]{40}")
MIRRORS = Path(__file__).with_name("package-mirrors.tsv")
NEXT_ACTION = "Inspect the mirror and rerun from the intended source revision. Preserve both histories if they diverged."
HOOK = """#!/bin/sh
seen=no
while read -r local_ref local_sha remote_ref remote_sha; do
    if [ "$remote_ref" != "$SPLIT_EXPECTED_REF" ] ||
       [ "$remote_sha" != "$SPLIT_EXPECTED_SHA" ]; then
        printf 'Mirror ref changed during push advertisement (%s %s).\\n' "$remote_ref" "$remote_sha" >&2
        exit 1
    fi
    seen=yes
done
if [ "$seen" != yes ]; then
    printf 'Mirror ref changed before push; no update was advertised.\\n' >&2
    exit 1
fi
"""


class SplitFailure(Exception):
    pass


@dataclass(frozen=True)
class Target:
    package: str
    repository: str
    url: str
    ref: str
    candidate: str

    def message(self, expected, actual, reason):
        return (
            f"package={self.package} repository={self.repository} ref={self.ref} "
            f"expected={expected or 'absent'} actual={actual or 'absent'} "
            f"candidate={self.candidate} reason={reason} next={NEXT_ACTION}"
        )


@dataclass(frozen=True)
class PlannedUpdate:
    target: Target
    expected: str | None


def git(*args, env=None):
    return subprocess.run(
        ["git", *args],
        text=True,
        encoding="utf-8",
        errors="replace",
        capture_output=True,
        env=env,
    )


def remote_sha(target):
    result = git("ls-remote", "--refs", "--exit-code", target.url, target.ref)
    if result.returncode == 2:
        return None
    if result.returncode == 0:
        fields = result.stdout.rstrip("\n").split("\t")
        if len(fields) == 2 and SHA.fullmatch(fields[0]) and fields[1] == target.ref:
            return fields[0]
    raise SplitFailure("could not read exact remote ref: " + result.stderr.strip())


def read_for(target, expected):
    try:
        return remote_sha(target)
    except SplitFailure as failure:
        raise SplitFailure(target.message(expected, "unavailable", str(failure))) from failure


def preflight(target):
    actual = read_for(target, "unobserved")
    if actual is None or actual == target.candidate:
        return PlannedUpdate(target, actual)
    if target.ref.startswith("refs/tags/"):
        raise SplitFailure(target.message(actual, actual, "existing tag points to a different object"))

    if git("cat-file", "-e", actual + "^{commit}").returncode:
        fetched = git("fetch", "--no-tags", "--no-write-fetch-head", target.url, actual)
        if fetched.returncode:
            raise SplitFailure(target.message(actual, actual, "could not fetch the advertised commit"))
    if git("merge-base", "--is-ancestor", actual, target.candidate).returncode:
        raise SplitFailure(target.message(actual, actual, "diverged history or ancestry could not be verified"))
    return PlannedUpdate(target, actual)


def prepare(targets):
    planned = []
    failures = []
    with ThreadPoolExecutor(max_workers=6) as worker:
        checks = [worker.submit(preflight, target) for target in targets]
        for check in checks:
            try:
                planned.append(check.result())
            except SplitFailure as failure:
                failures.append(str(failure))
    if failures:
        raise SplitFailure("\n".join(failures))
    return planned


def push_environment(token):
    env = os.environ.copy()
    env["GIT_TERMINAL_PROMPT"] = "0"
    if token:
        index = int(env.get("GIT_CONFIG_COUNT", "0"))
        authorization = b64encode(f"x-access-token:{token}".encode()).decode()
        env[f"GIT_CONFIG_KEY_{index}"] = "http.https://github.com/.extraHeader"
        env[f"GIT_CONFIG_VALUE_{index}"] = f"Authorization: Basic {authorization}"
        env["GIT_CONFIG_COUNT"] = str(index + 1)
    return env


def publish(planned, token=None):
    with TemporaryDirectory(prefix="package-split-hooks-") as hooks:
        hook = Path(hooks, "pre-push")
        hook.write_text(HOOK)
        hook.chmod(0o700)
        for update in planned:
            publish_ref(update, hooks, token)


def publish_ref(update, hooks, token):
    target, expected = update.target, update.expected
    actual = read_for(target, expected)
    if actual != expected:
        raise SplitFailure(target.message(expected, actual, "remote ref changed since preflight"))
    if actual == target.candidate:
        print(target.message(expected, actual, "already up to date"))
        return

    env = push_environment(token)
    env["SPLIT_EXPECTED_REF"] = target.ref
    env["SPLIT_EXPECTED_SHA"] = expected or "0" * 40
    pushed = git(
        "-c", f"core.hooksPath={hooks}", "push", "--porcelain", "--no-follow-tags",
        target.url, f"{target.candidate}:{target.ref}", env=env,
    )
    if pushed.returncode:
        try:
            actual = remote_sha(target)
        except SplitFailure:
            actual = "unavailable"
        detail = "\n".join(part.strip() for part in (pushed.stdout, pushed.stderr) if part.strip())
        raise SplitFailure(target.message(expected, actual, "normal push rejected: " + detail))
    actual = read_for(target, expected)
    if actual != target.candidate:
        raise SplitFailure(target.message(expected, actual, "post-push ref does not match the candidate"))
    print(target.message(expected, actual, "published"))


def split_target(mirror, revision, ref):
    package, path, repository = mirror
    completed = git("subtree", "split", "--quiet", f"--prefix={path}", revision)
    candidate = completed.stdout.strip()
    if completed.returncode or not SHA.fullmatch(candidate):
        raise SplitFailure(
            f"package={package} repository={repository} ref={ref} expected=unobserved "
            f"actual=unavailable candidate=unavailable reason=subtree split failed: "
            f"{completed.stderr.strip()} next={NEXT_ACTION}"
        )
    return Target(package, repository, f"https://github.com/{repository}.git", ref, candidate)


def plan_from_workflow(output):
    mirrors = [line.split("\t") for line in MIRRORS.read_text().splitlines()]
    revision = os.environ["GITHUB_SHA"]
    ref = "refs/heads/main"
    release = {}
    if os.environ["GITHUB_REF_TYPE"] == "tag":
        package, sep, version = os.environ["GITHUB_REF_NAME"].partition("/")
        mirrors = [mirror for mirror in mirrors if mirror[0] == package]
        if not sep or len(mirrors) != 1 or not re.fullmatch(r"v[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.+-]+)?", version):
            raise SplitFailure("package release tag does not match the mirror inventory or release version format")
        _, path, repository = mirrors[0]
        ref = f"refs/tags/{version}"
        release = {"version_tag": version, "package_path": path, "repository": repository}

    with ThreadPoolExecutor(max_workers=6) as worker:
        targets = list(worker.map(lambda mirror: split_target(mirror, revision, ref), mirrors))
    planned = prepare(targets)
    output.write_text(json.dumps([asdict(update) for update in planned], indent=2) + "\n")
    for update in planned:
        candidate = update.target.candidate
        reason = "create" if update.expected is None else "unchanged" if update.expected == candidate else "fast-forward"
        print(update.target.message(update.expected, update.expected, reason))
    if release:
        with open(os.environ["GITHUB_OUTPUT"], "a") as exported:
            for field, value in release.items():
                exported.write(f"{field}={value}\n")


def publish_from_workflow(path):
    entries = json.loads(path.read_text())
    planned = [PlannedUpdate(Target(**entry["target"]), entry["expected"]) for entry in entries]
    token = os.environ.get("MONOREPO_SPLIT_TOKEN")
    if not token and any(
        update.expected != update.target.candidate or update.target.ref.startswith("refs/tags/")
        for update in planned
    ):
        raise SplitFailure("MONOREPO_SPLIT_TOKEN is required for mirror updates or package releases")
    publish(planned, token)


if __name__ == "__main__":
    if len(sys.argv) != 3 or sys.argv[1] not in {"plan", "publish"}:
        sys.exit("usage: split_packages.py {plan|publish} plan.json")
    try:
        operation = plan_from_workflow if sys.argv[1] == "plan" else publish_from_workflow
        operation(Path(sys.argv[2]))
    except (SplitFailure, OSError) as failure:
        sys.exit(str(failure))
