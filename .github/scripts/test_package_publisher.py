#!/usr/bin/env python3
"""Exercise the publication contract against isolated bare Git repositories."""

from __future__ import annotations

from dataclasses import replace
from hashlib import sha256
import os
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import Mock, call, patch

import package_publisher as publisher
import split_packages as split


class PackagePublisherTest(unittest.TestCase):
    def setUp(self):
        directory = TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        cwd = os.getcwd()
        self.addCleanup(os.chdir, cwd)
        source = self.root / "source"
        self.git("init", "--quiet", "--initial-branch=main", str(source))
        os.chdir(source)
        self.git("config", "user.name", "Publisher fixture")
        self.git("config", "user.email", "publisher@example.test")
        self.inventory = self.root / "mirrors.tsv"
        self.inventory.write_text(
            "alpha\tpackages/alpha\tcodemonster-ru/fixture-alpha\n"
            "beta\tpackages/beta\tcodemonster-ru/fixture-beta\n",
        )
        self.mirrors = {}
        for package in ("alpha", "beta"):
            package_dir = Path("packages", package)
            package_dir.mkdir(parents=True)
            package_dir.joinpath("composer.json").write_text('{"name": "fixtures/' + package + '"}\n')
            package_dir.joinpath("CHANGELOG.md").write_text("## [1.2.3]\n\nFixture release notes\n")
            mirror = self.root / f"{package}.git"
            self.git("init", "--bare", "--quiet", str(mirror))
            self.mirrors[f"codemonster-ru/fixture-{package}"] = str(mirror)
        self.git("add", "packages")
        self.git("commit", "--quiet", "-m", "Build package fixtures")
        self.source = self.git("rev-parse", "HEAD")
        self.canonical = self.root / "canonical.git"
        self.git("clone", "--bare", "--quiet", ".", str(self.canonical))
        for name, value in (
            ("CANONICAL_URL", str(self.canonical)),
            ("github_read", self.read_api),
        ):
            patcher = patch.object(publisher, name, value)
            patcher.start()
            self.addCleanup(patcher.stop)
        for name, value in (("MIRRORS", self.inventory), ("mirror_url", self.mirrors.__getitem__)):
            patcher = patch.object(split, name, value)
            patcher.start()
            self.addCleanup(patcher.stop)
        self.qualification = "success"
        self.step = "Qualify mirror subtrees"
        self.context = {
            "GITHUB_REPOSITORY": publisher.REPOSITORY,
            "GITHUB_EVENT_NAME": "workflow_dispatch",
            "GITHUB_REF": publisher.MAIN,
            "GITHUB_WORKFLOW_REF": f"{publisher.REPOSITORY}/{publisher.PUBLISHER}@{publisher.MAIN}",
            "GITHUB_ACTOR_ID": publisher.OWNER_ID,
            "GITHUB_ACTOR": "fixture-release-owner",
            "GITHUB_TRIGGERING_ACTOR": "fixture-release-owner",
            "GITHUB_RUN_ATTEMPT": "1",
            "GITHUB_WORKFLOW_SHA": self.source,
            "GITHUB_SHA": self.source,
            "GITHUB_RUN_ID": "42",
            "PUBLISH_MODE": "branch",
            "PUBLISH_SOURCE": self.source,
            "PUBLISH_PACKAGES": "alpha",
            "GH_TOKEN": "fixture-origin",
            "ANNABEL_PUBLISH_TOKEN": "fixture-mirrors",
            "ANNABEL_PUBLISH_ENABLED": "true",
        }
        self.plan_file = self.root / "plan.json"

    def git(self, *args):
        return subprocess.check_output(["git", *args], text=True, stderr=subprocess.STDOUT).strip()

    def read_api(self, token, path):
        self.assertEqual(token, self.context["GH_TOKEN"])
        if "/attempts/" in path:
            return {"jobs": [{
                "head_sha": self.source,
                "conclusion": "success",
                "steps": [{"name": self.step, "conclusion": "success"}],
            }]}
        for index, name in enumerate(publisher.CHECKS, start=1):
            if f"/workflows/{name}/runs?" in path:
                self.assertIn(f"head_sha={self.source}", path)
                return {"workflow_runs": [{
                    "id": index,
                    "run_attempt": 1,
                    "status": "completed",
                    "conclusion": self.qualification,
                    "head_sha": self.source,
                    "head_branch": "main",
                    "event": "push",
                    "repository": {"full_name": publisher.REPOSITORY},
                    "head_repository": {"full_name": publisher.REPOSITORY},
                    "path": f".github/workflows/{name}",
                }]}
        self.fail(f"unexpected API request: {path}")

    def mirror_ref(self, package, ref):
        url = self.mirrors[f"codemonster-ru/fixture-{package}"]
        result = self.git("ls-remote", "--refs", url, ref)
        return result.partition("\t")[0] or None

    def plan(self, context=None):
        env = self.context if context is None else context
        request = publisher.approved_request(env)
        plan = publisher.build_plan(request, env["GH_TOKEN"])
        document = plan.document()
        self.plan_file.write_bytes(document)
        return request, plan, {**env, "PUBLISH_PLAN_SHA": sha256(document).hexdigest()}

    def canonical_tag(self, tag):
        self.git("tag", "-a", tag, "-m", "Fixture release")
        self.git("push", "--quiet", str(self.canonical), f"refs/tags/{tag}")

    def test_ci_qualifies_all_subtrees_without_writing(self):
        with patch.object(split, "publish") as publish:
            split.qualify(self.source)
        publish.assert_not_called()
        self.assertIsNone(self.mirror_ref("alpha", publisher.MAIN))
        self.assertIsNone(self.mirror_ref("beta", publisher.MAIN))
        with self.assertRaisesRegex(split.SplitFailure, "exact GitHub checkout"):
            split.qualify("0" * 40)

    def test_branch_updates_only_approved_mirror_main(self):
        request, plan, env = self.plan()
        self.assertNotIn(env["ANNABEL_PUBLISH_TOKEN"].encode(), plan.document())
        self.assertNotIn(env["GH_TOKEN"].encode(), plan.document())
        target = plan.updates[0].target
        self.assertEqual(target.tree, self.git("rev-parse", f"{self.source}:packages/alpha"))
        with patch.object(publisher, "ensure_release") as release:
            publisher.apply_plan(request, self.plan_file, env)
        release.assert_not_called()
        self.assertEqual(self.mirror_ref("alpha", publisher.MAIN), target.candidate)
        self.assertIsNone(self.mirror_ref("alpha", "refs/tags/v1.2.3"))
        self.assertIsNone(self.mirror_ref("beta", publisher.MAIN))

    def test_stable_writes_only_exact_mirror_tag_and_two_releases(self):
        canonical_tag = "beta/v1.2.3"
        self.canonical_tag(canonical_tag)
        context = {**self.context, "PUBLISH_MODE": "stable", "PUBLISH_PACKAGES": "", "PUBLISH_TAG": canonical_tag}
        request, plan, env = self.plan(context)
        release = plan.release
        self.assertEqual(release.tag_commit, self.source)
        self.assertNotEqual(release.tag_object, self.source)
        with patch.object(publisher, "ensure_release") as create_release:
            publisher.apply_plan(request, self.plan_file, env)
        self.assertEqual(create_release.call_args_list, [
            call(
                publisher.REPOSITORY, canonical_tag, self.source, "Fixture release notes",
                env["GH_TOKEN"], canonical=True,
            ),
            call(release.repository, "v1.2.3", release.mirror_commit, "Fixture release notes",
                 env["ANNABEL_PUBLISH_TOKEN"]),
        ])
        self.assertEqual(self.mirror_ref("beta", "refs/tags/v1.2.3"), release.mirror_commit)
        self.assertIsNone(self.mirror_ref("beta", publisher.MAIN))
        self.assertIsNone(self.mirror_ref("alpha", "refs/tags/v1.2.3"))

    def test_fresh_approved_plan_can_reconcile_existing_split(self):
        request, _, env = self.plan()
        publisher.apply_plan(request, self.plan_file, env)
        updated_context = {**self.context, "GITHUB_RUN_ID": "43"}
        request, plan, env = self.plan(updated_context)
        self.assertEqual(plan.updates[0].expected, plan.updates[0].target.candidate)
        publisher.apply_plan(request, self.plan_file, env)
        self.assertEqual(self.mirror_ref("alpha", publisher.MAIN), plan.updates[0].target.candidate)

    def test_context_must_name_fresh_owner_dispatch_and_exact_checkout(self):
        for key, value in {
            "GITHUB_REPOSITORY": "codemonster-ru/fixture",
            "GITHUB_EVENT_NAME": "push",
            "GITHUB_REF": "refs/heads/fixture",
            "GITHUB_RUN_ATTEMPT": "2",
            "GITHUB_WORKFLOW_REF": f"{publisher.REPOSITORY}/.github/workflows/split.yml@{publisher.MAIN}",
            "GITHUB_ACTOR_ID": "123",
            "GITHUB_TRIGGERING_ACTOR": "another-fixture-user",
            "GITHUB_WORKFLOW_SHA": "1" * 40,
            "PUBLISH_SOURCE": "main",
        }.items():
            with self.subTest(key=key):
                with self.assertRaises(split.SplitFailure):
                    publisher.approved_request({**self.context, key: value})
        self.assertIsNone(self.mirror_ref("alpha", publisher.MAIN))

    def test_branch_selection_is_explicit_distinct_and_registered(self):
        for names in ("", "alpha,alpha", "alpha,beta,"):
            with self.subTest(names=names):
                with self.assertRaises(split.SplitFailure):
                    publisher.approved_request({**self.context, "PUBLISH_PACKAGES": names})
        request = publisher.approved_request({**self.context, "PUBLISH_PACKAGES": "unknown"})
        with self.assertRaisesRegex(split.SplitFailure, "unregistered"):
            publisher.build_plan(request, self.context["GH_TOKEN"])
        self.assertIsNone(self.mirror_ref("alpha", publisher.MAIN))

    def test_stable_selection_requires_tag_and_excludes_branch_input(self):
        for values in (
            {"PUBLISH_PACKAGES": "beta", "PUBLISH_TAG": "beta/v1.2.3"},
            {"PUBLISH_PACKAGES": "", "PUBLISH_TAG": "beta/v1.2.3-rc.1"},
        ):
            with self.subTest(values=values):
                with self.assertRaises(split.SplitFailure):
                    publisher.approved_request({**self.context, **values, "PUBLISH_MODE": "stable"})
        context = {**self.context, "PUBLISH_MODE": "stable", "PUBLISH_TAG": "beta/v1.2.3", "PUBLISH_PACKAGES": ""}
        with self.assertRaisesRegex(split.SplitFailure, "does not exist"):
            self.plan(context)
        self.assertIsNone(self.mirror_ref("beta", "refs/tags/v1.2.3"))

    def test_canonical_tag_peels_to_the_exact_approved_source(self):
        self.git("commit", "--quiet", "--allow-empty", "-m", "Unapproved later release")
        canonical_tag = "beta/v1.2.3"
        self.canonical_tag(canonical_tag)
        self.git("switch", "--quiet", "--detach", self.source)
        context = {**self.context, "PUBLISH_MODE": "stable", "PUBLISH_TAG": canonical_tag, "PUBLISH_PACKAGES": ""}
        with self.assertRaisesRegex(split.SplitFailure, "peel to the qualified source"):
            self.plan(context)
        self.assertIsNone(self.mirror_ref("beta", "refs/tags/v1.2.3"))

    def test_only_exact_successful_read_only_qualification_is_accepted(self):
        self.qualification = "failure"
        with self.assertRaisesRegex(split.SplitFailure, "missing exact successful qualification"):
            self.plan()
        self.qualification = "success"
        self.step = "Publish prepared refs"
        with self.assertRaisesRegex(split.SplitFailure, "read-only Split Packages qualification"):
            self.plan()
        self.assertIsNone(self.mirror_ref("alpha", publisher.MAIN))

    def test_scope_and_digest_must_still_match_at_publication(self):
        request, _, env = self.plan()
        with self.assertRaisesRegex(split.SplitFailure, "does not match the approved digest"):
            publisher.apply_plan(request, self.plan_file, {**env, "PUBLISH_PLAN_SHA": "0" * 64})
        with self.assertRaisesRegex(split.SplitFailure, "changed after approval"):
            publisher.apply_plan(replace(request, packages=("beta",)), self.plan_file, env)
        self.assertIsNone(self.mirror_ref("alpha", publisher.MAIN))
        self.assertIsNone(self.mirror_ref("beta", publisher.MAIN))

    def test_changed_remote_requires_a_fresh_plan(self):
        request, plan, env = self.plan()
        target = plan.updates[0].target
        self.git("push", "--quiet", target.url, f"{target.candidate}:{target.ref}")
        with self.assertRaisesRegex(split.SplitFailure, "changed after approval"):
            publisher.apply_plan(request, self.plan_file, env)
        self.assertEqual(self.mirror_ref("alpha", publisher.MAIN), target.candidate)

    def test_requires_activation_and_new_scoped_credential(self):
        request, _, env = self.plan()
        for values in (
            {"ANNABEL_PUBLISH_ENABLED": "false"},
            {"ANNABEL_PUBLISH_TOKEN": "", "MONOREPO_SPLIT_TOKEN": "fixture-legacy"},
        ):
            with self.subTest(values=values):
                with self.assertRaisesRegex(split.SplitFailure, "environment credentials and activation"):
                    publisher.apply_plan(request, self.plan_file, {**env, **values})
        self.assertIsNone(self.mirror_ref("alpha", publisher.MAIN))


class ReleaseCommandTest(unittest.TestCase):
    @patch.object(publisher, "github_read", return_value=None)
    @patch.object(publisher.subprocess, "run")
    def test_release_checks_existing_tag_and_exact_target(self, command, read):
        command.return_value = Mock(returncode=0)
        commit = "a" * 40
        publisher.ensure_release(
            publisher.REPOSITORY, "alpha/v1.2.3", commit, "Fixture notes", "fixture-token", canonical=True,
        )
        read.assert_called_once_with(
            "fixture-token", f"/repos/{publisher.REPOSITORY}/releases/tags/alpha%2Fv1.2.3", missing_ok=True,
        )
        argv = command.call_args.args[0]
        self.assertIn("--verify-tag", argv)
        self.assertEqual(argv[argv.index("--target") + 1], commit)
        self.assertIn("--latest=false", argv)
        self.assertNotIn("fixture-token", argv)

    @patch.object(publisher, "github_read", return_value={"tag_name": "v1.2.3", "draft": False, "prerelease": False})
    @patch.object(publisher.subprocess, "run")
    def test_confirmed_release_retry_does_not_create_again(self, command, read):
        publisher.ensure_release("codemonster-ru/fixture", "v1.2.3", "a" * 40, "", "fixture-token")
        command.assert_not_called()


if __name__ == "__main__":
    unittest.main(verbosity=2)
