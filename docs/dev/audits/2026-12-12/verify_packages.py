"""Replay Agelto contract tests on read-only candidate files in the isolated process-core rig."""

import hashlib
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path
from xml.etree import ElementTree

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[3]
sys.path.insert(0, str(ROOT / "docker/tests/process-core"))
import rig

# Only production PHP code is overlaid. The packages' own tests run in their respective projects.
PATCHES = (
    ("proxyma-content-range.patch", "proxyma", "core"),
    ("lease-recovery.patch", "browsehub", "core"),
    ("proxyma-1.1.0-release-refused-lease.patch", "proxyma", "core"),
    ("controllm-receipts.patch", "controllm", "core"),
    ("controllm-openai-clients.patch", "controllm", "core"),
    ("controllm-s3.patch", "controllm", "core"),
    ("controllm-filament.patch", "controllm", "filament"),
    ("agelto-navigation.patch", None, None),
)

CASES = """
Feature/Ai/GoldenEvalGateTest
Feature/Filament/FilamentActionsRegressionTest
Feature/Filament/LlmControlPlaneResourcesTest
Feature/Filament/NavigationLabelsTest
Feature/Filament/PromptCompositionPageTest
Feature/Llm/BillingSyncAndSpendGuardTest
Feature/Llm/GeminiBillingAndReceiptPolicyTest
Feature/Llm/LlmLedgerAndReceiptRegressionTest
Feature/Llm/ReceiptStoreV2Test
Feature/ProcessCore/Acquisition/SourceContractsAndDesktopRecoveryTest
Feature/ProcessCore/Documents/DocumentRuntimeTest
Feature/ProcessCore/Documents/DownloadHandlerTest
Feature/ProcessCore/Llm/OpenAiStructuredChainTest
Feature/ProcessCore/LlmTransportHardeningTest
Feature/ProcessCore/Network/DesktopDownloadControllerTest
Feature/ProcessCore/Network/ReplayClaimSendFenceTest
Feature/ProcessCore/Network/ReplayDispatchDeadlineTest
Feature/ProcessCore/Network/ReplayExecutorPolicyTest
Feature/ProcessCore/Network/ReplaySealedWireTest
Feature/ProcessCore/Platforms/AdapterContractKitTest
Feature/Procurement/Ai/MultimodalExtractionRegressionTest
Feature/Procurement/BrowseHub/LegacyDesktopV1ContractTest
Feature/Procurement/BrowseHub/MultipartOptionsTest
Feature/Procurement/Extraction/NativeEstimateTrackTest
Integration/ProcessCore/Concurrency/ProviderJointSendTest
Unit/Llm/OpenAiChatCompletionsClientTest
Unit/Llm/OpenAiFileAndCostsClientTest
Unit/Llm/OpenAiReceiptPolicyTest
Unit/Llm/OpenAiResponsesClientTest
Unit/Llm/ProviderReceiptPoliciesV2Test
Unit/ProcessCore/ScenarioTransfersInventoryTest
""".split()


def overlay(directory, package, component, patch):
    """Apply the patch outside both Git projects. Never mount a directory from vendor."""
    directory.mkdir()
    subprocess.run(["git", "init", "-q"], cwd=directory, check=True, env=rig.child_env())
    includes, mounts = [], {}
    for rel in re.findall(r"^--- a/(.+)$", patch.read_text(), re.MULTILINE):
        if package is None:
            rig.require(rel == "app/Providers/Filament/AdminPanelProvider.php", "unexpected host change")
            original = Path(rel)
        else:
            prefix = f"packages/{component}/"
            if not rel.startswith((prefix + "src/", prefix + "resources/lang/")):
                continue
            original = Path("vendor/axiomasoft") / f"{package}-{component}" / rel.removeprefix(prefix)
        rig.require(re.fullmatch(r"[a-zA-Z0-9_/-]+\.php", rel), "unexpected patch path")
        source = ROOT / original
        rig.require(source.resolve() == source and source.is_file(), f"missing original {original}")
        dest = directory / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source, dest)
        includes.append("--include=" + rel)
        mounts[original] = dest
    rig.require(includes, f"empty patch {patch.name}")
    for mode in (["--check"], []):
        subprocess.run(["git", "apply", *mode, *includes, patch], cwd=directory, check=True, env=rig.child_env())
    for original, dest in mounts.items():
        rig.require(dest.is_file() and not dest.is_symlink() and dest.read_bytes() != (ROOT / original).read_bytes(),
                    f"invalid overlay {original}")
    return mounts


def verify(work):
    rig.readiness()
    rig.stop_workers()
    rig.verify_fixture_inputs()
    rig.prepare_runtime()
    folder, report = rig.new_report("audit-package-contracts")
    files = [f"tests/{name}.php" for name in CASES]
    rig.require(all((ROOT / path).is_file() for path in files), "missing test")
    args = ["run", "--rm", "--no-deps", "-T", "--entrypoint", "timeout"]
    report["patches"] = {}
    seen = set()
    for name, package, component in PATCHES:
        patch = HERE / name
        report["patches"][name] = hashlib.sha256(patch.read_bytes()).hexdigest()
        for original, dest in overlay(work / patch.stem, package, component, patch).items():
            rig.require(original not in seen, f"duplicate mount {original}")
            seen.add(original)
            args.extend(["-v", f"{dest}:/var/www/html/{original}:ro"])
    xml = (rig.REPORTS.parent / f"{folder.name}-packages.xml").relative_to(ROOT)
    result = rig.compose(*args, "app", "--kill-after=30", "1200", "php", "-d", "memory_limit=1G",
                         "./vendor/bin/pest", "--compact", "--no-tia", f"--log-junit={xml}", *files, check=False)
    (folder / "contracts.log").write_text(result.stdout + result.stderr)
    print(folder.relative_to(ROOT), flush=True)
    rig.compose("cp", f"app:/var/www/html/{xml}", folder / "junit.xml")
    cases = list(ElementTree.parse(folder / "junit.xml").iter("testcase"))
    failures = sum(any(child.tag in {"failure", "error", "skipped"} for child in c) for c in cases)
    executed = {c.get("file", "").split("::")[0].removeprefix("/var/www/html/") for c in cases}
    report["tests"] = {"files": sorted(executed), "executed": len(cases), "issues": failures}
    report["exit"] = result.returncode or int(bool(failures) or executed != set(files))
    rig.write_json(folder / "result.json", report)
    print(f"{len(executed)}/{len(files)} files, {len(cases)} cases, {failures} issues")
    return report["exit"]


if __name__ == "__main__":
    with rig.project_lock(), tempfile.TemporaryDirectory(dir=ROOT, prefix=".audit-packages-") as directory:
        sys.exit(verify(Path(directory)))
