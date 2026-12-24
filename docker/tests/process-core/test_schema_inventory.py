"""Negative inventory examples; invokes the same PHP guard used by install/quality, without DB I/O."""
import copy
import hashlib
import json
import os
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[3]
INVENTORY = ROOT / "tests/Support/ProcessCore/schema-inventory.json"
BRIDGE = r"""
require $argv[1].'/tests/Support/ProcessCore/SchemaInventory.php';
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$document = $input['document'] ?? file_get_contents($argv[1].'/docs/dev/process-schema.md');
echo json_encode(Tests\Support\ProcessCore\SchemaInventory::violations(
    $argv[1], $input['inventory'], $document, $input['actual'] ?? null
), JSON_THROW_ON_ERROR);
"""


class SchemaInventoryTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.original = json.loads(INVENTORY.read_text())
        cls.rig = None
        if os.environ.get("PROCESS_CORE_SCHEMA_RIG") == "1":
            import rig
            rig.identity()  # Refuse stale/foreign mounts before any container command.
            cls.rig = rig

    def setUp(self):
        self.inventory = copy.deepcopy(self.original)

    def violations(self, *, document=None, actual=None):
        data = {"inventory": self.inventory}
        if document is not None:
            data["document"] = document
        if actual is not None:
            data["actual"] = actual
        if self.rig is not None:
            result = self.rig.compose("exec", "-T", "app", "php", "-r", BRIDGE,
                                      "/var/www/html", data=json.dumps(data))
        else:
            result = subprocess.run(["php", "-r", BRIDGE, str(ROOT)], input=json.dumps(data),
                                    capture_output=True, text=True, cwd=ROOT, check=True)
        self.assertEqual(result.stderr, "")
        return json.loads(result.stdout)

    def assertRejected(self, text, **kwargs):
        errors = self.violations(**kwargs)
        self.assertTrue(any(text in error for error in errors), errors)

    def baseline_actual(self):
        tables = self.original["baseline"]["tables"]
        # A controlled catalog fixture for negative guard cases, not a real PostgreSQL pass.
        return copy.deepcopy({"schema": "\n".join(t["definition"] for t in tables.values()),
                "catalog": {**self.original["baseline"]["installation"], "partitions": [],
                            "enums": self.original["baseline"]["enums"],
                            "columns": [c for t in tables.values() for c in t["columns"]],
                            "constraints": [c for t in tables.values() for c in t["constraints"]],
                            "indexes": [c for t in tables.values() for c in t["indexes"]]}})

    def sql_projection_actual(self):
        actual = self.baseline_actual()
        projection = json.loads((Path(__file__).parent / "fixtures/catalog-map-order.json").read_text())
        for section, name_key in (("columns", "column_name"), ("constraints", "name"), ("indexes", "indexname")):
            row = projection[section][0]
            table_key = "tablename" if section == "indexes" else "table_name"
            for i, expected in enumerate(actual["catalog"][section]):
                if expected[table_key] == "cache" and expected[name_key] == row[name_key]:
                    self.assertEqual(expected, row)  # Authentic values and scalar types match the manifest.
                    self.assertEqual(list(expected), sorted(expected))
                    self.assertNotEqual(list(expected), list(row))
                    actual["catalog"][section][i] = copy.deepcopy(row)
                    break
            else:
                self.fail(f"missing authentic {section} fixture target")
        return actual

    def test_authentic_sql_projection_map_key_order_passes(self):
        self.assertEqual(self.violations(actual=self.sql_projection_actual()), [])

    def test_map_comparison_preserves_scalar_types_missing_extra_keys_and_values(self):
        sections = (("columns", "ordinal_position", "real column inventory differs"),
                    ("constraints", "definition", "real FK/CHECK/UNIQUE inventory differs"),
                    ("indexes", "indexdef", "real index inventory differs"))
        for section, field, error in sections:
            for mutation in ("scalar_type", "missing_key", "extra_key", "semantic_value"):
                with self.subTest(section=section, mutation=mutation):
                    actual = self.sql_projection_actual()
                    table_key = "tablename" if section == "indexes" else "table_name"
                    row = next(r for r in actual["catalog"][section] if r[table_key] == "cache")
                    if mutation == "scalar_type":
                        row[field] = str(row[field]) if section == "columns" else False
                    elif mutation == "missing_key":
                        del row[field]
                    elif mutation == "extra_key":
                        row["unexpected_key"] = None
                    else:
                        row[field] = 2 if section == "columns" else "changed physical definition"
                    self.assertRejected(error, actual=actual)

    def test_recursive_maps_preserve_nested_values_and_list_order(self):
        actual = self.sql_projection_actual()
        expected = next(c for c in self.inventory["baseline"]["tables"]["cache"]["columns"] if c["column_name"] == "key")
        row = next(c for c in actual["catalog"]["columns"] if c["table_name"] == "cache" and c["column_name"] == "key")
        # Test-only metadata exercises recursion; it is never written into the inventory or live schema.
        expected["comparison_fixture"] = {"metadata": {"a": True, "z": 1}, "columns": ["platform_id", "code"]}
        row["comparison_fixture"] = {"columns": ["platform_id", "code"], "metadata": {"z": 1, "a": True}}
        self.assertEqual(self.violations(actual=actual), [])
        row["comparison_fixture"]["metadata"]["a"] = 1
        self.assertRejected("real column inventory differs: cache", actual=actual)
        row["comparison_fixture"]["metadata"]["a"] = True
        row["comparison_fixture"]["columns"].reverse()
        self.assertRejected("real column inventory differs: cache", actual=actual)

    def test_catalog_row_lists_and_composite_column_order_remain_strict(self):
        for section, error in (("columns", "real column inventory differs"),
                               ("constraints", "real FK/CHECK/UNIQUE inventory differs"),
                               ("indexes", "real index inventory differs")):
            with self.subTest(section=section, mutation="row_order"):
                actual = self.sql_projection_actual()
                actual["catalog"][section].reverse()
                self.assertRejected(error, actual=actual)
        for section, field, error in (("constraints", "definition", "real FK/CHECK/UNIQUE inventory differs: prc_registries"),
                                      ("indexes", "indexdef", "real index inventory differs: prc_registries")):
            with self.subTest(section=section, mutation="column_tuple_order"):
                actual = self.sql_projection_actual()
                table_key = "tablename" if section == "indexes" else "table_name"
                row = next(r for r in actual["catalog"][section]
                           if r[table_key] == "prc_registries" and "(platform_id, code)" in r[field])
                row[field] = row[field].replace("(platform_id, code)", "(code, platform_id)")
                self.assertRejected(error, actual=actual)

    def test_complete_inventory_and_full_document_pass(self):
        # Приложение загружает также таблицы пакетов; полноту сверяем с миграциями, документом и каталогом, без ручных сумм.
        self.assertEqual(self.inventory["current_item"], "P3.17")
        self.assertEqual([m["path"] for m in self.inventory["migrations"]],
                         sorted(str(p.relative_to(ROOT)) for p in (ROOT / "database/migrations").glob("*.php")))
        self.assertNotIn(
            "recipe_json",
            [c["column_name"] for c in self.inventory["baseline"]["tables"]["prc_analysis_runs"]["columns"]],
        )
        for table, field, kind, nullable in (
            ("prc_document_blobs", "evicted_at", "timestamptz", "YES"),
            ("prc_documents", "retention_pinned_at", "timestamptz", "YES"),
            ("prc_storage_reservations", "repair_deletion_generation", "int8", "YES"),
            ("prc_storage_reservations", "repair_restore_work_id", "uuid", "YES"),
            ("prc_storage_reservations", "repair_restore_generation", "int8", "YES"),
            ("prc_process_outbox", "apply_failures", "int4", "NO"),
            ("prc_process_outbox", "created_at", "timestamptz", "NO"),
            ("prc_process_outbox_dedup", "dedup_key", "text", "NO"),
            ("prc_process_outbox_dedup", "created_at", "timestamptz", "NO"),
            ("prc_process_outbox_dead", "message_id", "uuid", "NO"),
            ("prc_process_outbox_dead", "moved_at", "timestamptz", "NO"),
            ("prc_ops_events", "incident_id", "uuid", "NO"),
            ("discovery.calls", "job_id", "uuid", "NO"),
            ("cleanup_runs", "finished_at", "timestamptz", "YES"),
            ("cleanup_handler_runs", "cleanup_run_id", "int8", "NO"),
            ("prc_analysis_recipes", "recipe_hash", "bytea", "NO"),
            ("prc_analysis_recipes", "recipe_json", "jsonb", "NO"),
            ("prc_analysis_recipes", "created_at", "timestamptz", "NO"),
            ("prc_detail_snapshots", "payload_hash", "bytea", "YES"),
            ("prc_eis_details", "bid_security_required", "bool", "YES"),
            ("prc_eis_details", "performance_security_required", "bool", "YES"),
            ("prc_eis_details", "is_smp_only", "bool", "YES"),
            ("prc_eis_details", "anti_dumping_applied", "bool", "YES"),
            ("prc_eis_details", "treasury_support", "bool", "YES"),
            ("llm_cost_daily", "day", "date", "NO"),
            ("llm_cost_daily", "provider", "text", "NO"),
            ("llm_cost_daily", "model", "text", "NO"),
            ("llm_cost_daily", "billing_mode", "text", "NO"),
            ("llm_cost_daily", "calls_count", "int8", "NO"),
            ("llm_cost_daily", "input_tokens", "int8", "NO"),
            ("llm_cost_daily", "output_tokens", "int8", "NO"),
            ("llm_cost_daily", "cost_micros", "int8", "YES"),
            ("llm_cost_daily", "updated_at", "timestamptz", "NO"),
            ("prc_process_projection_checkpoints", "projector_key", "text", "NO"),
            ("prc_process_projection_checkpoints", "checkpoint_generation", "int8", "NO"),
            ("prc_process_projection_checkpoints", "covered_until", "timestamptz", "NO"),
            ("prc_process_projection_checkpoints", "totals_json", "jsonb", "NO"),
            ("prc_process_projection_checkpoints", "event_count", "int8", "NO"),
            ("prc_process_projection_checkpoints", "digest", "text", "NO"),
            ("prc_process_projection_checkpoints", "created_at", "timestamptz", "NO"),
            ("prc_process_projection_receipts", "event_occurred_at", "timestamptz", "NO"),
            ("prc_process_projection_receipts", "applied_generation", "int8", "NO"),
            ("prc_process_failures", "attempt_id", "uuid", "NO"),
            ("prc_process_failures", "work_id", "uuid", "NO"),
            ("prc_process_failures", "generation", "int8", "NO"),
            ("prc_process_failures", "handler_version", "text", "NO"),
            ("prc_process_failures", "terminal_kind", "text", "YES"),
            ("prc_process_failures", "fault_signature", "bytea", "YES"),
            ("prc_process_failures", "failure_class", "text", "YES"),
            ("prc_process_failures", "error_code", "text", "YES"),
            ("prc_process_failures", "error_summary", "varchar", "YES"),
            ("prc_process_failures", "peak_memory_bytes", "int8", "YES"),
            ("prc_process_failures", "failure_context", "jsonb", "YES"),
            ("prc_process_failures", "failure_context_schema_version", "int2", "YES"),
            ("prc_process_failures", "started_at", "timestamptz", "NO"),
            ("prc_process_failures", "finished_at", "timestamptz", "NO"),
            ("prc_process_failures", "archived_at", "timestamptz", "NO"),
            ("ref_okei", "code", "varchar", "NO"),
            ("ref_okei", "national_code", "text", "YES"),
            ("ref_okei", "name", "text", "NO"),
            ("ref_okei", "base_unit_code", "varchar", "YES"),
            ("ref_okei", "si_factor", "numeric", "YES"),
            ("ref_oktmo", "code", "varchar", "NO"),
            ("ref_oktmo", "region_code", "bpchar", "NO"),
            ("ref_oktmo", "parent_code", "varchar", "YES"),
            ("ref_oktmo", "name", "text", "NO"),
            ("ref_oktmo", "level", "int2", "NO"),
            ("ref_etp", "code", "text", "NO"),
            ("ref_etp", "name", "text", "NO"),
            ("ref_etp", "url", "text", "YES"),
            ("ref_etp", "aliases", "jsonb", "NO"),
            ("ref_eis_doc_kinds", "code", "varchar", "NO"),
            ("ref_eis_doc_kinds", "name", "text", "NO"),
            ("ref_eis_doc_kinds", "canonical_role", "text", "NO"),
            ("ref_eis_requirements", "code", "varchar", "NO"),
            ("ref_eis_requirements", "law", "text", "NO"),
            ("ref_eis_requirements", "kind", "text", "NO"),
            ("ref_eis_requirements", "name", "text", "NO"),
            ("ref_eis_requirements", "normative_ref", "text", "YES"),
            ("ref_pp615_work_types", "code", "text", "NO"),
            ("ref_pp615_work_types", "name", "text", "NO"),
            ("ref_budget_levels", "code", "varchar", "NO"),
            ("ref_budget_levels", "name", "text", "NO"),
            ("ref_budget_levels", "group_code", "text", "NO"),
            ("ref_okopf", "code", "varchar", "NO"),
            ("ref_okopf", "name", "text", "NO"),
            ("ref_okopf", "group_code", "text", "NO"),
        ):
            with self.subTest(table=table, field=field):
                columns = self.inventory["baseline"]["tables"][table]["columns"]
                found = [(c["udt_name"], c["is_nullable"]) for c in columns if c["column_name"] == field]
                self.assertEqual(found, [(kind, nullable)])
        eis_bools = {
            c["column_name"]: (c["is_nullable"], c["column_default"])
            for c in self.inventory["baseline"]["tables"]["prc_eis_details"]["columns"]
            if c["column_name"] in (
                "bid_security_required",
                "performance_security_required",
                "is_smp_only",
                "anti_dumping_applied",
                "treasury_support",
            )
        }
        self.assertEqual(eis_bools, {
            "bid_security_required": ("YES", None),
            "performance_security_required": ("YES", None),
            "is_smp_only": ("YES", None),
            "anti_dumping_applied": ("YES", None),
            "treasury_support": ("YES", None),
        })
        adapter_columns = {c["column_name"]: (c["udt_name"], c["is_nullable"])
                           for c in self.inventory["baseline"]["tables"]["prc_outbound_operations"]["columns"]
                           if c["column_name"] in ("adapter_health_id", "adapter_health_epoch")}
        self.assertEqual(adapter_columns, {"adapter_health_id": ("uuid", "YES"),
                                          "adapter_health_epoch": ("int8", "YES")})
        for table, index_name in (
            ("prc_admission_groups", "prc_admission_groups_retention_released_idx"),
            ("prc_storage_reservations", "prc_storage_reservations_retention_terminal_idx"),
            ("bh_tasks", "bh_tasks_retention_terminal_idx"),
            ("prc_detail_snapshots", "prc_detail_snapshots_retention_created_idx"),
            ("prc_process_outbox", "prc_process_outbox_pending_dedup_idx"),
            ("prc_process_outbox", "prc_process_outbox_quarantined_idx"),
            ("prc_process_outbox_dedup", "prc_process_outbox_dedup_created_at_idx"),
            ("prc_process_outbox_dead", "prc_process_outbox_dead_moved_at_idx"),
            ("prc_process_attempts", "prc_process_attempts_retention_finished_idx"),
            ("prc_process_work", "prc_process_work_last_failure_attempt_idx"),
            ("prc_admission_groups", "prc_admission_groups_attempt_idx"),
            ("prc_analysis_llm_requests", "prc_analysis_llm_requests_attempt_idx"),
            ("prc_outbound_operations", "prc_outbound_operations_parent_attempt_idx"),
            ("prc_storage_reservations", "prc_storage_reservations_attempt_idx"),
            ("prc_storage_reservations", "prc_storage_reservations_repair_attempt_idx"),
            ("prc_process_failures", "prc_process_failures_work_gen_idx"),
            ("prc_process_failures", "prc_process_failures_finished_idx"),
            ("prc_process_failures", "prc_process_failures_error_code_idx"),
            ("prc_process_work", "prc_process_work_retention_terminal_idx"),
            ("prc_operation_intents", "prc_operation_intents_retention_terminal_idx"),
            ("prc_admission_groups", "prc_admission_groups_work_idx"),
            ("prc_browsehub_task_links", "prc_browsehub_task_links_work_idx"),
            ("prc_process_reservations", "prc_process_reservations_work_idx"),
            ("prc_storage_reservations", "prc_storage_reservations_work_idx"),
            ("prc_storage_reservations", "prc_storage_reservations_repair_restore_work_idx"),
        ):
            with self.subTest(table=table, index=index_name):
                indexes = [i["indexname"] for i in self.inventory["baseline"]["tables"][table]["indexes"]]
                self.assertIn(index_name, indexes)
        admission_ddl = self.inventory["baseline"]["tables"]["prc_admission_groups"]["definition"]
        self.assertIn("fillfactor='75'", admission_ddl)
        self.assertIn("autovacuum_vacuum_scale_factor='0.01'", admission_ddl)
        snapshot_constraints = [c["name"] for c in self.inventory["baseline"]["tables"]["prc_detail_snapshots"]["constraints"]]
        self.assertIn("prc_detail_snapshots_payload_hash_check", snapshot_constraints)
        cost_daily_constraints = [c["name"] for c in self.inventory["baseline"]["tables"]["llm_cost_daily"]["constraints"]]
        self.assertIn("llm_cost_daily_pkey", cost_daily_constraints)
        self.assertIn("llm_cost_daily_subscription_cost_null_check", cost_daily_constraints)
        etp_constraints = [c["name"] for c in self.inventory["baseline"]["tables"]["ref_etp"]["constraints"]]
        self.assertIn("ref_etp_pkey", etp_constraints)
        self.assertIn("ref_etp_aliases_array_check", etp_constraints)
        etp_aliases_col = next(
            c for c in self.inventory["baseline"]["tables"]["ref_etp"]["columns"]
            if c["column_name"] == "aliases"
        )
        self.assertEqual(etp_aliases_col["column_default"], "'[]'::jsonb")
        for ref_table in (
            "ref_okei",
            "ref_oktmo",
            "ref_etp",
            "ref_eis_doc_kinds",
            "ref_eis_requirements",
            "ref_pp615_work_types",
            "ref_budget_levels",
            "ref_okopf",
        ):
            with self.subTest(ref_table=ref_table):
                table_constraints = {
                    c["name"]: c["definition"]
                    for c in self.inventory["baseline"]["tables"][ref_table]["constraints"]
                }
                self.assertEqual(table_constraints[f"{ref_table}_pkey"], "PRIMARY KEY (code)")
        checkpoint_constraints = [c["name"] for c in self.inventory["baseline"]["tables"]["prc_process_projection_checkpoints"]["constraints"]]
        self.assertIn("prc_process_projection_checkpoints_pkey", checkpoint_constraints)
        self.assertIn("prc_process_projection_checkpoints_covered_unique", checkpoint_constraints)
        self.assertIn("prc_process_projection_checkpoints_totals_json_check", checkpoint_constraints)
        self.assertIn("prc_process_projection_checkpoints_digest_check", checkpoint_constraints)
        transition_indexes = {
            i["indexname"]: i["indexdef"]
            for i in self.inventory["baseline"]["tables"]["prc_process_transitions"]["indexes"]
        }
        self.assertIn("WHERE (run_id IS NOT NULL)", transition_indexes["prc_process_transitions_run_time_idx"])
        self.assertIn("WHERE (work_id IS NOT NULL)", transition_indexes["prc_process_transitions_work_time_idx"])
        self.assertNotIn("prc_process_transitions_occurred_idx", transition_indexes)
        self.assertIn("(occurred_at, event_id)", transition_indexes["prc_process_transitions_pkey"])
        self.assertIn("(work_id, entity_seq, occurred_at)", transition_indexes["prc_process_transitions_work_seq_unique"])
        self.assertIn("(run_id, entity_seq, occurred_at)", transition_indexes["prc_process_transitions_run_seq_unique"])
        self.assertIn("(control_id, entity_seq, occurred_at)", transition_indexes["prc_process_transitions_control_seq_unique"])
        self.assertIn("(incident_id, entity_seq, occurred_at)", transition_indexes["prc_process_transitions_incident_seq_unique"])
        receipt_constraints = {
            c["name"]: c["definition"]
            for c in self.inventory["baseline"]["tables"]["prc_process_projection_receipts"]["constraints"]
        }
        self.assertNotIn("prc_process_projection_receipts_event_id_fkey", receipt_constraints)
        self.assertEqual(receipt_constraints["prc_process_projection_receipts_pkey"], "PRIMARY KEY (projector_key, event_occurred_at, event_id)")
        self.assertIn("prc_process_projection_receipts_applied_generation_check", receipt_constraints)
        attempts_constraints = {
            c["name"]: c["definition"]
            for c in self.inventory["baseline"]["tables"]["prc_process_attempts"]["constraints"]
        }
        self.assertEqual(attempts_constraints["prc_process_attempts_work_generation_unique"], "UNIQUE (work_id, generation)")
        self.assertEqual(attempts_constraints["prc_attempt_work_pair"], "UNIQUE (id, work_id)")
        attempts_ddl = self.inventory["baseline"]["tables"]["prc_process_attempts"]["definition"]
        self.assertIn("autovacuum_vacuum_scale_factor='0.01'", attempts_ddl)
        self.assertIn("autovacuum_vacuum_cost_limit='2000'", attempts_ddl)
        failures_constraints = {
            c["name"]: c["definition"]
            for c in self.inventory["baseline"]["tables"]["prc_process_failures"]["constraints"]
        }
        self.assertEqual(failures_constraints["prc_process_failures_pkey"], "PRIMARY KEY (attempt_id)")
        self.assertIn("prc_process_failures_context_version_check", failures_constraints)
        self.assertFalse(any(c["type"] == "f" for c in self.inventory["baseline"]["tables"]["prc_process_failures"]["constraints"]))
        incoming_attempt_fks = sorted(
            f"{tname}.{c['name']}"
            for tname, table in self.inventory["baseline"]["tables"].items()
            for c in table["constraints"]
            if c["type"] == "f" and "prc_process_attempts" in c["definition"]
        )
        self.assertEqual(incoming_attempt_fks, [
            "prc_admission_groups.prc_admission_groups_attempt_id_fkey",
            "prc_analysis_llm_requests.prc_analysis_llm_requests_attempt_id_fkey",
            "prc_observations.prc_observations_attempt_id_fkey",
            "prc_outbound_operations.prc_outbound_operations_parent_attempt_id_fkey",
            "prc_process_work.prc_process_work_last_failure_attempt_id_fkey",
            "prc_storage_reservations.prc_storage_reservations_attempt_id_fkey",
            "prc_storage_reservations.prc_storage_reservations_attempt_work_fk",
            "prc_storage_reservations.prc_storage_reservations_repair_attempt_id_fkey",
        ])
        incoming_work_fks = sorted(
            f"{tname}.{c['name']}"
            for tname, table in self.inventory["baseline"]["tables"].items()
            for c in table["constraints"]
            if c["type"] == "f" and "REFERENCES prc_process_work(" in c["definition"]
        )
        self.assertEqual(incoming_work_fks, [
            "prc_admission_groups.prc_admission_groups_work_id_fkey",
            "prc_analysis_llm_requests.prc_analysis_llm_requests_work_id_fkey",
            "prc_browsehub_task_links.prc_browsehub_task_links_work_id_fkey",
            "prc_direct_batch_items.prc_direct_batch_items_work_id_fkey",
            "prc_process_attempts.prc_process_attempts_work_id_fkey",
            "prc_process_reservations.prc_process_reservations_work_id_fkey",
            "prc_process_run_work.prc_process_run_work_work_id_fkey",
            "prc_process_transitions.prc_process_transitions_work_id_fkey",
            "prc_storage_reservations.prc_storage_reservations_repair_restore_work_id_fkey",
            "prc_storage_reservations.prc_storage_reservations_work_id_fkey",
            "prc_work_runtime_states.prc_work_runtime_states_work_id_foreign",
        ])
        incoming_intent_fks = sorted(
            f"{tname}.{c['name']}"
            for tname, table in self.inventory["baseline"]["tables"].items()
            for c in table["constraints"]
            if c["type"] == "f" and "REFERENCES prc_operation_intents(" in c["definition"]
        )
        self.assertEqual(incoming_intent_fks, [
            "prc_process_work.prc_process_work_intent_id_fkey",
            "prc_status_refreshes.prc_status_refreshes_intent_id_fkey",
        ])
        bid_indexes = {
            i["indexname"]: i["indexdef"]
            for i in self.inventory["baseline"]["tables"]["prc_bids"]["indexes"]
        }
        self.assertIn(
            "(procurement_id, lot_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE (organization_id IS NOT NULL)",
            bid_indexes["prc_bids_identified_participant_unique"],
        )
        self.assertIn(
            "(procurement_id, lot_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE ((organization_id IS NULL) AND (participant_ordinal IS NOT NULL))",
            bid_indexes["prc_bids_anonymous_participant_unique"],
        )
        document = (ROOT / "docs/dev/process-schema.md").read_text()
        self.assertEqual(document.count("<!-- schema-inventory:begin -->"), 1)
        self.assertEqual(document.count("<!-- schema-inventory:end -->"), 1)
        self.assertEqual(self.violations(document=document), [])
        self.assertEqual(self.violations(actual=self.baseline_actual()), [])

    def test_installation_metadata_cannot_drift(self):
        for field in ("ops_settings", "discovery_domain", "discovery_view", "migration_order"):
            with self.subTest(field=field):
                actual = self.baseline_actual()
                actual["catalog"][field] = {}
                self.assertRejected("installation differs: " + field, actual=actual)

    def test_migration_timestamp_and_provenance(self):
        self.inventory["migrations"].append(dict(self.inventory["migrations"][-1], path="database/migrations/2026_12_18_180000_another.php"))
        self.assertRejected("duplicate migration timestamp")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["provenance"]["current"]["ddl_sha256"] = "0" * 64
        self.assertRejected("schema provenance mismatch")

    def test_missing_migration_and_hash_drift_fail(self):
        self.inventory["migrations"].pop()
        self.assertRejected("migration inventory differs")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["migrations"][0]["sha256"] = "0" * 64
        self.assertRejected("migration input drift")

    def test_created_carriers_installed_and_future_carriers_absent(self):
        del self.inventory["baseline"]["tables"]["prc_process_work"]
        self.assertRejected("created carrier missing from installed baseline: prc_process_work")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["current_item"] = "P3.10"
        self.assertRejected("future carrier activated in P3.10 baseline: llm_file_assets")
        self.inventory = copy.deepcopy(self.original)
        del self.inventory["baseline"]["tables"]["llm_context_caches"]
        self.assertRejected("created carrier missing from installed baseline: llm_context_caches")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["current_item"] = "P1.1"
        self.assertRejected("future carrier activated in P1.1 baseline: prc_process_work")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["current_item"] = "next"
        self.assertRejected("unknown current_item")

    def test_installed_carrier_and_change_drift_fail(self):
        work = self.inventory["baseline"]["tables"]["prc_process_work"]
        work["columns"] = list(reversed(work["columns"]))
        self.assertRejected("installed carrier columns differ from declaration: prc_process_work")
        self.inventory = copy.deepcopy(self.original)
        work = self.inventory["baseline"]["tables"]["prc_process_work"]
        work["indexes"] = [i for i in work["indexes"] if i["indexname"] != "prc_process_work_provider_recovery_due_idx"]
        self.assertRejected("installed carrier index missing: prc_process_work.prc_process_work_provider_recovery_due_idx")
        self.inventory = copy.deepcopy(self.original)
        work = self.inventory["baseline"]["tables"]["prc_process_work"]
        work["constraints"] = [c for c in work["constraints"] if c["name"] != "prc_process_work_owner_check"]
        self.assertRejected("installed carrier constraint missing: prc_process_work.prc_process_work_owner_check")
        self.inventory = copy.deepcopy(self.original)
        procurements = self.inventory["baseline"]["tables"]["prc_procurements"]
        procurements["columns"] = [c for c in procurements["columns"] if c["column_name"] != "head_generation"]
        self.assertRejected("installed change column missing from baseline: prc_procurements.head_generation")

    def test_missing_carrier_owner_creation_and_retention_fail(self):
        for field in ("owner", "create_at", "retention"):
            with self.subTest(field=field):
                self.inventory = copy.deepcopy(self.original)
                self.inventory["carriers"]["prc_analysis_windows"].pop(field)
                self.assertRejected("prc_analysis_windows")
        self.inventory = copy.deepcopy(self.original)
        del self.inventory["carriers"]["llm_budget_periods"]
        self.assertRejected("missing target carriers")

    def test_missing_target_column_and_type_nullability_fail(self):
        columns = self.inventory["carriers"]["prc_analysis_windows"]["columns"]
        del columns["checkpoint_version"]
        self.assertRejected("missing target columns: prc_analysis_windows.checkpoint_version")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["carriers"]["prc_process_work"]["columns"]["id"]["nullable"] = None
        self.assertRejected("column type/nullability missing")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["carriers"]["prc_process_work"]["columns"]["id"]["type"] = "bigint"
        self.assertRejected("column declaration/type mismatch")

    def test_work_state_tenth_value_and_cascade_expansion_fail(self):
        self.inventory["conventions"]["work_states"].append("partial")
        self.assertRejected("nine canonical values")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["baseline"]["enums"]["dummy_enum"] = ["a"]
        self.assertRejected("PG ENUM types are forbidden")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["carriers"]["prc_process_work"]["columns"]["state"]["type"] = "text_custom"
        self.assertRejected("work state column must be text")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["carriers"]["prc_process_reservations"]["columns"]["work_id"]["references"]["on_delete"] = "CASCADE"
        self.assertRejected("unauthorized CASCADE")

    def test_composition_child_cascade_and_budget_fk_are_mandatory(self):
        self.inventory["carriers"]["prc_process_reservations"]["columns"]["admission_group_id"]["references"]["on_delete"] = "NO ACTION"
        self.assertRejected("composition-child CASCADE missing")
        self.inventory = copy.deepcopy(self.original)
        del self.inventory["carriers"]["prc_process_reservations"]["columns"]["lane_id"]["references"]
        self.assertRejected("target FK contract differs")

    def test_placeholder_and_premature_subject_fk_fail(self):
        ref = self.inventory["carriers"]["prc_process_work"]["columns"]["analysis_window_id"]["references"]
        ref["table"] = "prc_fake_subjects"
        self.assertRejected("placeholder FK target")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["carriers"]["prc_process_work"]["columns"]["analysis_window_id"]["references"]["at"] = "P1.6"
        self.assertRejected("FK precedes real target creation")

    def test_missing_subject_ancestors_and_wrong_owner_type_fail(self):
        self.inventory["subjects"]["extraction"]["ancestors"] = ["prc_analysis_windows"]
        self.assertRejected("incomplete subject ancestors/fence")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["subjects"]["prepare"]["type"] = "uuid"
        self.assertRejected("stage owner tuple differs")

    def test_unsupported_stage_activation_and_early_schema_support_fail(self):
        self.inventory["staging"][1]["active"] = ["extraction"]
        self.assertRejected("activation of unsupported stage")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["staging"][1]["supported"].append("prepare")
        self.assertRejected("schema-supported stage set differs")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["staging"][5]["fixture_only"].remove("screening")
        self.inventory["staging"][5]["active"].append("screening")
        self.assertRejected("real handler precedes owning cutover")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["carriers"]["prc_process_work"]["columns"]["stage"]["type"] = "text_custom"
        self.assertRejected("stage column must be text")

    def test_real_enum_labels_and_order_are_checked(self):
        actual = self.baseline_actual()
        actual["catalog"]["enums"]["llm_remote_provider"] = ["openai"]
        self.assertRejected("real PG ENUM types must be empty", actual=actual)

    def test_missing_or_non_array_enums_in_baseline_and_catalog_fail(self):
        del self.inventory["baseline"]["enums"]
        self.assertRejected("baseline.enums must be present")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["baseline"]["enums"] = None
        self.assertRejected("baseline.enums must be present")

        self.inventory = copy.deepcopy(self.original)
        actual = self.baseline_actual()
        del actual["catalog"]["enums"]
        self.assertRejected("catalog.enums must be present", actual=actual)
        actual = self.baseline_actual()
        actual["catalog"]["enums"] = None
        self.assertRejected("catalog.enums must be present", actual=actual)

    def test_missing_work_check_and_index_fail(self):
        work = self.inventory["carriers"]["prc_process_work"]
        work["constraints"] = [c for c in work["constraints"] if "prc_process_work_owner_check" not in c]
        self.assertRejected("missing work CHECK: owner_check")
        self.inventory = copy.deepcopy(self.original)
        work = self.inventory["carriers"]["prc_process_work"]
        work["indexes"] = [c for c in work["indexes"] if "provider_recovery_due_idx" not in c]
        self.assertRejected("missing work index: provider_recovery_due_idx")

    def test_early_legacy_reader_removal_fails(self):
        self.inventory["legacy"]["prc_source_incidents"]["drop_at"] = "P1.14"
        self.assertRejected("legacy reader/table cutover differs")

    def test_cutover_rejects_retained_circuits_and_incidents(self):
        self.inventory["baseline"]["tables"]["prc_source_circuits"] = copy.deepcopy(self.original["baseline"]["tables"]["prc_crawlers"])
        self.assertRejected("legacy reader/table cutover differs: prc_source_circuits")
        self.inventory = copy.deepcopy(self.original)
        self.inventory["baseline"]["tables"]["prc_source_incidents"] = copy.deepcopy(self.original["baseline"]["tables"]["prc_crawlers"])
        self.assertRejected("legacy reader/table cutover differs: prc_source_incidents")

    def test_circuits_cannot_disappear_before_their_owning_cutover(self):
        self.inventory["current_item"] = "P2.16"
        self.assertRejected("legacy reader/table cutover differs: prc_source_circuits")

    def test_final_log_tables_cannot_be_retained(self):
        for name in ("prc_fetches", "prc_operation_logs"):
            self.inventory = copy.deepcopy(self.original)
            self.inventory["baseline"]["tables"][name] = copy.deepcopy(
                self.original["baseline"]["tables"]["prc_crawlers"])
            self.assertRejected("legacy reader/table cutover differs: " + name)

    def test_headings_only_document_and_removed_column_row_fail(self):
        self.assertRejected("docs/schema manifest mismatch", document="# Process schema\n## Versioned inventory\n")
        document = (ROOT / "docs/dev/process-schema.md").read_text()
        self.assertRejected("docs/schema manifest mismatch", document=document.replace("| head_generation | bigint |", "| omitted | bigint |", 1))

    def test_actual_catalog_column_constraint_index_and_extra_table_fail(self):
        actual = self.baseline_actual()
        actual["catalog"]["columns"][0]["is_nullable"] = "YES"
        self.assertRejected("real column inventory differs", actual=actual)
        actual = self.baseline_actual()
        actual["catalog"]["constraints"].pop()
        self.assertRejected("real FK/CHECK/UNIQUE inventory differs", actual=actual)
        actual = self.baseline_actual()
        actual["catalog"]["indexes"].pop()
        self.assertRejected("real index inventory differs", actual=actual)
        actual = self.baseline_actual()
        actual["schema"] += "\nCREATE TABLE public.prc_unexpected_catalog_fixture (\n id uuid NOT NULL\n);"
        self.assertRejected("real catalog root table set differs", actual=actual)

    def test_exact_ddl_precision_and_nullability_drift_fail(self):
        actual = self.baseline_actual()
        original = self.original["baseline"]["tables"]["prc_procurements"]["definition"]
        self.assertIn("numeric(18,2)", original)
        actual["schema"] = actual["schema"].replace(original, original.replace("numeric(18,2)", "numeric(18,1)"))
        self.assertRejected("real column/type/nullability/CHECK DDL differs: prc_procurements", actual=actual)

    def test_catalog_sql_filters_relispartition_and_partman_template_and_matches_provenance(self):
        catalog_sql = (ROOT / "tests/Support/ProcessCore/catalog.sql").read_text()
        self.assertEqual(
            self.inventory["provenance"]["current"]["projection_sha256"],
            hashlib.sha256(catalog_sql.encode("utf-8")).hexdigest(),
        )
        self.assertGreaterEqual(catalog_sql.count("NOT c.relispartition"), 3)
        self.assertIn("c.relispartition = true", catalog_sql)
        self.assertGreaterEqual(
            catalog_sql.count("NOT (n.nspname = 'partman' AND c.relname LIKE 'template\\_%' ESCAPE '\\')"),
            4,
        )

    def test_child_partitions_and_partman_template_tables_do_not_cause_drift(self):
        actual = self.baseline_actual()
        actual["catalog"]["partitions"].extend([
            {
                "parent": "prc_events",
                "child": "prc_events_2027_01",
                "bounds": "FOR VALUES FROM ('2027-01-01 00:00:00+00') TO ('2027-02-01 00:00:00+00')",
            },
            {
                "parent": "prc_events",
                "child": "public.prc_events_2027_02",
                "bounds": "FOR VALUES FROM ('2027-02-01 00:00:00+00') TO ('2027-03-01 00:00:00+00')",
            },
        ])
        actual["schema"] += (
            "\nCREATE TABLE public.prc_events_2027_01 (\n    id bigint NOT NULL\n);"
            "\nCREATE TABLE public.prc_events_2027_02 (\n    id bigint NOT NULL\n);"
            "\nCREATE TABLE public.prc_events_2027_03 PARTITION OF public.prc_events"
            " FOR VALUES FROM ('2027-03-01 00:00:00+00') TO ('2027-04-01 00:00:00+00');"
            "\nCREATE TABLE partman.template_public_prc_events (\n    id bigint NOT NULL\n);"
        )
        actual["catalog"]["columns"].extend([
            {
                "table_schema": "public",
                "table_name": "prc_events_2027_01",
                "column_name": "id",
                "ordinal_position": 1,
                "data_type": "bigint",
                "udt_name": "int8",
                "is_nullable": "NO",
                "column_default": None,
            },
            {
                "table_schema": "partman",
                "table_name": "template_public_prc_events",
                "column_name": "id",
                "ordinal_position": 1,
                "data_type": "bigint",
                "udt_name": "int8",
                "is_nullable": "NO",
                "column_default": None,
            },
        ])
        actual["catalog"]["constraints"].extend([
            {
                "schema": "public",
                "table_name": "prc_events_2027_01",
                "name": "prc_events_2027_01_local_chk",
                "type": "c",
                "definition": "CHECK ((id > 0))",
            },
            {
                "schema": "partman",
                "table_name": "template_public_prc_events",
                "name": "template_public_prc_events_pkey",
                "type": "p",
                "definition": "PRIMARY KEY (id)",
            },
        ])
        actual["catalog"]["indexes"].extend([
            {
                "schemaname": "public",
                "tablename": "prc_events_2027_01",
                "indexname": "prc_events_2027_01_local_idx",
                "indexdef": "CREATE INDEX prc_events_2027_01_local_idx ON public.prc_events_2027_01 USING btree (id)",
            },
            {
                "schemaname": "partman",
                "tablename": "template_public_prc_events",
                "indexname": "template_public_prc_events_pkey",
                "indexdef": "CREATE UNIQUE INDEX template_public_prc_events_pkey ON partman.template_public_prc_events USING btree (id)",
            },
        ])
        self.assertEqual(self.violations(actual=actual), [])

        actual["schema"] += "\nCREATE TABLE public.prc_unregistered_ordinary_table (\n    id bigint NOT NULL\n);"
        self.assertRejected("extra=[prc_unregistered_ordinary_table]", actual=actual)

    def test_same_totals_cannot_mask_substituted_column_type_or_index_order(self):
        # Подмена имени колонки при неизменном числе таблиц и колонок.
        actual = self.baseline_actual()
        target = next(c for c in actual["catalog"]["columns"] if c["table_name"] == "cache" and c["column_name"] == "expiration")
        target["column_name"] = "expiration_copy"
        self.assertEqual(len(actual["catalog"]["columns"]), sum(len(t["columns"]) for t in self.inventory["baseline"]["tables"].values()))
        self.assertRejected("real column inventory differs: cache", actual=actual)

        # Изменение типа колонки при неизменном числе таблиц и колонок.
        actual = self.baseline_actual()
        target = next(c for c in actual["catalog"]["columns"] if c["table_name"] == "cache" and c["column_name"] == "expiration")
        target["data_type"] = "bigint"
        target["udt_name"] = "int8"
        self.assertRejected("real column inventory differs: cache", actual=actual)

        # Смена порядка колонок в составном индексе при неизменном числе индексов и колонок.
        actual = self.baseline_actual()
        idx = next(i for i in actual["catalog"]["indexes"] if i["tablename"] == "prc_registries" and "(platform_id, code)" in i["indexdef"])
        idx["indexdef"] = idx["indexdef"].replace("(platform_id, code)", "(code, platform_id)")
        self.assertRejected("real index inventory differs: prc_registries", actual=actual)

    def test_coordinated_column_addition_passes_without_python_totals_update(self):
        table = self.inventory["baseline"]["tables"]["cache"]
        new_col = {
            "column_default": None,
            "column_name": "fixture_note",
            "data_type": "text",
            "is_nullable": "YES",
            "ordinal_position": len(table["columns"]) + 1,
            "table_name": "cache",
            "table_schema": "public",
            "udt_name": "text",
        }
        table["columns"].append(new_col)
        table["definition"] = table["definition"].replace(
            "\n);",
            ",\n    fixture_note text\n);",
            1,
        )
        render_script = (
            "require $argv[1].'/tests/Support/ProcessCore/SchemaInventory.php';"
            "$inv = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);"
            "$inv['provenance']['current'] = Tests\\Support\\ProcessCore\\SchemaInventory::provenance($inv);"
            "echo json_encode(['provenance' => $inv['provenance']['current'], 'doc' => Tests\\Support\\ProcessCore\\SchemaInventory::render($inv)], JSON_THROW_ON_ERROR);"
        )
        rendered = subprocess.run(
            ["php", "-r", render_script, str(ROOT)],
            input=json.dumps(self.inventory),
            capture_output=True,
            text=True,
            cwd=ROOT,
            check=True,
        )
        self.assertEqual(rendered.stderr, "")
        payload = json.loads(rendered.stdout)
        # Повторный рендер того же снимка обязан быть байт-в-байт идентичным.
        rendered_again = subprocess.run(
            ["php", "-r", render_script, str(ROOT)],
            input=json.dumps(self.inventory),
            capture_output=True,
            text=True,
            cwd=ROOT,
            check=True,
        )
        self.assertEqual(payload["doc"], json.loads(rendered_again.stdout)["doc"])
        self.inventory["provenance"]["current"] = payload["provenance"]
        # Обновляем только автоблок документа и собираем каталог с новой колонкой.
        document = (ROOT / "docs/dev/process-schema.md").read_text()
        begin = document.index("<!-- schema-inventory:begin -->")
        end = document.index("<!-- schema-inventory:end -->") + len("<!-- schema-inventory:end -->\n")
        updated_doc = document[:begin] + payload["doc"] + document[end:]
        tables = self.inventory["baseline"]["tables"]
        actual = copy.deepcopy({
            "schema": "\n".join(t["definition"] for t in tables.values()),
            "catalog": {
                **self.inventory["baseline"]["installation"],
                "partitions": [],
                "enums": self.inventory["baseline"]["enums"],
                "columns": [c for t in tables.values() for c in t["columns"]],
                "constraints": [c for t in tables.values() for c in t["constraints"]],
                "indexes": [c for t in tables.values() for c in t["indexes"]],
            },
        })
        self.assertEqual(self.violations(document=updated_doc, actual=actual), [])

    def test_missing_extra_table_diagnostic_reports_names_and_counts(self):
        actual = self.baseline_actual()
        actual["schema"] += "\nCREATE TABLE public.prc_extra_diag_fixture (\n    id uuid NOT NULL\n);"
        errors = self.violations(actual=actual)
        self.assertTrue(
            any("extra=[prc_extra_diag_fixture]" in err and "catalog=" in err and "inventory=" in err for err in errors),
            errors,
        )
        del self.inventory["baseline"]["tables"]["cache"]
        errors = self.violations(actual=self.baseline_actual())
        self.assertTrue(any("extra=[cache]" in err for err in errors), errors)

    def test_baseline_table_requires_owner_and_retention_metadata(self):
        for field in ("owner", "retention"):
            with self.subTest(field=field):
                self.inventory = copy.deepcopy(self.original)
                self.inventory["carriers"]["prc_analysis_windows"].pop(field)
                self.assertRejected(f"prc_analysis_windows", actual=self.baseline_actual())
                errors = self.violations(actual=self.baseline_actual())
                self.assertTrue(any("prc_analysis_windows" in e and field in e for e in errors), errors)


if __name__ == "__main__":
    unittest.main()
