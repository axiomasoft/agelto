import unittest

from closed_inventory import excluded


class TestClosedInventory(unittest.TestCase):
    def test_shared_content_and_failed_attempts_are_excluded(self):
        first = dict(id=1, family='one', status='received', sha256='a' * 64)
        nested = dict(id=2, family='one', status='offline', sha256='b' * 64)
        failure = dict(id=3, family='retry', status='attempts_exhausted')
        self.assertEqual(excluded([first, nested, failure], ['b' * 64, 'c' * 64]),
                         ({1, 2, 3}, {'one', 'retry'}, {'a' * 64, 'b' * 64, 'c' * 64}))
        with self.assertRaises(ValueError):
            excluded([first, failure, failure], [])
        with self.assertRaises(ValueError):
            excluded([first], [''])
