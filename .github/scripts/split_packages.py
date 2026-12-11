#!/usr/bin/env python3
"""Preflight package splits and publish advertised refs without forcing updates."""


from __future__ import annotations

from base64 import b64encode
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass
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
    tree: str = ""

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
        env=git_environment() if env is None else env,
    )


def git_environment():
    env = os.environ.copy()
    for key in list(env):
        if key.startswith("GIT_TRACE") or key in {
            "ANNABEL_MIRROR_TOKEN", "ANNABEL_PUBLISH_TOKEN", "MONOREPO_SPLIT_TOKEN",
            "GH_TOKEN", "GITHUB_TOKEN", "GIT_CURL_VERBOSE"
        }:
            env.pop(key)
    env["GIT_TERMINAL_PROMPT"] = "0"
    return env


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
    env = git_environment()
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


def mirror_url(repository):
    return f"https://github.com/{repository}.git"


def load_mirrors():
    mirrors = []
    package_names = set()
    repositories = set()
    for line in MIRRORS.read_text().splitlines():
        parts = line.split("\t")
        if len(parts) != 3:
            raise SplitFailure("invalid row in the package mirror inventory")
        package, path, repository = parts
        if (
            not re.fullmatch(r"[a-z0-9][a-z0-9-]*", package)
            or not re.fullmatch(r"(?:[a-z0-9][a-z0-9-]*/)+[a-z0-9][a-z0-9-]*", path)
            or not re.fullmatch(r"codemonster-ru/[a-z0-9][a-z0-9-]*", repository)
            or package in package_names
            or repository in repositories
        ):
            raise SplitFailure("invalid or duplicate package mirror inventory entry")
        mirrors.append((package, path, repository))
        package_names.add(package)
        repositories.add(repository)
    if not mirrors:
        raise SplitFailure("package mirror inventory is empty")
    return mirrors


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
    source = git("rev-parse", "--verify", f"{revision}:{path}")
    tree = git("rev-parse", "--verify", f"{candidate}^{{tree}}")
    if (
        source.returncode
        or tree.returncode
        or not SHA.fullmatch(tree.stdout.strip())
        or source.stdout != tree.stdout
    ):
        raise SplitFailure(f"package={package} split tree differs from the canonical package tree")
    return Target(package, repository, mirror_url(repository), ref, candidate, tree.stdout.strip())


def split_targets(mirrors, revision, ref):
    with ThreadPoolExecutor(max_workers=6) as worker:
        return list(worker.map(lambda mirror: split_target(mirror, revision, ref), mirrors))


def qualify(revision):
    head = git("rev-parse", "--verify", "HEAD")
    if not SHA.fullmatch(revision) or head.returncode or head.stdout.strip() != revision:
        raise SplitFailure("qualification requires the exact GitHub checkout SHA")
    planned = prepare(split_targets(load_mirrors(), revision, "refs/heads/main"))
    for update in planned:
        if update.expected is None:
            reason = "mirror not yet initialized"
        elif update.expected == update.target.candidate:
            reason = "mirror at qualified split"
        else:
            reason = "mirror is a verified ancestor of qualified split"
        print(update.target.message(update.expected, update.expected, reason))


if __name__ == "__main__":
    if sys.argv[1:] != ["qualify"]:
        sys.exit("usage: split_packages.py qualify")
    try:
        qualify(os.environ.get("GITHUB_SHA", ""))
    except (SplitFailure, OSError) as failure:
        sys.exit(str(failure))
