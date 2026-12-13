"""Offline OCR for a bounded PDF subset. Install in a read-only PaddleOCR virtualenv."""

import json
import os
from pathlib import Path
import sys


def recognize(source, bundle):
    # Keep stdout exclusively for the reply, including when native libraries print.
    output = os.dup(1)
    os.dup2(2, 1)
    root = Path(__file__).resolve().parent
    try:
        installed = (root / "bundle.sha256").read_bytes().strip()
    except OSError:
        raise SystemExit(os.EX_UNAVAILABLE)
    if installed != bundle.encode("ascii"):
        raise SystemExit(os.EX_CONFIG)
    models = ["PP-LCNet_x1_0_doc_ori", "PP-DocLayoutV4", "PaddleOCR-VL-1.8-0.9B"]
    orientation, layout, recognition = [root / name for name in models]
    if not all((root / model).is_dir() for model in models):
        raise SystemExit(os.EX_UNAVAILABLE)
    os.environ.update(PADDLE_PDX_DISABLE_MODEL_SOURCE_CHECK="True",
                      OPENBLAS_NUM_THREADS="1", OMP_NUM_THREADS="1",
                      HF_HUB_OFFLINE="1", PADDLE_PDX_CACHE_HOME=os.getcwd())
    try:
        from paddleocr import PaddleOCRVL
        pipeline = PaddleOCRVL(
            pipeline_version="v1.8", use_doc_orientation_classify=True,
            doc_orientation_classify_model_name=orientation.name,
            doc_orientation_classify_model_dir=str(orientation),
            use_doc_unwarping=False, use_layout_detection=True,
            layout_detection_model_name=layout.name, layout_detection_model_dir=str(layout),
            vl_rec_model_name=recognition.name, vl_rec_model_dir=str(recognition),
            device="cpu",
        )
    except (ImportError, OSError):
        raise SystemExit(os.EX_UNAVAILABLE)
    pages = []
    for page in pipeline.predict(source):
        if page["page_index"] != len(pages):
            raise ValueError("PaddleOCR page mismatch")
        pages.append({"page": len(pages) + 1, "text": page.markdown["markdown_texts"]})
    with os.fdopen(output, "w", encoding="utf-8") as reply:
        json.dump({"bundle": bundle, "pages": pages}, reply, ensure_ascii=False)


if __name__ == "__main__":
    recognize(*sys.argv[1:])
