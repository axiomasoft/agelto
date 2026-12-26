#!/usr/bin/env python3
"""Evidence-based test relevance and inventory audit for Agelto CI.

Outputs anonymized aggregate statistics only (no secrets, no document contents).
"""

from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict
from pathlib import Path

FROZEN_PREFIXES = (
    "Unit/Procurement/Document/Prepare/",
    "Feature/Procurement/Document/Prepare/",
    "Unit/Procurement/Extraction/",
    "Feature/Procurement/Extraction/",
    "Unit/Procurement/Estimate/",
    "Feature/Procurement/Estimate/",
    "Unit/Procurement/Intelligence/",
    "Feature/Procurement/Intelligence/",
    "Unit/Procurement/Evaluation/",
    "Feature/Procurement/Evaluation/",
    "Unit/Procurement/Parsing/",
    "Feature/Procurement/Parsing/",
    "Unit/Llm/Prompts/",
    "Feature/Llm/Prompts/",
    "Unit/Llm/Assets/",
    "Feature/Llm/Assets/",
    "Feature/Llm/Batch/",
    "Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
)

# Files explicitly under frozen-unidock boundary review (keep tagged separately).
BOUNDARY_REVIEW_PREFIXES = (
    "Feature/Procurement/Document/Storage/",
    "Unit/Procurement/Document/Storage/",
    "Feature/Procurement/Document/Archive/",
    "Unit/Procurement/Document/Archive/",
    "Feature/Procurement/Document/Download/",
    "Unit/Procurement/Document/Download/",
    "Feature/Procurement/Screening/",
    "Unit/Procurement/Screening/",
    "Feature/Llm/Routing/",
    "Unit/Llm/Routing/",
    "Feature/Llm/Accounting/",
    "Unit/Llm/Accounting/",
    "Feature/Llm/Recovery/",
    "Unit/Llm/Recovery/",
    "Unit/Architecture/CoreKnowsNoDocumentTypeTest.php",
    "Unit/Architecture/CorePerimeterInventoryTest.php",
    "Unit/Architecture/DocumentFormatRegistryTest.php",
)


def classify_layer(rel_from_tests: str) -> str:
    if rel_from_tests.startswith(FROZEN_PREFIXES):
        return "frozen-unidock-layer"
    # Intelligence/Ir or estimate/prepare helpers living outside main dirs
    lower = rel_from_tests.lower()
    if any(k in lower for k in ("estimatecorpus", "gsfx", "arps110", "smeta", "gge", "mid_sheet", "midsheet")):
        return "frozen-unidock-layer"
    return "permanent-core"


def is_boundary_review(rel_from_tests: str) -> bool:
    return rel_from_tests.startswith(BOUNDARY_REVIEW_PREFIXES)


def junit_class_to_rel(classname: str) -> str:
    parts = classname.removeprefix("P.").split(".")
    if parts and parts[0] == "Tests":
        parts = parts[1:]
    return "/".join(parts) + ".php"


def parse_junit(path: Path) -> list[dict]:
    root = ET.parse(path).getroot()
    rows = []
    for tc in root.iter("testcase"):
        cls = tc.attrib.get("classname", "")
        name = tc.attrib.get("name", "")
        status = "passed"
        if tc.find("failure") is not None:
            status = "failure"
        elif tc.find("error") is not None:
            status = "error"
        elif tc.find("skipped") is not None:
            status = "skipped"
        rows.append(
            {
                "classname": cls,
                "rel": junit_class_to_rel(cls),
                "name": name,
                "base_name": name.split(" with data set ", 1)[0],
                "has_dataset": " with data set " in name,
                "time": float(tc.attrib.get("time", "0") or 0.0),
                "status": status,
                "assertions": int(tc.attrib.get("assertions", "0") or 0),
            }
        )
    return rows


PHP_TOKEN_SCANNER = r"""
$repo = $argv[1];
$testsDir = $repo . '/tests';
$result = [];
foreach (['Unit', 'Feature', 'Integration'] as $suite) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testsDir . '/' . $suite));
    foreach ($it as $file) {
        if (!$file->isFile() || !str_ends_with($file->getFilename(), 'Test.php')) {
            continue;
        }
        $path = $file->getPathname();
        $rel = substr($path, strlen($testsDir) + 1);
        $source = file_get_contents($path);
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $declared = [];
        $kinds = ['test' => 0, 'it' => 0];
        $dynamic_decl = 0;
        $assert_calls = 0;
        $with_calls = 0;
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok) || $tok[0] !== T_STRING) {
                continue;
            }
            $prev = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            $isMethod = is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
            if ($tok[1] === 'expect' && !$isMethod && $next === '(') {
                $assert_calls++;
            }
            if ($tok[1] === 'arch' && !$isMethod && $next === '(') {
                $assert_calls++;
            }
            if (in_array($tok[1], ['shouldHaveReceived', 'shouldReceive'], true) && $next === '(') {
                $assert_calls++;
            }
            if (str_starts_with($tok[1], 'assert') && $next === '(') {
                $assert_calls++;
            }
            if ($tok[1] === 'with' && is_array($prev) && $prev[0] === T_OBJECT_OPERATOR && $next === '(') {
                $with_calls++;
            }
            if (in_array($tok[1], ['test', 'it'], true) && !$isMethod && $next === '(') {
                $lit = $tokens[$i + 2] ?? null;
                if (is_array($lit) && $lit[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $body = substr($lit[1], 1, -1);
                    $name = $lit[1][0] === "'" ? strtr($body, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($body);
                    $declared[] = $name;
                    $kinds[$tok[1]]++;
                } else {
                    $dynamic_decl++;
                }
            }
        }
        $groups = [];
        if (preg_match_all('/->group\(([^)]+)\)/', $source, $gm)) {
            foreach ($gm[1] as $raw) {
                if (preg_match_all('/[\'"]([^\'"]+)[\'"]/', $raw, $nm)) {
                    foreach ($nm[1] as $g) $groups[$g] = true;
                }
            }
        }
        if (preg_match_all('/pest\(\)->group\(([^)]+)\)/', $source, $gm)) {
            foreach ($gm[1] as $raw) {
                if (preg_match_all('/[\'"]([^\'"]+)[\'"]/', $raw, $nm)) {
                    foreach ($nm[1] as $g) $groups[$g] = true;
                }
            }
        }
        $result[$rel] = [
            'suite' => $suite,
            'declared' => $declared,
            'test_count' => $kinds['test'],
            'it_count' => $kinds['it'],
            'dynamic_decl' => $dynamic_decl,
            'assert_calls' => $assert_calls,
            'with_calls' => $with_calls,
            'groups' => array_keys($groups),
            'lines' => substr_count($source, "\n") + 1,
            'uses_db' => (bool) preg_match('/\b(DB::|Schema::|RefreshDatabase|RefreshTestDatabase|DatabaseTransactions|assertDatabase)/', $source),
            'uses_http' => (bool) preg_match('/\b(Http::|WireFixture|WireServer|PhysicalHttpTransport|\$this->get\(|\$this->post\()/', $source),
            'uses_process' => (bool) preg_match('/\b(Symfony\\\\Component\\\\Process|proc_open|pcntl_fork|HorizonCrash)/', $source),
        ];
    }
}
ksort($result);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
"""


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, default=Path("."))
    parser.add_argument("--php", default="php")
    parser.add_argument("--serial", type=Path, action="append", default=[])
    parser.add_argument("--random", type=Path, action="append", default=[])
    parser.add_argument("--profile", type=Path)
    parser.add_argument("--coverage-junit", type=Path, action="append", default=[])
    parser.add_argument("--routine-junit", type=Path, action="append", default=[])
    parser.add_argument("--load-junit", type=Path, action="append", default=[])
    parser.add_argument("--clover", type=Path)
    parser.add_argument("--out", type=Path, required=True)
    args = parser.parse_args()

    repo = args.repo.resolve()
    raw = subprocess.check_output([args.php, "-r", PHP_TOKEN_SCANNER, str(repo)], text=True)
    inventory: dict[str, dict] = json.loads(raw)

    # Load Process Core scenario inventory and transfers.
    original_data = json.loads((repo / "tests/Fixtures/ProcessCore/original-executed-scenarios.json").read_text())
    moves_data = json.loads((repo / "tests/Fixtures/ProcessCore/platforms-move-map.json").read_text())
    move_map = {m["old"]: m["new"] for m in moves_data["moves"]}
    transfers_data = json.loads((repo / "tests/Fixtures/ProcessCore/scenario-transfers.json").read_text())

    original_by_file: dict[str, set[str]] = defaultdict(set)
    for case in original_data["cases"]:
        f = case["file"].split("::", 1)[0]
        f = move_map.get(f, f)
        original_by_file[f.removeprefix("tests/")].add(case["name"])

    transfer_source_files: dict[str, int] = Counter()
    transfer_replacement_files: dict[str, int] = Counter()
    for tr in transfers_data["transfers"]:
        transfer_source_files[tr["source"]["file"].removeprefix("tests/")] += 1
        for rep in tr["replacements"]:
            transfer_replacement_files[rep["file"].removeprefix("tests/")] += 1

    retirement_files: dict[str, int] = Counter()
    for rt in transfers_data["retirements"]:
        retirement_files[rt["source"]["file"].removeprefix("tests/")] += 1

    # Load standalone Unit list from tests/Pest.php
    pest_php = (repo / "tests/Pest.php").read_text()
    standalone_units = {
        m.lstrip("/") for m in re.findall(r"__DIR__\.'(/Unit/[^']+)'", pest_php)
    }

    # Parse JUnit sets
    def aggregate_junits(paths: list[Path]) -> dict:
        cases = []
        for p in paths:
            cases.extend(parse_junit(p))
        by_rel = defaultdict(lambda: {"executions": 0, "time": 0.0, "assertions": 0, "statuses": Counter(), "base_names": set(), "datasets": 0})
        pair_counts = Counter()
        for c in cases:
            st = by_rel[c["rel"]]
            st["executions"] += 1
            st["time"] += c["time"]
            st["assertions"] += c["assertions"]
            st["statuses"][c["status"]] += 1
            st["base_names"].add(c["base_name"])
            if c["has_dataset"]:
                st["datasets"] += 1
            pair_counts[(c["rel"], c["name"])] += 1
        dups = {f"{r}::{n}": cnt for (r, n), cnt in pair_counts.items() if cnt > 1}
        return {
            "total_executions": len(cases),
            "unique_pairs": len(pair_counts),
            "duplicate_pairs": len(dups),
            "sample_duplicates": dict(list(sorted(dups.items()))[:20]),
            "total_time_s": round(sum(c["time"] for c in cases), 3),
            "classes": len(by_rel),
            "by_rel": {
                k: {
                    "executions": v["executions"],
                    "time_s": round(v["time"], 3),
                    "assertions": v["assertions"],
                    "statuses": dict(v["statuses"]),
                    "unique_base_names": len(v["base_names"]),
                    "datasets": v["datasets"],
                }
                for k, v in by_rel.items()
            },
        }

    serial_summary = aggregate_junits([args.serial[0]]) if args.serial else None
    random_summaries = {p.name: aggregate_junits([p]) for p in args.random}
    profile_summary = aggregate_junits([args.profile]) if args.profile else None
    cov_summary = aggregate_junits(args.coverage_junit) if args.coverage_junit else None
    routine_summary = aggregate_junits(args.routine_junit) if args.routine_junit else None
    load_summary = aggregate_junits(args.load_junit) if args.load_junit else None

    # Compare serial-1 vs random, profile, coverage union and routine union
    reconciliation = {}
    if serial_summary and random_summaries:
        s_cls = set(serial_summary["by_rel"])
        reconciliation["serial_vs_random"] = {
            name: {
                "only_in_serial": sorted(s_cls - set(rs["by_rel"])),
                "only_in_random": sorted(set(rs["by_rel"]) - s_cls),
                "serial_executions": serial_summary["total_executions"],
                "random_executions": rs["total_executions"],
                "diff_executions": rs["total_executions"] - serial_summary["total_executions"],
                "random_time_s": rs["total_time_s"],
            }
            for name, rs in sorted(random_summaries.items())
        }
    if serial_summary and profile_summary:
        s_cls = set(serial_summary["by_rel"])
        p_cls = set(profile_summary["by_rel"])
        reconciliation["serial_vs_profile"] = {
            "only_in_serial": sorted(s_cls - p_cls),
            "only_in_profile": sorted(p_cls - s_cls),
            "serial_executions": serial_summary["total_executions"],
            "profile_executions": profile_summary["total_executions"],
            "diff_executions": profile_summary["total_executions"] - serial_summary["total_executions"],
            "profile_time_s": profile_summary["total_time_s"],
        }
    if serial_summary and cov_summary:
        s_cls = set(serial_summary["by_rel"])
        c_cls = set(cov_summary["by_rel"])
        reconciliation["serial_vs_coverage"] = {
            "only_in_serial": sorted(s_cls - c_cls),
            "only_in_coverage": sorted(c_cls - s_cls),
            "serial_executions": serial_summary["total_executions"],
            "coverage_executions": cov_summary["total_executions"],
            "diff_executions": cov_summary["total_executions"] - serial_summary["total_executions"],
        }
    if serial_summary and routine_summary:
        s_cls = set(serial_summary["by_rel"])
        r_cls = set(routine_summary["by_rel"])
        reconciliation["serial_vs_routine"] = {
            "only_in_serial": sorted(s_cls - r_cls),
            "only_in_routine": sorted(r_cls - s_cls),
            "serial_executions": serial_summary["total_executions"],
            "routine_executions": routine_summary["total_executions"],
            "routine_duplicates": routine_summary["duplicate_pairs"],
            "routine_sample_duplicates": routine_summary["sample_duplicates"],
        }

    # Layer and directory breakdown
    files_report = []
    layer_totals = defaultdict(lambda: {"files": 0, "declared": 0, "serial_exec": 0, "serial_s": 0.0, "cov_s": 0.0, "routine_s": 0.0})
    area_totals = defaultdict(lambda: {"files": 0, "declared": 0, "serial_exec": 0, "serial_s": 0.0, "cov_s": 0.0, "routine_s": 0.0, "layer_counts": Counter()})
    zero_assert_files = []

    for rel, info in sorted(inventory.items()):
        layer = classify_layer(rel)
        s_info = (serial_summary or {}).get("by_rel", {}).get(rel, {})
        c_info = (cov_summary or {}).get("by_rel", {}).get(rel, {})
        r_info = (routine_summary or {}).get("by_rel", {}).get(rel, {})
        decl = info["test_count"] + info["it_count"]
        parts = rel.split("/")
        area = "/".join(parts[:3]) if len(parts) >= 4 else "/".join(parts[:2])

        rec = {
            "file": "tests/" + rel,
            "suite": info["suite"],
            "area": area,
            "layer": layer,
            "boundary_review": is_boundary_review(rel),
            "standalone_unit": rel in standalone_units,
            "declared_test": info["test_count"],
            "declared_it": info["it_count"],
            "declared_total": decl,
            "dynamic_decl": info["dynamic_decl"],
            "with_calls": info["with_calls"],
            "assert_calls": info["assert_calls"],
            "lines": info["lines"],
            "groups": info["groups"],
            "uses_db": info["uses_db"],
            "uses_http": info["uses_http"],
            "uses_process": info["uses_process"],
            "original_scenario_count": len(original_by_file.get(rel, ())),
            "transfer_source_count": transfer_source_files.get(rel, 0),
            "transfer_replacement_count": transfer_replacement_files.get(rel, 0),
            "retirement_count": retirement_files.get(rel, 0),
            "serial_executions": s_info.get("executions", 0),
            "serial_time_s": s_info.get("time_s", 0.0),
            "cov_executions": c_info.get("executions", 0),
            "cov_time_s": c_info.get("time_s", 0.0),
            "routine_executions": r_info.get("executions", 0),
            "routine_time_s": r_info.get("time_s", 0.0),
            "serial_assertions": s_info.get("assertions", 0),
        }
        files_report.append(rec)

        lt = layer_totals[layer]
        lt["files"] += 1
        lt["declared"] += decl
        lt["serial_exec"] += rec["serial_executions"]
        lt["serial_s"] += rec["serial_time_s"]
        lt["cov_s"] += rec["cov_time_s"]
        lt["routine_s"] += rec["routine_time_s"]

        at = area_totals[area]
        at["files"] += 1
        at["declared"] += decl
        at["serial_exec"] += rec["serial_executions"]
        at["serial_s"] += rec["serial_time_s"]
        at["cov_s"] += rec["cov_time_s"]
        at["routine_s"] += rec["routine_time_s"]
        at["layer_counts"][layer] += 1

        if info["assert_calls"] == 0 and rec["serial_assertions"] == 0 and info["suite"] != "Integration":
            zero_assert_files.append(rec["file"])

    # Coverage floor snapshot if clover supplied
    clover_info = None
    if args.clover and args.clover.is_file():
        budget = json.loads((repo / "tests/performance-budget.json").read_text())
        critical_set = set(budget["coverage"]["critical_files"])
        root = ET.parse(args.clover).getroot()
        pm = root.find("./project/metrics")
        global_pct = round(int(pm.attrib["coveredstatements"]) / int(pm.attrib["statements"]) * 100, 2) if pm is not None else None
        crit = {}
        for fn in root.findall(".//file"):
            name = fn.attrib.get("name", "").removeprefix("/var/www/html/")
            if name in critical_set:
                fm = fn.find("./metrics")
                if fm is not None and int(fm.attrib["statements"]) > 0:
                    crit[name] = round(int(fm.attrib["coveredstatements"]) / int(fm.attrib["statements"]) * 100, 2)
        clover_info = {
            "global_statement_pct": global_pct,
            "global_floor": budget["coverage"]["global_statement_floor"],
            "critical_floor": budget["coverage"]["critical_file_floor"],
            "critical_files": dict(sorted(crit.items())),
        }

    # Output JSON
    summary = {
        "sha": subprocess.check_output(["git", "-C", str(repo), "rev-parse", "HEAD"], text=True).strip(),
        "totals": {
            "files": len(files_report),
            "by_suite": dict(Counter(r["suite"] for r in files_report)),
            "declared_test": sum(r["declared_test"] for r in files_report),
            "declared_it": sum(r["declared_it"] for r in files_report),
            "declared_total": sum(r["declared_total"] for r in files_report),
            "dynamic_decl": sum(r["dynamic_decl"] for r in files_report),
            "standalone_units": sum(1 for r in files_report if r["standalone_unit"]),
            "original_cases": len(original_data["cases"]),
            "transfers": len(transfers_data["transfers"]),
            "retirements": len(transfers_data["retirements"]),
            "zero_assert_files": zero_assert_files,
        },
        "reconciliation": reconciliation,
        "load": load_summary,
        "layers": {
            k: {**v, "serial_s": round(v["serial_s"], 3), "cov_s": round(v["cov_s"], 3), "routine_s": round(v["routine_s"], 3)}
            for k, v in sorted(layer_totals.items())
        },
        "areas": {
            k: {
                "files": v["files"],
                "declared": v["declared"],
                "serial_exec": v["serial_exec"],
                "serial_s": round(v["serial_s"], 3),
                "cov_s": round(v["cov_s"], 3),
                "routine_s": round(v["routine_s"], 3),
                "layers": dict(v["layer_counts"]),
            }
            for k, v in sorted(area_totals.items(), key=lambda item: -item[1]["cov_s"])
        },
        "clover": clover_info,
        "files": files_report,
    }
    args.out.parent.mkdir(parents=True, exist_ok=True)
    args.out.write_text(json.dumps(summary, indent=2, ensure_ascii=False) + "\n")
    print(f"Wrote {args.out}: {len(files_report)} files, {summary['totals']['declared_total']} declared tests")


if __name__ == "__main__":
    main()
