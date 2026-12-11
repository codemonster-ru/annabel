#!/usr/bin/env python3
"""Bind a single approved publication to its workflow run and qualified source."""

from __future__ import annotations

from dataclasses import asdict, dataclass
from hashlib import sha256
from http.client import HTTPException, HTTPSConnection
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from tempfile import TemporaryDirectory
from urllib.parse import quote, urlencode

import split_packages as split


REPOSITORY = "codemonster-ru/annabel"
CANONICAL_URL = f"https://github.com/{REPOSITORY}.git"
OWNER_ID = "33142935"
PUBLISHER = ".github/workflows/publisher.yml"
MAIN = "refs/heads/main"
STABLE = re.compile(r"v(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)")
CHECKS = ("tests.yml", "split.yml", "commit-subjects.yml")


@dataclass(frozen=True)
class Request:
    run: str
    attempt: str
    workflow: str
    source: str
    mode: str
    packages: tuple[str, ...]
    tag: str


@dataclass(frozen=True)
class Release:
    canonical_tag: str
    tag_object: str
    tag_commit: str
    mirror_tag: str
    repository: str
    package_path: str
    mirror_commit: str


@dataclass(frozen=True)
class Plan:
    request: Request
    checks: list[dict]
    updates: list[split.PlannedUpdate]
    release: Release | None

    def document(self):
        return json.dumps(asdict(self), indent=2, sort_keys=True).encode() + b"\n"


def approved_request(env):
    trusted_context = {
        "GITHUB_REPOSITORY": REPOSITORY,
        "GITHUB_EVENT_NAME": "workflow_dispatch",
        "GITHUB_REF": MAIN,
        "GITHUB_WORKFLOW_REF": f"{REPOSITORY}/{PUBLISHER}@{MAIN}",
        "GITHUB_ACTOR_ID": OWNER_ID,
        "GITHUB_RUN_ATTEMPT": "1",
    }
    if any(env.get(key) != value for key, value in trusted_context.items()):
        raise split.SplitFailure("publisher requires a fresh owner dispatch on canonical main")
    if not env.get("GITHUB_ACTOR") or env.get("GITHUB_TRIGGERING_ACTOR") != env.get("GITHUB_ACTOR"):
        raise split.SplitFailure("publisher actor and initiating actor must match")

    workflow = env.get("GITHUB_WORKFLOW_SHA", "")
    source = env.get("PUBLISH_SOURCE", "")
    run = env.get("GITHUB_RUN_ID", "")
    if (
        not re.fullmatch(r"[1-9][0-9]*", run)
        or not split.SHA.fullmatch(workflow)
        or workflow != env.get("GITHUB_SHA")
        or not split.SHA.fullmatch(source)
    ):
        raise split.SplitFailure("publisher requires full workflow and source SHAs and an exact run")
    head = split.git("rev-parse", "--verify", "HEAD")
    if head.returncode or head.stdout.strip() != workflow:
        raise split.SplitFailure("publisher must run the checked-out workflow revision")

    mode = env.get("PUBLISH_MODE", "")
    package_list = env.get("PUBLISH_PACKAGES", "")
    tag = env.get("PUBLISH_TAG", "")
    packages = tuple(name.strip() for name in package_list.split(",")) if package_list else ()
    if mode == "branch" and packages and not tag:
        if len(set(packages)) != len(packages) or any(
            not re.fullmatch(r"[a-z0-9][a-z0-9-]*", name) for name in packages
        ):
            raise split.SplitFailure("branch publication requires distinct explicit package IDs")
        packages = tuple(sorted(packages))
    elif mode == "stable" and tag and not packages:
        package, separator, version = tag.partition("/")
        if not separator or not re.fullmatch(r"[a-z0-9][a-z0-9-]*", package) or not STABLE.fullmatch(version):
            raise split.SplitFailure("stable publication requires a canonical package/vMAJOR.MINOR.PATCH tag")
    else:
        raise split.SplitFailure("select packages for branch publication or one canonical tag for stable publication")
    return Request(run, "1", workflow, source, mode, packages, tag)


def github_read(token, path, *, missing_ok=False):
    if not token:
        raise split.SplitFailure("GitHub read credentials are required for qualification")
    connection = HTTPSConnection("api.github.com", timeout=30)
    try:
        connection.request("GET", path, headers={
            "Accept": "application/vnd.github+json",
            "Authorization": f"Bearer {token}",
            "User-Agent": "annabel-package-publisher",
        })
        result = connection.getresponse()
        if result.status == 404 and missing_ok:
            return None
        if result.status != 200:
            raise split.SplitFailure(f"GitHub could not verify publication evidence: HTTP {result.status}")
        document = json.load(result)
        if not isinstance(document, dict):
            raise split.SplitFailure("GitHub publication evidence has an unexpected format")
        return document
    except (HTTPException, OSError, ValueError) as failure:
        raise split.SplitFailure("GitHub publication evidence is unavailable") from failure
    finally:
        connection.close()


def qualify_source(request, token):
    checked = split.git(
        "fetch", "--no-tags", "--no-write-fetch-head", CANONICAL_URL,
        f"{MAIN}:refs/annabel/publisher/main",
    )
    if checked.returncode or split.git(
        "merge-base", "--is-ancestor", request.workflow, "refs/annabel/publisher/main",
    ).returncode or split.git(
        "merge-base", "--is-ancestor", request.source, request.workflow,
    ).returncode:
        raise split.SplitFailure("publisher workflow and source must come from canonical main")

    qualified = []
    filters = urlencode({"branch": "main", "event": "push", "head_sha": request.source, "per_page": 1})
    base = f"/repos/{REPOSITORY}/actions"
    for filename in CHECKS:
        response = github_read(token, f"{base}/workflows/{filename}/runs?{filters}")
        runs = response.get("workflow_runs", [])
        run = runs[0] if runs else {}
        if (
            run.get("status") != "completed"
            or run.get("conclusion") != "success"
            or run.get("head_sha") != request.source
            or run.get("head_branch") != "main"
            or run.get("event") != "push"
            or (run.get("repository") or {}).get("full_name") != REPOSITORY
            or (run.get("head_repository") or {}).get("full_name") != REPOSITORY
            or run.get("path") != f".github/workflows/{filename}"
            or not positive_integer(run.get("id"))
            or not positive_integer(run.get("run_attempt"))
        ):
            raise split.SplitFailure(f"canonical main is missing exact successful qualification for {filename}")

        run_id = run["id"]
        attempt = run["run_attempt"]
        if filename == "split.yml":
            response = github_read(token, f"{base}/runs/{run_id}/attempts/{attempt}/jobs?per_page=100")
            jobs = response.get("jobs", [])
            steps = [
                step for job in jobs
                if job.get("head_sha") == request.source and job.get("conclusion") == "success"
                for step in job.get("steps", [])
            ]
            if not any(
                step.get("name") == "Qualify mirror subtrees" and step.get("conclusion") == "success"
                for step in steps
            ) or any(step.get("name") == "Publish prepared refs" for job in jobs for step in job.get("steps", [])):
                raise split.SplitFailure("source needs the read-only Split Packages qualification")
        qualified.append({"workflow": filename, "run": run_id, "attempt": attempt})
    return qualified


def positive_integer(value):
    return type(value) is int and value > 0


def read_canonical_tag(tag):
    name = f"refs/tags/{tag}"
    peeled = f"{name}^{{}}"
    result = split.git("ls-remote", "--exit-code", CANONICAL_URL, name, peeled)
    observed = {}
    if result.returncode == 0:
        for record in result.stdout.splitlines():
            sha, separator, ref = record.partition("\t")
            if (
                not separator
                or not split.SHA.fullmatch(sha)
                or ref not in (name, peeled)
                or ref in observed
            ):
                raise split.SplitFailure("invalid canonical release tag evidence")
            observed[ref] = sha
    if name not in observed:
        raise split.SplitFailure("canonical release tag does not exist")
    return observed[name], observed.get(peeled, observed[name])


def build_plan(request, token):
    checks = qualify_source(request, token)
    inventory = {mirror[0]: mirror for mirror in split.load_mirrors()}
    if request.mode == "branch":
        if not set(request.packages) <= inventory.keys():
            raise split.SplitFailure("branch publication includes an unregistered package")
        targets = split.split_targets([inventory[name] for name in request.packages], request.source, MAIN)
        return Plan(request, checks, split.prepare(targets), None)

    package, version = request.tag.split("/", 1)
    if package not in inventory:
        raise split.SplitFailure("canonical release tag names an unregistered package")
    tag_object, tag_commit = read_canonical_tag(request.tag)
    if tag_commit != request.source:
        raise split.SplitFailure("canonical release tag must peel to the qualified source")
    mirror = inventory[package]
    target = split.split_target(mirror, request.source, f"refs/tags/{version}")
    release = Release(request.tag, tag_object, tag_commit, version, target.repository, mirror[1], target.candidate)
    return Plan(request, checks, split.prepare([target]), release)


def verify_canonical_tag(release):
    if read_canonical_tag(release.canonical_tag) != (release.tag_object, release.tag_commit):
        raise split.SplitFailure("canonical release tag changed after approval")


def verify_mirror_tag(release):
    target = split.Target(
        release.repository, release.repository, split.mirror_url(release.repository),
        f"refs/tags/{release.mirror_tag}", release.mirror_commit,
    )
    if split.read_for(target, release.mirror_commit) != release.mirror_commit:
        raise split.SplitFailure("mirror release tag does not match the published split")


def release_notes(plan):
    release = plan.release
    path = f"{plan.request.source}:{release.package_path}/CHANGELOG.md"
    changelog = split.git("show", path)
    version = release.mirror_tag.removeprefix("v")
    notes = []
    in_release = False
    if changelog.returncode == 0:
        for line in changelog.stdout.splitlines():
            if line.startswith("## ["):
                if in_release:
                    break
                in_release = line.startswith(f"## [{version}]")
            elif in_release:
                notes.append(line)
    return "\n".join(notes).strip() or f"Release {release.canonical_tag}"


def ensure_release(repository, tag, commit, notes, token, *, canonical=False):
    path = f"/repos/{repository}/releases/tags/{quote(tag, safe='')}"
    existing = github_read(token, path, missing_ok=True)
    if existing is not None:
        if existing.get("tag_name") != tag or existing.get("draft") or existing.get("prerelease"):
            raise split.SplitFailure(f"existing GitHub Release is incompatible for {repository} {tag}")
        print(f"GitHub Release already exists for {repository} {tag}")
        return
    with TemporaryDirectory(prefix="package-release-notes-") as directory:
        notes_file = Path(directory) / "notes.md"
        notes_file.write_text(notes + "\n")
        args = [
            "gh", "release", "create", tag, "--repo", repository, "--verify-tag",
            "--target", commit, "--title", tag, "--notes-file", str(notes_file),
        ]
        if canonical:
            args.append("--latest=false")
        env = split.git_environment()
        env["GH_TOKEN"] = token
        created = subprocess.run(args, env=env, capture_output=True, text=True)
        if created.returncode:
            raise split.SplitFailure(f"GitHub Release was not confirmed for {repository} {tag}")
    print(f"GitHub Release created for {repository} {tag}")


def apply_plan(request, path, env):
    published_digest = env.get("PUBLISH_PLAN_SHA", "")
    token = env.get("ANNABEL_PUBLISH_TOKEN", "")
    gh_token = env.get("GH_TOKEN", "")
    if env.get("ANNABEL_PUBLISH_ENABLED") != "true" or not token or not gh_token:
        raise split.SplitFailure("approved Publisher environment credentials and activation are required")
    document = path.read_bytes()
    if not re.fullmatch(r"[0-9a-f]{64}", published_digest):
        raise split.SplitFailure("publication plan requires its approved SHA-256 digest")
    if sha256(document).hexdigest() != published_digest:
        raise split.SplitFailure("publication plan does not match the approved digest")

    plan = build_plan(request, gh_token)
    if document != plan.document():
        raise split.SplitFailure("publication evidence changed after approval; submit a fresh plan")
    release = plan.release
    if release is not None:
        verify_canonical_tag(release)
    split.publish(plan.updates, token)
    if release is not None:
        verify_canonical_tag(release)
        verify_mirror_tag(release)
        notes = release_notes(plan)
        ensure_release(
            REPOSITORY, release.canonical_tag, release.tag_commit, notes, gh_token, canonical=True,
        )
        verify_canonical_tag(release)
        verify_mirror_tag(release)
        ensure_release(release.repository, release.mirror_tag, release.mirror_commit, notes, token)
        verify_canonical_tag(release)
        verify_mirror_tag(release)


def main(args, env):
    if len(args) != 2 or args[0] not in ("plan", "publish"):
        raise split.SplitFailure("usage: package_publisher.py {plan|publish} plan.json")
    request = approved_request(env)
    path = Path(args[1])
    if args[0] == "plan":
        plan = build_plan(request, env.get("GH_TOKEN", ""))
        path.write_bytes(plan.document())
        print(plan.document().decode(), end="")
    else:
        apply_plan(request, path, env)


if __name__ == "__main__":
    try:
        main(sys.argv[1:], os.environ)
    except (split.SplitFailure, OSError) as failure:
        sys.exit(str(failure))
