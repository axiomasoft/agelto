"""Offline OCR for a bounded PDF subset. Install in a read-only PaddleOCR virtualenv."""

import json
import os
from pathlib import Path
import sys
import tempfile


def recognize(source: str, bundle: str) -> None:
    # Keep stdout exclusively for the reply, including when native libraries print.
    output = os.dup(1)
    try:
        os.dup2(2, 1)
        source_path = Path(source)
        if not source_path.is_file():
            sys.stderr.write(f"Source file not found: {source}\n")
            raise SystemExit(os.EX_NOINPUT)
        try:
            expected_bundle = bundle.encode("ascii")
        except UnicodeEncodeError:
            raise SystemExit(os.EX_CONFIG)
        root = Path(__file__).resolve().parent
        try:
            installed = (root / "bundle.sha256").read_bytes().strip()
        except OSError:
            raise SystemExit(os.EX_UNAVAILABLE)
        if installed != expected_bundle:
            raise SystemExit(os.EX_CONFIG)
        models = ["PP-LCNet_x1_0_doc_ori", "PP-DocLayoutV4", "PaddleOCR-VL-1.8-0.9B"]
        orientation, layout, recognition = [root / name for name in models]
        if not all((root / model).is_dir() for model in models):
            raise SystemExit(os.EX_UNAVAILABLE)

        with tempfile.TemporaryDirectory(prefix="paddle-ocr-cache-") as cache_dir:
            os.environ.update(
                PADDLE_PDX_DISABLE_MODEL_SOURCE_CHECK="True",
                OPENBLAS_NUM_THREADS="1",
                OMP_NUM_THREADS="1",
                HF_HUB_OFFLINE="1",
                PADDLE_PDX_CACHE_HOME=cache_dir,
            )
            try:
                from paddleocr import PaddleOCRVL

                pipeline = PaddleOCRVL(
                    pipeline_version="v1.8",
                    use_doc_orientation_classify=True,
                    doc_orientation_classify_model_name=orientation.name,
                    doc_orientation_classify_model_dir=str(orientation),
                    use_doc_unwarping=False,
                    use_layout_detection=True,
                    layout_detection_model_name=layout.name,
                    layout_detection_model_dir=str(layout),
                    vl_rec_model_name=recognition.name,
                    vl_rec_model_dir=str(recognition),
                    device="cpu",
                )
            except (ImportError, OSError) as exc:
                sys.stderr.write(json.dumps({"error": "paddle_ocr_unavailable", "detail": str(exc)}, ensure_ascii=False) + "\n")
                raise SystemExit(os.EX_UNAVAILABLE)
            except (RuntimeError, ValueError) as exc:
                sys.stderr.write(json.dumps({"error": "paddle_ocr_init_failed", "detail": str(exc)}, ensure_ascii=False) + "\n")
                raise SystemExit(os.EX_SOFTWARE)

            pages = []
            try:
                prediction = pipeline.predict(str(source_path))
                for page in prediction:
                    page_index = page["page_index"] if isinstance(page, dict) else getattr(page, "page_index", None)
                    if page_index != len(pages):
                        raise ValueError(f"PaddleOCR page mismatch: expected {len(pages)}, got {page_index!r}")
                    markdown = getattr(page, "markdown", None)
                    if not isinstance(markdown, dict) or not isinstance(markdown.get("markdown_texts"), str):
                        raise ValueError("PaddleOCR returned unexpected markdown payload")
                    pages.append({"page": len(pages) + 1, "text": markdown["markdown_texts"]})
            except Exception as exc:
                sys.stderr.write(f"PaddleOCR inference failed: {exc}\n")
                raise SystemExit(os.EX_SOFTWARE)

        with os.fdopen(output, "w", encoding="utf-8") as reply:
            output = -1
            json.dump({"bundle": bundle, "pages": pages}, reply, ensure_ascii=False)
    finally:
        if output >= 0:
            os.close(output)


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.stderr.write("Usage: recognize.py <source_pdf> <bundle_sha256>\n")
        raise SystemExit(os.EX_USAGE)
    recognize(sys.argv[1], sys.argv[2])
