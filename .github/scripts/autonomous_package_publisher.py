#!/usr/bin/env python3
"""Admit and publish one signed stable package release from the protected controller."""

from base64 import b64decode
from binascii import Error as Base64Error
from datetime import datetime, timedelta, timezone
from hashlib import sha256
from http.client import HTTPException, HTTPSConnection
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from tempfile import TemporaryDirectory
from urllib.parse import quote

import package_publisher as publisher
import split_packages as split


CONTROL = "refs/heads/release-control"
CONFIG = Path(__file__).resolve().parents[1] / "release"
SWITCH = "ANNABEL_AUTONOMOUS_PUBLISH_ENABLED"
MAX_DOCUMENT = 24 * 1024
MAX_SIGNATURE = 4 * 1024
DIGEST = re.compile(r"[0-9a-f]{64}")
PACKAGE = re.compile(r"[a-z0-9][a-z0-9-]*")
RECEIPTS = {"code_review", "qa", "release_manager", "composer_quality", "dependency_resolution"}
FAIL = split.SplitFailure


def require(condition, message):
    if not condition:
        raise FAIL(message)


def text_matches(pattern, value):
    return isinstance(value, str) and pattern.fullmatch(value) is not None


def read_json(data):
    def unique_keys(pairs):
        obj = dict(pairs)
        require(len(obj) == len(pairs), "release JSON contains duplicate keys")
        return obj

    try:
        obj = json.loads(data, object_pairs_hook=unique_keys)
    except (ValueError, RecursionError) as failure:
        raise FAIL("invalid release JSON") from failure
    require(isinstance(obj, dict), "release JSON must be an object")
    return obj


def decode_input(value, maximum):
    require(0 < len(value) <= (maximum + 2) // 3 * 4, "invalid signed request size")
    try:
        result = b64decode(value, validate=True)
    except (Base64Error, ValueError) as failure:
        raise FAIL("invalid signed request encoding") from failure
    require(0 < len(result) <= maximum, "invalid signed request size")
    return result


def admission_time(value):
    require(isinstance(value, str) and re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z", value),
            "release admission timestamp must be UTC")
    try:
        return datetime.fromisoformat(value[:-1] + "+00:00")
    except ValueError as failure:
        raise FAIL("invalid release admission timestamp") from failure


def verified_admission(env):
    expected = {
        "GITHUB_REPOSITORY": publisher.REPOSITORY,
        "GITHUB_EVENT_NAME": "workflow_dispatch",
        "GITHUB_REF": CONTROL,
        "GITHUB_REF_PROTECTED": "true",
        "GITHUB_WORKFLOW_REF": f"{publisher.REPOSITORY}/{publisher.PUBLISHER}@{CONTROL}",
        "GITHUB_RUN_ATTEMPT": "1",
        "PUBLISH_MODE": "autonomous",
        SWITCH: "true",
    }
    require(all(env.get(key) == value for key, value in expected.items()),
            "autonomous publication requires an enabled first dispatch on protected release-control")
    head = split.git("rev-parse", "--verify", "HEAD")
    require(not head.returncode and text_matches(split.SHA, env.get("GITHUB_WORKFLOW_SHA"))
            and head.stdout.strip() == env.get("GITHUB_WORKFLOW_SHA") == env.get("GITHUB_SHA"),
            "autonomous publication requires the exact controller checkout")
    document = decode_input(env.get("RELEASE_ADMISSION", ""), MAX_DOCUMENT)
    signature = decode_input(env.get("RELEASE_SIGNATURE", ""), MAX_SIGNATURE)
    with TemporaryDirectory(prefix="annabel-release-admission-") as temporary:
        signature_path = Path(temporary, "request.sig")
        signature_path.write_bytes(signature)
        result = subprocess.run(
            ["ssh-keygen", "-Y", "verify", "-f", str(CONFIG / "allowed_signers"),
             "-I", "annabel-admission", "-n", "annabel-release", "-s", str(signature_path)],
            input=document, capture_output=True, timeout=15, env=split.git_environment(),
        )
    require(result.returncode == 0, "release admission signature is untrusted")
    admission = read_json(document)
    require(admission.get("schema") == 1 and admission.get("repository") == publisher.REPOSITORY
            and admission.get("controller") == env["GITHUB_WORKFLOW_SHA"],
            "release admission policy, repository or controller does not match")
    issued, expires = admission_time(admission.get("issued")), admission_time(admission.get("expires"))
    require(issued <= datetime.now(timezone.utc) < expires <= issued + timedelta(hours=24),
            "release admission is expired, not yet valid or exceeds 24 hours")
    return admission


def require_ruleset(token, repository, pin, ref, namespace=None):
    require(isinstance(pin, dict) and publisher.positive_integer(pin.get("id"))
            and isinstance(pin.get("updated_at"), str) and pin["updated_at"],
            f"no verified ruleset pin for {repository} {ref}")
    rule = read_repository(token, repository, f"rulesets/{pin['id']}")
    scope = rule.get("conditions", {}).get("ref_name", {})
    includes = scope.get("include", [])
    target = "branch" if namespace is None else "tag"
    required_scope = ref if namespace is None else namespace
    require(rule.get("id") == pin["id"] and rule.get("updated_at") == pin["updated_at"]
            and rule.get("source") == repository and rule.get("source_type") == "Repository"
            and rule.get("target") == target and rule.get("enforcement") == "active"
            and scope.get("exclude") == [] and isinstance(includes, list)
            and required_scope in includes,
            f"protected ruleset scope or revision changed for {repository} {ref}")
    types = {entry.get("type") for entry in rule.get("rules", [])}
    require({"update", "deletion"} <= types and (target == "branch" or "creation" not in types),
            f"ruleset cannot protect initial stable publication for {repository} {ref}")
    # GitHub hides bypass_actors from read-only callers. The pinned revision comes
    # from the administrator's prior verification, including its bypass list.
    if target == "tag" and "bypass_actors" in rule:
        require(rule["bypass_actors"] == [], f"release tag ruleset has a bypass for {repository}")


def verify_controller(token, policy, workflow):
    for branch in ("main", "release-control"):
        document = publisher.github_read(token, f"/repos/{publisher.REPOSITORY}/branches/{branch}")
        require(document.get("protected") is True, f"{branch} is not protected")
        if branch == "release-control":
            require(document.get("commit", {}).get("sha") == workflow, "release controller revision is stale")
    require_ruleset(token, publisher.REPOSITORY, policy.get("controller_rule"), CONTROL)


def version_number(value):
    require(isinstance(value, str) and len(value) <= 32 and publisher.STABLE.fullmatch(f"v{value}"),
            "release policy requires a stable MAJOR.MINOR.PATCH version")
    return tuple(map(int, value.split(".")))


def latest_stable_tag(url, prefix):
    result = split.git("ls-remote", "--refs", url, f"refs/tags/{prefix}v*")
    require(not result.returncode, "could not read stable tag baseline")
    tags = []
    for line in result.stdout.splitlines():
        _, separator, ref = line.partition("\t")
        name = ref.removeprefix(f"refs/tags/{prefix}")
        if separator and publisher.STABLE.fullmatch(name):
            tags.append(name[1:])
    return max(tags, key=version_number, default=None)


def registry_versions(name):
    connection = HTTPSConnection("packagist.org", timeout=20)
    try:
        connection.request("GET", f"/packages/{quote(name, safe='/')}.json",
                           headers={"User-Agent": "annabel-package-publisher"})
        response = connection.getresponse()
        require(response.status == 200, f"Packagist metadata unavailable for {name}")
        data = response.read(8 * 1024 * 1024 + 1)
        require(len(data) <= 8 * 1024 * 1024, f"Packagist metadata too large for {name}")
        package = read_json(data).get("package", {})
        require(package.get("name") == name and isinstance(package.get("versions"), dict),
                f"invalid Packagist metadata for {name}")
        return {key.removeprefix("v"): value for key, value in package["versions"].items()
                if publisher.STABLE.fullmatch("v" + key.removeprefix("v"))}
    except (HTTPException, OSError) as failure:
        raise FAIL(f"Packagist metadata unavailable for {name}") from failure
    finally:
        connection.close()


def verify_registry_ref(name, document, repository, expected):
    require(document.get("source", {}).get("url") == split.mirror_url(repository)
            and document.get("source", {}).get("reference") == expected
            and document.get("dist", {}).get("reference") == expected,
            f"published Composer source or dist reference changed for {name}")


def archive_hash(commit):
    digest = sha256()
    with subprocess.Popen(["git", "archive", "--format=tar", commit], stdout=subprocess.PIPE,
                          stderr=subprocess.DEVNULL, env=split.git_environment()) as git:
        for chunk in iter(lambda: git.stdout.read(64 * 1024), b""):
            digest.update(chunk)
        require(git.wait() == 0, "could not reconstruct admitted package archive")
    return digest.hexdigest()


def verify_package_inputs(admission, package_policy, target, source, package_path):
    manifest = subprocess.run(["git", "show", f"{source}:{package_path}/composer.json"],
                              capture_output=True, timeout=15, env=split.git_environment())
    require(not manifest.returncode and sha256(manifest.stdout).hexdigest() == admission.get("manifest_sha256"),
            "Composer manifest does not match the admission")
    contents = read_json(manifest.stdout)
    name = contents.get("name")
    require(name == package_policy.get("name"), "Composer package name is outside publication policy")
    dependencies = admission.get("dependencies")
    requirements = contents.get("require", {})
    require(isinstance(requirements, dict), "Composer manifest requirements must be an object")
    required = {key for key in requirements if key.startswith("codemonster-ru/")}
    require(isinstance(dependencies, dict) and dependencies.keys() == required,
            "signed Composer dependency references do not cover the manifest")
    for dependency, evidence in dependencies.items():
        require(text_matches(PACKAGE, dependency.removeprefix("codemonster-ru/")) and isinstance(evidence, dict)
                and text_matches(split.SHA, evidence.get("split"))
                and isinstance(evidence.get("repository"), str) and evidence["repository"].startswith("codemonster-ru/")
                and text_matches(PACKAGE, evidence["repository"].removeprefix("codemonster-ru/")),
                "invalid signed Composer dependency baseline")
        version_number(evidence.get("version"))
        verify_registry_ref(dependency, registry_versions(dependency).get(evidence["version"], {}),
                            evidence["repository"], evidence["split"])
    require(target.candidate == admission.get("split") and archive_hash(target.candidate) == admission.get("archive_sha256"),
            "package split or reconstructed archive does not match the admission")


def require_revision_advance(url, previous, candidate, *, approved_legacy_split=False):
    require(previous != candidate, "stable publication must advance the previous package revision")
    if split.git("cat-file", "-e", f"{previous}^{{commit}}").returncode:
        fetched = split.git("fetch", "--no-tags", "--no-write-fetch-head", url, previous)
        require(not fetched.returncode, "could not fetch the prior stable release revision")
    ancestry = split.git("merge-base", "--is-ancestor", previous, candidate).returncode
    if ancestry == 0:
        return
    if ancestry == 1 and approved_legacy_split:
        reverse = split.git("merge-base", "--is-ancestor", candidate, previous).returncode
        if reverse == 1 and split.git("merge-base", previous, candidate).returncode == 1:
            return
    raise FAIL("stable publication source or split does not descend from the prior release")


def verify_prior_release(admission, publication, target, token):
    version = admission["version"]
    prior = admission.get("previous")
    require(isinstance(prior, dict) and "canonical" in prior and text_matches(split.SHA, prior.get("split")),
            "signed previous stable release is required")
    previous, canonical = prior.get("version"), prior["canonical"]
    old, new = version_number(previous), version_number(version)
    require(canonical is None or version_number(canonical) <= old, "canonical baseline is ahead of the mirror")
    source = admission["source"]
    require(new > old, "release version must advance the previous stable version")
    if new[0] != old[0]:
        require(publication.get("major_releases", {}).get(version) == source,
                "release requires an explicitly authorized major version and source")
    if publication.get("channel") == "packagist":
        name = publication["name"]
        versions = registry_versions(name)
        require(max(versions, key=version_number, default=None) == previous,
                "Packagist latest stable version differs from the admission")
        verify_registry_ref(name, versions[previous], target.repository, prior["split"])
    else:
        require(publication.get("channel") == "github", "unsupported package publication channel")
        previous_release = read_repository(token, target.repository, release_path(f"v{previous}"))
        publisher.verify_release_document(previous_release, target.repository, f"v{previous}")
    require(latest_stable_tag(publisher.CANONICAL_URL, f"{target.package}/") == canonical
            and latest_stable_tag(target.url, "") == previous
            and publisher.read_tag(target.url, f"v{previous}")[1] == prior["split"],
            "canonical or mirror prior stable tag does not match the admission")
    legacy_transition = {"version": version, "source": source, "previous_split": prior["split"],
                         "split": target.candidate}
    approved_legacy_split = new[0] != old[0] and publication.get("legacy_split_transition") == legacy_transition
    require_revision_advance(target.url, prior["split"], target.candidate, approved_legacy_split=approved_legacy_split)
    if canonical is not None:
        _, prior_source = publisher.read_canonical_tag(f"{target.package}/v{canonical}")
        require_revision_advance(publisher.CANONICAL_URL, prior_source, source)


def read_repository(token, repository, route, *, missing_ok=False):
    path = f"/repos/{repository}/{route}"
    if repository == publisher.REPOSITORY:
        return publisher.github_read(token, path, missing_ok=missing_ok)
    return publisher.github_read_public(path, missing_ok=missing_ok)


def release_path(tag):
    return f"releases/tags/{quote(tag, safe='')}"


def require_fresh(token, canonical, mirror):
    for target in (canonical, mirror):
        require(split.read_for(target, None) is None, "stable target tag already exists; inspect partial publication")
        require(read_repository(token, target.repository, release_path(target.ref.removeprefix("refs/tags/")),
                                missing_ok=True) is None,
                "stable target Release already exists; inspect partial publication")


def build_plan(admission, env, policy):
    token = env.get("GH_TOKEN", "")
    workflow, source = env["GITHUB_WORKFLOW_SHA"], admission.get("source")
    require(policy.get("schema") == 1 and text_matches(split.SHA, source), "release policy or source is invalid")
    verify_controller(token, policy, workflow)
    package, version = admission.get("package"), admission.get("version")
    require(text_matches(PACKAGE, package), "invalid admitted package ID")
    version_number(version)
    publication = policy.get("packages", {}).get(package, {})
    inventory = {row[0]: row for row in split.load_mirrors()}
    require(package in inventory and publication.get("repository") == inventory[package][2],
            "package target is outside the protected publication allowlist")
    tag = f"{package}/v{version}"
    request = publisher.Request(env["GITHUB_RUN_ID"], "1", workflow, source, "stable", (), tag)
    checks = publisher.qualify_source(request, token, separate_controller=True)
    require(checks == admission.get("checks"), "hosted checks differ from the signed exact-source admission")
    receipts = admission.get("receipts")
    require(isinstance(receipts, dict) and RECEIPTS <= receipts.keys()
            and all(text_matches(DIGEST, value) for value in receipts.values())
            and len(set(receipts.values())) == len(receipts),
            "release admission lacks independent engineering or dependency evidence")
    mirror_tag = f"v{version}"
    target = split.split_target(inventory[package], source, f"refs/tags/{mirror_tag}")
    verify_package_inputs(admission, publication, target, source, inventory[package][1])
    release = publisher.Release(tag, source, source, mirror_tag, target.repository, inventory[package][1], target.candidate)
    canonical = split.Target(package, publisher.REPOSITORY, publisher.CANONICAL_URL, f"refs/tags/{tag}", source)
    protections = (policy, canonical, target, publication)
    verify_tag_protection(token, protections)
    require_fresh(token, canonical, target)
    verify_prior_release(admission, publication, target, token)
    updates = [split.PlannedUpdate(canonical, None), split.PlannedUpdate(target, None)]
    return publisher.Plan(request, checks, updates, release), protections


def verify_tag_protection(token, protections):
    policy, canonical, mirror, publication = protections
    require_ruleset(token, canonical.repository, policy.get("canonical_rule"), canonical.ref,
                    f"refs/tags/{canonical.package}/v*")
    require_ruleset(token, mirror.repository, publication.get("rule"), mirror.ref, "refs/tags/v*")


def require_release_absence(token, repository, tag):
    # The public and get-by-tag endpoints cannot establish absence of a draft.
    for page in range(1, 11):
        entries, links = publisher.github_release_page(token, repository, page)
        require(len(entries) <= 100 and all(isinstance(item, dict) and isinstance(item.get("tag_name"), str)
                                            for item in entries),
                f"incomplete authenticated GitHub Release evidence for {repository}")
        require(all(item["tag_name"] != tag for item in entries),
                f"stable target Release or draft already exists for {repository} {tag}")
        if len(entries) < 100 and 'rel="next"' not in links:
            return
    raise FAIL(f"authenticated GitHub Release listing exceeded the verification limit for {repository}")


def apply(plan, protections, env):
    canonical_token, mirror_token = env.get("GH_TOKEN"), env.get("ANNABEL_PUBLISH_TOKEN")
    require(canonical_token and mirror_token, "autonomous Publisher environment credentials are required")
    require(sha256(plan.document()).hexdigest() == env.get("PUBLISH_PLAN_SHA"),
            "publication plan drifted after successful read-only admission")
    release = plan.release
    canonical, mirror = plan.updates
    require_release_absence(canonical_token, publisher.REPOSITORY, release.canonical_tag)
    require_release_absence(mirror_token, release.repository, release.mirror_tag)
    verify_tag_protection(canonical_token, protections)
    split.publish([canonical], canonical_token)
    verify_tag_protection(canonical_token, protections)
    publisher.verify_canonical_tag(release)
    split.publish([mirror], mirror_token)
    notes = publisher.release_notes(plan)
    for token, at_origin in ((canonical_token, True), (mirror_token, False)):
        verify_tag_protection(canonical_token, protections)
        publisher.verify_canonical_tag(release)
        publisher.verify_mirror_tag(release)
        publisher.ensure_release(release, notes, token, canonical=at_origin, allow_existing=False)
    verify_tag_protection(canonical_token, protections)
    publisher.verify_canonical_tag(release)
    publisher.verify_mirror_tag(release)


def main(args, env):
    require(args in (["plan"], ["publish"]), "usage: autonomous_package_publisher.py {plan|publish}")
    admission = verified_admission(env)
    policy = read_json((CONFIG / "policy.json").read_bytes())
    plan, protections = build_plan(admission, env, policy)
    if args == ["plan"]:
        print(sha256(plan.document()).hexdigest())
    else:
        apply(plan, protections, env)


if __name__ == "__main__":
    try:
        main(sys.argv[1:], os.environ)
    except (FAIL, OSError, subprocess.SubprocessError) as failure:
        sys.exit(str(failure))
