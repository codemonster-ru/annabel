#!/usr/bin/env python3
"""Publish one stable package from a qualified release controller."""

from hashlib import sha256
from http.client import HTTPException, HTTPSConnection
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from urllib.parse import quote

import package_publisher as publisher
import split_packages as split


CONTROL = "refs/heads/release-control"
CONFIG = Path(__file__).resolve().parents[1] / "release"
SWITCH = "ANNABEL_AUTONOMOUS_PUBLISH_ENABLED"
TAG = re.compile(r"[a-z0-9][a-z0-9-]*/" + publisher.STABLE.pattern)
MIRROR = re.compile(r"codemonster-ru/[a-z0-9][a-z0-9-]*")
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


def verified_request(env):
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
    workflow, source = env.get("GITHUB_WORKFLOW_SHA"), env.get("PUBLISH_SOURCE")
    require(not head.returncode and text_matches(split.SHA, workflow)
            and head.stdout.strip() == workflow == env.get("GITHUB_SHA"),
            "autonomous publication requires the exact controller checkout")
    run, tag = env.get("GITHUB_RUN_ID", ""), env.get("PUBLISH_TAG", "")
    require(re.fullmatch(r"[1-9][0-9]*", run) and text_matches(split.SHA, source)
            and len(tag) <= 120 and text_matches(TAG, tag) and not env.get("PUBLISH_PACKAGES"),
            "autonomous publication requires an exact source and one canonical stable tag")
    return publisher.Request(run, "1", workflow, source, "stable", (), tag)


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
    require({"update", "deletion"} <= types and ("creation" in types) == (target == "branch"),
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


def package_fingerprint(package_policy, target, request, package_path):
    manifest = subprocess.run(["git", "show", f"{request.source}:{package_path}/composer.json"],
                              capture_output=True, timeout=15, env=split.git_environment())
    require(not manifest.returncode, "release Composer manifest is unavailable")
    require(read_json(manifest.stdout).get("name") == package_policy.get("name"),
            "Composer package name is outside publication policy")
    changelog = split.git("show", f"{request.source}:{package_path}/CHANGELOG.md")
    version = request.tag.split("/v", 1)[1]
    require(not changelog.returncode and re.search(rf"^## \[{re.escape(version)}\](?:[ \t]|$)",
                                                   changelog.stdout, re.MULTILINE),
            "release version is missing from the package changelog")
    return {"manifest": sha256(manifest.stdout).hexdigest(), "archive": archive_hash(target.candidate)}


def require_release_commit(url, revision):
    require(text_matches(split.SHA, revision), "historical release revision must be an exact SHA")
    if split.git("cat-file", "-e", f"{revision}^{{commit}}").returncode:
        fetched = split.git("fetch", "--no-tags", "--no-write-fetch-head", url, revision)
        require(not fetched.returncode and not split.git("cat-file", "-e", f"{revision}^{{commit}}").returncode,
                "could not fetch the prior stable release revision")


def release_tree(revision, package_path=None):
    spec = f"{revision}:{package_path}" if package_path else f"{revision}^{{tree}}"
    resolved = split.git("rev-parse", "--verify", spec)
    tree = resolved.stdout.strip()
    require(not resolved.returncode and text_matches(split.SHA, tree), "could not read historical release tree")
    if package_path:
        kind = split.git("cat-file", "-t", tree)
        require(not kind.returncode and kind.stdout.strip() == "tree", "historical package path is not a tree")
    return tree


def require_revision_advance(url, previous, candidate, *, approved_legacy_split=False):
    require(previous != candidate, "stable publication must advance the previous package revision")
    require_release_commit(url, previous)
    ancestry = split.git("merge-base", "--is-ancestor", previous, candidate).returncode
    if ancestry == 0:
        return
    if ancestry == 1 and approved_legacy_split:
        reverse = split.git("merge-base", "--is-ancestor", candidate, previous).returncode
        if reverse == 1 and split.git("merge-base", previous, candidate).returncode == 1:
            return
    raise FAIL("stable publication source or split does not descend from the prior release")


def historical_transition(publication, version, previous, request, target, mirror_refs):
    transitions = publication.get("historical_transitions", {})
    require(isinstance(transitions, dict), "invalid historical transition policy")
    if version not in transitions:
        return None

    transition = transitions[version]
    require(isinstance(transition, dict)
            and {"previous", "source", "split", "mirror", "canonical"} <= transition.keys()
            and transition.keys() <= {"previous", "source", "split", "mirror", "canonical", "registry", "import_root"}
            and (transition["previous"], transition["source"], transition["split"])
            == (previous, request.source, target.candidate),
            "historical transition does not match the exact release revisions")
    require_release_commit(target.url, mirror_refs[1])
    require(transition["mirror"] == {"ref": f"refs/tags/v{previous}", "object": mirror_refs[0],
                                     "commit": mirror_refs[1], "tree": release_tree(mirror_refs[1])},
            "historical mirror tag or tree changed")
    return transition


def verify_historical_registry(name, document, target, registry, mirror_tree):
    require(isinstance(registry, dict) and registry.keys() == {"source", "dist", "dist_url"}
            and text_matches(split.SHA, registry["source"]) and text_matches(split.SHA, registry["dist"])
            and registry["dist_url"] == f"https://api.github.com/repos/{target.repository}/zipball/{registry['dist']}",
            "invalid historical Packagist pin")
    source, dist = document.get("source", {}), document.get("dist", {})
    require(source.get("url") == split.mirror_url(target.repository) and source.get("reference") == registry["source"]
            and dist.get("reference") == registry["dist"] and dist.get("url") == registry["dist_url"],
            f"historical Packagist source or dist changed for {name}")
    for revision in dict.fromkeys((registry["source"], registry["dist"])):
        require_release_commit(target.url, revision)
        require(release_tree(revision) == mirror_tree, f"historical Packagist and mirror trees differ for {name}")


def verify_historical_canonical(transition, canonical, request, target, package_path, approved_legacy_split):
    pin = transition["canonical"]
    if pin is None:
        require(canonical is None and approved_legacy_split and "registry" in transition,
                "first canonical release requires the exact historical major split transition")
        require_revision_advance(target.url, transition.get("import_root"), target.candidate)
        return None

    require(canonical is not None and "import_root" not in transition
            and isinstance(pin, dict) and pin.keys() == {"ref", "object", "commit", "equivalent"},
            "invalid historical canonical pin")
    tag = f"{target.package}/v{canonical}"
    raw, previous = publisher.read_canonical_tag(tag)
    require((pin["ref"], pin["object"], pin["commit"]) == (f"refs/tags/{tag}", raw, previous),
            "historical canonical tag changed")
    equivalent = pin["equivalent"]
    require_release_commit(publisher.CANONICAL_URL, previous)
    require_revision_advance(publisher.CANONICAL_URL, equivalent, request.source)
    require(release_tree(previous) == release_tree(equivalent)
            and release_tree(previous, package_path) == transition["mirror"]["tree"],
            "historical canonical and published package trees differ")
    return previous


def verify_prior_release(request, publication, target, token, package_path):
    version = request.tag.split("/v", 1)[1]
    previous = latest_stable_tag(target.url, "")
    canonical = latest_stable_tag(publisher.CANONICAL_URL, f"{target.package}/")
    old, new = version_number(previous), version_number(version)
    require(canonical is None or version_number(canonical) == old,
            "canonical and mirror prior stable versions differ")
    require(new > old, "release version must advance the previous stable version")
    if new[0] != old[0]:
        require(publication.get("major_releases", {}).get(version) == request.source,
                "release requires an explicitly authorized major version and source")
    mirror_refs = publisher.read_tag(target.url, f"v{previous}")
    prior_split = mirror_refs[1]
    historical = historical_transition(publication, version, previous, request, target, mirror_refs)
    if publication.get("channel") == "packagist":
        name = publication["name"]
        versions = registry_versions(name)
        require(max(versions, key=version_number, default=None) == previous,
                "Packagist latest stable version differs from the mirror")
        if historical is not None and "registry" in historical:
            verify_historical_registry(name, versions[previous], target, historical["registry"],
                                       historical["mirror"]["tree"])
        else:
            verify_registry_ref(name, versions[previous], target.repository, prior_split)
    else:
        require(publication.get("channel") == "github", "unsupported package publication channel")
        require(historical is None or "registry" not in historical, "GitHub release cannot use a Packagist pin")
        previous_release = read_repository(token, target.repository, release_path(f"v{previous}"))
        publisher.verify_release_document(previous_release, target.repository, f"v{previous}")
    legacy_transition = {"version": version, "source": request.source, "previous_split": prior_split,
                         "split": target.candidate}
    approved_legacy_split = new[0] != old[0] and publication.get("legacy_split_transition") == legacy_transition
    if historical is not None:
        prior_source = verify_historical_canonical(historical, canonical, request, target, package_path,
                                                  approved_legacy_split)
        require_revision_advance(target.url, prior_split, target.candidate,
                                 approved_legacy_split=historical["canonical"] is None and approved_legacy_split)
        # Each pin has been compared with the current release evidence. Include
        # that record in the plan digest so Apply must verify the same transition.
        return {"version": previous, "canonical": prior_source, "split": prior_split, "historical": historical}

    require(canonical is not None or approved_legacy_split, "previous canonical stable tag is missing")
    require_revision_advance(target.url, prior_split, target.candidate, approved_legacy_split=approved_legacy_split)
    prior_source = None
    if canonical is not None:
        _, prior_source = publisher.read_canonical_tag(f"{target.package}/v{canonical}")
        require_revision_advance(publisher.CANONICAL_URL, prior_source, request.source)
    return {"version": previous, "canonical": prior_source, "split": prior_split}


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


def build_plan(request, token, policy):
    require(policy.get("schema") == 1, "unsupported release policy")
    verify_controller(token, policy, request.workflow)
    package, mirror_tag = request.tag.split("/")
    publication = policy.get("packages", {}).get(package, {})
    inventory = {row[0]: row for row in split.load_mirrors()}
    require(package in inventory and text_matches(MIRROR, publication.get("repository"))
            and publication["repository"] == inventory[package][2],
            "package target is outside the protected publication allowlist")
    checks = publisher.qualify_source(request, token, separate_controller=True)
    source = request.source
    target = split.split_target(inventory[package], source, f"refs/tags/{mirror_tag}")
    path = inventory[package][1]
    release = publisher.Release(request.tag, source, source, mirror_tag, target.repository, path, target.candidate)
    canonical = split.Target(package, publisher.REPOSITORY, publisher.CANONICAL_URL, f"refs/tags/{request.tag}", source)
    protections = (policy, canonical, target, publication)
    verify_tag_protection(token, protections)
    require_fresh(token, canonical, target)
    previous = verify_prior_release(request, publication, target, token, path)
    fingerprints = package_fingerprint(publication, target, request, path)
    updates = [split.PlannedUpdate(canonical, None), split.PlannedUpdate(target, None)]
    plan = publisher.Plan(request, checks, updates, release)
    evidence = json.dumps({"previous": previous, "fingerprints": fingerprints}, sort_keys=True).encode()
    return plan, protections, sha256(plan.document() + evidence).hexdigest()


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


def verify_before_publish(plan, protections, digest, env):
    canonical_token, mirror_token = env.get("GH_TOKEN"), env.get("ANNABEL_MIRROR_TOKEN")
    require(canonical_token and mirror_token, "autonomous Publisher environment credentials are required")
    require(digest == env.get("PUBLISH_PLAN_SHA"), "publication evidence changed after the read-only plan")
    release = plan.release
    require(release.repository == f"codemonster-ru/{env.get('PUBLISH_MIRROR', '')}",
            "App token target differs from the release plan")
    scope = publisher.github_read(mirror_token, "/installation/repositories?per_page=2")
    repositories = scope.get("repositories", [])
    require(scope.get("total_count") == 1 and len(repositories) == 1
            and repositories[0].get("full_name") == release.repository,
            "App installation token must grant access to exactly the planned mirror")
    require_release_absence(canonical_token, publisher.REPOSITORY, release.canonical_tag)
    require_release_absence(mirror_token, release.repository, release.mirror_tag)
    verify_tag_protection(canonical_token, protections)
    return canonical_token, mirror_token


def apply(plan, protections, digest, env):
    canonical_token, mirror_token = verify_before_publish(plan, protections, digest, env)
    release = plan.release
    canonical, mirror = plan.updates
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
    require(args in (["plan"], ["verify"], ["publish"]),
            "usage: autonomous_package_publisher.py {plan|verify|publish}")
    diagnose_only = env.get("PUBLISH_DIAGNOSE_ONLY")
    expected = {"verify": "true", "publish": "false"}.get(args[0])
    require(diagnose_only in ("true", "false") and (expected is None or diagnose_only == expected),
            "Publisher command does not match the dispatch diagnostic mode")
    request = verified_request(env)
    policy = read_json((CONFIG / "policy.json").read_bytes())
    plan, protections, digest = build_plan(request, env.get("GH_TOKEN", ""), policy)
    if args == ["plan"]:
        print(json.dumps({"sha256": digest, "mirror": plan.release.repository.split("/", 1)[1],
                          "source": request.source, "package_path": plan.release.package_path,
                          "version": plan.release.mirror_tag[1:]}))
    elif args == ["verify"]:
        verify_before_publish(plan, protections, digest, env)
        print("Autonomous Publisher pre-write verification passed without creating tags or Releases.")
    else:
        apply(plan, protections, digest, env)


if __name__ == "__main__":
    try:
        main(sys.argv[1:], os.environ)
    except (FAIL, OSError, subprocess.SubprocessError) as failure:
        sys.exit(str(failure))
