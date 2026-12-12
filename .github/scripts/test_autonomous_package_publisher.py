#!/usr/bin/env python3
"""Exercise GitHub App publication controls against synthetic local mirrors."""

from dataclasses import replace
import json
import os
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import call, patch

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
        self.prior_source = self.git("rev-parse", "HEAD")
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
        self.mock(publisher, "github_read_public", self.reject_anonymous_api)
        self.mock(publisher, "github_release_page", self.release_page)
        self.mock(split, "load_mirrors", lambda: [self.inventory])
        self.mock(split, "mirror_url", lambda repository: self.mirror if repository == self.repository else
                  f"https://github.com/{repository}.git")
        self.mock(autonomous, "registry_versions", self.registry)
        self.target = split.split_target(self.inventory, self.source, "refs/tags/v1.0.1")
        self.prior_split = split.split_target(self.inventory, self.prior_source, "refs/tags/v1.0.0").candidate
        self.git("push", "--quiet", self.mirror, f"{self.prior_split}:refs/tags/v1.0.0")
        self.git("push", "--quiet", self.canonical, f"{self.prior_source}:refs/tags/fixture/v1.0.0")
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
        return self.read_repository_evidence(path, missing_ok=missing_ok)

    def reject_anonymous_api(self, path, **kwargs):
        self.fail(f"Unexpected anonymous GitHub read: {path}")

    def read_repository_evidence(self, path, *, missing_ok=False):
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

    def test_reads_framework_ruleset_and_release_with_the_workflow_token(self):
        token = self.env["GH_TOKEN"]
        mirror = "codemonster-ru/annabel-framework"
        ruleset = {"id": 29285108}
        with patch.object(publisher, "github_read", side_effect=[ruleset, None]) as read:
            self.assertEqual(autonomous.read_repository(token, mirror, "rulesets/29285108"), ruleset)
            self.assertIsNone(autonomous.read_repository(token, mirror, "releases/tags/v2.0.0", missing_ok=True))
        self.assertEqual(read.call_args_list, [
            call(token, f"/repos/{mirror}/rulesets/29285108", missing_ok=False),
            call(token, f"/repos/{mirror}/releases/tags/v2.0.0", missing_ok=True),
        ])

    def test_rejects_mirror_ruleset_denial_before_publication(self):
        _, _, digest = self.plan()
        env = {**self.env, "PUBLISH_PLAN_SHA": digest, "PUBLISH_DIAGNOSE_ONLY": "false"}
        (self.root / "policy.json").write_text(json.dumps(self.policy))
        mirror_ruleset = f"/repos/{self.repository}/rulesets/89"

        def read_with_mirror_denial(token, path, *, missing_ok=False):
            if path == mirror_ruleset:
                self.assertEqual(token, self.env["GH_TOKEN"])
                raise split.SplitFailure("GitHub evidence check denied with HTTP 403")
            return self.read_api(token, path, missing_ok=missing_ok)

        with (
            patch.object(autonomous, "CONFIG", self.root),
            patch.object(publisher, "github_read", side_effect=read_with_mirror_denial),
            patch.object(split, "publish") as publish,
            patch.object(publisher, "ensure_release") as create_release,
        ):
            with self.assertRaisesRegex(split.SplitFailure, "HTTP 403"):
                autonomous.main(["publish"], env)
        publish.assert_not_called()
        create_release.assert_not_called()
        self.assert_no_stable_writes()

    def test_creates_only_two_tags_after_verified_plan(self):
        plan, controls, digest = self.plan()
        env = {**self.env, "PUBLISH_PLAN_SHA": digest}
        with (
            patch.object(publisher, "ensure_release") as release,
            patch.object(split, "publish", wraps=split.publish) as publish,
        ):
            autonomous.apply(plan, controls, digest, env)
        tokens = [self.env["GH_TOKEN"], self.env["ANNABEL_MIRROR_TOKEN"]]
        self.assertEqual([item.args[1] for item in publish.call_args_list], tokens)
        self.assertEqual([item.args[2] for item in release.call_args_list], tokens)
        self.assertTrue(all(not call.kwargs["allow_existing"] for call in release.call_args_list))
        self.assertIn(f"{self.source}\trefs/tags/fixture/v1.0.1", self.git("ls-remote", self.canonical))
        self.assertEqual(self.git("ls-remote", self.mirror, "refs/tags/v1.0.1"),
                         f"{self.target.candidate}\trefs/tags/v1.0.1")
        self.assertEqual(self.git("ls-remote", self.mirror, "refs/heads/*"), "")
        with self.assertRaisesRegex(split.SplitFailure, "already exists"):
            self.plan()

    def test_diagnostic_runs_all_prewrite_reads_without_writing_tags_or_releases(self):
        _, _, digest = self.plan()
        env = {**self.env, "PUBLISH_PLAN_SHA": digest, "PUBLISH_DIAGNOSE_ONLY": "true"}
        (self.root / "policy.json").write_text(json.dumps(self.policy))
        with (
            patch.object(autonomous, "CONFIG", self.root),
            patch.object(publisher, "github_release_page", wraps=self.release_page) as release_pages,
            patch.object(autonomous, "verify_tag_protection", wraps=autonomous.verify_tag_protection) as protection,
            patch.object(split, "publish") as publish,
            patch.object(publisher, "ensure_release") as create_release,
            patch("builtins.print") as print_result,
        ):
            autonomous.main(["verify"], env)
        self.assertEqual([publisher.REPOSITORY, self.repository], [call.args[1] for call in release_pages.call_args_list])
        self.assertEqual(2, protection.call_count)
        publish.assert_not_called()
        create_release.assert_not_called()
        print_result.assert_called_once_with("Autonomous Publisher pre-write verification passed without creating tags or Releases.")
        self.assert_no_stable_writes()

    def test_rejects_commands_that_conflict_with_diagnostic_dispatch(self):
        for command, selected in (("publish", "true"), ("verify", "false"), ("publish", ""), ("plan", "unexpected")):
            with self.subTest(command=command, selection=selected), patch.object(autonomous, "build_plan") as plan:
                with self.assertRaisesRegex(split.SplitFailure, "does not match the dispatch diagnostic mode"):
                    autonomous.main([command], {**self.env, "PUBLISH_DIAGNOSE_ONLY": selected})
                plan.assert_not_called()
        self.assert_no_stable_writes()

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

    def historical_transition(self, version="1.0.1", *, first_canonical=False):
        publication = self.policy["packages"]["fixture"]
        self.env["PUBLISH_TAG"] = f"fixture/v{version}"
        if version == "2.0.0":
            publication["major_releases"][version] = self.source

        mirror_tree = self.git("rev-parse", f"{self.prior_split}^{{tree}}")
        if first_canonical:
            prior = self.git("commit-tree", mirror_tree, "-m", "Standalone historical mirror release")
            self.prepare_legacy_transition(prior)
            self.git("tag", "-a", "v1.0.0", prior, "-m", "Historical mirror release")
            self.git("push", "--quiet", "--force", self.mirror, "refs/tags/v1.0.0")
            self.git("push", "--quiet", self.canonical, ":refs/tags/fixture/v1.0.0")
        else:
            canonical_tree = self.git("rev-parse", f"{self.prior_source}^{{tree}}")
            archived = self.git("commit-tree", canonical_tree, "-m", "Archived historical canonical release")
            self.git("push", "--quiet", "--force", self.canonical, f"{archived}:refs/tags/fixture/v1.0.0")
        raw, commit = publisher.read_tag(self.mirror, "v1.0.0")
        historical = {
            "previous": "1.0.0", "source": self.source, "split": self.target.candidate,
            "mirror": {"ref": "refs/tags/v1.0.0", "object": raw, "commit": commit, "tree": mirror_tree},
            "canonical": None if first_canonical else {
                "ref": "refs/tags/fixture/v1.0.0", "object": archived, "commit": archived,
                "equivalent": self.prior_source,
            },
        }
        publication["historical_transitions"] = {version: historical}
        if first_canonical:
            historical["import_root"] = self.git("rev-list", "--max-parents=0", self.target.candidate)
        return historical

    def historical_registry(self, historical, revision=None):
        tree = historical["mirror"]["tree"]
        registry_commit = revision or self.git("commit-tree", tree, "-m", "Archived Packagist release")
        self.git("push", "--quiet", self.mirror, f"{registry_commit}:refs/heads/archive-{registry_commit}")
        url = f"https://api.github.com/repos/{self.repository}/zipball/{registry_commit}"
        historical["registry"] = {"source": registry_commit, "dist": registry_commit, "dist_url": url}
        entry = {"source": {"url": self.mirror, "reference": registry_commit},
                 "dist": {"url": url, "reference": registry_commit}}
        self.mock(autonomous, "registry_versions", lambda name: {"1.0.0": entry})
        return entry

    def historical_predecessor(self, publication=None):
        request = autonomous.verified_request(self.env)
        if publication is None:
            publication = self.policy["packages"]["fixture"]
        return autonomous.verify_prior_release(request, publication, self.target, self.env["GH_TOKEN"],
                                             self.inventory[1])

    def test_patch_uses_pinned_canonical_ancestor_and_records_evidence(self):
        historical = self.historical_transition()
        with self.assertRaisesRegex(split.SplitFailure, "does not descend"):
            self.historical_predecessor({"name": self.repository, "channel": "packagist"})
        result = self.historical_predecessor()
        self.assertEqual(historical, result["historical"])
        self.assertEqual(historical["canonical"]["commit"], result["canonical"])
        self.assertEqual("v1.0.1", self.plan()[0].release.mirror_tag)

    def test_major_uses_pinned_canonical_ancestor_and_retains_major_authorization(self):
        historical = self.historical_transition("2.0.0")
        self.assertEqual(historical, self.historical_predecessor()["historical"])
        self.policy["packages"]["fixture"]["major_releases"].clear()
        with self.assertRaisesRegex(split.SplitFailure, "explicitly authorized major"):
            self.historical_predecessor()

    def test_historical_github_only_package_still_requires_a_stable_release(self):
        self.historical_transition("2.0.0")
        self.policy["packages"]["fixture"]["channel"] = "github"
        previous = {"tag_name": "v1.0.0", "draft": False, "prerelease": False}
        with patch.object(autonomous, "read_repository", return_value=previous) as read:
            self.historical_predecessor()
            read.assert_called_once_with(self.env["GH_TOKEN"], self.repository, "releases/tags/v1.0.0")
            previous["draft"] = True
            with self.assertRaisesRegex(split.SplitFailure, "Release is incompatible"):
                self.historical_predecessor()

    def test_historical_packagist_refs_require_the_exact_mirror_url_and_tree(self):
        historical = self.historical_transition("2.0.0")
        entry = self.historical_registry(historical)
        self.assertEqual(historical, self.historical_predecessor()["historical"])
        for document, field, invalid in ((entry["source"], "url", "https://example.test/other.git"),
                                         (entry["source"], "reference", self.prior_split),
                                         (entry["dist"], "reference", self.prior_split),
                                         (entry["dist"], "url", "https://example.test/package.zip")):
            with self.subTest(field=field, invalid=invalid), patch.dict(document, {field: invalid}):
                with self.assertRaisesRegex(split.SplitFailure, "Packagist source or dist changed"):
                    self.historical_predecessor()
        self.historical_registry(historical, self.target.candidate)
        with self.assertRaisesRegex(split.SplitFailure, "Packagist and mirror trees differ"):
            self.historical_predecessor()

    def test_first_canonical_release_requires_exact_import_and_annotated_mirror_refs(self):
        historical = self.historical_transition("2.0.0", first_canonical=True)
        self.historical_registry(historical)
        self.assertNotEqual(historical["mirror"]["object"], historical["mirror"]["commit"])
        self.assertEqual("v2.0.0", self.plan()[0].release.mirror_tag)
        with patch.dict(historical["mirror"], {"object": historical["mirror"]["commit"]}):
            with self.assertRaisesRegex(split.SplitFailure, "mirror tag or tree changed"):
                self.historical_predecessor()
        for revision, failure in ((self.target.candidate, "must advance"),
                                  (self.prior_split, "does not descend"),
                                  ("a" * 40, "could not fetch"),
                                  ("HEAD", "must be an exact SHA")):
            with self.subTest(revision=revision), patch.dict(historical, {"import_root": revision}):
                with self.assertRaisesRegex(split.SplitFailure, failure):
                    self.historical_predecessor()
        publication = self.policy["packages"]["fixture"]
        with patch.dict(publication, {"legacy_split_transition": {}}):
            with self.assertRaisesRegex(split.SplitFailure, "exact historical major split transition"):
                self.historical_predecessor()
        self.git("push", "--quiet", self.canonical, f"{self.prior_source}:refs/tags/fixture/v1.0.0")
        with self.assertRaisesRegex(split.SplitFailure, "exact historical major split transition"):
            self.historical_predecessor()
        self.assert_no_stable_writes()

    def test_selected_historical_transition_does_not_fall_back_on_pin_drift(self):
        historical = self.historical_transition()
        for key, invalid in (("previous", "1.0.1"), ("source", "a" * 40), ("split", "b" * 40)):
            with self.subTest(key=key), patch.dict(historical, {key: invalid}):
                with self.assertRaisesRegex(split.SplitFailure, "exact release revisions"):
                    self.historical_predecessor()
        with patch.dict(historical["canonical"], {"object": self.prior_source}):
            with self.assertRaisesRegex(split.SplitFailure, "canonical tag changed"):
                self.historical_predecessor()
        with patch.dict(historical["canonical"], {"equivalent": self.source}):
            with self.assertRaisesRegex(split.SplitFailure, "must advance"):
                self.historical_predecessor()
        with patch.dict(historical["mirror"], {"tree": "a" * 40}):
            with self.assertRaisesRegex(split.SplitFailure, "mirror tag or tree changed"):
                self.historical_predecessor()

    def test_historical_policy_is_inactive_on_a_subsequent_release(self):
        self.historical_transition()
        self.git("push", "--quiet", self.canonical, f"{self.source}:refs/tags/fixture/v1.0.1")
        self.git("push", "--quiet", self.mirror, f"{self.target.candidate}:refs/tags/v1.0.1")
        qualified = autonomous.verified_request(self.env)
        (Path(self.inventory[1]) / "CHANGELOG.md").write_text("## [1.0.2]\n")
        self.git("commit", "--quiet", "-am", "Prepare a subsequent synthetic release")
        later_source = self.git("rev-parse", "HEAD")
        later_target = split.split_target(self.inventory, later_source, "refs/tags/v1.0.2")
        request = replace(qualified, source=later_source, tag="fixture/v1.0.2")
        self.mock(autonomous, "registry_versions", lambda name: {
            "1.0.1": {"source": {"url": self.mirror, "reference": self.target.candidate},
                      "dist": {"reference": self.target.candidate}},
        })
        result = autonomous.verify_prior_release(request, self.policy["packages"]["fixture"], later_target,
                                                self.env["GH_TOKEN"], self.inventory[1])
        self.assertEqual({"version": "1.0.1", "canonical": self.source, "split": self.target.candidate}, result)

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
