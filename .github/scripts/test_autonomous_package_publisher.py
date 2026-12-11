#!/usr/bin/env python3
"""Exercise GitHub App publication controls against synthetic local mirrors."""

import os
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch

import autonomous_package_publisher as autonomous
import package_publisher as publisher
import split_packages as split


class AutonomousPublisherTest(unittest.TestCase):
    def setUp(self):
        temporary = TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.addCleanup(os.chdir, Path.cwd())
        os.chdir(self.root)
        self.git("init", "--quiet", "--initial-branch=main", "source")
        os.chdir("source")
        self.git("config", "user.name", "Autonomous fixture")
        self.git("config", "user.email", "fixture@example.test")
        directory = Path("packages/fixture")
        directory.mkdir(parents=True)
        self.manifest = b'{"name":"codemonster-ru/fixture","require":{"codemonster-ru/annabel":"^2.0"}}\r\n'
        (directory / "composer.json").write_bytes(self.manifest)
        self.git("add", ".")
        self.git("commit", "--quiet", "-m", "Add synthetic package")
        prior_source = self.git("rev-parse", "HEAD")
        (directory / "CHANGELOG.md").write_text("## [2.0.0]\n\nFixture major\n\n## [1.0.1]\n\nFixture release notes\n")
        self.git("add", ".")
        self.git("commit", "--quiet", "-m", "Prepare synthetic package release")
        self.source = self.git("rev-parse", "HEAD")
        self.canonical = str(self.root / "canonical.git")
        self.mirror = str(self.root / "mirror.git")
        self.git("clone", "--quiet", "--bare", ".", self.canonical)
        self.git("init", "--quiet", "--bare", self.mirror)
        self.git("switch", "--quiet", "-c", "release-control")
        self.git("commit", "--quiet", "--allow-empty", "-m", "Pin fixture controller")
        self.controller = self.git("rev-parse", "HEAD")
        self.env = {
            "GITHUB_REPOSITORY": publisher.REPOSITORY,
            "GITHUB_EVENT_NAME": "workflow_dispatch",
            "GITHUB_REF": autonomous.CONTROL,
            "GITHUB_REF_PROTECTED": "true",
            "GITHUB_WORKFLOW_REF": f"{publisher.REPOSITORY}/{publisher.PUBLISHER}@{autonomous.CONTROL}",
            "GITHUB_RUN_ATTEMPT": "1",
            "GITHUB_WORKFLOW_SHA": self.controller,
            "GITHUB_SHA": self.controller,
            "GITHUB_RUN_ID": "42",
            "PUBLISH_MODE": "autonomous",
            "PUBLISH_SOURCE": self.source,
            "PUBLISH_TAG": "fixture/v1.0.1",
            "PUBLISH_MIRROR": "fixture",
            autonomous.SWITCH: "true",
            "GH_TOKEN": "synthetic-origin-token",
            "ANNABEL_MIRROR_TOKEN": "synthetic-mirror-token",
        }
        self.repository = "codemonster-ru/fixture"
        self.inventory = ("fixture", str(directory), self.repository)
        self.revision = "fixture ruleset revision"
        self.policy = {
            "schema": 1,
            "controller_rule": {"id": 87, "updated_at": self.revision},
            "canonical_rule": {"id": 88, "updated_at": self.revision},
            "packages": {"fixture": {"repository": self.repository, "name": self.repository, "channel": "packagist",
                                     "rule": {"id": 89, "updated_at": self.revision}, "major_releases": {}}},
        }
        self.rule_revision = self.revision
        self.canonical_rule_scope = "refs/tags/fixture/v*"
        self.mock(publisher, "CANONICAL_URL", self.canonical)
        self.mock(publisher, "github_read", self.read_api)
        self.mock(publisher, "github_read_public", self.read_api_public)
        self.mock(publisher, "github_release_page", self.release_page)
        self.mock(split, "load_mirrors", lambda: [self.inventory])
        self.mock(split, "mirror_url", lambda repository: self.mirror if repository == self.repository else
                  f"https://github.com/{repository}.git")
        self.mock(autonomous, "registry_versions", self.registry)
        self.target = split.split_target(self.inventory, self.source, "refs/tags/v1.0.1")
        self.prior_split = split.split_target(self.inventory, prior_source, "refs/tags/v1.0.0").candidate
        self.git("push", "--quiet", self.mirror, f"{self.prior_split}:refs/tags/v1.0.0")
        self.git("push", "--quiet", self.canonical, f"{prior_source}:refs/tags/fixture/v1.0.0")
        self.token_inventory = {"total_count": 1, "repositories": [{"full_name": self.repository}]}

    def mock(self, module, name, value):
        patcher = patch.object(module, name, value)
        patcher.start()
        self.addCleanup(patcher.stop)

    def git(self, *args):
        return subprocess.check_output(["git", *args], text=True, stderr=subprocess.STDOUT).strip()

    def read_api(self, token, path, *, missing_ok=False):
        if path == "/installation/repositories?per_page=2":
            self.assertEqual(token, self.env["ANNABEL_MIRROR_TOKEN"])
            return self.token_inventory
        self.assertEqual(token, self.env["GH_TOKEN"])
        if "/branches/" in path:
            revision = self.controller if path.endswith("release-control") else self.source
            return {"protected": True, "commit": {"sha": revision}}
        if "/attempts/" in path:
            return {"jobs": [{"head_sha": self.source, "conclusion": "success",
                              "steps": [{"name": "Qualify mirror subtrees", "conclusion": "success"}]}]}
        for index, name in enumerate(publisher.CHECKS, start=1):
            if f"/workflows/{name}/runs?" in path:
                return {"workflow_runs": [{"id": index, "run_attempt": 1, "status": "completed",
                                           "conclusion": "success", "head_sha": self.source, "head_branch": "main",
                                           "event": "push", "repository": {"full_name": publisher.REPOSITORY},
                                           "head_repository": {"full_name": publisher.REPOSITORY},
                                           "path": f".github/workflows/{name}"}]}
        return self.read_api_public(path, missing_ok=missing_ok)

    def read_api_public(self, path, *, missing_ok=False):
        if "/releases/tags/" in path and missing_ok:
            return None
        self.assertIn("/rulesets/", path)
        repository, identifier = path.removeprefix("/repos/").split("/rulesets/")
        target, scope = {
            "87": ("branch", autonomous.CONTROL),
            "88": ("tag", self.canonical_rule_scope),
            "89": ("tag", "refs/tags/v*"),
        }[identifier]
        return {"id": int(identifier), "source": repository, "source_type": "Repository", "target": target,
                "updated_at": self.rule_revision, "enforcement": "active",
                "conditions": {"ref_name": {"include": [scope], "exclude": []}},
                "rules": [{"type": kind} for kind in ("update", "deletion", "creation")
                          if kind != "creation" or target == "branch"]}

    def release_page(self, token, repository, page):
        expected = "GH_TOKEN" if repository == publisher.REPOSITORY else "ANNABEL_MIRROR_TOKEN"
        self.assertEqual(self.env[expected], token)
        self.assertEqual(1, page)
        return [], ""

    def registry(self, name):
        self.assertEqual(name, self.repository)
        return {"1.0.0": {"source": {"url": self.mirror, "reference": self.prior_split},
                          "dist": {"reference": self.prior_split}}}

    def plan(self):
        return autonomous.build_plan(autonomous.verified_request(self.env), self.env["GH_TOKEN"], self.policy)

    def assert_no_stable_writes(self):
        tag = self.env["PUBLISH_TAG"]
        self.assertEqual(self.git("ls-remote", self.canonical, f"refs/tags/{tag}"), "")
        self.assertEqual(self.git("ls-remote", self.mirror, f"refs/tags/{tag.split('/')[1]}"), "")

    def test_creates_only_two_tags_after_verified_plan(self):
        plan, controls, digest = self.plan()
        env = {**self.env, "PUBLISH_PLAN_SHA": digest}
        with patch.object(publisher, "ensure_release") as release:
            autonomous.apply(plan, controls, digest, env)
        self.assertEqual(len(release.call_args_list), 2)
        self.assertTrue(all(not call.kwargs["allow_existing"] for call in release.call_args_list))
        self.assertIn(f"{self.source}\trefs/tags/fixture/v1.0.1", self.git("ls-remote", self.canonical))
        self.assertEqual(self.git("ls-remote", self.mirror, "refs/tags/v1.0.1"),
                         f"{self.target.candidate}\trefs/tags/v1.0.1")
        self.assertEqual(self.git("ls-remote", self.mirror, "refs/heads/*"), "")
        with self.assertRaisesRegex(split.SplitFailure, "already exists"):
            self.plan()

    def test_stops_before_writing_on_rule_and_artifact_drift(self):
        self.rule_revision = "unverified revision"
        with self.assertRaisesRegex(split.SplitFailure, "scope or revision changed"):
            self.plan()
        self.rule_revision = self.revision
        self.canonical_rule_scope = "refs/tags/fixture/v1.0.1"
        with self.assertRaisesRegex(split.SplitFailure, "scope or revision changed"):
            self.plan()
        self.canonical_rule_scope = "refs/tags/fixture/v*"
        _, _, digest = self.plan()
        with patch.object(autonomous, "archive_hash", return_value="a" * 64):
            plan, controls, rebuilt = self.plan()
        self.assertNotEqual(digest, rebuilt)
        with self.assertRaisesRegex(split.SplitFailure, "changed after the read-only plan"):
            autonomous.apply(plan, controls, rebuilt, {**self.env, "PUBLISH_PLAN_SHA": digest})
        self.assert_no_stable_writes()

    def test_rejects_empty_wrong_and_broad_app_token_scope(self):
        plan, controls, digest = self.plan()
        env = {**self.env, "PUBLISH_PLAN_SHA": digest}
        other = {"full_name": "codemonster-ru/unselected"}
        expected = {"full_name": self.repository}
        for repositories in ([], [other], [expected, other]):
            self.token_inventory = {"total_count": len(repositories), "repositories": repositories}
            with self.subTest(repositories=repositories):
                with self.assertRaisesRegex(split.SplitFailure, "exactly the planned mirror"):
                    autonomous.apply(plan, controls, digest, env)
        with self.assertRaisesRegex(split.SplitFailure, "target differs"):
            autonomous.apply(plan, controls, digest, {**env, "PUBLISH_MIRROR": "unselected"})
        self.assert_no_stable_writes()

    def test_app_token_does_not_inherit_into_read_only_git(self):
        with patch.dict(os.environ, {"ANNABEL_MIRROR_TOKEN": "synthetic-secret"}):
            self.assertNotIn("ANNABEL_MIRROR_TOKEN", split.git_environment())

    def test_authentication_sees_hidden_drafts_before_either_write(self):
        plan, controls, digest = self.plan()
        env = {**self.env, "PUBLISH_PLAN_SHA": digest}
        hidden = {publisher.REPOSITORY: plan.release.canonical_tag, self.repository: plan.release.mirror_tag}
        for origin, tag in hidden.items():
            def page_with_draft(token, repository, page):
                self.release_page(token, repository, 1)
                if repository != origin:
                    return [], ""
                if page == 1:
                    return [], '<fixture?page=2>; rel="next"'
                return [{"tag_name": tag, "draft": True}], ""

            with self.subTest(repository=origin), patch.object(publisher, "github_release_page", page_with_draft):
                with patch.object(split, "publish") as publish:
                    with self.assertRaisesRegex(split.SplitFailure, "Release or draft already exists"):
                        autonomous.apply(plan, controls, digest, env)
                    publish.assert_not_called()

    def test_authenticated_listing_requires_complete_evidence(self):
        next_page = '<fixture>; rel="next"'
        with patch.object(publisher, "github_release_page", return_value=([], next_page)) as pages:
            with self.assertRaisesRegex(split.SplitFailure, "listing exceeded the verification limit"):
                autonomous.require_release_absence("synthetic", self.repository, "v1.0.1")
            self.assertEqual(10, pages.call_count)

    def test_major_missing_changelog_and_canonical_baseline_each_stop(self):
        self.env["PUBLISH_TAG"] = "fixture/v2.0.0"
        with self.assertRaisesRegex(split.SplitFailure, "explicitly authorized major"):
            self.plan()
        self.env["PUBLISH_TAG"] = "fixture/v1.0.2"
        with self.assertRaisesRegex(split.SplitFailure, "missing from the package changelog"):
            self.plan()
        self.env["PUBLISH_TAG"] = "fixture/v1.0.1"
        self.git("push", "--quiet", self.canonical, ":refs/tags/fixture/v1.0.0")
        with self.assertRaisesRegex(split.SplitFailure, "canonical stable tag is missing"):
            self.plan()
        self.assert_no_stable_writes()

    def test_rejects_republication_of_equal_or_older_package_revision(self):
        descendant = self.git("commit-tree", self.target.tree, "-p", self.target.candidate, "-m", "Newer synthetic split")
        for previous, error in ((self.target.candidate, "must advance"), (descendant, "does not descend")):
            with self.subTest(previous=previous):
                self.prepare_legacy_transition(previous)
                with self.assertRaisesRegex(split.SplitFailure, error):
                    self.plan()
        self.assert_no_stable_writes()

    def prepare_legacy_transition(self, previous):
        self.prior_split = previous
        version = "2.0.0"
        self.env["PUBLISH_TAG"] = f"fixture/v{version}"
        publication = self.policy["packages"]["fixture"]
        publication["major_releases"] = {version: self.source}
        publication["legacy_split_transition"] = {"version": version, "source": self.source, "previous_split": previous,
                                                  "split": self.target.candidate}
        self.git("push", "--quiet", "--force", self.mirror, f"{previous}:refs/tags/v1.0.0")
        return publication

    def test_unrelated_legacy_split_requires_the_exact_major_transition(self):
        related = self.git("commit-tree", self.target.tree, "-p", self.prior_split, "-m", "Related divergent split")
        previous = self.git("commit-tree", self.target.tree, "-m", "Unrelated synthetic prior release")
        publication = self.prepare_legacy_transition(previous)
        prior_canonical = publisher.read_canonical_tag("fixture/v1.0.0")[0]
        self.git("push", "--quiet", self.canonical, ":refs/tags/fixture/v1.0.0")
        plan, _, _ = self.plan()
        self.git("push", "--quiet", self.canonical, f"{prior_canonical}:refs/tags/fixture/v1.0.0")
        self.assertEqual("v2.0.0", plan.release.mirror_tag)
        publication["legacy_split_transition"]["split"] = "a" * 40
        with self.assertRaisesRegex(split.SplitFailure, "does not descend"):
            self.plan()
        self.prepare_legacy_transition(related)
        with self.assertRaisesRegex(split.SplitFailure, "does not descend"):
            self.plan()
        self.assert_no_stable_writes()

    def test_request_is_bound_to_exact_protected_controller_and_stable_target(self):
        self.assertEqual(self.source, autonomous.verified_request(self.env).source)
        for key, value in (("GITHUB_RUN_ATTEMPT", "2"), ("GITHUB_REF_PROTECTED", "false"),
                           ("GITHUB_REF", "refs/heads/main"), (autonomous.SWITCH, "false"),
                           ("GITHUB_SHA", self.source), ("PUBLISH_SOURCE", "main"),
                           ("PUBLISH_TAG", "fixture/v1.0.1-beta"), ("PUBLISH_PACKAGES", "fixture,sibling")):
            with self.subTest(key=key, value=value), self.assertRaises(split.SplitFailure):
                autonomous.verified_request({**self.env, key: value})
        self.policy["packages"]["fixture"]["repository"] = "codemonster-ru/unselected"
        with self.assertRaisesRegex(split.SplitFailure, "protected publication allowlist"):
            self.plan()


if __name__ == "__main__":
    unittest.main(verbosity=2)
