import contextlib
import io
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from scripts.ops import pipeline_analytics as pipeline


class PipelineAnalyticsTest(unittest.TestCase):
    def test_quiet_pause_and_held_active_stage(self):
        with tempfile.TemporaryDirectory() as root, patch.dict(os.environ, {"PIPELINE_STATE": root + "/sample"}), \
                patch.object(pipeline, "host_metrics", return_value=({}, 100)) as host, \
                contextlib.redirect_stdout(io.StringIO()) as output:
            self.assertEqual(pipeline.report({"checks": []}), 0)
            self.assertEqual(output.getvalue(), "")
            host.assert_not_called()
            metrics = dict.fromkeys(("m30", "h1", "h24", "util_pct", "error_pct", "retry_pct", "attempts",
                                     "waits", "due", "overdue_s", "parent_running_limit"), 0)
            for key in ("ready", "admitted", "leased", "blocked", "deferred"):
                metrics[key] = metrics[key + "_s"] = 0
            metrics.update(max_running=2, max_outstanding=4)
            checks = [dict(scope="balance:detail", status="ok", check_id="T14", metrics=metrics)]
            snapshot = dict(checks=checks, timestamp=100)
            self.assertEqual(pipeline.report(snapshot), 0)
            checks.append(dict(scope="handler:detail:v1", status="breach", check_id="T05", diagnostic_code=None))
            self.assertEqual(pipeline.report(snapshot), 2)
            self.assertIn("ALARM handler:detail:v1", output.getvalue())
            self.assertNotIn("prepare", output.getvalue())

    def test_growth_requires_two_close_samples_and_handles_cleanup(self):
        with tempfile.TemporaryDirectory() as root, contextlib.redirect_stdout(io.StringIO()) as output:
            path = Path(root) / "sample"
            alarms = []
            for at, depth in [(0, 1), (10, 4), (120, 0), (5000, 6)]:
                pipeline.trends(path, at, {"prepared": depth}, {"prepared": 10}, alarms)
            self.assertEqual(alarms, [])
            self.assertIn("delta_per_hour=-30.0", output.getvalue())
            pipeline.trends(path, 5300, {"prepared": 7}, {"prepared": 10}, alarms)
            self.assertEqual(alarms, ["prepared projected_limit_in_1h=10"])


if __name__ == "__main__":
    unittest.main()
