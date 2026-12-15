import importlib.util
from pathlib import Path
import unittest


ROOT = Path(__file__).resolve().parents[3]
SPEC = importlib.util.spec_from_file_location('mutation_run', ROOT / 'docker/scripts/mutation-run.py')
mutation = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(mutation)

CLASS = 'App\\Services\\Procurement\\Process\\Infrastructure\\DatabaseFailureClassifier'
SOURCE = 'app/Services/Procurement/Process/Infrastructure/DatabaseFailureClassifier.php'
PROFILE = mutation.Profile('db', (CLASS,), ('tests/Unit/Procurement/Process/Recovery/DatabaseFailureClassifierTest.php',), 90.0)
GOOD = f'RUN {SOURCE}\n  Line 26: IfNegated\nMutations: 2 untested, 36 tested\nScore: 94.74%\n'


class MutationRunTest(unittest.TestCase):
    def test_every_committed_profile_resolves_to_existing_classes_and_tests(self):
        import json
        for name in json.loads(mutation.PROFILES.read_text())['profiles']:
            profile = mutation.load_profile(name)
            self.assertIn('--class=' + ','.join(profile.classes), mutation.mutate_command(profile))
            self.assertNotIn('--parallel', mutation.mutate_command(profile))

    def test_a_clean_run_reports_its_score(self):
        outcome = mutation.verify(PROFILE, 0, GOOD)
        self.assertEqual({'untested': 2, 'tested': 36}, outcome.counts)
        self.assertEqual(94.74, outcome.score)
        self.assertIn('| db | 94.74% |', mutation.summary_line(PROFILE, outcome))

    def test_a_broken_child_run_cannot_pass_as_a_perfect_score(self):
        broken = GOOD.replace('94.74', '100.00') + 'Warning: file_put_contents(): Failed to open stream\n'
        with self.assertRaisesRegex(mutation.MutationRunError, 'child run broke'):
            mutation.verify(PROFILE, 0, broken)
        with self.assertRaisesRegex(mutation.MutationRunError, 'never mutated'):
            mutation.verify(PROFILE, 0, GOOD.replace(SOURCE, 'app/Other.php'))
        with self.assertRaisesRegex(mutation.MutationRunError, 'no mutants'):
            mutation.verify(PROFILE, 0, f'RUN {SOURCE}\nMutations: 0 tested\nScore: 0.00%\n')
        with self.assertRaisesRegex(mutation.MutationRunError, 'no mutation summary'):
            mutation.verify(PROFILE, 0, f'RUN {SOURCE}\n')

    def test_the_profile_floor_and_the_exit_code_are_enforced(self):
        with self.assertRaisesRegex(mutation.MutationRunError, 'below the profile floor'):
            mutation.verify(PROFILE, 0, GOOD.replace('94.74', '80.00'))
        with self.assertRaisesRegex(mutation.MutationRunError, 'exited 255'):
            mutation.verify(PROFILE, 255, GOOD)

    def test_llm_profile_tracks_the_installed_package_without_broad_vendor_coverage(self):
        profile = mutation.load_profile('llm-cost')
        command = mutation.mutate_command(profile)
        root = 'vendor/axiomasoft/controllm-core/src/'
        self.assertIn('--coverage-filter=' + root, command)
        self.assertIn('--path=' + root, command)
        self.assertIn('--covered-only', command)
        self.assertEqual(root + 'Domain/Dto/Requests/CostMath.php', mutation.class_path(profile.classes[0]))
        with self.assertRaises(mutation.MutationRunError):
            mutation.class_path(r'ControLlm\..\Other')

    def test_only_approved_namespaces_map_to_source_files(self):
        self.assertEqual(SOURCE, mutation.class_path(CLASS))
        with self.assertRaises(mutation.MutationRunError):
            mutation.class_path('Vendor\\Thing')

    def test_mutate_command_passes_coverage_php_with_coverage_filter_and_disables_parallel(self):
        command = mutation.mutate_command(PROFILE)
        self.assertIn('--coverage-filter=app/', command)
        self.assertIn('--coverage-php=vendor/pestphp/pest/.temp/coverage.php', command)
        self.assertNotIn('--parallel', command)

    def test_parse_outcome_strips_ansi_sequences(self):
        ansi_output = (
            f'RUN {SOURCE}\n'
            '\x1b[90mMutations:\x1b[39m \x1b[31;1m1 untested\x1b[39;22m, \x1b[32;1m50 tested\x1b[39;22m\n'
            '\x1b[90mScore:\x1b[39m     \x1b[39m98.04%\x1b[39m\n'
        )
        outcome = mutation.verify(PROFILE, 0, ansi_output)
        self.assertEqual({'untested': 1, 'tested': 50}, outcome.counts)
        self.assertEqual(98.04, outcome.score)


if __name__ == '__main__':
    unittest.main()
