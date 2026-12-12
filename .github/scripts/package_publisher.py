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
import sys
from urllib.parse import quote, unquote, urlencode

import split_packages as split


REPOSITORY = "codemonster-ru/annabel"
CANONICAL_URL = f"https://github.com/{REPOSITORY}.git"
OWNER_ID = "33142935"
PUBLISHER = ".github/workflows/publisher.yml"
MAIN = "refs/heads/main"
STABLE = re.compile(r"v(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)")
SPLIT_WORKFLOW = "split-ci.yml"
CHECKS = ("tests.yml", SPLIT_WORKFLOW, "commit-subjects.yml")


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


GITHUB_DIAGNOSTIC_ROUTE = re.compile(
    r"/(?:installation/repositories|repos/codemonster-ru/[a-z0-9][a-z0-9-]*/(?:"
    r"branches/[a-z0-9-]+|rulesets/[0-9]+|releases(?:/tags/(?:[a-z0-9-]+%2[Ff])?v[0-9]+\.[0-9]+\.[0-9]+)?|"
    r"actions/(?:workflows/[a-z0-9.-]+/runs|runs/[0-9]+/attempts/[0-9]+/jobs)))"
)


def github_failure_details(method, path, token, response):
    route, _, query = path.partition("?")
    if len(route) > 240 or not GITHUB_DIAGNOSTIC_ROUTE.fullmatch(route) or (token and token in unquote(route)):
        route = "<unreported route>"
    auth = "authenticated" if token else "anonymous"
    details = [f"{method} {route}", f"auth={auth}"]

    if route.endswith("/releases"):
        page = re.fullmatch(r"per_page=100&page=([1-9]|10)", query)
        if page and (not token or token not in page[1]):
            details.append(f"page={page[1]}")

    number = r"[0-9]{1,12}"
    for header, pattern in (
        ("X-GitHub-Request-Id", r"[0-9a-fA-F]{1,16}(?::[0-9a-fA-F]{1,16}){1,5}"),
        ("X-RateLimit-Limit", number),
        ("X-RateLimit-Remaining", number),
        ("X-RateLimit-Reset", number),
        ("X-RateLimit-Resource", r"core|search|graphql|integration_manifest|actions_runner_registration"),
        ("Retry-After", number),
    ):
        value = response.getheader(header, "")
        if re.fullmatch(pattern, value) and (not token or token not in value):
            details.append(f"{header.lower()}={value}")

    if response.status in (403, 429):
        message = ""
        try:
            document = json.loads(response.read(4096))
            if isinstance(document, dict) and isinstance(document.get("message"), str):
                message = document["message"].casefold()
        except (HTTPException, OSError, ValueError, RecursionError):
            # Retain the status and validated headers if the error body is unavailable.
            pass
        if "secondary rate limit" in message:
            details.append("reason=secondary-rate-limit")
        elif response.getheader("X-RateLimit-Remaining") == "0" or message.startswith("api rate limit exceeded"):
            details.append("reason=primary-rate-limit")
        elif message.startswith("resource not accessible by "):
            details.append("reason=resource-access-denied")
    return "; ".join(details)


def github_request(token, path, *, payload=None, missing_ok=False, public=False, paginated=False):
    if not token and (not public or payload is not None):
        raise split.SplitFailure("GitHub credentials are required for publication")
    connection = HTTPSConnection("api.github.com", timeout=30)
    creating = payload is not None
    try:
        headers = {
            "Accept": "application/vnd.github+json",
            "User-Agent": "annabel-package-publisher",
        }
        if token:
            headers["Authorization"] = f"Bearer {token}"
        body = None
        if creating:
            body = json.dumps(payload).encode()
            headers["Content-Type"] = "application/json"
        method = "POST" if creating else "GET"
        connection.request(method, path, body=body, headers=headers)
        result = connection.getresponse()
        if result.status == 404 and missing_ok and not creating:
            return None
        if result.status != (201 if creating else 200):
            action = "confirm GitHub Release creation" if creating else "verify publication evidence"
            details = github_failure_details(method, path, token, result)
            raise split.SplitFailure(f"GitHub could not {action}: HTTP {result.status} ({details})")
        document = json.load(result)
        expected_type = list if paginated else dict
        if not isinstance(document, expected_type):
            raise split.SplitFailure("GitHub publication response has an unexpected format")
        if paginated:
            return document, result.getheader("Link", "")
        return document
    except (HTTPException, OSError, ValueError) as failure:
        action = "GitHub Release creation was not confirmed" if creating else "GitHub publication evidence is unavailable"
        raise split.SplitFailure(action) from failure
    finally:
        connection.close()


def github_read(token, path, *, missing_ok=False):
    return github_request(token, path, missing_ok=missing_ok)


def github_read_public(path, *, missing_ok=False):
    return github_request(None, path, missing_ok=missing_ok, public=True)


def github_release_page(token, repository, page):
    return github_request(token, f"/repos/{repository}/releases?per_page=100&page={page}", paginated=True)


def qualify_source(request, token, *, separate_controller=False):
    checked = split.git(
        "fetch", "--no-tags", "--no-write-fetch-head", CANONICAL_URL,
        f"{MAIN}:refs/annabel/publisher/main",
    )
    main = "refs/annabel/publisher/main"
    if checked.returncode:
        raise split.SplitFailure("publisher could not fetch canonical main")
    if not separate_controller and split.git("merge-base", "--is-ancestor", request.workflow, main).returncode:
        raise split.SplitFailure("publisher workflow must come from canonical main")
    boundary = main if separate_controller else request.workflow
    if split.git("merge-base", "--is-ancestor", request.source, boundary).returncode:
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
        if filename == SPLIT_WORKFLOW:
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
    return read_tag(CANONICAL_URL, tag)


def read_tag(url, tag):
    name = f"refs/tags/{tag}"
    peeled = f"{name}^{{}}"
    result = split.git("ls-remote", "--exit-code", url, name, peeled)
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


def verify_release_document(document, repository, tag):
    if document.get("tag_name") != tag or document.get("draft") or document.get("prerelease"):
        raise split.SplitFailure(f"GitHub Release is incompatible for {repository} {tag}")


def ensure_release(release, notes, token, *, canonical=False, allow_existing=True):
    if canonical:
        repository, tag, commit = REPOSITORY, release.canonical_tag, release.tag_commit
    else:
        repository, tag, commit = release.repository, release.mirror_tag, release.mirror_commit
    path = f"/repos/{repository}/releases"
    existing = github_read(token, f"{path}/tags/{quote(tag, safe='')}", missing_ok=True)
    if existing is not None:
        if not allow_existing:
            raise split.SplitFailure(f"unexpected existing GitHub Release for {repository} {tag}")
        verify_release_document(existing, repository, tag)
        print(f"GitHub Release already exists for {repository} {tag}")
        return
    payload = {
        "tag_name": tag,
        "target_commitish": commit,
        "name": tag,
        "body": notes + "\n",
        "draft": False,
        "prerelease": False,
        "make_latest": "false" if canonical else "legacy",
    }
    # The release API cannot condition creation on a particular pre-existing tag object.
    if canonical:
        verify_canonical_tag(release)
    else:
        verify_mirror_tag(release)
    created = github_request(token, path, payload=payload)
    verify_release_document(created, repository, tag)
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
        ensure_release(release, notes, gh_token, canonical=True)
        verify_canonical_tag(release)
        verify_mirror_tag(release)
        ensure_release(release, notes, token)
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
