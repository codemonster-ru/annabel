#!/usr/bin/env python3
import contextlib
from dataclasses import replace
import io
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

import split_packages as split


BRANCH = "refs/heads/main"
TAG = "refs/tags/v1.2.3"


class PackageSplitTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        original_directory = os.getcwd()
        self.addCleanup(os.chdir, original_directory)
        source = self.root / "source"
        self.command("init", "--quiet", "--initial-branch=main", str(source))
        os.chdir(source)
        self.command("config", "user.name", "Package split fixture")
        self.command("config", "user.email", "package-split@example.test")
        self.base = self.commit("Base")
        self.intermediate = self.commit("Intermediate")
        self.candidate = self.commit("Candidate")
        self.command("switch", "--quiet", "--detach", self.base)
        self.diverged = self.commit("Diverged")
        self.target = self.mirror("first")

    def command(self, *args):
        return subprocess.check_output(["git", *args], text=True, stderr=subprocess.STDOUT).strip()

    def commit(self, message):
        self.command("commit", "--quiet", "--allow-empty", "-m", message)
        return self.command("rev-parse", "HEAD")

    def mirror(self, name, ref=BRANCH):
        path = self.root / f"{name}.git"
        self.command("init", "--bare", "--quiet", str(path))
        return split.Target(name, f"fixtures/{name}", str(path), ref, self.candidate)

    def seed(self, target, sha):
        self.command("push", "--quiet", target.url, f"{sha}:{target.ref}")

    def publish(self, planned):
        with contextlib.redirect_stdout(io.StringIO()) as output:
            split.publish(planned)
            return output.getvalue()

    def test_matching_branch_is_no_op(self):
        self.seed(self.target, self.candidate)
        self.assertIn("already up to date", self.publish(split.prepare([self.target])))
        self.assertEqual(split.remote_sha(self.target), self.candidate)

    def test_fast_forward(self):
        self.seed(self.target, self.base)
        self.publish(split.prepare([self.target]))
        self.assertEqual(split.remote_sha(self.target), self.candidate)
        self.assertEqual(self.command("merge-base", self.base, self.candidate), self.base)

    def test_create_missing_branch(self):
        self.publish(split.prepare([self.target]))
        self.assertEqual(split.remote_sha(self.target), self.candidate)

    def test_divergence_blocks_all_updates_during_preflight(self):
        second = self.mirror("second")
        self.seed(self.target, self.base)
        self.seed(second, self.diverged)
        with self.assertRaisesRegex(split.SplitFailure, f"package=second .*actual={self.diverged} .*diverged"):
            self.publish(split.prepare([self.target, second]))
        self.assertEqual(split.remote_sha(self.target), self.base)
        self.assertEqual(split.remote_sha(second), self.diverged)

    def test_remote_changes_after_preflight(self):
        self.seed(self.target, self.base)
        plan = split.prepare([self.target])
        self.seed(self.target, self.intermediate)
        with self.assertRaisesRegex(split.SplitFailure, "changed since preflight"):
            self.publish(plan)
        self.assertEqual(split.remote_sha(self.target), self.intermediate)

    def test_remote_changes_after_recheck_before_advertisement(self):
        self.seed(self.target, self.base)
        plan = split.prepare([self.target])
        run_git = split.git

        def race(*args, **kwargs):
            if "push" in args:
                self.seed(self.target, self.intermediate)
            return run_git(*args, **kwargs)

        with patch.object(split, "git", side_effect=race):
            with self.assertRaisesRegex(split.SplitFailure, "changed during push advertisement"):
                self.publish(plan)
        self.assertEqual(split.remote_sha(self.target), self.intermediate)

    def test_remote_changes_after_advertisement(self):
        self.seed(self.target, self.base)
        self.seed(replace(self.target, ref="refs/heads/fixture-objects"), self.intermediate)
        plan = split.prepare([self.target])
        original_hook = split.HOOK
        update = f'git --git-dir="{self.target.url}" update-ref {BRANCH} {self.intermediate} {self.base}'
        with patch.object(split, "HOOK", "#!/bin/sh\nset -e\n" + update + "\n" + original_hook):
            with self.assertRaisesRegex(split.SplitFailure, "normal push rejected"):
                self.publish(plan)
        self.assertEqual(split.remote_sha(self.target), self.intermediate)

    def test_retry_after_success_is_idempotent(self):
        self.publish(split.prepare([self.target]))
        self.assertIn("already up to date", self.publish(split.prepare([self.target])))

    def test_partial_publication_does_not_roll_back_and_can_resume(self):
        second = self.mirror("second")
        third = self.mirror("third")
        plan = split.prepare([self.target, second, third])
        self.seed(second, self.base)
        with self.assertRaisesRegex(split.SplitFailure, "package=second .*changed since preflight"):
            self.publish(plan)
        self.assertEqual(split.remote_sha(self.target), self.candidate)
        self.assertEqual(split.remote_sha(second), self.base)
        self.assertIsNone(split.remote_sha(third))
        self.assertIn("already up to date", self.publish(split.prepare([self.target, second, third])))
        self.assertEqual(split.remote_sha(second), self.candidate)
        self.assertEqual(split.remote_sha(third), self.candidate)

    def test_matching_tag_is_no_op(self):
        target = replace(self.target, ref=TAG)
        self.seed(target, self.candidate)
        self.assertIn("already up to date", self.publish(split.prepare([target])))
        self.assertEqual(split.remote_sha(target), self.candidate)

    def test_missing_tag_is_created_without_rewriting_other_refs(self):
        target = replace(self.target, ref=TAG)
        self.seed(self.target, self.base)
        self.publish(split.prepare([target]))
        self.assertEqual(split.remote_sha(target), self.candidate)
        self.assertEqual(split.remote_sha(self.target), self.base)

    def test_conflicting_tag_is_rejected(self):
        target = replace(self.target, ref=TAG)
        self.seed(target, self.base)
        with self.assertRaisesRegex(split.SplitFailure, "existing tag points to a different object"):
            self.publish(split.prepare([target]))
        self.assertEqual(split.remote_sha(target), self.base)


if __name__ == "__main__":
    unittest.main(verbosity=2)
