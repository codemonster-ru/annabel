#!/usr/bin/env python3
"""Exercise the publication contract against isolated bare Git repositories."""

from __future__ import annotations

from dataclasses import replace
from hashlib import sha256
import json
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
        self.split_workflow_path = ".github/workflows/split-ci.yml"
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
                    "path": self.split_workflow_path if name == "split-ci.yml" else f".github/workflows/{name}",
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
            call(release, "Fixture release notes", env["GH_TOKEN"], canonical=True),
            call(release, "Fixture release notes", env["ANNABEL_PUBLISH_TOKEN"]),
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
            "GITHUB_WORKFLOW_REF": f"{publisher.REPOSITORY}/.github/workflows/split-ci.yml@{publisher.MAIN}",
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
        self.step = "Qualify mirror subtrees"
        self.split_workflow_path = ".github/workflows/split.yml"
        with self.assertRaisesRegex(split.SplitFailure, "missing exact successful qualification for split-ci.yml"):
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


class ReleaseRequestTest(unittest.TestCase):
    def setUp(self):
        self.release = publisher.Release(
            "alpha/v1.2.3", "a" * 40, "b" * 40, "v1.2.3",
            "codemonster-ru/fixture", "packages/fixture", "c" * 40,
        )

    def test_release_preserves_latest_policy_and_checks_tag_immediately_before_create(self):
        for canonical, repository, tag, commit, latest in (
            (True, publisher.REPOSITORY, "alpha/v1.2.3", "b" * 40, "false"),
            (False, self.release.repository, "v1.2.3", "c" * 40, "legacy"),
        ):
            with self.subTest(canonical=canonical):
                calls = Mock()
                calls.lookup.return_value = None
                calls.create.return_value = {"tag_name": tag, "draft": False, "prerelease": False}
                with (
                    patch.object(publisher, "github_read", calls.lookup),
                    patch.object(publisher, "verify_canonical_tag", calls.canonical),
                    patch.object(publisher, "verify_mirror_tag", calls.mirror),
                    patch.object(publisher, "github_request", calls.create),
                ):
                    publisher.ensure_release(self.release, "Fixture notes", "fixture-token", canonical=canonical)
                encoded_tag = tag.replace("/", "%2F")
                self.assertEqual(calls.mock_calls, [
                    call.lookup("fixture-token", f"/repos/{repository}/releases/tags/{encoded_tag}", missing_ok=True),
                    call.canonical(self.release) if canonical else call.mirror(self.release),
                    call.create("fixture-token", f"/repos/{repository}/releases", payload={
                        "tag_name": tag, "target_commitish": commit, "name": tag, "body": "Fixture notes\n",
                        "draft": False, "prerelease": False, "make_latest": latest,
                    }),
                ])

    def test_changed_approved_tag_prevents_create(self):
        with (
            patch.object(publisher, "github_read", return_value=None),
            patch.object(publisher, "verify_mirror_tag", side_effect=split.SplitFailure("unconfirmed mirror tag")),
            patch.object(publisher, "github_request") as create,
        ):
            with self.assertRaisesRegex(split.SplitFailure, "unconfirmed mirror tag"):
                publisher.ensure_release(self.release, "", "fixture-token")
        create.assert_not_called()

    def test_existing_confirmed_release_is_a_no_op(self):
        response = {"tag_name": "v1.2.3", "draft": False, "prerelease": False}
        with (
            patch.object(publisher, "github_read", return_value=response),
            patch.object(publisher, "github_request") as create,
        ):
            publisher.ensure_release(self.release, "", "fixture-token")
        create.assert_not_called()

    def test_existing_draft_or_prerelease_blocks_without_implicit_update(self):
        for flag in ("draft", "prerelease"):
            response = {"tag_name": "v1.2.3", flag: True}
            with (
                self.subTest(flag=flag),
                patch.object(publisher, "github_read", return_value=response),
                patch.object(publisher, "github_request") as create,
            ):
                with self.assertRaisesRegex(split.SplitFailure, "GitHub Release is incompatible"):
                    publisher.ensure_release(self.release, "", "fixture-token")
                create.assert_not_called()

    @patch.object(publisher, "HTTPSConnection")
    def test_create_uses_json_rest_request_on_pinned_github_host(self, https):
        connection = https.return_value
        response = connection.getresponse.return_value
        response.status = 201
        response.read.return_value = b'{"tag_name":"v1.2.3"}'
        path = "/repos/codemonster-ru/fixture/releases"
        payload = {"tag_name": "v1.2.3", "make_latest": "legacy"}
        self.assertEqual(publisher.github_request("fixture-token", path, payload=payload), {"tag_name": "v1.2.3"})
        https.assert_called_once_with("api.github.com", timeout=30)
        args, kwargs = connection.request.call_args
        self.assertEqual(args, ("POST", path))
        self.assertEqual(json.loads(kwargs["body"]), payload)
        self.assertEqual(kwargs["headers"]["Content-Type"], "application/json")
        connection.close.assert_called_once()


    @patch.object(publisher, "HTTPSConnection")
    def test_failure_reports_public_api_route_and_rate_limit_without_raw_response(self, https):
        response = https.return_value.getresponse.return_value
        response.status = 403
        response.read.return_value = b'{"message":"API rate limit exceeded for fixture-private-body"}'
        response.getheader.side_effect = {
            "X-GitHub-Request-Id": "A123:5E:48C:123ABC",
            "X-RateLimit-Limit": "60",
            "X-RateLimit-Remaining": "0",
            "X-RateLimit-Reset": "1700000000",
            "X-RateLimit-Resource": "core",
            "Retry-After": "20\nfixture-private-header",
        }.get
        with self.assertRaises(split.SplitFailure) as failure:
            publisher.github_read_public("/repos/codemonster-ru/fixture/rulesets/89?key=fixture-private-query")
        diagnostic = str(failure.exception)
        for expected in ("HTTP 403", "GET /repos/codemonster-ru/fixture/rulesets/89", "auth=anonymous",
                         "x-github-request-id=A123:5E:48C:123ABC", "x-ratelimit-limit=60", "x-ratelimit-remaining=0",
                         "x-ratelimit-reset=1700000000", "x-ratelimit-resource=core", "reason=primary-rate-limit"):
            self.assertIn(expected, diagnostic)
        self.assertNotIn("fixture-private", diagnostic)
        self.assertNotIn("retry-after", diagnostic)
        response.read.assert_called_once_with(4096)

    @patch.object(publisher, "HTTPSConnection")
    def test_failure_reports_authenticated_route_and_classifies_denied_resource(self, https):
        response = https.return_value.getresponse.return_value
        response.status = 403
        response.read.return_value = b'{"message":"Resource not accessible by integration"}'
        response.getheader.side_effect = {}.get
        path = "/repos/codemonster-ru/annabel/releases/tags/framework%2Fv2.0.0"
        with self.assertRaises(split.SplitFailure) as failure:
            publisher.github_read("fixture-token", path)
        diagnostic = str(failure.exception)
        self.assertIn(f"GET {path}", diagnostic)
        self.assertIn("auth=authenticated", diagnostic)
        self.assertIn("reason=resource-access-denied", diagnostic)
        self.assertNotIn("fixture-token", diagnostic)
        with self.assertRaisesRegex(split.SplitFailure, r"GET /repos/codemonster-ru/fixture/releases; .*page=2"):
            publisher.github_release_page("fixture-token", "codemonster-ru/fixture", 2)

    @patch.object(publisher, "HTTPSConnection")
    def test_failure_omits_credentials_even_from_an_otherwise_valid_route(self, https):
        response = https.return_value.getresponse.return_value
        response.status = 429
        response.read.return_value = b'{"message":"You have exceeded a secondary rate limit."}'
        response.getheader.side_effect = {"Retry-After": "20"}.get
        with self.assertRaises(split.SplitFailure) as failure:
            publisher.github_read("fixture-token", "/repos/codemonster-ru/fixture-token/rulesets/89")
        diagnostic = str(failure.exception)
        self.assertIn("GET <unreported route>", diagnostic)
        self.assertIn("retry-after=20", diagnostic)
        self.assertIn("reason=secondary-rate-limit", diagnostic)
        self.assertNotIn("fixture-token", diagnostic)


if __name__ == "__main__":
    unittest.main(verbosity=2)
