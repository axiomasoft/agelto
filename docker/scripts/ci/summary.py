"""Summarize failures without copying stack traces, arbitrary Markdown or credentials."""
from pathlib import Path
from collections import Counter
import math
import json
import os
import re
import sys
import xml.etree.ElementTree as ET


def summarize(root):
    count = failed = skipped = 0
    files = set()
    durations = Counter()
    reasons = []
    for path in sorted(root.rglob("*.xml")):
        if path.name == "coverage-clover.xml":
            continue
        try:
            tree = ET.parse(path)
        except (ET.ParseError, OSError):
            continue
        for case in tree.iter("testcase"):
            count += 1
            skipped += case.find("skipped") is not None
            source = case.get("file", "").split("::")[0].removeprefix("/var/www/html/")
            if not source.startswith("tests/"):
                cls = case.get("classname", "").replace("\\", ".").removeprefix("P.")
                source = cls.replace("Tests.", "tests.", 1).replace(".", "/") + ".php"
            if re.fullmatch(r"tests/(Unit|Integration|Feature)/[A-Za-z0-9_/]+Test\.php", source):
                try:
                    seconds = float(case.get("time", "0"))
                except ValueError:
                    seconds = 0
                if math.isfinite(seconds) and seconds > 0:
                    durations[source] += seconds
            else:
                source = None
            problem = case.find("failure")
            if problem is None:
                problem = case.find("error")
            if problem is None:
                continue
            failed += 1
            if source:
                files.add(source)
                # Show test names and exception types, never SQL, stack traces or request bodies.
                kind = problem.get("type") or problem.tag
                if len(reasons) < 10 and re.fullmatch(r"[a-zA-Z0-9_\\]+", kind):
                    test = case.get("name", "").split(" with data set", 1)[0][:160]
                    test = " ".join(test.split()).replace("~", "-")
                    reasons.append(f"{Path(source).stem} · {test} ({kind})")
    lines = ["### JUnit", f"Всего {count}, ошибок и падений {failed}, пропущено {skipped}."]
    if durations:
        lines.extend(["", "Десять самых долгих файлов по сумме времени тестов", "", "~~~text"])
        lines.extend(f"{seconds:8.1f} с  {path}" for path, seconds in durations.most_common(10))
        lines.append("~~~")
    if reasons:
        lines.extend(["", "Первые ошибки", "", "~~~text", *reasons, "~~~"])
    for path in root.glob("*/result.json"):
        try:
            result = json.loads(path.read_text())
        except (ValueError, OSError):
            continue
        if result.get("exit") and result.get("error"):
            message = str(result["error"]).splitlines()[0][:280].replace(chr(96), "'")
            lines.append(f"- Ошибка стенда «{message}»".replace("<", "&lt;").replace(">", "&gt;"))
    if files:
        lines.extend(["", "Повтор на подготовленном стенде", "", "~~~sh"])
        lines.extend(f"make core-test-file TEST_FILE={file}" for file in sorted(files)[:30])
        lines.append("~~~")
    if not count:
        lines.append("Нет завершённого JUnit. Проверьте подготовку окружения и журнал контейнеров.")
    return "\n".join(lines) + "\n"


if __name__ == "__main__":
    with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as out:
        out.write(summarize(Path(sys.argv[1])))
